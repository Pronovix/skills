<?php

declare(strict_types=1);

/**
 * Copyright (c) 2026 Pronovix and contributors
 *
 * For the full copyright and license information, please view
 * the LICENSE.md file that was distributed with this source code.
 *
 * @see https://github.com/Pronovix/skills/blob/main/LICENSE.md
 *
 */

const USAGE = <<<'TXT'
    Usage: php fetch-advisories.php {selector} | php select-advisories.php [filters] [--summary]

    Filters the advisories in the fetch-advisories.php JSON on stdin, and tells whether the
    selection is small enough to inspect in parallel (fan_out). It reads no network.

    Filters (they combine; without a filter, every advisory is selected):
      --category={categories}     Keep only these categories: core, contrib, psa. Comma-separate.
      --min-risk={risk}           Keep the advisories with this risk or higher: not_critical,
                                  less_critical, moderately_critical, critical, highly_critical
                                  (or the Drupal.org label). PSAs and advisories without a risk stay.
      --installed={path}          Keep the advisories whose package is in {path}/composer.lock
                                  (drupal/core for Drupal core, else drupal/{project}), and PSAs.
      --id={advisory-id}          Keep only these advisories, PSAs too. Repeat or comma-separate.
                                  For the inputs of one sub-agent group, not for the report.

    Output:
      Default      The fetcher JSON with the selected advisories only, plus:
        selection  {total, selected, fan_out_limit (15), fan_out (selected <= fan_out_limit),
                   filters {category, min_risk, installed, id}: the filters that you gave}.
                   Pipe it to resolve-fixes.php or check-exposure.php like the fetcher output.
      --summary    A Markdown metadata summary for the user: the counts, a notice when more than
                   15 advisories are selected, and one table row for each selected advisory
                   (with the installed version for --installed).

    Exit codes: 0 success, 1 a composer.lock that is not JSON, 2 usage error.
    TXT;

// Above this number of advisories, ask the user for a filter before the deep inspection.
const FAN_OUT_LIMIT = 15;
const CATEGORIES = ['core', 'contrib', 'psa'];
const MACHINE_NAME_REGEX = '/^[a-z0-9_]+$/';
// Advisory URLs that the summary links; it writes other URLs as text.
const ADVISORY_URL_REGEX = '#^https://www\.drupal\.org/[a-z0-9/_-]+$#';
// The Drupal.org risk labels, lowest first.
const RISKS = ['not_critical' => 'Not critical', 'less_critical' => 'Less critical', 'moderately_critical' => 'Moderately critical', 'critical' => 'Critical', 'highly_critical' => 'Highly critical'];

final class UsageException extends RuntimeException {}

/**
 * @param list<string> $argv
 */
