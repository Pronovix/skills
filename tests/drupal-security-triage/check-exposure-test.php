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

// projects in a temporary directory hold a composer.lock and a config sync
// directory; a fake drush script stands in for the live database.
// Run: php tests/drupal-security-triage/check-exposure-test.php

const SCRIPT = __DIR__ . '/../../skills/drupal/drupal-security-triage/scripts/check-exposure.php';

/**
 * @param array<string, string> $files path => content, relative to $root
 */
function writeFiles(string $root, array $files): void
{
    foreach ($files as $file => $content) {
        $target = $root . '/' . $file;
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0o777, true);
        }

        file_put_contents($target, $content);
    }
}

/**
 * @param array<string, string> $packages name => version
 */
function lockfile(array $packages): string
{
    $entries = [];
    foreach ($packages as $name => $version) {
        $entries[] = ['name' => $name, 'version' => $version, 'type' => 'drupal-module'];
    }

    return json_encode(['content-hash' => 'abc123', 'packages' => $entries, 'packages-dev' => []], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

/**
 * A user.role.{id}.yml file as Drupal exports it.
 *
 * @param list<string> $permissions
 */
function roleYaml(string $id, string $label, array $permissions, bool $admin = false): string
{
    $yaml = "uuid: 00000000-0000-0000-0000-000000000000\nlangcode: en\nstatus: true\ndependencies: {  }\n_core:\n  default_config_hash: abc\n";
    $yaml .= "id: {$id}\nlabel: '{$label}'\nweight: 1\nis_admin: " . ($admin ? 'true' : 'false') . "\n";
    if ([] === $permissions) {
        return $yaml . "permissions: {  }\n";
    }

    $yaml .= "permissions:\n";
    foreach ($permissions as $permission) {
        $yaml .= "  - '" . str_replace("'", "''", $permission) . "'\n";
    }

    return $yaml;
}

/**
 * The fixture site: Drupal core 11.4.13 with webform active, metatag installed
 * but not active, and an editor role that holds "administer webform".
 *
 * @return array<string, string>
 */
function siteFiles(string $configDir = 'config/sync'): array
{
    return [
        'composer.json' => "{\"name\": \"acme/site\"}\n",
        'composer.lock' => lockfile([
            'drupal/core' => '11.4.13',
            'drupal/webform' => '6.2.12',
            'drupal/metatag' => '2.1.0',
            'drupal/ctools' => '8.x-3.14',
        ]),
        'web/sites/default/settings.php' => "<?php\n\$settings['config_sync_directory'] = '../{$configDir}';\n",
        $configDir . '/core.extension.yml' => "_core:\n  default_config_hash: abc\nmodule:\n  ctools: 0\n  node: 0\n  system: 0\n  user: 0\n  webform: 0\n  webform_ui: 0\n  standard: 1000\ntheme:\n  olivero: 0\nprofile: standard\n",
        $configDir . '/user.settings.yml' => "_core:\n  default_config_hash: abc\nanonymous: Anonymous\nverify_mail: true\nregister: visitors_admin_approval\n",
        $configDir . '/user.role.anonymous.yml' => roleYaml('anonymous', 'Anonymous user', ['access content']),
        $configDir . '/user.role.authenticated.yml' => roleYaml('authenticated', 'Authenticated user', ['access content', 'post comments']),
        $configDir . '/user.role.editor.yml' => roleYaml('editor', 'Content editor', ['administer webform', 'use text format full_html']),
        $configDir . '/user.role.administrator.yml' => roleYaml('administrator', 'Administrator', [], true),
    ];
}

/**
 * @param array<string, string> $files
 */
function makeProject(array $files): string
{
    $root = TMP . '/project-' . bin2hex(random_bytes(4));
    mkdir($root, 0o777, true);
    writeFiles($root, $files);

    return $root;
}

/**
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function exposureAdvisory(string $id, string $project, string $affected = '<6.2.13 || >=6.3.0 <6.3.2', array $overrides = []): array
{
    $category = str_starts_with($id, 'SA-CORE-') ? 'core' : (str_starts_with($id, 'PSA-') ? 'psa' : 'contrib');

    return [
        'id' => $id,
        'category' => $category,
        'title' => $id,
        'url' => 'https://www.drupal.org/' . strtolower($id),
        'published' => '2026-12-09T17:00:00Z',
        'project' => 'psa' === $category ? null : ['machine_name' => $project, 'title' => $project, 'nid' => '1'],
        'risk' => 'Moderately critical',
        'risk_vector' => null,
        'vulnerability' => 'Access bypass',
        'cves' => [],
        'affected_versions' => 'psa' === $category ? null : $affected,
        'fixed_releases' => [],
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
function exposureInput(array $advisories): string
{
    return (string) json_encode(['query' => ['type' => 'id'], 'fallback' => null, 'not_found' => [], 'advisories' => $advisories]);
}

/**
 * @param list<string> $args
 * @param array<string, string> $env
 *
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runExposureCli(array $args, string $stdin, array $env = []): array
{
    $environment = getenv();
    unset($environment['DRUPAL_SECURITY_TRIAGE_DRUSH']);
    $environment = [...$environment, ...$env];
    $process = proc_open([PHP_BINARY, SCRIPT, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, sys_get_temp_dir(), $environment);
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
 * @param array<string, string> $env
 *
 * @return array<string, mixed>
 */
function checkAll(string $project, array $advisories, array $args = [], array $env = []): array
{
    $result = runExposureCli(['--project=' . $project, ...$args], exposureInput($advisories), $env);
    check(0 === $result['exit'], 'exit code 0, got ' . $result['exit'] . ': ' . $result['stderr']);
    $data = json_decode($result['stdout'], true);
    check(is_array($data), 'stdout is a JSON object: ' . $result['stdout']);

    /** @var array<string, mixed> $data */
    return $data;
}

/**
 * The result of one advisory.
 *
 * @param array<string, mixed> $advisory
 * @param list<string> $args
 * @param array<string, string> $env
 *
 * @return array<string, mixed>
 */
function checkOne(string $project, array $advisory, array $args = [], array $env = []): array
{
    return record(checkAll($project, [$advisory], $args, $env), 'advisories.0');
}

/**
 * The value at a dot path, for example "modules.0.enabled".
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

/**
 * @param array<mixed> $data
 *
 * @return array<string, mixed>
 */
function record(array $data, string $path): array
{
    $value = at($data, $path);
    if (!is_array($value)) {
        throw new AssertionError($path . ' is an object');
    }

    /** @var array<string, mixed> $value */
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

define('TMP', sys_get_temp_dir() . '/check-exposure-test-' . bin2hex(random_bytes(4)));
mkdir(TMP, 0o777, true);
register_shutdown_function(static function (): void {
    removeTree(TMP);
});

$site = makeProject(siteFiles());

/** @var array<string, Closure(): void> $tests */
$tests = [];

$tests['a project that is not in composer.lock is Not Installed'] = static function () use ($site): void {
    $result = checkOne($site, exposureAdvisory('SA-CONTRIB-2026-0700', 'paragraphs', '<1.19.0'));
    same('not_installed', $result['state']);
    same('Not Installed', $result['label']);
    same('drupal/paragraphs', $result['package']);
    same(null, $result['installed_version']);
};

$tests['an installed project without an active module is Installed — Not Active'] = static function () use ($site): void {
    $result = checkOne($site, exposureAdvisory('SA-CONTRIB-2026-0701', 'metatag', '<2.1.1'));
    same('installed_not_active', $result['state']);
    same('Installed — Not Active', $result['label']);
    same('2.1.0', $result['installed_version']);
    same(true, $result['version_affected']);
    same([['name' => 'metatag', 'type' => 'module', 'enabled' => false]], $result['modules']);
};

$tests['an active module without a permission gate is Active — Directly Exposed'] = static function () use ($site): void {
    $result = checkOne($site, exposureAdvisory('SA-CONTRIB-2026-0702', 'webform'));
    same('active_directly_exposed', $result['state']);
    same('Active — Directly Exposed', $result['label']);
    same([['name' => 'webform', 'type' => 'module', 'enabled' => true]], $result['modules']);
    same([], $result['permissions']);
};

$tests['a gate that only trusted roles hold is Active — Conditionally Mitigated, with the exact roles'] = static function () use ($site): void {
    $result = checkOne($site, exposureAdvisory('SA-CONTRIB-2026-0703', 'webform'), ['--permission=SA-CONTRIB-2026-0703=administer webform']);
    same('active_conditionally_mitigated', $result['state']);
    same('Active — Conditionally Mitigated', $result['label']);
    same([[
        'permission' => 'administer webform',
        'roles' => [
            ['id' => 'administrator', 'label' => 'Administrator', 'via' => 'is_admin'],
            ['id' => 'editor', 'label' => 'Content editor', 'via' => 'permission'],
        ],
    ]], $result['permissions']);
};

$tests['a gate that the authenticated or anonymous role holds is Active — Directly Exposed'] = static function () use ($site): void {
    $advisory = exposureAdvisory('SA-CORE-2026-0704', 'drupal', '>=11.0.0 <11.4.14');
    $result = checkOne($site, $advisory, ['--permission=SA-CORE-2026-0704=post comments', '--module=SA-CORE-2026-0704=comment,node']);
    same('active_directly_exposed', $result['state']);
    same('drupal/core', $result['package']);
    same('11.4.13', $result['installed_version']);
    same([['name' => 'comment', 'type' => 'module', 'enabled' => false], ['name' => 'node', 'type' => 'module', 'enabled' => true]], $result['modules']);
    same([['id' => 'administrator', 'label' => 'Administrator', 'via' => 'is_admin'], ['id' => 'authenticated', 'label' => 'Authenticated user', 'via' => 'permission']], at($result, 'permissions.0.roles'));
};

$tests['a gate that no role holds except the admin role is Active — Conditionally Mitigated'] = static function () use ($site): void {
    $result = checkOne($site, exposureAdvisory('SA-CONTRIB-2026-0705', 'webform'), ['--permission=SA-CONTRIB-2026-0705=administer webform submission']);
    same('active_conditionally_mitigated', $result['state']);
    same([['id' => 'administrator', 'label' => 'Administrator', 'via' => 'is_admin']], at($result, 'permissions.0.roles'));
};

$tests['every listed permission is checked, and one held by the anonymous role exposes the site'] = static function () use ($site): void {
    $result = checkOne($site, exposureAdvisory('SA-CONTRIB-2026-0706', 'webform'), [
        '--permission=SA-CONTRIB-2026-0706=administer webform',
        '--permission=SA-CONTRIB-2026-0706=access content',
    ]);
    same('active_directly_exposed', $result['state']);
    same(['administer webform', 'access content'], array_column((array) $result['permissions'], 'permission'));
};

$tests['Drupal core is active without a module, and the installed version is compared with the affected versions'] = static function () use ($site): void {
    $result = checkOne($site, exposureAdvisory('SA-CORE-2026-0707', 'drupal', '<10.6.23 || >= 11.0.0 <11.3.23 || >=11.4.0 <11.4.14'));
    same('active_directly_exposed', $result['state']);
    same([], $result['modules']);
    same(true, $result['version_affected']);
    same(false, checkOne($site, exposureAdvisory('SA-CORE-2026-0708', 'drupal', '<10.6.23 || >=11.4.0 <11.4.13'))['version_affected']);
    same(null, checkOne($site, exposureAdvisory('SA-CORE-2026-0709', 'drupal', 'All versions'))['version_affected']);
};

$tests['legacy contrib versions compare as semantic versions'] = static function () use ($site): void {
    same(true, checkOne($site, exposureAdvisory('SA-CONTRIB-2026-0710', 'ctools', '<8.x-3.15'))['version_affected']);
    same(false, checkOne($site, exposureAdvisory('SA-CONTRIB-2026-0711', 'ctools', '<3.14.0'))['version_affected']);
};

$tests['a theme project is active when the theme is installed'] = static function (): void {
    $files = siteFiles();
    $files['composer.lock'] = lockfile(['drupal/core' => '11.4.13', 'drupal/olivero_plus' => '1.0.0']);
    $files['config/sync/core.extension.yml'] = "module:\n  system: 0\ntheme:\n  olivero_plus: 0\n";
    $result = checkOne(makeProject($files), exposureAdvisory('SA-CONTRIB-2026-0712', 'olivero_plus', '<1.0.1'));
    same('active_directly_exposed', $result['state']);
    same([['name' => 'olivero_plus', 'type' => 'theme', 'enabled' => true]], $result['modules']);
};

$tests['a PSA has no exposure state'] = static function () use ($site): void {
    $result = checkOne($site, exposureAdvisory('PSA-2026-12-08', ''));
    same(null, $result['state']);
    same('psa', $result['reason']);
};

$tests['the target metadata names the project, the lockfile, and the config sync source'] = static function () use ($site): void {
    $output = checkAll($site, []);
    same([
        'project' => $site,
        'name' => 'acme/site',
        'lockfile' => $site . '/composer.lock',
        'lock_content_hash' => 'abc123',
        'core_version' => '11.4.13',
        'config_source' => 'config_sync',
        'config_dir' => $site . '/config/sync',
        'drush_reason' => null,
        'profile' => 'standard',
        'registration' => 'visitors_admin_approval',
    ], $output['target']);
    same([], $output['advisories']);
};

$tests['--config-dir overrides settings.php'] = static function (): void {
    $files = siteFiles('config/default');
    $files['web/sites/default/settings.php'] = "<?php\n";
    $project = makeProject($files);
    same($project . '/config/default', at(checkAll($project, [], ['--config-dir=config/default']), 'target.config_dir'));
};

$tests['a common config sync path is found without settings.php'] = static function (): void {
    $files = siteFiles();
    unset($files['web/sites/default/settings.php']);
    $project = makeProject($files);
    same($project . '/config/sync', at(checkAll($project, []), 'target.config_dir'));
};

$tests['a commented-out config_sync_directory in settings.php is skipped, and the last setting wins'] = static function (): void {
    $files = siteFiles('config/live');
    $files['web/sites/default/settings.php'] = "<?php\n# \$settings['config_sync_directory'] = '/directory/outside/webroot';\n// \$settings['config_sync_directory'] = '../config/old';\n\$settings['config_sync_directory'] = '../config/first';\n\$settings['config_sync_directory'] = '../config/live';\n";
    $project = makeProject($files);
    same($project . '/config/live', at(checkAll($project, []), 'target.config_dir'));
};

$tests['a config export with CRLF line endings is read'] = static function (): void {
    $files = siteFiles();
    foreach ($files as $file => $content) {
        if (str_ends_with($file, '.yml')) {
            $files[$file] = str_replace("\n", "\r\n", $content);
        }
    }

    $result = checkOne(makeProject($files), exposureAdvisory('SA-CONTRIB-2026-0713', 'webform'), ['--permission=SA-CONTRIB-2026-0713=post comments']);
    same('active_directly_exposed', $result['state']);
    same(['administrator', 'authenticated'], array_column((array) at($result, 'permissions.0.roles'), 'id'));
};

$tests['a config sync directory without roles fails, because the roles cannot be verified'] = static function (): void {
    $files = siteFiles();
    foreach (array_keys($files) as $file) {
        if (str_contains($file, 'user.role.')) {
            unset($files[$file]);
        }
    }

    $result = runExposureCli(['--project=' . makeProject($files)], exposureInput([]));
    same(1, $result['exit']);
    check(str_contains($result['stderr'], 'user.role'), 'stderr names the missing roles: ' . $result['stderr']);
};

$fakeDrush = TMP . '/fake-drush.php';
file_put_contents($fakeDrush, <<<'PHP'
    <?php
    // Replays the live database of the fixture site; logs each call.
    file_put_contents(getenv('FAKE_DRUSH_LOG'), implode(' ', array_slice($argv, 1)) . "\n", FILE_APPEND);
    $roles = [
        'anonymous' => ['id' => 'anonymous', 'label' => 'Anonymous user', 'is_admin' => false, 'permissions' => ['access content', 'administer webform']],
        'authenticated' => ['id' => 'authenticated', 'label' => 'Authenticated user', 'is_admin' => false, 'permissions' => []],
        'site_admin' => ['id' => 'site_admin', 'label' => 'Site admin', 'is_admin' => true, 'permissions' => []],
    ];
    $args = array_slice($argv, 1);
    // More than a pipe buffer of warnings must not block the caller.
    fwrite(STDERR, str_repeat("[warning] deprecated\n", 8000));
    $out = match (true) {
        $args[0] === 'role:list' => array_map(static fn (array $r): array => ['label' => $r['label'], 'perms' => $r['permissions']], $roles),
        $args[0] === 'config:get' && $args[1] === 'core.extension' => ['module' => ['system' => 0, 'webform' => 0], 'theme' => ['olivero' => 0], 'profile' => 'minimal'],
        $args[0] === 'config:get' && $args[1] === 'user.settings' => ['register' => 'visitors'],
        $args[0] === 'config:get' && str_starts_with($args[1], 'user.role.') => $roles[substr($args[1], 10)],
        default => null,
    };
    if (null === $out) {
        fwrite(STDERR, "unknown command\n");
        exit(1);
    }
    echo json_encode($out);
    PHP);

$tests['without config sync, the live database is read through Drush'] = static function () use ($fakeDrush): void {
    $files = siteFiles();
    foreach (array_keys($files) as $file) {
        if (str_starts_with($file, 'config/') || str_starts_with($file, 'web/')) {
            unset($files[$file]);
        }
    }

    $project = makeProject($files);
    $log = TMP . '/drush-' . bin2hex(random_bytes(4)) . '.log';
    $env = ['DRUPAL_SECURITY_TRIAGE_DRUSH' => PHP_BINARY . ' ' . $fakeDrush, 'FAKE_DRUSH_LOG' => $log];
    $output = checkAll($project, [exposureAdvisory('SA-CONTRIB-2026-0720', 'webform')], ['--permission=SA-CONTRIB-2026-0720=administer webform'], $env);
    same('drush', at($output, 'target.config_source'));
    same('no_config_sync', at($output, 'target.drush_reason'));
    same(null, at($output, 'target.config_dir'));
    same('minimal', at($output, 'target.profile'));
    same('visitors', at($output, 'target.registration'));
    same('active_directly_exposed', at($output, 'advisories.0.state'));
    same([['id' => 'anonymous', 'label' => 'Anonymous user', 'via' => 'permission'], ['id' => 'site_admin', 'label' => 'Site admin', 'via' => 'is_admin']], at($output, 'advisories.0.permissions.0.roles'));
};

$tests['config sync is read without Drush, and --live reads the live database instead'] = static function () use ($site, $fakeDrush): void {
    $log = TMP . '/drush-' . bin2hex(random_bytes(4)) . '.log';
    $env = ['DRUPAL_SECURITY_TRIAGE_DRUSH' => PHP_BINARY . ' ' . $fakeDrush, 'FAKE_DRUSH_LOG' => $log];
    same('config_sync', at(checkAll($site, [], [], $env), 'target.config_source'));
    check(!file_exists($log), 'Drush does not run when config sync exists');
    $output = checkAll($site, [], ['--live'], $env);
    same('drush', at($output, 'target.config_source'));
    same('live', at($output, 'target.drush_reason'));
    check(file_exists($log), 'Drush runs for --live');
};

$tests['without config sync and without Drush, the check fails with the reason'] = static function (): void {
    $files = siteFiles();
    foreach (array_keys($files) as $file) {
        if (str_starts_with($file, 'config/')) {
            unset($files[$file]);
        }
    }

    $result = runExposureCli(['--project=' . makeProject($files)], exposureInput([]), ['DRUPAL_SECURITY_TRIAGE_DRUSH' => TMP . '/no-such-drush']);
    same(1, $result['exit']);
    check(str_contains($result['stderr'], 'config sync'), 'stderr names the missing config sync: ' . $result['stderr']);
};

$tests['usage errors exit 2'] = static function () use ($site): void {
    same(2, runExposureCli([], exposureInput([]))['exit'], 'no --project');
    same(2, runExposureCli(['--project=' . TMP . '/missing'], exposureInput([]))['exit'], 'no composer.lock');
    same(2, runExposureCli(['--project=' . $site], 'not json')['exit'], 'stdin is not fetcher output');
    same(2, runExposureCli(['--project=' . $site, '--permission=no-equals-sign'], exposureInput([]))['exit'], 'a malformed gate');
    same(2, runExposureCli(['--project=' . $site, '--module=SA-CONTRIB-2026-0001=,'], exposureInput([]))['exit'], 'a gate without a module name');
    same(2, runExposureCli(['--project=' . $site, '--bogus'], exposureInput([]))['exit'], 'an unknown option');
};

$tests['--id limits the check to the named advisories'] = static function () use ($site): void {
    $output = checkAll($site, [exposureAdvisory('SA-CONTRIB-2026-0730', 'webform'), exposureAdvisory('SA-CONTRIB-2026-0731', 'metatag')], ['--id=sa-contrib-2026-0731']);
    same(['SA-CONTRIB-2026-0731'], array_column((array) $output['advisories'], 'id'));
};

$tests['every result has the same keys'] = static function () use ($site): void {
    $keys = ['id', 'project', 'package', 'state', 'label', 'reason', 'installed_version', 'version_affected', 'modules', 'permissions'];
    $output = checkAll($site, [exposureAdvisory('SA-CONTRIB-2026-0740', 'webform'), exposureAdvisory('PSA-2026-12-08', '')]);
    same(['target', 'advisories'], array_keys($output));
    foreach ((array) $output['advisories'] as $result) {
        same($keys, array_keys((array) $result));
    }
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
