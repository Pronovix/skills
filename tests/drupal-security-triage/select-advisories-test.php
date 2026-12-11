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

// Offline CLI tests for the drupal-security-triage advisory selector. The tests
// pipe fetcher-shaped JSON to the CLI; a temporary project holds a composer.lock.
// Run: php tests/drupal-security-triage/select-advisories-test.php

const SCRIPT = __DIR__ . '/../../skills/drupal/drupal-security-triage/scripts/select-advisories.php';

/**
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function selectAdvisory(string $id, ?string $project, string $risk = 'Moderately critical', array $overrides = []): array
{
    $category = str_starts_with($id, 'SA-CORE-') ? 'core' : (str_starts_with($id, 'PSA-') ? 'psa' : 'contrib');

    return [
        'id' => $id,
        'category' => $category,
        'title' => $id,
        'url' => 'https://www.drupal.org/' . strtolower($id),
        'published' => '2026-12-09T17:00:00Z',
        'project' => null === $project ? null : ['machine_name' => $project, 'title' => ucfirst($project), 'nid' => '1'],
        'risk' => 'psa' === $category ? null : $risk,
        'risk_vector' => null,
        'vulnerability' => 'psa' === $category ? null : 'Access bypass',
        'cves' => [],
        'affected_versions' => null,
        'fixed_releases' => 'psa' === $category ? [] : [['version' => '1.0.1', 'tag' => '1.0.1', 'url' => 'https://www.drupal.org/project/x/releases/1.0.1']],
        'unsupported' => false,
        'upstream_fix' => 'psa' === $category ? 'not_applicable' : 'available',
        'description' => '',
        'solution' => '',
        'links' => [],
        ...$overrides,
    ];
}

/**
 * @param list<array<string, mixed>> $advisories
 */
function selectInput(array $advisories): string
{
    return (string) json_encode(['query' => ['type' => 'date', 'from' => '2026-12-09', 'to' => '2026-12-09', 'timezone' => 'UTC'], 'fallback' => null, 'not_found' => [], 'advisories' => $advisories]);
}

/**
 * A busy release: one core SA, a PSA, and 18 contrib SAs.
 *
 * @return list<array<string, mixed>>
 */
function busyRelease(): array
{
    $advisories = [
        selectAdvisory('SA-CORE-2026-020', 'drupal', 'Critical'),
        selectAdvisory('PSA-2026-12-08', null),
    ];
    for ($n = 1; $n <= 18; ++$n) {
        $risk = match (true) {
            1 === $n => 'Highly critical',
            $n <= 4 => 'Critical',
            $n <= 16 => 'Moderately critical',
            default => 'Less critical',
        };
        $advisories[] = selectAdvisory(sprintf('SA-CONTRIB-2026-%04d', 500 + $n), 0 === $n % 2 ? 'webform' : 'module' . $n, $risk);
    }

    return $advisories;
}

/**
 * @param list<string> $args
 *
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runSelectCli(array $args, string $stdin): array
{
    $process = proc_open([PHP_BINARY, SCRIPT, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, sys_get_temp_dir());
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the CLI.');
    }

    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
}

/**
 * @param list<array<string, mixed>> $advisories
 * @param list<string> $args
 *
 * @return array<string, mixed>
 */
function runSelect(array $advisories, array $args = []): array
{
    $result = runSelectCli($args, selectInput($advisories));
    check(0 === $result['exit'], 'exit code 0, got ' . $result['exit'] . ': ' . $result['stderr']);
    $data = json_decode($result['stdout'], true);
    check(is_array($data), 'stdout is a JSON object: ' . $result['stdout']);

    /** @var array<string, mixed> $data */
    return $data;
}

/**
 * @param array<string, mixed> $output
 *
 * @return list<string>
 */
function selectedIds(array $output): array
{
    $advisories = $output['advisories'] ?? null;
    check(is_array($advisories), 'output has an advisories list');

    return array_values(array_map(static fn(mixed $advisory): string => is_array($advisory) && is_string($advisory['id'] ?? null) ? $advisory['id'] : '', (array) $advisories));
}

/**
 * The value at a dot path, for example "selection.selected".
 *
 * @param array<mixed> $data
 */
function at(array $data, string $path): mixed
{
    $value = $data;
    foreach (explode('.', $path) as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) {
            throw new AssertionError($path . ' is in the output: ' . json_encode($data, JSON_UNESCAPED_SLASHES));
        }

        $value = $value[$key];
    }

    return $value;
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new AssertionError($message);
    }
}

function same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new AssertionError(sprintf(
            "%s\nexpected: %s\nactual:   %s",
            $message,
            json_encode($expected, JSON_UNESCAPED_SLASHES),
            json_encode($actual, JSON_UNESCAPED_SLASHES),
        ));
    }
}

function removeTree(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            removeTree($path . '/' . $entry);
        }

        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}

define('TMP', sys_get_temp_dir() . '/select-advisories-test-' . bin2hex(random_bytes(4)));
mkdir(TMP, 0o777, true);
register_shutdown_function(static function (): void {
    removeTree(TMP);
});

