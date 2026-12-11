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
    Usage: php fetch-advisories.php {selector}

    Fetches Drupal.org security advisories (SA-CORE, SA-CONTRIB, PSA) and prints them as JSON.

    Selectors (give one; there is no default):
      --latest-release            The latest release window: the most recent Wednesday (UTC) through
                                  today. On a Wednesday, today only. Use --latest-release alone.
      --date={date}               One UTC calendar day.
      --from={date} [--to={date}] A UTC date range, both days included. --to defaults to today.
      --id={advisory-id}          An advisory ID, for example SA-CORE-2026-019. Repeat or comma-separate.
                                  Use --id alone.
      --module={machine-name}     All advisories of a project. Repeat or comma-separate.
                                  Add --date or --from to limit the dates.

    {date} is YYYY-MM-DD or a relative date, for example "yesterday", "7 days ago", "last wednesday".
    When the window has no advisory, the output sets "fallback" and holds other advisories:
      previous_release        --latest-release only: the previous Wednesday through today.
      latest_publication_day  The newest publication day before the window start (for --module:
                              of those projects only). --latest-release uses it when the previous
                              release window is empty too.

    Output: one JSON object.
      query        The resolved selector. Dates are UTC.
      fallback     null, or {"reason": "previous_release"|"latest_publication_day",
                   "from": "YYYY-MM-DD", "to": "YYYY-MM-DD"}.
      not_found    Advisory IDs or machine names that Drupal.org does not know.
      advisories   Newest first (--id: in argument order). Each has: id, category (core|contrib|psa),
                   title, url, published, project {machine_name, title, nid} or null, risk,
                   risk_vector, vulnerability, cves, affected_versions,
                   fixed_releases [{version, tag, url}], unsupported,
                   upstream_fix (available|none|unknown|not_applicable), description, solution,
                   links (the absolute URLs that description and solution link to).

    Exit codes: 0 success, 1 network or API error, 2 usage error.
    TXT;

const API_URL = 'https://www.drupal.org/api-d7';
// Names the client, so that Drupal.org can identify and contact it. Bump the version when the requests change.
const USER_AGENT = 'drupal-security-triage/1.0 (+https://github.com/Pronovix/skills)';
const PAGE_SIZE = 50;
// An advisory ID: its type prefix, its year, and its per-year suffix.
const ID_REGEX = '(SA-CORE|SA-CONTRIB|PSA)-\d{4}-([\d-]+)';

/**
 * One or more UTC calendar days, both ends included.
 */
final readonly class DayWindow
{
    public function __construct(
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
    ) {}

    public static function day(DateTimeImmutable $day): self
    {
        return new self($day, $day);
    }

    /**
     * The window of the UTC day that holds $timestamp.
     */
    public static function ofTimestamp(int $timestamp): self
    {
        return self::day((new DateTimeImmutable('@' . $timestamp))->setTime(0, 0));
    }

    public function start(): int
    {
        return $this->from->getTimestamp();
    }

    /**
     * The first second after the window.
     */
    public function end(): int
    {
        return $this->to->modify('+1 day')->getTimestamp();
    }

    public function contains(int $timestamp): bool
    {
        return $timestamp >= $this->start() && $timestamp < $this->end();
    }

    /**
     * @return array{from: string, to: string}
     */
    public function toArray(): array
    {
        return ['from' => $this->from->format('Y-m-d'), 'to' => $this->to->format('Y-m-d')];
    }
}

final class UsageException extends RuntimeException {}

/**
 * @param list<string> $argv
 */
function main(array $argv): int
{
    $options = parseOptions($argv);
    if (isset($options['help'])) {
        echo USAGE, "\n";

        return 0;
    }

    $now = new DateTimeImmutable(envOr('DRUPAL_SECURITY_TRIAGE_NOW', 'now'), new DateTimeZone('UTC'));
    $client = new DrupalOrg(envOr('DRUPAL_SECURITY_TRIAGE_API_URL', API_URL));

    $ids = listOption($options, 'id');
    if ([] !== $ids) {
        if (count($options) > 1) {
            throw new UsageException('Use --id alone.');
        }

        output(byIds($client, $ids));

        return 0;
    }

    if (isset($options['latest-release'])) {
        if (count($options) > 1 || [''] !== $options['latest-release']) {
            throw new UsageException('Use --latest-release alone, without a value.');
        }

        output(byLatestRelease($client, $now));

        return 0;
    }

    $window = dateWindow($options, $now);
    $modules = listOption($options, 'module');
    if ([] !== $modules) {
        output(byModules($client, $modules, $window));

        return 0;
    }

    if (!$window instanceof DayWindow) {
        throw new UsageException('Give a selector. For the latest Drupal security release, use --latest-release.');
    }

    output(byDate($client, $window));

    return 0;
}

