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

// Router for `php -S`: serves the Drupal.org api-d7 node endpoints from the
// JSON fixture named by the FIXTURE environment variable.
//   /api-d7/node.json?{field}={value}&sort=created&direction=DESC&limit={n}&page={p}
//   /api-d7/node/{nid}.json

function scalarString(mixed $value): string
{
    return is_scalar($value) ? (string) $value : '';
}

/** @var list<array<string, mixed>> $nodes */
$nodes = [];
$fixture = json_decode((string) file_get_contents(scalarString(getenv('FIXTURE'))), true);
if (is_array($fixture) && is_array($fixture['nodes'] ?? null)) {
    foreach ($fixture['nodes'] as $node) {
        if (is_array($node)) {
            /** @var array<string, mixed> $node */
            $nodes[] = $node;
        }
    }
}

// Records the User-Agent of each request in the file that USER_AGENT_LOG names.
$userAgentLog = scalarString(getenv('USER_AGENT_LOG'));
if ('' !== $userAgentLog) {
    file_put_contents($userAgentLog, scalarString($_SERVER['HTTP_USER_AGENT'] ?? '') . "\n", FILE_APPEND);
}

$path = (string) parse_url(scalarString($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
header('Content-Type: application/json');

if (1 === preg_match('#^/api-d7/node/(\d+)\.json$#', $path, $match)) {
    foreach ($nodes as $node) {
        if (scalarString($node['nid'] ?? null) === $match[1]) {
            echo json_encode($node);

            return;
        }
    }

    // The live API answers an unknown nid with 200 and a near-empty object.
    echo json_encode(['comments' => [], 'body' => []]);

    return;
}

if ('/api-d7/node.json' !== $path) {
    http_response_code(404);

    return;
}

$query = $_GET;
$filters = array_diff_key($query, array_flip(['sort', 'direction', 'limit', 'page']));
$matches = array_values(array_filter($nodes, static function (array $node) use ($filters): bool {
    foreach ($filters as $key => $value) {
        $field = $node[$key] ?? null;
        // Reference fields such as field_project filter by their "id".
        $actual = is_array($field) ? ($field['id'] ?? null) : $field;
        if (scalarString($actual) !== scalarString($value)) {
            return false;
        }
    }

    return true;
}));

if ('created' === scalarString($query['sort'] ?? null)) {
    $direction = 'DESC' === strtoupper(scalarString($query['direction'] ?? null)) ? -1 : 1;
    usort($matches, static fn(array $a, array $b): int => $direction * ((int) scalarString($a['created'] ?? null) <=> (int) scalarString($b['created'] ?? null)));
}

// The live API caps a page at 50 nodes. A cap of 2 makes every multi-advisory
// query in the tests walk several pages.
$limit = min(2, max(1, (int) scalarString($query['limit'] ?? 50)));
$page = max(0, (int) scalarString($query['page'] ?? 0));
$response = ['list' => array_slice($matches, $page * $limit, $limit)];
if (($page + 1) * $limit < count($matches)) {
    $response['next'] = 'http://fixture/api-d7/node.json?page=' . ($page + 1);
}

echo json_encode($response);
