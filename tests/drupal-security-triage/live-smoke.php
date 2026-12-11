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

// Live end-to-end smoke check of the drupal-security-triage scripts against
// Drupal.org and git.drupalcode.org. It needs the network, so CI does not run
// it (the name does not end in -test.php). Run it before a release:
//   php tests/drupal-security-triage/live-smoke.php
// The historical set covers each advisory path of the skill:
//   SA-CORE-2026-013      Drupal core, a CKEditor 5 dependency bump
//   SA-CONTRIB-2026-0413  webform, gated by "create webform" / "edit any webform"
//   SA-CONTRIB-2026-371   commerce_kbcpaypage, unsupported
//   PSA-2026-11-16        a public service announcement
// It also checks that the busy release of 2026-12-09 (31 advisories) pauses.

const SCRIPTS = __DIR__ . '/../../skills/drupal/drupal-security-triage/scripts';
const IDS = ['SA-CORE-2026-013', 'SA-CONTRIB-2026-0413', 'SA-CONTRIB-2026-371', 'PSA-2026-11-16'];

/**
 * Runs a skill script and decodes its JSON output.
 *
 * @param list<string> $args
 *
 * @return array<string, mixed>
 */
function script(string $name, array $args, string $stdin = ''): array
{
    $stdout = run($name, $args, $stdin);
    $data = json_decode($stdout, true);
    if (!is_array($data)) {
        throw new RuntimeException($name . ' did not print a JSON object.');
    }

    /** @var array<string, mixed> $data */
    return $data;
}

/**
 * Runs a skill script in a new resolver workspace, so that the check also clones.
 *
 * @param list<string> $args
 */
