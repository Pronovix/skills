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

   Run the inventory from the project root and save it to `{temp}/inventory.json`:

   ```bash
   {drush} php:script {skill-dir}/scripts/inventory.php > {temp}/inventory.json
   ```

   When Drush runs in a container that cannot read `{skill-dir}`, pipe the script without its `<?php` line: `tail -n +2 {skill-dir}/scripts/inventory.php | {drush} php:script - > {temp}/inventory.json`. If the site does not boot, stop and tell the user to install a local site from committed config (for example `{drush} site:install --existing-config`). The site needs no content.

   Run the slicer summary from the project root and save it to `{temp}/summary.json` (pass `--state={state}` when `{state}` exists):

   ```bash
   php {skill-dir}/scripts/slice.php --index={index} --feature={feature} [--state={state}] --summary < {temp}/inventory.json > {temp}/summary.json
   ```

   If `{index}` is missing or `slice.php` exits `1` because `{feature}` is missing from `{index}`, stop and tell the user to run `drupal-discover-features` first.

   Check `config_drift` in `{temp}/summary.json`. When `config_drift` is non-null and any of `only_active`, `only_sync`, or `different` is non-empty, show every drifted config name and ask the user in **ASD-STE100 Simplified Technical English** whether to continue (because the specification will reflect the local site, not the committed config). Stop when the user says no, and tell the user in ASD-STE100 to import the committed config (for example `{drush} config:import`, which deletes `only_active` config and overwrites `different` config).

   Read `{index}`, any existing `docs/features/{feature-slug}.md` (update mode), in-repo `README`s, and external inputs directly to collect the baseline **claims**, **Domain Glossary**, **Personas & Actors**, and **discovery footprint**.

   **Completion criterion**: `inventory.php` and `slice.php --summary` exited `0`; `{temp}/inventory.json` and `{temp}/summary.json` exist in `{temp}`; `{index}` contains `{feature}`; any `config_drift` was confirmed by the user after a question in ASD-STE100; and baseline claims, glossary, personas, and footprint are collected.

2. **Sliced reconnaissance**: Read [LENSES.md](LENSES.md) and execute its slicing, dispatch (or inline sequential fallback), verification, handoff merge, and retry protocol against `{temp}/inventory.json` and `{temp}/summary.json`.

   **Completion criterion**: [LENSES.md](LENSES.md)'s completion criterion is satisfied.

