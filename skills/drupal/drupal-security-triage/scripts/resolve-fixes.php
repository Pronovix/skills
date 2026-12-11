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
    Usage: php fetch-advisories.php {selector} | php resolve-fixes.php [--id={advisory-id}] [--checkout]

    Finds the upstream fix of each advisory in the fetch-advisories.php JSON on stdin. It reads
    blobless bare git clones (--filter=blob:none) of git.drupalcode.org in a temporary workspace
    outside the repository, and reuses them on the next run. It needs git and no Composer.

    Options:
      --id={advisory-id}  Resolve only these advisories. Repeat or comma-separate. "releases" then
                          has only the releases of these advisories.
      --checkout          Also add a detached worktree of the primary fixed tag, for source search.

    Output: one JSON object.
      workspace    The directory that holds the clones and worktrees.
      releases     The bundled releases (resolution compare), once each, by the key
                   "{project}@{previous_tag}..{tag}". Advisories that one release fixes share it:
        project, previous_tag, tag
        url              The previous-tag-to-tag compare URL.
        commits          [{sha, title, url, files, files_total}]: every change in the release,
                         without release commits, newest first. files: the paths that the change
                         adds, changes, or deletes (a rename is both paths), without
                         vendored_asset and lockfile paths, at most 20. files_total: the number of
                         all its paths. Use the files to link an opaque title ("fix: #{issue-number}") to
                         the feature that the advisory names.
        changed_files    [{path, kind}] of the release diff (kinds: see branches).
        patch_viability  The patch rating of the release diff (see branches).
      advisories   One result per advisory, in input order:
        id, project      The advisory ID and the project machine name.
        status           resolved | unresolved | skipped | error.
        reason           skipped: psa | no_upstream_fix | no_fixed_release | eol_only. error: the message.
        repository       The project URL on git.drupalcode.org.
        clone, worktree  Local paths. worktree is null without --checkout.
        branches         One per fixed release. Supported branches first, newest first; end-of-life
                         branches (Drupal 7 and older) last, noted only. Each has:
          branch, tag    The release series (the branch name for Drupal core) and the fixed tag.
          previous_tag   The release before the tag: the same series, else the same major version.
          primary        true for the newest supported branch: inspect this one.
          eol            true for an end-of-life branch, which is not resolved.
          resolution     commit (one commit is the fix) | compare (the fix is bundled: read the
                         tag-to-tag diff) | unresolved (no previous tag) | tag_not_found | skipped.
          url            The commit URL, the compare URL, or the tag tree URL.
          compare_url    The previous-tag-to-tag compare URL, or null.
          commits        [{sha, title, url}]: the fix commit. In a compare: the commits that
                         name the advisory, or null when none does (read "releases").
          release_changes  The number of commits in the release, without release commits.
          changed_files  [{path, kind}] of the fix, null in a compare (read "releases").
                         kind: source | test | library_definition | dependency_manifest |
                         lockfile | vendored_asset.
          patch_viability  Null in a compare (read "releases"). Else, whether the fix diff can be
                         a temporary Composer patch:
            rating       safe (no signal) | caution | unsafe | not_applicable (no fix diff,
                         only tests, or only library and dependency files).
            signals      [{signal, path, detail}], sorted by path; test files are excluded.
                         unsafe: update_hook (a hook_update_N() or hook_update_last_removed()
                         in a .install file is added, removed, or changed), database_schema
                         (hook_schema() changes). caution: post_update_hook (added or removed
                         in a .post_update.php file), config_schema, default_config
                         (config/install or config/optional), extension_info (*.info.yml),
                         dependency_update (a library or dependency file next to code),
                         broad_change (more than 10 files or 200 changed lines),
                         bundled_release (a compare: detail is the number of changes in the
                         release; narrow the patch to the fix commits).
          release        A compare: its key in "releases". Else null.
        dependency_bump  null, or the third-party library update that the fix is. For a compare,
                         only the libraries that the advisory names:
          core_commit_url      The fix URL on the primary branch.
          upstream_advisories  GitHub advisory and CVE URLs that the advisory links to, and CVE IDs in
                               its text other than its own "cves".
          libraries            [{name, type (composer|asset), from, to, search}]. search: the
                               PHP namespaces or the library names (extension/library) to grep
                               for to see how the project wires and exposes the library.

    Environment:
      DRUPAL_SECURITY_TRIAGE_WORKSPACE  The workspace directory. Default: {temp dir}/drupal-security-triage-{uid}.
                                        A symbolic link or a directory of another user is refused.
      DRUPAL_SECURITY_TRIAGE_GIT_URL    The git server to clone from, for tests and mirrors. Default:
                                        https://git.drupalcode.org. The output URLs always point to it.

    Exit codes: 0 success (per-advisory errors are in "status"), 1 git missing, 2 usage error.
    TXT;