function run(string $name, array $args, string $stdin = ''): string
{
    $env = [...getenv(), 'DRUPAL_SECURITY_TRIAGE_WORKSPACE' => WORKSPACE];
    $process = proc_open([PHP_BINARY, SCRIPTS . '/' . $name, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start ' . $name);
    }

    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if (0 !== $exit) {
        throw new RuntimeException($name . ' exited ' . $exit . ': ' . $stderr);
    }

    return $stdout;
}

/**
 * The results of a script output, keyed by advisory ID.
 *
 * @param array<string, mixed> $output
 *
 * @return array<string, array<string, mixed>>
 */
function byId(array $output): array
{
    $results = [];
    foreach (is_array($output['advisories'] ?? null) ? $output['advisories'] : [] as $result) {
        $id = is_array($result) ? ($result['id'] ?? null) : null;
        if (is_array($result) && is_string($id)) {
            /** @var array<string, mixed> $result */
            $results[$id] = $result;
        }
    }

    return $results;
}

/**
 * The value at a dot path, for example "branches.0.resolution".
 *
 * @param array<mixed> $data
 */
function at(array $data, string $path): mixed
{
    $value = $data;
    foreach (explode('.', $path) as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) {
            throw new AssertionError($path . ' is in the output');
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

/**
 * A project like the projects the team maintains: Drupal core with CKEditor 5,
 * webform active, and an editor role that holds "create webform".
 */
function makeSmokeProject(string $root): void
{
    $files = [
        'composer.json' => "{\"name\": \"acme/smoke\"}\n",
        'composer.lock' => (string) json_encode(['content-hash' => 'smoke', 'packages' => [
            ['name' => 'drupal/core', 'version' => '11.4.6'],
            ['name' => 'drupal/webform', 'version' => '6.3.1'],
        ], 'packages-dev' => []]),
        'config/sync/core.extension.yml' => "module:\n  ckeditor5: 0\n  node: 0\n  system: 0\n  user: 0\n  webform: 0\n  standard: 1000\ntheme:\n  olivero: 0\nprofile: standard\n",
        'config/sync/user.settings.yml' => "register: visitors_admin_approval\n",
        'config/sync/user.role.anonymous.yml' => "id: anonymous\nlabel: 'Anonymous user'\nis_admin: false\npermissions:\n  - 'access content'\n",
        'config/sync/user.role.authenticated.yml' => "id: authenticated\nlabel: 'Authenticated user'\nis_admin: false\npermissions:\n  - 'access content'\n",
        'config/sync/user.role.editor.yml' => "id: editor\nlabel: 'Content editor'\nis_admin: false\npermissions:\n  - 'create webform'\n  - 'create article content'\n",
        'config/sync/user.role.administrator.yml' => "id: administrator\nlabel: Administrator\nis_admin: true\npermissions: {  }\n",
    ];
    foreach ($files as $file => $content) {
        if (!is_dir(dirname($root . '/' . $file))) {
            mkdir(dirname($root . '/' . $file), 0o777, true);
        }

        file_put_contents($root . '/' . $file, $content);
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

$root = sys_get_temp_dir() . '/live-smoke-' . bin2hex(random_bytes(4));
define('WORKSPACE', $root . '/workspace');
register_shutdown_function(static function () use ($root): void {
    removeTree($root);
});
makeSmokeProject($root);

/** @var array<string, string> $state */
$state = [];

/** @var array<string, Closure(): void> $steps */
$steps = [];

$steps['fetch: the historical set comes from Drupal.org with one path for each advisory'] = static function () use (&$state): void {
    $fetched = script('fetch-advisories.php', ['--id=' . implode(',', IDS)]);
    $advisories = byId($fetched);
    check(IDS === array_keys($advisories), 'every advisory is found, in argument order: ' . implode(', ', array_keys($advisories)));
    check('core' === at($advisories, 'SA-CORE-2026-013.category') && 'available' === at($advisories, 'SA-CORE-2026-013.upstream_fix'), 'the core SA has an upstream fix');
    check('contrib' === at($advisories, 'SA-CONTRIB-2026-0413.category') && false === at($advisories, 'SA-CONTRIB-2026-0413.unsupported'), 'the webform SA is a supported contrib SA');
    check(true === at($advisories, 'SA-CONTRIB-2026-371.unsupported') && 'none' === at($advisories, 'SA-CONTRIB-2026-371.upstream_fix'), 'the unsupported SA has no upstream fix');
    check('psa' === at($advisories, 'PSA-2026-11-16.category'), 'the PSA is a PSA');
    $state['fetched'] = (string) json_encode($fetched);
};

$steps['select: 4 advisories fan out, and the summary has one row for each'] = static function () use (&$state): void {
    $selected = script('select-advisories.php', [], $state['fetched']);
    check(4 === at($selected, 'selection.selected') && true === at($selected, 'selection.fan_out'), 'the selection fans out');
    $summary = run('select-advisories.php', ['--summary'], $state['fetched']);
    check(str_contains($summary, '4 of 4 advisories selected (1 SA-CORE, 2 SA-CONTRIB, 1 PSA).'), 'the summary counts: ' . $summary);
    check(4 === substr_count($summary, "\n| ["), 'one summary row for each advisory: ' . $summary);
    $state['advisories'] = (string) json_encode($selected);
};

$steps['resolve (fleet-wide): the core fix is a dependency bump, the webform fix is a release diff, the others are skipped'] = static function () use (&$state): void {
    $output = script('resolve-fixes.php', [], $state['advisories']);
    $results = byId($output);
    check('resolved' === at($results, 'SA-CORE-2026-013.status') && 'commit' === at($results, 'SA-CORE-2026-013.branches.0.resolution'), 'the core fix is one commit');
    $libraries = (array) at($results, 'SA-CORE-2026-013.dependency_bump.libraries');
    check(in_array('ckeditor/ckeditor5', array_column($libraries, 'name'), true), 'the dependency bump names CKEditor 5');
    check('resolved' === at($results, 'SA-CONTRIB-2026-0413.status') && '6.3.2' === at($results, 'SA-CONTRIB-2026-0413.branches.0.tag'), 'the webform fix is on 6.3.2');
    check('compare' === at($results, 'SA-CONTRIB-2026-0413.branches.0.resolution'), 'the webform fix is bundled in the release');
    $releaseKey = at($results, 'SA-CONTRIB-2026-0413.branches.0.release');
    $releases = is_array($output['releases'] ?? null) ? $output['releases'] : [];
    $release = is_string($releaseKey) && is_array($releases[$releaseKey] ?? null) ? $releases[$releaseKey] : [];
    $changes = is_array($release['commits'] ?? null) ? $release['commits'] : [];
    check([] !== $changes && [] === array_filter($changes, static fn(mixed $change): bool => !is_array($change) || !is_array($change['files'] ?? null) || !is_int($change['files_total'] ?? null)), 'the webform release lists the files of each change');
    check('no_upstream_fix' === at($results, 'SA-CONTRIB-2026-371.reason'), 'the unsupported SA is skipped');
    check('psa' === at($results, 'PSA-2026-11-16.reason'), 'the PSA is skipped');
    $clone = at($results, 'SA-CONTRIB-2026-0413.clone');
    if (!is_string($clone)) {
        throw new AssertionError('the webform result has a clone');
    }

    $permissions = shell_exec('git -C ' . escapeshellarg($clone) . ' show 6.3.2:webform.permissions.yml');
    check(is_string($permissions) && str_contains($permissions, "'create webform':"), 'the gate permission is in the fixed tag');
};

$steps['exposure (project mode): each advisory has its state, with the exact roles'] = static function () use (&$state, $root): void {
    $output = script('check-exposure.php', [
        '--project=' . $root,
        '--module=SA-CORE-2026-013=ckeditor5',
        '--permission=SA-CONTRIB-2026-0413=create webform',
    ], $state['advisories']);
    check('config_sync' === at($output, 'target.config_source') && '11.4.6' === at($output, 'target.core_version'), 'the target is read from config sync');
    $results = byId($output);
    check('active_directly_exposed' === at($results, 'SA-CORE-2026-013.state') && true === at($results, 'SA-CORE-2026-013.version_affected'), 'core 11.4.6 with CKEditor 5 is exposed');
    check('active_conditionally_mitigated' === at($results, 'SA-CONTRIB-2026-0413.state') && true === at($results, 'SA-CONTRIB-2026-0413.version_affected'), 'webform 6.3.1 is conditionally mitigated');
    check(['administrator', 'editor'] === array_column((array) at($results, 'SA-CONTRIB-2026-0413.permissions.0.roles'), 'id'), 'the roles that hold "create webform"');
    check('not_installed' === at($results, 'SA-CONTRIB-2026-371.state'), 'the unsupported module is not installed');
    check(null === at($results, 'PSA-2026-11-16.state') && 'psa' === at($results, 'PSA-2026-11-16.reason'), 'the PSA has no state');
};

$steps['select: the busy release of 2026-12-09 pauses, and a filter makes it small enough to fan out'] = static function (): void {
    $fetched = (string) json_encode(script('fetch-advisories.php', ['--date=2026-12-09']));
    $all = script('select-advisories.php', [], $fetched);
    check(at($all, 'selection.selected') > 15 && false === at($all, 'selection.fan_out'), 'more than 15 advisories pause: ' . json_encode($all['selection'] ?? null));
    check(str_contains(run('select-advisories.php', ['--summary'], $fetched), 'more than 15 advisories'), 'the summary asks for a filter');
    $filtered = script('select-advisories.php', ['--min-risk=critical', '--category=core,contrib'], $fetched);
    check(true === at($filtered, 'selection.fan_out') && at($filtered, 'selection.selected') > 0, 'Critical or higher fans out: ' . json_encode($filtered['selection'] ?? null));
};

$failures = 0;
foreach ($steps as $name => $step) {
    try {
        $step();
        echo "ok - {$name}\n";
    } catch (Throwable $throwable) {
        ++$failures;
        echo "not ok - {$name}\n  " . str_replace("\n", "\n  ", $throwable->getMessage()) . "\n";
    }
}

echo sprintf("%d steps, %d failures\n", count($steps), $failures);
exit($failures > 0 ? 1 : 0);