/**
 * Drupal.org publishes the regular security release on Wednesdays. Other
 * days can carry PSAs and urgent core fixes, so the window runs through today.
 *
 * @return array<string, mixed>
 */
function byLatestRelease(DrupalOrg $client, DateTimeImmutable $now): array
{
    $today = $now->setTime(0, 0);
    $wednesday = 3 === (int) $today->format('N') ? $today : $today->modify('last wednesday');
    $window = new DayWindow($wednesday, $today);

    [$nodes] = $client->advisoriesIn($window);
    $fallback = null;
    if ([] === $nodes) {
        // Before the release on a Wednesday, the window is empty: use the previous cycle.
        $previous = new DayWindow($wednesday->modify('-7 days'), $today);
        [$nodes, $older] = $client->advisoriesIn($previous);
        if ([] !== $nodes) {
            $fallback = fallback('previous_release', $previous);
        } elseif (null !== $older) {
            $day = DayWindow::ofTimestamp(created($older));
            $fallback = fallback('latest_publication_day', $day);
            [$nodes] = $client->advisoriesIn($day);
        }
    }

    return result(['type' => 'latest_release', ...$window->toArray(), 'timezone' => 'UTC'], $nodes, $client, fallback: $fallback);
}

/**
 * @return array<string, mixed>
 */
function byDate(DrupalOrg $client, DayWindow $window): array
{
    [$nodes, $older] = $client->advisoriesIn($window);
    $fallback = null;
    if ([] === $nodes && null !== $older) {
        $day = DayWindow::ofTimestamp(created($older));
        $fallback = fallback('latest_publication_day', $day);
        [$nodes] = $client->advisoriesIn($day);
    }

    return result(['type' => 'date', ...$window->toArray(), 'timezone' => 'UTC'], $nodes, $client, fallback: $fallback);
}

/**
 * @param list<string> $ids
 *
 * @return array<string, mixed>
 */
function byIds(DrupalOrg $client, array $ids): array
{
    $ids = array_values(array_unique(array_map(strtoupper(...), $ids)));
    foreach ($ids as $id) {
        if (1 !== preg_match('/^' . ID_REGEX . '$/', $id)) {
            throw new UsageException('Invalid advisory ID: ' . $id . ' (expected SA-CORE-YYYY-NNN, SA-CONTRIB-YYYY-NNN, or PSA-YYYY-...).');
        }
    }

    $nodes = [];
    $notFound = [];
    foreach ($ids as $id) {
        $node = $client->advisoryById($id);
        if (null === $node) {
            $notFound[] = $id;
        } else {
            $nodes[] = $node;
        }
    }

    return result(['type' => 'id', 'ids' => $ids], $nodes, $client, notFound: $notFound);
}

/**
 * @param list<string> $modules
 *
 * @return array<string, mixed>
 */
function byModules(DrupalOrg $client, array $modules, ?DayWindow $window): array
{
    foreach ($modules as $module) {
        if (1 !== preg_match('/^[a-z0-9_]+$/', $module)) {
            throw new UsageException('Invalid module machine name: ' . $module);
        }
    }

    $all = [];
    $notFound = [];
    foreach ($modules as $module) {
        $projectNid = $client->projectNid($module);
        if (null === $projectNid) {
            $notFound[] = $module;

            continue;
        }

        foreach ($client->advisoriesOfProject($projectNid) as $node) {
            $all[stringField($node, 'nid')] = $node;
        }
    }

    usort($all, static fn(array $a, array $b): int => created($b) <=> created($a));

    $nodes = $all;
    $fallback = null;
    if ($window instanceof DayWindow) {
        $nodes = array_values(array_filter($all, static fn(array $node): bool => $window->contains(created($node))));
        $older = array_values(array_filter($all, static fn(array $node): bool => created($node) < $window->start()));
        if ([] === $nodes && [] !== $older) {
            $day = DayWindow::ofTimestamp(created($older[0]));
            $fallback = fallback('latest_publication_day', $day);
            $nodes = array_values(array_filter($older, static fn(array $node): bool => $day->contains(created($node))));
        }
    }

    return result(
        ['type' => 'module', 'modules' => $modules, ...$window?->toArray() ?? ['from' => null, 'to' => null], 'timezone' => 'UTC'],
        $nodes,
        $client,
        fallback: $fallback,
        notFound: $notFound,
    );
}