const GIT_URL = 'https://git.drupalcode.org';
const MACHINE_NAME_REGEX = '/^[a-z0-9_]+$/';
const TAG_REGEX = '/^[A-Za-z0-9][A-Za-z0-9._+-]*$/';
// A fix diff above these sizes, without tests, is a broad change.
const PATCH_BROAD_FILES = 10;
const PATCH_BROAD_LINES = 200;
// The most paths that one change of a release lists.
const COMMIT_FILES_CAP = 20;
const PATCH_UNSAFE_SIGNALS = ['update_hook', 'database_schema'];
const DEPENDENCY_KINDS = ['library_definition', 'dependency_manifest', 'lockfile', 'vendored_asset'];
// Version strings and minified code: the files of a change leave them out.
const UNREAD_KINDS = ['lockfile', 'vendored_asset'];
// Release-process commits that the Drupal core release scripts add.
const RELEASE_COMMIT_REGEX = '/^(Drupal \d+\.\d+(\.\d+)?|Back to dev\.?)$/';
// Library advisories on GitHub and CVE records; other hosts are not trusted.
const UPSTREAM_ADVISORY_REGEX = '#^https://(github\.com/[\w.-]+/[\w.-]+/security/advisories/GHSA-[\w-]+|github\.com/advisories/GHSA-[\w-]+|www\.cve\.org/CVERecord\?id=CVE-\d+-\d+|nvd\.nist\.gov/vuln/detail/CVE-\d+-\d+|cve\.mitre\.org/cgi-bin/cvename\.cgi\?name=CVE-\d+-\d+)$#i';

final class UsageException extends RuntimeException {}

/**
 * @param list<string> $argv
 */
