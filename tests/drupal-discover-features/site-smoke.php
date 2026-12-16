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

// Manual end-to-end check of inventory.php against a real Drupal site. It needs Composer
// and the network, so CI does not run it (the name does not end in -test.php). Run it
// after you change inventory.php or the fixture site, and before a release:
//
//   php tests/drupal-discover-features/site-smoke.php [--update] [--keep]
//
// Shared fixture coupling: tests/drupal-discover-features/site/ is shared with
// tests/drupal-spec-feature/site-smoke.php. Whenever you change the fixture site, run
// both smoke scripts and update both committed expected snapshots.
//
// It copies site/ to a temporary folder, runs composer install, installs Drupal from the
// committed config (SQLite), and runs inventory.php through Drush. It compares the output
// with inventory.expected.json; --update writes the output there instead. --keep prints
// the site folder and leaves it, so you can change the site and export its config.
//
// The fixture covers: a custom content entity type with base fields and a bundle entity
// type, attribute hooks and plugins, a procedural hook, dynamic routes and permissions,
// _permission, _custom_access, _role, and _entity_access routes, an event subscriber,
// a node bundle with fields, a paragraph type, a vocabulary and an ECK bundle without
// fields, a workflow, a custom role, and an active config split.

namespace DrupalDiscoverFeatures\SiteSmoke;

use RuntimeException;

const SITE = __DIR__ . '/site';
const EXPECTED = __DIR__ . '/inventory.expected.json';
const INVENTORY = __DIR__ . '/../../skills/drupal/drupal-discover-features/scripts/inventory.php';
const FRONTIER = __DIR__ . '/../../skills/drupal/drupal-discover-features/scripts/frontier.php';

/**
 * Runs a command in a folder, and returns its stdout. Throws when it fails.
 *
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
        // The Drupal code for PHPStan: composer install makes a full copy.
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
        // Drupal makes sites/default read-only.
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
 * Makes the inventory independent of the folder and the PHP version that built it.
 *
 * @param array<string, mixed> $inventory
 *
 * @return array<string, mixed>
 */
function normalize(array $inventory): array
{
    unset($inventory['drupal']);

    return $inventory;
}

function main(bool $update, bool $keep): int
{
    $composer = getenv('COMPOSER_BINARY');
    $composer = is_string($composer) && '' !== $composer ? $composer : 'composer';
    $root = sys_get_temp_dir() . '/drupal-discover-features-site-' . bin2hex(random_bytes(4));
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
        // The installer imports config before config_split runs: a second import enables
        // the modules of the active splits, as on a deployment.
        run([$drush, 'config:import', '--yes'], $root);

        $output = run([$drush, 'php:script', INVENTORY], $root);
        $inventory = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($inventory)) {
            throw new RuntimeException('inventory.php did not print a JSON object.');
        }

        /** @var array<string, mixed> $inventory */
        $drift = $inventory['config_drift'] ?? null;
        if ($drift !== ['only_active' => [], 'only_sync' => [], 'different' => []]) {
            throw new RuntimeException('The site differs from site/config/sync: ' . json_encode($drift));
        }

        $actual = json_encode(normalize($inventory), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        run([PHP_BINARY, FRONTIER], __DIR__, $actual);
        if ($update) {
            file_put_contents(EXPECTED, $actual);
            echo "Wrote inventory.expected.json\n";

            return 0;
        }

        $expected = is_file(EXPECTED) ? (string) file_get_contents(EXPECTED) : '';
        if ($expected !== $actual) {
            $file = $root . '.inventory.json';
            file_put_contents($file, $actual);
            echo "not ok - the inventory differs from inventory.expected.json\n  diff -u tests/drupal-discover-features/inventory.expected.json {$file}\n";

            return 1;
        }

        echo "ok - the inventory matches inventory.expected.json\n";

        // Verify inventory.php when config_sync_directory does not exist (config_drift === null).
        chmod(dirname($settings), 0o755);
        chmod($settings, 0o644);
        $settingsContent = (string) file_get_contents($settings);
        file_put_contents($settings, str_replace("'../config/sync'", "'../config/missing'", $settingsContent));

        $noSyncOutput = run([$drush, 'php:script', INVENTORY], $root);
        $noSyncInventory = json_decode($noSyncOutput, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($noSyncInventory)) {
            throw new RuntimeException('inventory.php did not print a JSON object without config_sync.');
        }

        if (!array_key_exists('config_drift', $noSyncInventory) || null !== $noSyncInventory['config_drift']) {
            throw new RuntimeException('Expected null config_drift when config_sync_directory is missing.');
        }

        if ($noSyncInventory['extensions'] !== $inventory['extensions']) {
            throw new RuntimeException('extensions (including contrib configs/config_entities/access) changed when config_sync_directory was missing.');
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
