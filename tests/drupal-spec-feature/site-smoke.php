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

// Manual end-to-end check of drupal-spec-feature's inventory.php against a real Drupal
// site. It needs Composer and the network, so CI does not run it (the name does not end
// in -test.php). Run it after you change inventory.php or the fixture site, and before
// a release:
//
//   php tests/drupal-spec-feature/site-smoke.php [--update] [--keep]
//
// Shared fixture coupling: this script reuses tests/drupal-discover-features/site/ as
// its fixture site alongside tests/drupal-discover-features/site-smoke.php. Whenever you
// change the shared fixture site, run both smoke scripts and update both committed
// expected snapshots.
//
// It copies the shared site/ to a temporary folder, runs composer install, installs
// Drupal from the committed config (SQLite), runs drupal-spec-feature's inventory.php
// via both file argument and stdin piping, compares against inventory.expected.json, and
// asserts overlapping-field parity with drupal-discover-features's inventory.php.

namespace DrupalSpecFeature\SiteSmoke;

use RuntimeException;

const SITE = __DIR__ . '/../drupal-discover-features/site';
const EXPECTED = __DIR__ . '/inventory.expected.json';
const SPEC_INVENTORY = __DIR__ . '/../../skills/drupal/drupal-spec-feature/scripts/inventory.php';
const DISCOVER_INVENTORY = __DIR__ . '/../../skills/drupal/drupal-discover-features/scripts/inventory.php';

/**
 * @param list<string> $command
 */
function run(array $command, string $cwd, string $stdin = ''): string
{
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot run ' . implode(' ', $command));
    }

    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (0 !== proc_close($process)) {
        throw new RuntimeException(implode(' ', $command) . " failed:\n" . substr($stderr, -3000));
    }

    return $stdout;
}

function copyTree(string $from, string $to): void
{
    if (SITE . '/vendor' === $from) {
        return;
    }

    if (is_dir($from)) {
        if (!is_dir($to) && !mkdir($to, 0o777, true)) {
            throw new RuntimeException('Cannot create ' . $to);
        }

        foreach (array_diff((array) scandir($from), ['.', '..']) as $entry) {
            copyTree($from . '/' . $entry, $to . '/' . $entry);
        }
    } elseif (!copy($from, $to)) {
        throw new RuntimeException('Cannot copy ' . $from);
    }
}

function removeTree(string $path): void
{
    if (is_dir($path) && !is_link($path)) {
        chmod($path, 0o755);
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            removeTree($path . '/' . $entry);
        }

        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}

/**
 * @param array<string, mixed> $inventory
 *
 * @return array<string, mixed>
 */
function normalize(array $inventory): array
{
    unset($inventory['drupal']);

    return $inventory;
}

/**
 * @param list<string> $keys
 *
 * @return list<array<string, mixed>>
 */
function projectRows(mixed $rows, array $keys): array
{
    $projected = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        if (!is_array($row)) {
            continue;
        }

        $item = [];
        foreach ($keys as $key) {
            $item[$key] = $row[$key] ?? null;
        }

        $projected[] = $item;
    }

    return $projected;
}

/**
 * Projects overlapping fields from drupal-spec-feature inventory to match drupal-discover-features.
 *
 * @param array<string, mixed> $spec
 * @param array<string, mixed> $discover
 */
