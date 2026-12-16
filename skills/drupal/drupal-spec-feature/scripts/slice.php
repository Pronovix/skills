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

namespace DrupalSpecFeature\Slice;

use RuntimeException;
use Throwable;

const USAGE = <<<'TXT'
    Usage: php slice.php [options] < {inventory}

    Read inventory JSON from stdin. Parse the catalog and state file.
    Expand one feature footprint across one hop and print a summary report.

    Options:
      --index={path}      Required. Feature catalog file (INDEX.md).
      --feature={slug}    Required. Target feature slug (./{slug}.md).
      --state={path}      Optional. Discovery state file (.discover-state.json).
                          Missing file means no exclusions.
      --batch-size={n}    Optional. Maximum domain items per batch. Default: 12.
      --summary           Print the summary JSON report.

    Exit codes: 0 success, 1 unreadable file or missing feature, 2 usage error.
    TXT;

const DISPOSITIONS = ['plumbing', 'brochureware', 'sediment', 'local'];

const GENERIC_HOOKS = [
    'cron',
    'install',
    'uninstall',
    'schema',
    'requirements',
    'help',
    'theme',
    'mail',
    'tokens',
    'token_info',
    'library_info_build',
    'library_info_alter',
    'entity_presave',
    'entity_insert',
    'entity_update',
    'entity_delete',
    'entity_load',
    'entity_view',
    'entity_access',
    'entity_create_access',
    'entity_field_access',
    'entity_base_field_info',
    'entity_bundle_field_info',
    'entity_type_alter',
    'entity_bundle_info_alter',
    'node_access',
    'node_grants',
    'node_access_records',
    'form_alter',
    'views_data',
    'views_data_alter',
    'views_query_alter',
    'views_pre_view',
    'preprocess_page',
    'preprocess_html',
    'preprocess_block',
    'preprocess_node',
    'preprocess_field',
    'preprocess_views_view',
    'theme_suggestions_alter',
];

final class UsageException extends RuntimeException {}

final readonly class Item
{
    /**
     * @param list<string> $names
     * @param list<string> $extensions
     */
    public function __construct(
        public string $key,
        public string $kind,
        public array $names,
        public array $extensions = [],
    ) {}
}

/**
 * @param list<string> $argv
 */
