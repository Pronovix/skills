---
name: drupal-audit-features
description: Audit a Drupal codebase against its feature catalog and specs, present findings as a visual HTML report, then grill through remediation.
disable-model-invocation: true
compatibility: Requires PHP 8.3+ and Drupal 11.4+.
---

Audit a Drupal project for security vulnerabilities, logic and state defects, and cross-feature **drift** using `docs/features/INDEX.md` and `docs/features/{feature-slug}.md` as a two-tier map. Treat the Drupal application as **read-only** through reporting (Steps 1–4); update specs in Steps 3 and 5, and modify application code only when executing a chosen fix in Step 5.

Requires the `grilling` skill. If it is not available, stop and tell the user to install it (`npx skills add mattpocock/skills@grilling`).

Requires the `mermaid` skill. If it is not available, stop and tell the user to install it (`npx skills add Pronovix/skills@mermaid`).

## Steps

1. **Scope & runner discovery**: Read `docs/features/INDEX.md` to load the **Domain Glossary**, **Personas & Actors**, and **High-Value Features** with their **discovery footprints**:
   - **Target scope**: When the user names specific features, modules, or risk areas, scope to those feature specs and every shared entity or bundle they touch in `INDEX.md`. Otherwise, prioritize high-risk footprints (SSO/federated auth, multi-tenant/Organisation boundaries, external gateways, state machines, and seeded `Known Problems, Drift, and Sediment` or `Test Coverage and Verification -> Coverage Gaps`) weighted by recent `git log --oneline` hotspots.
   - **Two-tier map**: Load in-scope `docs/features/{feature-slug}.md` specs. When `Domain Model and Storage` links to a sibling specification for a shared lifecycle diagram, follow that link to read the canonical `stateDiagram-v2` diagram as part of the in-scope contract rather than flagging a missing diagram. For in-scope features in `INDEX.md` that lack a spec file, trace their `Discovery Footprint` directly in **ground truth** and flag missing specifications where cross-feature contracts are ambiguous.
   - **Verification runners**: Inventory runnable test harnesses (`Unit`, `Kernel`, `Functional`, `FunctionalJavascript`, and E2E suites) from `AGENTS.md` and repo configuration.

   **Completion criterion**: Every in-scope feature spec, linked sibling lifecycle diagram, shared **Domain Glossary** entity, seeded `Known Problems, Drift, and Sediment` / `Test Coverage and Verification -> Coverage Gaps` item, and available test runner is inventoried before subagent dispatch.

