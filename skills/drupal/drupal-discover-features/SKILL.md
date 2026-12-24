---
name: drupal-discover-features
description: Reverse-engineer a Drupal project into a business feature catalog (docs/features/INDEX.md).
disable-model-invocation: true
compatibility: Requires PHP 8.3+, Drupal 11.4+, and Drush.
---

Reverse-engineer a Drupal project into a canonical feature catalog at `docs/features/INDEX.md` (or a user-supplied path). Treat the Drupal application as **read-only**.

Requires the `grilling` skill. If it is not available, stop and tell the user to install it (`npx skills add mattpocock/skills@grilling`).

`{skill-dir}` is the folder of this `SKILL.md`. The bundled scripts are in `{skill-dir}/scripts/`.

The booted site is **ground truth**: Drupal itself lists the extensions, entities, fields, routes, permissions, hooks, and plugins. `docs/features/*.md`, in-repo `README`s, and externally supplied context (direct input, MCP) are **claims** to verify against it.

## Steps

1. **Take the inventory**: Bind `{index}`, the catalog path: the path that the user gives, else `docs/features/INDEX.md`. Bind `{state}`, the discovery state file: `.discover-state.json` in the folder of `{index}`. Bind `{temp}` (a temporary folder outside the repository: user option, else `$TMPDIR` or `/tmp` with a unique subfolder, else ask the user), with `{inventory}` at `{temp}/inventory.json`, `{inventory-log}` at `{temp}/inventory.log`, and `{frontier}` at `{temp}/frontier.json`. Bind `{drush}`, the command that runs Drush for this project: an option of the user, else the project wrapper (`ddev drush`, `lando drush`, a script in `composer.json`), else `vendor/bin/drush`, else `drush` on the `PATH`, else ask the user. Run the inventory from the project root, saving stdout to `{inventory}` and stderr to `{inventory-log}`:

   ```bash
   {drush} php:script {skill-dir}/scripts/inventory.php > {inventory} 2> {inventory-log}
   ```

   When Drush runs in a container that cannot read `{skill-dir}`, pipe the script without its `<?php` line: `tail -n +2 {skill-dir}/scripts/inventory.php | {drush} php:script - > {inventory} 2> {inventory-log}`. On a non-zero exit, read the last 20 lines of `{inventory-log}`, report them, and stop: when the site does not boot, tell the user to make a local site from the committed config (for example `{drush} site:install --existing-config`). The site needs no content.

   Then compare the inventory with the catalog, and save the report to `{frontier}`:

   ```bash
   php {skill-dir}/scripts/frontier.php --index={index} --state={state} < {inventory} > {frontier}
   ```

   If `frontier.php` exits `1` (for example, on a malformed or legacy `Domain Glossary` table), stop, report its `stderr` message, and tell the user to fix `{index}`'s `Domain Glossary` or move `{index}` aside to regenerate it cleanly. Run it with `--help` for the fields. Keep `{frontier}` for the next steps, and read the report from a second run of the same command with `--summary`: it prints all fields except `items`. Before you continue, report or ask the user in **ASD-STE100 Simplified Technical English**:

   - When `warnings` is non-empty, list each skipped plugin manager and its error, and tell the user that `{inventory}` omits plugins from those managers.
   - When `config_drift` has a config name, show the names, and ask whether to continue: the catalog then shows the local site, not the committed config. Stop when the user says no, and tell them to import the config (`{drush} config:import`).
   - When `local` has an item that is in `frontier`, show those items, and ask which ones are **plumbing** and which ones to leave out as **local**. Keep the answers for Step 5, and take these items out of the frontier of Step 2.

   **Completion criterion**: both scripts exited `0`; any `warnings` were reported in ASD-STE100 Simplified Technical English; the user confirmed any `config_drift` and answered for each local frontier item after questions in ASD-STE100 Simplified Technical English; and `{inventory}` is the only source for what the site has.

2. **Inspect the frontier**: The frontier is the `frontier` list of `{frontier}`: the items that the catalog does not map and the state file does not exclude. With no catalog, it is every item. Read [LENSES.md](LENSES.md): it splits the frontier into slices, one for each lens and batch. When the harness has sub-agents, give each slice that has frontier items to a parallel sub-agent. Else inspect the slices yourself, one at a time, with the same rules. Verify each claim of `{index}` about a frontier item, and each `dangling` token, against the inventory.

   **Completion criterion**: every frontier item has a record with evidence from the inventory or a file of a named item, and every `dangling` token is either found in ground truth or recorded as **drift**.

