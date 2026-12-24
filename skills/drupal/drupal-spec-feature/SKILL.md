---
name: drupal-spec-feature
description: Reverse-engineer a Drupal feature from a booted site and catalog into a canonical specification (docs/features/{feature-slug}.md).
disable-model-invocation: true
compatibility: Requires PHP 8.3+, Drupal 11.4+, and Drush.
---

Reverse-engineer a single Drupal capability into a canonical feature specification at `docs/features/{feature-slug}.md` (or a user-supplied path). Treat the Drupal application as **read-only**.

Requires the `grilling` skill. If it is not available, stop and tell the user to install it (`npx skills add mattpocock/skills@grilling`).

Requires the `mermaid` skill. If it is not available, stop and tell the user to install it (`npx skills add Pronovix/skills@mermaid`).

`{skill-dir}` is the folder of this `SKILL.md`. The bundled scripts are in `{skill-dir}/scripts/`.

The booted site is **ground truth**: Drupal lists the extensions, entities, fields, routes, permissions, hooks, plugins, services, and active configuration. `INDEX.md`, an existing `{feature-slug}.md`, in-repo `README`s, and externally supplied context (direct input, MCP) are **claims** to verify against it.

## Steps

1. **Inventory and baseline**: Bind `{index}` (user-supplied catalog path, else `docs/features/INDEX.md`), `{feature}` (the target feature slug), and `{state}` (`.discover-state.json` in the folder of `{index}`). Bind `{temp}` (a temporary folder outside the repository: user option, else `$TMPDIR` or `/tmp` with a unique subfolder, else ask the user). Bind `{drush}` from the first available source: user option, project wrapper (`ddev drush`, `lando drush`, or a `composer.json` script), `vendor/bin/drush`, `drush` on `PATH`, or ask the user.

   Run the inventory from the project root, saving stdout to `{temp}/inventory.json` and stderr to `{temp}/inventory.log`:

   ```bash
   {drush} php:script {skill-dir}/scripts/inventory.php > {temp}/inventory.json 2> {temp}/inventory.log
   ```

   When Drush runs in a container that cannot read `{skill-dir}`, pipe the script without its `<?php` line: `tail -n +2 {skill-dir}/scripts/inventory.php | {drush} php:script - > {temp}/inventory.json 2> {temp}/inventory.log`. On a non-zero exit, read the last 20 lines of `{temp}/inventory.log`, report them, and stop: if the site does not boot, tell the user to install a local site from committed config (for example `{drush} site:install --existing-config`). The site needs no content.

   Run the slicer summary from the project root and save it to `{temp}/summary.json` (pass `--state={state}` when `{state}` exists):

   ```bash
   php {skill-dir}/scripts/slice.php --index={index} --feature={feature} [--state={state}] --summary < {temp}/inventory.json > {temp}/summary.json
   ```

   If `{index}` is missing or `slice.php` exits `1` (for example, because `{feature}` is missing or `Domain Glossary` is invalid), stop, report its `stderr` message, and tell the user to run `drupal-discover-features` first.

   When `warnings` in `{temp}/summary.json` is non-empty, list each skipped plugin manager and its error in **ASD-STE100 Simplified Technical English**, and tell the user that `{temp}/inventory.json` omits plugins from those managers.

   Check `config_drift` in `{temp}/summary.json`. When `config_drift` is non-null and any of `only_active`, `only_sync`, or `different` is non-empty, show every drifted config name and ask the user in **ASD-STE100 Simplified Technical English** whether to continue (because the specification will reflect the local site, not the committed config). Stop when the user says no, and tell the user in ASD-STE100 to import the committed config (for example `{drush} config:import`, which deletes `only_active` config and overwrites `different` config).

   Read `{index}`, any existing `docs/features/{feature-slug}.md` (update mode), in-repo `README`s, and external inputs directly to collect the baseline **claims**, **Domain Glossary**, **Personas & Actors**, and **discovery footprint**.

   **Completion criterion**: `inventory.php` and `slice.php --summary` exited `0`; `{temp}/inventory.json` and `{temp}/summary.json` exist in `{temp}`; `{index}` contains `{feature}`; any `warnings` were reported in ASD-STE100; any `config_drift` was confirmed by the user after a question in ASD-STE100; and baseline claims, glossary, personas, and footprint are collected.

2. **Sliced reconnaissance**: Read [LENSES.md](LENSES.md) and execute its slicing, dispatch (or inline sequential fallback), verification, handoff merge, and retry protocol against `{temp}/inventory.json` and `{temp}/summary.json`.

   **Completion criterion**: [LENSES.md](LENSES.md)'s completion criterion is satisfied.