2. **Parallel read-only audit**: Treat executable code, `config/sync`, automated tests, and live `drush` state as **ground truth**, and `INDEX.md` plus `docs/features/{feature-slug}.md` as **claims**—auditing both spec-to-code **drift** and security or logic defects faithfully transcribed into a spec. Dispatch four parallel read-only subagents across the scoped footprint using the [Audit lenses](#audit-lenses):
   - **Persona, tenant & disguised-entity access**: Cross-check `Persona and Access Resolution` against route requirements, controllers, forms, custom access checkers, cross-tenant IDOR, cache metadata, and **query-level access** on listings.
   - **State machine, workflow & storage invariants**: Trace every `Key Invariants` rule and every Mermaid `stateDiagram-v2` transition and guard in `Domain Model and Storage` (including linked sibling-owned diagrams) against entity hooks, services, forms, validation constraints, and **disguised entity** storage behavior.
   - **Integration, SSO, failure recovery & governance telemetry**: Trace every Mermaid `sequenceDiagram` in `External Integrations and Contracts` and all claims in `Runtime and Environment Overrides` and `Governance, Security, and Telemetry` across SSO/federated sessions, outbound API error/retry handling, webhook authentication and idempotency, secret storage, and InfoSec/SIEM telemetry.
   - **Cross-feature boundaries & spec-to-code drift**: Audit `Boundaries and Related Features` plus shared **Domain Glossary** entities, roles, and queues across features in `INDEX.md` where one feature's state, cache tag, or config mutation breaks another's invariants, and verify every item seeded in `Known Problems, Drift, and Sediment` and `Test Coverage and Verification -> Coverage Gaps`.

   Verify candidate findings against **ground truth** (`phpstan`, `drush`, route/config inspection) and retain only findings pinned to an exact `file:line` call path.

   **Completion criterion**: All four lenses have returned verified findings pinned to exact `file:line` locations and `docs/features/{feature-slug}.md` sections, with every finding classified by [Finding class, severity & CVSS](#finding-class-severity--cvss) and mapped to a target [Verification seam](#verification-seams).

3. **Pre-report intent disambiguation**: Separate true defects from undocumented business intent (such as whether an asymmetric role override, fallback, or cross-feature side effect is deliberate). When any high-severity candidate hinges on an intent question that neither **ground truth** nor `docs/features/*.md` settles:
   - Use the `grilling` skill to resolve those intent questions with the user before generating the report.
   - Record confirmed intentional behaviors in `docs/features/{feature-slug}.md` (`Actors and Behavior` or `Architecture and Technical Contracts`) in **ASD-STE100 Simplified Technical English** (treating **Domain Glossary** terms and **Personas** as approved Technical Names) and remove them from the defect list.

   **Completion criterion**: The intent **frontier** is empty, confirmed intentional rules are recorded in `docs/features/{feature-slug}.md` in **ASD-STE100** and removed from the candidate list, and only verified defects, vulnerabilities, and **drift** remain.

4. **Present findings as an HTML report**: Bind `{report}` to `{tmpdir}/feature-audit-{timestamp}.html` (resolving `{tmpdir}` from `$TMPDIR` or `/tmp`). Write `{report}` as a self-contained visual HTML report in **ASD-STE100**, following [HTML-REPORT.md](HTML-REPORT.md) for the scaffold, card anatomy, visual medium selection, and `#top-priority` section, and authoring every `<pre class="mermaid">` block with the `mermaid` skill.

   Before opening or presenting `{report}`, validate every `<pre class="mermaid">` block in `{report}` with the `mermaid` skill (Steps 2–3), selecting a **Repository check** only when it validates HTML `<pre class="mermaid">` blocks, and reporting any **unverified** diagrams to the user in **ASD-STE100** with the reason.

   Open `{report}` for the user (`xdg-open`, `open`, or `start` when available), print its absolute path, and ask the user: *"Which of these findings would you like to triage or remediate?"*

   **Completion criterion**: `{report}` is written in **ASD-STE100**; the `mermaid` skill's Step 3 completion criterion is satisfied for `{report}` before presentation (with any **unverified** report to the user in **ASD-STE100**); `{report}` is opened using canonical **Domain Glossary** and **Persona** terms from `INDEX.md`; every card renders its classification badges, target **seam**, and visual proof (plus a deterministic CVSS v3.1 score and vector on every `Security` card); and the user has been prompted to select a finding.

5. **Grill, sync specs & remediate**: When the user selects findings from the report, use the `grilling` skill to walk the remediation design tree: contract boundaries, backwards compatibility, data/config migration, and target verification **seam**.
   - **Sync living specs inline**: Update `docs/features/{feature-slug}.md` in **ASD-STE100** as decisions settle—recording confirmed defects in `Known Problems, Drift, and Sediment -> Active Defects and Quirks`, recording coverage blind spots in `Test Coverage and Verification -> Coverage Gaps`, and updating `Architecture and Technical Contracts` or `Actors and Behavior` when contracts change.
   - **Remediation handoff**: Once the fix design is settled, ask whether to stop after updating `docs/features/{feature-slug}.md` or execute the fix now via **red-green-refactor**: write an automated test at the target [Verification seam](#verification-seams) (or its missing-harness fallback), run it to observe it go **red** on the defect, implement the fix until green, and run `phpstan` and `phpcs` on modified files.

   **Completion criterion**: Selected findings are grilled to an empty **frontier**, `docs/features/{feature-slug}.md` reflects all settled contracts and coverage gaps in **ASD-STE100**, and every requested code fix is verified by a regression test that went **red** before the fix and green after alongside clean `phpstan` and `phpcs` runs.

## Reference

### Audit lenses

- **Query-level access vs. runtime access**: `hook_node_access()` and `EntityAccessControlHandler::checkAccess()` only guard single-entity operations (`view`, `update`, `delete`) when explicitly invoked. Node-backed **disguised entities** with custom visibility rules require `hook_node_grants()` and `hook_node_access_records()` so SQL queries against `{node_access}` filter unauthorized rows at query time; custom entities require `hook_query_TAG_alter()` and `accessCheck(TRUE)` with tenant/persona conditions. Flag restricted entities whose listings, Views, search indexes, or JSON:API collections rely on runtime access hooks alone.
- **Disguised-entity storage leaks**: Audit every **disguised entity** in `INDEX.md` for stock Drupal node/taxonomy/paragraph routes and behaviors that bypass domain rules: direct `/node/{nid}` viewing or editing, revision history routes, search indexing, `status` (`Published`/`Unpublished`) flags contradicting domain workflow states, and pathauto aliases exposing internal identifiers.
- **Programmatic state & validation bypasses**: Because `$entity->save()` skips Symfony/Drupal validation constraints, flag services, queue workers, webhooks, and custom forms that mutate state-bearing fields and save entities without calling `$entity->validate()` or enforcing the transition guards in the spec's Mermaid `stateDiagram-v2`. Also flag race conditions and orphan entity references across state transitions.
- **SSO & federated identity boundaries**: Trace OIDC/SAML/OAuth2 flows end-to-end across redirect initiation, callback validation (`state`, `nonce`, PKCE, signature/issuer verification), IdP claim extraction, role/Persona and Organisation context synchronization, account auto-provisioning or linking (email/username collision takeover), and federated logout or session invalidation.
- **Cacheability & cross-persona PII leakage**: Verify `CacheableMetadata` (`#cache['contexts']`, `#cache['tags']`, `#cache['max-age']`, and `CacheableResponseInterface` headers) on controllers, blocks, access results, and views rendering tenant- or persona-scoped data. Flag responses or access results missing `user`, `user.roles`, `user.permissions`, or custom Organisation/tenant cache contexts.

### Finding class, severity & CVSS

Classify every finding with two badges plus a deterministic **CVSS v3.1** vector on `Security` cards:

1. **Finding Class**:
   - `Security`: Access bypass, missing **query-level access** grants, cross-tenant/Organisation IDOR, SSO/session flaw, injection/XSS/CSRF, secret exposure, cross-persona cache leak, or silenced InfoSec/SIEM audit telemetry.
   - `Bug / Logic Defect`: Broken state transition, bypassed validation constraint, unhandled external API/queue failure, race condition, data corruption, or **disguised entity** storage side effect.
   - `Spec / Cross-Feature Discrepancy`: **Drift** between `INDEX.md`, feature specs, `config/sync`, and code, or contradictory assumptions between features sharing an entity or workflow.
2. **Severity & Confidence**:
   - `Critical (Confirmed)` | `High (Confirmed)` | `Medium (Likely)` | `Speculative`
3. **Deterministic CVSS v3.1 Vector (`Security` findings)**:
   Derive each metric from the feature spec's **Personas**, entry points, and system boundaries:
   - `AV` (Attack Vector): `N` (HTTP route, webhook, federated callback) | `A` (internal network) | `L` (CLI/`drush`/cron).
   - `AC` (Attack Complexity): `L` (deterministic request) | `H` (race window, non-default config, or upstream timing).
   - `PR` (Privileges Required): Minimum **Persona** reaching the entry point—`N` (Anonymous / unauthenticated webhook) | `L` (self-service Developer, Organisation Member, Partner user) | `H` (Platform Admin, Content Approver, privileged operator).
   - `UI` (User Interaction): `N` (direct exploit) | `R` (victim click, CSRF, or SSO redirect interaction).
   - `S` (Scope): `C` (crosses tenant/Organisation boundary, escalates from portal to external API gateway/IdP, or crosses Drupal into host/DB) | `U` (confined to the same security authority).
   - `C` / `I` / `A` (Confidentiality / Integrity / Availability): `H` | `L` | `N` measured against the affected **Domain Glossary** entities, credentials, and service availability.
   Compute the standard CVSS v3.1 base score from `CVSS:3.1/AV:_/AC:_/PR:_/UI:_/S:_/C:_/I:_/A:_` and display both score and vector on the card.

### Verification seams

Tag every finding with the highest verification **seam** that goes **red** on the defect:

- **`Unit` (`UnitTestCase`)**: Pure domain logic, value objects, and parsers isolated from the container and database.
- **`Kernel` (`KernelTestBase`)**: Entity CRUD, validation constraints (`$entity->validate()`), **query-level access** (`hook_node_grants` / `hook_node_access_records` / `hook_query_TAG_alter`), custom access checkers, event subscribers, and service integration against a live container and schema.
- **`Functional` (`BrowserTestBase`)**: HTTP routing, 403/404 enforcement, form lifecycles, CSRF, cache headers/contexts, and Twig rendering.
- **`FunctionalJavascript` (`WebDriverTestBase`)**: Client-side JS bundles, AJAX workflows, and browser-driven state transitions.
- **`E2E` (`Behat`, `Playwright`, `Cypress`)**: Multi-persona journeys, live SSO redirects, or full-stack acceptance flows when configured in the repo.
- **Missing-harness fallback**: When a finding's ideal **seam** is an E2E runner absent from the project, badge the card `Ideal: {E2E} → Fallback: {Functional|Kernel}`. During remediation, write the automated regression test at the fallback **seam**, run a reproducible CLI/`drush`/HTTP check for the outer layer, and record the missing E2E scenario in `docs/features/{feature-slug}.md` under `Test Coverage and Verification -> Coverage Gaps`.
