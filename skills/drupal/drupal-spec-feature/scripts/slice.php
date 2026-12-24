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
      --slice={lens}      Print a lens slice: presentation, domain, domain:{n},
                          access, or tests.

    Exit codes: 0 success, 1 unreadable file, missing feature, or invalid
                Domain Glossary table, 2 usage error.
    TXT;

const DISPOSITIONS = ['plumbing', 'brochureware', 'sediment', 'local'];

const GLOSSARY_COLUMNS = ['Term', 'Definition', 'Owning Feature', 'System Backing'];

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
    $options = ['index' => null, 'feature' => null, 'state' => null, 'batch-size' => '12', 'slice' => null];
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

    $sliceArg = $options['slice'];
    if ($summary === (null !== $sliceArg)) {
        throw new UsageException('Specify exactly one of --summary or --slice={lens}.');
    }

    $sliceKind = null;
    $domainBatchIndex = null;
    if (null !== $sliceArg) {
        if (in_array($sliceArg, ['presentation', 'domain', 'access', 'tests'], true)) {
            $sliceKind = $sliceArg;
        } elseif (1 === preg_match('/^domain:(\d+)$/', $sliceArg, $sm)) {
            $batchNum = filter_var($sm[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (false === $batchNum) {
                throw new UsageException('Domain batch number must be a positive integer: ' . $sliceArg);
            }

            $sliceKind = 'domain';
            $domainBatchIndex = $batchNum;
        } else {
            throw new UsageException('Unknown --slice value: ' . $sliceArg);
        }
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

    if (null !== $domainBatchIndex && $domainBatchIndex > count($domainBatches)) {
        throw new UsageException(sprintf(
            'Domain batch %d out of range (1..%d).',
            $domainBatchIndex,
            count($domainBatches),
        ));
    }

    $featureContext = [
        'slug' => $feature['slug'],
        'title' => $feature['title'],
        'business_value' => $feature['business_value'],
        'personas_served' => $personasServed,
        'footprint' => $feature['footprint'],
    ];

    if (null !== $sliceKind) {
        $sliceReport = match ($sliceKind) {
            'presentation' => buildPresentationSlice($inventory, $featureContext, $expanded),
            'domain' => buildDomainSlice(
                $inventory,
                $featureContext,
                $expanded,
                $overlaps,
                $domainBatches,
                $domainBatchIndex,
            ),
            'access' => buildAccessSlice($inventory, $featureContext, $expanded, $excludedHits),
            'tests' => buildTestsSlice($inventory, $featureContext, $expanded),
        };

        echo encode($sliceReport), "\n";

        return 0;
    }

    $report = [
        'drupal' => $inventory['drupal'] ?? null,
        'feature' => $featureContext,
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
        'config_drift' => $inventory['config_drift'] ?? null,
        'warnings' => listOf($inventory['warnings'] ?? []),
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

    $inGlossarySection = false;
    $glossaryLevel = 0;
    $inFence = false;
    /** @var list<array{line: int, text: string}> $tableRows */
    $tableRows = [];
    /** @var ?array{slug: string, title: string, business_value: string, personas_served: list<string>, footprint: list<string>} $currentFeature */
    $currentFeature = null;

    $flushTable = static function () use (&$tableRows, &$glossary, &$inGlossarySection, $file): void {
        if ([] === $tableRows) {
            return;
        }

        array_push($glossary, ...glossaryEntriesFromTable($tableRows, $inGlossarySection, $file));
        $tableRows = [];
    };

    foreach ($lines as $index => $line) {
        $lineNumber = $index + 1;
        $trimmed = trim($line);

        if (str_starts_with($trimmed, '```') || str_starts_with($trimmed, '~~~')) {
            $flushTable();
            $inFence = !$inFence;

            continue;
        }

        if ($inFence) {
            continue;
        }

        if (str_starts_with($trimmed, '|')) {
            $tableRows[] = ['line' => $lineNumber, 'text' => $line];

            continue;
        }

        $flushTable();

        if (1 === preg_match('/^(#{1,6})\s+(.+?)\s*$/', $trimmed, $headingMatch)) {
            $level = strlen($headingMatch[1]);
            $headingText = trim($headingMatch[2], "# \t");
            if (0 === strcasecmp($headingText, 'Domain Glossary')) {
                $inGlossarySection = true;
                $glossaryLevel = $level;
            } elseif ($inGlossarySection && $level <= $glossaryLevel) {
                $inGlossarySection = false;
            }

            if (2 === $level || 3 === $level) {
                if (null !== $currentFeature) {
                    $features[$currentFeature['slug']] = $currentFeature;
                    $currentFeature = null;
                }

                if (3 === $level && 1 === preg_match('/\[([^\]]+)\]\(\.\/([^)#\s]+)\.md(?:#[^)]*)?\)/', $headingText, $fm)) {
                    $currentFeature = [
                        'slug' => $fm[2],
                        'title' => trim($fm[1]),
                        'business_value' => '',
                        'personas_served' => [],
                        'footprint' => [],
                    ];
                }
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

    $flushTable();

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
 * Validates and parses a Domain Glossary table by header name (mirrors
 * drupal-discover-features/scripts/frontier.php glossaryTableSpans). Non-glossary
 * tables are ignored. `Owning Feature` is validated for presence only.
 *
 * @param non-empty-list<array{line: int, text: string}> $tableRows
 *
 * @return list<array{term: string, definition: string, system_backing: string, tokens: list<string>}>
 */
function glossaryEntriesFromTable(array $tableRows, bool $inGlossarySection, string $file): array
{
    $rows = array_map(
        static fn(array $row): array => ['line' => $row['line'], 'cells' => parseTableRow($row['text'])],
        $tableRows,
    );
    $headers = $rows[0]['cells'];
    $isGlossary = $inGlossarySection || (in_array('Term', $headers, true) && in_array('System Backing', $headers, true));
    if (!$isGlossary) {
        return [];
    }

    $missing = array_values(array_diff(GLOSSARY_COLUMNS, $headers));
    if ([] !== $missing) {
        throw new RuntimeException('Domain Glossary table in ' . $file . ' is missing required column(s): ' . implode(', ', $missing) . '. Expected: ' . implode(', ', GLOSSARY_COLUMNS) . '.');
    }

    $termIndex = array_search('Term', $headers, true);
    $definitionIndex = array_search('Definition', $headers, true);
    $backingIndex = array_search('System Backing', $headers, true);
    assert(is_int($termIndex) && is_int($definitionIndex) && is_int($backingIndex));

    $expectedColumns = count($headers);
    $entries = [];
    foreach (array_slice($rows, 1) as $row) {
        $cells = $row['cells'];
        if (count($cells) !== $expectedColumns) {
            throw new RuntimeException(sprintf(
                'Domain Glossary table row at line %d in %s has %d column(s), expected %d.',
                $row['line'],
                $file,
                count($cells),
                $expectedColumns,
            ));
        }

        if (isSeparatorRow($cells)) {
            continue;
        }

        $term = trim($cells[$termIndex], "* \t");
        $backing = $cells[$backingIndex];
        if ('' !== $term) {
            $entries[] = [
                'term' => $term,
                'definition' => $cells[$definitionIndex],
                'system_backing' => $backing,
                'tokens' => extractTokens($backing),
            ];
        }
    }

    return $entries;
}

/**
 * @return list<string>
 */
function parseTableRow(string $line): array
{
    $trimmed = trim($line);
    if (str_starts_with($trimmed, '|')) {
        $trimmed = substr($trimmed, 1);
    }

    if (str_ends_with($trimmed, '|') && !str_ends_with($trimmed, '\|')) {
        $trimmed = substr($trimmed, 0, -1);
    }

    $cells = preg_split('/(?<!\\\\)\|/', $trimmed);

    return array_map(trim(...), false === $cells ? [] : $cells);
}

/**
 * @param list<string> $cells
 */
function isSeparatorRow(array $cells): bool
{
    foreach ($cells as $cell) {
        if (1 !== preg_match('/^:?-+:?$/', $cell)) {
            return false;
        }
    }

    return true;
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

    $inScopeServices = $seededServices;
    $customNames = array_keys($customByName);
    $ownerByIdPrefix = static function (string $serviceId) use ($customNames): ?string {
        foreach ($customNames as $name) {
            if (str_starts_with($serviceId, $name . '.')) {
                return $name;
            }
        }

        return null;
    };
    $pullInService = static function (?string $owner, ?string $serviceId = null) use (&$inScopeExtensions, &$inScopeServices, $customByName, $localSet): void {
        if (null !== $owner && isset($customByName[$owner]) && !isset($localSet['extension:' . $owner])) {
            $inScopeExtensions[$owner] = true;
            if (null !== $serviceId && '' !== $serviceId) {
                $inScopeServices[$serviceId] = true;
            }
        }
    };

    // Include aliases pointing to or from seeded services (or seeded extension ID prefixes).
    $seededServiceKeys = $seededServices;
    foreach ($serviceAliases as $alias => $target) {
        if (!is_string($alias) || !is_string($target)) {
            continue;
        }

        $aliasIdOwner = $ownerByIdPrefix($alias);
        $targetIdOwner = $ownerByIdPrefix($target);

        if (isset($seededServices[$target]) || (null !== $targetIdOwner && isset($seededExtensions[$targetIdOwner]))) {
            $seededServiceKeys[$alias] = true;
            $pullInService($serviceOwners[$alias] ?? $aliasIdOwner, $alias);
        }

        if (isset($seededServices[$alias]) || (null !== $aliasIdOwner && isset($seededExtensions[$aliasIdOwner]))) {
            $seededServiceKeys[$target] = true;
            $pullInService($resolveServiceOwner($target) ?? $targetIdOwner, $target);
        }
    }

    $serviceArgs = is_array($inventory['service_args'] ?? null) ? $inventory['service_args'] : [];
    foreach ($serviceArgs as $svcId => $args) {
        if (!is_string($svcId) || !is_array($args)) {
            continue;
        }

        $argsList = array_values(array_filter($args, is_string(...)));
        // Forward: seeded service injects another custom service.
        if (isset($seededServiceKeys[$svcId])) {
            foreach ($argsList as $argSvc) {
                $resolvedTarget = is_string($serviceAliases[$argSvc] ?? null) ? $serviceAliases[$argSvc] : $argSvc;
                $pullInService($resolveServiceOwner($argSvc), $resolvedTarget);
            }
        }

        // Reverse: another custom service injects a seeded service (or its alias).
        if ([] !== array_intersect($argsList, array_keys($seededServiceKeys))) {
            $pullInService($resolveServiceOwner($svcId), $svcId);
        }
    }

    // Inlined private services whose owner differs from their parent service's owner.
    foreach (listOf($inventory['private_services'] ?? []) as $ps) {
        $parent = stringValue($ps['parent'] ?? null);
        $psOwner = is_string($ps['owner'] ?? null) ? $ps['owner'] : null;

        if ('' !== $parent && isset($seededServiceKeys[$parent])) {
            $pullInService($psOwner);
        }

        if (null !== $psOwner && isset($seededExtensions[$psOwner]) && '' !== $parent) {
            $pullInService($resolveServiceOwner($parent) ?? $ownerByIdPrefix($parent), $parent);
        }
    }

    // Services whose ID prefix owner differs from their declared owner (for example, class swap via compiler pass).
    foreach ($serviceOwners as $svcId => $owner) {
        $idOwner = $ownerByIdPrefix($svcId);
        if (null === $idOwner || $idOwner === $owner) {
            continue;
        }

        if (isset($seededExtensions[$idOwner])) {
            $pullInService($owner, $svcId);
        }

        if (isset($seededExtensions[$owner])) {
            $pullInService($idOwner, $svcId);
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

/**
 * @param array<string, mixed> $inventory
 * @param array{slug: string, title: string, business_value: string, personas_served: list<array{name: string, tokens: list<string>}>, footprint: list<string>} $featureContext
 * @param array{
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
 * } $expanded
 *
 * @return array<string, mixed>
 */
function buildPresentationSlice(array $inventory, array $featureContext, array $expanded): array
{
    $inScopeExtSet = array_fill_keys($expanded['extensions'], true);
    $inScopeConfigSet = array_fill_keys($expanded['configs'], true);
    $inScopeViewSet = array_fill_keys($expanded['views'], true);

    $inScopeEntityTypes = [];
    foreach ($expanded['bundles'] as $bundleKey) {
        $parts = explode('.', $bundleKey, 2);
        if ('' !== $parts[0]) {
            $inScopeEntityTypes[$parts[0]] = true;
        }
    }

    $routesByName = [];
    foreach (listOf($inventory['custom'] ?? []) as $code) {
        $extName = stringValue($code['name'] ?? null);
        if (!isset($inScopeExtSet[$extName])) {
            continue;
        }

        foreach (listOf($code['routes'] ?? []) as $route) {
            $rName = stringValue($route['name'] ?? null);
            if ('' !== $rName) {
                $route['extension'] = $extName;
                $routesByName[$rName] = $route;
            }
        }
    }

    foreach (listOf($inventory['entity_routes'] ?? []) as $er) {
        $rName = stringValue($er['name'] ?? null);
        $et = stringValue($er['entity_type'] ?? null);
        if ('' !== $rName && !isset($routesByName[$rName]) && (isset($inScopeEntityTypes[$et]) || matchesAny($featureContext['footprint'], $rName))) {
            $er['extension'] = null;
            $routesByName[$rName] = $er;
        }
    }

    $routes = array_values($routesByName);
    usort($routes, static fn(array $a, array $b): int => [stringValue($a['extension'] ?? ''), stringValue($a['name'] ?? '')] <=> [stringValue($b['extension'] ?? ''), stringValue($b['name'] ?? '')]);

    $controllersAndForms = [];
    foreach ($routes as $route) {
        $defaults = is_array($route['defaults'] ?? null) ? $route['defaults'] : [];
        foreach (['_controller' => 'controller', '_form' => 'form', '_entity_form' => 'entity_form'] as $key => $type) {
            $target = $defaults[$key] ?? null;
            if (is_string($target) && '' !== $target) {
                $controllersAndForms[] = [
                    'route' => stringValue($route['name'] ?? null),
                    'path' => stringValue($route['path'] ?? null),
                    'type' => $type,
                    'target' => $target,
                    'extension' => $route['extension'] ?? null,
                ];
            }
        }
    }

    $views = [];
    foreach (listOf($inventory['views'] ?? []) as $view) {
        $vid = stringValue($view['id'] ?? null);
        if (isset($inScopeViewSet[$vid])) {
            $views[] = $view;
        }
    }

    usort($views, static fn(array $a, array $b): int => stringValue($a['id'] ?? '') <=> stringValue($b['id'] ?? ''));

    $blocksByKey = [];
    foreach (listOf($inventory['custom'] ?? []) as $code) {
        $extName = stringValue($code['name'] ?? null);
        $extInScope = isset($inScopeExtSet[$extName]);
        foreach (listOf($code['blocks'] ?? []) as $block) {
            $cfg = stringValue($block['config'] ?? null);
            $bid = stringValue($block['id'] ?? null);
            if ($extInScope || ('' !== $cfg && isset($inScopeConfigSet[$cfg]))) {
                $dedupKey = '' !== $cfg ? $cfg : $extName . ':' . $bid;
                if (!isset($blocksByKey[$dedupKey])) {
                    $block['extension'] = $extName;
                    $blocksByKey[$dedupKey] = $block;
                }
            }
        }
    }

    $blocks = array_values($blocksByKey);
    usort($blocks, static fn(array $a, array $b): int => [stringValue($a['config'] ?? ''), stringValue($a['id'] ?? '')] <=> [stringValue($b['config'] ?? ''), stringValue($b['id'] ?? '')]);

    $libraries = [];
    $templates = [];
    $themeFiles = [];
    $packageJson = [];
    foreach (listOf($inventory['custom'] ?? []) as $code) {
        $extName = stringValue($code['name'] ?? null);
        if (!isset($inScopeExtSet[$extName])) {
            continue;
        }

        foreach (listOf($code['libraries'] ?? []) as $lib) {
            $lib['extension'] = $extName;
            $libraries[] = $lib;
        }

        foreach (is_array($code['templates'] ?? null) ? $code['templates'] : [] as $tpl) {
            if (is_string($tpl) && '' !== $tpl) {
                $templates[] = ['extension' => $extName, 'template' => $tpl];
            }
        }

        foreach (is_array($code['theme_files'] ?? null) ? $code['theme_files'] : [] as $tf) {
            if (is_string($tf) && '' !== $tf) {
                $themeFiles[] = ['extension' => $extName, 'file' => $tf];
            }
        }

        $packageJson[] = [
            'extension' => $extName,
            'package_json' => (bool) ($code['package_json'] ?? false),
        ];
    }

    usort($libraries, static fn(array $a, array $b): int => [stringValue($a['extension'] ?? ''), stringValue($a['name'] ?? '')] <=> [stringValue($b['extension'] ?? ''), stringValue($b['name'] ?? '')]);
    usort($templates, static fn(array $a, array $b): int => [$a['extension'], $a['template']] <=> [$b['extension'], $b['template']]);
    usort($themeFiles, static fn(array $a, array $b): int => [$a['extension'], $a['file']] <=> [$b['extension'], $b['file']]);
    usort($packageJson, static fn(array $a, array $b): int => $a['extension'] <=> $b['extension']);

    $themeHooks = [];
    foreach ($expanded['hooks'] as $h) {
        if (isThemeHook($h['hook'])) {
            $themeHooks[] = ['extension' => $h['extension'], 'hook' => $h['hook'], 'kind' => 'in_scope'];
        }
    }

    foreach ($expanded['hook_candidates'] as $h) {
        if (isThemeHook($h['hook'])) {
            $themeHooks[] = ['extension' => $h['extension'], 'hook' => $h['hook'], 'kind' => 'candidate'];
        }
    }

    usort($themeHooks, static fn(array $a, array $b): int => [$a['extension'], $a['hook'], $a['kind']] <=> [$b['extension'], $b['hook'], $b['kind']]);

    return [
        'slice' => 'presentation',
        'drupal' => $inventory['drupal'] ?? null,
        'feature' => $featureContext,
        'routes' => $routes,
        'controllers_and_forms' => $controllersAndForms,
        'views' => $views,
        'blocks' => $blocks,
        'libraries' => $libraries,
        'templates' => $templates,
        'theme_files' => $themeFiles,
        'theme_hooks' => $themeHooks,
        'package_json' => $packageJson,
    ];
}

function isThemeHook(string $hook): bool
{
    return 'theme' === $hook || str_starts_with($hook, 'theme_') || str_starts_with($hook, 'preprocess_');
}

/**
 * @param array<string, mixed> $inventory
 * @param array{slug: string, title: string, business_value: string, personas_served: list<array{name: string, tokens: list<string>}>, footprint: list<string>} $featureContext
 * @param array{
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
 * } $expanded
 * @param array{
 *   sibling_overlaps: list<array{extension: string, siblings: list<string>}>,
 *   owner_features: array{routes: array<string, list<string>>, services: array<string, list<string>>, plugins: array<string, list<string>>}
 * } $overlaps
 * @param list<list<string>> $domainBatches
 *
 * @return array<string, mixed>
 */
function buildDomainSlice(
    array $inventory,
    array $featureContext,
    array $expanded,
    array $overlaps,
    array $domainBatches,
    ?int $domainBatchIndex,
): array {
    $batchMeta = null;
    if (null !== $domainBatchIndex) {
        $batchItems = $domainBatches[$domainBatchIndex - 1];
        $batchMeta = [
            'index' => $domainBatchIndex,
            'total' => count($domainBatches),
            'items' => $batchItems,
        ];
        $selectedExts = [];
        $selectedContrib = [];
        $selectedBundles = [];
        $selectedWorkflows = [];
        $selectedSearchApi = [];
        foreach ($batchItems as $itemKey) {
            if (str_starts_with($itemKey, 'extension:')) {
                $selectedExts[] = substr($itemKey, strlen('extension:'));
            } elseif (str_starts_with($itemKey, 'contrib:')) {
                $selectedContrib[] = substr($itemKey, strlen('contrib:'));
            } elseif (str_starts_with($itemKey, 'bundle:')) {
                $selectedBundles[] = substr($itemKey, strlen('bundle:'));
            } elseif (str_starts_with($itemKey, 'workflow:')) {
                $selectedWorkflows[] = substr($itemKey, strlen('workflow:'));
            } elseif (str_starts_with($itemKey, 'search_api_index:')) {
                $selectedSearchApi[] = substr($itemKey, strlen('search_api_index:'));
            }
        }
    } else {
        $selectedExts = $expanded['extensions'];
        $selectedContrib = $expanded['contrib'];
        $selectedBundles = $expanded['bundles'];
        $selectedWorkflows = $expanded['workflows'];
        $selectedSearchApi = $expanded['search_api_indexes'];
    }

    $extSet = array_fill_keys($selectedExts, true);
    $contribSet = array_fill_keys($selectedContrib, true);
    $bundleSet = array_fill_keys($selectedBundles, true);
    $workflowSet = array_fill_keys($selectedWorkflows, true);
    $searchApiSet = array_fill_keys($selectedSearchApi, true);

    $extensionsMeta = is_array($inventory['extensions'] ?? null) ? $inventory['extensions'] : [];
    $extensions = [];
    foreach (listOf($extensionsMeta['custom'] ?? []) as $ext) {
        $name = stringValue($ext['name'] ?? null);
        if (isset($extSet[$name])) {
            $extensions[] = $ext;
        }
    }

    usort($extensions, static fn(array $a, array $b): int => stringValue($a['name'] ?? '') <=> stringValue($b['name'] ?? ''));

    $serviceOwners = [];
    $customByName = [];
    foreach (listOf($inventory['custom'] ?? []) as $code) {
        $extName = stringValue($code['name'] ?? null);
        if ('' === $extName) {
            continue;
        }

        $customByName[$extName] = $code;
        foreach (is_array($code['services'] ?? null) ? $code['services'] : [] as $svc) {
            if (is_string($svc) && '' !== $svc) {
                $serviceOwners[$svc] = $extName;
            }
        }
    }

    $serviceAliases = is_array($inventory['service_aliases'] ?? null) ? $inventory['service_aliases'] : [];
    $aliasesByTarget = [];
    foreach ($serviceAliases as $alias => $target) {
        if (is_string($alias) && is_string($target) && '' !== $alias && '' !== $target) {
            $aliasesByTarget[$target][] = $alias;
        }
    }

    $serviceArgs = is_array($inventory['service_args'] ?? null) ? $inventory['service_args'] : [];
    $serviceTags = is_array($inventory['service_tags'] ?? null) ? $inventory['service_tags'] : [];
    $privateById = [];
    foreach (listOf($inventory['private_services'] ?? []) as $ps) {
        $psId = stringValue($ps['id'] ?? null);
        if ('' !== $psId) {
            $privateById[$psId] = $ps;
        }
    }

    $selectedServiceIds = [];
    if (null === $domainBatchIndex) {
        $selectedServiceIds = $expanded['services'];
    } else {
        $inScopeExtSet = array_fill_keys($expanded['extensions'], true);
        foreach ($expanded['services'] as $svcId) {
            $owner = $serviceOwners[$svcId] ?? null;
            if (null !== $owner && isset($extSet[$owner])) {
                $selectedServiceIds[] = $svcId;
            } elseif (1 === $domainBatchIndex && (null === $owner || !isset($inScopeExtSet[$owner]))) {
                $selectedServiceIds[] = $svcId;
            }
        }
    }

    $services = [];
    foreach (sortedUnique($selectedServiceIds) as $svcId) {
        $aliases = sortedUnique($aliasesByTarget[$svcId] ?? []);
        $tags = [];
        foreach (array_merge([$svcId], $aliases) as $tagKey) {
            foreach (is_array($serviceTags[$tagKey] ?? null) ? $serviceTags[$tagKey] : [] as $tag) {
                if (is_string($tag) && '' !== $tag) {
                    $tags[] = $tag;
                }
            }
        }

        $rawArgs = is_array($serviceArgs[$svcId] ?? null) ? $serviceArgs[$svcId] : [];
        $args = array_values(array_filter($rawArgs, is_string(...)));
        $services[] = [
            'id' => $svcId,
            'owner' => $serviceOwners[$svcId] ?? null,
            'args' => $args,
            'aliases' => $aliases,
            'tags' => sortedUnique($tags),
            'private' => $privateById[$svcId] ?? null,
        ];
    }

    $plugins = [];
    $eventListeners = [];
    foreach ($selectedExts as $extName) {
        $code = $customByName[$extName] ?? null;
        if (null === $code) {
            continue;
        }

        foreach (is_array($code['plugins'] ?? null) ? $code['plugins'] : [] as $pluginType => $pluginList) {
            foreach (listOf($pluginList) as $plugin) {
                $plugins[] = [
                    'extension' => $extName,
                    'type' => (string) $pluginType,
                    'id' => stringValue($plugin['id'] ?? null),
                    'class' => stringValue($plugin['class'] ?? null),
                ];
            }
        }

        foreach (listOf($code['event_listeners'] ?? []) as $el) {
            $eventListeners[] = [
                'extension' => $extName,
                'event' => stringValue($el['event'] ?? null),
                'listener' => stringValue($el['listener'] ?? null),
            ];
        }
    }

    usort($plugins, static fn(array $a, array $b): int => [$a['extension'], $a['type'], $a['id']] <=> [$b['extension'], $b['type'], $b['id']]);
    usort($eventListeners, static fn(array $a, array $b): int => [$a['extension'], $a['event'], $a['listener']] <=> [$b['extension'], $b['event'], $b['listener']]);

    $hooks = array_values(array_filter(
        $expanded['hooks'],
        static fn(array $h): bool => isset($extSet[$h['extension']]),
    ));
    $hookCandidates = array_values(array_filter(
        $expanded['hook_candidates'],
        static fn(array $h): bool => isset($extSet[$h['extension']]) || (1 === ($domainBatchIndex ?? 1) && !in_array($h['extension'], $expanded['extensions'], true)),
    ));

    $bundles = [];
    $entityTypeIds = [];
    foreach (listOf($inventory['bundles'] ?? []) as $bundle) {
        $bk = stringValue($bundle['entity_type'] ?? null) . '.' . stringValue($bundle['bundle'] ?? null);
        if (isset($bundleSet[$bk])) {
            $bundles[] = $bundle;
            $et = stringValue($bundle['entity_type'] ?? null);
            if ('' !== $et) {
                $entityTypeIds[$et] = true;
            }
        }
    }

    usort($bundles, static fn(array $a, array $b): int => [stringValue($a['entity_type'] ?? ''), stringValue($a['bundle'] ?? '')] <=> [stringValue($b['entity_type'] ?? ''), stringValue($b['bundle'] ?? '')]);

    $entities = [];
    foreach (listOf($inventory['entity_types'] ?? []) as $entityType) {
        $eid = stringValue($entityType['id'] ?? null);
        $provider = stringValue($entityType['provider'] ?? null);
        $bundleOf = stringValue($entityType['bundle_of'] ?? null);
        if (isset($entityTypeIds[$eid]) || ('' !== $bundleOf && isset($entityTypeIds[$bundleOf])) || ('' !== $provider && isset($extSet[$provider]))) {
            $entities[] = $entityType;
        }
    }

    usort($entities, static fn(array $a, array $b): int => stringValue($a['id'] ?? '') <=> stringValue($b['id'] ?? ''));

    $workflows = [];
    foreach (listOf($inventory['workflows'] ?? []) as $wf) {
        if (isset($workflowSet[stringValue($wf['id'] ?? null)])) {
            $workflows[] = $wf;
        }
    }

    usort($workflows, static fn(array $a, array $b): int => stringValue($a['id'] ?? '') <=> stringValue($b['id'] ?? ''));

    $searchApiIndexes = [];
    foreach (listOf($inventory['search_api_indexes'] ?? []) as $idx) {
        if (isset($searchApiSet[stringValue($idx['id'] ?? null)])) {
            $searchApiIndexes[] = $idx;
        }
    }

    usort($searchApiIndexes, static fn(array $a, array $b): int => stringValue($a['id'] ?? '') <=> stringValue($b['id'] ?? ''));

    $contrib = [];
    foreach (listOf($extensionsMeta['contrib'] ?? []) as $proj) {
        if (isset($contribSet[stringValue($proj['project'] ?? null)])) {
            $contrib[] = $proj;
        }
    }

    usort($contrib, static fn(array $a, array $b): int => stringValue($a['project'] ?? '') <=> stringValue($b['project'] ?? ''));

    $rawConfigDeps = is_array($inventory['config_dependencies'] ?? null) ? $inventory['config_dependencies'] : [];
    $configs = [];
    foreach ($expanded['configs'] as $cfgName) {
        $deps = is_array($rawConfigDeps[$cfgName] ?? null) ? flattenConfigDeps($rawConfigDeps[$cfgName]) : ['config' => [], 'module' => [], 'theme' => []];
        $configs[] = [
            'name' => $cfgName,
            'dependencies' => $deps,
        ];
    }

    $siblingOverlaps = array_values(array_filter(
        $overlaps['sibling_overlaps'],
        static fn(array $o): bool => isset($extSet[$o['extension']]),
    ));

    return [
        'slice' => null !== $domainBatchIndex ? 'domain:' . $domainBatchIndex : 'domain',
        'batch' => $batchMeta,
        'drupal' => $inventory['drupal'] ?? null,
        'feature' => $featureContext,
        'extensions' => $extensions,
        'services' => $services,
        'plugins' => $plugins,
        'hooks' => $hooks,
        'hook_candidates' => $hookCandidates,
        'event_listeners' => $eventListeners,
        'entities' => $entities,
        'bundles' => $bundles,
        'workflows' => $workflows,
        'search_api_indexes' => $searchApiIndexes,
        'contrib' => $contrib,
        'configs' => $configs,
        'sibling_overlaps' => $siblingOverlaps,
        'owner_features' => $overlaps['owner_features'],
    ];
}

/**
 * @param array<string, mixed> $inventory
 * @param array{slug: string, title: string, business_value: string, personas_served: list<array{name: string, tokens: list<string>}>, footprint: list<string>} $featureContext
 * @param array{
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
 * } $expanded
 * @param list<array{item: string, disposition: string, reason: string}> $excludedHits
 *
 * @return array<string, mixed>
 */
function buildAccessSlice(array $inventory, array $featureContext, array $expanded, array $excludedHits): array
{
    $inScopeExtSet = array_fill_keys($expanded['extensions'], true);
    $inScopeContribSet = array_fill_keys($expanded['contrib'], true);
    $inScopeBundleSet = array_fill_keys($expanded['bundles'], true);
    $inScopeWorkflowSet = array_fill_keys($expanded['workflows'], true);
    $inScopeViewSet = array_fill_keys($expanded['views'], true);
    $inScopeConfigSet = array_fill_keys($expanded['configs'], true);
    $inScopeRouteSet = array_fill_keys($expanded['routes'], true);

    $inScopeEntityTypes = [];
    foreach ($expanded['bundles'] as $bk) {
        $parts = explode('.', $bk, 2);
        if ('' !== $parts[0]) {
            $inScopeEntityTypes[$parts[0]] = true;
        }
    }

    $customPermissions = [];
    $extPermSet = [];
    $customAccessChecks = [];
    $routeRoleReqs = [];
    $routePermReqs = [];
    $configIgnore = [];

    $collectRouteAccess = static function (array $route, ?string $source) use (&$customAccessChecks, &$routeRoleReqs, &$routePermReqs): void {
        $rName = stringValue($route['name'] ?? null);
        $access = is_array($route['access'] ?? null) ? $route['access'] : [];

        $customAccess = $access['_custom_access'] ?? null;
        if (is_string($customAccess) && '' !== $customAccess) {
            $customAccessChecks[] = [
                'source' => $source ?? 'route',
                'route' => $rName,
                'target' => $customAccess,
            ];
        }

        $roleReq = $access['_role'] ?? null;
        if (is_string($roleReq) && '' !== $roleReq) {
            $roleParts = preg_split('/[,+]/', $roleReq);
            foreach (false === $roleParts ? [] : $roleParts as $rid) {
                $rid = trim($rid);
                if ('' !== $rid) {
                    $routeRoleReqs[$rid] = true;
                }
            }
        }

        $permReq = $access['_permission'] ?? null;
        if (is_string($permReq) && '' !== $permReq) {
            $permParts = preg_split('/[,+]/', $permReq);
            foreach (false === $permParts ? [] : $permParts as $perm) {
                $perm = trim($perm);
                if ('' !== $perm) {
                    $routePermReqs[$perm] = true;
                }
            }
        }
    };

    foreach (listOf($inventory['custom'] ?? []) as $code) {
        $extName = stringValue($code['name'] ?? null);
        if (!isset($inScopeExtSet[$extName])) {
            continue;
        }

        foreach (is_array($code['permissions'] ?? null) ? $code['permissions'] : [] as $perm) {
            if (is_string($perm) && '' !== $perm) {
                $customPermissions[] = ['extension' => $extName, 'permission' => $perm];
                $extPermSet[$perm] = true;
            }
        }

        foreach (listOf($code['routes'] ?? []) as $route) {
            $collectRouteAccess($route, 'extension:' . $extName);
        }

        foreach (is_array($code['config_ignore'] ?? null) ? $code['config_ignore'] : [] as $ci) {
            if (is_string($ci) && '' !== $ci) {
                $configIgnore[] = ['source' => 'extension:' . $extName, 'pattern' => $ci];
            }
        }
    }

    foreach (listOf($inventory['entity_routes'] ?? []) as $er) {
        $rName = stringValue($er['name'] ?? null);
        $et = stringValue($er['entity_type'] ?? null);
        if (isset($inScopeEntityTypes[$et]) || isset($inScopeRouteSet[$rName]) || matchesAny($featureContext['footprint'], $rName)) {
            $collectRouteAccess($er, 'entity_route');
        }
    }

    foreach (listOf($inventory['views'] ?? []) as $view) {
        $vid = stringValue($view['id'] ?? null);
        if (!isset($inScopeViewSet[$vid])) {
            continue;
        }

        foreach (listOf($view['displays'] ?? []) as $display) {
            $access = is_array($display['access'] ?? null) ? $display['access'] : [];
            $type = stringValue($access['type'] ?? null);
            $opts = is_array($access['options'] ?? null) ? $access['options'] : [];
            if ('perm' === $type && is_string($opts['perm'] ?? null) && '' !== $opts['perm']) {
                $routePermReqs[$opts['perm']] = true;
            } elseif ('role' === $type && is_array($opts['role'] ?? null)) {
                foreach ($opts['role'] as $rid) {
                    if (is_string($rid) && '' !== $rid) {
                        $routeRoleReqs[$rid] = true;
                    }
                }
            }
        }
    }

    $alteredAccessRoutes = [];
    foreach (listOf($inventory['altered_access_routes'] ?? []) as $ar) {
        $rName = stringValue($ar['name'] ?? null);
        $isViewRoute = false;
        if (str_starts_with($rName, 'view.')) {
            $parts = explode('.', $rName, 3);
            $isViewRoute = isset($inScopeViewSet[$parts[1] ?? '']);
        }

        $arCustomPerms = array_values(array_filter(is_array($ar['custom_permissions'] ?? null) ? $ar['custom_permissions'] : [], is_string(...)));
        $hitsExtPerm = [] !== array_intersect($arCustomPerms, array_keys($extPermSet));

        if (isset($inScopeRouteSet[$rName]) || $isViewRoute || $hitsExtPerm || matchesAny($featureContext['footprint'], $rName)) {
            $alteredAccessRoutes[] = $ar;
            $collectRouteAccess($ar, 'altered_route');
            foreach (is_array($ar['custom_access_checks'] ?? null) ? $ar['custom_access_checks'] : [] as $chk) {
                if (is_string($chk) && '' !== $chk) {
                    $customAccessChecks[] = [
                        'source' => 'altered_route',
                        'route' => $rName,
                        'target' => $chk,
                    ];
                }
            }
        }
    }

    $extensionsMeta = is_array($inventory['extensions'] ?? null) ? $inventory['extensions'] : [];
    foreach (listOf($extensionsMeta['contrib'] ?? []) as $contrib) {
        $project = stringValue($contrib['project'] ?? null);
        if (!isset($inScopeContribSet[$project])) {
            continue;
        }

        $access = is_array($contrib['access'] ?? null) ? $contrib['access'] : [];
        foreach (is_array($access['access_checks'] ?? null) ? $access['access_checks'] : [] as $chk) {
            if (is_string($chk) && '' !== $chk) {
                $customAccessChecks[] = [
                    'source' => 'contrib:' . $project,
                    'route' => null,
                    'target' => $chk,
                ];
            }
        }

        foreach (is_array($contrib['config_ignore'] ?? null) ? $contrib['config_ignore'] : [] as $ci) {
            if (is_string($ci) && '' !== $ci) {
                $configIgnore[] = ['source' => 'contrib:' . $project, 'pattern' => $ci];
            }
        }
    }

    usort($customPermissions, static fn(array $a, array $b): int => [$a['extension'], $a['permission']] <=> [$b['extension'], $b['permission']]);
    usort($alteredAccessRoutes, static fn(array $a, array $b): int => stringValue($a['name'] ?? '') <=> stringValue($b['name'] ?? ''));

    // Deduplicate customAccessChecks.
    $uniqueChecks = [];
    foreach ($customAccessChecks as $chk) {
        $k = $chk['source'] . '|' . ($chk['route'] ?? '') . '|' . $chk['target'];
        $uniqueChecks[$k] = $chk;
    }

    $customAccessChecks = array_values($uniqueChecks);
    usort($customAccessChecks, static fn(array $a, array $b): int => [$a['source'], $a['route'] ?? '', $a['target']] <=> [$b['source'], $b['route'] ?? '', $b['target']]);

    // Entity admin permissions for in-scope entity types.
    $entityAdminPerms = [];
    foreach (listOf($inventory['entity_types'] ?? []) as $et) {
        $eid = stringValue($et['id'] ?? null);
        $provider = stringValue($et['provider'] ?? null);
        $adminPerm = $et['admin_permission'] ?? null;
        if (is_string($adminPerm) && '' !== $adminPerm && (isset($inScopeEntityTypes[$eid]) || isset($inScopeExtSet[$provider]))) {
            $entityAdminPerms[$adminPerm] = true;
        }
    }

    // Disguised-entity storage audit facts for in-scope bundles.
    $storageAudit = [];
    foreach (listOf($inventory['bundles'] ?? []) as $bundle) {
        $et = stringValue($bundle['entity_type'] ?? null);
        $bid = stringValue($bundle['bundle'] ?? null);
        $bk = $et . '.' . $bid;
        if (!isset($inScopeBundleSet[$bk])) {
            continue;
        }

        $storageAudit[] = [
            'bundle' => $bk,
            'entity_type' => $et,
            'provider' => stringValue($bundle['provider'] ?? null),
            'storage_audit' => $bundle['storage_audit'] ?? null,
        ];
    }

    usort($storageAudit, static fn(array $a, array $b): int => $a['bundle'] <=> $b['bundle']);

    $configOverridden = [];
    foreach (is_array($inventory['config_overridden'] ?? null) ? $inventory['config_overridden'] : [] as $cfg) {
        if (is_string($cfg) && isset($inScopeConfigSet[$cfg])) {
            $configOverridden[] = $cfg;
        }
    }

    $configOverridden = sortedUnique($configOverridden);

    $roles = resolveRelevantRoles(
        $inventory,
        $featureContext,
        $expanded,
        array_keys($extPermSet),
        array_keys($entityAdminPerms),
        array_keys($routeRoleReqs),
        array_keys($routePermReqs),
        array_keys($inScopeWorkflowSet),
    );

    return [
        'slice' => 'access',
        'drupal' => $inventory['drupal'] ?? null,
        'feature' => $featureContext,
        'roles' => $roles,
        'custom_permissions' => $customPermissions,
        'custom_access_checks' => $customAccessChecks,
        'altered_access_routes' => $alteredAccessRoutes,
        'storage_audit' => $storageAudit,
        'config_overridden' => $configOverridden,
        'governance' => [
            'config_ignore' => $configIgnore,
            'config_splits' => listOf($inventory['config_splits'] ?? []),
            'config_drift' => $inventory['config_drift'] ?? null,
            'excluded_hits' => $excludedHits,
        ],
    ];
}

/**
 * @param array<string, mixed> $inventory
 * @param array{slug: string, title: string, business_value: string, personas_served: list<array{name: string, tokens: list<string>}>, footprint: list<string>} $featureContext
 * @param array{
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
 * } $expanded
 * @param list<string> $extPerms
 * @param list<string> $entityAdminPerms
 * @param list<string> $routeRoles
 * @param list<string> $routePerms
 * @param list<string> $workflowIds
 *
 * @return list<array<string, mixed>>
 */
function resolveRelevantRoles(
    array $inventory,
    array $featureContext,
    array $expanded,
    array $extPerms,
    array $entityAdminPerms,
    array $routeRoles,
    array $routePerms,
    array $workflowIds,
): array {
    $extPermSet = array_fill_keys($extPerms, true);
    $entityAdminPermSet = array_fill_keys($entityAdminPerms, true);
    $routeRoleSet = array_fill_keys($routeRoles, true);
    $routePermSet = array_fill_keys($routePerms, true);

    $bundleTargets = [];
    $inScopeGroupTypes = [];
    foreach ($expanded['bundles'] as $bk) {
        $parts = explode('.', $bk, 2);
        if (2 === count($parts)) {
            $bundleTargets[] = ['entity_type' => $parts[0], 'bundle' => $parts[1]];
            if ('group' === $parts[0]) {
                $inScopeGroupTypes[$parts[1]] = true;
            }
        }
    }

    $resolved = [];
    foreach (listOf($inventory['roles'] ?? []) as $role) {
        $entityType = stringValue($role['entity_type'] ?? 'user_role');
        $id = stringValue($role['id'] ?? null);
        $config = stringValue($role['config'] ?? '');
        $isAdmin = true === ($role['is_admin'] ?? false);
        $perms = array_values(array_filter(is_array($role['permissions'] ?? null) ? $role['permissions'] : [], is_string(...)));

        $matchedBy = [];

        if ($isAdmin) {
            $matchedBy[] = 'admin_role';
        }

        // Personas served.
        foreach ($featureContext['personas_served'] as $persona) {
            $tokens = $persona['tokens'];
            if ([] === $tokens) {
                continue;
            }

            $roleIdentifiers = array_filter([$config, $id, $entityType . '.' . $id], static fn(string $v): bool => '' !== $v);
            foreach ($roleIdentifiers as $rid) {
                if (matchesAny($tokens, $rid)) {
                    $matchedBy[] = 'persona:' . $persona['name'];
                }
            }

            foreach ($perms as $perm) {
                if (matchesAny($tokens, $perm)) {
                    $matchedBy[] = 'persona_permission:' . $persona['name'];
                }
            }
        }

        // Route role requirements.
        if (isset($routeRoleSet[$id]) || ('' !== $config && isset($routeRoleSet[$config]))) {
            $matchedBy[] = 'route_role:' . $id;
        }

        // Group role matching an in-scope group type bundle.
        if ('group_role' === $entityType) {
            $dashPos = strpos($id, '-');
            $groupType = false !== $dashPos ? substr($id, 0, $dashPos) : '';
            if ('' !== $groupType && isset($inScopeGroupTypes[$groupType])) {
                $matchedBy[] = 'group_role:' . $groupType;
            }
        }

        // Permission-based matching.
        foreach ($perms as $perm) {
            if (isset($extPermSet[$perm])) {
                $matchedBy[] = 'extension_permission:' . $perm;
            }

            if (isset($entityAdminPermSet[$perm])) {
                $matchedBy[] = 'entity_admin_permission:' . $perm;
            }

            if (isset($routePermSet[$perm])) {
                $matchedBy[] = 'route_permission:' . $perm;
            }

            foreach ($workflowIds as $wfId) {
                if (str_starts_with($perm, 'use ' . $wfId . ' transition ')) {
                    $matchedBy[] = 'workflow_permission:' . $wfId;
                }
            }

            foreach ($bundleTargets as $bt) {
                if (isBundleCrudPermission($perm, $bt['entity_type'], $bt['bundle'])) {
                    $matchedBy[] = 'bundle_crud:' . $bt['entity_type'] . '.' . $bt['bundle'];
                }
            }
        }

        if ([] !== $matchedBy) {
            $role['matched_by'] = sortedUnique($matchedBy);
            $resolved[] = $role;
        }
    }

    usort($resolved, static fn(array $a, array $b): int => [stringValue($a['entity_type'] ?? ''), stringValue($a['id'] ?? '')] <=> [stringValue($b['entity_type'] ?? ''), stringValue($b['id'] ?? '')]);

    return $resolved;
}

function isBundleCrudPermission(string $permission, string $entityType, string $bundle): bool
{
    if ('' === $bundle) {
        return false;
    }

    $crudPrefixes = ['create ', 'edit ', 'update ', 'delete ', 'view ', 'revert ', 'administer '];
    $hasCrud = false;
    foreach ($crudPrefixes as $prefix) {
        if (str_starts_with($permission, $prefix)) {
            $hasCrud = true;

            break;
        }
    }

    if (!$hasCrud) {
        return false;
    }

    // Group relation permissions, e.g. "create group_node:api_product entity".
    if (1 === preg_match('/:' . preg_quote($bundle, '/') . '(?:\s|$|:)/', $permission)) {
        return true;
    }

    return 1 === preg_match('/(?:^|\s)' . preg_quote($bundle, '/') . '(?:\s|$)/', $permission);
}

/**
 * @param array<string, mixed> $inventory
 * @param array{slug: string, title: string, business_value: string, personas_served: list<array{name: string, tokens: list<string>}>, footprint: list<string>} $featureContext
 * @param array{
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
 * } $expanded
 *
 * @return array<string, mixed>
 */
function buildTestsSlice(array $inventory, array $featureContext, array $expanded): array
{
    $inScopeExtSet = array_fill_keys($expanded['extensions'], true);

    $extensionTests = [];
    foreach (listOf($inventory['custom'] ?? []) as $code) {
        $extName = stringValue($code['name'] ?? null);
        if (!isset($inScopeExtSet[$extName])) {
            continue;
        }

        $tests = is_array($code['tests'] ?? null) ? $code['tests'] : [];
        $normalized = [];
        foreach ($tests as $suite => $files) {
            if (is_string($suite) && is_array($files)) {
                $normalized[$suite] = sortedUnique(array_values(array_filter($files, is_string(...))));
            }
        }

        $extensionTests[] = [
            'extension' => $extName,
            'tests' => $normalized,
        ];
    }

    usort($extensionTests, static fn(array $a, array $b): int => $a['extension'] <=> $b['extension']);

    $rawSiteTests = is_array($inventory['site_tests'] ?? null) ? $inventory['site_tests'] : [];
    $siteTests = [];
    foreach (['php', 'behat', 'playwright', 'cypress'] as $suite) {
        $entries = $rawSiteTests[$suite] ?? [];
        $siteTests[$suite] = sortedUnique(array_values(array_filter(is_array($entries) ? $entries : [], is_string(...))));
    }

    return [
        'slice' => 'tests',
        'drupal' => $inventory['drupal'] ?? null,
        'feature' => $featureContext,
        'extension_tests' => $extensionTests,
        'site_tests' => $siteTests,
    ];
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