3. **Synthesize and grill**: Translate the verified findings using the [Reference](#reference) rubrics into a draft feature model:
   - The end-to-end capability, `Key Invariants`, and actor behavior (`Actor | Capability | Business Rule and Intent`) for interactive and governance/operational personas in **Domain Glossary** terms, promoting every **disguised entity** to its business noun, and routing machine-to-machine contracts per [Personas](#personas). Compare each actor capability with the runtime-enforced outcome; treat any permission overridden by a workflow guard or access checker as candidate **sediment** to confirm during grilling.
   - Architectural and storage contracts, including **disguised entity** backing, bundle-storage side effects, and `Runtime and Environment Overrides`.
   - Candidate **sediment**, **drift**, and ambiguous mechanics (hardcoded fallbacks, asymmetrical permissions, missing validations, unstated business intent).
   - `Test Harnesses and Local Doubles`, existing test coverage classified by **seam**, and `Coverage Gaps` (untested behavioral blind spots).

   Use the `grilling` skill to resolve every open question before writing the specification, grounding every question and `➡️` recommendation in the synthesis:
   - Business intent, rules, `Key Invariants`, and invisible governance or InfoSec requirements.
   - Intentional rules versus defects or **sediment**, **disguised entity** side effects, and **drift** between claims and ground truth.
   - `Runtime and Environment Overrides` (`config_overridden`, `settings.php` switches, feature flags, secret-store key entity names), feature boundaries, shared-module ownership splits, candidate footprint token removals (confirmed **sediment** versus tokens moved to sibling features), and supported `Test Harnesses and Local Doubles`.
   - Each `excluded_hits` item from `{temp}/summary.json` that has the `sediment` disposition and that Step 2 found in active use, and each `brochureware` item to promote into the feature: keep the exclusion, or map the item in `{index}`. Leave `plumbing` hits excluded.

   In update mode (when `{feature-slug}.md` exists), preserve settled decisions and verified business intent, scoping grilling to new gaps, unmapped artifacts, and **drift**. Treat any existing specification whose headings do not match [Specification template](#specification-template) as outdated (optional subsections may be absent) and rewrite it to the canonical template in Step 4.

   **Completion criterion**: every route, service, entity/bundle, lifecycle, access rule, integration contract, telemetry event, and test from Step 2 is mapped; the grilling frontier is empty; and the user has confirmed business intent, `Key Invariants`, intentional rules versus defects or confirmed **sediment**, feature boundaries, any footprint token additions or removals (including each grilled `excluded_hits` item), and supported `Test Harnesses and Local Doubles`.

4. **Write the specification and update the catalog**: Write `docs/features/{feature-slug}.md` (or the user-supplied path) using the [Specification template](#specification-template) in **ASD-STE100 Simplified Technical English** (treating **Domain Glossary** terms and **Personas** as approved Technical Names, and code identifiers as technical names outside `Overview` and `Actors and Behavior`), authoring every Mermaid block with the `mermaid` skill. Set `Verified` from `git rev-parse --short HEAD` (or `no-git` outside a Git repository), today's date (`YYYY-MM-DD`), and `config_drift` (`clean` when `config_drift` is null or empty, else `confirmed-local`). Use the relative path from the specification to `{index}` for `Catalog`.

   Validate every Markdown Mermaid block in the specification with the `mermaid` skill (Steps 2–3), reporting any **unverified** diagrams to the user in **ASD-STE100** with the reason.

   Update `{index}` for the feature:
   - Preserve the existing `./{feature-slug}.md` link.
   - Apply any settled **Domain Glossary** and **Personas & Actors** updates in **ASD-STE100**.
   - Update the feature's `Discovery Footprint` add-only by default in canonical backtick format (remove existing tokens only when the user explicitly confirmed removal in Step 3, and add any token moved to a sibling feature to that sibling's `Discovery Footprint`).

   Sync `{state}` (`.discover-state.json`) in both directions for each frontier item key (`extension:{name}`, `contrib:{project}`, `bundle:{entity_type}.{bundle}`, `role:{id}` or `role:{entity_type}.{id}`, `workflow:{id}`):
   - **Exclude**: for each confirmed **sediment** token removed from the feature's `Discovery Footprint`, append `{"item": "{key}", "disposition": "sediment", "reason": "{one-line ASD-STE100 reason}"}` to `excluded` (creating `{"excluded": [...]}` when `{state}` is absent) whenever no remaining token in `{index}` maps that item and `{state}` lacks an entry for it.
   - **Un-exclude**: for each token that you wrote to a `Discovery Footprint`, `System representation`, or `System Backing` field of `{index}` and that maps an item key with an entry in `{state}`, delete that entry from `excluded`.

   **Completion criterion**: the specification exists on disk following [Specification template](#specification-template) in **ASD-STE100**, with pure domain vocabulary in `Overview` and `Actors and Behavior`; every feature named by its title and never by its catalog number; every capability in `Actors and Behavior` matching the runtime-enforced outcome in `Persona and Access Resolution` (with any dormant permission overridden by a workflow guard or access checker grilled in Step 3 and, when confirmed, recorded in `Confirmed Sediment`); classes in `Module Boundaries and Wiring` limited to cross-file wiring; a `stateDiagram-v2` diagram for each owned lifecycle of three or more states with code-enforced transitions, one-line relative links for sibling-owned lifecycles with zero duplicated diagrams, and an inline value list for each unguarded value set in `Domain Model and Storage`; `Existing Coverage` grouped by seam with test root paths and no test class names; only verified as-is facts in `Test Coverage and Verification`; relative sibling links in `Boundaries and Related Features`; and `Known Problems, Drift, and Sediment` aligned with [Intent, drift, and sediment](#intent-drift-and-sediment). The `mermaid` skill's Step 3 completion criterion is satisfied (with any **unverified** report to the user in **ASD-STE100**); `{index}` preserves `./{feature-slug}.md` with aligned **ASD-STE100** glossary/persona updates and canonical backtick footprint entries; and `{state}` records every confirmed **sediment** item removed from `Discovery Footprint` with a one-line ASD-STE100 reason and has no entry for an item key that a token you wrote to `{index}` maps.

## Reference

### Disguised entities

A **disguised entity** is a core domain object stored as a Drupal content type (`node.type.*`), taxonomy vocabulary, or paragraph bundle instead of a custom entity (identified by custom business-logic coupling, state/external-ID fields, or representing a core product noun like *API Product*, *Subscription*, or *Organization*).

- Use its canonical business noun exclusively in `Overview` and `Actors and Behavior`.
- Isolate its Drupal bundle backing (for example, `node.type.api_product`) inside `Architecture and Technical Contracts` (`Domain Model and Storage`).
- Audit bundle-storage side effects—canonical `/node/{nid}` routes, search indexing, `Publish/Unpublish` flags versus domain lifecycle state, revision UI, and `hook_node_access` grants—recording intentional restrictions in `Domain Model and Storage` or `Persona and Access Resolution`, and accidental exposure in `Known Problems, Drift, and Sediment` (`Active Defects and Quirks`).

### Intent, drift, and sediment

- **Intentional rule**: Confirmed business behavior; record in `Actors and Behavior` and `Architecture and Technical Contracts`.
- **Drift**: Where claims (`INDEX.md`, `{feature-slug}.md`, `README`s, external inputs) contradict or outrun **ground truth**. Grill the user on which side is authoritative and specify the authoritative behavior. Record the discrepancy under `Known Problems, Drift, and Sediment` (`Stale External Claims`) only when the claiming artifact remains stale after Step 4 (such as an external spec or `README`).
- **Sediment**: Dead code, unreferenced config, or half-wired workflows confirmed as dead weight during grilling (require explicit user confirmation and production verification or entity count when available before removing a `sediment` token); exclude from `Actors and Behavior` and `Architecture and Technical Contracts`, and record under `Known Problems, Drift, and Sediment` (`Confirmed Sediment`). Record confirmed defects or accidental quirks under `Known Problems, Drift, and Sediment` (`Active Defects and Quirks`).

### Personas

Cover every participating interactive and governance/operational actor in `Actors and Behavior` across three dimensions:

1. **Merged-role personas**: Multiple `user.role.*` configs that combine to represent one real-world user or administrator across happy paths, validation errors, and lifecycle transitions.
2. **Context-resolved personas**: Actors whose access depends on tenant, organization, upstream API claims, or account lifecycle state.
3. **Governance & operational personas**: Stakeholders whose requirements shape the system without an interactive login (InfoSec Auditors, SIEM Engineers, Compliance Officers, Platform Operators) covering audit telemetry, access enforcement, failure logging, and operational controls.

Route machine-to-machine participants (Identity Providers, upstream APIs, webhook consumers) to `External Integrations and Contracts` instead of `Actors and Behavior`.

### Verification seams

Classify existing automated tests and untested `Coverage Gaps` by the Drupal testing **seam** that exercises them:

- **Unit (`UnitTestCase`)**: Pure domain logic, value objects, and data transformations decoupled from the container and database.
- **Kernel (`KernelTestBase`)**: Entity CRUD, validation constraints, repositories, custom access checkers, event subscribers, and service integration against a live container and schema.
- **Functional (`BrowserTestBase`)**: HTTP routing, access enforcement (403/404), form lifecycles, rendered output, and redirects.
- **FunctionalJavascript (`WebDriverTestBase`)**: Client-side interactivity, AJAX workflows, modals, and frontend application bundles.

### Specification template

```markdown
# {Feature Title}

Verified: `{short-commit}` on `{YYYY-MM-DD}` (`config_drift`: `{clean | confirmed-local}`) | Catalog: [INDEX.md](./INDEX.md)

## Overview

{One short paragraph in domain language that explains what this feature does and who uses it. When a constraint is not obvious, add one sentence that gives its operational reason using only business intent confirmed by the user (in Step 3 or kept as settled in update mode).}

- {3–5 concise capability bullets in domain language.}
- {Capability bullet 2.}
- {Capability bullet 3.}

## Actors and Behavior

| Actor | Capability | Business Rule and Intent |
| --- | --- | --- |
| {Interactive or governance/operational persona} | {What the actor does in domain language} | {Why this rule exists and what constraints apply} |

## Architecture and Technical Contracts

### Module Boundaries and Wiring

{Custom modules, key service interfaces, plugins, and wiring contracts. Name classes only when they carry cross-file wiring such as service decorators, event priorities, hook ordering, or cross-module injection; omit exhaustive `src/` class lists and config filename dumps.}

### Key Invariants

- {Core business or technical invariant that must hold across all paths.}

### Domain Model and Storage

{Entities, schemas, disguised-entity bundle backing, and storage constraints. For every lifecycle of three or more states and code-enforced transitions whose workflow config (`workflows.workflow.*`) or lifecycle-enforcing extension appears in this feature's `Discovery Footprint` (and whose entity's `Owning Feature` in `{index}` is this feature when siblings share that extension), draw one Mermaid `stateDiagram-v2` diagram with Step 2 evidence for every transition and unquoted single-clause transition labels. For a lifecycle owned by a sibling feature, write one line with a relative link to the owning specification ([{Sibling Feature Title}](./{sibling-slug}.md)) instead of redrawing the diagram. List the values of an unguarded enum or list field inline.}

### Persona and Access Resolution

{Role mapping, tenant or organization context resolution, route access policies, and permission boundaries. For each persona and operation, name every authorizer or access checker and its outcome, in prose or a compact table.}

### External Integrations and Contracts

{Inbound and outbound APIs, IdP claims, queues, webhooks, and failure and retry behavior. Diagram every multi-actor integration flow in Mermaid with its actors, payloads or events, and failure paths, using plain-text message labels. Describe payload contracts concisely; include raw field lists only when a contract cannot be read from one file. When the feature has no external integration, write one sentence that says so.}

### Runtime and Environment Overrides

{Local-observed `config_overridden` keys, `settings.php` switches, feature flags, and secret-store key entity names. Name committed per-environment settings files (for example hosting-tier files) only with the label *not seen locally*. Omit live values and secret identifiers. When the feature has no override, write one sentence that says so.}

### Governance, Security, and Telemetry

{Audit logging channels, InfoSec event payloads, cacheability and PII safeguards, and operational controls. Omit facts already stated in `Key Invariants` or `Persona and Access Resolution`.}

## Test Coverage and Verification

### Test Harnesses and Local Doubles

{Local test harnesses, doubles, or mocks used by existing tests. Omit when none.}

### Existing Coverage

- **{Seam}**: {Test root paths and verified behaviors, grouped by seam. List only existing tests.}

### Coverage Gaps

- **{Seam or area}**: {Untested behavioral blind spot identified during reconnaissance.}

## Boundaries and Related Features

- [{Sibling Feature Title}](./{sibling-slug}.md): {Shared-module ownership split or boundary between this feature and the sibling feature.}
- Not in this feature: {Explicit exclusion that maps to neither a sibling feature nor sediment; record dead routes and unused permissions in `Confirmed Sediment`. Omit when none.}

## Known Problems, Drift, and Sediment

{Anchor each item to a file and a symbol (`{file}` + `Class::method()`), not to a line number.}

### Active Defects and Quirks

- {Confirmed defect, accidental quirk, or disguised-entity storage side effect.}

### Confirmed Sediment

- {Dead code, unreferenced config, or half-wired workflow confirmed as sediment. Omit when none.}

### Stale External Claims

- {Discrepancy in an external spec or `README` that remains stale after Step 4. Omit when none.}
```
