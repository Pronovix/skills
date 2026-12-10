# Pronovix Skills

Agent skills from Pronovix. The skills follow the [Agent Skills](https://agentskills.io) format and work with agents that support it, for example Claude Code, Codex, and pi.

## Skills

### Drupal

| Skill | Invocation | Use it to |
| --- | --- | --- |
| [`drupal-discover-features`](skills/drupal/drupal-discover-features/SKILL.md) | User | Make a business feature catalog of a Drupal project (`docs/features/INDEX.md`). |
| [`drupal-spec-feature`](skills/drupal/drupal-spec-feature/SKILL.md) | User | Make a specification for one feature (`docs/features/<feature-slug>.md`). |
| [`drupal-audit-features`](skills/drupal/drupal-audit-features/SKILL.md) | User | Audit the code against the catalog and specs. Get an HTML report, then fix the findings. |
| [`drupal-review-module`](skills/drupal/drupal-review-module/SKILL.md) | Model | Review a contrib module in an isolated workspace before you adopt or fork it. |
| [`drupal-oop-hooks`](skills/drupal/drupal-oop-hooks/SKILL.md) | Model | Convert procedural hooks to `#[Hook]` classes, or review a conversion. |
| [`drupal-cacheability`](skills/drupal/drupal-cacheability/SKILL.md) | Model | Apply cacheability rules to domain models, access checkers, render arrays, and responses. |

**User** skills start only when you type their name. **Model** skills can also start automatically when the agent finds that the task matches.

The three `*-features` skills work as a set: discover, then specify, then audit. They need the [`grilling`](https://github.com/mattpocock/skills) skill.

## Install

Use the [`skills`](https://github.com/vercel-labs/skills) CLI:

```bash
npx skills add Pronovix/skills@drupal-spec-feature
npx skills add mattpocock/skills@grilling
```

`drupal-review-module` needs `php`, `composer`, `git`, and `curl`.

## Contribute

Read [`AGENTS.md`](AGENTS.md) for the authoring rules. Human-facing output from a skill uses [ASD-STE100 Simplified Technical English](https://www.asd-ste100.org/) unless the skill says otherwise.