function main(array $argv): int
{
    $options = ['index' => null, 'feature' => null, 'state' => null, 'batch-size' => '12'];
    $summary = false;

    foreach ($argv as $arg) {
        if ('--help' === $arg) {
            echo USAGE, "\n";

            return 0;
        }

        if ('--summary' === $arg) {
            $summary = true;

            continue;
        }

        $equals = strpos($arg, '=');
        $key = false === $equals ? '' : substr($arg, 2, $equals - 2);
        $value = false === $equals ? '' : substr($arg, $equals + 1);
        if (!str_starts_with($arg, '--') || !array_key_exists($key, $options) || '' === $value) {
            throw new UsageException('Unknown argument: ' . $arg);
        }

        $options[$key] = $value;
    }

    if (null === $options['index'] || null === $options['feature']) {
        throw new UsageException('--index and --feature are required.');
    }

    if (!$summary) {
        throw new UsageException('--summary is required.');
    }

    $batchSize = filter_var($options['batch-size'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (false === $batchSize) {
        throw new UsageException('--batch-size must be a positive integer.');
    }

    $inventory = json_decode((string) stream_get_contents(STDIN), true);
    if (!is_array($inventory) || !is_array($inventory['extensions'] ?? null) || !is_array($inventory['custom'] ?? null)) {
        throw new UsageException('Pipe the JSON output of inventory.php to stdin.');
    }

    /** @var array<string, mixed> $inventory */
    $catalog = parseCatalog($options['index']);
    $featureSlug = $options['feature'];
    $feature = $catalog['features'][$featureSlug] ?? null;
    if (null === $feature) {
        throw new RuntimeException('Feature not found in catalog: ' . $featureSlug);
    }

    $stateExclusions = null === $options['state'] ? [] : exclusions($options['state']);
    $items = items($inventory);
    $localKeys = local($inventory, $items);
    foreach ($stateExclusions as $key => $entry) {
        if ('local' === $entry['disposition']) {
            $localKeys[] = $key;
        }
    }

    $localKeys = sortedUnique($localKeys);
    $localSet = array_fill_keys($localKeys, true);

    $personasServed = [];
    foreach ($feature['personas_served'] as $personaName) {
        $persona = $catalog['personas'][strtolower($personaName)] ?? null;
        $personasServed[] = [
            'name' => $personaName,
            'tokens' => null !== $persona ? $persona['tokens'] : [],
        ];
    }

    $expanded = expandFeature($inventory, $items, $feature['footprint'], $localKeys);
    $dangling = dangling($feature['footprint'], $items, $inventory);

    $excludedHits = [];
    $inScopeItemKeys = array_merge(
        array_map(static fn(string $name): string => 'extension:' . $name, $expanded['extensions']),
        array_map(static fn(string $project): string => 'contrib:' . $project, $expanded['contrib']),
        array_map(static fn(string $bundle): string => 'bundle:' . $bundle, $expanded['bundles']),
        array_map(static fn(string $workflow): string => 'workflow:' . $workflow, $expanded['workflows']),
    );
    // Also check roles backing Personas Served and any in-scope configs that map to catalog items.
    $personaTokens = [];
    foreach ($personasServed as $ps) {
        array_push($personaTokens, ...$ps['tokens']);
    }

    foreach ($items as $key => $item) {
        if (isset($localSet[$key])) {
            continue;
        }

        if ('role' === $item->kind && [] !== $personaTokens) {
            foreach ($item->names as $name) {
                if (matchesAny($personaTokens, $name)) {
                    $inScopeItemKeys[] = $key;

                    break;
                }
            }
        } elseif ([] !== $expanded['configs']) {
            foreach ($item->names as $name) {
                if (in_array($name, $expanded['configs'], true)) {
                    $inScopeItemKeys[] = $key;

                    break;
                }
            }
        }
    }

    foreach (sortedUnique($inScopeItemKeys) as $itemKey) {
        $entry = $stateExclusions[$itemKey] ?? null;
        if (null !== $entry && 'local' !== $entry['disposition']) {
            $excludedHits[] = [
                'item' => $itemKey,
                'disposition' => $entry['disposition'],
                'reason' => $entry['reason'],
            ];
        }
    }

    $overlaps = computeOverlaps($inventory, $catalog['features'], $featureSlug, $expanded['extensions']);

    $domainItems = sortedUnique(array_merge(
        array_map(static fn(string $name): string => 'extension:' . $name, $expanded['extensions']),
        array_map(static fn(string $project): string => 'contrib:' . $project, $expanded['contrib']),
        array_map(static fn(string $bundle): string => 'bundle:' . $bundle, $expanded['bundles']),
        array_map(static fn(string $workflow): string => 'workflow:' . $workflow, $expanded['workflows']),
        array_map(static fn(string $index): string => 'search_api_index:' . $index, $expanded['search_api_indexes']),
    ));
    $domainBatches = batches($domainItems, $batchSize);

    $report = [
        'drupal' => $inventory['drupal'] ?? null,
        'feature' => [
            'slug' => $feature['slug'],
            'title' => $feature['title'],
            'business_value' => $feature['business_value'],
            'personas_served' => $personasServed,
            'footprint' => $feature['footprint'],
        ],
        'glossary' => $catalog['glossary'],
        'counts' => [
            'extensions' => count($expanded['extensions']),
            'contrib' => count($expanded['contrib']),
            'bundles' => count($expanded['bundles']),
            'workflows' => count($expanded['workflows']),
            'views' => count($expanded['views']),
            'search_api_indexes' => count($expanded['search_api_indexes']),
            'configs' => count($expanded['configs']),
            'routes' => count($expanded['routes']),
            'services' => count($expanded['services']),
            'plugins' => count($expanded['plugins']),
            'hooks' => count($expanded['hooks']),
            'hook_candidates' => count($expanded['hook_candidates']),
            'domain_items' => count($domainItems),
            'domain_batches' => count($domainBatches),
            'dangling' => count($dangling),
            'excluded_hits' => count($excludedHits),
            'sibling_overlaps' => count($overlaps['sibling_overlaps']),
        ],
        'in_scope' => [
            'extensions' => $expanded['extensions'],
            'contrib' => $expanded['contrib'],
            'bundles' => $expanded['bundles'],
            'workflows' => $expanded['workflows'],
            'views' => $expanded['views'],
            'search_api_indexes' => $expanded['search_api_indexes'],
            'configs' => $expanded['configs'],
            'routes' => $expanded['routes'],
            'services' => $expanded['services'],
            'plugins' => $expanded['plugins'],
            'hooks' => $expanded['hooks'],
        ],
        'hook_candidates' => $expanded['hook_candidates'],
        'dangling' => $dangling,
        'local' => $localKeys,
        'excluded_hits' => $excludedHits,
        'sibling_overlaps' => $overlaps['sibling_overlaps'],
        'owner_features' => $overlaps['owner_features'],
        'batches' => [
            'domain' => $domainBatches,
        ],
    ];

    echo encode($report), "\n";

    return 0;
}

/**
 * @return array{
 *   glossary: list<array{term: string, definition: string, system_backing: string, tokens: list<string>}>,
 *   personas: array<string, array{name: string, tokens: list<string>}>,
 *   features: array<string, array{slug: string, title: string, business_value: string, personas_served: list<string>, footprint: list<string>}>
 * }
 */
function parseCatalog(string $file): array
{
    if (!is_file($file)) {
        throw new RuntimeException('Cannot read catalog file: ' . $file);
    }

    $text = readFile($file);
    $lines = preg_split('/\R/', $text);
    $lines = false === $lines ? [] : $lines;

    $glossary = [];
    $personas = [];
    $features = [];

    $section = '';
    /** @var ?array{slug: string, title: string, business_value: string, personas_served: list<string>, footprint: list<string>} $currentFeature */
    $currentFeature = null;

    foreach ($lines as $line) {
        $trimmed = trim($line);

        if (1 === preg_match('/^##\s+(.+)$/', $trimmed, $m)) {
            if (null !== $currentFeature) {
                $features[$currentFeature['slug']] = $currentFeature;
                $currentFeature = null;
            }

            $section = strtolower(trim($m[1]));

            continue;
        }

        if (1 === preg_match('/^###\s+(.+)$/', $trimmed, $m)) {
            if (null !== $currentFeature) {
                $features[$currentFeature['slug']] = $currentFeature;
                $currentFeature = null;
            }

            $heading = trim($m[1]);
            if (1 === preg_match('/\[([^\]]+)\]\(\.\/([^)#\s]+)\.md(?:#[^)]*)?\)/', $heading, $fm)) {
                $currentFeature = [
                    'slug' => $fm[2],
                    'title' => trim($fm[1]),
                    'business_value' => '',
                    'personas_served' => [],
                    'footprint' => [],
                ];
            }

            continue;
        }

        if (null !== $currentFeature) {
            if (1 === preg_match('/^-\s+\*\*Business Value & Outcome\*\*:\s*(.+)$/', $trimmed, $bm)) {
                $currentFeature['business_value'] = trim($bm[1]);
            } elseif (1 === preg_match('/^-\s+\*\*Personas Served\*\*:\s*(.+)$/', $trimmed, $pm)) {
                $names = array_map(trim(...), explode(',', $pm[1]));
                $currentFeature['personas_served'] = array_values(array_filter($names, static fn(string $n): bool => '' !== $n));
            } elseif (false !== ($pos = strpos($trimmed, 'Discovery Footprint'))) {
                $currentFeature['footprint'] = extractTokens(substr($trimmed, $pos + strlen('Discovery Footprint')));
            }

            continue;
        }

        if (str_starts_with($trimmed, '|') && ('' === $section || str_contains($section, 'glossary'))) {
            $cells = array_map(trim(...), explode('|', trim($trimmed, " \t|")));
            if (count($cells) >= 3) {
                $termRaw = $cells[0];
                if ('Term' === $termRaw || 1 === preg_match('/^:?-{2,}:?$/', $termRaw)) {
                    continue;
                }

                $term = trim($termRaw, "* \t");
                $backing = $cells[2];
                if ('' !== $term) {
                    $glossary[] = [
                        'term' => $term,
                        'definition' => $cells[1],
                        'system_backing' => $backing,
                        'tokens' => extractTokens($backing),
                    ];
                }
            }

            continue;
        }

        if (1 === preg_match('/^-\s+\*\*([^*]+)\*\*:\s*(.+)$/', $trimmed, $pm)) {
            $name = trim($pm[1]);
            $pos = strpos($pm[2], 'System representation');
            if (false !== $pos) {
                $tokens = extractTokens(substr($pm[2], $pos + strlen('System representation')));
                $personas[strtolower($name)] = [
                    'name' => $name,
                    'tokens' => $tokens,
                ];
            }
        }
    }

    if (null !== $currentFeature) {
        $features[$currentFeature['slug']] = $currentFeature;
    }

    return [
        'glossary' => $glossary,
        'personas' => $personas,
        'features' => $features,
    ];
}

/**
 * Exact flat token splitting from drupal-discover-features/scripts/frontier.php.
 *
 * @return list<string>
 */
function extractTokens(string $span): array
{
    $tokens = [];
    preg_match_all('/`([^`]+)`/', $span, $matches);
    foreach ($matches[1] as $code) {
        $parts = preg_split('/\s*[,;]\s*|\s+/', $code);
        foreach (false === $parts ? [] : $parts as $token) {
            $token = trim($token, " .:()'\"");
            if ('' !== $token) {
                $tokens[$token] = true;
            }
        }
    }

    $result = array_map(strval(...), array_keys($tokens));
    sort($result);

    return $result;
}

/**
 * @return array<string, array{disposition: string, reason: string}>
 */
function exclusions(string $file): array
{
    if (!is_file($file)) {
        return [];
    }

    $data = json_decode(readFile($file), true);
    if (!is_array($data) || !is_array($data['excluded'] ?? null)) {
        throw new RuntimeException('The state file has no "excluded" list: ' . $file);
    }

    $excluded = [];
    foreach ($data['excluded'] as $entry) {
        $item = is_array($entry) ? ($entry['item'] ?? null) : null;
        $disposition = is_array($entry) ? ($entry['disposition'] ?? null) : null;
        $reason = is_array($entry) && is_string($entry['reason'] ?? null) ? $entry['reason'] : '';
        if (!is_string($item) || !is_string($disposition) || !in_array($disposition, DISPOSITIONS, true)) {
            throw new RuntimeException('Each state entry needs an "item" and a "disposition" (' . implode(', ', DISPOSITIONS) . '): ' . $file);
        }

        $excluded[$item] = ['disposition' => $disposition, 'reason' => $reason];
    }

    ksort($excluded);

    return $excluded;
}

/**
 * @param array<string, mixed> $inventory
 *
 * @return array<string, Item>
 */
function items(array $inventory): array
{
    $items = [];
    $extensions = is_array($inventory['extensions']) ? $inventory['extensions'] : [];
    foreach (listOf($extensions['custom'] ?? []) as $extension) {
        $name = stringValue($extension['name'] ?? null);
        $items['extension:' . $name] = new Item('extension:' . $name, 'extension', [$name], [$name]);
    }

    foreach (listOf($extensions['contrib'] ?? []) as $project) {
        $id = stringValue($project['project'] ?? null);
        $names = array_values(array_filter(is_array($project['extensions'] ?? null) ? $project['extensions'] : [], is_string(...)));
        $items['contrib:' . $id] = new Item('contrib:' . $id, 'contrib', array_values(array_unique([$id, ...$names])), $names);
    }

    $bundles = listOf($inventory['bundles'] ?? []);
    $bundleCounts = array_count_values(array_map(static fn(array $bundle): string => stringValue($bundle['entity_type'] ?? null), $bundles));
    foreach ($bundles as $bundle) {
        $entityType = stringValue($bundle['entity_type'] ?? null);
        $bundleId = stringValue($bundle['bundle'] ?? null);
        $id = $entityType . '.' . $bundleId;
        $config = $bundle['config'] ?? null;
        $names = is_string($config) ? [$config, $id] : [$id];
        if (null === $config && $entityType === $bundleId && 1 === $bundleCounts[$entityType]) {
            $names[] = $entityType;
        }

        $items['bundle:' . $id] = new Item('bundle:' . $id, 'bundle', $names);
    }

    foreach (listOf($inventory['roles'] ?? []) as $role) {
        $id = stringValue($role['id'] ?? null);
        $entityType = stringValue($role['entity_type'] ?? 'user_role');
        $config = stringValue($role['config'] ?? '');
        if ('user_role' === $entityType) {
            $key = 'role:' . $id;
            $names = ['' !== $config ? $config : 'user.role.' . $id, $id];
        } else {
            $key = 'role:' . $entityType . '.' . $id;
            $names = array_values(array_unique(array_filter([$config, $entityType . '.' . $id, $id], static fn(string $value): bool => '' !== $value)));
        }

        $items[$key] = new Item($key, 'role', $names);
    }

    foreach (listOf($inventory['workflows'] ?? []) as $workflow) {
        $id = stringValue($workflow['id'] ?? null);
        $items['workflow:' . $id] = new Item('workflow:' . $id, 'workflow', ['workflows.workflow.' . $id, $id]);
    }

    return $items;
}

function matches(string $token, string $value): bool
{
    return $token === $value || (str_contains($token, '*') && fnmatch($token, $value, FNM_NOESCAPE));
}

/**
 * @param list<string> $tokens
 */
function matchesAny(array $tokens, string $value): bool
{
    foreach ($tokens as $token) {
        if (matches($token, $value)) {
            return true;
        }
    }

    return false;
}

/**
 * @param list<string> $tokens
 * @param array<string, Item> $items
 * @param array<string, mixed> $inventory
 *
 * @return list<string>
 */
function dangling(array $tokens, array $items, array $inventory): array
{
    $known = array_values(array_filter(is_array($inventory['config_names'] ?? null) ? $inventory['config_names'] : [], is_string(...)));
    foreach ($items as $item) {
        array_push($known, ...$item->names);
    }

    $extensions = is_array($inventory['extensions']) ? $inventory['extensions'] : [];
    array_push($known, ...array_values(array_filter(is_array($extensions['core'] ?? null) ? $extensions['core'] : [], is_string(...))));
    $paths = array_values(array_filter(is_array($inventory['route_paths'] ?? null) ? $inventory['route_paths'] : [], is_string(...)));
    foreach (listOf($inventory['custom'] ?? []) as $code) {
        foreach (listOf($code['routes'] ?? []) as $route) {
            $known[] = stringValue($route['name'] ?? null);
            $paths[] = stringValue($route['path'] ?? null);
        }

        array_push($known, ...array_values(array_filter(is_array($code['permissions'] ?? null) ? $code['permissions'] : [], is_string(...))));
        array_push($known, ...array_values(array_filter(is_array($code['services'] ?? null) ? $code['services'] : [], is_string(...))));
    }

    foreach (listOf($inventory['bundles'] ?? []) as $bundle) {
        foreach (listOf($bundle['fields'] ?? []) as $field) {
            $known[] = stringValue($field['name'] ?? null);
        }
    }

    $dangling = [];
    foreach ($tokens as $token) {
        if (str_starts_with($token, '/')) {
            $candidates = $paths;
        } elseif (1 === preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_*{}-]+)+$/', $token)) {
            $candidates = $known;
        } else {
            continue;
        }

        $found = false;
        foreach ($candidates as $candidate) {
            if (matches($token, $candidate)) {
                $found = true;

                break;
            }
        }

        if (!$found) {
            $dangling[] = $token;
        }
    }

    return $dangling;
}