// A project with Drupal core and webform (a dev dependency) in composer.lock.
$project = TMP . '/project';
mkdir($project);
file_put_contents($project . '/composer.lock', json_encode([
    'content-hash' => 'abc123',
    'packages' => [['name' => 'drupal/core', 'version' => '11.4.13'], ['name' => 'drupal/module3', 'version' => '1.0.0']],
    'packages-dev' => [['name' => 'drupal/webform', 'version' => '6.3.1']],
]));

/** @var array<string, Closure(): void> $tests */
$tests = [];

$tests['15 advisories or fewer fan out'] = static function (): void {
    $advisories = array_slice(busyRelease(), 0, 15);
    $output = runSelect($advisories);
    same(array_column($advisories, 'id'), selectedIds($output), 'without a filter, every advisory is selected in input order');
    same(['total' => 15, 'selected' => 15, 'fan_out_limit' => 15, 'fan_out' => true, 'filters' => []], $output['selection']);
};

$tests['more than 15 advisories pause for a filter'] = static function (): void {
    $output = runSelect(busyRelease());
    same(20, at($output, 'selection.selected'));
    same(false, at($output, 'selection.fan_out'));
};

$tests['the fetcher fields pass through, so the output pipes to the resolver'] = static function (): void {
    $output = runSelect([selectAdvisory('SA-CORE-2026-020', 'drupal')]);
    same(['query', 'fallback', 'not_found', 'advisories', 'selection'], array_keys($output));
    same(selectAdvisory('SA-CORE-2026-020', 'drupal'), at($output, 'advisories.0'));
};

$tests['--category keeps only the named categories'] = static function (): void {
    same(['SA-CORE-2026-020'], selectedIds(runSelect(busyRelease(), ['--category=core'])));
    same(['SA-CORE-2026-020', 'PSA-2026-12-08'], selectedIds(runSelect(busyRelease(), ['--category=core,psa'])));
    same(['category' => ['core']], at(runSelect(busyRelease(), ['--category=core']), 'selection.filters'));
};

$tests['--min-risk keeps that risk and higher, and PSAs'] = static function (): void {
    $output = runSelect(busyRelease(), ['--min-risk=critical']);
    same(['SA-CORE-2026-020', 'PSA-2026-12-08', 'SA-CONTRIB-2026-0501', 'SA-CONTRIB-2026-0502', 'SA-CONTRIB-2026-0503', 'SA-CONTRIB-2026-0504'], selectedIds($output));
    same(true, at($output, 'selection.fan_out'));
    same(['PSA-2026-12-08', 'SA-CONTRIB-2026-0501'], selectedIds(runSelect(busyRelease(), ['--min-risk=Highly critical'])), 'the risk label also works');
};

$tests['--min-risk keeps an advisory without a risk'] = static function (): void {
    same(['SA-CONTRIB-2026-0600'], selectedIds(runSelect([selectAdvisory('SA-CONTRIB-2026-0600', 'x', '')], ['--min-risk=critical'])));
};

$tests['--installed keeps the advisories of packages in composer.lock, and PSAs'] = static function () use ($project): void {
    $output = runSelect(busyRelease(), ['--installed=' . $project]);
    same(['SA-CORE-2026-020', 'PSA-2026-12-08', 'SA-CONTRIB-2026-0502', 'SA-CONTRIB-2026-0503', 'SA-CONTRIB-2026-0504', 'SA-CONTRIB-2026-0506', 'SA-CONTRIB-2026-0508', 'SA-CONTRIB-2026-0510', 'SA-CONTRIB-2026-0512', 'SA-CONTRIB-2026-0514', 'SA-CONTRIB-2026-0516', 'SA-CONTRIB-2026-0518'], selectedIds($output));
    same(['installed' => (string) realpath($project)], at($output, 'selection.filters'));
};

$tests['--id keeps only the named advisories, and a PSA only when it is named'] = static function (): void {
    $output = runSelect(busyRelease(), ['--id=sa-contrib-2026-0502', '--id=SA-CONTRIB-2026-0504,SA-CORE-2026-020']);
    same(['SA-CORE-2026-020', 'SA-CONTRIB-2026-0502', 'SA-CONTRIB-2026-0504'], selectedIds($output), 'in input order, without the PSA');
    same(['id' => ['SA-CONTRIB-2026-0502', 'SA-CONTRIB-2026-0504', 'SA-CORE-2026-020']], at($output, 'selection.filters'));
    same(['PSA-2026-12-08'], selectedIds(runSelect(busyRelease(), ['--id=PSA-2026-12-08'])));
};

$tests['the filters combine'] = static function () use ($project): void {
    same(['SA-CORE-2026-020', 'SA-CONTRIB-2026-0502', 'SA-CONTRIB-2026-0503', 'SA-CONTRIB-2026-0504'], selectedIds(runSelect(busyRelease(), ['--installed=' . $project, '--min-risk=critical', '--category=core,contrib'])));
};

