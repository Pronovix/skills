# Security evaluation

Reference for Step 5 of [`drupal-security-triage`](SKILL.md): how to turn the inspected fix of one advisory into a role tier, mitigations, a Composer-patch rating, and an urgency verdict. Use the entry points that [`INSPECTION.md`](INSPECTION.md) traced; every claim here rests on code that you read or is an assumption that you write down.

## Trust boundary

Find the **gate**: the access check that an attacker must pass to reach the vulnerable code. Read it at the fixed tag, on the path from each entry point:

- **Routes**: the `requirements` of the route in `*.routing.yml`, and route subscribers (`alterRoutes()`) that change them. `_access: 'TRUE'` is open; a route without an access requirement is denied. `_user_is_logged_in: 'TRUE'` needs a login; `_permission` names permissions (`,` is AND, `+` is OR); `_role` names roles; `_entity_access`, `_entity_create_access`, `_custom_access`, and `_access_*` checks name a class or method to read. `_csrf_token` and `methods` do not gate a role, but they limit the requests that reach the code.
- **Permissions**: the entry in `*.permissions.yml`, its `restrict access: true` flag, and dynamic permissions from `permission_callbacks` (per bundle or per text format).
- **Code checks**: `hasPermission()`, `access()`, `checkAccess()`, `AccessResult::*`, and `#access` in the controller, form, or entity access handler on the path.

A vulnerability that needs no gate (a library flaw in every page, a cron or queue path, a contrib module without access checks) has the tier `Anonymous`.

Classify the gate into the lowest **role tier** that typically passes it on a production site:

| Role tier | Typical gate |
| --- | --- |
| `Anonymous` | No check, `_access: 'TRUE'`, or a permission that sites give to the anonymous role (`access content`, `access comments`, `use text format {format}` for `restricted_html`). |
| `Public Authenticated` | `_user_is_logged_in`, or a permission that sites give to the authenticated role (`post comments`, `access user profiles`, `use text format basic_html`). |
| `Content Editor` | Content work: `create {bundle} content`, `edit any {bundle} content`, `view any unpublished content`, `access contextual links`, `use text format full_html`, `access media overview`. |
| `Site Builder` | Structure and module settings: `administer views`, `administer blocks`, `administer {entity} fields`, `administer menu`, `administer {module}`. |
| `Administrator` | `restrict access: true`, or `administer permissions`, `administer users`, `administer site configuration`, `administer modules`. |

When the code and the table do not agree (for example a `restrict access: true` permission on a content form), the code wins: write the gate as you read it, and the tier as your judgement with the reason. Cross-check the tier with the `A:` (authentication) value of `risk_vector`; when they differ, write both and add the difference to the verification gaps.

### Conditional mitigation

In fleet-wide mode you cannot see the roles of a site (project mode checks them in Step 6). When the tier is `Content Editor` or higher, record the gate as a **conditional mitigation**: the exposure is low only while trusted internal users hold the gate. Pair it with:

- **Assumption**: who holds the permission ("Only trusted staff hold `use text format full_html`").
- **Escalation trigger**: the exact condition that makes the verdict higher, and the higher verdict ("When a site gives `use text format full_html` to the authenticated role, or registration is open and new users get a role with it: `Immediate (0–24h)`").

Write an assumption and an escalation trigger for every other condition that lowers the verdict too: an optional submodule, a non-default setting, a text format, a contrib integration.

## Mitigations

A **mitigation** is an action that a team can take on a site before it updates. Write zero or more of these types, each with the exact names that you read in the code:

| Type | Action |
| --- | --- |
| Permission | Revoke the gate permission by machine name: `drush role:perm:remove {role} '{permission}'`. |
| Config | Turn off the vulnerable feature with its config key: `drush config:set {config_name} {key} {value}`, or disable a text format or plugin. |
| Uninstall | `drush pm:uninstall {module}` for an optional submodule or a module that the site does not need. |
| WAF | Block the route path at the edge. Convert the `*.routing.yml` path to a pattern: `{parameter}` becomes `[^/]+`; allow an optional base path, `/index.php` prefix, and path-prefix language segment (`(/[^/]+)?`, or the site's language prefixes); match case-insensitively on the decoded path. Name the HTTP methods to block when only `POST` reaches the flaw, and note that AJAX requests (`_wrapper_format`) and path aliases reach the same route. |
| Code | A hook or service concept: a `RouteSubscriber` that tightens the route requirements, `hook_entity_access()`, `hook_form_alter()` that removes the vulnerable element, or a `hook_requirements()` check. |
| Library | For a `composer` dependency bump, `composer update {package} --with-dependencies` when the constraints allow the fixed version. `drupal/core-recommended` pins the versions, so a site that requires it must update `drupal/core-recommended`, or replace it with `drupal/core` and its own constraints. An `asset` library in `core/assets/vendor` ships only in `drupal/core`: there is no package to update. |

For each mitigation, write:

- **Side effects**: what stops working for which users (an editor workflow, a public form, an API client).
- **Residual risk**: `Full block` when the mitigation closes every entry point that you traced, else `Partial` with the entry points that stay open. A WAF rule is `Partial` when other routes, JSON:API, REST, GraphQL, or path aliases reach the same code.

When no action blocks or reduces the attack without the fix (the flaw is in a path that every page uses, or the only gate is anonymous and needed), write exactly `No viable mitigation or hotfix`. Write it also when an unsupported module has no mitigation except removal, and give the removal as the remediation.

## Composer patch

Rate whether the team can apply the upstream fix as a temporary patch (cweagans/composer-patches) until it updates. Read `patch_viability` of each supported branch in the resolver result. For a `compare`, read it in the `releases` entry that the `release` key of the branch names. Its `signals` are the changes that a patch cannot carry, and `--help` defines them. Confirm them in the diff, then map the rating. For a `compare` that you narrowed to fix commits, the signals describe the full release: rate the fix commits from their own diff (`git -C {clone} show --stat {sha}`) instead.

| `rating` | Rating | What to write |
| --- | --- | --- |
| `safe` | `Safe` | The patch URL. When the diff changes `*.routing.yml`, `*.services.yml`, `*.permissions.yml`, or hook classes, add `drush cache:rebuild` after the patch. |
| `caution` | `Caution` | The action for each signal: run `drush updatedb` for a `post_update_hook`; re-import or set the config for `default_config` and `config_schema`; review `extension_info` dependencies; narrow a `bundled_release` to the fix commits; review a `broad_change` and test the workflow. |
| `unsafe` | `Unsafe` | The signal and its function. The site runs the update hook from the patch, then the release has the hook again or a different one: the database and `hook_update_N()` numbers get out of step. |
| `not_applicable` | `Not applicable` | The reason: no fix diff (unsupported, unresolved, PSA, end-of-life), or a library update (see the Library mitigation). |

Also rate `Unsafe` when the diff calls code that other commits of the release add (the script does not check this), and `Caution` when the diff changes a Twig template that sites often override: the patch does not reach the override.

For `Safe` and `Caution`, write the patch URL of each supported branch: the commit URL with `.diff` added. For a `compare`, give the URL of each fix commit, not the release diff. Tell the team to save the patch file in the project and to point composer-patches to that file: a remote URL can change after the review. Tell the team to remove the patch when it updates to the fixed release. Drupal core diffs have the `core/` path prefix of the monorepo; composer-patches applies them to `drupal/core` with `-p2`.

## Urgency

Give each advisory one **verdict**, for a human to sign off. Read the `risk_vector` values: `A` (authentication: `None`, `User`, `Admin`), `TD` (target distribution: `All`, `Default`, `Uncommon`, `None`), `E` (exploit: `Exploit`, `Proof`, `Theoretical`), and `AC` (access complexity). Take the first row that matches; the last row catches every other case:

| Verdict | When |
| --- | --- |
| `Monitor` | A `psa`, or an advisory whose fixed releases are all end-of-life. |
| `Immediate (0–24h)` | Role tier `Anonymous` or `Public Authenticated`, `TD:All` or `TD:Default`, and `Critical` or `Highly critical` risk or `E:Exploit`. Also an unsupported module with the same exposure. |
| `Deferrable (>72h / Next Release Cycle)` | Role tier `Site Builder` or `Administrator`; or `TD:Uncommon` or `TD:None`; or `Less critical` or `Not critical` risk. |
| `Next Business Day (24–72h)` | Every other advisory. |

Then adjust the verdict, and write each adjustment as an assumption with an escalation trigger:

- A `Full block` mitigation with acceptable side effects can lower `Immediate (0–24h)` to `Next Business Day (24–72h)`, on the assumption that the team applies it.
- A `Content Editor` tier with `Moderately critical` or lower risk can lower `Next Business Day (24–72h)` to `Deferrable (>72h / Next Release Cycle)`, on the conditional mitigation.
- A record with `Low` confidence stays at `Next Business Day (24–72h)` or higher, because no code supports the lower verdict.

Write the justification in one or two sentences: the tier, the configuration scope, the risk, and the mitigation that the verdict depends on.
