# 0001: Dedicated local Mermaid validator skill

- **Status:** Accepted
- **Date:** 2026-12-17

## Context

Skills in this repository—such as [`drupal-spec-feature`](../../skills/drupal/drupal-spec-feature/SKILL.md) (Markdown specifications) and [`drupal-audit-features`](../../skills/drupal/drupal-audit-features/SKILL.md) (HTML audit reports)—generate Mermaid diagrams alongside prose. In practice, LLM-authored Mermaid blocks frequently fail at render time due to subtle syntax errors: unquoted punctuation or reserved keywords in `flowchart` labels, colons or Markdown formatting in `stateDiagram-v2` transition labels, bare `#` entity sequences in `sequenceDiagram`, or unescaped `<`, `>`, and `&` characters inside HTML `<pre class="mermaid">` blocks.

Because `npx skills add` copies a skill's entire directory into a consumer project, skills under `skills/` cannot ship a pre-populated `node_modules/` tree. At the same time, validation must be deterministic, portable across developer machines and containers, safe for proprietary project documentation, and grounded in official Mermaid parsing semantics.

## Decision

Publish a dedicated local `mermaid` skill at [`skills/docs/mermaid/`](../../skills/docs/mermaid/SKILL.md) and declare it as a dependency for downstream skills that produce Mermaid diagrams, rather than duplicating authoring rules or validation scripts across skills.

The skill combines:

1. **Low-failure authoring rules** in [`SKILL.md`](../../skills/docs/mermaid/SKILL.md) covering diagram headers, quoting, escaping, and Markdown/HTML wrappers.
2. **A bundled Node.js validator** ([`validate-mermaid.mjs`](../../skills/docs/mermaid/scripts/validate-mermaid.mjs)) that extracts Mermaid blocks from Markdown fences (```` ```mermaid ```` / `~~~mermaid`) and HTML `<pre class="mermaid">` elements (decoding HTML entities), then validates each block with official `mermaid.parse()` inside a `jsdom` DOM environment.
3. **Exact dependency pinning via npm workspace**: [`skills/docs/mermaid/scripts/package.json`](../../skills/docs/mermaid/scripts/package.json) pins exact `X.Y.Z` versions of `mermaid` and `jsdom` and is registered as an npm workspace in the root [`package.json`](../../package.json). At runtime, `validate-mermaid.mjs` provisions those exact versions into an isolated per-user directory in the system temporary folder, overridable via `--cache-dir` or `MERMAID_VALIDATOR_CACHE_DIR`.
4. **Explicit validator resolution order**: Step 2 of `SKILL.md` binds a consumer repository's own Mermaid check first when present, falls back to the bundled validator, and reports diagrams as **unverified** (with the reason) when neither is available.

## Alternatives considered

### Mermaid Chart hosted API skill

Using a hosted Mermaid Chart API offloads parsing to a remote service, avoiding local Node.js dependencies. However, it transmits potentially proprietary architecture, domain models, and feature specifications to a third-party SaaS endpoint, requires external accounts or API tokens, fails in offline or air-gapped environments, and couples skill execution to external rate limits and availability.

### Prose-only community skills

Relying solely on authoring guidelines in `SKILL.md` without an executable validator keeps the skill dependency-free. However, prose rules alone cannot deterministically catch syntax errors before delivery, cannot verify HTML `<pre class="mermaid">` entity encoding, and leave broken diagrams to be discovered manually by the user when rendering the document.

### `beautiful-mermaid` custom-renderer skills

Skills built around `beautiful-mermaid` or similar custom renderers validate against a re-implemented parser/renderer rather than official `mermaid`. Because their grammar support and edge-case behavior can diverge from the official `mermaid` library used by GitHub, GitLab, and HTML report viewers, validation results may not match actual rendering.

### Puppeteer / Chromium `mmdc` wrappers

Wrapping `@mermaid-js/mermaid-cli` (`mmdc`) runs official Mermaid inside headless Chromium. While accurate, downloading and launching Chromium adds hundreds of megabytes of browser binaries, requires OS-level shared libraries, and can hit sandbox or architecture issues inside Docker/DDEV containers and CI runners. Using `jsdom` with `mermaid.parse()` achieves official parser fidelity without a browser binary.

### Third-party `npx` headless wrappers

Delegating to an external `npx <package>` wrapper avoids maintaining a script in this repository, but executes unvetted third-party code on demand, bypasses repository version pinning, risks breaking CLI changes or supply-chain drift, and lacks tailored handling for HTML `<pre class="mermaid">` entity decoding and per-file block-count verification.

## Consequences

- **Node.js prerequisite**: Running the bundled validator requires a Node.js version matching the `compatibility` field in [`SKILL.md`](../../skills/docs/mermaid/SKILL.md) and `npm`. Environments without a compatible Node.js runtime cannot run `validate-mermaid.mjs` and must report diagrams as **unverified** rather than silently skipping validation.
- **Initial npm cache population or override**: The first run in a fresh environment requires network access to `npm` to populate the isolated per-user temporary cache, unless an administrator or CI job pre-populates the cache or overrides its location via `--cache-dir` or `MERMAID_VALIDATOR_CACHE_DIR` (as this repository's offline CI job does).
- **Maintainer responsibility for pinned versions**: Maintainers are responsible for keeping the exact `mermaid` and `jsdom` pins in [`skills/docs/mermaid/scripts/package.json`](../../skills/docs/mermaid/scripts/package.json) and the root [`package-lock.json`](../../package-lock.json) current for bug fixes, security updates, and Mermaid grammar changes.
- **Precedence of consumer repo checks**: Because `SKILL.md` prefers a consumer repository's own Mermaid check when one exists, projects with an established Mermaid version or custom lint script retain control over validation behavior, at the cost of deferring parser version and strictness to the consumer's setup.