function main(array $argv): int
{
    $ids = [];
    $checkout = false;
    foreach ($argv as $arg) {
        if ('--help' === $arg) {
            echo USAGE, "\n";

            return 0;
        }

        if ('--checkout' === $arg) {
            $checkout = true;
        } elseif (str_starts_with($arg, '--id=')) {
            foreach (explode(',', substr($arg, 5)) as $id) {
                if ('' !== trim($id)) {
                    $ids[] = strtoupper(trim($id));
                }
            }
        } else {
            throw new UsageException('Unknown argument: ' . $arg);
        }
    }

    $input = json_decode((string) stream_get_contents(STDIN), true);
    if (!is_array($input) || !is_array($input['advisories'] ?? null)) {
        throw new UsageException('Pipe the JSON output of fetch-advisories.php to stdin.');
    }

    $workspace = envOr('DRUPAL_SECURITY_TRIAGE_WORKSPACE', sys_get_temp_dir() . '/drupal-security-triage-' . currentUser());
    checkWorkspace($workspace);

    $git = new Git(rtrim(envOr('DRUPAL_SECURITY_TRIAGE_GIT_URL', GIT_URL), '/'), (string) realpath($workspace));
    $cache = new ReleaseCache();
    $results = [];
    foreach ($input['advisories'] as $advisory) {
        if (!is_array($advisory)) {
            throw new UsageException('An advisory in the input is not an object.');
        }

        /** @var array<string, mixed> $advisory */
        if ([] === $ids || in_array(stringField($advisory, 'id'), $ids, true)) {
            $results[] = resolveAdvisory($advisory, $git, $cache, $checkout);
        }
    }

    // Only the releases that a branch refers to: --id and a failed advisory leave out the others.
    $releases = [];
    foreach ($results as $result) {
        foreach (is_array($result['branches']) ? $result['branches'] : [] as $branch) {
            if (is_array($branch) && is_string($branch['release'] ?? null)) {
                $releases[$branch['release']] = $cache->get($branch['release']);
            }
        }
    }

    echo json_encode(['workspace' => $git->workspace, 'releases' => [] === $releases ? new stdClass() : $releases, 'advisories' => $results], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n";

    return 0;
}

/**
 * One result in the output contract. Keep the key order: the tests check it.
 *
 * @param array<string, mixed> $advisory
 *
 * @return array<string, mixed>
 */
function resolveAdvisory(array $advisory, Git $git, ReleaseCache $cache, bool $checkout): array
{
    $id = stringField($advisory, 'id');
    $project = is_array($advisory['project'] ?? null) ? stringField($advisory['project'], 'machine_name') : '';
    $result = [
        'id' => $id,
        'project' => '' === $project ? null : $project,
        'status' => 'skipped',
        'reason' => null,
        'repository' => null,
        'clone' => null,
        'worktree' => null,
        'branches' => [],
        'dependency_bump' => null,
    ];

    $tags = [];
    foreach (is_array($advisory['fixed_releases'] ?? null) ? $advisory['fixed_releases'] : [] as $release) {
        if (is_array($release) && 1 === preg_match(TAG_REGEX, stringField($release, 'tag'))) {
            $tags[] = stringField($release, 'tag');
        }
    }

    $result['reason'] = match (true) {
        'psa' === stringField($advisory, 'category') => 'psa',
        true === ($advisory['unsupported'] ?? false) || 'none' === stringField($advisory, 'upstream_fix') => 'no_upstream_fix',
        [] === $tags || 1 !== preg_match(MACHINE_NAME_REGEX, $project) => 'no_fixed_release',
        default => null,
    };
    if (null !== $result['reason']) {
        return $result;
    }

    $result['repository'] = $git->webUrl($project);

    try {
        $releases = array_map(static fn(string $tag): Release => new Release($tag), array_values(array_unique($tags)));
        usort($releases, static fn(Release $a, Release $b): int => [$a->eol, $b->sortKey] <=> [$b->eol, $a->sortKey]);
        $supported = array_values(array_filter($releases, static fn(Release $release): bool => !$release->eol));
        if ([] === $supported) {
            $result['reason'] = 'eol_only';
            $result['branches'] = array_map(skippedBranch(...), $releases);

            return $result;
        }

        $result['clone'] = $git->ensureClone($project, array_map(static fn(Release $release): string => $release->tag, $supported));
        $branches = [];
        $primaryFix = null;
        foreach ($releases as $index => $release) {
            if ($release->eol) {
                $branches[] = skippedBranch($release);

                continue;
            }

            [$branch, $fix, $changedFiles] = resolveBranch($git, $cache, $project, $id, $release, 0 === $index);
            $branches[] = $branch;
            $primaryFix ??= null === $fix ? null : [$fix, $branch, $changedFiles];
        }

        $result['branches'] = $branches;
        $result['status'] = in_array($branches[0]['resolution'], ['commit', 'compare'], true) ? 'resolved' : 'unresolved';
        $result['reason'] = null;
        if (null !== $primaryFix) {
            $result['dependency_bump'] = dependencyBump($git, $project, $advisory, $primaryFix[0], $primaryFix[1], $primaryFix[2]);
        }

        if ($checkout) {
            $result['worktree'] = $git->worktree($project, $supported[0]->tag);
        }
    } catch (RuntimeException $runtimeException) {
        $result['status'] = 'error';
        $result['reason'] = $runtimeException->getMessage();
    }

    return $result;
}

/**
 * A fixed release tag and the branch it belongs to.
 */
final readonly class Release
{
    /** The release series, for example 11.4.x, 2.1.x, or 8.x-1.x. */
    public string $branch;

    /** The major version line, for example 11, 2, or 8.x-1. */
    public string $line;

    public bool $eol;

    public bool $stable;

    public string $sortKey;

    public function __construct(public string $tag)
    {
        [$version, $preRelease] = explode('-', (string) preg_replace('/^(\d+\.x)-/', '$1~', $tag), 2) + [1 => ''];
        $version = str_replace('~', '-', $version);
        $this->stable = '' === $preRelease;
        // Legacy contrib tags: 7.x-1.5 is on 7.x-1.x, and 8.x-1.5 sorts as 1.5.
        if (1 === preg_match('/^(\d+)\.x-(\d+)\./', $version, $match)) {
            $this->branch = $match[1] . '.x-' . $match[2] . '.x';
            $this->line = $match[1] . '.x-' . $match[2];
            $this->eol = (int) $match[1] <= 7;
            $number = substr($version, strlen($match[1]) + 3);
        } elseif (1 === preg_match('/^(\d+)\.(\d+)\.\d+/', $version, $match)) {
            $this->branch = $match[1] . '.' . $match[2] . '.x';
            $this->line = $match[1];
            $this->eol = false;
            $number = $version;
        } else {
            // Drupal 7 core and older: 7.105 is on 7.x.
            preg_match('/^(\d+)/', $version, $match);
            $this->branch = ($match[1] ?? $version) . '.x';
            $this->line = $match[1] ?? $version;
            $this->eol = isset($match[1]) && (int) $match[1] <= 7;
            $number = $version;
        }

        // A pre-release sorts before its stable release: 1.4-rc1 < 1.4 < 1.5.
        $this->sortKey = versionKey($number) . ($this->stable ? '~' : '-' . $preRelease);
    }
}

/**
 * A string that sorts like the version number: "11.4.14" > "10.6.23" > "6.3.2".
 */
function versionKey(string $version): string
{
    preg_match_all('/\d+/', $version, $matches);

    return implode('.', array_map(static fn(string $part): string => str_pad($part, 6, '0', STR_PAD_LEFT), array_pad(array_slice($matches[0], 0, 3), 3, '0')));
}

/**
 * @return array<string, mixed>
 */
function skippedBranch(Release $release): array
{
    return branchResult($release, false, null, 'skipped', null, null, [], null, [], noPatch());
}

/**
 * One branch in the output contract. Keep the key order: the tests check it.
 * A compare branch refers to its entry in "releases" and copies none of it:
 * its commits are null, or the commits that name the advisory.
 *
 * @param list<array{sha: string, title: string, url: string}>|null $commits
 * @param list<array{path: string, kind: string}>|null $changedFiles
 * @param array{rating: string, signals: list<array{signal: string, path: ?string, detail: ?string}>}|null $patchViability
 *
 * @return array<string, mixed>
 */
function branchResult(Release $release, bool $primary, ?string $previousTag, string $resolution, ?string $url, ?string $compareUrl, ?array $commits, ?int $releaseChanges, ?array $changedFiles, ?array $patchViability, ?string $releaseKey = null): array
{
    return [
        'branch' => $release->branch,
        'tag' => $release->tag,
        'previous_tag' => $previousTag,
        'primary' => $primary,
        'eol' => $release->eol,
        'resolution' => $resolution,
        'url' => $url,
        'compare_url' => $compareUrl,
        'commits' => $commits,
        'release_changes' => $releaseChanges,
        'changed_files' => $changedFiles,
        'patch_viability' => $patchViability,
        'release' => $releaseKey,
    ];
}

/**
 * Finds the fix of one release: the commits that name the advisory, else the
 * only change of the release, else the whole tag-to-tag diff.
 *
 * @return array{array<string, mixed>, array{base: string, head: string}|null, list<array{path: string, kind: string}>} the branch, its fix range, and the changed files of the fix
 */
function resolveBranch(Git $git, ReleaseCache $cache, string $project, string $id, Release $release, bool $primary): array
{
    if (!$git->hasTag($project, $release->tag)) {
        return [branchResult($release, $primary, null, 'tag_not_found', null, null, [], null, [], noPatch()), null, []];
    }

    $previous = $git->previousTag($project, $release);
    $range = null === $previous ? $release->tag : $previous . '..' . $release->tag;
    $changes = array_values(array_filter(
        $git->commits($project, $range, $id),
        static fn(array $commit): bool => 1 !== preg_match(RELEASE_COMMIT_REGEX, $commit['title']),
    ));
    $compareUrl = null === $previous ? null : $git->webUrl($project) . '/-/compare/' . $previous . '...' . $release->tag;

    $named = array_values(array_filter($changes, static fn(array $commit): bool => $commit['names_advisory']));
    if (1 === count($named) || (null !== $previous && 1 === count($changes) && [] === $named)) {
        $fixCommit = $named[0] ?? $changes[0];
        $fix = ['base' => $fixCommit['sha'] . '^', 'head' => $fixCommit['sha']];
        $changedFiles = $git->changedFiles($project, $fix);

        return [branchResult($release, $primary, $previous, 'commit', $fixCommit['url'], $compareUrl, [commitRef($fixCommit)], null === $previous ? null : count($changes), $changedFiles, patchViability($git, $project, $fix, $changedFiles, null)), $fix, $changedFiles];
    }

    if (null === $previous || null === $compareUrl) {
        return [branchResult($release, $primary, null, 'unresolved', $git->webUrl($project) . '/-/tree/' . $release->tag, null, [], null, [], noPatch()), null, []];
    }

    $fix = ['base' => $previous, 'head' => $release->tag];
    $key = $project . '@' . $previous . '..' . $release->tag;
    $entry = $cache->getOrCompute($key, static function () use ($git, $project, $previous, $release, $compareUrl, $changes, $fix): array {
        $changedFiles = $git->changedFiles($project, $fix);

        return [
            'project' => $project,
            'previous_tag' => $previous,
            'tag' => $release->tag,
            'url' => $compareUrl,
            'commits' => array_map(changeRef(...), $changes),
            'changed_files' => $changedFiles,
            'patch_viability' => patchViability($git, $project, $fix, $changedFiles, count($changes)),
        ];
    });
    $commits = [] === $named ? null : array_map(commitRef(...), $named);

    return [branchResult($release, $primary, $previous, 'compare', $compareUrl, $compareUrl, $commits, count($changes), null, null, $key), $fix, $entry['changed_files']];
}

/**
 * The bundled releases of one run, by "{project}@{previous_tag}..{tag}". Each
 * is computed once and shared by every advisory that it fixes.
 */
final class ReleaseCache
{
    /** @var array<string, array{project: string, previous_tag: string, tag: string, url: string, commits: list<array<string, mixed>>, changed_files: list<array{path: string, kind: string}>, patch_viability: array{rating: string, signals: list<array{signal: string, path: ?string, detail: ?string}>}}> */
    private array $entries = [];

    /**
     * @param Closure(): array{project: string, previous_tag: string, tag: string, url: string, commits: list<array<string, mixed>>, changed_files: list<array{path: string, kind: string}>, patch_viability: array{rating: string, signals: list<array{signal: string, path: ?string, detail: ?string}>}} $compute
     *
     * @return array{project: string, previous_tag: string, tag: string, url: string, commits: list<array<string, mixed>>, changed_files: list<array{path: string, kind: string}>, patch_viability: array{rating: string, signals: list<array{signal: string, path: ?string, detail: ?string}>}}
     */
    public function getOrCompute(string $key, Closure $compute): array
    {
        return $this->entries[$key] ??= $compute();
    }

    /**
     * @return array<string, mixed>
     */
    public function get(string $key): array
    {
        return $this->entries[$key] ?? throw new LogicException('No release: ' . $key);
    }
}

/**
 * @return array{rating: string, signals: list<array{signal: string, path: ?string, detail: ?string}>}
 */
function noPatch(): array
{
    return ['rating' => 'not_applicable', 'signals' => []];
}

/**
 * Whether the fix diff can be applied as a temporary Composer patch. The
 * signals are the changes that a patch cannot carry safely: an update hook
 * runs again or never when the site later updates to the release, and
 * default config and schema changes do not reach an installed site.
 *
 * @param array{base: string, head: string} $fix
 * @param list<array{path: string, kind: string}> $changedFiles
 * @param int|null $releaseChanges the number of changes in the release of a compare, null for one commit
 *
 * @return array{rating: string, signals: list<array{signal: string, path: ?string, detail: ?string}>}
 */
function patchViability(Git $git, string $project, array $fix, array $changedFiles, ?int $releaseChanges): array
{
    $signals = [];
    $code = [];
    foreach ($changedFiles as ['path' => $path, 'kind' => $kind]) {
        if ('test' === $kind) {
            continue;
        }

        if (in_array($kind, DEPENDENCY_KINDS, true)) {
            $signals[] = patchSignal('dependency_update', $path);

            continue;
        }

        $code[] = $path;
        array_push($signals, ...codeSignals($git, $project, $fix, $path));
    }

    if ([] === $code) {
        return ['rating' => 'not_applicable', 'signals' => sortSignals($signals)];
    }

    $lines = $git->changedLines($project, $fix, $code);
    if (count($code) > PATCH_BROAD_FILES || $lines > PATCH_BROAD_LINES) {
        $signals[] = patchSignal('broad_change', null, count($code) . ' file(s), ' . $lines . ' changed lines');
    }

    if (null !== $releaseChanges) {
        $signals[] = patchSignal('bundled_release', null, $releaseChanges . ' changes in the release');
    }

    $rating = match (true) {
        [] !== array_intersect(array_column($signals, 'signal'), PATCH_UNSAFE_SIGNALS) => 'unsafe',
        [] !== $signals => 'caution',
        default => 'safe',
    };

    return ['rating' => $rating, 'signals' => sortSignals($signals)];
}

/**
 * The patch signals of one changed code file.
 *
 * @param array{base: string, head: string} $fix
 *
 * @return list<array{signal: string, path: ?string, detail: ?string}>
 */
function codeSignals(Git $git, string $project, array $fix, string $path): array
{
    $name = basename($path);
    if (str_ends_with($name, '.install') || str_ends_with($name, '.post_update.php')) {
        $module = preg_quote(explode('.', $name)[0], '/');
        $before = phpFunctions($git->show($project, $fix['base'], $path));
        $after = phpFunctions($git->show($project, $fix['head'], $path));
        $signals = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $function) {
            if (($before[$function] ?? null) === ($after[$function] ?? null)) {
                continue;
            }

            $signal = match (true) {
                1 === preg_match('/^' . $module . '_update_(\d+|last_removed)$/', $function) => 'update_hook',
                $module . '_schema' === $function => 'database_schema',
                // A post-update hook runs once by name: a body change alone does not run again.
                1 === preg_match('/^' . $module . '_(post_update_\w+|removed_post_updates)$/', $function) && (!isset($before[$function]) || !isset($after[$function]) || str_ends_with($function, '_removed_post_updates')) => 'post_update_hook',
                default => null,
            };
            if (null !== $signal) {
                $signals[] = patchSignal($signal, $path, $function);
            }
        }

        return $signals;
    }

    return match (true) {
        1 === preg_match('#(^|/)config/schema/[^/]+\.yml$#', $path) => [patchSignal('config_schema', $path)],
        1 === preg_match('#(^|/)config/(install|optional)/[^/]+\.yml$#', $path) => [patchSignal('default_config', $path)],
        str_ends_with($name, '.info.yml') => [patchSignal('extension_info', $path)],
        default => [],
    };
}

