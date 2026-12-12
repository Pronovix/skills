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

// Offline CLI tests for frontier.php. The input is inventory.expected.json, the real
// inventory of the fixture site that site-smoke.php builds.
// Run: php tests/drupal-discover-features/frontier-test.php

namespace DrupalDiscoverFeatures\FrontierTest;

use AssertionError;
use RuntimeException;
use Throwable;

const SCRIPT = __DIR__ . '/../../skills/drupal/drupal-discover-features/scripts/frontier.php';
const INVENTORY = __DIR__ . '/inventory.expected.json';

/**
 * @param list<string> $args
 *
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runCli(array $args, ?string $stdin = null): array
{
    $process = proc_open([PHP_BINARY, SCRIPT, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot run frontier.php.');
    }

    fwrite($pipes[0], $stdin ?? (string) file_get_contents(INVENTORY));
    fclose($pipes[0]);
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
function frontier(array $args = []): array
{
    $result = runCli($args);
    same(0, $result['exit'], $result['stderr']);
    $data = json_decode($result['stdout'], true);
    if (!is_array($data)) {
        throw new AssertionError('Not a JSON object: ' . $result['stdout']);
    }

    /** @var array<string, mixed> $data */
    return $data;
}

/**
 * @param array<mixed> $data
 */
function at(array $data, string $path): mixed
{
    $value = $data;
    foreach (explode('.', $path) as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) {
            return null;
        }

        $value = $value[$key];
    }

    return $value;
}

/**
 * The status of each item, keyed by item key.
 *
 * @param array<string, mixed> $data
 *
 * @return array<string, mixed>
 */
function statuses(array $data): array
{
    $statuses = [];
    foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
        if (is_array($item) && is_string($item['key'] ?? null)) {
            $statuses[$item['key']] = $item['status'] ?? null;
        }
    }

    return $statuses;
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

define(__NAMESPACE__ . '\TMP', sys_get_temp_dir() . '/frontier-test-' . bin2hex(random_bytes(4)));
mkdir(TMP, 0o700, true);
register_shutdown_function(static function (): void {
    removeTree(TMP);
});

/**
 * Writes a file into the temporary folder, and returns its path.
 */
function write(string $name, string $content): string
{
    file_put_contents(TMP . '/' . $name, $content);

    return TMP . '/' . $name;
}

const CATALOG = <<<'MD'
    # Product Feature Catalog

    The `ACME API` serves partners. This prose token is not a backing token: `node.type.retired`.

    | Term | Definition | System Backing |
    |:-----|:-----------|:---------------|
    | **API Product** | A product. | `node.type.api_product` |
    | **Subscription** | A plan. | `acme_subscription`, `acme_api.type.*` |
    | **Gadget** | A device. | `eck.eck_type.thing.gone` |

    ### Interactive Personas
    - **Partner**: Uses the API. *(System representation: `user.role.partner`, `access acme api`)*

    ### 1. [Partner API](./partner-api.md)
    - **Discovery Footprint**: `acme_api`, `paragraphs`, `/api/products`, `/api/*`, `/old/path`, `field_plan`, `workflows.workflow.editorial`, `hook_node_access`
    MD;

/** @var array<string, callable(): void> $tests */
$tests = [];

$tests['without a catalog, every item is on the frontier'] = static function (): void {
    $data = frontier();
    same(['custom' => 3, 'contrib' => 4, 'bundles' => 8, 'roles' => 3, 'workflows' => 1, 'items' => 19, 'mapped' => 0, 'excluded' => 0, 'unmapped' => 19], $data['counts'], 'counts');
    same(['acme_api', 'acme_theme', 'acme_tools'], at($data, 'batches.0'), 'one batch of the unmapped extensions');
    same(['extension:acme_tools'], $data['local'], 'the custom module of the active split');
    same(['only_active' => [], 'only_sync' => [], 'different' => []], $data['config_drift'], 'drift passes through');
};

$tests['catalog tokens map items by config name, machine name, alias, and glob'] = static function (): void {
    $data = frontier(['--index=' . write('INDEX.md', CATALOG)]);
    $statuses = statuses($data);
    same('mapped', $statuses['bundle:node.api_product'] ?? null, 'bundle by config name');
    same('mapped', $statuses['bundle:acme_subscription.basic'] ?? null, 'bundle by its config name glob');
    same('mapped', $statuses['extension:acme_api'] ?? null, 'custom extension');
    same('mapped', $statuses['contrib:paragraphs'] ?? null, 'contrib project');
    same('mapped', $statuses['role:partner'] ?? null, 'role by config name');
    same('mapped', $statuses['workflow:editorial'] ?? null, 'workflow by config name');
    same('unmapped', $statuses['bundle:thing.gadget'] ?? null, 'a token that names another bundle');
    same(['extension:acme_theme', 'extension:acme_tools'], array_values(array_filter(is_array($data['frontier']) ? $data['frontier'] : [], static fn(mixed $key): bool => is_string($key) && str_starts_with($key, 'extension:'))), 'unmapped extensions');
    same([['acme_theme', 'acme_tools']], $data['batches'], 'frontier batches skip mapped extensions');
};

