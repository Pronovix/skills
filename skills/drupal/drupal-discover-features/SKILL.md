---
name: drupal-discover-features
description: Reverse-engineer a Drupal project into a business feature catalog (docs/features/INDEX.md).
disable-model-invocation: true
---

Reverse-engineer a Drupal project into a canonical feature catalog at `docs/features/INDEX.md` (or a user-supplied path). Treat the Drupal application as **read-only**.

Requires the `grilling` skill. If it is not available, stop and tell the user to install it (`npx skills add mattpocock/skills@grilling`).

## Steps

1. **Reconnaissance**: Read `docs/features/INDEX.md` and `docs/features/*.md` (when present) to baseline settled glossary terms, personas, value loops, and `./{feature-slug}.md` links. Treat executable code, config sync, and live `drush` state as **ground truth**, and `docs/features/*.md`, in-repo `README`s, or externally supplied context (direct input, MCP) as **claims** to verify against it.

   **Discovery targets & aggregation strategy**:
   - **Code & Extensions**: Identify enabled modules via `core.extension.yml` (or `drush pm:list --status=enabled --no-core`) and locate custom code via `composer.json` and standard directories (`[web/]modules/custom`). Separate **domain-bearing contrib** (e.g., commerce, API gateways, access/group models, forms, search) from purely technical plumbing (e.g., admin utilities, tokens, field widgets).
   - **Exported Config**: Locate the active config sync directory (`config/sync`, `sites/default/settings.php`, or `drush status --fields=config-sync`).
   - **Namespace aggregation**: Discover all active configuration namespaces by aggregating distinct file prefixes in config sync (e.g., grouping `config/sync/<prefix>.*.yml`) rather than running serial file reads.

   Investigate across three lenses (dispatched as parallel subagents where harness allows, or executed sequentially):
   - **Domain code & integrations**: Custom module manifests, domain-bearing contrib modules, routing entry points, external API clients, auth providers, and webhook handlers.
   - **Data model & workflows**: Custom entity types, contrib entity models (e.g., `commerce_*`, `group.*`), disguised entity bundles (`node.type.*`, `taxonomy.vocabulary.*`, `paragraphs.paragraphs_type.*`), workflows, and automation. Flag candidate **disguised entities**, **brochureware**, **sediment**, and **drift** (where existing claims contradict or outrun code).
   - **Access & governance**: Roles (`user.role.*`), permissions, group/tenant access models, custom route access checkers, auth/SSO flows, and audit/telemetry channels.

   **Completion criterion**: All three lenses have returned compact syntheses identifying the product capabilities (both custom and contrib-backed), disguised entities, integrations, and access boundaries, with claims verified and candidate plumbing or sediment flagged.