/**
 * @param array<string, mixed> $inventory
 * @param array<string, Item> $items
 *
 * @return list<string>
 */
function local(array $inventory, array $items): array
{
    $split = [];
    foreach (listOf($inventory['config_splits'] ?? []) as $config) {
        if (true === ($config['status'] ?? false)) {
            foreach (['modules', 'themes'] as $list) {
                foreach (is_array($config[$list] ?? null) ? $config[$list] : [] as $name) {
                    if (is_string($name)) {
                        $split[$name] = true;
                    }
                }
            }
        }
    }

    $local = [];
    foreach ($items as $key => $item) {
        if ([] !== $item->extensions && [] === array_diff($item->extensions, array_keys($split))) {
            $local[] = $key;
        }
    }

    sort($local);

    return $local;
}

/**
 * @param array<string, mixed> $inventory
 * @param array<string, Item> $items
 * @param list<string> $footprint
 * @param list<string> $localKeys
 *
 * @return array{
 *   extensions: list<string>,
 *   contrib: list<string>,
 *   bundles: list<string>,
 *   workflows: list<string>,
 *   views: list<string>,
 *   search_api_indexes: list<string>,
 *   configs: list<string>,
 *   routes: list<string>,
 *   services: list<string>,
 *   plugins: list<string>,
 *   hooks: list<array{extension: string, hook: string}>,
 *   hook_candidates: list<array{extension: string, hook: string}>
 * }
 */