/**
 * @return array{signal: string, path: ?string, detail: ?string}
 */
function patchSignal(string $signal, ?string $path = null, ?string $detail = null): array
{
    return ['signal' => $signal, 'path' => $path, 'detail' => $detail];
}

/**
 * @param list<array{signal: string, path: ?string, detail: ?string}> $signals
 *
 * @return list<array{signal: string, path: ?string, detail: ?string}>
 */
function sortSignals(array $signals): array
{
    usort($signals, static fn(array $a, array $b): int => [$a['path'] ?? '', $a['signal'], $a['detail'] ?? ''] <=> [$b['path'] ?? '', $b['signal'], $b['detail'] ?? '']);

    return $signals;
}

/**
 * The top-level functions of a PHP file, by name, with their source up to
 * the next function.
 *
 * @return array<string, string>
 */
function phpFunctions(string $php): array
{
    $parts = preg_split('/^function\s+&?\s*(\w+)\s*\(/m', $php, -1, PREG_SPLIT_DELIM_CAPTURE);
    $parts = false === $parts ? [] : $parts;

    $functions = [];
    for ($i = 1; $i + 1 < count($parts); $i += 2) {
        $functions[$parts[$i]] = $parts[$i + 1];
    }

    return $functions;
}

/**
 * @param array{sha: string, title: string, url: string, names_advisory: bool, files: list<string>} $commit
 *
 * @return array{sha: string, title: string, url: string}
 */
