---
name: drupal-spec-feature
description: Reverse-engineer a Drupal feature into a canonical specification (docs/features/{feature-slug}.md).
disable-model-invocation: true
compatibility: Requires PHP 8.3+ and Drupal 11.4+.
---

Reverse-engineer a single Drupal capability into a canonical feature specification at `docs/features/{feature-slug}.md` (or a user-supplied path). Treat the Drupal application as **read-only**.

Requires the `grilling` skill. If it is not available, stop and tell the user to install it (`npx skills add mattpocock/skills@grilling`).

## Steps

1. **Reconnaissance**: Read `docs/features/INDEX.md` and the target `docs/features/{feature-slug}.md` (when present) to baseline the shared **Domain Glossary**, **Personas & Actors**, **discovery footprint**, and previously settled specification decisions. Treat executable code, config sync, automated tests, and live `drush` state as **ground truth**, and `INDEX.md`, an existing `{feature-slug}.md`, in-repo `README`s, or externally supplied context (direct input, MCP) as **claims** to verify against it. Dispatch parallel read-only subagents scoped to the feature's footprint across four lenses, each returning a compact synthesis and flagging unmapped artifacts missed by any existing spec:
   - **Presentation & entry points**: Routes, controllers, forms, views, blocks, Twig templates, and interactive frontend bundles.
   - **Domain logic & integrations**: Services, domain or **disguised entities**, plugins, hooks, events, queues, state machines, and external API/IdP/webhook contracts.
   - **Access, governance & storage**: Permissions, custom access checkers, tenant/persona resolution, InfoSec/audit telemetry channels, and `config/sync` (glob feature-matching filenames before content grep) or live `drush` schema/configuration.
   - **Verification seams**: Existing Unit, Kernel, Functional, and FunctionalJavascript tests covering the feature, plus untested behavioral paths.

   **Completion criterion**: All four lenses have returned syntheses tracing the feature end-to-end across entry points, domain logic, storage/config, access/telemetry, and existing tests, with every claim from `INDEX.md`, `{feature-slug}.md`, `README`s, or external inputs verified against ground truth or flagged as **drift**.

2. **Synthesize the feature model**: Translate the verified reconnaissance findings using the [Reference](#reference) rubrics into a draft specification model:
   - The end-to-end **value loop** and user stories across all four persona dimensions in **Domain Glossary** terms, promoting every **disguised entity** to its business noun.
   - Architectural and storage contracts, including **disguised entity** backing and any bundle-storage side effects.
   - Candidate **sediment**, **drift**, and ambiguous mechanics (hardcoded fallbacks, asymmetrical permissions, missing validations, unstated `so that <benefit>` motivations) queued for grilling.
   - Highest verification **seams**, existing test coverage, and untested behavioral gaps.

   **Completion criterion**: Every route, service, entity/bundle, access rule, integration contract, telemetry event, and test from Step 1 is mapped to a user story, implementation decision, verification seam, out-of-scope boundary, or frontier question.

3. **Grill the user**: Use the `grilling` skill to resolve every open question before writing the specification. Ground every question and `➡️` recommendation in the Step 2 synthesis: business motivation (`so that <benefit>`) where ground truth shows only mechanics, intentional business rules versus accidental defects or **sediment**, **disguised entity** side effects, **drift** between claims and ground truth, invisible governance/InfoSec requirements, `Out of Scope` boundaries, and target verification **seams**. When updating an existing `{feature-slug}.md`, preserve verified decisions and user-story motivations, scoping the grilling frontier to newly uncovered gaps, unmapped artifacts, and **drift**.

   **Completion criterion**: The grilling frontier is empty and the user has confirmed shared understanding of business intent, intentional rules versus defects or sediment, scope boundaries, and verification seams.

4. **Write the specification**: Write `docs/features/{feature-slug}.md` (or the user-supplied path) using the [Specification template](#specification-template) in **ASD-STE100 Simplified Technical English** (treating **Domain Glossary** terms and **Personas** as approved Technical Names, and Drupal identifiers as technical names inside `Implementation Decisions` and `Testing Decisions`). When `docs/features/INDEX.md` exists, update the feature's entry to link to `./{feature-slug}.md` and reflect any glossary, persona, or **discovery footprint** changes settled during grilling.

   **Completion criterion**: The specification file exists on disk with all seven template sections written in **ASD-STE100**, `Problem Statement`, `Solution`, and `User Stories` restricted to pure domain vocabulary, every state machine or moderation workflow diagrammed in Mermaid with its states, triggers, and guard conditions, every multi-actor integration flow diagrammed in Mermaid with its actors, payloads/events, and failure paths, every Mermaid diagram parses cleanly (verified via the repo's Mermaid check when present), and `docs/features/INDEX.md` (when present) linked to `./{feature-slug}.md` with aligned glossary, persona, and footprint entries.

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