function expandFeature(array $inventory, array $items, array $footprint, array $localKeys): array
{
    $localSet = array_fill_keys($localKeys, true);
    $extensions = is_array($inventory['extensions']) ? $inventory['extensions'] : [];
    $customMetaByName = [];
    foreach (listOf($extensions['custom'] ?? []) as $ext) {
        $name = stringValue($ext['name'] ?? null);
        if ('' !== $name) {
            $customMetaByName[$name] = $ext;
        }
    }

    $customByName = [];
    $serviceOwners = [];
    foreach (listOf($inventory['custom'] ?? []) as $code) {
        $name = stringValue($code['name'] ?? null);
        if ('' === $name) {
            continue;
        }

        $customByName[$name] = $code;
        foreach (is_array($code['services'] ?? null) ? $code['services'] : [] as $svc) {
            if (is_string($svc) && '' !== $svc) {
                $serviceOwners[$svc] = $name;
            }
        }
    }

    $serviceAliases = is_array($inventory['service_aliases'] ?? null) ? $inventory['service_aliases'] : [];
    $resolveServiceOwner = static function (string $serviceId) use ($serviceOwners, $serviceAliases): ?string {
        if (isset($serviceOwners[$serviceId])) {
            return $serviceOwners[$serviceId];
        }

        $target = $serviceAliases[$serviceId] ?? null;
        if (is_string($target) && isset($serviceOwners[$target])) {
            return $serviceOwners[$target];
        }

        return null;
    };

    $bundleByKey = [];
    foreach (listOf($inventory['bundles'] ?? []) as $bundle) {
        $key = stringValue($bundle['entity_type'] ?? null) . '.' . stringValue($bundle['bundle'] ?? null);
        $bundleByKey[$key] = $bundle;
    }

    $allConfigNames = array_fill_keys(
        array_values(array_filter(is_array($inventory['config_names'] ?? null) ? $inventory['config_names'] : [], is_string(...))),
        true,
    );
    $rawConfigDeps = is_array($inventory['config_dependencies'] ?? null) ? $inventory['config_dependencies'] : [];
    $configDeps = [];
    foreach ($rawConfigDeps as $cfgName => $deps) {
        if (is_string($cfgName) && is_array($deps)) {
            $allConfigNames[$cfgName] = true;
            $configDeps[$cfgName] = flattenConfigDeps($deps);
        }
    }

    $localModules = [];
    $localConfigs = [];
    foreach ($items as $key => $item) {
        if (!isset($localSet[$key])) {
            continue;
        }

        if ('extension' === $item->kind || 'contrib' === $item->kind) {
            foreach ($item->extensions as $ext) {
                $localModules[$ext] = true;
            }
        } elseif ('bundle' === $item->kind) {
            $bundleKey = substr($key, strlen('bundle:'));
            $cfg = $bundleByKey[$bundleKey]['config'] ?? null;
            if (is_string($cfg) && '' !== $cfg) {
                $localConfigs[$cfg] = true;
            }
        }
    }

    $isLocalConfig = static function (string $cfgName) use ($localConfigs, $localModules, $configDeps): bool {
        if (isset($localConfigs[$cfgName])) {
            return true;
        }

        $deps = $configDeps[$cfgName] ?? null;
        if (null !== $deps) {
            foreach (array_merge($deps['module'], $deps['theme']) as $depMod) {
                if (isset($localModules[$depMod])) {
                    return true;
                }
            }
        }

        return false;
    };

    // 1. Seed from footprint.
    $seededExtensions = [];
    $seededContrib = [];
    $seededBundles = [];
    $seededWorkflows = [];
    $seededConfigs = [];
    $seededServices = [];

    foreach ($items as $key => $item) {
        if (isset($localSet[$key])) {
            continue;
        }

        $matched = false;
        foreach ($item->names as $name) {
            if (matchesAny($footprint, $name)) {
                $matched = true;

                break;
            }
        }

        if (!$matched) {
            continue;
        }

        if ('extension' === $item->kind) {
            $extName = substr($key, strlen('extension:'));
            $seededExtensions[$extName] = true;
        } elseif ('contrib' === $item->kind) {
            $project = substr($key, strlen('contrib:'));
            $seededContrib[$project] = true;
        } elseif ('bundle' === $item->kind) {
            $bundleKey = substr($key, strlen('bundle:'));
            $seededBundles[$bundleKey] = true;
            $cfg = $bundleByKey[$bundleKey]['config'] ?? null;
            if (is_string($cfg) && '' !== $cfg) {
                $seededConfigs[$cfg] = true;
            }
        } elseif ('workflow' === $item->kind) {
            $wfId = substr($key, strlen('workflow:'));
            $seededWorkflows[$wfId] = true;
            $seededConfigs['workflows.workflow.' . $wfId] = true;
        }
    }

    // Seed custom extensions via explicitly named routes, services, permissions, or plugins in footprint.
    foreach ($customByName as $extName => $code) {
        if (isset($localSet['extension:' . $extName])) {
            continue;
        }

        foreach (listOf($code['routes'] ?? []) as $route) {
            $rName = stringValue($route['name'] ?? null);
            $rPath = stringValue($route['path'] ?? null);
            if (('' !== $rName && matchesAny($footprint, $rName)) || ('' !== $rPath && matchesAny($footprint, $rPath))) {
                $seededExtensions[$extName] = true;
            }
        }

        foreach (is_array($code['services'] ?? null) ? $code['services'] : [] as $svc) {
            if (is_string($svc) && '' !== $svc && matchesAny($footprint, $svc)) {
                $seededExtensions[$extName] = true;
                $seededServices[$svc] = true;
            }
        }

        foreach (is_array($code['plugins'] ?? null) ? $code['plugins'] : [] as $pluginList) {
            foreach (listOf($pluginList) as $plugin) {
                $pId = stringValue($plugin['id'] ?? null);
                if ('' !== $pId && matchesAny($footprint, $pId)) {
                    $seededExtensions[$extName] = true;
                }
            }
        }
    }

    // Seed configs directly named in footprint (skipping configs owned by local items).
    foreach (array_keys($allConfigNames) as $cfgName) {
        $cfgName = (string) $cfgName;
        if (!$isLocalConfig($cfgName) && matchesAny($footprint, $cfgName)) {
            $seededConfigs[$cfgName] = true;
        }
    }

    // Seed field.storage.* of seeded bundles.
    foreach (array_keys($seededBundles) as $bundleKey) {
        $bundle = $bundleByKey[$bundleKey] ?? null;
        if (null === $bundle) {
            continue;
        }

        $entityType = stringValue($bundle['entity_type'] ?? null);
        foreach (listOf($bundle['fields'] ?? []) as $field) {
            $fieldName = stringValue($field['name'] ?? null);
            if ('' !== $fieldName) {
                $storageCfg = 'field.storage.' . $entityType . '.' . $fieldName;
                if (isset($allConfigNames[$storageCfg]) && !$isLocalConfig($storageCfg)) {
                    $seededConfigs[$storageCfg] = true;
                }
            }
        }
    }

    // 2. 1-hop reverse config-dependency traversal (skipping configs owned by local items).
    $inScopeConfigs = $seededConfigs;
    foreach ($configDeps as $dependentCfg => $deps) {
        if ($isLocalConfig($dependentCfg)) {
            continue;
        }

        $hitsConfig = [] !== array_intersect($deps['config'], array_keys($seededConfigs));
        $hitsCustomModule = [] !== array_intersect($deps['module'], array_keys($seededExtensions));
        $hitsCustomTheme = [] !== array_intersect($deps['theme'], array_keys($seededExtensions));
        if ($hitsConfig || $hitsCustomModule || $hitsCustomTheme) {
            $inScopeConfigs[$dependentCfg] = true;
        }
    }

    // 3. Bundle expansion supplements: target_bundles, workflows, Views, Search API.
    $inScopeBundles = $seededBundles;
    foreach (array_keys($seededBundles) as $bundleKey) {
        $bundle = $bundleByKey[$bundleKey] ?? null;
        if (null === $bundle) {
            continue;
        }

        foreach (listOf($bundle['fields'] ?? []) as $field) {
            $targetType = $field['target_type'] ?? null;
            $targetBundles = is_array($field['target_bundles'] ?? null) ? $field['target_bundles'] : [];
            if (is_string($targetType) && '' !== $targetType && [] !== $targetBundles) {
                foreach ($targetBundles as $tb) {
                    if (is_string($tb) && '' !== $tb) {
                        $targetKey = $targetType . '.' . $tb;
                        if (isset($bundleByKey[$targetKey]) && !isset($localSet['bundle:' . $targetKey])) {
                            $inScopeBundles[$targetKey] = true;
                            $cfg = $bundleByKey[$targetKey]['config'] ?? null;
                            if (is_string($cfg) && '' !== $cfg) {
                                $inScopeConfigs[$cfg] = true;
                            }
                        }
                    }
                }
            }
        }
    }

    $inScopeWorkflows = $seededWorkflows;
    foreach (listOf($inventory['workflows'] ?? []) as $workflow) {
        $wfId = stringValue($workflow['id'] ?? null);
        if ('' === $wfId || isset($localSet['workflow:' . $wfId])) {
            continue;
        }

        $wfBundles = array_values(array_filter(is_array($workflow['bundles'] ?? null) ? $workflow['bundles'] : [], is_string(...)));
        if (isset($inScopeWorkflows[$wfId]) || [] !== array_intersect($wfBundles, array_keys($inScopeBundles))) {
            $inScopeWorkflows[$wfId] = true;
            $inScopeConfigs['workflows.workflow.' . $wfId] = true;
        }
    }

    $inScopeViews = [];
    foreach (listOf($inventory['views'] ?? []) as $view) {
        $viewId = stringValue($view['id'] ?? null);
        if ('' === $viewId) {
            continue;
        }

        $viewBundles = array_values(array_filter(is_array($view['bundles'] ?? null) ? $view['bundles'] : [], is_string(...)));
        foreach (listOf($view['displays'] ?? []) as $display) {
            foreach (listOf($display['bundle_filters'] ?? []) as $bf) {
                $et = stringValue($bf['entity_type'] ?? null);
                foreach (is_array($bf['bundles'] ?? null) ? $bf['bundles'] : [] as $b) {
                    if (is_string($b) && '' !== $et) {
                        $viewBundles[] = $et . '.' . $b;
                    }
                }
            }
        }

        $viewCfg = 'views.view.' . $viewId;
        if (isset($inScopeConfigs[$viewCfg]) || [] !== array_intersect($viewBundles, array_keys($inScopeBundles))) {
            $inScopeViews[$viewId] = true;
            $inScopeConfigs[$viewCfg] = true;
        }
    }

    $inScopeSearchApi = [];
    foreach (listOf($inventory['search_api_indexes'] ?? []) as $index) {
        $indexId = stringValue($index['id'] ?? null);
        if ('' === $indexId) {
            continue;
        }

        $indexBundles = array_values(array_filter(is_array($index['bundles'] ?? null) ? $index['bundles'] : [], is_string(...)));
        if (is_array($index['datasources'] ?? null)) {
            foreach ($index['datasources'] as $ds) {
                if (is_array($ds) && is_string($ds['entity_type'] ?? null) && is_array($ds['bundles'] ?? null)) {
                    foreach ($ds['bundles'] as $b) {
                        if (is_string($b)) {
                            $indexBundles[] = $ds['entity_type'] . '.' . $b;
                        }
                    }
                }
            }
        }

        $indexCfg = 'search_api.index.' . $indexId;
        if (isset($inScopeConfigs[$indexCfg]) || [] !== array_intersect($indexBundles, array_keys($inScopeBundles))) {
            $inScopeSearchApi[$indexId] = true;
            $inScopeConfigs[$indexCfg] = true;
        }
    }

    // 4. Custom extension expansion: dependencies, injected services + aliases, target-specific hooks.
    $inScopeExtensions = $seededExtensions;

    // 4a. Custom module dependencies.
    foreach (array_keys($seededExtensions) as $extName) {
        $meta = $customMetaByName[$extName] ?? null;
        if (null === $meta) {
            continue;
        }

        foreach (is_array($meta['dependencies'] ?? null) ? $meta['dependencies'] : [] as $dep) {
            if (!is_string($dep)) {
                continue;
            }

            $depName = parseDependencyModule($dep);
            if (isset($customMetaByName[$depName]) && !isset($localSet['extension:' . $depName])) {
                $inScopeExtensions[$depName] = true;
            }
        }
    }

    // 4b. Injected seed services & aliases.
    foreach (array_keys($seededExtensions) as $extName) {
        foreach (is_array($customByName[$extName]['services'] ?? null) ? $customByName[$extName]['services'] : [] as $svc) {
            if (is_string($svc) && '' !== $svc) {
                $seededServices[$svc] = true;
            }
        }
    }

    // Include aliases pointing to or from seeded services.
    $seededServiceKeys = $seededServices;
    foreach ($serviceAliases as $alias => $target) {
        if (is_string($alias) && is_string($target)) {
            if (isset($seededServices[$target])) {
                $seededServiceKeys[$alias] = true;
            }

            if (isset($seededServices[$alias])) {
                $seededServiceKeys[$target] = true;
            }
        }
    }

    $inScopeServices = $seededServices;
    $serviceArgs = is_array($inventory['service_args'] ?? null) ? $inventory['service_args'] : [];
    foreach ($serviceArgs as $svcId => $args) {
        if (!is_string($svcId) || !is_array($args)) {
            continue;
        }

        $argsList = array_values(array_filter($args, is_string(...)));
        // Forward: seeded service injects another custom service.
        if (isset($seededServiceKeys[$svcId])) {
            foreach ($argsList as $argSvc) {
                $owner = $resolveServiceOwner($argSvc);
                if (null !== $owner && !isset($localSet['extension:' . $owner])) {
                    $inScopeExtensions[$owner] = true;
                    $resolvedTarget = is_string($serviceAliases[$argSvc] ?? null) ? $serviceAliases[$argSvc] : $argSvc;
                    $inScopeServices[$resolvedTarget] = true;
                }
            }
        }

        // Reverse: another custom service injects a seeded service (or its alias).
        if ([] !== array_intersect($argsList, array_keys($seededServiceKeys))) {
            $owner = $resolveServiceOwner($svcId);
            if (null !== $owner && !isset($localSet['extension:' . $owner])) {
                $inScopeExtensions[$owner] = true;
                $inScopeServices[$svcId] = true;
            }
        }
    }

    // 4c. Target-specific hooks vs generic hook_candidates.
    $inScopeHooks = [];
    $hookCandidates = [];
    $inScopeBundleKeys = array_keys($inScopeBundles);
    $inScopeEntityTypes = [];
    $customEntityTypes = [];
    foreach ($inScopeBundleKeys as $bk) {
        $et = $bundleByKey[$bk]['entity_type'] ?? null;
        if (is_string($et) && '' !== $et) {
            $inScopeEntityTypes[$et] = true;
            $provider = $bundleByKey[$bk]['provider'] ?? null;
            if (is_string($provider) && isset($customByName[$provider])) {
                $customEntityTypes[$et] = true;
            }
        }
    }

    foreach ($customByName as $extName => $code) {
        if (isset($localSet['extension:' . $extName])) {
            continue;
        }

        foreach (is_array($code['hooks'] ?? null) ? $code['hooks'] : [] as $hook) {
            if (!is_string($hook) || '' === $hook) {
                continue;
            }

            if (isTargetSpecificHook($hook, $inScopeBundleKeys, array_keys($customEntityTypes), array_keys($inScopeViews), array_keys($inScopeExtensions))) {
                $inScopeExtensions[$extName] = true;
                $inScopeHooks[] = ['extension' => $extName, 'hook' => $hook];
            } elseif (isset($inScopeExtensions[$extName]) || isGenericHook($hook)) {
                $hookCandidates[] = ['extension' => $extName, 'hook' => $hook];
            }
        }
    }

    // 5. Contrib projects: keep seeded contrib + contrib providing in-scope bundles/configs (intersected, not wholesale).
    $inScopeContrib = $seededContrib;
    $contribByExt = [];
    foreach (listOf($extensions['contrib'] ?? []) as $contrib) {
        $project = stringValue($contrib['project'] ?? null);
        if ('' === $project || isset($localSet['contrib:' . $project])) {
            continue;
        }

        foreach (is_array($contrib['extensions'] ?? null) ? $contrib['extensions'] : [] as $ext) {
            if (is_string($ext)) {
                $contribByExt[$ext] = $project;
            }
        }

        foreach (listOf($contrib['config_entities'] ?? []) as $ce) {
            $cfg = stringValue($ce['config'] ?? null);
            if ('' !== $cfg && isset($inScopeConfigs[$cfg])) {
                $inScopeContrib[$project] = true;
            }
        }

        foreach (listOf($contrib['configs'] ?? []) as $cfgEntry) {
            $cfg = stringValue($cfgEntry['name'] ?? null);
            if ('' !== $cfg && isset($inScopeConfigs[$cfg])) {
                $inScopeContrib[$project] = true;
            }
        }
    }

    foreach ($inScopeBundleKeys as $bk) {
        $provider = $bundleByKey[$bk]['provider'] ?? null;
        if (is_string($provider) && isset($contribByExt[$provider])) {
            $inScopeContrib[$contribByExt[$provider]] = true;
        }
    }

    // 6. Collect routes, services, and plugins from all in-scope extensions (including hook-expanded ones).
    $inScopeRoutes = [];
    $inScopePlugins = [];
    foreach (array_keys($inScopeExtensions) as $extName) {
        $code = $customByName[$extName] ?? null;
        if (null === $code) {
            continue;
        }

        foreach (is_array($code['services'] ?? null) ? $code['services'] : [] as $svc) {
            if (is_string($svc) && '' !== $svc) {
                $inScopeServices[$svc] = true;
            }
        }

        foreach (listOf($code['routes'] ?? []) as $route) {
            $rName = stringValue($route['name'] ?? null);
            if ('' !== $rName) {
                $inScopeRoutes[$rName] = true;
            }
        }

        foreach (is_array($code['plugins'] ?? null) ? $code['plugins'] : [] as $pluginType => $pluginList) {
            foreach (listOf($pluginList) as $plugin) {
                $pId = stringValue($plugin['id'] ?? null);
                if ('' !== $pId) {
                    $inScopePlugins[$pluginType . ':' . $pId] = true;
                }
            }
        }
    }

    usort($inScopeHooks, static fn(array $a, array $b): int => [$a['extension'], $a['hook']] <=> [$b['extension'], $b['hook']]);
    usort($hookCandidates, static fn(array $a, array $b): int => [$a['extension'], $a['hook']] <=> [$b['extension'], $b['hook']]);

    return [
        'extensions' => sortedUnique(array_keys($inScopeExtensions)),
        'contrib' => sortedUnique(array_keys($inScopeContrib)),
        'bundles' => sortedUnique(array_keys($inScopeBundles)),
        'workflows' => sortedUnique(array_keys($inScopeWorkflows)),
        'views' => sortedUnique(array_keys($inScopeViews)),
        'search_api_indexes' => sortedUnique(array_keys($inScopeSearchApi)),
        'configs' => sortedUnique(array_keys($inScopeConfigs)),
        'routes' => sortedUnique(array_keys($inScopeRoutes)),
        'services' => sortedUnique(array_keys($inScopeServices)),
        'plugins' => sortedUnique(array_keys($inScopePlugins)),
        'hooks' => $inScopeHooks,
        'hook_candidates' => $hookCandidates,
    ];
}

