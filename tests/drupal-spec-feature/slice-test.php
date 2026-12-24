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

// Offline CLI tests for slice.php. The input is inventory.expected.json, the real
// inventory of the fixture site that site-smoke.php builds, plus synthetic fixtures.
// Run: php tests/drupal-spec-feature/slice-test.php

namespace DrupalSpecFeature\SliceTest;

use AssertionError;
use RuntimeException;
use Throwable;

const SCRIPT = __DIR__ . '/../../skills/drupal/drupal-spec-feature/scripts/slice.php';
const FRONTIER_SCRIPT = __DIR__ . '/../../skills/drupal/drupal-discover-features/scripts/frontier.php';
const INVENTORY = __DIR__ . '/inventory.expected.json';

/**
 * @param list<string> $args
 *
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runCli(string $script, array $args, ?string $stdin = null): array
{
    $process = proc_open([PHP_BINARY, $script, ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot run ' . $script);
    }

    @fwrite($pipes[0], $stdin ?? (string) file_get_contents(INVENTORY));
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
function slice(array $args, ?string $stdin = null): array
{
    $result = runCli(SCRIPT, $args, $stdin);
    same(0, $result['exit'], $result['stderr']);
    $data = json_decode($result['stdout'], true);
    if (!is_array($data)) {
        throw new AssertionError('Not a JSON object: ' . $result['stdout']);
    }

    /** @var array<string, mixed> $data */
    return $data;
}

/**
 * @return array<string, mixed>
 */