$tests['--summary prints the counts and one table row for each advisory'] = static function () use ($project): void {
    $result = runSelectCli(['--summary', '--installed=' . $project], selectInput(busyRelease()));
    same(0, $result['exit'], $result['stderr']);
    $lines = explode("\n", trim($result['stdout']));
    $summary = implode("\n", $lines);
    check(str_contains($summary, '12 of 20 advisories selected (1 SA-CORE, 10 SA-CONTRIB, 1 PSA).'), 'the counts line: ' . $summary);
    check(str_contains($summary, 'Critical or higher: 4.'), 'the risk count: ' . $summary);
    check(!str_contains($summary, 'more than 15'), 'no pause notice for 12 advisories: ' . $summary);
    check(str_contains($summary, '| Advisory | Published | Project | Risk | Vulnerability | Fixed in | Installed |'), 'the table header: ' . $summary);
    check(str_contains($summary, '| [SA-CONTRIB-2026-0502](https://www.drupal.org/sa-contrib-2026-0502) | 2026-12-09 | `webform` | Critical | Access bypass | 1.0.1 | 6.3.1 |'), 'an installed row: ' . $summary);
    check(str_contains($summary, '| [PSA-2026-12-08](https://www.drupal.org/psa-2026-12-08) | 2026-12-09 | Not applicable | Not applicable | Not applicable | Not applicable | Not applicable |'), 'a PSA row: ' . $summary);
    same(12, count(array_filter($lines, static fn(string $line): bool => str_starts_with($line, '| ['))), 'one row for each selected advisory');
};

$tests['--summary without --installed has no Installed column'] = static function (): void {
    $result = runSelectCli(['--summary'], selectInput([selectAdvisory('SA-CORE-2026-020', 'drupal', 'Critical', ['unsupported' => true, 'fixed_releases' => []])]));
    same(0, $result['exit'], $result['stderr']);
    check(str_contains($result['stdout'], '| Advisory | Published | Project | Risk | Vulnerability | Fixed in |' . "\n"), 'the table header: ' . $result['stdout']);
    check(str_contains($result['stdout'], '| No upstream fix |'), 'an unsupported row: ' . $result['stdout']);
};

$tests['--summary of more than 15 advisories asks for a filter'] = static function (): void {
    $result = runSelectCli(['--summary'], selectInput(busyRelease()));
    same(0, $result['exit'], $result['stderr']);
    check(str_contains($result['stdout'], '20 of 20 advisories selected (1 SA-CORE, 18 SA-CONTRIB, 1 PSA).'), 'the counts line: ' . $result['stdout']);
    check(str_contains($result['stdout'], 'more than 15 advisories'), 'the pause notice: ' . $result['stdout']);
};

$tests['--installed matches the machine name as check-exposure.php does'] = static function () use ($project): void {
    same(['SA-CORE-2026-020'], selectedIds(runSelect([selectAdvisory('SA-CORE-2026-020', 'drupal'), selectAdvisory('SA-CONTRIB-2026-0601', 'Webform')], ['--installed=' . $project])), 'a machine name with capitals is not a Drupal.org machine name');
};

$tests['--summary escapes untrusted advisory text in the table'] = static function (): void {
    $advisory = selectAdvisory('SA-CONTRIB-2026-0602', 'evil', 'Critical', [
        'url' => 'https://example.com/x)](javascript:alert(1)',
        'vulnerability' => 'XSS <img src=x onerror=alert(1)> | [link](javascript:alert(1)) `code`',
    ]);
    $result = runSelectCli(['--summary'], selectInput([$advisory]));
    same(0, $result['exit'], $result['stderr']);
    $row = (string) preg_replace('/^.*\n(\| SA-CONTRIB[^\n]*)\n.*$/s', '$1', $result['stdout']);
    same('| SA-CONTRIB-2026-0602 | 2026-12-09 | `evil` | Critical | XSS &lt;img src=x onerror=alert(1)&gt; \| \[link\](javascript:alert(1)) \`code\` | 1.0.1 |', $row, 'a URL off drupal.org is not linked, and the text is escaped');
};

$tests['usage errors exit 2'] = static function (): void {
    same(2, runSelectCli(['--installed='], selectInput([]))['exit'], 'an empty --installed');
    same(2, runSelectCli([], 'not json')['exit'], 'stdin is not fetcher output');
    same(2, runSelectCli(['--category=module'], selectInput([]))['exit'], 'an unknown category');
    same(2, runSelectCli(['--min-risk=severe'], selectInput([]))['exit'], 'an unknown risk');
    same(2, runSelectCli(['--installed=' . TMP . '/missing'], selectInput([]))['exit'], 'no composer.lock');
    same(2, runSelectCli(['--bogus'], selectInput([]))['exit'], 'an unknown option');
    same(2, runSelectCli(['--id=,'], selectInput([]))['exit'], 'an --id without an ID');
    same(0, runSelectCli(['--help'], '')['exit'], '--help');
};

$failures = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo "ok - {$name}\n";
    } catch (Throwable $throwable) {
        ++$failures;
        echo "not ok - {$name}\n  " . str_replace("\n", "\n  ", $throwable->getMessage()) . "\n";
    }
}

echo sprintf("%d tests, %d failures\n", count($tests), $failures);
exit($failures > 0 ? 1 : 0);
