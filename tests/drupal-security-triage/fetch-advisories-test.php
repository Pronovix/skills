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

// Offline CLI tests for the drupal-security-triage advisory fetcher. A local
// `php -S` server replays fixtures/drupalorg.json as the Drupal.org api-d7.
// Run: php tests/drupal-security-triage/fetch-advisories-test.php

const SCRIPT = __DIR__ . '/../../skills/drupal/drupal-security-triage/scripts/fetch-advisories.php';
const FIXTURE = __DIR__ . '/fixtures/drupalorg.json';
define('USER_AGENT_LOG', (string) tempnam(sys_get_temp_dir(), 'user-agent-'));

/**
 * Serves the fixture through the Drupal.org api-d7 router on a free port.
 *
 * @return array{url: string, process: resource}
 */
function startFixtureServer(): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    if (false === $probe) {
        throw new RuntimeException('Cannot find a free port.');
    }

    $address = (string) stream_socket_get_name($probe, false);
    fclose($probe);
    $env = getenv();
    $env['FIXTURE'] = FIXTURE;
    $env['USER_AGENT_LOG'] = USER_AGENT_LOG;
    $process = proc_open(
        [PHP_BINARY, '-S', $address, __DIR__ . '/fixture-router.php'],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the fixture server.');
    }

    for ($attempt = 0; $attempt < 50; ++$attempt) {
        $socket = @fsockopen('tcp://' . $address);
        if (false !== $socket) {
            fclose($socket);

            return ['url' => 'http://' . $address . '/api-d7', 'process' => $process];
        }

        usleep(100_000);
    }

    throw new RuntimeException('The fixture server did not start.');
}

$server = startFixtureServer();
register_shutdown_function(static function () use ($server): void {
    proc_terminate($server['process']);
    @unlink(USER_AGENT_LOG);
});
define('API_URL', $server['url']);

/**
 * @param list<string> $args
 *
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runCli(array $args, string $now): array
{
    $env = getenv();
    $env['DRUPAL_SECURITY_TRIAGE_NOW'] = $now;
    $env['DRUPAL_SECURITY_TRIAGE_API_URL'] = API_URL;
    $process = proc_open(
        [PHP_BINARY, SCRIPT, ...$args],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the CLI.');
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
}

/**
 * @param list<string> $args
 *
 * @return array<string, mixed>
 */
