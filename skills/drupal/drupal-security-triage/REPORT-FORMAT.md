# Triage report format

Reference for Step 7 of [`drupal-security-triage`](SKILL.md). The format is locked: keep every heading, table column, and notice in this order, and fill each `{placeholder}`. Write `Not known` for each value that you do not know.

## Rules

The report has two parts. These part names are Technical Names in the report: the **executive summary** (one table row for each advisory) and the **deep-dives** (one section for each advisory).

- **Mode**: in fleet-wide mode, omit the **Target** lines, the `Exposure` column, and the **Exposure** lines. In project mode, write the `Mode` line as `Project ({target.name or the project directory name})`, and fill them from the exposure check.
- **Target**: write `target.config_source` `config_sync` as `config sync ({target.config_dir})`, and `drush` as `Drush, live database ({target.drush_reason})`. Write `target.registration` with its config value.
- **Exposure**: keep the exposure `label` of [`EXPOSURE.md`](EXPOSURE.md) verbatim. Write each role as {label} (`{id}`), and add "admin role" for `via: is_admin`. For a PSA, write `Not applicable`.
- **Order**: sort the executive summary rows and the deep-dives by verdict (`Immediate (0–24h)`, `Next Business Day (24–72h)`, `Deferrable (>72h / Next Release Cycle)`, `Monitor`), then by `category` (`core`, then `contrib`, then `psa`), then by `risk` (`Highly critical`, `Critical`, `Moderately critical`, `Less critical`, `Not critical`), then by `id`.
- **Query**: write the `query.type` and its values, for example `id SA-CORE-2026-013, PSA-2026-11-16` or `module drupal`.
- **Window**: write the `Window` line from `query.from` and `query.to`. When they are `null` (`query.type` `id`, or `module` without dates), omit the line. For `query.type` `latest_release`, add `latest release window`, so that the reader can see the default and ask for a different window.
- **Fallback**: when `fallback` is set, add the fallback notice. For `fallback.reason` `previous_release`, use `the previous release window`; for `latest_publication_day`, use `the most recent advisory publication day`.
- **Not found**: when `not_found` has items, add the not-found notice.
- **Selection**: when `selection.filters` has items, add the selection notice. Write each filter as the user can read it: `Drupal core and PSA only`, `Critical or higher, and PSAs`, `installed in the project, and PSAs`. Count the `Advisories` line from the selection.
- **Zero advisories**: when `advisories` is empty, keep the header, the approval notice, and the other notices, and replace the executive summary table and the deep-dives with `No advisories.`
- **Unsupported**: for an advisory with `unsupported: true`, write `No upstream fix` in the executive summary `Fixed in` cell and in the deep-dive **Remediation** and **Upstream fix** lines. Add the removal to the **Remediation** line: `No upstream fix; uninstall and remove {package}`.
- **Confidence**: write the level that [`INSPECTION.md`](INSPECTION.md) sets: `High`, `Medium`, or `Low`.
- **Evaluation**: keep the verdict, role tier, and Composer patch labels of [`EVALUATION.md`](EVALUATION.md) verbatim.
- **Scope cell**: the role tier and the configuration that the attack needs (`Content Editor; full_html format`, `Anonymous; all sites`).
- **Mitigation cell**: the mitigation type with the least residual risk and that risk (`Permission, Full block`), or `None` for `No viable mitigation or hotfix`.
- **Fix cell**: a link to the upstream fix of the `primary` branch, labelled `commit` or `release diff`, or `Not known`.
- **Mitigations**: write one sub-item for each mitigation, or one sub-item `No viable mitigation or hotfix`.
- **Upstream fix**: write one line for each supported branch, the `primary` branch first. Label a `compare` URL `release diff`, because the fix is bundled with other changes. For end-of-life branches, write one short note without a URL. For a skipped, unresolved, or failed result, write `Not known` and add the reason to the verification gaps.
- **Dependency bump**: add the **Library** line only when the resolver sets `dependency_bump`.
- **PSA**: for a `psa` advisory, write `Not applicable` in the `Confidence`, `Exposure`, `Project`, `Risk`, `Scope`, `Mitigation`, `Fixed in`, and `Fix` cells, `Public service announcement` in the `Vulnerability` cell, and use the PSA deep-dive.