function commitRef(array $commit): array
{
    return ['sha' => $commit['sha'], 'title' => $commit['title'], 'url' => $commit['url']];
}

/**
 * One change of a release with its files: they link an opaque commit title
 * ("fix: #{issue-number}") to the feature that the advisory names. Vendored assets
 * and lockfiles are left out; files_total counts every path.
 *
 * @param array{sha: string, title: string, url: string, names_advisory: bool, files: list<string>} $commit
 *
 * @return array{sha: string, title: string, url: string, files: list<string>, files_total: int}
 */
function changeRef(array $commit): array
{
    $files = array_values(array_filter($commit['files'], static fn(string $path): bool => !in_array(fileKind($path), UNREAD_KINDS, true)));

    return [...commitRef($commit), 'files' => array_slice($files, 0, COMMIT_FILES_CAP), 'files_total' => count($commit['files'])];
}

function fileKind(string $path): string
{
    $name = basename($path);

    return match (true) {
        str_contains('/' . $path, '/assets/vendor/') || str_ends_with($name, '.min.js') => 'vendored_asset',
        in_array($name, ['composer.lock', 'yarn.lock', 'package-lock.json'], true) => 'lockfile',
        str_ends_with($name, '.libraries.yml') => 'library_definition',
        in_array($name, ['composer.json', 'package.json'], true) => 'dependency_manifest',
        str_contains('/' . $path, '/tests/') => 'test',
        default => 'source',
    };
}