$tests['the ID of an entity type without bundles maps its bundle item'] = static function (): void {
    $index = write('INDEX.md', "| Term | Definition | System Backing |\n|:--|:--|:--|\n| **Sync Log** | A log. | `acme_sync_log`, `acme_subscription` |\n");
    $statuses = statuses(frontier(['--index=' . $index]));
    same('mapped', $statuses['bundle:acme_sync_log.acme_sync_log'] ?? null, 'entity type ID without bundles');
    same('unmapped', $statuses['bundle:acme_subscription.basic'] ?? null, 'the ID of an entity type with bundles maps no bundle');
    same('unmapped', $statuses['bundle:acme_subscription.premium'] ?? null, 'the ID of an entity type with bundles maps no bundle, second bundle');
};

$tests['dangling tokens are drift candidates from the backing fields only'] = static function (): void {
    $data = frontier(['--index=' . write('INDEX.md', CATALOG)]);
    same(['/old/path', 'eck.eck_type.thing.gone'], $data['dangling'], 'prose, symbols, field names, permissions, and matching paths are not dangling');
};

$tests['exclusions leave the frontier, and stale exclusions are reported'] = static function (): void {
    $state = write('state.json', (string) json_encode(['excluded' => [
        ['item' => 'bundle:node.page', 'disposition' => 'brochureware', 'reason' => 'Editorial pages.'],
        ['item' => 'extension:acme_tools', 'disposition' => 'local', 'reason' => 'Local split only.'],
        ['item' => 'extension:acme_api', 'disposition' => 'plumbing', 'reason' => 'Now mapped.'],
        ['item' => 'extension:acme_gone', 'disposition' => 'sediment', 'reason' => 'Removed.'],
    ]]));
    $data = frontier(['--index=' . write('INDEX.md', CATALOG), '--state=' . $state]);
    $statuses = statuses($data);
    same('excluded', $statuses['bundle:node.page'] ?? null, 'excluded bundle');
    same('excluded', $statuses['extension:acme_tools'] ?? null, 'local module');
    same('mapped', $statuses['extension:acme_api'] ?? null, 'the catalog wins over an exclusion');
    same(['extension:acme_api', 'extension:acme_gone'], $data['stale'], 'mapped and missing exclusions are stale');
    same([['acme_theme']], $data['batches'], 'batches skip excluded extensions');
};

$tests['--scope=all batches every custom extension, evenly'] = static function (): void {
    same([['acme_api', 'acme_theme'], ['acme_tools']], frontier(['--scope=all', '--batch-size=2'])['batches'], 'batches of 2');
    same([['acme_api'], ['acme_theme'], ['acme_tools']], frontier(['--scope=all', '--batch-size=1'])['batches'], 'batches of 1');
};

$tests['--slice gives one batch or one lens its part of the inventory'] = static function (): void {
    $code = frontier(['--scope=all', '--batch-size=2', '--slice=code:2']);
    same(['acme_tools'], array_column(is_array($code['custom']) ? $code['custom'] : [], 'name'), 'batch 2 code');
    same(['acme_tools'], array_column(is_array($code['extensions']) ? $code['extensions'] : [], 'name'), 'batch 2 extensions');
    same(['entity_types', 'bundles', 'workflows', 'contrib'], array_keys(frontier(['--slice=data'])), 'data lens');
    $access = frontier(['--slice=access']);
    same(['roles', 'custom'], array_keys($access), 'access lens');
    same(['name', 'path', 'routes', 'permissions'], array_keys(is_array(at($access, 'custom.0')) ? at($access, 'custom.0') : []), 'access lens keeps the path, routes, and permissions only');
    same('modules/custom/acme_api', at($access, 'custom.0.path'), 'access lens gives the extension path');
    same(['acme_api'], array_column(is_array($access['custom']) ? $access['custom'] : [], 'name'), 'access lens drops extensions without routes or permissions');
};

$tests['--summary drops items, and keeps the rest of the report'] = static function (): void {
    $args = ['--index=' . write('INDEX.md', CATALOG)];
    $full = frontier($args);
    $summary = frontier([...$args, '--summary']);
    same(['drupal', 'counts', 'frontier', 'dangling', 'stale', 'batches', 'local', 'config_drift'], array_keys($summary), 'summary fields');
    unset($full['items']);
    same($full, $summary, 'summary values');
};

$tests['the same input gives the same output'] = static function (): void {
    $index = write('INDEX.md', CATALOG);
    same(runCli(['--index=' . $index])['stdout'], runCli(['--index=' . $index])['stdout'], 'output');
};

$tests['errors exit 1, usage errors exit 2'] = static function (): void {
    same(1, runCli(['--state=' . write('bad.json', '{"excluded": [{"item": "extension:acme_api", "disposition": "later"}]}')])['exit'], 'an unknown disposition');
    same(1, runCli(['--state=' . write('broken.json', '{')])['exit'], 'a broken state file');
    same(0, runCli(['--index=' . TMP . '/missing.md', '--state=' . TMP . '/missing.json'])['exit'], 'missing catalog and state files are empty');
    same(2, runCli([], 'not json')['exit'], 'stdin is not an inventory');
    same(2, runCli(['--bogus=1'])['exit'], 'an unknown option');
    same(2, runCli(['--batch-size=0'])['exit'], 'a batch size of 0');
    same(2, runCli(['--scope=some'])['exit'], 'an unknown scope');
    same(2, runCli(['--slice=code:9'])['exit'], 'a batch that does not exist');
    same(2, runCli(['--slice=everything'])['exit'], 'an unknown slice');
    same(2, runCli(['--summary', '--slice=data'])['exit'], '--summary with --slice');
    same(0, runCli(['--help'], '')['exit'], '--help');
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