## Template

````markdown
# Drupal security triage: {query description}

**Mode**: Fleet-wide (no target project)
**Target**: `{target.project}`; lockfile `{target.lockfile}` (content-hash `{target.lock_content_hash}`)
**Target configuration**: {config source}; Drupal core {target.core_version}; install profile `{target.profile}`; account registration `{target.registration}`
**Query**: {query.type} {query values}
**Window**: {query.from} to {query.to} (UTC){, latest release window}
**Generated**: {YYYY-MM-DD HH:MM} UTC
**Advisories**: {count} ({core count} SA-CORE, {contrib count} SA-CONTRIB, {psa count} PSA)

> **An engineer must approve this report.** An agent made this report from the Drupal.org advisory text and the upstream fix code. The verdicts, mitigations, and patch ratings are not security decisions. An engineer must examine each verdict and its assumptions. Do this before your team delays an update or changes a site.

> **Fallback**: There are no advisories for {query.from} to {query.to}. This report shows {fallback reason text}: {fallback.from} to {fallback.to}.

> **Not found**: Drupal.org has no advisory or project for: {not_found}.

> **Selection**: This report shows {selection.selected} of {selection.total} advisories. Filters: {filters}. To see the other advisories, ask for a new report.

## Executive summary

| Verdict | Confidence | Exposure | Advisory | Project | Risk | Vulnerability | Scope | Mitigation | Fixed in | Fix |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| {verdict} | {confidence} | {exposure label} | [{id}]({url}) | `{project.machine_name}` | {risk} | {vulnerability} | {scope cell} | {mitigation cell} | {fixed_releases tags} | {fix cell} |

{Two to four sentences: the advisories that need action first, and the reasons.}

## Deep-dives

### [{id}]({url}): {project.title}

- **Verdict**: {verdict}. {justification}
- **Exposure**: {exposure label}. {for Not Installed: "`{package}` is not in `composer.lock`.", else:} Installed: `{package}` {installed_version}, {affected or not affected or "Not known"} by `{affected_versions}`. Enabled: {each module or theme with enabled or not enabled, or "Drupal core"}. Roles: {for each gate permission: "`{permission}`: {roles}"}, or "No permission gate"
- **Risk**: {risk} (`{risk_vector}`)
- **Vulnerability**: {vulnerability}; {cves}
- **Affected versions**: `{affected_versions}`
- **Attack preconditions**: {the role, permission, module, or configuration the attack needs}
- **Impact**: {the data or control that an attacker can get}
- **Remediation**: {one line for each branch: "Update {branch} to {tag}"}
- **Upstream fix**: {one line for each supported branch: "{branch}: [commit {short sha}]({url})" or "{branch}: [release diff {previous_tag}...{tag}]({url})"}; {end-of-life note}
- **Library**: {library name} {from} to {to}; upstream advisories: {upstream_advisories}

#### Trust boundary and mitigations

- **Access gate**: {route requirement, permission with its `restrict access` flag, or code check}; role tier: {role tier}
- **Conditional mitigation**: {the gate, when the role tier is Content Editor or higher, else "None"}
- **Mitigations**:
  - {type}: {action with the exact route pattern, permission, config key, or hook}. Side effects: {side effects}. Residual risk: {Full block | Partial: open entry points}
- **Composer patch**: {one line for each supported branch: "{branch}: {Safe | Caution | Unsafe | Not applicable}. {reason}; {patch URL}"}

#### Trust signals

- **Confidence**: {confidence}. Basis: {evidence basis}
- **Evidence trail**: {advisory URL; fix URL; inspected files, symbols, routes, permissions, config keys}
- **Assumptions and escalation triggers**: {each assumption; the condition that makes the verdict higher, and the higher verdict}
- **Verification gaps**: {what the agent did not examine}

### [{id}]({url}): PSA

- **Verdict**: Monitor. {justification}
- **Exposure**: Not applicable. {what the project shows for the announcement, for example its Drupal core version}
- **Announcement**: {what the PSA announces}
- **Dates**: {the release window or deadline that the PSA names}
- **Action**: {what to prepare}
````