3. **Synthesize and grill**: Translate the verified findings using the [Reference](#reference) rubrics into a draft feature model:
   - The end-to-end **value loop** and user stories across all four persona dimensions in **Domain Glossary** terms, promoting every **disguised entity** to its business noun.
   - Architectural and storage contracts, including **disguised entity** backing and any bundle-storage side effects.
   - Candidate **sediment**, **drift**, `config_overridden` environment-specific notes, and ambiguous mechanics (hardcoded fallbacks, asymmetrical permissions, missing validations, unstated `so that <benefit>` motivations).
   - Highest verification **seams**, existing test coverage, and untested behavioral gaps.

   Use the `grilling` skill to resolve every open question before writing the specification. Ground every question and `➡️` recommendation in the synthesis: business motivation (`so that <benefit>`), intentional business rules versus defects or **sediment**, **disguised entity** side effects, **drift** between claims and ground truth, `config_overridden` environment-specific settings, invisible governance/InfoSec requirements, `Out of Scope` boundaries, any candidate footprint token removals, and target verification **seams**. In update mode (when `{feature-slug}.md` exists), preserve settled decisions and verified user-story motivations, scoping grilling to new gaps, unmapped artifacts, and **drift**.

   **Completion criterion**: every route, service, entity/bundle, access rule, integration contract, telemetry event, and test from Step 2 is mapped; the grilling frontier is empty; and the user has confirmed business intent, intentional rules versus defects or sediment, scope boundaries, any footprint token removals, and verification seams.

4. **Write the specification and update the catalog**: Write `docs/features/{feature-slug}.md` (or the user-supplied path) using the [Specification template](#specification-template) in **ASD-STE100 Simplified Technical English** (treating **Domain Glossary** terms and **Personas** as approved Technical Names, and Drupal identifiers as technical names inside `Implementation Decisions` and `Testing Decisions`), authoring every Mermaid block with the `mermaid` skill. Seed `Further Notes` (with confirmed quirks, disguised-entity side effects, and environment-specific `config_overridden` notes) and `Coverage Gaps`.

   Validate every Markdown Mermaid block in the specification with the `mermaid` skill (Steps 2–3), reporting any **unverified** diagrams to the user in **ASD-STE100** with the reason.

   Update `{index}` for the feature:
   - Preserve the existing `./{feature-slug}.md` link.
   - Apply any settled **Domain Glossary** and **Personas & Actors** updates.
   - Update the feature's `Discovery Footprint` add-only by default in canonical backtick format (remove existing tokens only when the user explicitly confirmed removal in Step 3).
   - Leave `{state}` (`.discover-state.json`) unchanged.

   **Completion criterion**: the specification file exists on disk with all seven template sections written in **ASD-STE100**; `Problem Statement`, `Solution`, and `User Stories` restricted to pure domain vocabulary; every state machine or moderation workflow diagrammed in Mermaid with its states, triggers, and guard conditions; every multi-actor integration flow diagrammed in Mermaid with its actors, payloads/events, and failure paths; the `mermaid` skill's Step 3 completion criterion is satisfied for the specification (with any **unverified** report to the user in **ASD-STE100**); `Further Notes` and `Coverage Gaps` are seeded; `{index}` preserves the `./{feature-slug}.md` link with aligned glossary, persona, and canonical backtick footprint entries (add-only unless removal was explicitly confirmed); and `{state}` is unchanged.

## Reference

### Disguised entities

A **disguised entity** is a core domain object stored as a Drupal content type (`node.type.*`), taxonomy vocabulary, or paragraph bundle instead of a custom entity (identified by custom business-logic coupling, state/external-ID fields, or representing a core product noun like *API Product*, *Subscription*, or *Organization*).

- Use its canonical business noun exclusively in `Problem Statement`, `Solution`, and `User Stories`.
- Isolate its Drupal bundle backing (e.g., `node.type.api_product`) inside `Implementation Decisions`.
- Audit bundle-storage side effects—canonical `/node/{nid}` routes, search indexing, `Publish/Unpublish` flags versus domain lifecycle state, revision UI, and `hook_node_access` grants—recording intentional restrictions in `Implementation Decisions` and accidental exposure in `Further Notes`.

### Intent, drift, and sediment

- **Intentional rule**: Confirmed business behavior; capture in `User Stories` and `Implementation Decisions`.
- **Drift**: Where claims (`INDEX.md`, `{feature-slug}.md`, `README`s, external inputs) contradict or outrun **ground truth**. Grill the user on which side is authoritative and specify the authoritative behavior. Record the discrepancy in `Further Notes` only when the claiming artifact remains stale after Step 4 (such as an external spec or `README`).
- **Sediment**: Dead code, unreferenced config, or half-wired workflows confirmed as dead weight during grilling; exclude from `User Stories` and list in `Out of Scope`. Record confirmed defects or accidental quirks in `Further Notes`.

### Personas

Cover every participating actor in `User Stories` across four dimensions:

1. **Merged-role personas**: Multiple `user.role.*` configs that combine to represent one real-world user or administrator across happy paths, validation errors, and lifecycle transitions.
2. **Context-resolved personas**: Actors whose access depends on tenant, organization, upstream API claims, or account lifecycle state.
3. **Governance & operational personas**: Stakeholders whose requirements shape the system without an interactive login (InfoSec Auditors, SIEM Engineers, Compliance Officers, Platform Operators) covering audit telemetry, access enforcement, failure logging, and operational controls.
4. **External system actors**: Machine-to-machine participants (Identity Providers, upstream APIs, webhook consumers) covering sync lifecycles, payload contracts, and error recovery.

### Verification seams

Map each externally observable behavior to the highest-level Drupal testing **seam** that verifies its contract:

- **Unit (`UnitTestCase`)**: Pure domain logic, value objects, and data transformations decoupled from the container and database.
- **Kernel (`KernelTestBase`)**: Entity CRUD, validation constraints, repositories, custom access checkers, event subscribers, and service integration against a live container and schema.
- **Functional (`BrowserTestBase`)**: HTTP routing, access enforcement (403/404), form lifecycles, rendered output, and redirects.
- **FunctionalJavascript (`WebDriverTestBase`)**: Client-side interactivity, AJAX workflows, modals, and frontend application bundles.

### Specification template

```markdown
# <Feature Title>

## Problem Statement

<The business problem and stakeholder need the capability solves, written from the user and stakeholder perspective in pure domain language.>

## Solution

<How the capability solves the problem end-to-end from the user and stakeholder perspective in pure domain language.>

## User Stories

1. As a <persona>, I want <capability>, so that <benefit>.
2. As a <persona>, I want <capability>, so that <benefit>.

## Implementation Decisions

- **Architecture & Module Boundaries**: <Custom modules, service interfaces, plugins, and architectural contracts that deliver the capability.>
- **Domain Model & Storage**: <Entities, schemas, disguised entity bundle backing, storage constraints, and Mermaid state diagrams (states, triggers, and guard conditions using unquoted single-clause transition labels) for state machines and moderation/approval flows.>
- **Persona & Access Resolution**: <Role mapping, tenant/organization context resolution, route access policies, and permission boundaries.>
- **External Integrations & Contracts**: <Inbound/outbound APIs, IdP claims, queues, webhooks, failure/retry behavior, Mermaid sequence diagrams for multi-actor flows (using plain-text message labels), and schemas/payload shapes where they state a contract more precisely than prose.>
- **Governance, Security & Telemetry**: <Audit logging channels, InfoSec event payloads, cacheability/PII safeguards, and operational controls.>
- **Configuration & Site-Building**: <Key config dependencies, workflows, views, or runtime settings that govern behavior.>

## Testing Decisions

- **What Makes a Good Test**: Verify observable external behavior, access boundaries, state transitions, and telemetry contracts at the highest applicable seam.
- **Verification Seams**: <Which layers (Unit, Kernel, Functional, FunctionalJavascript) verify each aspect of the feature.>
- **Prior Art & Existing Coverage**: <Existing test classes covering this feature and adjacent patterns in the codebase.>
- **Coverage Gaps**: <Untested behaviors, edge cases, or missing seam tests identified during reconnaissance.>

## Out of Scope

- <Adjacent capabilities documented in separate feature specs.>
- <Confirmed sediment, dead config, or legacy artifacts excluded from this feature.>

## Further Notes

- <Confirmed implementation anomalies, accidental defects, disguised-entity storage side effects, or drift in stale external claims or READMEs.>
```
