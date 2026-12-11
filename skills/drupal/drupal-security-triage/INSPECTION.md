# Fix inspection

Reference for Step 4 of [`drupal-security-triage`](SKILL.md): how to read the upstream fix of one advisory and grade the record. `{clone}`, `{tag}`, `{previous_tag}`, and `{sha}` come from the `resolve-fixes.php` result and its `releases` entry. `{path}` is a file path from the fix or the advisory text.

Read the code in one of these two ways:

- **Clone**: read with git: `git -C {clone} show {sha}`, `git -C {clone} show {tag}:{path}`, `git -C {clone} grep -n {term} {tag} -- {path}`. The clone is blobless, so each file that you read for the first time downloads once.
- **Worktree**: when your result has a `worktree`, read and search its files. When you read more than 20 files of one tag and your result has no `worktree`, run `php {skill-dir}/scripts/resolve-fixes.php --checkout --id={id} < {input}`, and use the `worktree` path of its result. `{input}` is the advisories file that you have: `{advisories}`, or the group file in a sub-agent.

## Read the fix

Inspect the `primary` branch only. Use the other supported branches only to list their fix URLs.

| `resolution` | Read |
| --- | --- |
| `commit` | `git -C {clone} show --stat {sha}`, then the diff of each `source` and `library_definition` file. |
| `compare` | The fix is bundled with other changes. The `commits` of the branch name the advisory: read their diffs. When `commits` is `null`, find the fix commits in the `commits` of the `release` entry (see [Find the fix commits](#find-the-fix-commits)). Find the same fix on the other branches by its title. When no commit is clearly the fix, read `git -C {clone} diff {previous_tag} {tag} -- {path}` for the files of the feature. |
| `unresolved`, `tag_not_found` | There is no diff. Read the code at `{tag}` that the advisory names, and record the missing diff as a verification gap. |

Skip the diffs of `lockfile` and `vendored_asset` files: they show version strings and minified code, not behaviour.

### Find the fix commits

Pick the commits whose titles match the vulnerability. Some maintainers write opaque titles for security commits (`fix: #{issue-number}`): then match the feature that the advisory names (a submodule, element, handler, form, or route) to the `files` of each commit. Use the source and the test paths: a test that the commit adds often names the feature (`{Feature}Test.php`). When `files_total` is more than the number of `files`, `git -C {clone} show --stat {sha}` lists all the files.

A match gives candidates, not the fix: many commits change the same shared files. Read the diff of each candidate, and keep the commits whose change blocks the attack that the advisory describes.

### Tests and entry points

Read the `test` files of the fix when the diff alone does not show the attack: a test that the fix adds often shows the request, the role, and the payload.

From the diff, trace the changed code to its **entry points**, the places where a request or a user reaches it:

- **Routes**: `*.routing.yml` paths and their `_permission`, `_access`, and `_custom_access` requirements.
- **Permissions**: `*.permissions.yml` machine names, and `restrict access: true`.
- **Config keys**: the settings that turn the code on (`{module}.settings:{key}`, text format and editor settings).
- **Symbols**: the classes, methods, hooks, and form IDs on the path.

## Dependency bumps

When `dependency_bump` is set, the vulnerability is in a third-party library, and the Core change is a version update. Scope the exposure by how the project uses the library:

1. Read each `upstream_advisories` URL for the vulnerable library API or feature, and the versions it affects.
2. For each `libraries` item, search the fixed tag for its `search` terms: PHP namespaces for `composer` libraries, `{extension}/{library}` names for `asset` libraries. These show the modules that attach or call the library.
3. Follow those modules to their entry points (above): the routes, forms, text formats, and permissions that expose the vulnerable feature to a user.

Record the library name and versions, the Core fix URL, and the upstream advisory URLs in the record.

## Confidence

Grade each advisory record with one level, and write the basis in one sentence:

- `High`: you read the fix diff of the primary branch (for a dependency bump, the upstream advisory and the Core wiring) and traced it to its entry points.
- `Medium`: you read code, but a gap stays: the fix is in a `compare` that you could not narrow, the trace stops before an entry point, or the upstream advisory does not name the vulnerable API.
- `Low`: you read only the advisory text, because the result is `skipped`, `unresolved`, or `error`.

## Evidence trail and gaps

The **evidence trail** lists every item that the record rests on: the advisory URL, the fix URL, and each file (`path:line`), symbol, route, permission, and config key that you read. Write only items that you opened.

The **verification gaps** list what you did not examine and how that could change the record: an unread compare commit, an entry point that you did not trace, a contrib module that can also expose the library, an end-of-life branch.
