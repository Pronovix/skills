# Project exposure

Reference for Step 6 of [`drupal-security-triage`](SKILL.md), in **project mode** only: how to check the exposure of the target project to each advisory, and how the exposure changes the record of Step 5. The fleet-wide record assumes a typical site; this step replaces the assumptions with the facts of one project.

## Run the check

Pass the gates of Step 5 to the exposure check, one option for each fact:

- `--permission={id}={permission}` for each permission in the gate: the `_permission` route requirement (each permission of an AND or an OR), and the permission of a `hasPermission()` code check. For a dynamic permission, give the name for each vulnerable instance (`use text format full_html`, `create article content`). For a flaw in a text editor or filter, read `editor.editor.*.yml` and `filter.format.*.yml` in config sync, and give `use text format {format}` for each format that uses the editor or filter.
- `--module={id}={names}` when the vulnerable code is in a submodule or an optional module of the project (`{project}_ui`), or in a Drupal core module (`ckeditor5`). Without it, the check uses the project machine name, and Drupal core counts as active.

```bash
php {skill-dir}/scripts/check-exposure.php --project={path} {gates} < {advisories}
```

The check reads `composer.lock` and the exported config sync YAML. It runs Drush only when the project has no config sync directory, or with `--live`. Drush boots the project, so it runs the project code and connects to its database: before the first Drush run, tell the user, and ask for the command that runs Drush for this project. When the project runs Drush through a wrapper or container command, set it in `DRUPAL_SECURITY_TRIAGE_DRUSH="{command} drush"`. Add `--live` only when the user asks for the live site or says that config sync is out of date. Run it with `--help` for the fields and exit codes. When it exits `1`, give the user the error: they export the config (`drush config:export`), give `--config-dir`, or give the Drush command.

A gate without a permission (`_role`, `_entity_access`, `_custom_access`, an `#access` callback) has no role data for the check, so the check reports an active advisory as `Active — Directly Exposed`. Read the gate in the project, change the state only when the code proves it, and add the gate to the verification gaps.

## Apply the state

Keep the `label` verbatim in the report. Change the Step 5 record for each state:

| `state` | Verdict | Record |
| --- | --- | --- |
| `not_installed` | `Monitor` | The project has no `package`. Escalation trigger: the project adds the package before it updates to a fixed release. |
| `installed_not_active` | `Deferrable (>72h / Next Release Cycle)` | The code is in the codebase, but no module in `modules` is enabled. Add `Uninstall` or `composer remove {package}` as a `Full block` mitigation. Escalation trigger: a module in `modules` is enabled; then the fleet-wide verdict applies. |
| `active_conditionally_mitigated` | The urgency table again, with the role tier of the lowest role in `permissions` and the conditional mitigation | Replace the fleet-wide assumption with the exact roles in `permissions`: "Only the roles `editor` and `administrator` hold `use text format full_html`". Ask the engineer who signs off the report to confirm that every user with these roles is trusted staff. Escalation trigger: a role with the permission is given to untrusted users, or `registration` is `visitors` and new users get one of these roles. |
| `active_directly_exposed` | The urgency table again, without the conditional mitigation | When `anonymous` holds the gate, the role tier is `Anonymous`; when `authenticated` holds it, the tier is `Public Authenticated`, and `registration` `visitors` lets every visitor get it. Remove the lowering adjustment of the conditional mitigation. |

Then apply these rules to every state:

- When a permission has no role in `roles`, make sure that you wrote the machine name correctly (from `*.permissions.yml` or the permission callback): the check cannot tell a wrong name from a permission that no role holds.
- When `version_affected` is `false`, the project already has a fixed release: the verdict is `Monitor`, and the record names the `installed_version`. When it is `null`, compare `installed_version` with `affected_versions` yourself, and add the result to the evidence trail.
- A role with `via: is_admin` holds every permission. It is not a reason for a higher verdict.
- `target.config_source` `config_sync` shows the exported configuration, not the live site. Add to the verification gaps: "Config sync can differ from the live database."
- The evidence trail names `target.lockfile`, the config sync files (`core.extension.yml`, `user.role.{id}.yml`) or the Drush commands, the `installed_version`, the enabled `modules`, and the matching roles.

A `psa` advisory has no state (`reason: psa`). Check the project for what the PSA announces, for example the `core_version` for an end-of-life announcement. When the PSA announces a release on a date in the past, compare `core_version` with the fixed releases of the advisories of that date (see the `psa` path of Step 4).
