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
function frontier(array $args = [], ?string $stdin = null): array
{
    $result = runCli($args, $stdin);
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

    ## Domain Glossary

    | Term | Definition | Owning Feature | System Backing |
    |:-----|:-----------|:---------------|:---------------|
    | **API Product** | A product. | [Partner API](./partner-api.md) | `node.type.api_product` |
    | **Subscription** | A plan. | [Partner API](./partner-api.md) | `acme_subscription`, `acme_api.type.*` |
    | **Gadget** | A device. | [Partner API](./partner-api.md) | `eck.eck_type.thing.gone` |

    ### Interactive Personas
    - **Partner**: Uses the API. *(System representation: `user.role.partner`, `access acme api`)*

    ### 1. [Partner API](./partner-api.md)
    - **Discovery Footprint**: `acme_api`, `paragraphs`, `/api/products`, `/api/*`, `/old/path`, `field_plan`, `workflows.workflow.editorial`, `hook_node_access`
    MD;

/** @var array<string, callable(): void> $tests */
$tests = [];

$tests['without a catalog, every item is on the frontier'] = static function (): void {
    $data = frontier();
    same(['custom' => 3, 'contrib' => 9, 'bundles' => 10, 'roles' => 4, 'workflows' => 1, 'items' => 27, 'mapped' => 0, 'excluded' => 0, 'unmapped' => 27], $data['counts'], 'counts');
    same(['acme_api', 'acme_theme', 'acme_tools'], at($data, 'batches.code.0'), 'one batch of the unmapped custom extensions');
    same(['config_split', 'eck', 'entity', 'entity_reference_revisions', 'externalauth', 'flexible_permissions', 'group', 'paragraphs', 'samlauth'], at($data, 'batches.contrib.0'), 'one batch of the unmapped contrib projects');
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
    same(['acme_theme', 'acme_tools'], at($data, 'batches.code.0'), 'frontier code batches skip mapped extensions');
    same(['config_split', 'eck', 'entity', 'entity_reference_revisions', 'externalauth', 'flexible_permissions', 'group', 'samlauth'], at($data, 'batches.contrib.0'), 'frontier contrib batches skip mapped projects');
};

$tests['the ID of an entity type without bundles maps its bundle item'] = static function (): void {
    $index = write('INDEX.md', "| Term | Definition | Owning Feature | System Backing |\n|:--|:--|:--|:--|\n| **Sync Log** | A log. | [Sync](./sync.md) | `acme_sync_log`, `acme_subscription` |\n");
    $statuses = statuses(frontier(['--index=' . $index]));
    same('mapped', $statuses['bundle:acme_sync_log.acme_sync_log'] ?? null, 'entity type ID without bundles');
    same('unmapped', $statuses['bundle:acme_subscription.basic'] ?? null, 'the ID of an entity type with bundles maps no bundle');
    same('unmapped', $statuses['bundle:acme_subscription.premium'] ?? null, 'the ID of an entity type with bundles maps no bundle, second bundle');
};

$tests['dangling tokens are drift candidates from the backing fields only'] = static function (): void {
    $data = frontier(['--index=' . write('INDEX.md', CATALOG)]);
    same(['/old/path', 'eck.eck_type.thing.gone'], $data['dangling'], 'prose, symbols, field names, permissions, and matching paths are not dangling');
};

$tests['non-custom route paths in route_paths are not dangling, and service-ID routes belong to their extension'] = static function (): void {
    $index = write('ROUTE_PATHS_INDEX.md', "| Term | Definition | Owning Feature | System Backing |\n|:--|:--|:--|:--|\n| **API** | API. | [API](./api.md) | `/user/login`, `/node/{node}`, `/service-products`, `acme.service_products`, `acme.products_controller`, `/old/path` |\n");
    $data = frontier(['--index=' . $index]);
    same(['/old/path'], $data['dangling'], 'non-custom route_paths and service-ID route tokens are not dangling');

    $access = frontier(['--slice=access']);
    $routes = array_column(is_array(at($access, 'custom.0.routes')) ? at($access, 'custom.0.routes') : [], 'name');
    same(true, in_array('acme.service_products', $routes, true), 'service-ID route is attributed to acme_api');

    $inventory = json_decode((string) file_get_contents(INVENTORY), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($inventory) || !is_array($inventory['route_paths'] ?? null)) {
        throw new AssertionError('Invalid fixture inventory');
    }

    $inventory['route_paths'][] = '/articles';
    $nonCustomIndex = write('NON_CUSTOM_PATH_INDEX.md', "| Term | Definition | Owning Feature | System Backing |\n|:--|:--|:--|:--|\n| **Articles** | Articles listing. | [Articles](./articles.md) | `/articles` |\n");
    $nonCustomData = frontier(['--index=' . $nonCustomIndex], json_encode($inventory, JSON_THROW_ON_ERROR));

    same([], $nonCustomData['dangling'] ?? null, 'synthetic non-custom route path in route_paths is not dangling');
};

$tests['exclusions leave the frontier, and stale exclusions are reported'] = static function (): void {
    $state = write('state.json', (string) json_encode(['excluded' => [
        ['item' => 'bundle:node.page', 'disposition' => 'brochureware', 'reason' => 'Editorial pages.'],
        ['item' => 'extension:acme_tools', 'disposition' => 'local', 'reason' => 'Local split only.'],
        ['item' => 'contrib:config_split', 'disposition' => 'local', 'reason' => 'Local split only.'],
        ['item' => 'extension:acme_api', 'disposition' => 'plumbing', 'reason' => 'Now mapped.'],
        ['item' => 'extension:acme_gone', 'disposition' => 'sediment', 'reason' => 'Removed.'],
    ]]));
    $data = frontier(['--index=' . write('INDEX.md', CATALOG), '--state=' . $state]);
    $statuses = statuses($data);
    same('excluded', $statuses['bundle:node.page'] ?? null, 'excluded bundle');
    same('excluded', $statuses['extension:acme_tools'] ?? null, 'local module');
    same('excluded', $statuses['contrib:config_split'] ?? null, 'excluded contrib project');
    same('mapped', $statuses['extension:acme_api'] ?? null, 'the catalog wins over an exclusion');
    same(['extension:acme_api', 'extension:acme_gone'], $data['stale'], 'mapped and missing exclusions are stale');
    same([['acme_theme']], at($data, 'batches.code'), 'code batches skip excluded extensions');
    same([['eck', 'entity', 'entity_reference_revisions', 'externalauth', 'flexible_permissions', 'group', 'samlauth']], at($data, 'batches.contrib'), 'contrib batches skip excluded projects');
};

$tests['non-core role entity types use role:{entity_type}.{id} and map by config name'] = static function (): void {
    $inventory = json_decode((string) file_get_contents(INVENTORY), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($inventory) || !is_array($inventory['roles'] ?? null)) {
        throw new AssertionError('Invalid fixture inventory');
    }

    $inventory['roles'][] = [
        'entity_type' => 'group_role',
        'id' => 'project-outsider',
        'label' => 'Outsider',
        'provider' => 'group',
        'config' => 'group.role.project-outsider',
        'is_admin' => false,
        'permissions' => ['view group'],
    ];
    $inventoryJson = json_encode($inventory, JSON_THROW_ON_ERROR);

    $unmappedResult = runCli([], $inventoryJson);
    same(0, $unmappedResult['exit'], $unmappedResult['stderr']);
    $unmapped = json_decode($unmappedResult['stdout'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($unmapped)) {
        throw new AssertionError('Not JSON');
    }

    /** @var array<string, mixed> $unmapped */
    same('unmapped', statuses($unmapped)['role:group_role.project-outsider'] ?? null, 'non-core role key');

    $index = write('GROUP_INDEX.md', "| Term | Definition | Owning Feature | System Backing |\n|:--|:--|:--|:--|\n| **Outsider** | Group outsider. | [Groups](./groups.md) | `group.role.project-outsider` |\n");
    $mappedResult = runCli(['--index=' . $index], $inventoryJson);
    same(0, $mappedResult['exit'], $mappedResult['stderr']);
    $mapped = json_decode($mappedResult['stdout'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($mapped)) {
        throw new AssertionError('Not JSON');
    }

    /** @var array<string, mixed> $mapped */
    same('mapped', statuses($mapped)['role:group_role.project-outsider'] ?? null, 'non-core role mapped by config name');

    $indexByTypeId = write('GROUP_TYPE_ID_INDEX.md', "| Term | Definition | Owning Feature | System Backing |\n|:--|:--|:--|:--|\n| **Outsider** | Group outsider. | [Groups](./groups.md) | `group_role.project-outsider` |\n");
    $mappedByTypeId = runCli(['--index=' . $indexByTypeId], $inventoryJson);
    same(0, $mappedByTypeId['exit'], $mappedByTypeId['stderr']);
    $mappedTypeIdData = json_decode($mappedByTypeId['stdout'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($mappedTypeIdData)) {
        throw new AssertionError('Not JSON');
    }

    /** @var array<string, mixed> $mappedTypeIdData */
    same('mapped', statuses($mappedTypeIdData)['role:group_role.project-outsider'] ?? null, 'non-core role mapped by entity_type.id');

    $inventory['core_config_entities'] = new \stdClass();
    $emptyCoreResult = runCli(['--slice=data'], json_encode($inventory, JSON_THROW_ON_ERROR));
    same(0, $emptyCoreResult['exit'], $emptyCoreResult['stderr']);
    same(true, str_contains($emptyCoreResult['stdout'], '"core_config_entities": {}'), 'empty core_config_entities encodes as {} in --slice=data');

    $liveBareIdIndex = write('LIVE_GROUP_ROLE_ID.md', "| Term | Definition | Owning Feature | System Backing |\n|:--|:--|:--|:--|\n| **Group Member** | Member role. | [Groups](./groups.md) | `partner_org-member` |\n");
    same('mapped', statuses(frontier(['--index=' . $liveBareIdIndex]))['role:group_role.partner_org-member'] ?? null, 'live non-core role mapped by bare id');
};

$tests['--scope=all batches custom extensions and contrib projects evenly'] = static function (): void {
    $byTwo = frontier(['--scope=all', '--batch-size=2']);
    same([['acme_api', 'acme_theme'], ['acme_tools']], at($byTwo, 'batches.code'), 'code batches of 2');
    same([['config_split', 'eck'], ['entity', 'entity_reference_revisions'], ['externalauth', 'flexible_permissions'], ['group', 'paragraphs'], ['samlauth']], at($byTwo, 'batches.contrib'), 'contrib batches of 2');
    same([['acme_api'], ['acme_theme'], ['acme_tools']], at(frontier(['--scope=all', '--batch-size=1']), 'batches.code'), 'code batches of 1');
};

$tests['--slice gives one batch or one lens its part of the inventory'] = static function (): void {
    $code = frontier(['--scope=all', '--batch-size=2', '--slice=code:2']);
    same(['acme_tools'], array_column(is_array($code['custom']) ? $code['custom'] : [], 'name'), 'batch 2 code');
    same(['acme_tools'], array_column(is_array($code['extensions']) ? $code['extensions'] : [], 'name'), 'batch 2 extensions');
    $contrib = frontier(['--scope=all', '--batch-size=2', '--slice=contrib:1']);
    same(['contrib'], array_keys($contrib), 'contrib slice keys');
    same(['config_split', 'eck'], array_column(is_array($contrib['contrib']) ? $contrib['contrib'] : [], 'project'), 'batch 1 contrib');
    $data = frontier(['--slice=data']);
    same(['entity_types', 'bundles', 'workflows', 'core_config_entities'], array_keys($data), 'data lens');
    same(['paragraph.preview'], at($data, 'core_config_entities.entity_view_mode'), 'data lens keeps non-default core config entities');
    $access = frontier(['--slice=access']);
    same(['roles', 'custom', 'contrib_access'], array_keys($access), 'access lens');
    same(['name', 'path', 'routes', 'permissions'], array_keys(is_array(at($access, 'custom.0')) ? at($access, 'custom.0') : []), 'access lens keeps the path, routes, and permissions only');
    same('modules/custom/acme_api', at($access, 'custom.0.path'), 'access lens gives the extension path');
    same(['acme_api'], array_column(is_array($access['custom']) ? $access['custom'] : [], 'name'), 'access lens drops extensions without routes or permissions');
    same(['eck', 'entity', 'group'], array_column(is_array($access['contrib_access']) ? $access['contrib_access'] : [], 'project'), 'access lens keeps only contrib projects with access participants');
    same(['project', 'path', 'extensions', 'access'], array_keys(is_array(at($access, 'contrib_access.0')) ? at($access, 'contrib_access.0') : []), 'contrib_access entries have expected keys');

    $synthetic = json_decode((string) file_get_contents(INVENTORY), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($synthetic) || !is_array($synthetic['extensions'] ?? null) || !is_array($synthetic['extensions']['contrib'] ?? null)) {
        throw new AssertionError('Invalid fixture inventory');
    }

    foreach ($synthetic['extensions']['contrib'] as &$proj) {
        if (!is_array($proj)) {
            continue;
        }

        if ('config_split' === ($proj['project'] ?? null)) {
            $proj['access'] = ['hooks' => [], 'access_checks' => ['access_check.config_split'], 'auth_providers' => []];
            $proj['config_ignore'] = ['config_split.config_split.prod'];
        } elseif ('samlauth' === ($proj['project'] ?? null)) {
            $proj['access'] = ['hooks' => [], 'access_checks' => [], 'auth_providers' => ['samlauth']];
        }
    }

    unset($proj);
    if (is_array($synthetic['custom'] ?? null) && is_array($synthetic['custom'][0] ?? null)) {
        $synthetic['custom'][0]['config_ignore'] = ['acme_api.settings'];
    }

    $syntheticJson = json_encode($synthetic, JSON_THROW_ON_ERROR);
    $accessSynthetic = json_decode(runCli(['--slice=access'], $syntheticJson)['stdout'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($accessSynthetic)) {
        throw new AssertionError('Not JSON');
    }

    same(['config_split', 'eck', 'entity', 'group', 'samlauth'], array_column(is_array($accessSynthetic['contrib_access'] ?? null) ? $accessSynthetic['contrib_access'] : [], 'project'), 'contrib_access keeps access_checks-only and auth_providers-only projects');

    $contribSynthetic = json_decode(runCli(['--scope=all', '--batch-size=2', '--slice=contrib:1'], $syntheticJson)['stdout'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($contribSynthetic)) {
        throw new AssertionError('Not JSON');
    }

    same(['config_split.config_split.prod'], at($contribSynthetic, 'contrib.0.config_ignore'), 'contrib slice preserves config_ignore');

    $codeSynthetic = json_decode(runCli(['--scope=all', '--batch-size=2', '--slice=code:1'], $syntheticJson)['stdout'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($codeSynthetic)) {
        throw new AssertionError('Not JSON');
    }

    same(['acme_api.settings'], at($codeSynthetic, 'custom.0.config_ignore'), 'code slice preserves config_ignore');
};

$tests['--summary drops items, and keeps the rest of the report'] = static function (): void {
    $args = ['--index=' . write('INDEX.md', CATALOG)];
    $full = frontier($args);
    $summary = frontier([...$args, '--summary']);
    same(['drupal', 'counts', 'frontier', 'dangling', 'stale', 'batches', 'local', 'config_drift', 'warnings'], array_keys($summary), 'summary fields');
    unset($full['items']);
    same($full, $summary, 'summary values');
};

$tests['the same input gives the same output'] = static function (): void {
    $index = write('INDEX.md', CATALOG);
    same(runCli(['--index=' . $index])['stdout'], runCli(['--index=' . $index])['stdout'], 'output');
};

$tests['glossary parsing harvests only System Backing and supports reordered 4-column headers'] = static function (): void {
    $index = write('REORDERED_INDEX.md', <<<'MD'
        # Product Feature Catalog

        ## Domain Glossary

        | System Backing | Term | Owning Feature | Definition |
        |:---------------|:-----|:---------------|:-----------|
        | `node.type.api_product` | **API Product** (`acme_theme`) | [`acme_tools`](./partner-api.md) | Uses `node.type.page` \| or `acme_tools` in prose. |

        ## Cross-Feature Shared State

        | Shared Component | Consumers |
        |:-----------------|:----------|
        | Shared theme | `acme_theme`, `node.type.stale_ignored` |
        MD);
    $data = frontier(['--index=' . $index]);
    $statuses = statuses($data);
    same('mapped', $statuses['bundle:node.api_product'] ?? null, 'System Backing maps even when first column');
    same('unmapped', $statuses['extension:acme_theme'] ?? null, 'backticks in Term and other tables are ignored');
    same('unmapped', $statuses['extension:acme_tools'] ?? null, 'backticks in Owning Feature link are ignored');
    same('unmapped', $statuses['bundle:node.page'] ?? null, 'backticks in Definition are ignored');
    same([], $data['dangling'], 'ignored tables do not produce dangling tokens');
};

$tests['malformed or legacy Domain Glossary tables fail fast with exit 1'] = static function (): void {
    $legacy = write('LEGACY_GLOSSARY.md', "| Term | Definition | System Backing |\n|:--|:--|:--|\n| **API Product** | A product. | `node.type.api_product` |\n");
    $legacyResult = runCli(['--index=' . $legacy]);
    same(1, $legacyResult['exit'], 'legacy 3-column glossary exits 1');
    same(true, str_contains($legacyResult['stderr'], 'Owning Feature'), 'legacy 3-column stderr names missing column');

    $missing = write('MISSING_COL_GLOSSARY.md', "## Domain Glossary\n\n| Term | Definition | Owning Feature |\n|:--|:--|:--|\n| **API Product** | A product. | [Partner API](./partner-api.md) |\n");
    $missingResult = runCli(['--index=' . $missing]);
    same(1, $missingResult['exit'], 'glossary missing System Backing exits 1');
    same(true, str_contains($missingResult['stderr'], 'System Backing'), 'missing-column stderr names missing column');

    $malformedRow = write('MALFORMED_ROW_GLOSSARY.md', "## Domain Glossary\n\n| Term | Definition | Owning Feature | System Backing |\n|:--|:--|:--|:--|\n| **API Product** | A product. | `node.type.api_product` |\n");
    $malformedResult = runCli(['--index=' . $malformedRow]);
    same(1, $malformedResult['exit'], 'glossary row with mismatched column count exits 1');
    same(true, str_contains($malformedResult['stderr'], 'column'), 'malformed-row stderr explains column mismatch');

    $extraCellRow = write('EXTRA_CELL_GLOSSARY.md', "## Domain Glossary\n\n| Term | Definition | Owning Feature | System Backing |\n|:--|:--|:--|:--|\n| **API Product** | A product. | [Partner API](./partner-api.md) | `node.type.api_product` | extra |\n");
    $extraResult = runCli(['--index=' . $extraCellRow]);
    same(1, $extraResult['exit'], 'glossary row with extra column exits 1');
    same(true, str_contains($extraResult['stderr'], 'column'), 'extra-column stderr explains column mismatch');
};

$tests['clean sediment handoff yields empty frontier, dangling, and stale'] = static function (): void {
    $beforeIndex = write('SEDIMENT_BEFORE_INDEX.md', <<<'MD'
        # Product Feature Catalog

        ## Domain Glossary

        | Term | Definition | Owning Feature | System Backing |
        |:-----|:-----------|:---------------|:---------------|
        | **API Product** | A product. | [Partner API](./partner-api.md) | `node.type.api_product`, `acme_api.type.*`, `acme_sync_log`, `group.type.partner_org`, `group.relationship_type.partner_org-group_membership`, `paragraphs.paragraphs_type.cta`, `taxonomy.vocabulary.regions` |

        ## Personas & Actors

        ### Interactive Personas
        - **Partner**: Uses the API. *(System representation: `user.role.partner`, `user.role.anonymous`, `user.role.authenticated`, `group.role.partner_org-member`)*

        ## High-Value Features

        ### 1. [Partner API](./partner-api.md)
        - **Discovery Footprint**: `acme_api`, `acme_theme`, `eck`, `entity`, `entity_reference_revisions`, `externalauth`, `flexible_permissions`, `group`, `paragraphs`, `samlauth`, `workflows.workflow.editorial`, `eck.eck_type.thing.gadget`
        MD);
    $beforeState = write('sediment-before-state.json', (string) json_encode(['excluded' => [
        ['item' => 'extension:acme_tools', 'disposition' => 'local', 'reason' => 'Local split only.'],
        ['item' => 'contrib:config_split', 'disposition' => 'local', 'reason' => 'Local split only.'],
        ['item' => 'bundle:node.page', 'disposition' => 'brochureware', 'reason' => 'Editorial pages.'],
    ]]));
    $beforeData = frontier(['--index=' . $beforeIndex, '--state=' . $beforeState]);
    same('mapped', statuses($beforeData)['bundle:thing.gadget'] ?? null, 'before handoff, sediment candidate is mapped in Discovery Footprint');

    $afterIndex = write('SEDIMENT_AFTER_INDEX.md', str_replace(', `eck.eck_type.thing.gadget`', '', (string) file_get_contents($beforeIndex)));
    $afterState = write('sediment-after-state.json', (string) json_encode(['excluded' => [
        ['item' => 'extension:acme_tools', 'disposition' => 'local', 'reason' => 'Local split only.'],
        ['item' => 'contrib:config_split', 'disposition' => 'local', 'reason' => 'Local split only.'],
        ['item' => 'bundle:node.page', 'disposition' => 'brochureware', 'reason' => 'Editorial pages.'],
        ['item' => 'bundle:thing.gadget', 'disposition' => 'sediment', 'reason' => 'Confirmed unused entity.'],
    ]]));
    $data = frontier(['--index=' . $afterIndex, '--state=' . $afterState]);
    same([], $data['frontier'], 'frontier is empty after sediment handoff');
    same([], $data['dangling'], 'dangling is empty after sediment token removal');
    same([], $data['stale'], 'stale is empty after sediment handoff');
    same('excluded', statuses($data)['bundle:thing.gadget'] ?? null, 'confirmed sediment item is excluded');
};

$tests['passes inventory warnings through in full and summary reports, defaulting to empty list'] = static function (): void {
    $expectedWarnings = [
        ['source' => 'plugin.manager.acme_broken', 'error' => 'RuntimeException: Simulated broken plugin deriver.', 'subdir' => 'Plugin/AcmeBroken'],
    ];
    same($expectedWarnings, frontier()['warnings'] ?? null, 'full report carries inventory warnings');
    same($expectedWarnings, frontier(['--summary'])['warnings'] ?? null, 'summary report carries inventory warnings');

    $inventory = json_decode((string) file_get_contents(INVENTORY), true, 512, JSON_THROW_ON_ERROR);
    assert(is_array($inventory));
    unset($inventory['warnings']);
    $legacyResult = runCli(['--summary'], json_encode($inventory, JSON_THROW_ON_ERROR));
    same(0, $legacyResult['exit'], 'legacy inventory without warnings exits 0');
    $legacyReport = json_decode($legacyResult['stdout'], true, 512, JSON_THROW_ON_ERROR);
    assert(is_array($legacyReport));
    same([], $legacyReport['warnings'] ?? null, 'legacy inventory without warnings defaults to []');
};

$tests['--slices-dir writes all active slices in one pass and respects scope'] = static function (): void {
    $slicesDir = TMP . '/nested/slices-all';
    $manifest = frontier(['--batch-size=2', '--slices-dir=' . $slicesDir . '/']);
    $slices = $manifest['slices'] ?? null;
    assert(is_array($slices));
    same(['access', 'code:1', 'code:2', 'contrib:1', 'contrib:2', 'contrib:3', 'contrib:4', 'contrib:5', 'data'], array_keys($slices), 'active slices in deterministic order');

    $resolvedDir = realpath($slicesDir);
    assert(is_string($resolvedDir));
    foreach ($slices as $part => $path) {
        assert(is_string($part) && is_string($path));
        same($resolvedDir . DIRECTORY_SEPARATOR . str_replace(':', '-', $part) . '.json', $path, 'resolved slice path for ' . $part);
        $written = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        same(frontier(['--batch-size=2', '--slice=' . $part]), $written, 'written slice matches --slice=' . $part);
    }

    // Reusing a populated directory removes stale slice files while keeping unrelated files.
    $keepFile = $resolvedDir . DIRECTORY_SEPARATOR . 'notes.txt';
    file_put_contents($keepFile, 'keep');
    $rerun = frontier(['--batch-size=12', '--slices-dir=' . $slicesDir]);
    same(['access', 'code:1', 'contrib:1', 'data'], array_keys(is_array($rerun['slices'] ?? null) ? $rerun['slices'] : []), 'rerun with larger batch size emits fewer slices');
    same(false, is_file($resolvedDir . DIRECTORY_SEPARATOR . 'code-2.json'), 'stale code-2.json removed on rerun');
    same(false, is_file($resolvedDir . DIRECTORY_SEPARATOR . 'contrib-2.json'), 'stale contrib-2.json removed on rerun');
    same(true, is_file($keepFile), 'unrelated file preserved in slices dir');

    // Helper: state excluding every frontier item except $keep.
    $allKeys = frontier()['frontier'];
    assert(is_array($allKeys));
    $stateKeeping = static function (string $name, array $keep) use ($allKeys): string {
        $excluded = [];
        foreach ($allKeys as $key) {
            if (in_array($key, $keep, true)) {
                continue;
            }

            $excluded[] = ['item' => $key, 'disposition' => 'plumbing', 'reason' => 'Excluded for slice test.'];
        }

        return write($name, json_encode(['excluded' => $excluded], JSON_THROW_ON_ERROR));
    };

    // Route-bearing custom extension triggers access + code:1 (skips data + contrib).
    $onlyRouteCode = frontier(['--state=' . $stateKeeping('only-route-code.json', ['extension:acme_api']), '--slices-dir=' . TMP . '/slices-route-code']);
    same(['access', 'code:1'], array_keys(is_array($onlyRouteCode['slices'] ?? null) ? $onlyRouteCode['slices'] : []), 'access emitted for route-bearing frontier extension');

    // Custom extension without routes or permissions emits only code:1 (skips access).
    $onlyPlainCode = frontier(['--state=' . $stateKeeping('only-plain-code.json', ['extension:acme_tools']), '--slices-dir=' . TMP . '/slices-plain-code']);
    same(['code:1'], array_keys(is_array($onlyPlainCode['slices'] ?? null) ? $onlyPlainCode['slices'] : []), 'access skipped when frontier extension has no routes or permissions');

    // Access-bearing contrib project triggers access + contrib:1.
    $onlyAccessContrib = frontier(['--state=' . $stateKeeping('only-access-contrib.json', ['contrib:group']), '--slices-dir=' . TMP . '/slices-access-contrib']);
    same(['access', 'contrib:1'], array_keys(is_array($onlyAccessContrib['slices'] ?? null) ? $onlyAccessContrib['slices'] : []), 'access emitted for access-bearing frontier contrib project');

    // Role-only frontier triggers only access.
    $onlyRole = frontier(['--state=' . $stateKeeping('only-role.json', ['role:partner']), '--slices-dir=' . TMP . '/slices-only-role']);
    same(['access'], array_keys(is_array($onlyRole['slices'] ?? null) ? $onlyRole['slices'] : []), 'access emitted for role-only frontier');

    // Empty frontier: --scope=frontier emits {}, --scope=all emits every slice.
    $emptyState = $stateKeeping('all-excluded.json', []);
    $emptyResult = runCli(['--state=' . $emptyState, '--slices-dir=' . TMP . '/slices-empty']);
    same(0, $emptyResult['exit'], 'empty frontier --slices-dir exits 0');
    same("{\n    \"slices\": {}\n}\n", $emptyResult['stdout'], 'empty frontier encodes slices as JSON object');

    $scopeAll = frontier(['--state=' . $emptyState, '--scope=all', '--slices-dir=' . TMP . '/slices-scope-all']);
    same(['access', 'code:1', 'contrib:1', 'data'], array_keys(is_array($scopeAll['slices'] ?? null) ? $scopeAll['slices'] : []), '--scope=all emits all non-empty slices even with empty frontier');
};

$tests['errors exit 1, usage errors exit 2'] = static function (): void {
    same(1, runCli(['--state=' . write('bad.json', '{"excluded": [{"item": "extension:acme_api", "disposition": "later"}]}')])['exit'], 'an unknown disposition');
    same(1, runCli(['--state=' . write('broken.json', '{')])['exit'], 'a broken state file');
    same(1, runCli(['--slices-dir=' . write('not-a-dir', 'file')])['exit'], '--slices-dir pointing to an existing file');
    same(0, runCli(['--index=' . TMP . '/missing.md', '--state=' . TMP . '/missing.json'])['exit'], 'missing catalog and state files are empty');
    same(2, runCli([], 'not json')['exit'], 'stdin is not an inventory');
    same(2, runCli(['--bogus=1'])['exit'], 'an unknown option');
    same(2, runCli(['--batch-size=0'])['exit'], 'a batch size of 0');
    same(2, runCli(['--scope=some'])['exit'], 'an unknown scope');
    same(2, runCli(['--slice=code:9'])['exit'], 'a code batch that does not exist');
    same(2, runCli(['--slice=contrib:9'])['exit'], 'a contrib batch that does not exist');
    same(2, runCli(['--slice=everything'])['exit'], 'an unknown slice');
    same(2, runCli(['--summary', '--slice=data'])['exit'], '--summary with --slice');
    same(2, runCli(['--summary', '--slices-dir=' . TMP . '/bad-combo'])['exit'], '--summary with --slices-dir');
    same(2, runCli(['--slice=data', '--slices-dir=' . TMP . '/bad-combo'])['exit'], '--slice with --slices-dir');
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
