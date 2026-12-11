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
    Usage: php fetch-advisories.php {selector} | php check-exposure.php --project={path} [options]

    Classifies the exposure of one Drupal project to each advisory in the fetch-advisories.php JSON
    on stdin. It reads {path}/composer.lock and the exported config sync YAML. It runs Drush only
    when the project has no config sync directory, or with --live.

    Options:
      --project={path}              The project root: the directory of composer.lock. Required.
      --config-dir={path}           The config sync directory, relative to the project root. Default:
                                    $settings['config_sync_directory'] of sites/default/settings.php,
                                    else config/sync, config/default, or config.
      --live                        Read the extensions and roles from the live database with Drush,
                                    not from config sync.
      --id={advisory-id}            Check only these advisories. Repeat or comma-separate.
      --module={advisory-id}={names}  The modules or themes that hold the vulnerable code, comma-
                                    separated (the last option for an advisory wins), for example a submodule. Default: the project
                                    machine name; Drupal core is active without a module.
      --permission={advisory-id}={permission}  A permission that gates the vulnerable code. Repeat
                                    for each permission.

    Output: one JSON object.
      target       project, name (composer.json), lockfile, lock_content_hash, core_version,
                   config_source (config_sync | drush), config_dir (null for drush),
                   drush_reason (null | no_config_sync | live), profile, registration
                   (user.settings register: admin_only | visitors | visitors_admin_approval).
      advisories   One result per advisory, in input order:
        id, project        The advisory ID and the project machine name.
        package            The Composer package: drupal/core for Drupal core, else drupal/{project}.
        state              not_installed | installed_not_active | active_conditionally_mitigated |
                           active_directly_exposed | null (PSA or no project).
        label              Not Installed | Installed — Not Active | Active — Conditionally Mitigated |
                           Active — Directly Exposed | null.
        reason             null, or why state is null: psa | no_project.
        installed_version  The version in composer.lock, or null.
        version_affected   true or false when affected_versions parses, else null. false means
                           the installed version has the fix: the state shows the exposure before it.
        modules            [{name, type (module|theme), enabled}] from core.extension.
        permissions        [{permission, roles: [{id, label, via (permission|is_admin)}]}].
      The state is active_directly_exposed when an active advisory has no --permission, or the
      anonymous or authenticated role holds one of them; else active_conditionally_mitigated.

    Environment:
      DRUPAL_SECURITY_TRIAGE_DRUSH  The Drush command, split on spaces ("{wrapper} drush"). Default:
                                    {path}/vendor/bin/drush, else drush on the PATH.

    Exit codes: 0 success, 1 config or Drush error (no config sync and no Drush, a --config-dir
    without core.extension.yml, or no user.role.*.yml), 2 usage error.
    TXT;

const MACHINE_NAME_REGEX = '/^[a-z0-9_]+$/';
const OPEN_ROLES = ['anonymous', 'authenticated'];
const LABELS = [
    'not_installed' => 'Not Installed',
    'installed_not_active' => 'Installed — Not Active',
    'active_conditionally_mitigated' => 'Active — Conditionally Mitigated',
    'active_directly_exposed' => 'Active — Directly Exposed',
];
const SETTINGS_FILES = ['web/sites/default/settings.php', 'docroot/sites/default/settings.php', 'html/sites/default/settings.php', 'sites/default/settings.php'];
const CONFIG_DIRS = ['config/sync', 'config/default', 'config'];

final class UsageException extends RuntimeException {}

/**
 * The extensions, roles, and user settings of the target site.
 */
final readonly class SiteConfig
{
    /**
     * @param array<string, mixed> $extension core.extension
     * @param array<string, mixed> $userSettings user.settings
     * @param list<array<string, mixed>> $roles user.role.* in id order
     */
    public function __construct(
        public string $source,
        public ?string $dir,
        public ?string $drushReason,
        public array $extension,
        public array $userSettings,
        public array $roles,
    ) {}

    public function isEnabled(string $type, string $name): bool
    {
        $list = $this->extension[$type] ?? null;

        return is_array($list) && array_key_exists($name, $list);
    }
}

/**
 * @param list<string> $argv
 */
