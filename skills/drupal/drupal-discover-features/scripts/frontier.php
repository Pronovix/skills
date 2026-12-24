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

namespace DrupalDiscoverFeatures\Frontier;

use RuntimeException;
use Throwable;

const USAGE = <<<'TXT'
    Usage: php frontier.php [options] < {inventory}

    Reads the inventory.php JSON on stdin and compares it with the feature catalog and the
    discovery state. It reads only the files that the options name.

    Options:
      --index={path}      The feature catalog (INDEX.md). Its backtick tokens in the System
                          Backing column of the 4-column Domain Glossary table (Term,
                          Definition, Owning Feature, System Backing) and in the System
                          representation and Discovery Footprint fields map items. A
                          missing file is an empty catalog. Missing glossary columns or
                          mismatched row column counts exit 1.
      --state={path}      The discovery state file (.discover-state.json). A missing file
                          has no exclusions.
      --batch-size={n}    The maximum custom extensions or contrib projects in one batch.
                          Default: 12.
      --scope={scope}     frontier (default): batch the unmapped custom extensions and
                          contrib projects. all: batch every custom extension and contrib
                          project.
      --slice={part}      Print one part of the inventory instead of the report:
                          code:{n}     the custom extensions of batch {n} (1-based), with
                                       their extension facts.
                          contrib:{n}  the contrib projects of batch {n} (1-based), with
                                       their config entities, config diffs, and access.
                          data         the entity types, bundles, workflows, and
                                       non-default core config entities.
                          access       the roles, the path, routes, and permissions of
                                       each custom extension that has routes or
                                       permissions, and contrib access participants.
      --slices-dir={dir}  Write every slice for the current --scope into {dir}
                          (creating it if needed, removing stale slice files) as
                          {slice}.json (with ":" as "-") and print {"slices":
                          {"{slice}": "{abs-path}", ...}}. Emits each code:{n} and
                          contrib:{n} batch, plus data (when bundles/workflows are in
                          scope) and access (when roles, route/permission-bearing custom
                          extensions, or access-bearing contrib projects are in scope).
                          You cannot use it with --slice or --summary.
      --summary           Print the report without the items field. You cannot use it
                          with --slice or --slices-dir.

    Report: one JSON object.
      drupal       From the inventory.
      counts       custom, contrib, bundles, roles, workflows, items, mapped, excluded,
                   unmapped.
      items        [{key, kind, status (mapped | excluded | unmapped), disposition}] for
                   the custom extensions, contrib projects, bundles, roles, and workflows.
                   Not in --summary.
      frontier     The keys of the unmapped items.
      dangling     The tokens of the catalog that name no item, config name, enabled
                   extension, route, route path, or permission: drift candidates.
      stale        The excluded items of --state that are mapped in the catalog or are not
                   in the inventory.
      batches      {"code": [...], "contrib": [...]} lists of custom extension names and
                   contrib project names.
      local        The item keys of the custom extensions and contrib projects that only an
                   active config split enables.
      config_drift From the inventory.
      warnings     From the inventory.

    Item keys: extension:{name}, contrib:{project}, bundle:{entity_type}.{bundle},
    role:{id} (or role:{entity_type}.{id} for non-core role entity types), workflow:{id}.
    The ID of an entity type without bundles also maps its bundle item.

    State file: {"excluded": [{"item": "{key}", "disposition": "plumbing | brochureware |
    sediment | local", "reason": "{text}"}]}

    Exit codes: 0 success, 1 a file that cannot be read or parsed, 2 usage error.
    TXT;

const DISPOSITIONS = ['plumbing', 'brochureware', 'sediment', 'local'];
const INLINE_BACKING_FIELDS = ['System representation', 'Discovery Footprint'];
const GLOSSARY_COLUMNS = ['Term', 'Definition', 'Owning Feature', 'System Backing'];

final class UsageException extends RuntimeException {}

/**
 * One item of the catalog frontier.
 */
final readonly class Item
{
    /**
     * @param list<string> $names the identifiers that map this item in the catalog
     * @param list<string> $extensions the enabled extensions of a custom extension or a
     *                                 contrib project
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
    $options = ['index' => null, 'state' => null, 'batch-size' => '12', 'scope' => 'frontier', 'slice' => null, 'slices-dir' => null];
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

    $batchSize = filter_var($options['batch-size'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (false === $batchSize) {
        throw new UsageException('--batch-size must be a positive integer.');
    }

    if (!in_array($options['scope'], ['frontier', 'all'], true)) {
        throw new UsageException('--scope must be frontier or all.');
    }

    if ($summary && null !== $options['slice']) {
        throw new UsageException('--summary and --slice cannot be used together.');
    }

    if ($summary && null !== $options['slices-dir']) {
        throw new UsageException('--summary and --slices-dir cannot be used together.');
    }

    if (null !== $options['slice'] && null !== $options['slices-dir']) {
        throw new UsageException('--slice and --slices-dir cannot be used together.');
    }

    $inventory = json_decode((string) stream_get_contents(STDIN), true);
    if (!is_array($inventory) || !is_array($inventory['extensions'] ?? null) || !is_array($inventory['custom'] ?? null)) {
        throw new UsageException('Pipe the JSON output of inventory.php to stdin.');
    }

    /** @var array<string, mixed> $inventory */
    $extensions = is_array($inventory['extensions']) ? $inventory['extensions'] : [];
    $items = items($inventory);
    $tokens = null === $options['index'] ? [] : catalogTokens($options['index']);
    $excluded = null === $options['state'] ? [] : exclusions($options['state']);
    $statuses = statuses($items, $tokens, $excluded);
    $frontier = array_keys(array_filter($statuses, static fn(array $status): bool => 'unmapped' === $status['status']));

    $customNames = array_values(array_filter(array_column(listOf($extensions['custom'] ?? []), 'name'), is_string(...)));
    $contribNames = array_values(array_filter(array_column(listOf($extensions['contrib'] ?? []), 'project'), is_string(...)));
    $batchableCode = 'all' === $options['scope']
        ? $customNames
        : array_values(array_filter($customNames, static fn(string $name): bool => in_array('extension:' . $name, $frontier, true)));
    $batchableContrib = 'all' === $options['scope']
        ? $contribNames
        : array_values(array_filter($contribNames, static fn(string $project): bool => in_array('contrib:' . $project, $frontier, true)));
    $batches = [
        'code' => batches($batchableCode, $batchSize),
        'contrib' => batches($batchableContrib, $batchSize),
    ];

    if (null !== $options['slice']) {
        echo encode(slice($inventory, $options['slice'], $batches)), "\n";

        return 0;
    }

    if (null !== $options['slices-dir']) {
        $written = writeSlices($inventory, $batches, $frontier, $options['scope'], $options['slices-dir']);
        echo encode(['slices' => (object) $written]), "\n";

        return 0;
    }

    $stale = [];
    foreach (array_keys($excluded) as $key) {
        if (!isset($statuses[$key]) || 'mapped' === $statuses[$key]['status']) {
            $stale[] = $key;
        }
    }

    sort($stale);
    $counts = [
        'custom' => count($customNames),
        'contrib' => count(listOf($extensions['contrib'] ?? [])),
        'bundles' => count(listOf($inventory['bundles'] ?? [])),
        'roles' => count(listOf($inventory['roles'] ?? [])),
        'workflows' => count(listOf($inventory['workflows'] ?? [])),
        'items' => count($items),
    ];
    foreach (['mapped', 'excluded', 'unmapped'] as $status) {
        $counts[$status] = count(array_filter($statuses, static fn(array $entry): bool => $status === $entry['status']));
    }

    $itemList = [];
    foreach ($statuses as $key => $status) {
        $itemList[] = ['key' => $key, 'kind' => $items[$key]->kind, ...$status];
    }

    $report = [
        'drupal' => $inventory['drupal'] ?? null,
        'counts' => $counts,
        'items' => $itemList,
        'frontier' => $frontier,
        'dangling' => dangling($tokens, $items, $inventory),
        'stale' => $stale,
        'batches' => $batches,
        'local' => local($inventory, $items),
        'config_drift' => $inventory['config_drift'] ?? null,
        'warnings' => listOf($inventory['warnings'] ?? []),
    ];
    if ($summary) {
        unset($report['items']);
    }

    echo encode($report), "\n";

    return 0;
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
        // An entity type without bundles has one bundle with its own ID: its ID names the item.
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

/**
 * The backtick tokens of the backing fields of the catalog: the System Backing column of
 * the Domain Glossary table, the System representation notes, and the Discovery Footprint
 * lines.
 *
 * @return list<string>
 */
function catalogTokens(string $file): array
{
    if (!is_file($file)) {
        return [];
    }

    $text = readFile($file);
    $backingSpans = [];
    $lines = preg_split('/\R/', $text);
    $inGlossarySection = false;
    $glossaryLevel = 0;
    $inFence = false;
    /** @var list<string> $tableRows */
    $tableRows = [];
    $flushTable = static function () use (&$tableRows, &$backingSpans, &$inGlossarySection, $file): void {
        if ([] === $tableRows) {
            return;
        }

        array_push($backingSpans, ...glossaryTableSpans($tableRows, $inGlossarySection, $file));
        $tableRows = [];
    };

    foreach (false === $lines ? [] : $lines as $line) {
        $trimmedLine = ltrim($line);
        if (str_starts_with($trimmedLine, '```') || str_starts_with($trimmedLine, '~~~')) {
            $flushTable();
            $inFence = !$inFence;

            continue;
        }

        if ($inFence) {
            continue;
        }

        if (str_starts_with($trimmedLine, '|')) {
            $tableRows[] = $line;

            continue;
        }

        $flushTable();

        if (1 === preg_match('/^(#{1,6})\s+(.+?)\s*$/', $line, $headingMatch)) {
            $level = strlen($headingMatch[1]);
            $heading = trim($headingMatch[2], "# \t");
            if (0 === strcasecmp($heading, 'Domain Glossary')) {
                $inGlossarySection = true;
                $glossaryLevel = $level;
            } elseif ($inGlossarySection && $level <= $glossaryLevel) {
                $inGlossarySection = false;
            }
        }

        foreach (INLINE_BACKING_FIELDS as $field) {
            $position = strpos($line, $field);
            if (false !== $position) {
                $backingSpans[] = substr($line, $position + strlen($field));
            }
        }
    }

    $flushTable();

    $tokens = [];
    foreach ($backingSpans as $span) {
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
    }

    $tokens = array_map(strval(...), array_keys($tokens));
    sort($tokens);

    return $tokens;
}

/**
 * Validates a Markdown table when it is a Domain Glossary table and returns the
 * System Backing cell contents. Non-glossary tables are ignored.
 *
 * @param list<string> $tableRows
 *
 * @return list<string>
 */
function glossaryTableSpans(array $tableRows, bool $inGlossarySection, string $file): array
{
    $rows = array_map(parseTableRow(...), $tableRows);
    $headers = $rows[0];
    $isGlossary = $inGlossarySection || (in_array('Term', $headers, true) && in_array('System Backing', $headers, true));
    if (!$isGlossary) {
        return [];
    }

    $missing = array_values(array_diff(GLOSSARY_COLUMNS, $headers));
    if ([] !== $missing) {
        throw new RuntimeException('Domain Glossary table in ' . $file . ' is missing required column(s): ' . implode(', ', $missing) . '. Expected: ' . implode(', ', GLOSSARY_COLUMNS) . '.');
    }

    $backingIndex = array_search('System Backing', $headers, true);
    assert(is_int($backingIndex));

    $expectedColumns = count($headers);
    $spans = [];
    foreach (array_slice($rows, 1) as $row) {
        if (count($row) !== $expectedColumns) {
            throw new RuntimeException('Domain Glossary table row in ' . $file . ' has ' . count($row) . ' column(s), expected ' . $expectedColumns . '.');
        }

        if (isSeparatorRow($row)) {
            continue;
        }

        $spans[] = $row[$backingIndex];
    }

    return $spans;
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
 * @return array<string, string> item key => disposition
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
        if (!is_string($item) || !is_string($disposition) || !in_array($disposition, DISPOSITIONS, true)) {
            throw new RuntimeException('Each state entry needs an "item" and a "disposition" (' . implode(', ', DISPOSITIONS) . '): ' . $file);
        }

        $excluded[$item] = $disposition;
    }

    ksort($excluded);

    return $excluded;
}

function matches(string $token, string $value): bool
{
    return $token === $value || (str_contains($token, '*') && fnmatch($token, $value, FNM_NOESCAPE));
}

/**
 * @param array<string, Item> $items
 * @param list<string> $tokens
 * @param array<string, string> $excluded
 *
 * @return array<string, array{status: string, disposition: ?string}>
 */
function statuses(array $items, array $tokens, array $excluded): array
{
    $statuses = [];
    foreach ($items as $key => $item) {
        $mapped = false;
        foreach ($tokens as $token) {
            foreach ($item->names as $name) {
                $mapped = $mapped || matches($token, $name);
            }
        }

        $disposition = $excluded[$key] ?? null;
        $statuses[$key] = match (true) {
            $mapped => ['status' => 'mapped', 'disposition' => null],
            null !== $disposition => ['status' => 'excluded', 'disposition' => $disposition],
            default => ['status' => 'unmapped', 'disposition' => null],
        };
    }

    return $statuses;
}

/**
 * The catalog tokens that name nothing in the inventory. A token is checked when it looks
 * like a machine name, a config name, or a path; prose and code symbols are skipped.
 *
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
            $found = $found || matches($token, $candidate);
        }

        if (!$found) {
            $dangling[] = $token;
        }
    }

    return $dangling;
}

/**
 * The items that only an active config split enables. A contrib project is local when
 * every enabled extension of it is in a split. Core extensions are not items.
 *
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
 * @param array<string, mixed> $inventory
 * @param array{code: list<list<string>>, contrib: list<list<string>>} $batches
 *
 * @return array<string, mixed>
 */
function slice(array $inventory, string $part, array $batches): array
{
    $extensions = is_array($inventory['extensions']) ? $inventory['extensions'] : [];
    if (1 === preg_match('/^code:([1-9]\d*)$/', $part, $match)) {
        $names = $batches['code'][(int) $match[1] - 1] ?? throw new UsageException('No batch ' . $match[1] . ': there are ' . count($batches['code']) . '.');
        $pick = static fn(mixed $list): array => array_values(array_filter(listOf($list), static fn(array $entry): bool => in_array($entry['name'] ?? null, $names, true)));

        return ['extensions' => $pick($extensions['custom'] ?? []), 'custom' => $pick($inventory['custom'] ?? [])];
    }

    if (1 === preg_match('/^contrib:([1-9]\d*)$/', $part, $match)) {
        $projects = $batches['contrib'][(int) $match[1] - 1] ?? throw new UsageException('No contrib batch ' . $match[1] . ': there are ' . count($batches['contrib']) . '.');
        $pick = static fn(mixed $list): array => array_values(array_filter(listOf($list), static fn(array $entry): bool => in_array($entry['project'] ?? null, $projects, true)));

        return ['contrib' => $pick($extensions['contrib'] ?? [])];
    }

    return match ($part) {
        'data' => [
            'entity_types' => $inventory['entity_types'] ?? [],
            'bundles' => $inventory['bundles'] ?? [],
            'workflows' => $inventory['workflows'] ?? [],
            'core_config_entities' => is_array($inventory['core_config_entities'] ?? null) ? (object) $inventory['core_config_entities'] : (object) [],
        ],
        'access' => [
            'roles' => $inventory['roles'] ?? [],
            'custom' => accessExtensions($inventory, $extensions),
            'contrib_access' => contribAccess($extensions),
        ],
        default => throw new UsageException('--slice must be code:{n}, contrib:{n}, data, or access.'),
    };
}

/**
 * Writes every active slice for the current scope to $dir and returns {slice => path}.
 *
 * @param array<string, mixed> $inventory
 * @param array{code: list<list<string>>, contrib: list<list<string>>} $batches
 * @param list<string> $frontier
 *
 * @return array<string, string>
 */
function writeSlices(array $inventory, array $batches, array $frontier, string $scope, string $dir): array
{
    if (is_file($dir)) {
        throw new RuntimeException('Cannot create slices directory ' . $dir . ': a file already exists at that path.');
    }

    if (!is_dir($dir) && !mkdir($dir, 0o777, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create slices directory ' . $dir);
    }

    $resolved = realpath($dir);
    if (false === $resolved) {
        throw new RuntimeException('Cannot resolve slices directory ' . $dir);
    }

    $entries = scandir($resolved);
    if (false !== $entries) {
        foreach ($entries as $entry) {
            if (1 === preg_match('/^(?:access|data|(?:code|contrib)-[1-9]\d*)\.json$/', $entry)) {
                $stale = $resolved . DIRECTORY_SEPARATOR . $entry;
                if (is_file($stale) && !unlink($stale)) {
                    throw new RuntimeException('Cannot remove stale slice file ' . $stale);
                }
            }
        }
    }

    $prefix = rtrim($resolved, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $written = [];
    foreach (activeSliceNames($inventory, $batches, $frontier, $scope) as $part) {
        $path = $prefix . str_replace(':', '-', $part) . '.json';
        $data = slice($inventory, $part, $batches);
        if (false === file_put_contents($path, encode($data) . "\n")) {
            throw new RuntimeException('Cannot write slice file ' . $path);
        }

        $written[$part] = $path;
    }

    return $written;
}

/**
 * Returns the active slice names in deterministic order (access first, then code, contrib, data).
 *
 * @param array<string, mixed> $inventory
 * @param array{code: list<list<string>>, contrib: list<list<string>>} $batches
 * @param list<string> $frontier
 *
 * @return list<string>
 */
function activeSliceNames(array $inventory, array $batches, array $frontier, string $scope): array
{
    $parts = [];
    $frontierSet = array_fill_keys($frontier, true);
    $extensions = is_array($inventory['extensions']) ? $inventory['extensions'] : [];

    if (hasAccessSliceWork($inventory, $extensions, $frontierSet, $scope)) {
        $parts[] = 'access';
    }

    foreach (array_keys($batches['code']) as $index) {
        $parts[] = 'code:' . ($index + 1);
    }

    foreach (array_keys($batches['contrib']) as $index) {
        $parts[] = 'contrib:' . ($index + 1);
    }

    if (hasDataSliceWork($inventory, $frontier, $scope)) {
        $parts[] = 'data';
    }

    return $parts;
}

/**
 * @param array<string, mixed> $inventory
 * @param list<string> $frontier
 */
function hasDataSliceWork(array $inventory, array $frontier, string $scope): bool
{
    if ('all' === $scope) {
        return [] !== listOf($inventory['entity_types'] ?? [])
            || [] !== listOf($inventory['bundles'] ?? [])
            || [] !== listOf($inventory['workflows'] ?? [])
            || (is_array($inventory['core_config_entities'] ?? null) && [] !== $inventory['core_config_entities']);
    }

    foreach ($frontier as $key) {
        if (str_starts_with($key, 'bundle:') || str_starts_with($key, 'workflow:')) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $inventory
 * @param array<mixed> $extensions
 * @param array<string, true> $frontierSet
 */
function hasAccessSliceWork(array $inventory, array $extensions, array $frontierSet, string $scope): bool
{
    $accessCustom = accessExtensions($inventory, $extensions);
    $accessContrib = contribAccess($extensions);

    if ('all' === $scope) {
        return [] !== listOf($inventory['roles'] ?? [])
            || [] !== $accessCustom
            || [] !== $accessContrib;
    }

    foreach (array_keys($frontierSet) as $key) {
        if (str_starts_with($key, 'role:')) {
            return true;
        }
    }

    foreach ($accessCustom as $entry) {
        if (isset($frontierSet['extension:' . stringValue($entry['name'] ?? null)])) {
            return true;
        }
    }

    foreach ($accessContrib as $entry) {
        if (isset($frontierSet['contrib:' . stringValue($entry['project'] ?? null)])) {
            return true;
        }
    }

    return false;
}

/**
 * Contrib projects that have access hooks, access checks, or auth providers.
 *
 * @param array<mixed> $extensions
 *
 * @return list<array<string, mixed>>
 */
function contribAccess(array $extensions): array
{
    $result = [];
    foreach (listOf($extensions['contrib'] ?? []) as $project) {
        $access = is_array($project['access'] ?? null) ? $project['access'] : [];
        $hooks = is_array($access['hooks'] ?? null) ? $access['hooks'] : [];
        $checks = is_array($access['access_checks'] ?? null) ? $access['access_checks'] : [];
        $auth = is_array($access['auth_providers'] ?? null) ? $access['auth_providers'] : [];
        if ([] === $hooks && [] === $checks && [] === $auth) {
            continue;
        }

        $result[] = [
            'project' => stringValue($project['project'] ?? null),
            'path' => $project['path'] ?? null,
            'extensions' => $project['extensions'] ?? [],
            'access' => [
                'hooks' => $hooks,
                'access_checks' => $checks,
                'auth_providers' => $auth,
            ],
        ];
    }

    return $result;
}

/**
 * The path, routes, and permissions of each custom extension that has routes or permissions.
 *
 * @param array<string, mixed> $inventory
 * @param array<mixed> $extensions
 *
 * @return list<array<string, mixed>>
 */
function accessExtensions(array $inventory, array $extensions): array
{
    $paths = array_column(listOf($extensions['custom'] ?? []), 'path', 'name');
    $access = [];
    foreach (listOf($inventory['custom'] ?? []) as $code) {
        $routes = $code['routes'] ?? [];
        $permissions = $code['permissions'] ?? [];
        if ([] === $routes && [] === $permissions) {
            continue;
        }

        $name = stringValue($code['name'] ?? null);
        $access[] = ['name' => $name, 'path' => $paths[$name] ?? null, 'routes' => $routes, 'permissions' => $permissions];
    }

    return $access;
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
