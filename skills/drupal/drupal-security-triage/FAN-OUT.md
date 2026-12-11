# Fan-out

Reference for Step 4 of [`drupal-security-triage`](SKILL.md): how to give the inspection of each advisory to a parallel sub-agent while you stay inside the Drupal GitLab rate limits for clients without authentication.

## Rate limits

`git.drupalcode.org` limits each IP address without authentication. Its `ratelimit-*` response headers give the current limits (in December 2026: 180 requests per minute for the API, `/api/v4`, and 360 for web pages). Git operations over HTTPS also count. When it blocks a client, it sends HTTP 429 or `403 Forbidden` for some minutes. All sub-agents share your IP address, so these rules keep the total low:

- **One resolver run**: Step 3 makes all the clones before you start a sub-agent. A sub-agent uses the `clone` of its resolver result. You run the resolver again for each group in [Dispatch](#dispatch), and a sub-agent runs it only for the worktree fallback of [`INSPECTION.md`](INSPECTION.md): the clone exists, so a run fetches nothing, or only one tag.
- **Local reads**: a sub-agent reads the fix with `git -C {clone}` (see [`INSPECTION.md`](INSPECTION.md)). Each file that it reads for the first time downloads one blob.
- **Git only**: a sub-agent reads GitLab only through git. The resolver output has every GitLab URL for the report. The Drupal.org pages that the advisory links to are on a different server, and a sub-agent can read them.
- **One sub-agent for each project**: put the advisories of one project into one sub-agent. They share a clone and a fix release. When one project has more than 5 advisories, split them into even groups that share the clone, one sub-agent for each group. Aim for 5 advisories in each group. When the harness has a limit of parallel sub-agents, make no more groups than that limit. For example, 23 advisories with a limit of 4 become 4 groups of 6, 6, 6, and 5.
- **Shared worktree**: when two or more groups have the same project and the same primary fixed tag, and the project is not `drupal`, add `--checkout` to the resolver command of these groups in [Dispatch](#dispatch). The groups then read the files of one worktree locally, and download each blob once. A Drupal core worktree is too large to make before the dispatch.
- **Backoff**: when a git command or a page fails with HTTP 429 or 403, wait 60 seconds and try one more time. When it fails again, stop the git reads and record a verification gap. After a sub-agent reports a 429 or 403, wait 60 seconds before you start the next sub-agent.

## Dispatch

Write the inputs of each project or group to your temporary folder, outside the repository. `{ids}` is the comma-separated advisory IDs of the group. For a group with a shared worktree (see [Rate limits](#rate-limits)), add `--checkout` to the second command:

```bash
php {skill-dir}/scripts/select-advisories.php --id={ids} < {advisories} > {group-advisories}
php {skill-dir}/scripts/resolve-fixes.php --id={ids} < {advisories} > {group-resolved}
```

Use `{advisories}` and `{resolved}` for the merge, Step 6, and the report.

When the `primary` branch of an advisory is a `compare` with `commits: null`, find its candidate fix commits before you start the sub-agent: match the feature to the `files` of each commit, as [`INSPECTION.md`](INSPECTION.md#find-the-fix-commits) tells you. Give each commit that matches as a candidate, up to three for each advisory, or write that none matched. When two or more commits change the same feature or test files, all of them are candidates: only their diffs tell them apart. The sub-agent reads the diffs, and confirms or rejects each candidate.

Start one sub-agent for each project or group of the selection, in parallel, with the strongest model tier: the inspection is a security judgement. Give each one this brief:

- The paths of `{group-advisories}` and `{group-resolved}`, the advisory IDs of its project or group, and the `worktree` path when `{group-resolved}` has one.
- The mode: fleet-wide or project mode.
- The candidate fix commits of each advisory, if you found them. Write that they are not verified: the sub-agent reads the diff of each candidate, rejects a candidate whose change does not block the attack, and searches all the `commits` of the `releases` entry when no candidate is the fix.
- The absolute path of `{skill-dir}`, and the skill files that it uses there: [`SKILL.md`](SKILL.md) (the record fields of Steps 4 and 5), [`INSPECTION.md`](INSPECTION.md), [`EVALUATION.md`](EVALUATION.md), [`REPORT-FORMAT.md`](REPORT-FORMAT.md), and `scripts/resolve-fixes.php`. A sub-agent starts without the skill, so it knows the skill folder only from this brief.
- The rate-limit rules above.
- The task: for each advisory, do Steps 4 and 5 of the skill. Return the record as one deep-dive section and one executive-summary row of `REPORT-FORMAT.md`, filled for the mode. Write them in ASD-STE100 Simplified Technical English, and keep the Technical Names of Step 7 verbatim. Write the evidence trail as `path:line` items.
- In project mode: write `EXPOSURE-PENDING` as the full **Exposure** line and as the `Exposure` cell. Step 6 fills them. After each section, add a `Gates` list for Step 6: one item for each `--permission={id}={permission}` and `--module={id}={names}` option of [`EXPOSURE.md`](EXPOSURE.md#run-the-check) that the advisory needs.
- The output: return only the sections, the rows, and the `Gates` lists.

A PSA and an advisory with `upstream_fix: none` or `unknown` need no code inspection. You write their sections and rows, in the same format. In project mode, write `EXPOSURE-PENDING` as the full **Exposure** line of each of them. For each one that is not a PSA, also write it as the `Exposure` cell, and add a `Gates` list.

## Merge

When every sub-agent is done, collect the sections and rows. Check each section against the completion criteria of Steps 4 and 5, and against `REPORT-FORMAT.md` for the mode: every line is filled, no `{placeholder}` is left, and in project mode the **Exposure** line of each section and the `Exposure` cell of each row that is not a PSA are `EXPOSURE-PENDING`. Also check that the text is in ASD-STE100 Simplified Technical English. When a section misses a field, or a sub-agent failed, do that advisory yourself.

Then compare the fix commits of the sections of each release. Find the fix commit of each section on the `primary` branch. It is in the **Upstream fix** line. For a `compare` that the sub-agent narrowed to fix commits, it is in the **Composer patch** and **Evidence trail** lines. When two sections give the same fix commit, read its diff. When the commit blocks both attacks, keep it in both sections. When it blocks one attack only, correct the other section and its row. When you cannot tell, write the shared commit in the **Verification gaps** of both sections.

**Completion criterion**: every advisory has a deep-dive section and an executive-summary row in the `REPORT-FORMAT.md` format for the mode, in ASD-STE100 Simplified Technical English; in project mode, every section that is not a PSA has a `Gates` list; and every fix commit that two sections share has a verified diff or a verification gap in both sections. Then continue at Step 6 with all the sections and rows as the records.
