# Pronovix Skills

Agent skills from Pronovix. The skills follow the [Agent Skills](https://agentskills.io) format and work with agents that support it, for example Claude Code, Codex, and pi.

## Skills

### Drupal

| Skill | Invocation | Use it to |
| --- | --- | --- |
| [`drupal-discover-features`](skills/drupal/drupal-discover-features/SKILL.md) | User | Make a business feature catalog of a Drupal project (`docs/features/INDEX.md`). Reads the site through Drush, so it needs a site that boots. On a later run, it asks only about items that are not in the catalog, and about catalog drift. |
| [`drupal-spec-feature`](skills/drupal/drupal-spec-feature/SKILL.md) | User | Make a specification for one feature (`docs/features/{feature-slug}.md`). Reads the feature catalog and the booted site through Drush, so it needs `drupal-discover-features` first and a site that boots. |
| [`drupal-audit-features`](skills/drupal/drupal-audit-features/SKILL.md) | User | Audit the code against the catalog and specs. Get an HTML report, then fix the findings. |
| [`drupal-review-module`](skills/drupal/drupal-review-module/SKILL.md) | Model | Review a contrib module in an isolated workspace before you adopt or fork it. |
| [`drupal-oop-hooks`](skills/drupal/drupal-oop-hooks/SKILL.md) | Model | Convert procedural hooks to `#[Hook]` classes, or review a conversion. |
| [`drupal-security-triage`](skills/drupal/drupal-security-triage/SKILL.md) | Model | Triage Drupal security advisories (SA-CORE, SA-CONTRIB, PSA) for a date, advisory IDs, or modules into a report with urgency verdicts, mitigations, and patch ratings for sign-off. Optionally checks the exposure of one project from its `composer.lock` and config sync. Asks for a filter when a release has more than 15 advisories. |
| [`drupal-cacheability`](skills/drupal/drupal-cacheability/SKILL.md) | Model | Apply cacheability rules to domain models, access checkers, render arrays, and responses. |

### Docs

| Skill | Invocation | Use it to |
| --- | --- | --- |
| [`mermaid`](skills/docs/mermaid/SKILL.md) | Model | Author Mermaid diagrams using low-failure syntax and validate every Mermaid block in Markdown and HTML files with headless `mermaid.parse()`. |

**User** skills start only when you type their name. **Model** skills can also start automatically when the agent finds that the task matches.

The three `*-features` skills work as a set: discover, then specify, then audit. They need the [`grilling`](https://github.com/mattpocock/skills) skill, and `drupal-spec-feature` and `drupal-audit-features` also need the [`mermaid`](skills/docs/mermaid/SKILL.md) skill.

## Install

Use the [`skills`](https://github.com/vercel-labs/skills) CLI:

```bash
npx skills add Pronovix/skills@drupal-spec-feature
npx skills add Pronovix/skills@mermaid
npx skills add mattpocock/skills@grilling
```

`drupal-review-module` needs `php`, `composer`, `git`, and `curl`. `drupal-security-triage` needs `php` with `allow_url_fopen` on, and `git`. `drupal-discover-features` and `drupal-spec-feature` need `php` and Drush, and a site that boots. `mermaid` needs Node.js (`^22.22.2 || ^24.15.0 || >=26.0.0`) and `npm` (internet access on first run to populate its isolated cache).

## Contribute

Read [`AGENTS.md`](AGENTS.md) for the authoring rules and [`CODING_STANDARDS.md`](CODING_STANDARDS.md) for the QA tools. Human-facing output from a skill uses [ASD-STE100 Simplified Technical English](https://www.asd-ste100.org/) unless the skill says otherwise.

## License

MIT. See [`LICENSE.md`](LICENSE.md).
