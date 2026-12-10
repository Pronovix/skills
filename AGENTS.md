This repo publishes agent skills. Authored skills live under `skills/<domain>/`, and a skill can nest inside its parent skill's folder. `.agents/skills/` holds third-party skills pinned by `skills-lock.json`: change them only through the `npx skills` CLI.

## Skills

Read the `writing-for-agents` skill before you write or review a skill or `AGENTS.md`. A review is done when every rule in it (and in its `SKILL-MECHANICS.md` when the change is a skill) and every rule below has been applied.

- **Human-facing output uses ASD-STE100 Simplified Technical English** unless the skill says otherwise. Human-facing output is every artifact a skill writes for people (specs, reports, catalogs). State STE100 in the step that writes the artifact *and* in that step's completion criterion. Treat the skill's own defined domain terms (for example a Domain Glossary or Personas) as approved Technical Names, and keep code identifiers (machine names, classes, route IDs) verbatim. Examples: `skills/drupal/drupal-spec-feature/SKILL.md` Step 4, `skills/drupal/drupal-audit-features/HTML-REPORT.md`.
- **Skill dependencies**: Put this line right after the skill's opening paragraph, with the skill and source changed: ``Requires the `grilling` skill. If it is not available, stop and tell the user to install it (`npx skills add mattpocock/skills@grilling`).``
- **Bundled scripts**: Reference them by their installed path, `.agents/skills/<skill>/scripts/<script>`, because installs drop the `skills/<domain>/` prefix.
- **README catalog**: When you add, rename, or remove a skill, or change its invocation or purpose, update the skill table in `README.md`.

## Commits

Use Conventional Commits, scoped to the skill or domain: `feat(drupal-review-module): ...`, `feat(skills/drupal): ...`.