/**
 * @return array{reason: string, from: string, to: string}
 */
function fallback(string $reason, DayWindow $window): array
{
    return ['reason' => $reason, ...$window->toArray()];
}

/**
 * The output contract. Keep the key order: the tests check it.
 *
 * @param array<string, mixed> $query
 * @param list<array<string, mixed>> $nodes
 * @param array{reason: string, from: string, to: string}|null $fallback
 * @param list<string> $notFound
 *
 * @return array<string, mixed>
 */
function result(array $query, array $nodes, DrupalOrg $client, ?array $fallback = null, array $notFound = []): array
{
    return [
        'query' => $query,
        'fallback' => $fallback,
        'not_found' => $notFound,
        'advisories' => array_map(static fn(array $node): array => normalize($node, $client), $nodes),
    ];
}

/**
 * One advisory in the output contract. Keep the key order: the tests check it.
 *
 * @param array<string, mixed> $node
 *
 * @return array<string, mixed>
 */
function normalize(array $node, DrupalOrg $client): array
{
    $id = advisoryId($node);
    $category = match (true) {
        '1' === stringField($node, 'field_is_psa') || str_starts_with($id, 'PSA-') => 'psa',
        str_starts_with($id, 'SA-CORE-') => 'core',
        default => 'contrib',
    };
    $vulnerability = stringField($node, 'field_sa_type');
    // The security team marks an abandoned project with the type "Unsupported".
    $unsupported = 'contrib' === $category && 0 === strcasecmp($vulnerability, 'Unsupported');

    $project = null;
    $projectNid = referenceId($node['field_project'] ?? null);
    if ('psa' !== $category && null !== $projectNid) {
        $project = $client->project($projectNid);
    }

    $fixedReleases = [];
    if ('psa' !== $category && !$unsupported) {
        $references = is_array($node['field_fixed_in'] ?? null) ? $node['field_fixed_in'] : [];
        foreach ($references as $reference) {
            $releaseNid = referenceId($reference);
            $release = null === $releaseNid ? null : $client->node($releaseNid);
            $version = null === $release ? '' : stringField($release, 'field_release_version');
            if ('' === $version || null === $release) {
                continue;
            }

            $tag = stringField($release, 'field_release_vcs_label');
            $fixedReleases[] = [
                'version' => $version,
                'tag' => '' === $tag ? $version : $tag,
                'url' => null === $project || '' === $project['machine_name'] ? null : sprintf('https://www.drupal.org/project/%s/releases/%s', $project['machine_name'], $version),
            ];
        }
    }

    $cves = is_array($node['field_sa_cve'] ?? null) ? array_values(array_filter($node['field_sa_cve'], is_string(...))) : [];

    return [
        'id' => $id,
        'category' => $category,
        'title' => stringField($node, 'title'),
        'url' => stringField($node, 'url'),
        'published' => gmdate('Y-m-d\TH:i:s\Z', created($node)),
        'project' => $project,
        'risk' => 'psa' === $category ? null : riskLabel(stringField($node, 'title')),
        'risk_vector' => nullIfEmpty(stringField($node, 'field_sa_criticality')),
        'vulnerability' => 'psa' === $category ? null : nullIfEmpty($vulnerability),
        'cves' => $cves,
        'affected_versions' => nullIfEmpty(stringField($node, 'field_affected_versions')),
        'fixed_releases' => $fixedReleases,
        'unsupported' => $unsupported,
        'upstream_fix' => match (true) {
            'psa' === $category => 'not_applicable',
            $unsupported => 'none',
            [] === $fixedReleases => 'unknown',
            default => 'available',
        },
        'description' => plainText($node['field_sa_description'] ?? null),
        'solution' => plainText($node['field_sa_solution'] ?? null),
        'links' => links($node['field_sa_description'] ?? null, $node['field_sa_solution'] ?? null),
    ];
}

/**
 * The link targets of HTML fields, absolute and once each, in document order.
 *
 * @return list<string>
 */