/**
 * The library updates in the fix, when the fix is a third-party library update:
 * the advisory is a "Third-party libraries" advisory, or one commit is the fix.
 *
 * @param array<string, mixed> $advisory
 * @param array{base: string, head: string} $fix
 * @param array<string, mixed> $branch
 * @param list<array{path: string, kind: string}> $changedFiles the changed files of the fix
 *
 * @return array<string, mixed>|null
 */
function dependencyBump(Git $git, string $project, array $advisory, array $fix, array $branch, array $changedFiles): ?array
{
    $thirdParty = 1 === preg_match('/third.party/i', stringField($advisory, 'vulnerability'));
    if (!$thirdParty && 'commit' !== $branch['resolution']) {
        return null;
    }

    $libraries = [];
    foreach ($changedFiles as ['path' => $path]) {
        if ('composer.lock' === basename($path)) {
            array_push($libraries, ...composerBumps($git->show($project, $fix['base'], $path), $git->show($project, $fix['head'], $path)));
        } elseif (str_ends_with($path, '.libraries.yml')) {
            array_push($libraries, ...assetBumps($path, $git->show($project, $fix['base'], $path), $git->show($project, $fix['head'], $path)));
        }
    }

    // A bundled release can update other libraries too: keep the ones the advisory names.
    if ('compare' === $branch['resolution']) {
        $libraries = array_values(array_filter($libraries, static fn(array $library): bool => namesLibrary($advisory, $library['name'])));
    }

    if ([] === $libraries) {
        return null;
    }

    return [
        'core_commit_url' => $branch['url'],
        'upstream_advisories' => upstreamAdvisories($advisory),
        'libraries' => mergeLibraries($libraries),
    ];
}

/**
 * @return list<array{name: string, type: string, from: string, to: string, search: list<string>}>
 */
function composerBumps(string $before, string $after): array
{
    $old = lockPackages($before);
    $bumps = [];
    foreach (lockPackages($after) as $name => $package) {
        $from = $old[$name]['version'] ?? null;
        if (null === $from || $from === $package['version']) {
            continue;
        }

        $bumps[] = ['name' => $name, 'type' => 'composer', 'from' => $from, 'to' => $package['version'], 'search' => $package['namespaces']];
    }

    return $bumps;
}

/**
 * @return array<string, array{version: string, namespaces: list<string>}>
 */
function lockPackages(string $lock): array
{
    $data = json_decode($lock, true);
    $packages = [];
    foreach (['packages', 'packages-dev'] as $section) {
        $list = is_array($data) && is_array($data[$section] ?? null) ? $data[$section] : [];
        foreach ($list as $package) {
            if (!is_array($package) || '' === stringField($package, 'name')) {
                continue;
            }

            $namespaces = [];
            $autoload = is_array($package['autoload'] ?? null) ? $package['autoload'] : [];
            foreach (['psr-4', 'psr-0'] as $standard) {
                $map = is_array($autoload[$standard] ?? null) ? $autoload[$standard] : [];
                foreach (array_keys($map) as $namespace) {
                    if ('' !== (string) $namespace) {
                        $namespaces[] = (string) $namespace;
                    }
                }
            }

            $packages[stringField($package, 'name')] = ['version' => stringField($package, 'version'), 'namespaces' => $namespaces];
        }
    }

    return $packages;
}

/**
 * Library version changes in a *.libraries.yml file, one per library.
 *
 * @return list<array{name: string, type: string, from: string, to: string, search: list<string>}>
 */
function assetBumps(string $path, string $before, string $after): array
{
    $extension = 'core/core.libraries.yml' === $path ? 'core' : basename($path, '.libraries.yml');
    $old = libraryVersions($before);
    $bumps = [];
    foreach (libraryVersions($after) as $key => $library) {
        $from = $old[$key]['version'] ?? null;
        if (null === $from || $from === $library['version'] || 'VERSION' === $library['version']) {
            continue;
        }

        $remote = (string) preg_replace('#^https?://(www\.)?(github\.com|gitlab\.com)/#', '', $library['remote']);
        $bumps[] = ['name' => '' === $remote ? $extension . '/' . $key : rtrim($remote, '/'), 'type' => 'asset', 'from' => $from, 'to' => $library['version'], 'search' => [$extension . '/' . $key]];
    }

    return $bumps;
}

/**
 * The version and remote of each top-level library in a *.libraries.yml file.
 *
 * @return array<string, array{version: string, remote: string}>
 */
function libraryVersions(string $yaml): array
{
    $libraries = [];
    $key = null;
    foreach (explode("\n", str_replace("\r\n", "\n", $yaml)) as $line) {
        if (1 === preg_match('/^([A-Za-z0-9_.\-]+):\s*$/', $line, $match)) {
            $key = $match[1];
            $libraries[$key] = ['version' => '', 'remote' => ''];
        } elseif (null !== $key && 1 === preg_match('/^  version:\s*[\'"]?([^\'"\s]+)/', $line, $match)) {
            $libraries[$key] = ['version' => $match[1], 'remote' => $libraries[$key]['remote'] ?? ''];
        } elseif (null !== $key && 1 === preg_match('/^  remote:\s*[\'"]?([^\'"\s]+)/', $line, $match)) {
            $libraries[$key] = ['version' => $libraries[$key]['version'] ?? '', 'remote' => $match[1]];
        }
    }

    return $libraries;
}