function loadInventory(): array
{
    $data = json_decode((string) file_get_contents(INVENTORY), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new AssertionError('Invalid inventory fixture.');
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

define(__NAMESPACE__ . '\TMP', sys_get_temp_dir() . '/slice-test-' . bin2hex(random_bytes(4)));
mkdir(TMP, 0o700, true);
register_shutdown_function(static function (): void {
    removeTree(TMP);
});

function write(string $name, string $content): string
{
    file_put_contents(TMP . '/' . $name, $content);

    return TMP . '/' . $name;
}

const CATALOG = <<<'MD'
    # Product Feature Catalog

    ## Domain Glossary

    | Term | Definition | Owning Feature | System Backing |
    |:-----|:-----------|:---------------|:---------------|
    | **API Product** | A published API offering. | [Partner API](./partner-api.md) | `node.type.api_product` |
    | **Subscription** | A partner plan subscription. | [Partner API](./partner-api.md) | `acme_subscription`, `acme_api.type.*` |

    ## Personas & Actors

    ### Interactive Personas
    - **Partner**: Consumes API products. *(System representation: `user.role.partner`, `access acme api`)*
    - **API Admin**: Manages API products. *(System representation: `user.role.administrator`)*

    ## High-Value Features

    ### 1. [Partner API](./partner-api.md)
    - **Business Value & Outcome**: Partners discover and subscribe to API products.
    - **Personas Served**: Partner, API Admin
    - **Discovery Footprint**: `acme_api`, `node.type.api_product`, `paragraphs`, `/api/products`, `workflows.workflow.editorial`

    ### 2. [Partner Portal](./partner-portal.md)
    - **Business Value & Outcome**: Partners manage their account and subscriptions.
    - **Personas Served**: Partner
    - **Discovery Footprint**: `acme_api`, `acme_subscription`, `acme_api.partner`, `acme.products_controller`, `acme_partner`
    MD;

/** @var array<string, callable(): void> $tests */
$tests = [];

$tests['CLI rejects unknown options, missing required options, --tokens, and missing files'] = static function (): void {
    $index = write('INDEX.md', CATALOG);
    same(0, runCli(SCRIPT, ['--help'])['exit'], '--help exits 0');
    same(2, runCli(SCRIPT, [])['exit'], 'missing options exit 2');
    same(2, runCli(SCRIPT, ['--index=' . $index, '--feature=partner-api'])['exit'], 'missing --summary or --slice exits 2');
    same(2, runCli(SCRIPT, ['--index=' . $index, '--feature=partner-api', '--summary', '--slice=presentation'])['exit'], 'mutually exclusive --summary and --slice exits 2');
    same(2, runCli(SCRIPT, ['--index=' . $index, '--feature=partner-api', '--slice=unknown'])['exit'], 'unknown --slice exits 2');
    same(2, runCli(SCRIPT, ['--index=' . $index, '--feature=partner-api', '--slice=domain:0'])['exit'], 'non-positive domain batch exits 2');
    same(2, runCli(SCRIPT, ['--index=' . $index, '--feature=partner-api', '--slice=domain:99'])['exit'], 'out-of-range domain batch exits 2');
    same(2, runCli(SCRIPT, ['--index=' . $index, '--feature=partner-api', '--summary', '--tokens=a,b'])['exit'], 'no --tokens option');
    same(2, runCli(SCRIPT, ['--index=' . $index, '--feature=partner-api', '--summary', '--batch-size=0'])['exit'], 'invalid --batch-size exits 2');
    same(2, runCli(SCRIPT, ['--index=' . $index, '--feature=partner-api', '--summary'], 'not json')['exit'], 'invalid stdin exits 2');
    same(1, runCli(SCRIPT, ['--index=' . TMP . '/missing.md', '--feature=partner-api', '--summary'])['exit'], 'missing index exits 1');
    same(1, runCli(SCRIPT, ['--index=' . $index, '--feature=unknown-feature', '--summary'])['exit'], 'unknown feature exits 1');
    same(1, runCli(SCRIPT, ['--index=' . $index, '--feature=unknown-feature', '--slice=presentation'])['exit'], 'unknown feature with --slice exits 1');
};

$tests['parses catalog feature, personas, glossary, and expands 1-hop dependencies'] = static function (): void {
    $index = write('INDEX.md', CATALOG);
    $data = slice(['--index=' . $index, '--feature=partner-api', '--summary']);

    same('partner-api', at($data, 'feature.slug'), 'feature slug');
    same('Partner API', at($data, 'feature.title'), 'feature title');
    same('Partners discover and subscribe to API products.', at($data, 'feature.business_value'), 'business value');
    same(
        [
            ['name' => 'Partner', 'tokens' => ['access', 'acme', 'api', 'user.role.partner']],
            ['name' => 'API Admin', 'tokens' => ['user.role.administrator']],
        ],
        at($data, 'feature.personas_served'),
        'personas served resolved to system representation tokens',
    );
    same('API Product', at($data, 'glossary.0.term'), 'glossary term parsed');
    same('`node.type.api_product`', at($data, 'glossary.0.system_backing'), 'glossary system_backing parsed');
    same(['node.type.api_product'], at($data, 'glossary.0.tokens'), 'glossary tokens extracted');
    same(['acme_api.type.*', 'acme_subscription'], at($data, 'glossary.1.tokens'), 'second glossary entry tokens extracted');

    $extensions = at($data, 'in_scope.extensions');
    same(['acme_api'], $extensions, 'acme_api in scope, acme_tools dropped as local');

    $bundles = at($data, 'in_scope.bundles');
    same(true, in_array('node.api_product', is_array($bundles) ? $bundles : [], true), 'seeded node.api_product bundle');
    same(true, in_array('acme_subscription.basic', is_array($bundles) ? $bundles : [], true), 'target_bundles pulled in acme_subscription.basic');
    same(true, in_array('acme_subscription.premium', is_array($bundles) ? $bundles : [], true), 'target_bundles pulled in acme_subscription.premium');
    same(false, in_array('node.page', is_array($bundles) ? $bundles : [], true), 'unrelated node.page not pulled in');

    $configs = at($data, 'in_scope.configs');
    same(true, in_array('field.field.node.api_product.field_plan', is_array($configs) ? $configs : [], true), 'reverse config dep from node.type.api_product');
    same(true, in_array('field.field.node.api_product.field_tier', is_array($configs) ? $configs : [], true), 'reverse config dep for field_tier');
    same(true, in_array('views.view.api_products', is_array($configs) ? $configs : [], true), 'views config pulled in');
    same(true, in_array('block.block.acme_partner', is_array($configs) ? $configs : [], true), 'custom module config dep pulled in');
    same(false, in_array('block.block.olivero_content', is_array($configs) ? $configs : [], true), 'non-custom module config dep not pulled in');

    same(['api_products', 'moderated_content'], at($data, 'in_scope.views'), 'views bundle extractor');
    same(['editorial'], at($data, 'in_scope.workflows'), 'attached workflow');
    same([], at($data, 'dangling'), 'valid footprint tokens are not dangling');
    same(['extension:acme_tools'], at($data, 'local'), 'active config_split local item');
};

$tests['drops local items from state and splits, and reports non-local exclusions in excluded_hits without pruning'] = static function (): void {
    $index = write('INDEX_EX.md', <<<'MD'
        # Catalog

        ### 1. [Partner API](./partner-api.md)
        - **Discovery Footprint**: `acme_api`, `acme_tools`, `node.type.api_product`, `node.type.page`, `config_split`
        MD);
    $state = write('state.json', (string) json_encode(['excluded' => [
        ['item' => 'contrib:config_split', 'disposition' => 'local', 'reason' => 'Local split module.'],
        ['item' => 'bundle:node.page', 'disposition' => 'brochureware', 'reason' => 'Marketing pages.'],
        ['item' => 'extension:acme_api', 'disposition' => 'plumbing', 'reason' => 'Test plumbing hit.'],
    ]]));

    $data = slice(['--index=' . $index, '--feature=partner-api', '--state=' . $state, '--summary']);
    same(['contrib:config_split', 'extension:acme_tools'], at($data, 'local'), 'union of state local and active config_splits');
    same(['acme_api'], at($data, 'in_scope.extensions'), 'acme_tools dropped, acme_api kept despite plumbing exclusion');
    same([], at($data, 'in_scope.contrib'), 'local contrib config_split dropped');
    $bundles = at($data, 'in_scope.bundles');
    same(true, in_array('node.page', is_array($bundles) ? $bundles : [], true), 'brochureware bundle not pruned');
    $configs = at($data, 'in_scope.configs');
    same(true, in_array('field.field.node.api_product.field_plan', is_array($configs) ? $configs : [], true), 'dependent config not pruned');

    $hits = at($data, 'excluded_hits');
    same(
        [
            ['item' => 'bundle:node.page', 'disposition' => 'brochureware', 'reason' => 'Marketing pages.'],
            ['item' => 'extension:acme_api', 'disposition' => 'plumbing', 'reason' => 'Test plumbing hit.'],
        ],
        $hits,
        'plumbing/brochureware/sediment hits reported in excluded_hits',
    );
};

$tests['validates footprint tokens including route_paths and reports dangling tokens'] = static function (): void {
    $inventory = loadInventory();
    assert(is_array($inventory['route_paths'] ?? null));
    $inventory['route_paths'][] = '/articles';
    $index = write('INDEX_DANGLING.md', <<<'MD'
        # Catalog

        ### 1. [Partner API](./partner-api.md)
        - **Discovery Footprint**: `acme_api`, `/articles`, `/missing/route`, `node.type.missing`
        MD);

    $data = slice(['--index=' . $index, '--feature=partner-api', '--summary'], json_encode($inventory, JSON_THROW_ON_ERROR));
    same(['/missing/route', 'node.type.missing'], at($data, 'dangling'), 'route_paths valid, unmatched path and config dangling');
};

$tests['expands custom module deps, service_args with aliases, target-specific hooks vs hook_candidates, enforced deps, search_api, and contrib intersection'] = static function (): void {
    $inventory = loadInventory();
    assert(is_array($inventory['extensions'] ?? null));
    assert(is_array($inventory['extensions']['custom'] ?? null));
    assert(is_array($inventory['extensions']['custom'][0] ?? null));
    assert(is_array($inventory['extensions']['custom'][0]['dependencies'] ?? null));
    assert(is_array($inventory['extensions']['contrib'] ?? null));
    assert(is_array($inventory['custom'] ?? null));
    assert(is_array($inventory['service_args'] ?? null));
    assert(is_array($inventory['search_api_indexes'] ?? null));
    assert(is_array($inventory['config_dependencies'] ?? null));
    assert(is_array($inventory['bundles'] ?? null));
    assert(is_array($inventory['bundles'][1] ?? null));
    assert(is_array($inventory['bundles'][1]['fields'] ?? null));
    // Add a second custom module acme_core as a dependency of acme_api, and acme_addon injecting a service.
    $inventory['extensions']['custom'][] = [
        'name' => 'acme_core',
        'type' => 'module',
        'label' => 'ACME Core',
        'package' => 'ACME',
        'path' => 'modules/custom/acme_core',
        'dependencies' => [],
    ];
    $inventory['extensions']['custom'][] = [
        'name' => 'acme_addon',
        'type' => 'module',
        'label' => 'ACME Addon',
        'package' => 'ACME',
        'path' => 'modules/custom/acme_addon',
        'dependencies' => [],
    ];
    $inventory['extensions']['custom'][] = [
        'name' => 'acme_hook_ext',
        'type' => 'module',
        'label' => 'ACME Hook Ext',
        'package' => 'ACME',
        'path' => 'modules/custom/acme_hook_ext',
        'dependencies' => [],
    ];
    $inventory['extensions']['custom'][0]['dependencies'][] = 'acme:acme_core';
    $inventory['custom'][] = [
        'name' => 'acme_core',
        'package_json' => null,
        'routes' => [],
        'permissions' => [],
        'hooks' => [],
        'event_listeners' => [],
        'plugins' => [],
        'services' => ['acme_core.helper'],
        'blocks' => [],
        'libraries' => [],
        'templates' => [],
        'theme_files' => [],
        'tests' => [],
        'config_entities' => [],
        'config_ignore' => [],
    ];
    $inventory['custom'][] = [
        'name' => 'acme_addon',
        'package_json' => null,
        'routes' => [],
        'permissions' => [],
        'hooks' => [],
        'event_listeners' => [],
        'plugins' => [],
        'services' => ['acme_addon.sync'],
        'blocks' => [],
        'libraries' => [],
        'templates' => [],
        'theme_files' => [],
        'tests' => [],
        'config_entities' => [],
        'config_ignore' => [],
    ];
    $inventory['custom'][] = [
        'name' => 'acme_hook_ext',
        'package_json' => null,
        'routes' => [],
        'permissions' => [],
        'hooks' => ['form_node_api_product_form_alter', 'entity_presave'],
        'event_listeners' => [],
        'plugins' => [],
        'services' => [],
        'blocks' => [],
        'libraries' => [],
        'templates' => [],
        'theme_files' => [],
        'tests' => [],
        'config_entities' => [],
        'config_ignore' => [],
    ];
    // acme_addon.sync injects acme_api.client_alias (which aliases acme_api.client).
    $inventory['service_args']['acme_addon.sync'] = ['acme_api.client_alias'];
    // Add Search API index targeting node.api_product.
    $inventory['search_api_indexes'][] = [
        'id' => 'api_product_index',
        'label' => 'API Product Index',
        'status' => true,
        'server' => 'default',
        'datasources' => ['entity:node' => ['entity_type' => 'node', 'bundles' => ['api_product']]],
        'bundles' => ['node.api_product'],
    ];
    // Add an enforced config dependency.
    $inventory['config_dependencies']['acme.enforced.setting'] = [
        'enforced' => ['config' => ['node.type.api_product']],
    ];
    // Add entity_reference field with empty target_bundles (must NOT pull all user/node bundles).
    $inventory['bundles'][1]['fields'][] = [
        'name' => 'field_related_any_node',
        'type' => 'entity_reference',
        'required' => false,
        'cardinality' => 1,
        'allowed_values' => null,
        'default_value' => null,
        'target_type' => 'node',
        'target_bundles' => [],
        'provider' => 'acme_api',
        'constraints' => [],
    ];
    // Add contrib config_entities to paragraphs that are NOT in scope.
    foreach ($inventory['extensions']['contrib'] as &$contrib) {
        if (is_array($contrib) && 'paragraphs' === ($contrib['project'] ?? null)) {
            assert(is_array($contrib['configs'] ?? null));
            $contrib['configs'][] = ['name' => 'paragraphs.unrelated_setting', 'status' => 'default'];
        }
    }
    unset($contrib);

    $index = write('INDEX_DEEP.md', CATALOG);
    $data = slice(['--index=' . $index, '--feature=partner-api', '--summary'], json_encode($inventory, JSON_THROW_ON_ERROR));

    $exts = at($data, 'in_scope.extensions');
    same(['acme_addon', 'acme_api', 'acme_core', 'acme_hook_ext'], $exts, 'expanded custom extensions via deps, service_args+alias, and target-specific hook');
    same(['api_product_index'], at($data, 'in_scope.search_api_indexes'), 'search_api_indexes bundle extractor');

    $configs = at($data, 'in_scope.configs');
    same(true, in_array('acme.enforced.setting', is_array($configs) ? $configs : [], true), 'enforced config dependency traversed');
    same(false, in_array('paragraphs.unrelated_setting', is_array($configs) ? $configs : [], true), 'unrelated contrib config not pulled in');

    $bundles = at($data, 'in_scope.bundles');
    same(false, in_array('node.article', is_array($bundles) ? $bundles : [], true), 'empty target_bundles does not pull unrelated node bundles');

    $hooks = at($data, 'in_scope.hooks');
    same([['extension' => 'acme_hook_ext', 'hook' => 'form_node_api_product_form_alter']], $hooks, 'target-specific hook');

    $candidates = at($data, 'hook_candidates');
    same(true, in_array(['extension' => 'acme_hook_ext', 'hook' => 'entity_presave'], is_array($candidates) ? $candidates : [], true), 'generic hook reported as hook_candidate');
    same(true, in_array(['extension' => 'acme_theme', 'hook' => 'preprocess_page'], is_array($candidates) ? $candidates : [], true), 'generic theme hook reported as hook_candidate');
};

$tests['computes sibling_overlaps, per-artifact owner_features, and domain batch counts matching --batch-size'] = static function (): void {
    $index = write('INDEX_SIBLING.md', CATALOG);
    $data1 = slice(['--index=' . $index, '--feature=partner-api', '--batch-size=2', '--summary']);
    $data2 = slice(['--index=' . $index, '--feature=partner-api', '--batch-size=12', '--summary']);

    same([['extension' => 'acme_api', 'siblings' => ['partner-portal']]], at($data1, 'sibling_overlaps'), 'shared monolith extension overlap');
    $ownerRoutes = at($data1, 'owner_features.routes');
    $ownerServices = at($data1, 'owner_features.services');
    $ownerPlugins = at($data1, 'owner_features.plugins');
    same(['partner-portal'], is_array($ownerRoutes) ? ($ownerRoutes['acme_api.partner'] ?? null) : null, 'sibling explicitly names route');
    same(['partner-portal'], is_array($ownerServices) ? ($ownerServices['acme.products_controller'] ?? null) : null, 'sibling explicitly names service');
    same(['partner-portal'], is_array($ownerPlugins) ? ($ownerPlugins['block:acme_partner'] ?? null) : null, 'sibling explicitly names plugin');

    $batches2 = at($data1, 'batches.domain');
    same(true, is_array($batches2) && count($batches2) === at($data1, 'counts.domain_batches'), 'domain_batches count matches batches.domain');
    same(true, is_array($batches2) && count($batches2) >= 2, 'batch-size=2 splits domain items into >=2 batches');
    same(1, at($data2, 'counts.domain_batches'), 'batch-size=12 fits into 1 batch');
};

$tests['parity check: flat token splitting and wildcard matching match frontier.php, and catalog write-back passes frontier.php'] = static function (): void {
    // Parity check: same catalog + state with wildcards, punctuation, and route_paths.
    $parityIndex = write('PARITY_INDEX.md', <<<'MD'
        # Product Feature Catalog

        ### 1. [Partner API](./partner-api.md)
        - **Discovery Footprint**: `acme_api`, `paragraphs`, `node.type.api_*; (field_plan)`, `/api/*`, `/old/path`
        MD);

    $frontierData = json_decode(runCli(FRONTIER_SCRIPT, ['--index=' . $parityIndex])['stdout'], true, 512, JSON_THROW_ON_ERROR);
    assert(is_array($frontierData));
    $sliceData = slice(['--index=' . $parityIndex, '--feature=partner-api', '--summary']);
    same(['/old/path'], $frontierData['dangling'] ?? null, 'frontier dangling');
    same(['/old/path'], $sliceData['dangling'] ?? null, 'slice dangling matches frontier');
    same(['/api/*', '/old/path', 'acme_api', 'field_plan', 'node.type.api_*', 'paragraphs'], at($sliceData, 'feature.footprint'), 'flat token splitting strips punctuation and sorts');
    same(true, in_array('node.api_product', is_array(at($sliceData, 'in_scope.bundles')) ? at($sliceData, 'in_scope.bundles') : [], true), 'wildcard node.type.api_* maps node.api_product');

    // Catalog write-back regression: write a complete catalog + state covering all items in inventory.expected.json and verify frontier.php reports empty frontier and dangling.
    $fullIndex = write('FULL_INDEX.md', <<<'MD'
        # Product Feature Catalog

        | Term | Definition | Owning Feature | System Backing |
        |:-----|:-----------|:---------------|:---------------|
        | **API Product** | A product. | [Partner API](./partner-api.md) | `node.type.api_product` |
        | **Subscription** | A plan. | [Partner API](./partner-api.md) | `acme_subscription`, `acme_api.type.*` |
        | **Sync Log** | A sync log. | [Partner API](./partner-api.md) | `acme_sync_log` |
        | **Gadget** | ECK gadget. | [Partner API](./partner-api.md) | `eck.eck_type.thing.gadget` |
        | **CTA** | Paragraph CTA. | [Partner API](./partner-api.md) | `paragraphs.paragraphs_type.cta` |
        | **Region** | Taxonomy region. | [Partner API](./partner-api.md) | `taxonomy.vocabulary.regions` |

        ### Interactive Personas
        - **Partner**: Uses the API. *(System representation: `user.role.partner`)*
        - **Anonymous**: Public user. *(System representation: `user.role.anonymous`)*
        - **Authenticated**: Logged-in user. *(System representation: `user.role.authenticated`)*
        - **Group Member**: Member. *(System representation: `group.role.partner_org-member`)*

        ### 1. [Partner API](./partner-api.md)
        - **Personas Served**: Partner, Anonymous, Authenticated, Group Member
        - **Discovery Footprint**: `acme_api`, `acme_theme`, `paragraphs`, `eck`, `entity`, `entity_reference_revisions`, `externalauth`, `flexible_permissions`, `group`, `samlauth`, `workflows.workflow.editorial`, `/api/products`
        MD);
    $fullState = write('full-state.json', (string) json_encode(['excluded' => [
        ['item' => 'extension:acme_tools', 'disposition' => 'local', 'reason' => 'Local split module.'],
        ['item' => 'contrib:config_split', 'disposition' => 'local', 'reason' => 'Local split module.'],
        ['item' => 'bundle:node.page', 'disposition' => 'brochureware', 'reason' => 'Editorial pages.'],
        ['item' => 'bundle:group.partner_org', 'disposition' => 'plumbing', 'reason' => 'Group container.'],
        ['item' => 'bundle:group_relationship.partner_org-group_membership', 'disposition' => 'plumbing', 'reason' => 'Group membership.'],
    ]]));

    $writebackFrontier = json_decode(runCli(FRONTIER_SCRIPT, ['--index=' . $fullIndex, '--state=' . $fullState])['stdout'], true, 512, JSON_THROW_ON_ERROR);
    assert(is_array($writebackFrontier));
    same([], $writebackFrontier['frontier'] ?? null, 'catalog write-back leaves empty frontier');
    same([], $writebackFrontier['dangling'] ?? null, 'catalog write-back leaves empty dangling');
    same([], $writebackFrontier['stale'] ?? null, 'catalog write-back leaves empty stale');
};

$tests['presentation slice includes routes, controllers/forms, views, blocks, libraries, templates, theme files, theme hooks, and package_json'] = static function (): void {
    $index = write('INDEX_PRES.md', <<<'MD'
        # Product Feature Catalog

        ### 1. [Partner API](./partner-api.md)
        - **Personas Served**: Partner
        - **Discovery Footprint**: `acme_api`, `acme_theme`, `node.type.api_product`, `/api/products`
        MD);
    $data = slice(['--index=' . $index, '--feature=partner-api', '--slice=presentation']);

    same('presentation', at($data, 'slice'), 'slice name');
    same('partner-api', at($data, 'feature.slug'), 'feature slug');

    $routes = at($data, 'routes');
    assert(is_array($routes));
    $routeNames = array_column($routes, 'name');
    same(true, in_array('acme_api.products', $routeNames, true), 'custom route included');
    same(true, in_array('acme_api.subscription', $routeNames, true), 'form route included');

    $cf = at($data, 'controllers_and_forms');
    assert(is_array($cf));
    $cfRoutes = array_column($cf, 'route');
    same(true, in_array('acme_api.products', $cfRoutes, true), 'controller extracted');
    same(true, in_array('acme_api.subscription', $cfRoutes, true), 'form extracted');

    $views = at($data, 'views');
    assert(is_array($views));
    same(['api_products'], array_column($views, 'id'), 'in-scope views included');

    $blocks = at($data, 'blocks');
    assert(is_array($blocks));
    same(true, in_array('acme_partner', array_column($blocks, 'id'), true), 'block plugin included');

    $libraries = at($data, 'libraries');
    assert(is_array($libraries));
    same(true, in_array('products', array_column($libraries, 'name'), true), 'acme_api library included');
    same(true, in_array('global', array_column($libraries, 'name'), true), 'acme_theme library included');

    $templates = at($data, 'templates');
    assert(is_array($templates));
    same(true, in_array(['extension' => 'acme_api', 'template' => 'templates/acme-products.html.twig'], $templates, true), 'module template included');
    same(true, in_array(['extension' => 'acme_theme', 'template' => 'templates/page--api-products.html.twig'], $templates, true), 'theme template included');

    same([['extension' => 'acme_theme', 'file' => 'acme_theme.theme']], at($data, 'theme_files'), 'theme_files included');
    same(
        [['extension' => 'acme_theme', 'hook' => 'preprocess_page', 'kind' => 'candidate']],
        at($data, 'theme_hooks'),
        'theme hooks included',
    );
    same(
        [
            ['extension' => 'acme_api', 'package_json' => false],
            ['extension' => 'acme_theme', 'package_json' => true],
        ],
        at($data, 'package_json'),
        'package_json indicators included',
    );
};

$tests['domain and domain:{n} slices include enriched services, plugins, hooks, listeners, entities, bundles, workflows, search_api, contrib/configs, and sibling ownership matching --summary batches'] = static function (): void {
    $inventory = loadInventory();
    assert(is_array($inventory['search_api_indexes'] ?? null));
    $inventory['search_api_indexes'][] = [
        'id' => 'api_product_index',
        'label' => 'API Product Index',
        'status' => true,
        'server' => 'default',
        'datasources' => ['entity:node' => ['entity_type' => 'node', 'bundles' => ['api_product']]],
        'bundles' => ['node.api_product'],
    ];
    $stdin = json_encode($inventory, JSON_THROW_ON_ERROR);
    $index = write('INDEX_DOMAIN.md', CATALOG);

    $summary = slice(['--index=' . $index, '--feature=partner-api', '--batch-size=2', '--summary'], $stdin);
    $full = slice(['--index=' . $index, '--feature=partner-api', '--slice=domain'], $stdin);

    same('domain', at($full, 'slice'), 'unbatched domain slice name');
    same(null, at($full, 'batch'), 'unbatched domain has null batch');

    $services = at($full, 'services');
    assert(is_array($services));
    $byId = [];
    foreach ($services as $svc) {
        assert(is_array($svc));
        $svcId = $svc['id'] ?? null;
        assert(is_string($svcId));
        $byId[$svcId] = $svc;
    }

    $syncSubscriber = implode('\\', ['Drupal', 'acme_api', 'EventSubscriber', 'SyncSubscriber']);
    $partnerBlock = implode('\\', ['Drupal', 'acme_api', 'Plugin', 'Block', 'PartnerBlock']);
    same(['acme_api.client_alias'], $byId['acme_api.client']['aliases'] ?? null, 'service aliases resolved');
    same(['event_subscriber'], $byId[$syncSubscriber]['tags'] ?? null, 'service tags merged');
    same(true, isset($byId['acme.products_controller']['args']), 'service args included');

    $plugins = at($full, 'plugins');
    assert(is_array($plugins));
    same(true, in_array(['extension' => 'acme_api', 'type' => 'block', 'id' => 'acme_partner', 'class' => $partnerBlock], $plugins, true), 'plugins included');

    $listeners = at($full, 'event_listeners');
    assert(is_array($listeners));
    same(true, in_array(['extension' => 'acme_api', 'event' => 'kernel.request', 'listener' => $syncSubscriber . '::onRequest'], $listeners, true), 'event listeners included');

    $bundles = at($full, 'bundles');
    assert(is_array($bundles));
    $bundleKeys = [];
    foreach ($bundles as $b) {
        assert(is_array($b) && is_string($b['entity_type'] ?? null) && is_string($b['bundle'] ?? null));
        $bundleKeys[] = $b['entity_type'] . '.' . $b['bundle'];
    }
    same(true, in_array('node.api_product', $bundleKeys, true), 'bundle included');

    $entities = at($full, 'entities');
    assert(is_array($entities));
    same(true, in_array('acme_subscription', array_column($entities, 'id'), true), 'in-scope entity type included');

    same(['editorial'], array_column(is_array(at($full, 'workflows')) ? at($full, 'workflows') : [], 'id'), 'workflows included');
    same(['api_product_index'], array_column(is_array(at($full, 'search_api_indexes')) ? at($full, 'search_api_indexes') : [], 'id'), 'search_api_indexes included');
    same(['paragraphs'], array_column(is_array(at($full, 'contrib')) ? at($full, 'contrib') : [], 'project'), 'contrib included');
    same([['extension' => 'acme_api', 'siblings' => ['partner-portal']]], at($full, 'sibling_overlaps'), 'sibling_overlaps included');
    $ownerRoutes = at($full, 'owner_features.routes');
    same(['partner-portal'], is_array($ownerRoutes) ? ($ownerRoutes['acme_api.partner'] ?? null) : null, 'owner_features included');

    $batches = at($summary, 'batches.domain');
    assert(is_array($batches));
    $reconstructed = [];
    $reconstructedServices = [];
    foreach (array_keys($batches) as $idx) {
        $n = $idx + 1;
        $batchSlice = slice(['--index=' . $index, '--feature=partner-api', '--batch-size=2', '--slice=domain:' . $n], $stdin);
        same('domain:' . $n, at($batchSlice, 'slice'), 'batch slice name');
        same($n, at($batchSlice, 'batch.index'), 'batch index');
        same(count($batches), at($batchSlice, 'batch.total'), 'batch total matches summary');
        same($batches[$idx], at($batchSlice, 'batch.items'), 'batch items match summary');
        $items = at($batchSlice, 'batch.items');
        assert(is_array($items));
        array_push($reconstructed, ...$items);
        $batchSvcs = at($batchSlice, 'services');
        assert(is_array($batchSvcs));
        foreach ($batchSvcs as $bs) {
            assert(is_array($bs) && is_string($bs['id'] ?? null));
            $reconstructedServices[] = $bs['id'];
        }
    }

    sort($reconstructedServices);
    $fullServiceIds = array_keys($byId);
    sort($fullServiceIds);
    same($fullServiceIds, array_values(array_unique($reconstructedServices)), 'all domain:{n} batches cover all domain services');

    $flatSummary = [];
    foreach ($batches as $b) {
        assert(is_array($b));
        array_push($flatSummary, ...$b);
    }

    same($flatSummary, $reconstructed, 'all domain:{n} batches cover exact summary batches');
};

$tests['access slice resolves roles across all dimensions and includes permissions, access checks, altered routes, storage_audit, config_overridden, and governance'] = static function (): void {
    $inventory = loadInventory();
    assert(is_array($inventory['roles'] ?? null));
    assert(is_array($inventory['config_overridden'] ?? null));
    // Add synthetic roles covering admin, entity admin perm, bundle CRUD perm, workflow transition perm, route _role, and unrelated role.
    $inventory['roles'][] = [
        'entity_type' => 'user_role',
        'id' => 'administrator',
        'label' => 'Administrator',
        'provider' => 'user',
        'config' => 'user.role.administrator',
        'is_admin' => true,
        'permissions' => [],
    ];
    $inventory['roles'][] = [
        'entity_type' => 'user_role',
        'id' => 'sub_manager',
        'label' => 'Subscription Manager',
        'provider' => 'user',
        'config' => 'user.role.sub_manager',
        'is_admin' => false,
        'permissions' => ['administer acme subscriptions'],
    ];
    $inventory['roles'][] = [
        'entity_type' => 'user_role',
        'id' => 'product_editor',
        'label' => 'Product Editor',
        'provider' => 'user',
        'config' => 'user.role.product_editor',
        'is_admin' => false,
        'permissions' => ['edit any api_product content'],
    ];
    $inventory['roles'][] = [
        'entity_type' => 'user_role',
        'id' => 'moderator',
        'label' => 'Moderator',
        'provider' => 'user',
        'config' => 'user.role.moderator',
        'is_admin' => false,
        'permissions' => ['use editorial transition publish'],
    ];
    $inventory['roles'][] = [
        'entity_type' => 'group_role',
        'id' => 'partner_org-api_admin',
        'label' => 'Group API Admin',
        'provider' => 'group',
        'config' => 'group.role.partner_org-api_admin',
        'is_admin' => false,
        'permissions' => ['create group_node:api_product entity'],
    ];
    $inventory['roles'][] = [
        'entity_type' => 'group_role',
        'id' => 'other_org-outsider',
        'label' => 'Other Org Outsider',
        'provider' => 'group',
        'config' => 'group.role.other_org-outsider',
        'is_admin' => false,
        'permissions' => ['view group'],
    ];
    $inventory['roles'][] = [
        'entity_type' => 'user_role',
        'id' => 'unrelated_blogger',
        'label' => 'Unrelated Blogger',
        'provider' => 'user',
        'config' => 'user.role.unrelated_blogger',
        'is_admin' => false,
        'permissions' => ['edit own article content'],
    ];
    $inventory['config_overridden'][] = 'views.view.api_products';
    $inventory['config_overridden'][] = 'system.site';

    $index = write('INDEX_ACCESS.md', CATALOG);
    $data = slice(['--index=' . $index, '--feature=partner-api', '--slice=access'], json_encode($inventory, JSON_THROW_ON_ERROR));

    same('access', at($data, 'slice'), 'slice name');

    $roles = at($data, 'roles');
    assert(is_array($roles));
    $roleIds = [];
    foreach ($roles as $r) {
        assert(is_array($r) && is_string($r['entity_type'] ?? null) && is_string($r['id'] ?? null));
        $roleIds[] = $r['entity_type'] . ':' . $r['id'];
    }
    same(true, in_array('user_role:administrator', $roleIds, true), 'admin role resolved');
    same(true, in_array('user_role:partner', $roleIds, true), 'persona + route _role + ext permission role resolved');
    same(true, in_array('user_role:sub_manager', $roleIds, true), 'entity admin permission role resolved');
    same(true, in_array('user_role:product_editor', $roleIds, true), 'bundle CRUD permission role resolved');
    same(true, in_array('user_role:moderator', $roleIds, true), 'workflow transition permission role resolved');
    same(true, in_array('group_role:partner_org-api_admin', $roleIds, true), 'group role with bundle permission resolved');
    same(false, in_array('group_role:other_org-outsider', $roleIds, true), 'unrelated group_role excluded');
    same(false, in_array('user_role:unrelated_blogger', $roleIds, true), 'unrelated role excluded');

    $customPerms = at($data, 'custom_permissions');
    assert(is_array($customPerms));
    same(true, in_array(['extension' => 'acme_api', 'permission' => 'access acme api'], $customPerms, true), 'custom permissions included');

    $accessChecks = at($data, 'custom_access_checks');
    assert(is_array($accessChecks));
    $targets = array_column($accessChecks, 'target');
    $subAccess = '\\' . implode('\\', ['Drupal', 'acme_api', 'Access', 'SubscriptionAccess::access']);
    same(true, in_array($subAccess, $targets, true), 'route _custom_access included');

    $altered = at($data, 'altered_access_routes');
    assert(is_array($altered));
    same(['view.api_products.page_1'], array_column($altered, 'name'), 'in-scope altered_access_routes included');

    $audit = at($data, 'storage_audit');
    assert(is_array($audit));
    same(true, in_array('node.api_product', array_column($audit, 'bundle'), true), 'storage_audit for in-scope bundle');

    same(['views.view.api_products'], at($data, 'config_overridden'), 'only in-scope config_overridden included');
    same(true, is_array(at($data, 'governance.config_drift')), 'governance config_drift included');
    same(true, is_array(at($data, 'governance.config_splits')), 'governance config_splits included');
};

$tests['tests slice includes pre-classified extension tests and site_tests including playwright and cypress'] = static function (): void {
    $inventory = loadInventory();
    assert(is_array($inventory['site_tests'] ?? null));
    $inventory['site_tests']['playwright'] = ['tests/playwright/api_products.spec.ts'];
    $inventory['site_tests']['cypress'] = ['cypress/e2e/api_products.cy.js'];

    $index = write('INDEX_TESTS.md', CATALOG);
    $data = slice(['--index=' . $index, '--feature=partner-api', '--slice=tests'], json_encode($inventory, JSON_THROW_ON_ERROR));

    same('tests', at($data, 'slice'), 'slice name');
    same(
        [
            [
                'extension' => 'acme_api',
                'tests' => [
                    'Unit' => ['tests/src/Unit/ClientTest.php'],
                    'Kernel' => ['tests/src/Kernel/SubscriptionKernelTest.php'],
                    'Functional' => ['tests/src/Functional/ProductsControllerTest.php'],
                    'FunctionalJavascript' => [],
                    'ExistingSite' => [],
                    'ExistingSiteJavascript' => [],
                ],
            ],
        ],
        at($data, 'extension_tests'),
        'pre-classified extension tests included',
    );
    same(
        [
            'php' => ['tests/src/ExistingSite/SmokeTest.php'],
            'behat' => ['features/api_products.feature'],
            'playwright' => ['tests/playwright/api_products.spec.ts'],
            'cypress' => ['cypress/e2e/api_products.cy.js'],
        ],
        at($data, 'site_tests'),
        'site_tests includes php, behat, playwright, and cypress',
    );
};

$tests['supports cross-cutting contrib/config-only value loops without custom modules and produces deterministic JSON'] = static function (): void {
    $index = write('INDEX_CONTRIB_ONLY.md', <<<'MD'
        # Product Feature Catalog

        ### Interactive Personas
        - **Partner**: Authenticates via SSO. *(System representation: `user.role.partner`)*

        ### 1. [SSO Onboarding](./sso-onboarding.md)
        - **Business Value & Outcome**: Partners sign in via SAML and land on the API catalog.
        - **Personas Served**: Partner
        - **Discovery Footprint**: `samlauth`, `externalauth`, `views.view.api_products`
        MD);

    $summary = slice(['--index=' . $index, '--feature=sso-onboarding', '--batch-size=2', '--summary']);
    same([], at($summary, 'in_scope.extensions'), 'no custom extensions');
    same(['externalauth', 'samlauth'], at($summary, 'in_scope.contrib'), 'contrib projects in scope');
    same(['api_products'], at($summary, 'in_scope.views'), 'view in scope');

    $pres = slice(['--index=' . $index, '--feature=sso-onboarding', '--slice=presentation']);
    same(['api_products'], array_column(is_array(at($pres, 'views')) ? at($pres, 'views') : [], 'id'), 'presentation includes view');

    $dom1 = slice(['--index=' . $index, '--feature=sso-onboarding', '--batch-size=2', '--slice=domain:1']);
    same('domain:1', at($dom1, 'slice'), 'domain:1 works without custom modules');
    same(['externalauth', 'samlauth'], array_column(is_array(at($dom1, 'contrib')) ? at($dom1, 'contrib') : [], 'project'), 'domain:1 includes contrib projects');
    same(true, in_array('views.view.api_products', array_column(is_array(at($dom1, 'configs')) ? at($dom1, 'configs') : [], 'name'), true), 'domain:1 includes config');

    $acc = slice(['--index=' . $index, '--feature=sso-onboarding', '--slice=access']);
    $roleIds = array_column(is_array(at($acc, 'roles')) ? at($acc, 'roles') : [], 'id');
    same(true, in_array('partner', $roleIds, true), 'access resolves persona and view perm role');
    same(['view.api_products.page_1'], array_column(is_array(at($acc, 'altered_access_routes')) ? at($acc, 'altered_access_routes') : [], 'name'), 'access includes view altered route');

    $testsSlice = slice(['--index=' . $index, '--feature=sso-onboarding', '--slice=tests']);
    same([], at($testsSlice, 'extension_tests'), 'tests slice has empty extension_tests');
    same(['tests/src/ExistingSite/SmokeTest.php'], at($testsSlice, 'site_tests.php'), 'tests slice includes site_tests');

    foreach (['presentation', 'domain', 'access', 'tests'] as $lens) {
        $run1 = runCli(SCRIPT, ['--index=' . $index, '--feature=sso-onboarding', '--slice=' . $lens]);
        $run2 = runCli(SCRIPT, ['--index=' . $index, '--feature=sso-onboarding', '--slice=' . $lens]);
        same($run1['stdout'], $run2['stdout'], $lens . ' output is deterministic across runs');
    }
};

$tests['summary passes config_drift through verbatim after batches and falls back to null'] = static function (): void {
    $index = write('INDEX_SUMMARY_DRIFT.md', CATALOG);

    // Default fixture: three-key config_drift object, final key after batches.
    $defaultSummary = slice(['--index=' . $index, '--feature=partner-api', '--summary']);
    $keys = array_keys($defaultSummary);
    same('warnings', $keys[count($keys) - 1], 'warnings is the final key in --summary');
    same('config_drift', $keys[count($keys) - 2], 'config_drift precedes warnings in --summary');
    same('batches', $keys[count($keys) - 3], 'config_drift immediately follows batches');
    same(['only_active' => [], 'only_sync' => [], 'different' => []], at($defaultSummary, 'config_drift'), 'default fixture passes three-key config_drift');

    // Populated drift including collection-prefixed names passes through verbatim.
    $populatedDrift = [
        'only_active' => ['system.site', 'language.fr:system.site'],
        'only_sync' => ['views.view.archive'],
        'different' => ['language.de:node.type.api_product', 'user.role.partner'],
    ];
    $inventoryPopulated = loadInventory();
    $inventoryPopulated['config_drift'] = $populatedDrift;
    $populatedSummary = slice(
        ['--index=' . $index, '--feature=partner-api', '--summary'],
        json_encode($inventoryPopulated, JSON_THROW_ON_ERROR),
    );
    same($populatedDrift, at($populatedSummary, 'config_drift'), 'populated config_drift passes through verbatim');

    // Explicit null.
    $inventoryNull = loadInventory();
    $inventoryNull['config_drift'] = null;
    $nullSummary = slice(
        ['--index=' . $index, '--feature=partner-api', '--summary'],
        json_encode($inventoryNull, JSON_THROW_ON_ERROR),
    );
    same(true, array_key_exists('config_drift', $nullSummary), 'explicit null keeps config_drift key present');
    same(null, $nullSummary['config_drift'], 'explicit null preserves null value');

    // Omitted key.
    $inventoryOmitted = loadInventory();
    unset($inventoryOmitted['config_drift']);
    $omittedSummary = slice(
        ['--index=' . $index, '--feature=partner-api', '--summary'],
        json_encode($inventoryOmitted, JSON_THROW_ON_ERROR),
    );
    same(true, array_key_exists('config_drift', $omittedSummary), 'omitted config_drift still reports key present');
    same(null, $omittedSummary['config_drift'], 'omitted config_drift falls back to null');
};

$tests['access slice passes governance.config_drift through and falls back to null'] = static function (): void {
    $index = write('INDEX_ACCESS_DRIFT.md', CATALOG);

    // Explicit null.
    $inventoryNull = loadInventory();
    $inventoryNull['config_drift'] = null;
    $nullAccess = slice(
        ['--index=' . $index, '--feature=partner-api', '--slice=access'],
        json_encode($inventoryNull, JSON_THROW_ON_ERROR),
    );
    $nullGov = at($nullAccess, 'governance');
    assert(is_array($nullGov));
    same(true, array_key_exists('config_drift', $nullGov), 'explicit null keeps governance.config_drift key present');
    same(null, $nullGov['config_drift'], 'explicit null preserves null value in governance.config_drift');

    // Omitted key.
    $inventoryOmitted = loadInventory();
    unset($inventoryOmitted['config_drift']);
    $omittedAccess = slice(
        ['--index=' . $index, '--feature=partner-api', '--slice=access'],
        json_encode($inventoryOmitted, JSON_THROW_ON_ERROR),
    );
    $omittedGov = at($omittedAccess, 'governance');
    assert(is_array($omittedGov));
    same(true, array_key_exists('config_drift', $omittedGov), 'omitted config_drift keeps governance.config_drift key present');
    same(null, $omittedGov['config_drift'], 'omitted config_drift falls back to null in governance.config_drift');
};

$tests['fails fast on legacy 3-column Domain Glossary table'] = static function (): void {
    $legacyIndex = write('INDEX_LEGACY_GLOSSARY.md', <<<'MD'
        # Product Feature Catalog

        ## Domain Glossary

        | Term | Definition | System Backing |
        |:-----|:-----------|:---------------|
        | **API Product** | A published API offering. | `node.type.api_product` |

        ### 1. [Partner API](./partner-api.md)
        - **Personas Served**: Partner
        - **Discovery Footprint**: `acme_api`
        MD);

    $result = runCli(SCRIPT, ['--index=' . $legacyIndex, '--feature=partner-api', '--summary']);
    same(1, $result['exit'], 'legacy 3-column glossary exits 1');
    same(true, str_contains($result['stderr'], 'missing required column(s): Owning Feature'), 'stderr names missing Owning Feature column clearly');
};

$tests['resolves reordered 4-column Domain Glossary headers by name'] = static function (): void {
    $reorderedIndex = write('INDEX_REORDERED_GLOSSARY.md', <<<'MD'
        # Product Feature Catalog

        ## Domain Glossary

        | System Backing | Owning Feature | Term | Definition |
        |:---------------|:---------------|:-----|:-----------|
        | `node.type.api_product` | [Partner API](./partner-api.md) | **API Product** | A published \| API offering. |
        | `acme_subscription`, `acme_api.type.*` | [Partner API](./partner-api.md) | **Subscription** | A partner plan subscription. |

        ```markdown
        | Term | Definition |
        |:-----|:-----------|
        | **Fenced** | Ignored table inside code fence. |
        ```

        ### 1. [Partner API](./partner-api.md)
        - **Personas Served**: Partner
        - **Discovery Footprint**: `acme_api`, `node.type.api_product`
        MD);

    $data = slice(['--index=' . $reorderedIndex, '--feature=partner-api', '--summary']);
    same('API Product', at($data, 'glossary.0.term'), 'term resolved from Term column');
    same('A published \| API offering.', at($data, 'glossary.0.definition'), 'definition with escaped pipe resolved from Definition column');
    same('`node.type.api_product`', at($data, 'glossary.0.system_backing'), 'system_backing resolved from System Backing column');
    same(['node.type.api_product'], at($data, 'glossary.0.tokens'), 'tokens extracted from System Backing column');
    same('`acme_subscription`, `acme_api.type.*`', at($data, 'glossary.1.system_backing'), 'second row system_backing resolved');
    same(['acme_api.type.*', 'acme_subscription'], at($data, 'glossary.1.tokens'), 'second row tokens extracted and sorted');
    same(2, count(is_array(at($data, 'glossary')) ? at($data, 'glossary') : []), 'fenced table is ignored');
};

$tests['fails fast on Domain Glossary table missing required columns and malformed rows'] = static function (): void {
    $missingColsIndex = write('INDEX_MISSING_GLOSSARY_COLS.md', <<<'MD'
        # Product Feature Catalog

        ## Domain Glossary

        | Definition | Owning Feature |
        |:-----------|:---------------|
        | A published API offering. | [Partner API](./partner-api.md) |

        ### 1. [Partner API](./partner-api.md)
        - **Personas Served**: Partner
        - **Discovery Footprint**: `acme_api`
        MD);

    $missingResult = runCli(SCRIPT, ['--index=' . $missingColsIndex, '--feature=partner-api', '--summary']);
    same(1, $missingResult['exit'], 'missing required glossary columns exits 1');
    same(true, str_contains($missingResult['stderr'], 'Term'), 'stderr names missing Term column');
    same(true, str_contains($missingResult['stderr'], 'System Backing'), 'stderr names missing System Backing column');

    $malformedRowIndex = write('INDEX_MALFORMED_GLOSSARY_ROW.md', <<<'MD'
        # Product Feature Catalog

        ## Domain Glossary

        | Term | Definition | Owning Feature | System Backing |
        |:-----|:-----------|:---------------|:---------------|
        | **API Product** | A published API offering. | `node.type.api_product` |

        ### 1. [Partner API](./partner-api.md)
        - **Personas Served**: Partner
        - **Discovery Footprint**: `acme_api`
        MD);

    $malformedResult = runCli(SCRIPT, ['--index=' . $malformedRowIndex, '--feature=partner-api', '--summary']);
    same(1, $malformedResult['exit'], 'malformed glossary row exits 1');
    same(true, str_contains($malformedResult['stderr'], 'at line 7'), 'stderr includes failing row line number');
    same(true, str_contains($malformedResult['stderr'], '3 column(s), expected 4'), 'stderr reports mismatched column count');
};

$tests['summary passes inventory warnings through and defaults to empty list when absent'] = static function (): void {
    $index = write('INDEX_WARNINGS.md', <<<'MD'
        # Product Feature Catalog

        ## Domain Glossary

        | Term | Definition | Owning Feature | System Backing |
        |:-----|:-----------|:---------------|:---------------|
        | **API Product** | A published API offering. | [Partner API](./partner-api.md) | `node.type.api_product` |

        ### 1. [Partner API](./partner-api.md)
        - **Personas Served**: Partner
        - **Discovery Footprint**: `acme_api`, `node.type.api_product`
        MD);

    $expectedWarnings = [
        ['source' => 'plugin.manager.acme_broken', 'error' => 'RuntimeException: Simulated broken plugin deriver.', 'subdir' => 'Plugin/AcmeBroken'],
    ];
    $summary = slice(['--index=' . $index, '--feature=partner-api', '--summary']);
    same($expectedWarnings, $summary['warnings'] ?? null, 'summary carries inventory warnings');

    $inventory = loadInventory();
    unset($inventory['warnings']);
    $legacySummary = slice(['--index=' . $index, '--feature=partner-api', '--summary'], json_encode($inventory, JSON_THROW_ON_ERROR));
    same([], $legacySummary['warnings'] ?? null, 'legacy inventory without warnings defaults to []');
};

/**
 * @param array<string, mixed> $inventory
 * @param list<string> $services
 *
 * @return array<string, mixed>
 */
function addCustomExtension(array $inventory, string $name, array $services = []): array
{
    assert(is_array($inventory['extensions'] ?? null));
    assert(is_array($inventory['extensions']['custom'] ?? null));
    assert(is_array($inventory['custom'] ?? null));

    $inventory['extensions']['custom'][] = [
        'name' => $name,
        'type' => 'module',
        'path' => 'modules/custom/' . $name,
        'dependencies' => [],
    ];
    $inventory['custom'][] = [
        'name' => $name,
        'package_json' => null,
        'routes' => [],
        'permissions' => [],
        'hooks' => [],
        'event_listeners' => [],
        'plugins' => [],
        'services' => $services,
        'blocks' => [],
        'libraries' => [],
        'templates' => [],
        'theme_files' => [],
        'tests' => [],
        'config_entities' => [],
        'config_ignore' => [],
    ];

    return $inventory;
}

$tests['expands cross-owner service alias into one-hop extensions'] = static function (): void {
    $inventory = addCustomExtension(loadInventory(), 'acme_decorator', ['acme_decorator.client']);
    assert(is_array($inventory['custom'] ?? null));
    assert(is_array($inventory['service_aliases'] ?? null));
    // In a compiled container, an alias replaces the original service definition.
    foreach ($inventory['custom'] as &$customEntry) {
        if (is_array($customEntry) && 'acme_api' === ($customEntry['name'] ?? null) && is_array($customEntry['services'] ?? null)) {
            $customEntry['services'] = array_values(array_filter(
                $customEntry['services'],
                static fn(mixed $svc): bool => 'acme_api.client' !== $svc,
            ));
        }
    }
    unset($customEntry);
    $inventory['service_aliases']['acme_api.client'] = 'acme_decorator.client';

    $index = write('INDEX_CROSS_ALIAS.md', CATALOG);
    $data = slice(['--index=' . $index, '--feature=partner-api', '--summary'], json_encode($inventory, JSON_THROW_ON_ERROR));
    $exts = at($data, 'in_scope.extensions');
    same(true, in_array('acme_decorator', is_array($exts) ? $exts : [], true), 'alias target owner pulled into scope');

    // Reverse direction: alias ID owned by acme_aliaser pointing to seeded service.
    $inventory2 = addCustomExtension(loadInventory(), 'acme_aliaser');
    assert(is_array($inventory2['service_aliases'] ?? null));
    $inventory2['service_aliases']['acme_aliaser.api_client'] = 'acme_api.client';

    $data2 = slice(['--index=' . $index, '--feature=partner-api', '--summary'], json_encode($inventory2, JSON_THROW_ON_ERROR));
    $exts2 = at($data2, 'in_scope.extensions');
    same(true, in_array('acme_aliaser', is_array($exts2) ? $exts2 : [], true), 'alias ID owner pulled into scope');
};

$tests['expands cross-owner inlined private service into one-hop extensions'] = static function (): void {
    $inventory = addCustomExtension(loadInventory(), 'acme_inliner');
    assert(is_array($inventory['private_services'] ?? null));
    $inventory['private_services'][] = [
        'id' => '.acme_inliner.inner',
        'class' => 'Drupal\\acme_inliner\\' . 'InnerHelper',
        'owner' => 'acme_inliner',
        'parent' => 'acme_api.client',
    ];

    $index = write('INDEX_CROSS_PRIVATE.md', CATALOG);
    $data = slice(['--index=' . $index, '--feature=partner-api', '--summary'], json_encode($inventory, JSON_THROW_ON_ERROR));
    $exts = at($data, 'in_scope.extensions');
    same(true, in_array('acme_inliner', is_array($exts) ? $exts : [], true), 'inlined private service owner pulled into scope');

    // Reverse direction: private service owned by seeded module, parent owned by acme_decorator.
    $inventory2 = addCustomExtension(loadInventory(), 'acme_decorator', ['acme_decorator.client']);
    assert(is_array($inventory2['private_services'] ?? null));
    $inventory2['private_services'][] = [
        'id' => 'acme_decorator.client.inner',
        'class' => 'Drupal\\acme_api\\' . 'Client',
        'owner' => 'acme_api',
        'parent' => 'acme_decorator.client',
    ];

    $data2 = slice(['--index=' . $index, '--feature=partner-api', '--summary'], json_encode($inventory2, JSON_THROW_ON_ERROR));
    $exts2 = at($data2, 'in_scope.extensions');
    same(true, in_array('acme_decorator', is_array($exts2) ? $exts2 : [], true), 'parent owner of seeded inlined private service pulled into scope');
};

$tests['expands cross-owner class-swapped service into one-hop extensions'] = static function (): void {
    $inventory = addCustomExtension(loadInventory(), 'acme_swap', ['acme_api.swapped_service']);

    $index = write('INDEX_CROSS_SWAP.md', CATALOG);
    $data = slice(['--index=' . $index, '--feature=partner-api', '--summary'], json_encode($inventory, JSON_THROW_ON_ERROR));
    $exts = at($data, 'in_scope.extensions');
    same(true, in_array('acme_swap', is_array($exts) ? $exts : [], true), 'class-swap owner pulled into scope from ID owner');

    // Reverse direction: swapper seeded, original ID owner pulled into scope.
    $indexSwap = write('INDEX_CROSS_SWAP_REV.md', <<<'MD'
        # Product Feature Catalog

        ## Domain Glossary

        | Term | Definition | Owning Feature | System Backing |
        |:-----|:-----------|:---------------|:---------------|
        | **API Product** | A published API offering. | [Swap Feature](./swap-feature.md) | `acme_swap` |

        ### 1. [Swap Feature](./swap-feature.md)
        - **Personas Served**: Partner
        - **Discovery Footprint**: `acme_swap`
        MD);
    $data2 = slice(['--index=' . $indexSwap, '--feature=swap-feature', '--summary'], json_encode($inventory, JSON_THROW_ON_ERROR));
    $exts2 = at($data2, 'in_scope.extensions');
    same(true, in_array('acme_api', is_array($exts2) ? $exts2 : [], true), 'original ID owner pulled into scope from seeded class-swap owner');
};

$failures = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo 'ok - ', $name, "\n";
    } catch (Throwable $throwable) {
        ++$failures;
        echo 'not ok - ', $name, ': ', $throwable->getMessage(), "\n";
    }
}

echo count($tests) . ' tests, ' . $failures . " failures\n";
exit($failures > 0 ? 1 : 0);
