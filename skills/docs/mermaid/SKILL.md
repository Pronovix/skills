---
name: mermaid
description: Mermaid diagrams in Markdown and HTML files. Use when writing, editing, fixing, or validating a Mermaid block.
compatibility: Requires Node.js ^22.22.2, ^24.15.0, or >=26 and npm; needs internet access on first run to populate the isolated validator cache.
---

Author valid Mermaid diagrams and verify every Mermaid block in Markdown and HTML files using official `mermaid.parse()`.

`{skill-dir}` is the folder of this `SKILL.md`.

## Steps

### 1. Author or edit the Mermaid blocks

The **target files** are the files you wrote or edited, plus any files the user named. When the task only validates or fixes existing diagrams, go to Step 2.

Write each diagram following the [Authoring rules](#authoring-rules).

**Completion criterion**: every Mermaid block you wrote or edited in the target files follows the [Authoring rules](#authoring-rules), or Step 1 was skipped for a validate/fix-only task.

### 2. Resolve the validator

Select the validator in order:

1. **Repository check**: Use the project's own Mermaid check (such as a `package.json` script, Makefile target, or lint command) when the user's repository provides one.
2. **Bundled validator**: Otherwise, resolve `{node}` (from an explicit option, then `node` on `PATH`) and use the bundled validator (Step 3).
3. **Unverified fallback**: When neither a repository check nor a Node.js runtime that matches the `compatibility` field is available, report the diagrams as **unverified** and state why (or ask the user how to run Node.js in their environment).

**Completion criterion**: one validator command is bound, or the user has been told explicitly that the diagrams are **unverified** and why.

### 3. Validate and fix until green

When Step 2 bound the bundled validator, run it against every target Markdown (`.md`) and HTML (`.html`, `.htm`) file (pass `--help` for options):

```bash
{node} {skill-dir}/scripts/validate-mermaid.mjs {file...}
```

When Step 2 selected a repository check, run that command instead.

The first run of the bundled script installs pinned `mermaid` and `jsdom` with `npm` into a per-user temporary cache and needs network access. When the script cannot prepare that cache, report the diagrams as **unverified** and state why (Step 2, item 3).

When any block fails, fix each reported block using the [Authoring rules](#authoring-rules), then re-run the validator until it goes **green** (exits `0`).

**Completion criterion**: the bound validator is **green** (exited `0`) and its per-file block count matches the number of Mermaid blocks in each target file, or the validator could not run and the diagrams were reported as **unverified**.

## Authoring rules

- **Wrappers**: In Markdown, wrap each diagram in a closed ```` ```mermaid ```` or `~~~mermaid` fence. In HTML, wrap each diagram in `<pre class="mermaid">...</pre>` and entity-encode `<`, `>`, and `&` (`&lt;`, `&gt;`, `&amp;`) so arrows such as `--&gt;` and `-&gt;&gt;` survive HTML parsing.
- **Diagram headers**: Begin each diagram with an explicit header on the first non-comment line (such as `flowchart TD` or `flowchart LR`, `stateDiagram-v2`, `sequenceDiagram`, `erDiagram`, `classDiagram`); prefer `flowchart` over `graph` and `stateDiagram-v2` over `stateDiagram`. Place optional YAML frontmatter (`---` ... `---`) or `%%` comments above the header.
- **`stateDiagram-v2` transition labels**: Use unquoted, single-clause labels after `:` (for example `Draft --> Published: publish when approved`). Keep colons, brackets, braces, semicolons, and Markdown formatting out of transition labels, and declare descriptive state names with `state "Display label" as state_id`.
- **`sequenceDiagram` message labels**: Use plain-text labels after `:` (for example `Client->>API: POST /orders with payload`). Keep semicolons, raw HTML tags, and bare `#` (Mermaid reads `#...;` as an entity code) out of message text, and alias participants with spaces or punctuation via `participant api as Order API`.
- **Quoting and escaping**: Use ASCII alphanumeric and underscore node IDs (`node_id`). Wrap any `flowchart` node or edge label that contains punctuation (`(`, `)`, `[`, `]`, `{`, `}`, `:`, `;`, `/`, `#`, `<`, `>`, `&`) or reserved keywords (`end`) in double quotes (for example `A["Validate input (strict)"] -->|"yes / valid"| B["Save record"]`), and escape literal double quotes inside quoted labels as `#quot;`.