/**
 * Merges the library entries of one library into one entry.
 *
 * @param list<array{name: string, type: string, from: string, to: string, search: list<string>}> $libraries
 *
 * @return list<array{name: string, type: string, from: string, to: string, search: list<string>}>
 */
function mergeLibraries(array $libraries): array
{
    $merged = [];
    foreach ($libraries as $library) {
        $key = $library['type'] . ':' . $library['name'];
        if (isset($merged[$key])) {
            $merged[$key]['search'] = array_values(array_unique([...$merged[$key]['search'], ...$library['search']]));
        } else {
            $merged[$key] = $library;
        }
    }

    return array_values($merged);
}

/**
 * The advisories of the library: GitHub security advisories and CVE records
 * that the advisory links to, and CVE IDs in its text other than its own.
 *
 * @param array<string, mixed> $advisory
 *
 * @return list<string>
 */
function upstreamAdvisories(array $advisory): array
{
    $urls = [];
    foreach (is_array($advisory['links'] ?? null) ? $advisory['links'] : [] as $link) {
        if (is_string($link) && 1 === preg_match(UPSTREAM_ADVISORY_REGEX, $link)) {
            $urls[] = $link;
        }
    }

    $own = is_array($advisory['cves'] ?? null) ? $advisory['cves'] : [];
    preg_match_all('/\bCVE-\d{4}-\d{4,}\b/', stringField($advisory, 'description') . "\n" . stringField($advisory, 'solution'), $matches);
    foreach (array_unique($matches[0]) as $cve) {
        $mentioned = array_filter($urls, static fn(string $url): bool => str_contains($url, $cve));
        if (!in_array($cve, $own, true) && [] === $mentioned) {
            $urls[] = 'https://www.cve.org/CVERecord?id=' . $cve;
        }
    }

    return array_values(array_unique($urls));
}

/**
 * Whether the advisory text or links name the library, by its vendor or
 * package name without version digits ("ckeditor" for ckeditor/ckeditor5).
 *
 * @param array<string, mixed> $advisory
 */
function namesLibrary(array $advisory, string $library): bool
{
    $links = is_array($advisory['links'] ?? null) ? array_filter($advisory['links'], is_string(...)) : [];
    $text = implode("\n", [stringField($advisory, 'title'), stringField($advisory, 'description'), stringField($advisory, 'solution'), ...$links]);
    foreach (explode('/', $library) as $part) {
        $part = rtrim($part, '0123456789-_.');
        if (strlen($part) >= 3 && 1 === preg_match('/(?<![a-z0-9])' . preg_quote($part, '/') . '/i', $text)) {
            return true;
        }
    }

    return false;
}

/**
 * Blobless bare clones of git.drupalcode.org projects in one workspace.
 */
