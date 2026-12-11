---
name: drupal-security-triage
description: Triage Drupal security advisories (SA-CORE, SA-CONTRIB, PSA) into a fleet-wide or project-specific report. Use when asked about Drupal security releases on a date, a specific advisory ID, the advisories of a module, or whether a Drupal project is exposed to them.
compatibility: Requires PHP 8.3+, git, and internet access. Project mode can also need Drush.
---

Triage the Drupal.org security advisories that the user names into a report. The **fleet-wide** mode gives one assessment for every site the user maintains, without a target project. The **project mode** also checks one target Drupal project: the installed version, the active modules, and the roles that hold each gate. The output prepares a decision for a human engineer or security reviewer, who signs it off.

`{skill-dir}` is the folder of this `SKILL.md`. The bundled scripts are in `{skill-dir}/scripts/`.

## Steps

### 1. Bind the query

Map the user's request to one selector of the fetcher, `{skill-dir}/scripts/fetch-advisories.php`:

| Request | Arguments |
| --- | --- |
| No time scope, ID, or module ("today's advisories", "anything new?") | `--latest-release`, without asking |
| One day ("yesterday", "last Wednesday", `2026-12-09`) | `--date={date}` |
| A period ("this week", "since December 1") | `--from={date}` and, when the period has an end, `--to={date}` |
| Advisory IDs (`SA-CORE-2026-019`, `PSA-2026-12-08`) | `--id={id}`, repeated or comma-separated, alone |
| Projects (a project machine name; "Drupal core" is `drupal`) | `--module={machine-name}`, plus the date arguments when the user gives a period |

`--latest-release` is the **release window**: the most recent Wednesday (UTC), the regular Drupal security release day, through today. Ask the user for the scope only when it is vague ("recent ones") or names a local time near midnight UTC.

`{date}` is `YYYY-MM-DD` or a relative date that PHP `DateTimeImmutable::modify()` accepts. All days are UTC calendar days; tell the user when the request names a local time zone.

Also bind the **output target**: the chat, unless the user explicitly asks for a file or names a path.

Also bind the **mode**: project mode when the user names a project path or asks about "this site" or "our project" (the project root is the directory of `composer.lock`, often the current directory); else fleet-wide. Bind `--live` only when the user asks for the live database.

**Completion criterion**: one argument set, the mode (with the project root for project mode), and the output target are bound. When a project name is ambiguous, the user has confirmed the machine name.

### 2. Fetch and select the advisories

Fetch the advisories once, and save them to a temporary file outside the repository, `{fetched}`:

```bash
php {skill-dir}/scripts/fetch-advisories.php {arguments} > {fetched}
```

The script prints one JSON object: `query`, `fallback`, `not_found`, and `advisories`. Run it with `--help` for the fields and exit codes. On a usage error, correct the arguments and run again. On a network or API error, retry once, then stop and report the error.

When `fallback` is set, the window had no advisory, and `advisories` holds the advisories from `fallback.from` to `fallback.to` instead.

Then select the advisories to inspect, and save the selection to `{advisories}`, the input of Steps 3 to 7:

```bash
php {skill-dir}/scripts/select-advisories.php {filters} < {fetched} > {advisories}
```

Run it without `{filters}` first. When `selection.fan_out` is `false` (more than 15 advisories, a busy Wednesday release), the deep inspection is too large for one run and for the GitLab rate limits. Pause: show the user the output of `select-advisories.php --summary < {fetched}`, and ask how to filter. Offer only the filters that make the selection smaller (installed in the project only in project mode): Drupal core only (`--category=core,psa`), Critical or higher only (`--min-risk=critical`), installed in the project only (`--installed={project root}`, project mode), or named advisories (Step 1 again, with `--id`). Run it again with the filters that the user gives. Continue with more than 15 advisories only when the user confirms the selection.

The summary is in ASD-STE100 Simplified Technical English. When you add text to it for the user, write that text in ASD-STE100 too.

**Completion criterion**: both scripts exited `0`; the selection has 15 advisories or fewer, or the user confirmed a larger selection after a summary and a question in ASD-STE100 Simplified Technical English; and the `{advisories}` JSON is the only source for the advisory facts in Steps 3 to 7.

### 3. Resolve the upstream fixes

Pipe the advisories to the resolver, which finds the fixing commit or the tag-to-tag compare of each fixed release in Drupal GitLab. Save its output to a temporary file outside the repository, `{resolved}`:

```bash
php {skill-dir}/scripts/resolve-fixes.php < {advisories} > {resolved}
```

It keeps blobless clones in a temporary workspace outside the repository and reuses them, so run it again for a follow-up question instead of cloning by hand. Run it with `--help` for the fields. When one advisory has `status: error`, run `php {skill-dir}/scripts/resolve-fixes.php --id={id} < {advisories}`. Put the advisory result of this run into `{resolved}`, and add its `releases` entries. When it fails again, keep the error as a verification gap.

**Completion criterion**: `{resolved}` has a result with a `status` for every advisory in `advisories`.

### 4. Triage each advisory