function main(array $argv): int
{
    $project = null;
    $configDir = null;
    $live = false;
    $ids = [];
    $modules = [];
    $permissions = [];
    foreach ($argv as $arg) {
        if ('--help' === $arg) {
            echo USAGE, "\n";

            return 0;
        }

        [$name, $value] = str_contains($arg, '=') ? explode('=', $arg, 2) : [$arg, null];
        match (true) {
            '--live' === $arg => $live = true,
            '--project' === $name && null !== $value => $project = $value,
            '--config-dir' === $name && null !== $value => $configDir = $value,
            '--id' === $name && null !== $value => array_push($ids, ...splitIds($value)),
            '--module' === $name && null !== $value => $modules = [...$modules, ...gateMap($value, true)],
            '--permission' === $name && null !== $value => $permissions = addGates($permissions, gateMap($value, false)),
            default => throw new UsageException('Unknown argument: ' . $arg),
        };
    }

    if (null === $project || '' === $project) {
        throw new UsageException('Give the project root with --project={path}.');
    }

    $root = realpath($project);
    if (false === $root || !is_file($root . '/composer.lock')) {
        throw new UsageException('No composer.lock in the project: ' . $project);
    }

    $input = json_decode((string) stream_get_contents(STDIN), true);
    if (!is_array($input) || !is_array($input['advisories'] ?? null)) {
        throw new UsageException('Pipe the JSON output of fetch-advisories.php to stdin.');
    }

    $lock = readJson($root . '/composer.lock');
    $packages = lockVersions($lock);
    $site = siteConfig($root, $configDir, $live);
    $results = [];
    foreach ($input['advisories'] as $advisory) {
        if (!is_array($advisory)) {
            throw new UsageException('An advisory in the input is not an object.');
        }

        /** @var array<string, mixed> $advisory */
        $id = stringField($advisory, 'id');
        if ([] === $ids || in_array($id, $ids, true)) {
            $results[] = exposure($advisory, $packages, $site, $modules[$id] ?? null, $permissions[$id] ?? []);
        }
    }

    $composer = is_file($root . '/composer.json') ? readJson($root . '/composer.json') : [];
    $target = [
        'project' => $root,
        'name' => nullIfEmpty(stringField($composer, 'name')),
        'lockfile' => $root . '/composer.lock',
        'lock_content_hash' => nullIfEmpty(stringField($lock, 'content-hash')),
        'core_version' => $packages['drupal/core'] ?? null,
        'config_source' => $site->source,
        'config_dir' => $site->dir,
        'drush_reason' => $site->drushReason,
        'profile' => nullIfEmpty(stringField($site->extension, 'profile')),
        'registration' => nullIfEmpty(stringField($site->userSettings, 'register')),
    ];

    echo json_encode(['target' => $target, 'advisories' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";

    return 0;
}

/**
 * @return list<string>
 */
function splitIds(string $value): array
{
    return array_map(strtoupper(...), splitList($value));
}

/**
 * The trimmed, non-empty items of a comma-separated list.
 *
 * @return list<string>
 */
function splitList(string $value): array
{
    return array_values(array_filter(array_map(trim(...), explode(',', $value)), static fn(string $item): bool => '' !== $item));
}

/**
 * @param array<string, list<string>> $gates
 * @param array<string, list<string>> $more
 *
 * @return array<string, list<string>>
 */
function addGates(array $gates, array $more): array
{
    foreach ($more as $id => $values) {
        $gates[$id] = [...$gates[$id] ?? [], ...$values];
    }

    return $gates;
}

/**
 * Parses {advisory-id}={value} into [advisory ID => values]. A module gate is a
 * comma-separated list; a permission is one name and can hold a comma.
 *
 * @return array<string, list<string>>
 */
function gateMap(string $value, bool $list): array
{
    [$id, $gate] = explode('=', $value, 2) + [1 => ''];
    $values = $list ? splitList($gate) : array_values(array_filter([trim($gate)], static fn(string $item): bool => '' !== $item));
    if ('' === trim($id) || [] === $values) {
        throw new UsageException('Write the gate as {advisory-id}={value}: ' . $value);
    }

    return [strtoupper(trim($id)) => $values];
}

/**
 * One result in the output contract. Keep the key order: the tests check it.
 *
 * @param array<string, mixed> $advisory
 * @param array<string, string> $packages
 * @param null|list<string> $modules
 * @param list<string> $permissions
 *
 * @return array<string, mixed>
 */
function exposure(array $advisory, array $packages, SiteConfig $site, ?array $modules, array $permissions): array
{
    $project = is_array($advisory['project'] ?? null) ? stringField($advisory['project'], 'machine_name') : '';
    $core = 'drupal' === $project;
    $result = [
        'id' => stringField($advisory, 'id'),
        'project' => nullIfEmpty($project),
        'package' => null,
        'state' => null,
        'label' => null,
        'reason' => null,
        'installed_version' => null,
        'version_affected' => null,
        'modules' => [],
        'permissions' => [],
    ];
    if ('psa' === stringField($advisory, 'category')) {
        $result['reason'] = 'psa';

        return $result;
    }

    if (1 !== preg_match(MACHINE_NAME_REGEX, $project)) {
        $result['reason'] = 'no_project';

        return $result;
    }

    $package = $core ? 'drupal/core' : 'drupal/' . $project;
    $result['package'] = $package;
    $version = $packages[$package] ?? null;
    if (null === $version) {
        return withState($result, 'not_installed');
    }

    $result['installed_version'] = $version;
    $result['version_affected'] = versionAffected($version, stringField($advisory, 'affected_versions'));
    $names = $modules ?? ($core ? [] : [$project]);
    foreach ($names as $name) {
        $type = !$site->isEnabled('module', $name) && $site->isEnabled('theme', $name) ? 'theme' : 'module';
        $result['modules'][] = ['name' => $name, 'type' => $type, 'enabled' => $site->isEnabled($type, $name)];
    }

    $active = [] === $names || in_array(true, array_column($result['modules'], 'enabled'), true);
    if (!$active) {
        return withState($result, 'installed_not_active');
    }

    $open = false;
    foreach ($permissions as $permission) {
        $roles = rolesWith($site->roles, $permission);
        $result['permissions'][] = ['permission' => $permission, 'roles' => $roles];
        $open = $open || [] !== array_intersect(OPEN_ROLES, array_column($roles, 'id'));
    }

    return withState($result, [] === $permissions || $open ? 'active_directly_exposed' : 'active_conditionally_mitigated');
}

/**
 * @param array<string, mixed> $result
 *
 * @return array<string, mixed>
 */
function withState(array $result, string $state): array
{
    $result['state'] = $state;
    $result['label'] = LABELS[$state];

    return $result;
}

/**
 * The roles that hold a permission, sorted by id. An admin role holds every permission.
 *
 * @param list<array<string, mixed>> $roles
 *
 * @return list<array{id: string, label: string, via: string}>
 */
function rolesWith(array $roles, string $permission): array
{
    $holders = [];
    foreach ($roles as $role) {
        $granted = is_array($role['permissions'] ?? null) && in_array($permission, $role['permissions'], true);
        $admin = true === ($role['is_admin'] ?? false);
        if ($granted || $admin) {
            $holders[] = ['id' => stringField($role, 'id'), 'label' => stringField($role, 'label'), 'via' => $granted ? 'permission' : 'is_admin'];
        }
    }

    usort($holders, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);

    return $holders;
}

/**
 * Package name => version of every locked package, dev packages included.
 *
 * @param array<string, mixed> $lock
 *
 * @return array<string, string>
 */
function lockVersions(array $lock): array
{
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
 * Whether a version matches a Drupal.org affected-versions constraint, for example
 * "<6.2.13 || >=6.3.0 <6.3.2". null when either does not parse.
 */
function versionAffected(string $version, string $constraint): ?bool
{
    $installed = normalizeVersion($version);
    if (null === $installed || '' === trim($constraint)) {
        return null;
    }

    $affected = false;
    foreach (explode('||', $constraint) as $alternative) {
        $terms = preg_split('/[\s,]+/', trim((string) preg_replace('/(<=|>=|!=|==|<|>|=)\s+/', '$1', $alternative)), -1, PREG_SPLIT_NO_EMPTY);
        if (false === $terms || [] === $terms) {
            return null;
        }

        $matches = true;
        foreach ($terms as $term) {
            if (1 !== preg_match('/^(<=|>=|!=|==|<|>|=)?(.+)$/', $term, $match) || null === ($bound = normalizeVersion($match[2]))) {
                return null;
            }

            $operator = '' === $match[1] ? '==' : $match[1];
            $matches = $matches && version_compare($installed, $bound, $operator);
        }

        $affected = $affected || $matches;
    }

    return $affected;
}

/**
 * A version that version_compare() orders, or null for a dev version.
 * Legacy contrib versions drop the core prefix: 8.x-3.14 is 3.14.0.
 */
function normalizeVersion(string $version): ?string
{
    $version = (string) preg_replace('/^v|^\d+\.x-/i', '', trim($version));
    if (1 !== preg_match('/^(\d+(?:\.\d+){0,2})(-?(?:alpha|beta|rc)\d*)?$/i', $version, $match)) {
        return null;
    }

    $parts = explode('.', $match[1]);

    return implode('.', array_pad($parts, 3, '0')) . ($match[2] ?? '');
}

function siteConfig(string $root, ?string $configDir, bool $live): SiteConfig
{
    $dir = $live ? null : configSyncDir($root, $configDir);
    if (null !== $dir) {
        $roles = [];
        $files = glob($dir . '/user.role.*.yml');
        if (false === $files || [] === $files) {
            throw new RuntimeException('The config sync directory has no user.role.*.yml, so the roles cannot be verified: ' . $dir);
        }

        sort($files);
        foreach ($files as $file) {
            $roles[] = readYaml($file);
        }

        return new SiteConfig('config_sync', $dir, null, readYaml($dir . '/core.extension.yml'), is_file($dir . '/user.settings.yml') ? readYaml($dir . '/user.settings.yml') : [], $roles);
    }

    if (null !== $configDir && !$live) {
        throw new RuntimeException('No core.extension.yml in the config dir: ' . $configDir);
    }

    $drush = new Drush($root);
    if (!$drush->available()) {
        throw new RuntimeException($live
            ? 'Drush is not available for --live. Set DRUPAL_SECURITY_TRIAGE_DRUSH.'
            : 'The project has no config sync directory and Drush is not available. Export the config, give --config-dir, or set DRUPAL_SECURITY_TRIAGE_DRUSH.');
    }

    $roles = [];
    $ids = array_keys($drush->json('role:list'));
    sort($ids);
    foreach ($ids as $id) {
        if (is_string($id) && 1 === preg_match(MACHINE_NAME_REGEX, $id)) {
            $roles[] = $drush->json('config:get', 'user.role.' . $id);
        }
    }

    return new SiteConfig('drush', null, $live ? 'live' : 'no_config_sync', $drush->json('config:get', 'core.extension'), $drush->json('config:get', 'user.settings'), $roles);
}

/**
 * The config sync directory: the option, settings.php, or a common path. null when none
 * holds core.extension.yml.
 */
function configSyncDir(string $root, ?string $option): ?string
{
    $candidates = [];
    if (null !== $option) {
        $candidates[] = str_starts_with($option, '/') ? $option : $root . '/' . $option;
    } else {
        foreach (SETTINGS_FILES as $settings) {
            $path = settingsSyncDir($root . '/' . $settings);
            if (null !== $path) {
                // Drupal resolves a relative path from the docroot, two levels above sites/default.
                $candidates[] = str_starts_with($path, '/') ? $path : dirname($root . '/' . $settings, 3) . '/' . $path;
            }
        }

        foreach (CONFIG_DIRS as $dir) {
            $candidates[] = $root . '/' . $dir;
        }
    }

    foreach ($candidates as $candidate) {
        $path = realpath($candidate);
        if (false !== $path && is_file($path . '/core.extension.yml')) {
            return $path;
        }
    }

    return null;
}

/**
 * The last literal $settings['config_sync_directory'] of a settings.php, as
 * PHP runs it: comments are skipped. null for a computed path
 * ($app_root . '/../config'): the common paths and Drush cover it.
 */
function settingsSyncDir(string $file): ?string
{
    if (!is_file($file)) {
        return null;
    }

    $code = '';
    foreach (token_get_all((string) file_get_contents($file)) as $token) {
        if (!is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $code .= is_array($token) ? $token[1] : $token;
        }
    }

    $count = preg_match_all('/\$settings\s*\[\s*[\'"]config_sync_directory[\'"]\s*\]\s*=\s*([\'"])([^\'"]+)\1\s*;/', $code, $matches);

    return false === $count || 0 === $count ? null : $matches[2][$count - 1];
}

/**
 * Reads a Drupal config export. Supports what the config exporter writes for
 * core.extension, user.settings, and user.role.*: top-level scalars, and one
 * level of map or list below them. Deeper levels are skipped.
 *
 * @return array<string, mixed>
 */
function readYaml(string $file): array
{
    $lines = file($file, FILE_IGNORE_NEW_LINES);
    if (false === $lines) {
        throw new RuntimeException('Cannot read ' . $file);
    }

    $data = [];
    /** @var array<string, array<int|string, mixed>> $nested */
    $nested = [];
    $parent = null;
    foreach ($lines as $line) {
        $line = rtrim($line, "\r");
        if ('' === trim($line) || str_starts_with(ltrim($line), '#')) {
            continue;
        }

        if (1 === preg_match('/^([^\s:][^:]*):(?:\s+(.*))?$/', $line, $match)) {
            $parent = null;
            $value = trim($match[2] ?? '');
            if ('' === $value) {
                $parent = $match[1];
                $nested[$parent] = [];
            } else {
                $data[$match[1]] = yamlScalar($value);
            }
        } elseif (null !== $parent && 1 === preg_match('/^  - (.*)$/', $line, $match)) {
            $nested[$parent][] = yamlScalar($match[1]);
        } elseif (null !== $parent && 1 === preg_match('/^  ([^\s:\'"][^:]*|\'[^\']*\'|"[^"]*"):(?:\s+(.*))?$/', $line, $match)) {
            $nested[$parent][yamlKey($match[1])] = yamlScalar(trim($match[2] ?? ''));
        }
    }

    foreach ($nested as $key => $value) {
        $data[$key] = $value;
    }

    return $data;
}

function yamlKey(string $key): string
{
    $value = yamlScalar($key);

    return is_scalar($value) ? (string) $value : $key;
}

function yamlScalar(string $value): mixed
{
    return match (true) {
        '{  }' === $value || '{}' === $value || '[]' === $value => [],
        'true' === $value => true,
        'false' === $value => false,
        'null' === $value || '~' === $value || '' === $value => null,
        1 === preg_match('/^-?\d+$/', $value) => (int) $value,
        1 === preg_match("/^'(.*)'$/", $value, $match) => str_replace("''", "'", $match[1]),
        1 === preg_match('/^"(.*)"$/', $value, $match) => stripcslashes($match[1]),
        default => $value,
    };
}

/**
 * @return array<string, mixed>
 */
function readJson(string $file): array
{
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) {
        throw new UsageException('Not a JSON object: ' . $file);
    }

    /** @var array<string, mixed> $data */
    return $data;
}

/**
 * Runs Drush in the project root and decodes its JSON output.
 */
final readonly class Drush
{
    /** @var list<string> */
    private array $command;

    public function __construct(private string $root)
    {
        $configured = getenv('DRUPAL_SECURITY_TRIAGE_DRUSH');
        if (is_string($configured) && '' !== trim($configured)) {
            $this->command = array_values(array_filter(explode(' ', trim($configured)), static fn(string $part): bool => '' !== $part));
        } elseif (is_file($root . '/vendor/bin/drush')) {
            $this->command = [$root . '/vendor/bin/drush'];
        } else {
            $this->command = ['drush'];
        }
    }

    public function available(): bool
    {
        $binary = $this->command[0] ?? '';
        if (str_contains($binary, '/')) {
            return is_file($binary) && is_executable($binary);
        }

        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ('' !== $dir && is_file($dir . '/' . $binary) && is_executable($dir . '/' . $binary)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function json(string ...$args): array
    {
        $command = [...$this->command, ...array_values($args), '--format=json'];
        // stderr goes to a file: a full stderr pipe would block Drush while stdout is read.
        $errors = tmpfile();
        if (false === $errors) {
            throw new RuntimeException('Cannot create a temporary file for the Drush errors.');
        }

        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $errors], $pipes, $this->root);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot run Drush.');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        rewind($errors);
        $stderr = (string) stream_get_contents($errors);
        fclose($errors);
        if (0 !== $exit) {
            throw new RuntimeException('drush ' . implode(' ', $args) . ' failed: ' . substr(trim($stderr), -2000));
        }

        $data = json_decode($stdout, true);
        if (!is_array($data)) {
            throw new RuntimeException('drush ' . implode(' ', $args) . ' did not print a JSON object.');
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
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
