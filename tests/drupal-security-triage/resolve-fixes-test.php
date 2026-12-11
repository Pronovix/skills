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

// Offline CLI tests for the drupal-security-triage fix resolver. Local git
// repositories stand in for git.drupalcode.org, and the resolver clones them
// over file:// into a temporary workspace.
// Run: php tests/drupal-security-triage/resolve-fixes-test.php

const SCRIPT = __DIR__ . '/../../skills/drupal/drupal-security-triage/scripts/resolve-fixes.php';

/**
 * @param list<string> $command
 */
function sh(array $command, string $cwd, string $date = '2026-11-25T12:00:00Z'): string
{
    $env = getenv();
    $env['GIT_AUTHOR_NAME'] = $env['GIT_COMMITTER_NAME'] = 'Fixture';
    $env['GIT_AUTHOR_EMAIL'] = $env['GIT_COMMITTER_EMAIL'] = 'fixture@example.com';
    $env['GIT_AUTHOR_DATE'] = $env['GIT_COMMITTER_DATE'] = $date;
    $env['GIT_CONFIG_GLOBAL'] = '/dev/null';
    $env['GIT_CONFIG_NOSYSTEM'] = '1';
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot run ' . implode(' ', $command));
    }

    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (0 !== proc_close($process)) {
        throw new RuntimeException(implode(' ', $command) . ' failed: ' . $stderr);
    }

    return trim($stdout);
}

/**
 * A fixture repository at {origin}/project/{name}.git.
 */
final readonly class FixtureRepo
{
    public string $path;

    public function __construct(string $origin, string $name)
    {
        $this->path = $origin . '/project/' . $name . '.git';
        mkdir($this->path, 0o777, true);
        sh(['git', 'init', '-q', '-b', 'main', '.'], $this->path);
        // Blobless clones over file:// need filter support on the server side.
        sh(['git', 'config', 'uploadpack.allowFilter', 'true'], $this->path);
        sh(['git', 'config', 'uploadpack.allowAnySHA1InWant', 'true'], $this->path);
    }

    /**
     * Writes files and commits them; returns the commit SHA.
     *
     * @param array<string, string> $files
     */
    public function commit(string $message, array $files): string
    {
        foreach ($files as $file => $content) {
            $target = $this->path . '/' . $file;
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0o777, true);
            }

            file_put_contents($target, $content);
            sh(['git', 'add', '--', $file], $this->path);
        }

        sh(['git', 'commit', '-q', '--allow-empty', '-m', $message], $this->path);

        return sh(['git', 'rev-parse', 'HEAD'], $this->path);
    }

    public function tag(string $tag): void
    {
        sh(['git', 'tag', $tag], $this->path);
    }

    public function branch(string $branch, string $from): void
    {
        sh(['git', 'checkout', '-q', '-b', $branch, $from], $this->path);
    }
}

