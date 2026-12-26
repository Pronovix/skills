# HTML Audit Report Format

Render the feature audit as a single self-contained HTML file in `{tmpdir}/feature-audit-{timestamp}.html` using Tailwind CSS and Mermaid from CDNs. Match the visual medium to the defect: side-by-side diagrams for flow, state, and access-chain defects, and pinpoint annotated code excerpts where a defect lives in a query, condition, cache context, or config line. Author every `<pre class="mermaid">` block to the `mermaid` skill's Authoring rules.

Write every text field as HTML, including text carried over from the Markdown specs: `<strong>` for emphasis, `<code>` for code identifiers. Escape literal `&`, `<`, and `>` in all text and code excerpts (`&lt;script&gt;`).

## Scaffold

```html
<!doctype html>
<html lang="en">
  <head>
    <meta charset="utf-8" />
    <title>Feature Audit for {{repo name}}</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script type="module">
      import mermaid from "https://cdn.jsdelivr.net/npm/mermaid@11/dist/mermaid.esm.min.mjs";
      mermaid.initialize({ startOnLoad: true, theme: "neutral", securityLevel: "strict" });
    </script>
    <style>
      .seam { stroke-dasharray: 4 4; }
      .breach { stroke: #dc2626; }
      .guard { background: linear-gradient(135deg, #0f172a, #1e293b); }
      .code-defect { background-color: rgba(220, 38, 38, 0.12); border-left: 3px solid #dc2626; }
      .code-fix { background-color: rgba(16, 185, 129, 0.12); border-left: 3px solid #10b981; }
    </style>
  </head>
  <body class="bg-stone-50 text-slate-900 font-sans">
    <main class="max-w-5xl mx-auto px-6 py-12 space-y-12">
      <header>...</header>
      <section id="findings" class="space-y-10">...</section>
      <section id="top-priority">...</section>
    </main>
  </body>
</html>
```

## Header

Repo name, audit date, scoped features from `docs/features/INDEX.md`, and a compact visual legend: solid box = enforced contract, dashed line = trust or tenant boundary, red edge/highlight = bypass or failure path, dark box = missing guard or **query-level access** enforcement. Follow `<header>` directly with `#findings`.

## Finding card

Each finding is one `<article id="finding-N">` written in **ASD-STE100 Simplified Technical English** (treating canonical **Domain Glossary** nouns and **Persona** names from `docs/features/INDEX.md` as approved Technical Names), while keeping raw Drupal bundle names (`node.type.*`), class names, and route IDs in `Specs & Files`, diagram nodes, and code excerpts:

- **Title**: Short defect headline (e.g., *"Partner Organisation user rotates any Application credential"*, *"API Product catalog omits query-level node access grants"*).
- **Badge row** (classified per `SKILL.md`):
  1. **Severity & Confidence**: `Critical (Confirmed)` (`bg-red-100 text-red-900 border-red-300`), `High (Confirmed)` (`bg-amber-100 text-amber-900 border-amber-300`), `Medium (Likely)` (`bg-indigo-100 text-indigo-900 border-indigo-300`), `Speculative` (`bg-slate-100 text-slate-800 border-slate-300`).
  2. **Finding Class**: `Security` | `Bug / Logic Defect` | `Spec / Cross-Feature Discrepancy`.
  3. **CVSS v3.1 Badge (`Security` cards)**: Monospaced score and vector string (e.g., `CVSS 8.1 · CVSS:3.1/AV:N/AC:L/PR:L/UI:N/S:C/C:H/I:L/A:N`).
  4. **Target Verification Seam**: Seam badge from `SKILL.md` (or `Ideal: {E2E} → Fallback: {Functional|Kernel}`).
- **Specs & Files**: Monospaced list (`font-mono text-sm`) pairing `docs/features/{feature-slug}.md` section(s) with exact `file:line` references.
- **Visual Proof**: The centerpiece—select the pattern below that exposes the defect at a glance.
- **Defect**: One sentence stating the broken or bypassed contract.
- **Fix Direction**: One sentence stating the guard, **query-level access** hook, state constraint, or spec alignment required.
- **Impact / Blast Radius**: Short bullets (`<= 6 words each`) naming affected **Personas**, **Domain Glossary** nouns, and risk (e.g., *"Exposes Application secrets across tenants"*, *"Views listing leaks unpublished API Products"*, *"Silences audit events for SIEM Engineer"*).

## Visual medium patterns

### 1. Side-by-side Expected vs. Actual diagram (flows, state machines, SSO, cross-feature boundaries)

Two columns side by side (`grid-cols-1 md:grid-cols-2 gap-4`):

- **Left (`Spec / Expected Contract`)**: Intended flow, state transition guard (`stateDiagram-v2`), SSO handshake (`sequenceDiagram`), or access boundary from `docs/features/{feature-slug}.md`.
- **Right (`Actual Ground Truth / Bypass Path`)**: Executable behavior, styling the missing guard or breach edge in red (`stroke:#dc2626,stroke-width:2px`).

```html
<div class="grid grid-cols-1 md:grid-cols-2 gap-4">
  <div class="rounded-lg border border-slate-200 bg-white p-4">
    <div class="text-xs uppercase tracking-wider text-slate-500 mb-2">Spec Contract · Query-Level Access</div>
    <pre class="mermaid">
      flowchart LR
        V["Views / EntityQuery"] --&gt; NG[hook_node_grants]
        NG --&gt; NAR[node_access table]
        NAR --&gt; R[Scoped API Products]
    </pre>
  </div>
  <div class="rounded-lg border border-red-200 bg-white p-4">
    <div class="text-xs uppercase tracking-wider text-red-700 mb-2">Actual Ground Truth · Listing Bypass</div>
    <pre class="mermaid">
      flowchart LR
        V["Views / EntityQuery"] -.skips hook_node_access.-&gt; DB[(node_field_data)]
        DB -.leaks all tenants.-&gt; R[Unfiltered API Products]
        classDef breach stroke:#dc2626,stroke-width:2px;
        class V,DB,R breach
    </pre>
  </div>
</div>
```

### 2. Pinpoint annotated code excerpt (localized logic, missing query tags, cache contexts, conditionals)

Render a `<pre><code>` comparison with exact `file:line` headers, `.code-defect` on the buggy lines, and `.code-fix` on the required contract:

```html
<div class="rounded-lg border border-slate-200 bg-slate-950 text-slate-100 p-4 font-mono text-xs overflow-x-auto">
  <div class="text-slate-400 mb-2">web/modules/custom/example/src/Access/ProductAccess.php:42</div>
  <pre><code>  public function checkAccess(EntityInterface $entity, $operation, AccountInterface $account) {
<span class="code-defect block px-2">-   return AccessResult::allowedIf($this-&gt;matchesTenant($entity, $account)); // Missing user/tenant cache context!</span>
<span class="code-fix block px-2">+   return AccessResult::allowedIf($this-&gt;matchesTenant($entity, $account))-&gt;addCacheContexts(['user', 'headers:X-Organisation-Id']);</span>
  }</code></pre>
</div>
```

### 3. Hybrid (compact diagram + pinpoint snippet)

Pair a compact sequence or flow diagram showing how the request or event reaches the **seam** with the 5–10 lines of code where the check fails.

## Top priority section (`#top-priority`)

One prominent card at the bottom of the report naming the #1 finding to remediate first, a one-sentence **ASD-STE100** justification grounded in blast radius and exploitability, and an anchor link (`#finding-1`) back to its card.