function links(mixed ...$fields): array
{
    $links = [];
    foreach ($fields as $field) {
        $html = is_array($field) && is_string($field['value'] ?? null) ? $field['value'] : '';
        preg_match_all('/<a\s[^>]*href="([^"]+)"/i', $html, $matches);
        foreach ($matches[1] as $href) {
            $href = html_entity_decode($href, ENT_QUOTES | ENT_HTML5);
            if (str_starts_with($href, '/') && !str_starts_with($href, '//')) {
                $href = 'https://www.drupal.org' . $href;
            }

            if (1 === preg_match('#^https?://#i', $href)) {
                $links[] = $href;
            }
        }
    }

    return array_values(array_unique($links));
}

/**
 * @param array<string, mixed> $node
 */
function advisoryId(array $node): string
{
    $title = stringField($node, 'title');
    preg_match('/' . ID_REGEX . '$/i', $title, $match);

    return strtoupper($match[0] ?? $title);
}

function riskLabel(string $title): ?string
{
    preg_match('/\b(Highly critical|Moderately critical|Less critical|Not critical|Critical)\b/i', $title, $match);

    return isset($match[1]) ? ucfirst(strtolower($match[1])) : null;
}

function referenceId(mixed $reference): ?string
{
    return is_array($reference) && is_scalar($reference['id'] ?? null) ? (string) $reference['id'] : null;
}

function plainText(mixed $field): string
{
    $html = is_array($field) && is_string($field['value'] ?? null) ? $field['value'] : '';
    $text = html_entity_decode(strip_tags(str_replace(['</p>', '</li>', '<br>', '<br />'], "\n", $html)), ENT_QUOTES | ENT_HTML5);

    return trim((string) preg_replace(["/[ \t]+/", "/\\s*\n\\s*/"], [' ', "\n"], $text));
}

/**
 * @param list<string> $argv
 *
 * @return array<string, list<string>>
 */
function parseOptions(array $argv): array
{
    $options = [];
    foreach ($argv as $arg) {
        if (1 !== preg_match('/^--(latest-release|date|from|to|id|module|help)(?:=(.*))?$/s', $arg, $match)) {
            throw new UsageException('Unknown argument: ' . $arg);
        }

        $options[$match[1]][] = $match[2] ?? '';
    }

    return $options;
}

/**
 * @param array<string, list<string>> $options
 *
 * @return list<string>
 */
function listOption(array $options, string $name): array
{
    $values = [];
    foreach ($options[$name] ?? [] as $value) {
        foreach (explode(',', $value) as $item) {
            if ('' !== trim($item)) {
                $values[] = trim($item);
            }
        }
    }

    return array_values(array_unique($values));
}

/**
 * @param array<string, list<string>> $options
 */
function singleOption(array $options, string $name): ?string
{
    $values = $options[$name] ?? [];
    if (count($values) > 1) {
        throw new UsageException('Give --' . $name . ' only once.');
    }

    return $values[0] ?? null;
}

/**
 * The window from --date or --from/--to, or null when no date option is set.
 *
 * @param array<string, list<string>> $options
 *
 */
function dateWindow(array $options, DateTimeImmutable $now): ?DayWindow
{
    $date = singleOption($options, 'date');
    $from = singleOption($options, 'from');
    $to = singleOption($options, 'to');
    if (null !== $date && (null !== $from || null !== $to)) {
        throw new UsageException('Use --date or --from/--to, not both.');
    }

    if (null !== $to && null === $from) {
        throw new UsageException('--to needs --from.');
    }

    if (null !== $date) {
        return DayWindow::day(utcDay($date, $now));
    }

    if (null === $from) {
        return null;
    }

    $window = new DayWindow(utcDay($from, $now), null === $to ? $now->setTime(0, 0) : utcDay($to, $now));
    if ($window->from > $window->to) {
        throw new UsageException('--from is after --to.');
    }

    return $window;
}

function utcDay(string $value, DateTimeImmutable $now): DateTimeImmutable
{
    $date = false;
    if ('' !== trim($value)) {
        try {
            $date = 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
                ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'))
                : $now->modify($value);
        } catch (DateMalformedStringException) {
            $date = false;
        }
    }

    if (false === $date) {
        throw new UsageException('Invalid date: ' . $value);
    }

    return $date->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);
}

/**
 * The creation time of a node, as a Unix timestamp.
 *
 * @param array<string, mixed> $node
 */
function created(array $node): int
{
    return (int) stringField($node, 'created');
}

function envOr(string $name, string $default): string
{
    $value = getenv($name);

    return false === $value || '' === $value ? $default : $value;
}

