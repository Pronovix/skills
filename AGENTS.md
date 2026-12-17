This repo publishes agent skills. Authored skills live under `skills/<domain>/`, and a skill can nest inside its parent skill's folder. `.agents/skills/` holds third-party skills pinned by `skills-lock.json`: change them only through the `npx skills` CLI.

## Skills

Read the `writing-for-agents` skill before you write or review `AGENTS.md` or any Markdown file under `skills/`. A review is done when every rule in the skill (and in its `SKILL-MECHANICS.md` when the file is a `SKILL.md`) has been applied to everything except verbatim output, and every rule in `AGENTS.md` `## Skills` has been applied.

- **Human-facing output uses ASD-STE100 Simplified Technical English** unless the skill says otherwise. Human-facing output is every artifact a skill writes for people (specs, reports, catalogs). State STE100 in the step that writes the artifact *and* in that step's completion criterion. Treat the skill's own defined domain terms (for example a Domain Glossary or Personas) as approved Technical Names, and keep code identifiers (machine names, classes, route IDs) verbatim. Text that a skill outputs verbatim (a template's headings, columns, notices, scaffold code) is human-facing output too: write it to this rule, and change it only when the task changes the format. Examples: `skills/drupal/drupal-spec-feature/SKILL.md` Step 4, `skills/drupal/drupal-audit-features/HTML-REPORT.md`.
- **Skill dependencies**: Put this line right after the skill's opening paragraph, with the skill and source changed: ``Requires the `grilling` skill. If it is not available, stop and tell the user to install it (`npx skills add mattpocock/skills@grilling`).``
- **Bundled files**: Refer to a skill's own files by their path from the skill folder, as the Agent Skills spec does: link reference files (`[REPORT-FORMAT.md](REPORT-FORMAT.md)`), and write script commands as `{skill-dir}/scripts/{script}`. Define `{skill-dir}` once, after the skill's opening paragraph, as the folder of its `SKILL.md`. Each harness installs skills in its own folder, so the agent finds the files only through the skill folder.
- **Portable skills**: A skill runs in the user's project, on the user's machine and harness. Resolve each environment-specific value (a Drush or Composer wrapper, a container command, the project root, a temporary folder) from an option first, then by detection, then by asking the user. In examples, write the value as a placeholder such as `{drush}`. This repo's DDEV config, checkout paths, and harness exist to author skills: a skill does not assume them.
- **README catalog**: When you add, rename, or remove a skill, or change its invocation or purpose, update the skill table in `README.md`.

When you orchestrate a review of changes that touch `AGENTS.md` or any Markdown file under `skills/` (including via `code-review`), dispatch the `writing-for-agents` review to a dedicated subagent in parallel with any other review subagents: give it the diff commands and the completion criterion above, keep the Standards subagent's brief to code standards (excluding `writing-for-agents` and `## Skills`), and report its uncapped findings under their own `## Writing for agents` heading.

## Code

Read `CODING_STANDARDS.md` before you add, change, or review a script, a QA configuration, or a file outside `skills/`. A change is ready to commit when every QA tool in it passes for the file types you changed.

## Subagents

Set the model explicitly on every subagent dispatch, picking the lightest tier that can complete the task:

- **Lightest**: lookup and extraction (search files, read logs or docs, summarize, make mechanical edits).
- **Mid-tier**: bounded work against a clear spec (implement, write tests, check code against stated rules).
- **Strongest**: open-ended or adversarial judgement (ambiguous design, cross-system debugging, security audits, any review that touches access, input handling, or secrets).

When a task fits two tiers, use the higher one; when the harness lacks a tier, use the nearest one above. If a result misses the task's stated check, rerun it one tier up; at the strongest tier, report the gap to the user.