function assertDiscoverParity(array $spec, array $discover): void
{
    foreach (['drupal', 'extensions', 'config_splits', 'route_paths', 'config_names', 'config_drift', 'workflows', 'roles', 'warnings'] as $key) {
        if (($spec[$key] ?? null) !== ($discover[$key] ?? null)) {
            throw new RuntimeException('Parity mismatch with drupal-discover-features on top-level key: ' . $key);
        }
    }

    $specEntityTypes = projectRows($spec['entity_types'] ?? null, ['id', 'label', 'group', 'provider', 'bundle_of', 'bundle_entity_type', 'admin_permission']);
    if ($specEntityTypes !== ($discover['entity_types'] ?? null)) {
        throw new RuntimeException('Parity mismatch with drupal-discover-features on entity_types');
    }

    $specBundles = [];
    foreach (is_array($spec['bundles'] ?? null) ? $spec['bundles'] : [] as $bundle) {
        if (!is_array($bundle)) {
            continue;
        }

        $specBundles[] = [
            'entity_type' => $bundle['entity_type'] ?? null,
            'bundle' => $bundle['bundle'] ?? null,
            'label' => $bundle['label'] ?? null,
            'provider' => $bundle['provider'] ?? null,
            'config' => $bundle['config'] ?? null,
            'fields' => projectRows($bundle['fields'] ?? null, ['name', 'type', 'target_type', 'provider']),
            'workflow' => $bundle['workflow'] ?? null,
        ];
    }

    if ($specBundles !== ($discover['bundles'] ?? null)) {
        throw new RuntimeException('Parity mismatch with drupal-discover-features on bundles');
    }

    $themeNames = [];
    $extensions = is_array($spec['extensions'] ?? null) ? $spec['extensions'] : [];
    foreach (is_array($extensions['custom'] ?? null) ? $extensions['custom'] : [] as $ext) {
        if (is_array($ext) && 'theme' === ($ext['type'] ?? null) && is_string($ext['name'] ?? null)) {
            $themeNames[$ext['name']] = true;
        }
    }

    $specCustom = [];
    foreach (is_array($spec['custom'] ?? null) ? $spec['custom'] : [] as $entry) {
        if (!is_array($entry)) {
            continue;
        }

        $plugins = [];
        foreach (is_array($entry['plugins'] ?? null) ? $entry['plugins'] : [] as $manager => $items) {
            if (!is_array($items)) {
                continue;
            }

            $plugins[$manager] = array_values(array_map(
                static fn(mixed $item): mixed => is_array($item) ? ($item['id'] ?? null) : null,
                $items
            ));
        }

        $name = is_string($entry['name'] ?? null) ? $entry['name'] : '';
        $projected = [
            'name' => $entry['name'] ?? null,
            'routes' => projectRows($entry['routes'] ?? null, ['name', 'path', 'access']),
            'permissions' => $entry['permissions'] ?? null,
            'hooks' => $entry['hooks'] ?? null,
            'event_listeners' => $entry['event_listeners'] ?? null,
            'plugins' => $plugins,
            'services' => $entry['services'] ?? null,
            'config_entities' => $entry['config_entities'] ?? null,
            'config_ignore' => $entry['config_ignore'] ?? null,
        ];
        if (isset($themeNames[$name])) {
            unset($projected['hooks']);
        }

        $specCustom[] = $projected;
    }

    $discoverCustom = [];
    foreach (is_array($discover['custom'] ?? null) ? $discover['custom'] : [] as $entry) {
        if (!is_array($entry)) {
            continue;
        }

        $name = is_string($entry['name'] ?? null) ? $entry['name'] : '';
        if (isset($themeNames[$name])) {
            // drupal-spec-feature collects theme hooks from theme_hook_list; drupal-discover-features does not.
            unset($entry['hooks']);
        }

        $discoverCustom[] = $entry;
    }

    if ($specCustom !== $discoverCustom) {
        throw new RuntimeException('Parity mismatch with drupal-discover-features on custom');
    }
}