/**
 * @param array<mixed> $deps
 *
 * @return array{config: list<string>, module: list<string>, theme: list<string>}
 */
function flattenConfigDeps(array $deps): array
{
    $enforced = is_array($deps['enforced'] ?? null) ? $deps['enforced'] : [];
    $result = ['config' => [], 'module' => [], 'theme' => []];
    foreach (['config', 'module', 'theme'] as $key) {
        $direct = is_array($deps[$key] ?? null) ? array_values(array_filter($deps[$key], is_string(...))) : [];
        $forced = is_array($enforced[$key] ?? null) ? array_values(array_filter($enforced[$key], is_string(...))) : [];
        $result[$key] = sortedUnique(array_merge($direct, $forced));
    }

    return $result;
}

function parseDependencyModule(string $dependency): string
{
    $clean = trim((string) preg_replace('/\s*\([^)]*\)/', '', $dependency));
    $colon = strpos($clean, ':');

    return false === $colon ? $clean : substr($clean, $colon + 1);
}

/**
 * @param list<string> $bundleKeys
 * @param list<string> $customEntityTypes
 * @param list<string> $viewIds
 * @param list<string> $extensionNames
 */
function isTargetSpecificHook(
    string $hook,
    array $bundleKeys,
    array $customEntityTypes,
    array $viewIds,
    array $extensionNames,
): bool {
    if (isGenericHook($hook)) {
        return false;
    }

    $targets = [];
    foreach ($bundleKeys as $bk) {
        $parts = explode('.', $bk, 2);
        if (2 === count($parts)) {
            $targets[] = $parts[0] . '_' . $parts[1];
            $targets[] = $parts[0] . '__' . $parts[1];
        }
    }

    foreach ($customEntityTypes as $et) {
        $targets[] = $et;
    }

    foreach ($viewIds as $vid) {
        $targets[] = $vid;
    }

    foreach ($extensionNames as $ext) {
        $targets[] = $ext;
    }

    foreach ($targets as $target) {
        if ('' !== $target && 1 === preg_match('/(?:^|_)' . preg_quote($target, '/') . '(?:_|$)/', $hook)) {
            return true;
        }
    }

    return false;
}