When two or more advisories in the selection have `upstream_fix: available`, read [`FAN-OUT.md`](FAN-OUT.md), and give Steps 4 and 5 of these advisories to parallel sub-agents. With a fan-out, each record is a **report section**: one deep-dive section and one executive-summary row of [`REPORT-FORMAT.md`](REPORT-FORMAT.md).

For each advisory, read `description`, `solution`, `risk`, `risk_vector`, `affected_versions`, and its result in `{resolved}` (for a `compare`, also the `releases` entry of the branch), then inspect the fix as [`INSPECTION.md`](INSPECTION.md) tells you. Record:

- **Attack preconditions**: the role, permission, module, or configuration the attack needs.
- **Impact**: the data or control that an attacker can get.
- **Remediation**: the `fixed_releases` tags per branch.
- **Upstream fix**: the `url` of each supported branch, the `primary` branch first, and the end-of-life branches in one short note. For a `dependency_bump`, also the library, its versions, and the `upstream_advisories`.
- **Trust signals**: the confidence level and its basis, the evidence trail, and the verification gaps, as `INSPECTION.md` defines them.

Each `category` has its own path:

- `core` and `contrib` with `upstream_fix: available`: the full record above.
- `contrib` with `unsupported: true` (`upstream_fix: none`): the project is abandoned, so no upstream fix exists. Record the remediation as **no upstream fix** and stop at the advisory text: there is no fixing commit or release to find. Take the role tier from the `A:` value of `risk_vector`, and write that source.
- `upstream_fix: unknown`: the advisory names no fixed release. Record this as a verification gap.
- `psa`: a public service announcement, not a vulnerability in one release. Record what it announces and the date it names. When it announces a release on a date that is in the past, fetch that date (`--date={date}`), and tell the user which advisories it has that are not in this report.

**Completion criterion**: every advisory in `advisories` has a record for its `category` path; every unsupported advisory has **no upstream fix** as its remediation; and every `High` or `Medium` record has an evidence trail of the files, symbols, routes, or config keys that you read.

### 5. Evaluate each advisory

Read [`EVALUATION.md`](EVALUATION.md) and add to each record:

- **Trust boundary**: the gate (route requirement, permission and its `restrict access` flag, or code check) and the role tier.
- **Mitigations**: each with its side effects and residual risk, or `No viable mitigation or hotfix`.
- **Composer patch**: `Safe`, `Caution`, `Unsafe`, or `Not applicable` for each supported branch, with the reason.
- **Verdict**: `Immediate (0–24h)`, `Next Business Day (24–72h)`, `Deferrable (>72h / Next Release Cycle)`, or `Monitor`, with the justification.
- **Assumptions and escalation triggers**: one trigger for each assumption that lowers the verdict.

**Completion criterion**: every record has a verdict; every non-PSA record has a role tier, at least one mitigation or `No viable mitigation or hotfix`, and a Composer patch rating; and every conditional mitigation has an assumption with an escalation trigger.

### 6. Check the project exposure

In fleet-wide mode, skip this step. In project mode, read [`EXPOSURE.md`](EXPOSURE.md), run the exposure check with the gates of Step 5, and change each record for its exposure state:

- **Exposure**: `Not Installed`, `Installed — Not Active`, `Active — Conditionally Mitigated`, or `Active — Directly Exposed`.
- **Exposure evidence**: the installed version, the enabled modules, and the roles that hold each gate permission.
- **Verdict**: the verdict for this project, with the assumptions and escalation triggers of the project.

For report sections, take the gates from their `Gates` lists. Then change the lines of each section and its row in place: write the **Exposure** line and the `Exposure` cell of `REPORT-FORMAT.md` where they hold `EXPOSURE-PENDING`, and change the verdict, the mitigations, the assumptions and escalation triggers, the evidence trail, and the verification gaps as `EXPOSURE.md` tells you. Remove the `Gates` lists.

**Completion criterion**: in fleet-wide mode, the step is skipped. In project mode, the check exited `0`; every non-PSA record has an exposure state and its evidence; every `Active — Conditionally Mitigated` record names the exact roles that hold the gate; no record has `EXPOSURE-PENDING` or a `Gates` list; and the `Verdict`, `Exposure`, `Scope`, and `Mitigation` cells of each row agree with its section.

### 7. Write the report

Read [`REPORT-FORMAT.md`](REPORT-FORMAT.md) and fill its template with the records from Steps 4 to 6. For report sections, sort them, then write the header, the notices, and the summary paragraph. Write the report in ASD-STE100 Simplified Technical English. Keep advisory IDs, machine names, versions, release tags, CVE IDs, and the risk, verdict, role tier, exposure, and Composer patch labels verbatim: they are Technical Names.

Print the report in the chat. When Step 1 bound a file target, write the report to the path the user gave instead, and print the executive summary in the chat.

**Completion criterion**: the report follows `REPORT-FORMAT.md` for its mode, has the approval notice, has one executive-summary row and one deep-dive with a verdict for each advisory in the **Order** of `REPORT-FORMAT.md`, uses ASD-STE100 Simplified Technical English, and is in the chat or, for a file target, at the given path.