function main(bool $update, bool $keep): int
{
    $composer = getenv('COMPOSER_BINARY');
    $composer = is_string($composer) && '' !== $composer ? $composer : 'composer';

    $root = sys_get_temp_dir() . '/drupal-spec-feature-site-' . bin2hex(random_bytes(4));
    copyTree(SITE, $root);
    try {
        echo "Building the site in {$root}\n";
        run([$composer, 'install', '--no-interaction', '--no-progress'], $root);
        $drush = $root . '/vendor/bin/drush';
        $settings = $root . '/web/sites/default/settings.php';
        if (!copy($root . '/web/sites/default/default.settings.php', $settings)) {
            throw new RuntimeException('Cannot write ' . $settings);
        }

        file_put_contents($settings, "\n\$settings['config_sync_directory'] = '../config/sync';\n", FILE_APPEND);
        run([$drush, 'site:install', '--existing-config', '--db-url=sqlite://sites/default/files/.ht.sqlite', '--yes'], $root);
        run([$drush, 'config:import', '--yes'], $root);

        // Verify both file-argument and stdin-piping invocations produce identical output.
        $fileOutput = run([$drush, 'php:script', SPEC_INVENTORY], $root);
        $stdinScript = (string) preg_replace('/^<\?php\s*/', '', (string) file_get_contents(SPEC_INVENTORY));
        $stdinOutput = run([$drush, 'php:script', '-'], $root, $stdinScript);
        if ($fileOutput !== $stdinOutput) {
            throw new RuntimeException('File-argument and stdin-piping outputs differ.');
        }

        echo "ok - file-argument and stdin-piping outputs match\n";

        $inventory = json_decode($fileOutput, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($inventory)) {
            throw new RuntimeException('inventory.php did not print a JSON object.');
        }

        /** @var array<string, mixed> $inventory */
        $drift = $inventory['config_drift'] ?? null;
        if ($drift !== ['only_active' => [], 'only_sync' => [], 'different' => []]) {
            throw new RuntimeException('The site differs from site/config/sync: ' . json_encode($drift));
        }

        $discoverOutput = run([$drush, 'php:script', DISCOVER_INVENTORY], $root);
        $discoverInventory = json_decode($discoverOutput, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($discoverInventory)) {
            throw new RuntimeException('drupal-discover-features inventory.php did not print a JSON object.');
        }

        /** @var array<string, mixed> $discoverInventory */
        assertDiscoverParity($inventory, $discoverInventory);
        echo "ok - overlapping fields match drupal-discover-features\n";

        $actual = json_encode(normalize($inventory), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if ($update) {
            file_put_contents(EXPECTED, $actual);
            echo "Wrote inventory.expected.json\n";

            return 0;
        }

        $expected = is_file(EXPECTED) ? (string) file_get_contents(EXPECTED) : '';
        if ($expected !== $actual) {
            $file = $root . '.inventory.json';
            file_put_contents($file, $actual);
            echo "not ok - the inventory differs from inventory.expected.json\n  diff -u tests/drupal-spec-feature/inventory.expected.json {$file}\n";

            return 1;
        }

        echo "ok - the inventory matches inventory.expected.json\n";

        chmod(dirname($settings), 0o755);
        chmod($settings, 0o644);
        $settingsContent = (string) file_get_contents($settings);
        file_put_contents($settings, str_replace("'../config/sync'", "'../config/missing'", $settingsContent));

        $noSyncOutput = run([$drush, 'php:script', SPEC_INVENTORY], $root);
        $noSyncInventory = json_decode($noSyncOutput, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($noSyncInventory)) {
            throw new RuntimeException('inventory.php did not print a JSON object without config_sync.');
        }

        if (!array_key_exists('config_drift', $noSyncInventory) || null !== $noSyncInventory['config_drift']) {
            throw new RuntimeException('Expected null config_drift when config_sync_directory is missing.');
        }

        echo "ok - the inventory works when config_sync is missing\n";

        return 0;
    } finally {
        if ($keep) {
            echo "The site is in {$root}\n";
        } else {
            removeTree($root);
        }
    }
}

$cliArgs = is_array($_SERVER['argv'] ?? null) ? array_values(array_filter(array_slice($_SERVER['argv'], 1), is_string(...))) : [];
$unknown = array_diff($cliArgs, ['--update', '--keep']);
if ([] !== $unknown) {
    fwrite(STDERR, 'Unknown argument: ' . implode(' ', $unknown) . "\n");
    exit(2);
}

exit(main(in_array('--update', $cliArgs, true), in_array('--keep', $cliArgs, true)));