function isGenericHook(string $hook): bool
{
    return in_array($hook, GENERIC_HOOKS, true);
}

/**
 * @param array<string, mixed> $inventory
 * @param array<string, array{slug: string, title: string, business_value: string, personas_served: list<string>, footprint: list<string>}> $features
 * @param list<string> $inScopeExtensions
 *
 * @return array{
 *   sibling_overlaps: list<array{extension: string, siblings: list<string>}>,
 *   owner_features: array{routes: array<string, list<string>>, services: array<string, list<string>>, plugins: array<string, list<string>>}
 * }
 */
function computeOverlaps(array $inventory, array $features, string $targetSlug, array $inScopeExtensions): array
{
    $customByName = [];
    foreach (listOf($inventory['custom'] ?? []) as $code) {
        $name = stringValue($code['name'] ?? null);
        if ('' !== $name) {
            $customByName[$name] = $code;
        }
    }

    $overlaps = [];
    $routeOwners = [];
    $serviceOwners = [];
    $pluginOwners = [];

    foreach ($inScopeExtensions as $extName) {
        $code = $customByName[$extName] ?? null;
        if (null === $code) {
            continue;
        }

        $siblings = [];
        foreach ($features as $slug => $sibling) {
            if ($slug === $targetSlug) {
                continue;
            }

            $fp = $sibling['footprint'];
            $touchesExt = matchesAny($fp, $extName);

            foreach (listOf($code['routes'] ?? []) as $route) {
                $rName = stringValue($route['name'] ?? null);
                $rPath = stringValue($route['path'] ?? null);
                if (('' !== $rName && in_array($rName, $fp, true)) || ('' !== $rPath && in_array($rPath, $fp, true))) {
                    $touchesExt = true;
                    if ('' !== $rName) {
                        $routeOwners[$rName][] = $slug;
                    }
                }
            }

            foreach (is_array($code['services'] ?? null) ? $code['services'] : [] as $svc) {
                if (is_string($svc) && '' !== $svc && in_array($svc, $fp, true)) {
                    $touchesExt = true;
                    $serviceOwners[$svc][] = $slug;
                }
            }

            foreach (is_array($code['plugins'] ?? null) ? $code['plugins'] : [] as $pluginType => $pluginList) {
                foreach (listOf($pluginList) as $plugin) {
                    $pId = stringValue($plugin['id'] ?? null);
                    $pClass = stringValue($plugin['class'] ?? null);
                    $typedId = $pluginType . ':' . $pId;
                    if (('' !== $pId && (in_array($pId, $fp, true) || in_array($typedId, $fp, true)))
                        || ('' !== $pClass && in_array($pClass, $fp, true))) {
                        $touchesExt = true;
                        $pluginOwners[$typedId][] = $slug;
                    }
                }
            }

            if ($touchesExt) {
                $siblings[] = $slug;
            }
        }

        if ([] !== $siblings) {
            $overlaps[] = [
                'extension' => $extName,
                'siblings' => sortedUnique($siblings),
            ];
        }
    }

    foreach ($routeOwners as $k => $list) {
        $routeOwners[$k] = sortedUnique($list);
    }

    foreach ($serviceOwners as $k => $list) {
        $serviceOwners[$k] = sortedUnique($list);
    }

    foreach ($pluginOwners as $k => $list) {
        $pluginOwners[$k] = sortedUnique($list);
    }

    ksort($routeOwners);
    ksort($serviceOwners);
    ksort($pluginOwners);

    return [
        'sibling_overlaps' => $overlaps,
        'owner_features' => [
            'routes' => $routeOwners,
            'services' => $serviceOwners,
            'plugins' => $pluginOwners,
        ],
    ];
}