function runJson(array $args, string $now = '2026-12-09T20:00:00Z'): array
{
    $result = runCli($args, $now);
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
function ids(array $output): array
{
    $ids = [];
    foreach (advisories($output) as $advisory) {
        $ids[] = fieldText($advisory, 'id');
    }

    return $ids;
}

/**
 * @param array<string, mixed> $output
 *
 * @return list<array<string, mixed>>
 */
function advisories(array $output): array
{
    check(is_array($output['advisories'] ?? null), 'output has an advisories list');

    /** @var list<array<string, mixed>> $list */
    $list = $output['advisories'];

    return $list;
}

/**
 * @param array<string, mixed> $output
 *
 * @return array<string, mixed>
 */
function advisory(array $output, string $id): array
{
    foreach (advisories($output) as $advisory) {
        if ($advisory['id'] === $id) {
            return $advisory;
        }
    }

    throw new AssertionError('advisory ' . $id . ' is in the output');
}

/**
 * The string at a dot path, for example "project.machine_name".
 *
 * @param array<mixed> $data
 */
function fieldText(array $data, string $path): string
{
    $value = $data;
    foreach (explode('.', $path) as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) {
            throw new AssertionError($path . ' is in the output');
        }

        $value = $value[$key];
    }

    if (!is_string($value)) {
        throw new AssertionError($path . ' is a string');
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

/** @var array<string, callable(): void> $tests */
$tests = [];

$tests['a call without a selector fails with a usage error'] = static function (): void {
    $result = runCli([], '2026-12-10T09:30:00Z');
    same(2, $result['exit']);
    check(str_contains($result['stderr'], '--latest-release'), 'stderr names the latest-release selector: ' . $result['stderr']);
};

$tests['the latest release on a Wednesday is that UTC day, boundaries included'] = static function (): void {
    $output = runJson(['--latest-release'], '2026-12-09T20:00:00Z');
    same(['type' => 'latest_release', 'from' => '2026-12-09', 'to' => '2026-12-09', 'timezone' => 'UTC'], $output['query']);
    same(['SA-CONTRIB-2026-0415', 'SA-CONTRIB-2026-0414'], ids($output));
    same(null, $output['fallback']);
};

$tests['the latest release on another weekday runs from the latest Wednesday through today'] = static function (): void {
    $output = runJson(['--latest-release'], '2026-12-10T09:30:00Z');
    same(['type' => 'latest_release', 'from' => '2026-12-09', 'to' => '2026-12-10', 'timezone' => 'UTC'], $output['query']);
    same(['SA-CONTRIB-2026-0415', 'SA-CONTRIB-2026-0414'], ids($output));
};

$tests['the latest release keeps a PSA published after the Wednesday'] = static function (): void {
    $output = runJson(['--latest-release'], '2026-12-08T23:59:59Z');
    same(['type' => 'latest_release', 'from' => '2026-12-02', 'to' => '2026-12-08', 'timezone' => 'UTC'], $output['query']);
    same(['PSA-2026-12-08', 'SA-CONTRIB-2026-371'], ids($output));
};

$tests['an empty latest release moves back one release cycle'] = static function (): void {
    $output = runJson(['--latest-release'], '2026-12-16T09:00:00Z');
    same(['type' => 'latest_release', 'from' => '2026-12-16', 'to' => '2026-12-16', 'timezone' => 'UTC'], $output['query']);
    same(['reason' => 'previous_release', 'from' => '2026-12-09', 'to' => '2026-12-16'], $output['fallback']);
    same(['SA-CONTRIB-2026-0415', 'SA-CONTRIB-2026-0414'], ids($output));
};

$tests['two empty release cycles fall back to the most recent publication day'] = static function (): void {
    $output = runJson(['--latest-release'], '2026-11-18T09:00:00Z');
    same(['reason' => 'latest_publication_day', 'from' => '2020-01-15', 'to' => '2020-01-15'], $output['fallback']);
    same(['SA-CONTRIB-2020-001'], ids($output));
};

$tests['the latest release selector is used alone'] = static function (): void {
    same(2, runCli(['--latest-release', '--module=webform'], '2026-12-10T09:30:00Z')['exit']);
    same(2, runCli(['--latest-release', '--date=2026-12-09'], '2026-12-10T09:30:00Z')['exit']);
};

$tests['an empty date query falls back to the most recent publication day'] = static function (): void {
    $output = runJson(['--date=today'], '2026-12-10T09:30:00Z');
    same(['type' => 'date', 'from' => '2026-12-10', 'to' => '2026-12-10', 'timezone' => 'UTC'], $output['query']);
    same(['reason' => 'latest_publication_day', 'from' => '2026-12-09', 'to' => '2026-12-09'], $output['fallback']);
    same(['SA-CONTRIB-2026-0415', 'SA-CONTRIB-2026-0414'], ids($output));
};

$tests['an explicit date selects that UTC day only'] = static function (): void {
    $output = runJson(['--date=2026-12-08']);
    same(['PSA-2026-12-08'], ids($output));
    same(null, $output['fallback']);
};

$tests['a relative date resolves against the current UTC time'] = static function (): void {
    $output = runJson(['--date=yesterday'], '2026-12-10T00:30:00Z');
    same(['type' => 'date', 'from' => '2026-12-09', 'to' => '2026-12-09', 'timezone' => 'UTC'], $output['query']);
    same(['SA-CONTRIB-2026-0415', 'SA-CONTRIB-2026-0414'], ids($output));
};

$tests['a date range includes both end days'] = static function (): void {
    $output = runJson(['--from=2026-11-25', '--to=2026-12-02']);
    same(['SA-CONTRIB-2026-371', 'SA-CORE-2026-019'], ids($output));
};

$tests['a relative range ends today by default'] = static function (): void {
    $output = runJson(['--from=15 days ago'], '2026-12-10T09:30:00Z');
    same(['type' => 'date', 'from' => '2026-11-25', 'to' => '2026-12-10', 'timezone' => 'UTC'], $output['query']);
    same(['SA-CONTRIB-2026-0415', 'SA-CONTRIB-2026-0414', 'PSA-2026-12-08', 'SA-CONTRIB-2026-371', 'SA-CORE-2026-019'], ids($output));
};

$tests['an invalid date fails with a usage error'] = static function (): void {
    $result = runCli(['--date=not a date'], '2026-12-10T09:30:00Z');
    same(2, $result['exit']);
    check(str_contains($result['stderr'], 'not a date'), 'stderr names the bad value: ' . $result['stderr']);
};

$tests['a core advisory carries the core class, project, and fixed release tags'] = static function (): void {
    $core = advisory(runJson(['--date=2026-11-25']), 'SA-CORE-2026-019');
    same('core', $core['category']);
    same(['machine_name' => 'drupal', 'title' => 'Drupal core', 'nid' => '3060'], $core['project']);
    same('Highly critical', $core['risk']);
    same('AC:Basic/A:None/CI:All/II:All/E:Exploit/TD:Uncommon', $core['risk_vector']);
    same('Access bypass', $core['vulnerability']);
    same(['CVE-2026-136716'], $core['cves']);
    same('2026-11-25T17:04:39Z', $core['published']);
    same('https://www.drupal.org/sa-core-2026-019', $core['url']);
    same('<10.6.23 || >= 11.0.0 <11.3.23 || >=11.4.0 <11.4.14', $core['affected_versions']);
    same([
        ['version' => '11.4.14', 'tag' => '11.4.14', 'url' => 'https://www.drupal.org/project/drupal/releases/11.4.14'],
        ['version' => '10.6.23', 'tag' => '10.6.23', 'url' => 'https://www.drupal.org/project/drupal/releases/10.6.23'],
        ['version' => '11.3.23', 'tag' => '11.3.23', 'url' => 'https://www.drupal.org/project/drupal/releases/11.3.23'],
    ], $core['fixed_releases']);
    same(false, $core['unsupported']);
    same('available', $core['upstream_fix']);
    check(str_contains(fieldText($core, 'description'), 'install.php'), 'description is plain text from the advisory');
    check(!str_contains(fieldText($core, 'description'), '<p>'), 'description has no HTML tags');
};

$tests['a contrib advisory carries the contrib class and the module machine name'] = static function (): void {
    $contrib = advisory(runJson(['--date=2026-12-09']), 'SA-CONTRIB-2026-0415');
    same('contrib', $contrib['category']);
    same('webform', fieldText($contrib, 'project.machine_name'));
    same('Moderately critical', $contrib['risk']);
    same(['6.2.13', '6.3.2'], array_column((array) $contrib['fixed_releases'], 'tag'));
    same('available', $contrib['upstream_fix']);
};

$tests['an unsupported contrib advisory has no upstream fix'] = static function (): void {
    $unsupported = advisory(runJson(['--date=2026-12-02']), 'SA-CONTRIB-2026-371');
    same('contrib', $unsupported['category']);
    same(true, $unsupported['unsupported']);
    same('none', $unsupported['upstream_fix']);
    same([], $unsupported['fixed_releases']);
    same('commerce_kbcpaypage', fieldText($unsupported, 'project.machine_name'));
};

$tests['a PSA has the psa class, no risk, and no project fix'] = static function (): void {
    $psa = advisory(runJson(['--date=2026-12-08']), 'PSA-2026-12-08');
    same('psa', $psa['category']);
    same(null, $psa['risk']);
    same(null, $psa['project']);
    same('not_applicable', $psa['upstream_fix']);
    same(false, $psa['unsupported']);
};

$tests['every advisory has the same keys'] = static function (): void {
    $keys = ['id', 'category', 'title', 'url', 'published', 'project', 'risk', 'risk_vector', 'vulnerability', 'cves', 'affected_versions', 'fixed_releases', 'unsupported', 'upstream_fix', 'description', 'solution', 'links'];
    foreach (advisories(runJson(['--from=2026-11-01', '--to=2026-12-09'])) as $advisory) {
        same($keys, array_keys($advisory), 'keys of ' . fieldText($advisory, 'id'));
    }
};

$tests['explicit advisory IDs select those advisories regardless of date'] = static function (): void {
    $output = runJson(['--id=sa-core-2026-019,PSA-2026-12-08', '--id=SA-CONTRIB-2026-0414'], '2026-12-10T09:30:00Z');
    same(['type' => 'id', 'ids' => ['SA-CORE-2026-019', 'PSA-2026-12-08', 'SA-CONTRIB-2026-0414']], $output['query']);
    same(['SA-CORE-2026-019', 'PSA-2026-12-08', 'SA-CONTRIB-2026-0414'], ids($output));
    same([], $output['not_found']);
};

$tests['an unknown advisory ID is reported as not found'] = static function (): void {
    $output = runJson(['--id=SA-CORE-2026-019', '--id=SA-CONTRIB-2026-9999']);
    same(['SA-CORE-2026-019'], ids($output));
    same(['SA-CONTRIB-2026-9999'], $output['not_found']);
};

$tests['a malformed advisory ID fails with a usage error'] = static function (): void {
    same(2, runCli(['--id=CVE-2026-1'], '2026-12-10T09:30:00Z')['exit']);
};

$tests['a module name selects all advisories of that project'] = static function (): void {
    $output = runJson(['--module=webform'], '2026-12-10T09:30:00Z');
    same(['type' => 'module', 'modules' => ['webform'], 'from' => null, 'to' => null, 'timezone' => 'UTC'], $output['query']);
    same(['SA-CONTRIB-2026-0415', 'SA-CONTRIB-2026-0414'], ids($output));
};

$tests['a module name with a date limits the advisories to that window'] = static function (): void {
    $output = runJson(['--module=webform,drupal', '--from=2026-11-01', '--to=2026-12-08']);
    same(['SA-CORE-2026-019'], ids($output));
};

$tests['an unknown module is reported as not found'] = static function (): void {
    $output = runJson(['--module=no_such_module']);
    same([], ids($output));
    same(['no_such_module'], $output['not_found']);
};

$tests['the output has the same top-level keys for every selector'] = static function (): void {
    $keys = ['query', 'fallback', 'not_found', 'advisories'];
    same($keys, array_keys(runJson(['--latest-release'])));
    same($keys, array_keys(runJson(['--date=2026-12-09'])));
    same($keys, array_keys(runJson(['--id=SA-CORE-2026-019'])));
    same($keys, array_keys(runJson(['--module=webform'])));
};

$tests['a past range with no advisories falls back to the newest day before its start'] = static function (): void {
    $output = runJson(['--from=2026-11-01', '--to=2026-11-02']);
    same(['reason' => 'latest_publication_day', 'from' => '2020-01-15', 'to' => '2020-01-15'], $output['fallback']);
    same(['SA-CONTRIB-2020-001'], ids($output));
};

$tests['an empty module query with a date falls back to the newest advisory day of those modules'] = static function (): void {
    $output = runJson(['--module=webform', '--date=2026-12-10'], '2026-12-10T09:30:00Z');
    same(['reason' => 'latest_publication_day', 'from' => '2026-12-09', 'to' => '2026-12-09'], $output['fallback']);
    same(['SA-CONTRIB-2026-0415', 'SA-CONTRIB-2026-0414'], ids($output));
};

$tests['an advisory lists the absolute links of its description and solution once each'] = static function (): void {
    same([
        'https://www.drupal.org/docs/administering-a-drupal-site/security-in-drupal/securing-the-installer-installphp',
        'https://www.drupal.org/sa-core-2026-017',
        'https://www.drupal.org/project/drupal/releases/11.4.14',
        'https://www.drupal.org/project/drupal/releases/11.3.23',
    ], advisory(runJson(['--id=SA-CORE-2026-019']), 'SA-CORE-2026-019')['links']);
    same([
        'https://www.drupal.org/project/webform/releases/6.2.13',
        'https://www.drupal.org/project/webform/releases/6.3.2',
    ], advisory(runJson(['--id=SA-CONTRIB-2026-0415']), 'SA-CONTRIB-2026-0415')['links'], 'relative links resolve against www.drupal.org');
};

$tests['every request names the skill, its version, and its source in the User-Agent'] = static function (): void {
    file_put_contents(USER_AGENT_LOG, '');
    runJson(['--id=SA-CORE-2026-019']);
    $agents = array_values(array_unique(array_filter(explode("\n", (string) file_get_contents(USER_AGENT_LOG)), static fn(string $line): bool => '' !== $line)));
    same(['drupal-security-triage/1.0 (+https://github.com/Pronovix/skills)'], $agents);
};

$tests['a fixed release of an unknown project has no release URL'] = static function (): void {
    $advisory = advisory(runJson(['--id=SA-CONTRIB-2020-001']), 'SA-CONTRIB-2020-001');
    same(null, $advisory['project']);
    same([['version' => '1.0.1', 'tag' => '1.0.1', 'url' => null]], $advisory['fixed_releases']);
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