2. **Synthesize the domain model**: Translate the verified reconnaissance findings using the [Reference](#reference) rubrics into:
   - A **Domain Glossary** promoting every **disguised entity** alongside custom entities and core domain nouns.
   - A **Persona Catalog** across all four actor dimensions.
   - **5–15 value loops**, each with a 1-line **discovery footprint**, plus an explicit list of candidate **plumbing**, **brochureware**, **sediment**, and unresolved **drift** to exclude or verify.

   **Completion criterion**: Every custom module, bundle, workflow, and integration from Step 1 is mapped to a glossary term, persona, or value loop backed by ground truth, or slated as plumbing, brochureware, sediment, or drift.

3. **Grill the user**: Use the `grilling` skill to validate the draft model before writing the catalog. Ground every question and `➡️` recommendation in the Step 2 synthesis: persona names and boundaries, disguised entities versus brochureware, value loop granularity (merge, split, or drop as plumbing), whether suspected sediment is live or dead weight, and every **drift** or ambiguity where `docs/features/*.md`, `README`s, or external inputs conflict with the code. When updating an existing catalog, preserve verified terms, personas, value loops, and `./{feature-slug}.md` slugs, scoping the grilling frontier to newly uncovered artifacts, unmapped capabilities, and **drift**.

   **Completion criterion**: The grilling frontier is empty and the user has confirmed shared understanding of the glossary, personas, value loops, and resolved drift.

4. **Write the catalog**: Write the confirmed catalog to `docs/features/INDEX.md` (or the user-specified path) using the [Catalog template](#catalog-template) in **ASD-STE100 Simplified Technical English** (treating **Domain Glossary** terms and **Personas** as approved Technical Names), preserving existing `./{feature-slug}.md` links for unchanged value loops. Record only the authoritative domain behavior settled in Step 3, confining Drupal machine names and module identifiers to `System Backing`, `System representation`, and `Discovery Footprint`.

   **Completion criterion**: The catalog file exists on disk with all four sections written in capability-level **ASD-STE100** domain prose, machine identifiers confined to the three backing fields, every value loop linked to `./{feature-slug}.md` with a 1-line `Discovery Footprint`, and all plumbing, brochureware, confirmed sediment, and resolved drift notes excluded.

## Reference

### Disguised entities

A **disguised entity** is a core domain object implemented as a Drupal content type (`node.type.*`), taxonomy vocabulary, or paragraph bundle instead of a custom entity. Promote a bundle to the Domain Glossary whenever it shows any of:

- **Business logic coupling**: Referenced in custom services, hooks (`hook_node_access`, `hook_entity_presave`), queue workers, access checkers, or API sync pipelines.
- **Transactional or state-bearing schema**: Carries external IDs, lifecycle/status fields, tenant/organization references, or relational graphs modeling product state.
- **Core product noun**: Represents a domain object (e.g., API Product, Application, Subscription, Organization, Invoice) rather than editorial **brochureware** (marketing pages or articles).

Give each disguised entity its canonical business name for product prose and record its underlying Drupal bundle in `System Backing`.

### Personas

Derive functional personas from capability clusters across four dimensions:

1. **Merged-role personas**: Multiple `user.role.*` configs that combine in practice to represent one real-world user or administrator.
2. **Context-resolved personas**: Actors whose access depends on tenant, organization, upstream API claims, or account lifecycle state.
3. **Governance & operational personas**: Stakeholders whose requirements shape the system without an interactive login (e.g., InfoSec Auditor, SIEM Engineer, Compliance Officer, Platform Operator).
4. **External system actors**: Machine-to-machine participants that initiate or consume workflows (Identity Providers, upstream APIs, webhook consumers).

### Value loops

A **value loop** is an epic-level capability (5–15 per project) delivering an end-to-end outcome for one or more personas. Absorb supporting admin forms, queues, notifications, and overrides into the parent value loop.

Every value loop must carry at least one signal:

1. **Bespoke business logic**: Custom modules, domain entities, plugins, custom access policies, or interactive frontend apps.
2. **External integration**: SSO/IdP claims mapping, upstream API orchestration, webhooks, or external data/search pipelines.
3. **Domain workflows & governance**: Multi-step moderation or approval lifecycles, InfoSec/audit telemetry, compliance controls, or scheduled automation.
4. **Composed site-building**: Multiple bundles, views, and configurations combined to deliver a distinct product capability.

Filter out:

- **Plumbing**: Stock CMS/admin machinery (`admin_toolbar`, standard CKEditor profiles, default `pathauto` patterns, baseline login forms, developer utilities) with no bespoke business rule.
- **Brochureware**: Purely editorial content types and views.
- **Sediment**: Half-implemented workflows, unreferenced config, or dead code paths confirmed with the user during grilling.

Attach a 1-line **discovery footprint** to each value loop naming the custom module namespaces, entity/bundle machine names, route prefixes, and config prefixes that implement it.

### Catalog template

```markdown
# Product Feature Catalog

## Product Overview

<1–2 paragraphs summarizing the product's mission, primary audiences, and system boundaries in business language.>

## Domain Glossary

| Term | Definition | System Backing |
|:-----|:-----------|:---------------|
| **<Canonical Business Term>** | <Domain definition in business language> | <Backing entity/bundle, e.g., `node.type.api_product`, custom entity, or upstream API object> |

## Personas & Actors

### Interactive Personas
- **<Persona Name>**: <Business goals and responsibilities.> *(System representation: <compact list of role IDs, group roles, or auth claims>)*

### Governance & Operational Personas
- **<Persona Name>**: <Governance, security, audit, or operational goals.> *(System representation: <compact list of role IDs, telemetry channels, or CLI/ops boundaries>)*

### External System Actors
- **<Actor Name>**: <Integration role and value loop participation.> *(System representation: <compact list of inbound/outbound API, IdP, webhook, or queue identifiers>)*

## High-Value Features

### 1. [<Feature Title>](./{feature-slug}.md)
- **Business Value & Outcome**: <Problem solved and outcome delivered to stakeholders.>
- **Personas Served**: <Comma-separated personas/actors from the catalog.>
- **Core Capabilities**:
  - <End-to-end capability or workflow step in business language>
  - <Business governance, access, or integration outcome in domain language>
- **Discovery Footprint**: `<1-line list of module namespaces, entity/bundle machine names, route prefixes, or config prefixes>`
```