function composerLock(string $twig, string $guzzle = '7.9.0'): string
{
    return json_encode(['packages' => [
        ['name' => 'guzzlehttp/guzzle', 'version' => $guzzle, 'autoload' => ['psr-4' => ['GuzzleHttp\\' => 'src/']]],
        ['name' => 'twig/twig', 'version' => $twig, 'autoload' => ['psr-4' => ['Twig\\' => 'src/']]],
    ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

function coreLibraries(string $ckeditor): string
{
    $out = "drupal.ajax:\n  version: VERSION\n  js:\n    misc/ajax.js: {}\n\n";
    foreach (['ckeditor5', 'ckeditor5.editorClassic'] as $key) {
        $out .= "{$key}:\n  remote: https://github.com/ckeditor/ckeditor5\n  version: \"{$ckeditor}\"\n  license:\n    name: GPL-2.0-or-later\n  js:\n    assets/vendor/ckeditor5/{$key}.js: { minified: true }\n\n";
    }

    return $out;
}

/**
 * Builds the fixture repositories and returns the SHAs that tests expect.
 *
 * @return array<string, string>
 */
function buildFixtures(string $origin): array
{
    $sha = [];

    // Drupal core: 11.4.x and 10.6.x branches.
    $core = new FixtureRepo($origin, 'drupal');
    $core->commit('Initial', [
        'composer.lock' => composerLock('v3.28.0'),
        'core/core.libraries.yml' => coreLibraries('47.6.2'),
        'core/assets/vendor/ckeditor5/ckeditor5.js' => "/* ckeditor 47.6.2 */\n",
        'core/includes/install.core.inc' => "<?php\n// installer\n",
        'core/modules/ckeditor5/ckeditor5.libraries.yml' => "internal.drupal.ckeditor5:\n  dependencies:\n    - core/ckeditor5.editorClassic\n",
    ]);
    $core->commit('Drupal 11.4.6', []);
    $core->tag('11.4.6');
    $core->commit('Back to dev.', []);
    // SA-CORE-2026-013: a CKEditor 5 bump, isolated in its release.
    $sha['core-013'] = $core->commit("fix: SA-CORE-2026-013\n\nBy: reinmar\nBy: longwave", [
        'core/core.libraries.yml' => coreLibraries('47.6.3'),
        'core/assets/vendor/ckeditor5/ckeditor5.js' => "/* ckeditor 47.6.3 */\n",
        'core/tests/Drupal/FunctionalTests/Asset/AssetAggregationAcrossPagesTest.php' => "<?php\n// 47.6.3\n",
    ]);
    $core->commit('Drupal 11.4.7', []);
    $core->tag('11.4.7');
    $core->commit('Back to dev.', []);
    $core->commit('Drupal 11.4.13', []);
    $core->tag('11.4.13');
    $core->commit('Back to dev.', []);
    // SA-CORE-2026-019: bundled with a Twig update and other changes.
    $sha['core-019'] = $core->commit("fix: SA-CORE-2026-019\n\nBy: xjm", [
        'core/includes/install.core.inc' => "<?php\n// installer, fixed\n",
        'core/lib/Drupal/Core/Installer/InstallerAccess.php' => "<?php\n// access\n",
    ]);
    $core->commit('task: #3641267 Update Twig to v3.31.1', ['composer.lock' => composerLock('v3.31.1')]);
    $core->commit('task: #3626105 Release runtime theme registries after destruction', ['core/lib/Drupal/Core/Theme/Registry.php' => "<?php\n"]);
    $core->commit('Drupal 11.4.14', []);
    $core->tag('11.4.14');
    $core->branch('10.6.x', '11.4.13');
    $core->commit('Drupal 10.6.22', []);
    $core->tag('10.6.22');
    $sha['core-019-d10'] = $core->commit('fix: SA-CORE-2026-019', ['core/includes/install.core.inc' => "<?php\n// installer, fixed d10\n"]);
    $core->commit('Drupal 10.6.23', []);
    $core->tag('10.6.23');

    // Webform: 6.2.x and 6.3.x contrib branches whose fixes do not name the SA.
    $webform = new FixtureRepo($origin, 'webform');
    $webform->commit('Initial', ['src/WebformSubmissionAccess.php' => "<?php\n"]);
    $webform->tag('6.2.12');
    $sha['webform-6.2'] = $webform->commit('Issue #3500001: JSON:API exposes admin submission fields', ['src/WebformSubmissionAccess.php' => "<?php\n// fixed\n"]);
    $webform->tag('6.2.13');
    $webform->branch('6.3.x', '6.2.12');
    $webform->tag('6.3.1');
    $webform->commit('Issue #3499999: Fix a typo in the README', ['README.md' => "Webform\n"]);
    $webform->commit('Issue #3500001: JSON:API exposes admin submission fields', ['src/WebformSubmissionAccess.php' => "<?php\n// fixed 6.3\n"]);
    $webform->commit('Issue #3500002: Update the settings form', ['src/Form/WebformAdminConfigForm.php' => "<?php\n"]);
    $webform->tag('6.3.2');

    // Gone module: the first release of a series, so no previous tag exists.
    $gone = new FixtureRepo($origin, 'gone_module');
    $gone->commit('Initial', ['gone_module.module' => "<?php\n"]);
    $gone->tag('7.x-1.0');
    $gone->tag('2.0.0');
    $gone->commit('Issue #3500100: Escape the label', ['gone_module.module' => "<?php\n// escaped\n"]);
    $gone->tag('2.1.0');

    // Legacy contrib tags with a pre-release before the stable release.
    $legacy = new FixtureRepo($origin, 'legacy_module');
    $legacy->commit('Initial', ['legacy_module.module' => "<?php\n"]);
    $legacy->tag('8.x-1.3');
    $legacy->commit('Issue #3400001: New feature', ['src/Feature.php' => "<?php\n"]);
    $legacy->tag('8.x-1.4-rc1');
    $legacy->commit('Issue #3400002: Polish the feature', ['src/Feature.php' => "<?php\n// polished\n"]);
    $legacy->tag('8.x-1.4');
    $sha['legacy-fix'] = $legacy->commit('Issue #3400003: Check access', ['legacy_module.module' => "<?php\n// access\n"]);
    $legacy->tag('8.x-1.5');

    // Risky module: one release per patch viability signal.
    $risky = new FixtureRepo($origin, 'risky_module');
    $risky->commit('Initial', [
        'risky_module.install' => "<?php\n\nfunction risky_module_schema() {\n  return [];\n}\n",
        'config/schema/risky_module.schema.yml' => "risky_module.settings:\n  type: config_object\n",
        'src/Form/SettingsForm.php' => "<?php\n",
    ]);
    $risky->tag('2.0.0');
    $risky->commit('Issue #3600001: Check access and store the owner', [
        'risky_module.install' => "<?php\n\nfunction risky_module_schema() {\n  return ['owner' => []];\n}\n\nfunction risky_module_update_10001() {\n}\n",
        'config/schema/risky_module.schema.yml' => "risky_module.settings:\n  type: config_object\n  mapping:\n    owner:\n      type: string\n",
        'src/Form/SettingsForm.php' => "<?php\n// access\n",
    ]);
    $risky->tag('2.0.1');
    $risky->commit('Issue #3600002: Revoke a permission', [
        'risky_module.post_update.php' => "<?php\n\nfunction risky_module_post_update_revoke_permission(&\$sandbox = NULL) {\n}\n",
        'config/install/risky_module.settings.yml' => "strict: true\n",
    ]);
    $risky->tag('2.0.2');
    $risky->commit('Issue #3600003: Rewrite the access layer', [
        'src/Access/Checker.php' => "<?php\n" . str_repeat("// line\n", 400),
        'tests/src/Kernel/CheckerTest.php' => "<?php\n" . str_repeat("// test\n", 1000),
    ]);
    $risky->tag('2.0.3');
    $risky->commit('Issue #3600004: Remove an old update and change the field schema', [
        'risky_module.install' => "<?php\n\nfunction risky_module_schema() {\n  return ['owner' => []];\n}\n\nfunction risky_module_field_schema() {\n  return ['changed' => TRUE];\n}\n\nfunction &risky_module_update_last_removed() {\n  return 10001;\n}\n",
        'risky_module.info.yml' => "name: Risky\ndependencies:\n  - drupal:options\n",
        'tests/src/Kernel/OnlyTest.php' => "<?php\n",
    ]);
    $risky->tag('2.0.4');
    $risky->commit('Issue #3600005: Add a test', ['tests/src/Kernel/AnotherTest.php' => "<?php\n"]);
    $risky->tag('2.0.5');

    // Named module: two commits name the advisory in a release with other changes.
    $named = new FixtureRepo($origin, 'named_module');
    $named->commit('Initial', ['src/Access.php' => "<?php\n"]);
    $named->tag('3.0.0');
    $sha['named-1'] = $named->commit('Issue #3700001: Check access (SA-CONTRIB-2026-0700)', ['src/Access.php' => "<?php\n// access\n"]);
    $named->commit('Issue #3700002: Update the README', ['README.md' => "Named\n"]);
    $sha['named-2'] = $named->commit("Issue #3700003: Escape the label\n\nFixes SA-CONTRIB-2026-0700.", ['src/Label.php' => "<?php\n"]);
    $named->tag('3.0.1');

    // Broken module: the older release fails after the newer one fills the release cache
    // (its only commit names the advisory and is the root commit, which has no parent to diff).
    $broken = new FixtureRepo($origin, 'broken_module');
    $broken->commit('Initial (SA-CONTRIB-2026-0900)', ['src/Form.php' => "<?php\n"]);
    $broken->tag('0.1.0');
    $broken->tag('2.0.0');
    $broken->commit('Issue #3900001: Check access', ['src/Form.php' => "<?php\n// access\n"]);
    $broken->commit('Issue #3900002: Update the README', ['README.md' => "Broken\n"]);
    $broken->tag('2.0.1');

    // Wide module: an opaque security commit with more files than the cap, and a rename.
    $wide = new FixtureRepo($origin, 'wide_module');
    $wide->commit('Initial', ['src/Old.php' => "<?php\n// old name\n"]);
    $wide->tag('4.0.0');

    $files = ['composer.lock' => "{}\n", 'js/vendor.min.js' => "x\n"];
    for ($i = 1; $i <= 11; ++$i) {
        $files[sprintf('src/Part%02d.php', $i)] = "<?php\n";
        $files[sprintf('tests/src/Kernel/Part%02dTest.php', $i)] = "<?php\n";
    }

    $wide->commit('fix: #186001', $files);
    sh(['git', 'mv', 'src/Old.php', 'src/New.php'], $wide->path);
    $wide->commit('fix: #186002', []);
    $wide->tag('4.0.1');

    return $sha;
}

/**
 * One advisory in the fetch-advisories.php output contract.
 *
 * @param list<array{0: string, 1: string}> $releases version and tag pairs
 * @param array<string, mixed> $overrides
 *
 * @return array<string, mixed>
 */
function advisoryInput(string $id, string $project, array $releases, array $overrides = []): array
{
    $category = str_starts_with($id, 'SA-CORE-') ? 'core' : (str_starts_with($id, 'PSA-') ? 'psa' : 'contrib');

    return [
        'id' => $id,
        'category' => $category,
        'title' => $id,
        'url' => 'https://www.drupal.org/' . strtolower($id),
        'published' => '2026-11-25T17:04:39Z',
        'project' => 'psa' === $category ? null : ['machine_name' => $project, 'title' => $project, 'nid' => '1'],
        'risk' => 'Moderately critical',
        'risk_vector' => null,
        'vulnerability' => 'Access bypass',
        'cves' => [],
        'affected_versions' => null,
        'fixed_releases' => array_map(static fn(array $r): array => ['version' => $r[0], 'tag' => $r[1], 'url' => null], $releases),
        'unsupported' => false,
        'upstream_fix' => [] === $releases ? 'unknown' : 'available',
        'description' => '',
        'solution' => '',
        'links' => [],
        ...$overrides,
    ];
}

/**
 * @param list<array<string, mixed>> $advisories
 */
function fetcherOutput(array $advisories): string
{
    return (string) json_encode(['query' => ['type' => 'id'], 'fallback' => null, 'not_found' => [], 'advisories' => $advisories]);
}

/**
 * @param list<string> $args
 *
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runCli(array $args, string $stdin, string $workspace = WORKSPACE): array
{
    $env = getenv();
    $env['DRUPAL_SECURITY_TRIAGE_GIT_URL'] = 'file://' . ORIGIN;
    $env['DRUPAL_SECURITY_TRIAGE_WORKSPACE'] = $workspace;
    $env['GIT_CONFIG_GLOBAL'] = '/dev/null';
    $env['GIT_CONFIG_NOSYSTEM'] = '1';
    $process = proc_open([PHP_BINARY, SCRIPT, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, sys_get_temp_dir(), $env);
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
 * Resolves one advisory and returns its result.
 *
 * @param array<string, mixed> $advisory
 * @param list<string> $args
 *
 * @return array<string, mixed>
 */
function resolve(array $advisory, array $args = []): array
{
    $output = resolveAll([$advisory], $args);
    check(is_array($output['advisories']) && 1 === count($output['advisories']), 'one advisory result');

    return record($output, 'advisories.0');
}

/**
 * @param list<array<string, mixed>> $advisories
 * @param list<string> $args
 *
 * @return array<string, mixed>
 */
function resolveAll(array $advisories, array $args = []): array
{
    $result = runCli($args, fetcherOutput($advisories));
    check(0 === $result['exit'], 'exit code 0, got ' . $result['exit'] . ': ' . $result['stderr']);
    $data = json_decode($result['stdout'], true);
    check(is_array($data), 'stdout is a JSON object: ' . $result['stdout']);

    /** @var array<string, mixed> $data */
    return $data;
}

/**
 * The value at a dot path, for example "branches.0.url".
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
 * The object at a dot path.
 *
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

/**
 * The releases entry for a key: keys have dots, so at() cannot reach it.
 *
 * @param array<mixed> $output
 *
 * @return array<string, mixed>
 */
function releaseOf(array $output, string $key): array
{
    $releases = record($output, 'releases');
    $release = $releases[$key] ?? null;
    if (!is_array($release)) {
        throw new AssertionError('releases has ' . $key . ': ' . json_encode(array_keys($releases)));
    }

    /** @var array<string, mixed> $release */
    return $release;
}

/**
 * @param array<string, mixed> $result
 *
 * @return list<mixed>
 */
function branchNames(array $result): array
{
    $branches = (array) at($result, 'branches');

    return array_values(array_map(static fn(mixed $branch): mixed => is_array($branch) ? $branch['branch'] ?? null : null, $branches));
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

$root = sys_get_temp_dir() . '/resolve-fixes-test-' . bin2hex(random_bytes(4));
define('ORIGIN', $root . '/origin');
define('WORKSPACE', $root . '/workspace');
$sha = buildFixtures(ORIGIN);
register_shutdown_function(static function () use ($root): void {
    removeTree($root);
});

const GITLAB = 'https://git.drupalcode.org/project/';
$core019 = advisoryInput('SA-CORE-2026-019', 'drupal', [['11.4.14', '11.4.14'], ['10.6.23', '10.6.23'], ['7.105', '7.105']]);

/** @var array<string, callable(): void> $tests */
$tests = [];

$tests['an SA commit in a bundled release resolves to the direct commit URL'] = static function () use ($core019, $sha): void {
    $result = resolve($core019);
    same('resolved', $result['status']);
    $primary = record($result, 'branches.0');
    same('11.4.x', $primary['branch']);
    same(true, $primary['primary']);
    same('11.4.13', $primary['previous_tag']);
    same('commit', $primary['resolution']);
    same(GITLAB . 'drupal/-/commit/' . $sha['core-019'], $primary['url']);
    same(GITLAB . 'drupal/-/compare/11.4.13...11.4.14', $primary['compare_url']);
    same([['sha' => $sha['core-019'], 'title' => 'fix: SA-CORE-2026-019', 'url' => GITLAB . 'drupal/-/commit/' . $sha['core-019']]], $primary['commits']);
    same(3, $primary['release_changes'], 'the release has three changes besides the release commits');
};

$tests['the primary branch is the newest supported branch, other fixed branches follow, and EOL branches are only noted'] = static function () use ($core019, $sha): void {
    $result = resolve($core019);
    same(['11.4.x', '10.6.x', '7.x'], branchNames($result));
    same(GITLAB . 'drupal/-/commit/' . $sha['core-019-d10'], at($result, 'branches.1.url'));
    same(false, at($result, 'branches.1.primary'));
    same(true, at($result, 'branches.2.eol'));
    same('skipped', at($result, 'branches.2.resolution'));
    same(null, at($result, 'branches.2.url'));
};

$tests['the primary branch lists the changed files of the fix with their kind'] = static function () use ($core019): void {
    same([
        ['path' => 'core/includes/install.core.inc', 'kind' => 'source'],
        ['path' => 'core/lib/Drupal/Core/Installer/InstallerAccess.php', 'kind' => 'source'],
    ], at(resolve($core019), 'branches.0.changed_files'));
};

$tests['a bundled release without an SA commit resolves to the tag-to-tag compare URL'] = static function (): void {
    $output = resolveAll([advisoryInput('SA-CONTRIB-2026-0415', 'webform', [['6.2.13', '6.2.13'], ['6.3.2', '6.3.2']])]);
    $result = record($output, 'advisories.0');
    same(['6.3.x', '6.2.x'], branchNames($result));
    $primary = record($result, 'branches.0');
    same('compare', $primary['resolution']);
    same('6.3.1', $primary['previous_tag']);
    same(GITLAB . 'webform/-/compare/6.3.1...6.3.2', $primary['url']);
    same(3, count((array) at(releaseOf($output, 'webform@6.3.1..6.3.2'), 'commits')), 'a compare lists every change of the release');
};

$tests['a release with one change resolves to that commit even when it does not name the SA'] = static function () use ($sha): void {
    $result = resolve(advisoryInput('SA-CONTRIB-2026-0415', 'webform', [['6.2.13', '6.2.13'], ['6.3.2', '6.3.2']]));
    same('commit', at($result, 'branches.1.resolution'));
    same(GITLAB . 'webform/-/commit/' . $sha['webform-6.2'], at($result, 'branches.1.url'));
};

$tests['the first release of a series without an SA commit is unresolved'] = static function (): void {
    $result = resolve(advisoryInput('SA-CONTRIB-2026-0500', 'gone_module', [['2.0.0', '2.0.0'], ['7.x-1.0', '7.x-1.0']]));
    same(['2.0.x', '7.x-1.x'], branchNames($result));
    same('unresolved', at($result, 'branches.0.resolution'));
    same(null, at($result, 'branches.0.previous_tag'));
    same(GITLAB . 'gone_module/-/tree/2.0.0', at($result, 'branches.0.url'));
    same(true, at($result, 'branches.1.eol'));
};

$tests['the first release of a minor version compares against the previous minor version'] = static function (): void {
    $result = resolve(advisoryInput('SA-CONTRIB-2026-0501', 'gone_module', [['2.1.0', '2.1.0']]));
    same('2.0.0', at($result, 'branches.0.previous_tag'));
    same('commit', at($result, 'branches.0.resolution'));
};

$tests['the previous tag is the newest stable release, not a pre-release of an older version'] = static function () use ($sha): void {
    $result = resolve(advisoryInput('SA-CONTRIB-2026-0502', 'legacy_module', [['8.x-1.5', '8.x-1.5']]));
    same('8.x-1.x', at($result, 'branches.0.branch'));
    same('8.x-1.4', at($result, 'branches.0.previous_tag'));
    same(GITLAB . 'legacy_module/-/commit/' . $sha['legacy-fix'], at($result, 'branches.0.url'));
};

$tests['a third-party library bump is detected with its library versions and upstream advisories'] = static function () use ($sha): void {
    $result = resolve(advisoryInput('SA-CORE-2026-013', 'drupal', [['11.4.7', '11.4.7']], [
        'vulnerability' => 'Third-party libraries',
        'links' => [
            'https://github.com/ckeditor/ckeditor5',
            'https://github.com/ckeditor/ckeditor5/security/advisories/GHSA-rh54-vffm-5fvp',
            'https://evil.example.com/security/advisories/GHSA-xxxx-xxxx-xxxx',
            'https://www.drupal.org/project/drupal/releases/11.4.7',
            'https://www.drupal.org/psa-2011-002',
        ],
    ]));
    same(GITLAB . 'drupal/-/commit/' . $sha['core-013'], at($result, 'branches.0.url'));
    same([
        'core_commit_url' => GITLAB . 'drupal/-/commit/' . $sha['core-013'],
        'upstream_advisories' => ['https://github.com/ckeditor/ckeditor5/security/advisories/GHSA-rh54-vffm-5fvp'],
        'libraries' => [[
            'name' => 'ckeditor/ckeditor5',
            'type' => 'asset',
            'from' => '47.6.2',
            'to' => '47.6.3',
            'search' => ['core/ckeditor5', 'core/ckeditor5.editorClassic'],
        ]],
    ], $result['dependency_bump']);
    same([
        ['path' => 'core/assets/vendor/ckeditor5/ckeditor5.js', 'kind' => 'vendored_asset'],
        ['path' => 'core/core.libraries.yml', 'kind' => 'library_definition'],
        ['path' => 'core/tests/Drupal/FunctionalTests/Asset/AssetAggregationAcrossPagesTest.php', 'kind' => 'test'],
    ], at($result, 'branches.0.changed_files'));
};

$tests['a Composer package bump in the fix is detected with its PHP namespaces'] = static function (): void {
    $result = resolve(advisoryInput('SA-CORE-2026-020', 'drupal', [['11.4.14', '11.4.14']], [
        'vulnerability' => 'Third-party libraries',
        'cves' => ['CVE-2026-1111'],
        'description' => 'Drupal core uses the Twig template engine. Twig has released a security update.',
        'links' => ['https://nvd.nist.gov/vuln/detail/CVE-2026-2222'],
    ]));
    // No commit names SA-CORE-2026-020, so the whole bundled release is the fix.
    same('compare', at($result, 'branches.0.resolution'));
    same([
        'core_commit_url' => GITLAB . 'drupal/-/compare/11.4.13...11.4.14',
        'upstream_advisories' => ['https://nvd.nist.gov/vuln/detail/CVE-2026-2222'],
        'libraries' => [[
            'name' => 'twig/twig',
            'type' => 'composer',
            'from' => 'v3.28.0',
            'to' => 'v3.31.1',
            'search' => ['Twig\\'],
        ]],
    ], $result['dependency_bump']);
};

$tests['a bundled release bump of a library that the advisory does not name is not its dependency bump'] = static function (): void {
    $result = resolve(advisoryInput('SA-CORE-2026-022', 'drupal', [['11.4.14', '11.4.14']], [
        'vulnerability' => 'Third-party libraries',
        'description' => 'Drupal core uses the Guzzle HTTP client. Guzzle has released a security update.',
    ]));
    same('compare', at($result, 'branches.0.resolution'));
    same(null, $result['dependency_bump']);
};

$tests['a small source fix is safe to apply as a Composer patch'] = static function () use ($core019): void {
    same(['rating' => 'safe', 'signals' => []], at(resolve($core019), 'branches.0.patch_viability'));
};

$tests['an update hook makes the patch unsafe, and schema changes are named'] = static function (): void {
    same([
        'rating' => 'unsafe',
        'signals' => [
            ['signal' => 'config_schema', 'path' => 'config/schema/risky_module.schema.yml', 'detail' => null],
            ['signal' => 'database_schema', 'path' => 'risky_module.install', 'detail' => 'risky_module_schema'],
            ['signal' => 'update_hook', 'path' => 'risky_module.install', 'detail' => 'risky_module_update_10001'],
        ],
    ], at(resolve(advisoryInput('SA-CONTRIB-2026-0601', 'risky_module', [['2.0.1', '2.0.1']])), 'branches.0.patch_viability'));
};

$tests['a post-update hook and default config make the patch a caution'] = static function (): void {
    same([
        'rating' => 'caution',
        'signals' => [
            ['signal' => 'default_config', 'path' => 'config/install/risky_module.settings.yml', 'detail' => null],
            ['signal' => 'post_update_hook', 'path' => 'risky_module.post_update.php', 'detail' => 'risky_module_post_update_revoke_permission'],
        ],
    ], at(resolve(advisoryInput('SA-CONTRIB-2026-0602', 'risky_module', [['2.0.2', '2.0.2']])), 'branches.0.patch_viability'));
};

$tests['a removed update hook makes the patch unsafe, and a field schema is not the database schema'] = static function (): void {
    same([
        'rating' => 'unsafe',
        'signals' => [
            ['signal' => 'extension_info', 'path' => 'risky_module.info.yml', 'detail' => null],
            ['signal' => 'update_hook', 'path' => 'risky_module.install', 'detail' => 'risky_module_update_10001'],
            ['signal' => 'update_hook', 'path' => 'risky_module.install', 'detail' => 'risky_module_update_last_removed'],
        ],
    ], at(resolve(advisoryInput('SA-CONTRIB-2026-0604', 'risky_module', [['2.0.4', '2.0.4']])), 'branches.0.patch_viability'));
};

$tests['a diff of only tests has no patch to apply'] = static function (): void {
    same(['rating' => 'not_applicable', 'signals' => []], at(resolve(advisoryInput('SA-CONTRIB-2026-0605', 'risky_module', [['2.0.5', '2.0.5']])), 'branches.0.patch_viability'));
};

$tests['a broad change is a caution, and test lines do not count'] = static function (): void {
    same([
        'rating' => 'caution',
        'signals' => [['signal' => 'broad_change', 'path' => null, 'detail' => '1 file(s), 401 changed lines']],
    ], at(resolve(advisoryInput('SA-CONTRIB-2026-0603', 'risky_module', [['2.0.3', '2.0.3']])), 'branches.0.patch_viability'));
};

$tests['a bundled release is a caution until the patch is narrowed to the fix commits'] = static function (): void {
    same(
        ['rating' => 'caution', 'signals' => [['signal' => 'bundled_release', 'path' => null, 'detail' => '3 changes in the release']]],
        at(releaseOf(resolveAll([advisoryInput('SA-CONTRIB-2026-0415', 'webform', [['6.3.2', '6.3.2']])]), 'webform@6.3.1..6.3.2'), 'patch_viability'),
    );
};

$tests['a library update is not a Composer patch'] = static function (): void {
    same(['rating' => 'not_applicable', 'signals' => [
        ['signal' => 'dependency_update', 'path' => 'core/assets/vendor/ckeditor5/ckeditor5.js', 'detail' => null],
        ['signal' => 'dependency_update', 'path' => 'core/core.libraries.yml', 'detail' => null],
    ]], at(resolve(advisoryInput('SA-CORE-2026-013', 'drupal', [['11.4.7', '11.4.7']], ['vulnerability' => 'Third-party libraries'])), 'branches.0.patch_viability'));
};

$tests['a branch without a fix diff has no patch to apply'] = static function () use ($core019): void {
    same(['rating' => 'not_applicable', 'signals' => []], at(resolve(advisoryInput('SA-CONTRIB-2026-0500', 'gone_module', [['2.0.0', '2.0.0']])), 'branches.0.patch_viability'));
    same(['rating' => 'not_applicable', 'signals' => []], at(resolve($core019), 'branches.2.patch_viability'), 'an end-of-life branch');
};

$tests['a symlinked workspace is refused'] = static function () use ($core019): void {
    $link = dirname(WORKSPACE) . '/link';
    symlink(WORKSPACE, $link);
    try {
        $result = runCli([], fetcherOutput([$core019]), $link);
        same(1, $result['exit']);
        check(str_contains($result['stderr'], 'symbolic link'), 'stderr names the symbolic link: ' . $result['stderr']);
    } finally {
        unlink($link);
    }
};

$tests['a source fix is not a dependency bump, even in a release that also bumps a library'] = static function () use ($core019): void {
    same(null, resolve($core019)['dependency_bump']);
};

$tests['a bundled release that bumps a library is not a dependency bump for an advisory of another type'] = static function (): void {
    $result = resolve(advisoryInput('SA-CORE-2026-021', 'drupal', [['11.4.14', '11.4.14']]));
    same('compare', at($result, 'branches.0.resolution'));
    same(null, $result['dependency_bump']);
};

$tests['advisories without an upstream fix are skipped with the reason'] = static function (): void {
    $output = resolveAll([
        advisoryInput('PSA-2026-12-08', '', [], ['upstream_fix' => 'not_applicable']),
        advisoryInput('SA-CONTRIB-2026-371', 'commerce_kbcpaypage', [], ['unsupported' => true, 'upstream_fix' => 'none']),
        advisoryInput('SA-CONTRIB-2026-372', 'webform', []),
    ]);
    same(['skipped', 'skipped', 'skipped'], array_column((array) $output['advisories'], 'status'));
    same(['psa', 'no_upstream_fix', 'no_fixed_release'], array_column((array) $output['advisories'], 'reason'));
};

$tests['--id limits the resolution to the named advisories'] = static function () use ($core019): void {
    $output = resolveAll([$core019, advisoryInput('SA-CONTRIB-2026-0415', 'webform', [['6.2.13', '6.2.13']])], ['--id=sa-contrib-2026-0415']);
    same(['SA-CONTRIB-2026-0415'], array_column((array) $output['advisories'], 'id'));
};

$tests['--id leaves out the releases that only other advisories use'] = static function () use ($core019): void {
    $input = [$core019, advisoryInput('SA-CONTRIB-2026-0415', 'webform', [['6.3.2', '6.3.2']])];
    same(['webform@6.3.1..6.3.2'], array_keys(record(resolveAll($input, ['--id=SA-CONTRIB-2026-0415']), 'releases')));
    $stdout = runCli(['--id=SA-CORE-2026-019'], fetcherOutput($input))['stdout'];
    check(str_contains($stdout, '"releases": {}'), 'an empty releases is an object: ' . $stdout);
};

$tests['an advisory that fails after a release is resolved leaves the release out'] = static function (): void {
    $output = resolveAll([advisoryInput('SA-CONTRIB-2026-0900', 'broken_module', [['2.0.1', '2.0.1'], ['0.1.0', '0.1.0']])]);
    same('error', at($output, 'advisories.0.status'));
    same([], at($output, 'advisories.0.branches'));
    same([], record($output, 'releases'), 'no branch refers to the release');
};

$tests['the clone is blobless, outside the repository, and reused without the network'] = static function () use ($core019): void {
    $output = resolveAll([$core019]);
    $clone = WORKSPACE . '/drupal.git';
    same(WORKSPACE, $output['workspace']);
    same($clone, at($output, 'advisories.0.clone'));
    same('blob:none', sh(['git', 'config', 'remote.origin.partialclonefilter'], $clone));
    same('true', sh(['git', 'rev-parse', '--is-bare-repository'], $clone), 'a bare clone has no working tree to make dirty');

    rename(ORIGIN, ORIGIN . '-offline');

    try {
        same('resolved', resolve($core019)['status'], 'a follow-up run reuses the clone');
    } finally {
        rename(ORIGIN . '-offline', ORIGIN);
    }
};

$tests['a reused clone gets the settings for parallel lazy fetches again'] = static function () use ($core019): void {
    resolve($core019);
    $clone = WORKSPACE . '/drupal.git';
    // A clone of an older resolver version has none of them.
    foreach (['gc.auto', 'maintenance.auto', 'fetch.writeCommitGraph'] as $key) {
        // Exit 5: the key is not set.
        exec('git -C ' . escapeshellarg($clone) . ' config --unset ' . $key, $unused, $exit);
        check(in_array($exit, [0, 5], true), 'git config --unset ' . $key . ' exit ' . $exit);
    }

    resolve($core019);
    same(['0', 'false', 'false'], [
        sh(['git', 'config', 'gc.auto'], $clone),
        sh(['git', 'config', 'maintenance.auto'], $clone),
        sh(['git', 'config', 'fetch.writeCommitGraph'], $clone),
    ]);
};

$tests['a missing tag fetches the clone again'] = static function (): void {
    resolve(advisoryInput('SA-CONTRIB-2026-0415', 'webform', [['6.3.2', '6.3.2']]));
    $repo = ORIGIN . '/project/webform.git';
    sh(['git', 'checkout', '-q', '6.3.x'], $repo);
    sh(['git', 'commit', '-q', '--allow-empty', '-m', 'Issue #3500003: Fix a regression'], $repo);
    sh(['git', 'tag', '6.3.3'], $repo);
    same('commit', at(resolve(advisoryInput('SA-CONTRIB-2026-0416', 'webform', [['6.3.3', '6.3.3']])), 'branches.0.resolution'));
};

$tests['--checkout adds a reusable worktree of the primary fixed tag'] = static function () use ($core019): void {
    $result = resolve($core019, ['--checkout']);
    $worktree = WORKSPACE . '/drupal@11.4.14';
    same($worktree, $result['worktree']);
    same("<?php\n// installer, fixed\n", (string) file_get_contents($worktree . '/core/includes/install.core.inc'));
    same($worktree, resolve($core019, ['--checkout'])['worktree'], 'a second run reuses the worktree');
    same(null, resolve($core019)['worktree'], 'no worktree without --checkout');
};

$tests['input that is not fetch-advisories.php output fails with a usage error'] = static function (): void {
    same(2, runCli([], 'not json')['exit']);
    same(2, runCli(['--bogus'], fetcherOutput([]))['exit']);
};

$tests['advisories that share a bundled release list its changes once, in releases'] = static function (): void {
    $output = resolveAll([
        advisoryInput('SA-CONTRIB-2026-0415', 'webform', [['6.3.2', '6.3.2']]),
        advisoryInput('SA-CONTRIB-2026-0416', 'webform', [['6.3.2', '6.3.2']]),
    ]);
    same(['webform@6.3.1..6.3.2'], array_keys(record($output, 'releases')));
    $release = releaseOf($output, 'webform@6.3.1..6.3.2');
    same('webform', $release['project']);
    same('6.3.1', $release['previous_tag']);
    same('6.3.2', $release['tag']);
    same(GITLAB . 'webform/-/compare/6.3.1...6.3.2', $release['url']);
    same(3, count((array) $release['commits']), 'the release lists every change');
    same(
        ['rating' => 'caution', 'signals' => [['signal' => 'bundled_release', 'path' => null, 'detail' => '3 changes in the release']]],
        $release['patch_viability'],
    );
    foreach (['advisories.0.branches.0', 'advisories.1.branches.0'] as $path) {
        $branch = record($output, $path);
        same('compare', $branch['resolution']);
        same('webform@6.3.1..6.3.2', $branch['release']);
        same(3, $branch['release_changes']);
        same([null, null, null], [$branch['commits'], $branch['changed_files'], $branch['patch_viability']], 'the branch does not copy the release');
    }
};

$tests['the commits that name the advisory stay in its branch, and the release lists every change'] = static function () use ($sha): void {
    $output = resolveAll([
        advisoryInput('SA-CONTRIB-2026-0700', 'named_module', [['3.0.1', '3.0.1']]),
        advisoryInput('SA-CONTRIB-2026-0701', 'named_module', [['3.0.1', '3.0.1']]),
    ]);
    $branch = record($output, 'advisories.0.branches.0');
    same('compare', $branch['resolution']);
    same('named_module@3.0.0..3.0.1', $branch['release']);
    same([$sha['named-2'], $sha['named-1']], array_column((array) $branch['commits'], 'sha'), 'the named commits, newest first');
    same(null, at($output, 'advisories.1.branches.0.commits'), 'an advisory that no commit names reads the release');
    same(3, count((array) at(releaseOf($output, 'named_module@3.0.0..3.0.1'), 'commits')), 'the release keeps every change');
};

$tests['each change of a release lists its files, without vendored assets and lockfiles, up to 20'] = static function (): void {
    $commits = (array) at(releaseOf(resolveAll([advisoryInput('SA-CONTRIB-2026-0800', 'wide_module', [['4.0.1', '4.0.1']])]), 'wide_module@4.0.0..4.0.1'), 'commits');
    $wide = record($commits, '1');
    same('fix: #186001', $wide['title']);
    $expected = [];
    for ($i = 1; $i <= 10; ++$i) {
        $expected[] = sprintf('src/Part%02d.php', $i);
    }

    for ($i = 1; $i <= 10; ++$i) {
        $expected[] = sprintf('tests/src/Kernel/Part%02dTest.php', $i);
    }

    // git sorts the paths: src/Part01..11, then tests/..; the cap keeps the first 20 kept paths.
    $expected = [...array_slice($expected, 0, 10), 'src/Part11.php', ...array_slice($expected, 10, 9)];
    same($expected, $wide['files'], '20 source and test paths');
    same(24, $wide['files_total'], 'every path, before the filter and the cap');
    $rename = record($commits, '0');
    same(['src/New.php', 'src/Old.php'], $rename['files'], 'a rename lists both paths');
    same(2, $rename['files_total']);
};

$tests['every result has the same keys'] = static function () use ($core019): void {
    $keys = ['id', 'project', 'status', 'reason', 'repository', 'clone', 'worktree', 'branches', 'dependency_bump'];
    $output = resolveAll([$core019, advisoryInput('SA-CONTRIB-2026-0415', 'webform', [['6.3.2', '6.3.2']]), advisoryInput('PSA-2026-12-08', '', [], ['upstream_fix' => 'not_applicable'])]);
    same(['workspace', 'releases', 'advisories'], array_keys($output));
    foreach ((array) $output['advisories'] as $result) {
        same($keys, array_keys((array) $result));
    }

    $branchKeys = ['branch', 'tag', 'previous_tag', 'primary', 'eol', 'resolution', 'url', 'compare_url', 'commits', 'release_changes', 'changed_files', 'patch_viability', 'release'];
    same($branchKeys, array_keys((array) at($output, 'advisories.0.branches.0')), 'a commit branch');
    same($branchKeys, array_keys((array) at($output, 'advisories.1.branches.0')), 'a compare branch');
    $release = releaseOf($output, 'webform@6.3.1..6.3.2');
    same(['project', 'previous_tag', 'tag', 'url', 'commits', 'changed_files', 'patch_viability'], array_keys($release));
    same(['sha', 'title', 'url', 'files', 'files_total'], array_keys(record($release, 'commits.0')));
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