function nullIfEmpty(string $value): ?string
{
    return '' === $value ? null : $value;
}

/**
 * @param array<mixed> $data
 */
function stringField(array $data, string $key): string
{
    $value = $data[$key] ?? null;

    return is_scalar($value) ? (string) $value : '';
}

/**
 * @param array<string, mixed> $data
 */
function output(array $data): void
{
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";
}

/**
 * Read-only client for the Drupal.org api-d7 node endpoints.
 */
final class DrupalOrg
{
    /** @var array<string, array<string, mixed>|null> */
    private array $nodeCache = [];

    public function __construct(private readonly string $baseUrl) {}

    /**
     * Advisories created in $window, newest first, and the newest advisory
     * created before $window (null when there is none).
     *
     * @return array{list<array<string, mixed>>, array<string, mixed>|null}
     */
    public function advisoriesIn(DayWindow $window): array
    {
        $found = [];
        for ($page = 0; ; ++$page) {
            $response = $this->get('/node.json', ['type' => 'sa', 'sort' => 'created', 'direction' => 'DESC', 'limit' => PAGE_SIZE, 'page' => $page]);
            $list = $this->nodes($response);
            foreach ($list as $node) {
                if (created($node) < $window->start()) {
                    return [$found, $node];
                }

                if ($window->contains(created($node))) {
                    $found[] = $node;
                }
            }

            if ([] === $list || !isset($response['next'])) {
                return [$found, null];
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function advisoryById(string $id): ?array
    {
        // field_sa_advisory_id holds the part after the year ("019", "0415",
        // "12-08") and is shared across years and types.
        $suffix = (string) preg_replace('/^' . ID_REGEX . '$/', '$2', $id);
        foreach ($this->all(['type' => 'sa', 'field_sa_advisory_id' => $suffix]) as $node) {
            if (advisoryId($node) === $id) {
                return $node;
            }
        }

        return null;
    }

    public function projectNid(string $machineName): ?string
    {
        foreach ($this->nodes($this->get('/node.json', ['field_project_machine_name' => $machineName])) as $node) {
            if (stringField($node, 'field_project_machine_name') === $machineName) {
                return stringField($node, 'nid');
            }
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function advisoriesOfProject(string $projectNid): array
    {
        return $this->all(['type' => 'sa', 'field_project' => $projectNid, 'sort' => 'created', 'direction' => 'DESC']);
    }

    /**
     * @return array{machine_name: string, title: string, nid: string}|null
     */
    public function project(string $nid): ?array
    {
        $node = $this->node($nid);

        return null === $node ? null : [
            'machine_name' => stringField($node, 'field_project_machine_name'),
            'title' => stringField($node, 'title'),
            'nid' => $nid,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function node(string $nid): ?array
    {
        if (!array_key_exists($nid, $this->nodeCache)) {
            $node = $this->get('/node/' . rawurlencode($nid) . '.json');
            // The API answers an unknown nid with 200 and an object without "nid".
            $this->nodeCache[$nid] = isset($node['nid']) ? $node : null;
        }

        return $this->nodeCache[$nid];
    }

    /**
     * Every page of a node listing.
     *
     * @param array<string, scalar> $query
     *
     * @return list<array<string, mixed>>
     */
    private function all(array $query): array
    {
        $found = [];
        for ($page = 0; ; ++$page) {
            $response = $this->get('/node.json', [...$query, 'limit' => PAGE_SIZE, 'page' => $page]);
            $list = $this->nodes($response);
            array_push($found, ...$list);
            if ([] === $list || !isset($response['next'])) {
                return $found;
            }
        }
    }

    /**
     * @param array<string, mixed> $response
     *
     * @return list<array<string, mixed>>
     */
    private function nodes(array $response): array
    {
        $nodes = [];
        foreach (is_array($response['list'] ?? null) ? $response['list'] : [] as $node) {
            if (is_array($node)) {
                /** @var array<string, mixed> $node */
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        $url = $this->baseUrl . $path . ([] === $query ? '' : '?' . http_build_query($query));
        $context = stream_context_create(['http' => [
            'timeout' => 30,
            'header' => "Accept: application/json\r\nUser-Agent: " . USER_AGENT . "\r\n",
        ]]);
        $body = @file_get_contents($url, false, $context);
        if (false === $body) {
            throw new RuntimeException('Request failed: ' . $url);
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new RuntimeException('Response is not a JSON object: ' . $url);
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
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