3. **Synthesize the domain model**: Translate the records with the [Reference](#reference) rubrics, together with the settled glossary terms, personas, value loops, and `./{feature-slug}.md` links of `INDEX.md`, into:
   - A **Domain Glossary** promoting every **disguised entity** alongside custom entities and core domain nouns, each assigned to an **Owning Feature** (its primary value loop when shared).
   - A **Persona Catalog** across all four actor dimensions.
   - **5–15 value loops**, each with a 1-line **discovery footprint**, plus an explicit list of candidate **plumbing**, **brochureware**, **sediment**, and unresolved **drift** to exclude or verify.

   **Completion criterion**: every item of `{frontier}` (mapped, excluded, or frontier) has one disposition: a glossary term, a persona, a value loop, **plumbing**, **brochureware**, **sediment**, **local**, or **drift**.

4. **Grill the user**: Use the `grilling` skill to validate the draft model before writing the catalog. Ground every question and `➡️` recommendation in the Step 3 synthesis: persona names and boundaries, disguised entities versus brochureware, value loop granularity (merge, split, or drop as plumbing), every borderline **plumbing** item that could carry a value-loop signal (promote or confirm), whether suspected **sediment** is enabled in production (ask the user to verify production state when a config key or settings override can toggle it), and every **drift** or ambiguity where `docs/features/*.md`, `README`s, or external inputs conflict with the code. When you grill a candidate **brochureware** or **sediment** content type (`node.type.*`), give the user a ready-to-run read-only command for production entity counts with the candidate bundle IDs filled in, for example `{prod-drush} sql:query "SELECT type, COUNT(*) FROM node WHERE type IN ({bundle_ids}) GROUP BY type"` (where `{prod-drush}` is the user's production Drush command or alias). When updating an existing catalog, preserve verified terms, personas, value loops, and `./{feature-slug}.md` slugs, and scope the grilling frontier to the frontier items, the `dangling` tokens, and the `stale` exclusions.

   Two items that look like **plumbing** carry security signal. Map them in `{index}`:
   - A custom theme whose preprocessors or frontend JavaScript enforce secret handling, credential masking, or access control: put it in the `Discovery Footprint` of the feature that owns that control.
   - A role (such as `user.role.administrator`) that alone gives access to audit views, credential logs, or security settings: it carries InfoSec or audit signal and is not **plumbing**, so put it in `Personas & Actors`.

   **Completion criterion**: The grilling frontier is empty; every confirmed **sediment** item has production verification or explicit user confirmation; every content type (`node.type.*`) confirmed as **sediment** or **brochureware** has a user-supplied production entity count or the user's confirmation that none is available; and the user has confirmed shared understanding of the glossary, personas, value loops, exclusions, and resolved drift.

5. **Write the catalog**: Write the confirmed catalog to `{index}` using the [Catalog template](#catalog-template) in **ASD-STE100 Simplified Technical English** (treating **Domain Glossary** terms and **Personas** as approved Technical Names), preserving existing `./{feature-slug}.md` links for unchanged value loops. Set `Verified` from `git rev-parse --short HEAD` (or `no-git` outside a Git repository), today's date (`YYYY-MM-DD`), and `config_drift` (`clean` when `config_drift` is empty, else `confirmed-local`). Give every bolded domain noun in `{index}` prose (excluding persona names, feature titles, and template labels) a row in the 4-column `Domain Glossary`. Record only the authoritative domain behavior settled in Step 4, confining Drupal machine names and module identifiers to `System Backing`, `System representation`, and `Discovery Footprint` (while permitting the `Verified` stamp, `System Context` summary, and domain-level references to shared base fields and cross-module service wiring inside optional `Cross-Feature Shared State`, which `frontier.php` does not parse). Write each machine name as its config name (`node.type.api_product`, `user.role.partner`, `group.role.outsider`, `workflows.workflow.editorial`), the ID of an entity type without bundles, extension or project name, or route path, in backticks: `frontier.php` maps the items by these tokens.

   Then write the exclusions to `{state}`: one entry for each confirmed **plumbing**, **brochureware**, **sediment**, and **local** item, with its item key and a one-line reason in ASD-STE100. Remove the `stale` entries. The format is in `frontier.php --help`.

   **Completion criterion**: `{index}` follows [Catalog template](#catalog-template) in **ASD-STE100** domain prose with the `Verified` stamp, every bolded domain noun in the 4-column `Domain Glossary`, machine identifiers confined per Step 5, every value loop linked to `./{feature-slug}.md` with a 1-line `Discovery Footprint`, and all **plumbing**, **brochureware**, **sediment**, **local**, and resolved **drift** items omitted; `{state}` has a one-line ASD-STE100 reason for each excluded item; and a new run of `frontier.php` on `{inventory}` yields empty `frontier`, `dangling`, and `stale` lists.

## Reference

### Disguised entities

A **disguised entity** is a core domain object implemented as a bundle of a generic entity type (a content type `node.type.*`, a taxonomy vocabulary, a paragraph, media, or ECK bundle) instead of a custom entity. Promote a bundle to the Domain Glossary whenever it shows any of:

- **Business logic coupling**: Referenced in the custom code of the inventory: services, hooks (`node_access`, `entity_presave`), event listeners, queue worker plugins, access checkers, or API sync pipelines.
- **Transactional or state-bearing schema**: Carries external IDs, lifecycle/status fields, a `workflow`, tenant/organization references, or relational graphs modeling product state (the `fields` and `target_type` of the bundle).
- **Core product noun**: Represents a domain object (e.g., API Product, Application, Subscription, Organization, Invoice) rather than editorial **brochureware** (marketing pages or articles).

Give each disguised entity its canonical business name for product prose and record its underlying Drupal bundle in `System Backing`. Keep a taxonomy vocabulary that only holds label or status terms (with no custom fields and no reference from custom code other than reads of its values) in the owning feature's `Discovery Footprint` rather than adding a standalone `Domain Glossary` row, unless the vocabulary governs cross-feature behavior such as access control.

### Personas

Derive functional personas from capability clusters across four dimensions, and state boundary disambiguation whenever administrative or domain roles overlap (what each role owns and its authority boundary):

1. **Merged-role personas**: Multiple role configs (`user.role.*` or non-core role entities such as `group.role.*`) that combine in practice to represent one real-world user or administrator.
2. **Context-resolved personas**: Actors whose access depends on tenant, organization, upstream API claims, or account lifecycle state.
3. **Governance & operational personas**: Stakeholders whose requirements shape the system without an interactive login (e.g., InfoSec Auditor, SIEM Engineer, Compliance Officer, Product Analyst, Platform Operator).
4. **External system actors**: Machine-to-machine participants that initiate or consume workflows (Identity Providers, upstream APIs, webhook consumers).

### Value loops

A **value loop** is an epic-level capability (5–15 per project) delivering an end-to-end outcome for one or more personas. Absorb supporting admin forms, queues, notifications, overrides, and feature-scoped telemetry or secret-store wiring into the parent value loop; group site-wide security, compliance, and telemetry controls that carry a value-loop signal into one cross-cutting value loop.

Every value loop must carry at least one signal:

1. **Bespoke business logic**: Custom modules with domain logic, domain entities, plugins, custom access policies, or interactive frontend apps.
2. **External integration**: SSO/IdP claims mapping, upstream API orchestration, webhooks, external data/search pipelines, secret stores, or domain-coupled product telemetry.
3. **Domain workflows & governance**: Multi-step moderation or approval lifecycles, InfoSec/audit telemetry, policy-configured security or compliance controls (CSP, headers, MFA, password or session rules), or scheduled automation.
4. **Composed site-building**: Multiple bundles, views, and configurations combined to deliver a distinct product capability.

Filter out:

- **Plumbing**: Stock CMS/admin machinery (`admin_toolbar`, standard CKEditor profiles, default `pathauto` patterns, baseline login forms, developer utilities) that carries no value-loop signal, whether custom extension or contrib project.
- **Brochureware**: Purely editorial content types and views.
- **Sediment**: Half-implemented workflows, unreferenced config, or dead code paths confirmed with the user during grilling.
- **Local**: Extensions that only an active `config_split` enables (development tools such as `devel` or `stage_file_proxy`): they are not part of the deployed product.

Attach a 1-line **discovery footprint** to each value loop naming every custom extension and backing item (bundle config names, route paths, and config names that a value-loop signal depends on) that implements it, in backticks. A `*` matches many (`acme_api.type.*`, `/api/*`). Sibling features may share a footprint token when multiple value loops depend on the same extension; list each sibling in `Related Features` and keep `Owning Feature` on every `Domain Glossary` term the shared token backs.

### Catalog template

```markdown
# Product Feature Catalog

Verified: `{short-commit}` on `{YYYY-MM-DD}` (`config_drift`: `{clean | confirmed-local}`)

## Product Overview

{1–2 paragraphs summarizing the product's mission, primary audiences, and system boundaries in business language.}

**System Context**: {2–3 lines summarizing the config-sync versus environment override model, secret store, and primary external platforms.}

## Domain Glossary

| Term | Definition | Owning Feature | System Backing |
|:-----|:-----------|:---------------|:---------------|
| **{Canonical Business Term}** | {Domain definition in business language} | [{Feature Title}](./{feature-slug}.md) | `{bundle config name (node.type.api_product), custom entity type, or upstream API object}` |

## Personas & Actors

### Interactive Personas
- **{Persona Name}**: {Business goals and responsibilities.} *(System representation: `{role config names, group roles, or auth claims}`)*

### Governance & Operational Personas
- **{Persona Name}**: {Governance, security, audit, or operational goals.} *(System representation: `{role config names, telemetry channels, or CLI/ops boundaries}`)*

### External System Actors
- **{Actor Name}**: {Integration role and value loop participation.} *(System representation: `{inbound/outbound API, IdP, webhook, or queue identifiers}`)*

## Cross-Feature Shared State

{Optional section: domain-level references to shared base fields and cross-module service wiring across features.}

## High-Value Features

### 1. [{Feature Title}](./{feature-slug}.md)
- **Business Value & Outcome**: {Problem solved and outcome delivered to stakeholders.}
- **Personas Served**: {Comma-separated personas/actors from the catalog.}
- **Core Capabilities**:
  - {End-to-end capability or workflow step in business language}
  - {Business governance, access, or integration outcome in domain language}
- **Related Features**: {Optional: comma-separated relative links, such as [Other Feature](./other-feature-slug.md)}
- **Discovery Footprint**: `{1-line list of custom extensions, bundle config names, route paths, or config names}`
```