/**
 * Even batches of at most $size names, in input order.
 *
 * @param list<string> $names
 *
 * @return list<list<string>>
 */
function batches(array $names, int $size): array
{
    if ([] === $names) {
        return [];
    }

    $count = (int) ceil(count($names) / $size);
    $base = intdiv(count($names), $count);
    $extra = count($names) % $count;
    $batches = [];
    $offset = 0;
    for ($i = 0; $i < $count; ++$i) {
        $length = $base + ($i < $extra ? 1 : 0);
        $batches[] = array_slice($names, $offset, $length);
        $offset += $length;
    }

    return $batches;
}

/**
 * @param list<string> $values
 *
 * @return list<string>
 */
function sortedUnique(array $values): array
{
    $unique = array_values(array_unique($values));
    sort($unique);

    return $unique;
}

/**
 * @return list<array<string, mixed>>
 */
function listOf(mixed $value): array
{
    $list = [];
    foreach (is_array($value) ? $value : [] as $entry) {
        if (is_array($entry)) {
            /** @var array<string, mixed> $entry */
            $list[] = $entry;
        }
    }

    return $list;
}

function stringValue(mixed $value): string
{
    return is_scalar($value) ? (string) $value : '';
}

function readFile(string $file): string
{
    $text = file_get_contents($file);
    if (false === $text) {
        throw new RuntimeException('Cannot read ' . $file);
    }

    return $text;
}

function encode(mixed $data): string
{
    return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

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