function main(array $argv): int
{
    $categories = null;
    $minRisk = null;
    $installed = null;
    $ids = null;
    $summary = false;
    if (in_array('--help', $argv, true)) {
        echo USAGE, "\n";

        return 0;
    }

    foreach ($argv as $arg) {
        [$name, $value] = str_contains($arg, '=') ? explode('=', $arg, 2) : [$arg, null];
        match (true) {
            '--summary' === $arg => $summary = true,
            '--category' === $name && null !== $value => $categories = parseCategories($value),
            '--min-risk' === $name && null !== $value => $minRisk = parseRisk($value),
            '--installed' === $name && null !== $value => $installed = $value,
            '--id' === $name && null !== $value => $ids = parseIds($value, $ids ?? []),
            default => throw new UsageException('Unknown argument: ' . $arg),
        };
    }

    $input = json_decode((string) stream_get_contents(STDIN), true);
    if (!is_array($input) || !is_array($input['advisories'] ?? null)) {
        throw new UsageException('Pipe the JSON output of fetch-advisories.php to stdin.');
    }

    $root = null;
    $packages = [];
    if (null !== $installed) {
        $root = '' === trim($installed) ? false : realpath($installed);
        if (false === $root || !is_file($root . '/composer.lock')) {
            throw new UsageException('No composer.lock in the project: ' . $installed);
        }

        $packages = installedPackages($root . '/composer.lock');
    }

    $selected = [];
    foreach ($input['advisories'] as $advisory) {
        if (!is_array($advisory)) {
            throw new UsageException('An advisory in the input is not an object.');
        }

        /** @var array<string, mixed> $advisory */
        if (matches($advisory, $categories, $minRisk, null === $root ? null : $packages, $ids)) {
            $selected[] = $advisory;
        }
    }

    $filters = array_filter(['category' => $categories, 'min_risk' => $minRisk, 'installed' => $root, 'id' => $ids], static fn(mixed $value): bool => null !== $value);
    $selection = [
        'total' => count($input['advisories']),
        'selected' => count($selected),
        'fan_out_limit' => FAN_OUT_LIMIT,
        'fan_out' => count($selected) <= FAN_OUT_LIMIT,
        'filters' => $filters,
    ];

    if ($summary) {
        echo summary($selected, $selection, null === $root ? null : $packages);

        return 0;
    }

    $input['advisories'] = $selected;
    $input['selection'] = $selection;
    echo json_encode($input, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";

    return 0;
}

/**
 * @return list<string>
 */
function parseCategories(string $value): array
{
    $categories = array_values(array_unique(array_filter(array_map(static fn(string $item): string => strtolower(trim($item)), explode(',', $value)), static fn(string $item): bool => '' !== $item)));
    $unknown = array_diff($categories, CATEGORIES);
    if ([] === $categories || [] !== $unknown) {
        throw new UsageException('Unknown category: ' . implode(', ', [] === $unknown ? [$value] : $unknown) . ' (expected core, contrib, or psa).');
    }

    return $categories;
}

/**
 * Adds the comma-separated advisory IDs to $ids, in upper case.
 *
 * @param list<string> $ids
 *
 * @return list<string>
 */
function parseIds(string $value, array $ids): array
{
    foreach (explode(',', $value) as $id) {
        if ('' !== trim($id)) {
            $ids[] = strtoupper(trim($id));
        }
    }

    if ([] === $ids) {
        throw new UsageException('Name an advisory ID: --id={advisory-id}.');
    }

    return array_values(array_unique($ids));
}

function parseRisk(string $value): string
{
    $key = str_replace([' ', '-'], '_', strtolower(trim($value)));
    if (!array_key_exists($key, RISKS)) {
        throw new UsageException('Unknown risk: ' . $value . ' (expected ' . implode(', ', array_keys(RISKS)) . ').');
    }

    return $key;
}

/**
 * The rank of a risk label (0 is the lowest), or null when the label is not a known risk.
 */
function riskRank(string $label): ?int
{
    $rank = array_search(strtolower(trim($label)), array_map(strtolower(...), array_values(RISKS)), true);

    return false === $rank ? null : $rank;
}

/**
 * @param array<string, mixed> $advisory
 * @param null|list<string> $categories
 * @param null|array<string, string> $packages null without --installed
 * @param null|list<string> $ids null without --id
 */
function matches(array $advisory, ?array $categories, ?string $minRisk, ?array $packages, ?array $ids): bool
{
    // Before the PSA rule below: --id leaves out a PSA that it does not name.
    if (null !== $ids && !in_array(strtoupper(stringField($advisory, 'id')), $ids, true)) {
        return false;
    }

    $category = stringField($advisory, 'category');
    if (null !== $categories && !in_array($category, $categories, true)) {
        return false;
    }

    if ('psa' === $category) {
        return true;
    }

    if (null !== $minRisk) {
        $rank = riskRank(stringField($advisory, 'risk'));
        if (null !== $rank && $rank < (int) array_search($minRisk, array_keys(RISKS), true)) {
            return false;
        }
    }

    return null === $packages || null !== installedVersion($advisory, $packages);
}

/**
 * @param array<string, mixed> $advisory
 * @param array<string, string> $packages
 */
function installedVersion(array $advisory, array $packages): ?string
{
    // The same package names as check-exposure.php.
    $project = machineName($advisory);
    if (null === $project) {
        return null;
    }

    return $packages['drupal' === $project ? 'drupal/core' : 'drupal/' . $project] ?? null;
}

/**
 * @return array<string, string> package name => version
 */
function installedPackages(string $file): array
{
    $lock = json_decode((string) file_get_contents($file), true);
    if (!is_array($lock)) {
        throw new RuntimeException('Not a JSON object: ' . $file);
    }

    $versions = [];
    foreach (['packages', 'packages-dev'] as $key) {
        foreach (is_array($lock[$key] ?? null) ? $lock[$key] : [] as $package) {
            if (is_array($package) && '' !== stringField($package, 'name')) {
                $versions[strtolower(stringField($package, 'name'))] = stringField($package, 'version');
            }
        }
    }

    return $versions;
}

/**
 * The Markdown metadata summary. It uses ASD-STE100 Simplified Technical English.
 *
 * @param list<array<string, mixed>> $advisories
 * @param array{total: int, selected: int, fan_out_limit: int, fan_out: bool, filters: array<string, mixed>} $selection
 * @param null|array<string, string> $packages null without --installed
 */
function summary(array $advisories, array $selection, ?array $packages): string
{
    $counts = array_count_values(array_map(static fn(array $advisory): string => stringField($advisory, 'category'), $advisories));
    $criticalRank = array_search('critical', array_keys(RISKS), true);
    $critical = count(array_filter($advisories, static fn(array $advisory): bool => (riskRank(stringField($advisory, 'risk')) ?? -1) >= $criticalRank));
    $out = sprintf(
        "%d of %d advisories selected (%d SA-CORE, %d SA-CONTRIB, %d PSA). Critical or higher: %d.\n",
        $selection['selected'],
        $selection['total'],
        $counts['core'] ?? 0,
        $counts['contrib'] ?? 0,
        $counts['psa'] ?? 0,
        $critical,
    );
    if (!$selection['fan_out']) {
        $out .= sprintf("\n> This selection has more than %d advisories. The deep inspection is too large for one run. Select a filter first: Drupal core only, Critical or higher only, installed in the project only, or named advisories only.\n", $selection['fan_out_limit']);
    }

    $columns = ['Advisory', 'Published', 'Project', 'Risk', 'Vulnerability', 'Fixed in'];
    if (null !== $packages) {
        $columns[] = 'Installed';
    }

    $out .= "\n| " . implode(' | ', $columns) . " |\n|" . str_repeat(' --- |', count($columns)) . "\n";
    foreach ($advisories as $advisory) {
        $out .= '| ' . implode(' | ', summaryRow($advisory, $packages, count($columns))) . " |\n";
    }

    return $out;
}

/**
 * The cells of one table row, escaped. The advisory text comes from Drupal.org
 * and composer.lock, so the row links only advisory URLs on www.drupal.org.
 *
 * @param array<string, mixed> $advisory
 * @param null|array<string, string> $packages
 *
 * @return list<string>
 */
function summaryRow(array $advisory, ?array $packages, int $columns): array
{
    $id = text(stringField($advisory, 'id'));
    $url = stringField($advisory, 'url');
    $published = substr(stringField($advisory, 'published'), 0, 10);
    $row = [1 === preg_match(ADVISORY_URL_REGEX, $url) ? '[' . $id . '](' . $url . ')' : $id, text($published)];
    if ('psa' === stringField($advisory, 'category')) {
        return [...$row, ...array_fill(0, $columns - 2, 'Not applicable')];
    }

    $project = machineName($advisory);
    $tags = [];
    foreach (is_array($advisory['fixed_releases'] ?? null) ? $advisory['fixed_releases'] : [] as $release) {
        if (is_array($release) && '' !== stringField($release, 'tag')) {
            $tags[] = stringField($release, 'tag');
        }
    }

    $row[] = null === $project ? 'Not known' : '`' . $project . '`';
    $row[] = text(stringField($advisory, 'risk'));
    $row[] = text(stringField($advisory, 'vulnerability'));
    $row[] = true === ($advisory['unsupported'] ?? false) ? 'No upstream fix' : text(implode(', ', $tags));
    if (null !== $packages) {
        $version = installedVersion($advisory, $packages);
        $row[] = null === $version ? 'Not installed' : text($version);
    }

    return $row;
}

/**
 * Untrusted text as one Markdown table cell: one line, HTML and Markdown
 * syntax escaped, and `Not known` when it is empty.
 */
function text(string $value): string
{
    $value = trim((string) preg_replace('/\s+/', ' ', $value));
    if ('' === $value) {
        return 'Not known';
    }

    return (string) preg_replace('/([\\\\`*_\[\]|#!])/', '\\\\$1', htmlspecialchars($value, ENT_NOQUOTES));
}

/**
 * The project machine name of an advisory, or null when it is missing or not a
 * Drupal.org machine name.
 *
 * @param array<string, mixed> $advisory
 */
function machineName(array $advisory): ?string
{
    $project = is_array($advisory['project'] ?? null) ? stringField($advisory['project'], 'machine_name') : '';

    return 1 === preg_match(MACHINE_NAME_REGEX, $project) ? $project : null;
}

/**
 * @param array<mixed> $data
 */
function stringField(array $data, string $key): string
{
    $value = $data[$key] ?? null;

    return is_scalar($value) ? (string) $value : '';
}

// Read $_SERVER['argv']: PHPStan treats the global $argv as possibly undefined on PHP 8.5.
$cliArgs = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];

try {
    exit(main(array_values(array_filter(array_slice($cliArgs, 1), is_string(...)))));
} catch (UsageException $usageException) {
    fwrite(STDERR, 'error: ' . $usageException->getMessage() . "\n\n" . USAGE . "\n");
    exit(2);
} catch (Throwable $throwable) {
    fwrite(STDERR, 'error: ' . $throwable->getMessage() . "\n");
    exit(1);
}
