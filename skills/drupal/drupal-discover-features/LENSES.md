# Lenses

Reference for Step 2 of [`drupal-discover-features`](SKILL.md): how to give the inspection of the inventory to parallel sub-agents, one lens or batch each.

## Slices

Each sub-agent gets one slice of the inventory, not the full inventory. A slice holds every item of its lens; the sub-agent inspects only the frontier items in it. Skip a lens that has no frontier item, and the `code:{n}` slices when `batches` is empty. Write each slice to your temporary folder, outside the repository:

```bash
php {skill-dir}/scripts/frontier.php {frontier options} --slice={slice} < {inventory} > {slice-file}
```

`{frontier options}` are the `--index`, `--state`, `--scope`, and `--batch-size` options of Step 1, unchanged: the batch numbers come from them.

| Lens | Slice | Owns | Model tier |
| --- | --- | --- | --- |
| **Code and integrations** | `code:{n}`, one sub-agent for each batch | The `extension:` items of the batch: their routes, hooks, event listeners, plugins, and services, and the external API clients, webhooks, queues, and auth providers in that code. | Mid-tier |
| **Data model and workflows** | `data` | The `bundle:`, `workflow:`, and `contrib:` items: entity types, bundles and their fields, and workflows. | Mid-tier |
| **Access and governance** | `access` | The `role:` items, and the access requirements of custom routes, including custom access checker classes. | Strongest |

Each item has one owner, the lens that returns its record. A sub-agent that finds a fact about an item of another lens puts it in `handoffs`, and does not inspect that item. The access lens records its findings about a route under `handoffs` for the `extension:` item that owns the route. The code lens records each bundle that custom code reads or changes under `handoffs` for that `bundle:` item: the data lens needs it for the disguised entity rubric.

## Brief

Give each sub-agent:

- The path of its slice file, the lens, and the absolute path of the project root.
- The rule for reading: the slice names every item that the sub-agent inspects. Open a file only when it belongs to a named item: its class files, its `*.routing.yml` or `*.services.yml`, its config in config sync. Read contrib projects through their facts in the slice and their exported config; read PHP source only in the custom extensions.
- The **disguised entity** rubric of [`SKILL.md`](SKILL.md#disguised-entities), for the data lens.
- The frontier item keys that its lens owns: it inspects these items only.
- The claims to verify: the lines of the catalog that name an item of the slice, when the catalog exists.
- The output: one JSON object, and nothing else.

```json
{
  "lens": "code:1",
  "items": [
    {
      "key": "extension:acme_api",
      "capability": "One sentence: what the item does for a user, in business words.",
      "candidate": "value_loop | glossary | persona | plumbing | brochureware | sediment | drift",
      "evidence": ["web/modules/custom/acme_api/src/Hook/NodeHooks.php:12"],
      "claims": [{"claim": "The INDEX.md text", "verdict": "confirmed | contradicted | not_found"}]
    }
  ],
  "handoffs": [{"key": "bundle:node.api_product", "fact": "acme_api reads field_external_id in a presave hook."}]
}
```

`key` is the item key of `frontier.php`. A sub-agent that inspects a route, a field, or a permission records it under the key of the item that owns it.

## Merge

When every sub-agent is done, check that each returned item has a `key` from its slice, a `candidate`, and at least one `evidence` entry. Give each `handoffs` fact to the item that it names. When a sub-agent failed, or misses frontier items of its slice, run it again for those items one tier up. When it already ran at the strongest tier, inspect those items yourself, or report the gap to the user.

**Completion criterion**: every item of the frontier has a returned record with evidence, and every `handoffs` fact is attached to an item.