final readonly class Git
{
    public function __construct(private string $baseUrl, public string $workspace) {}

    public function webUrl(string $project): string
    {
        return 'https://git.drupalcode.org/project/' . $project;
    }

    public function clonePath(string $project): string
    {
        return $this->workspace . '/' . $project . '.git';
    }

    /**
     * Clones the project once, and fetches again only when a tag is missing.
     *
     * @param list<string> $tags
     */
    public function ensureClone(string $project, array $tags): string
    {
        $clone = $this->clonePath($project);
        $this->locked($project, function () use ($project, $tags, $clone): void {
            if (!is_dir($clone)) {
                $this->run(['clone', '--bare', '--filter=blob:none', '--quiet', '--', $this->baseUrl . '/project/' . $project . '.git', $clone], $this->workspace);
            }

            // Parallel sub-agents fetch blobs lazily into the clone. Each fetch would
            // start a background repack, or write the commit graph under one lock file.
            // Set this on every run: a clone of an older version does not have it.
            $this->git($project, ['config', 'gc.auto', '0']);
            $this->git($project, ['config', 'maintenance.auto', 'false']);
            $this->git($project, ['config', 'fetch.writeCommitGraph', 'false']);

            foreach ($tags as $tag) {
                if (!$this->hasTag($project, $tag)) {
                    $this->git($project, ['fetch', '--quiet', '--filter=blob:none', '--force', 'origin', '+refs/tags/*:refs/tags/*']);

                    break;
                }
            }
        });

        return $clone;
    }

    public function hasTag(string $project, string $tag): bool
    {
        return 0 === $this->exec(['-C', $this->clonePath($project), 'rev-parse', '--quiet', '--verify', 'refs/tags/' . $tag . '^{commit}'])['exit'];
    }

    /**
     * The release before $release in its history: the newest earlier stable
     * tag of the same series, else of the same major version line. A
     * pre-release counts only when no stable release exists.
     */
    public function previousTag(string $project, Release $release): ?string
    {
        $candidates = [];
        foreach (explode("\n", $this->git($project, ['tag', '--merged', 'refs/tags/' . $release->tag])) as $tag) {
            if ('' !== $tag && 1 === preg_match(TAG_REGEX, $tag)) {
                $candidate = new Release($tag);
                if ($candidate->line === $release->line && $candidate->sortKey < $release->sortKey) {
                    $candidates[] = $candidate;
                }
            }
        }

        // Best first: same series, stable, then the newest version.
        usort($candidates, static fn(Release $a, Release $b): int => [$b->branch === $release->branch, $b->stable, $b->sortKey] <=> [$a->branch === $release->branch, $a->stable, $a->sortKey]);

        return ($candidates[0] ?? null)?->tag;
    }

    /**
     * Non-merge commits in a range, newest first, with the paths that they
     * change. The paths need no blobs.
     *
     * @return list<array{sha: string, title: string, url: string, names_advisory: bool, files: list<string>}>
     */
    public function commits(string $project, string $range, string $advisoryId): array
    {
        $commits = [];
        // --name-only prints the paths after the format, so each record starts with \x1e.
        foreach (explode("\x1e", $this->git($project, ['log', '--no-merges', '--no-renames', '--name-only', '--format=%x1e%H%x1f%s%x1f%B%x1f', $range, '--'])) as $record) {
            $fields = explode("\x1f", $record);
            if (4 !== count($fields)) {
                continue;
            }

            $commits[] = [
                'sha' => trim($fields[0]),
                'title' => $fields[1],
                'url' => $this->webUrl($project) . '/-/commit/' . trim($fields[0]),
                'names_advisory' => 1 === preg_match('/(?<![\w-])' . preg_quote($advisoryId, '/') . '(?![\w-])/i', $fields[1] . "\n" . $fields[2]),
                'files' => array_values(array_filter(explode("\n", $fields[3]), static fn(string $path): bool => '' !== $path)),
            ];
        }

        return $commits;
    }

    /**
     * @param array{base: string, head: string} $fix
     *
     * @return list<array{path: string, kind: string}>
     */
    public function changedFiles(string $project, array $fix): array
    {
        $files = [];
        foreach (explode("\n", $this->git($project, ['diff', '--name-only', '--no-renames', $fix['base'], $fix['head'], '--'])) as $path) {
            if ('' !== $path) {
                $files[] = ['path' => $path, 'kind' => fileKind($path)];
            }
        }

        return $files;
    }

    /**
     * The number of added and deleted lines in the paths, binary files excluded.
     *
     * @param array{base: string, head: string} $fix
     * @param list<string> $paths
     */
    public function changedLines(string $project, array $fix, array $paths): int
    {
        if ([] === $paths) {
            return 0;
        }

        $lines = 0;
        foreach (explode("\n", $this->git($project, ['diff', '--numstat', '--no-renames', $fix['base'], $fix['head'], '--', ...$paths])) as $row) {
            if (1 === preg_match('/^(\d+)\t(\d+)\t/', $row, $match)) {
                $lines += (int) $match[1] + (int) $match[2];
            }
        }

        return $lines;
    }

    /**
     * A file at a revision, or "" when the file does not exist there.
     */
    public function show(string $project, string $revision, string $path): string
    {
        $result = $this->exec(['-C', $this->clonePath($project), 'show', $revision . ':' . $path]);

        return 0 === $result['exit'] ? $result['stdout'] : '';
    }

    /**
     * A detached worktree of the tag, added once and reused.
     */
    public function worktree(string $project, string $tag): string
    {
        $path = $this->workspace . '/' . $project . '@' . $tag;
        $this->locked($project, function () use ($project, $tag, $path): void {
            if (!is_dir($path)) {
                $this->git($project, ['worktree', 'add', '--quiet', '--detach', $path, 'refs/tags/' . $tag]);
            }
        });

        return $path;
    }

    /**
     * Runs $change under the lock of the project: parallel resolver runs (one
     * for each sub-agent) can clone, fetch, or add a worktree at the same time.
     *
     * @param Closure(): void $change
     */
    private function locked(string $project, Closure $change): void
    {
        $lock = fopen($this->workspace . '/' . $project . '.lock', 'c');
        if (false === $lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the project: ' . $this->clonePath($project));
        }

        try {
            $change();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param list<string> $args
     */
    private function git(string $project, array $args): string
    {
        return $this->run(['-C', $this->clonePath($project), ...$args], $this->workspace);
    }

    /**
     * @param list<string> $args
     */
    private function run(array $args, string $cwd): string
    {
        $result = $this->exec($args, $cwd);
        if (0 !== $result['exit']) {
            throw new RuntimeException('git ' . implode(' ', $args) . ' failed: ' . trim($result['stderr']));
        }

        return $result['stdout'];
    }

    /**
     * @param list<string> $args
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function exec(array $args, ?string $cwd = null): array
    {
        $env = getenv();
        $env['GIT_TERMINAL_PROMPT'] = '0';
        $process = proc_open(['git', ...$args], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd ?? $this->workspace, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot run git.');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }
}

/**
 * Creates the workspace, and refuses one that another user can plant: the
 * resolver runs git in it.
 */
function checkWorkspace(string $workspace): void
{
    if (is_link($workspace)) {
        throw new RuntimeException('The workspace is a symbolic link: ' . $workspace);
    }

    if (!is_dir($workspace) && !@mkdir($workspace, 0o700, true) && !is_dir($workspace)) {
        throw new RuntimeException('Cannot create the workspace: ' . $workspace);
    }

    if (function_exists('posix_geteuid') && fileowner($workspace) !== posix_geteuid()) {
        throw new RuntimeException('Another user owns the workspace: ' . $workspace);
    }
}

function currentUser(): string
{
    $user = function_exists('posix_geteuid') ? (string) posix_geteuid() : envOr('USER', envOr('USERNAME', 'user'));

    return (string) preg_replace('/[^A-Za-z0-9_.-]/', '_', $user);
}

function envOr(string $name, string $default): string
{
    $value = getenv($name);

    return false === $value || '' === $value ? $default : $value;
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
