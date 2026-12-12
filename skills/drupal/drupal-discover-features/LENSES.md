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
| **Code and integrations** | `code:{n}`, one sub-agent for each batch | The `extension:` items of the batch: their routes, hooks, event listeners, plugins, and services, and the external API clients, webhooks, queues, auth providers, telemetry, and secret stores in that code. | Mid-tier |
| **Data model and workflows** | `data` | The `bundle:`, `workflow:`, and `contrib:` items: entity types, bundles and their fields, workflows, and contrib projects. | Mid-tier |
| **Access and governance** | `access` | The `role:` items, and the access requirements of custom routes, including custom access checker classes. | Strongest |

Start the `access` sub-agent first. It uses the strongest tier and takes the most time, so a harness that limits parallel sub-agents does not hold it behind the `code:{n}` slices.

Each item has one owner, the lens that returns its record. A sub-agent that finds a fact about an item of another lens puts it in `handoffs`, and does not inspect that item. The access lens records its findings about a route under `handoffs` for the `extension:` item that owns the route. The code lens records each bundle that custom code reads or changes under `handoffs` for that `bundle:` item: the data lens needs it for the disguised entity rubric.

## Brief

Give each sub-agent:

- The path of its slice file, the lens, the absolute paths of the project root and the Drupal root (the folder of `index.php`, for example `web/`), and `drupal.config_sync` from `{frontier}`. Each `path` in the slice is relative to the Drupal root.
- The rule for reading: the slice facts are the primary evidence. Cite them, and open a file only to answer a question that the facts cannot answer. The routes, services, and roles in the slice replace their `*.routing.yml`, `*.services.yml`, and `user.role.*` files.
  - The code lens does one or two targeted searches in each extension folder (for example, for entity storage calls, HTTP clients, `drupalSettings`/`page_attachments`, logger channels, or secret-store calls). Then it reads only the files that the matches name.
  - The access lens reads PHP only for `_custom_access` callbacks and custom access checker classes, in the folder of their extension.
  - The data lens reads contrib projects through their facts in the slice and, when `config_sync` is set, their exported config, comparing `{config_sync}/{extension}.*.yml` against `config/install/` in each extension folder (and checking site `services.yml` when `config_sync` has no file) to tell policy-configured projects from defaults.
- The [**Personas**](SKILL.md#personas) and [**Value loops**](SKILL.md#value-loops) rubrics for every lens, plus the [**Disguised entities**](SKILL.md#disguised-entities) rubric for the data lens.
- The frontier item keys that its lens owns: it inspects these items only.
- The claims to verify: the lines of the catalog that name an item of the slice, when the catalog exists.
- The output: one JSON object, and nothing else.

```json
{
  "lens": "code:1",
  "items": [
    {
      "key": "extension:acme_api",
      "capability": "One sentence: what the item does for a persona or external system, in business words.",
      "candidate": "value_loop | glossary | persona | plumbing | brochureware | sediment | drift",
      "evidence": ["inventory:custom/acme_api/hooks/node_access", "web/modules/custom/acme_api/src/Hook/NodeHooks.php:12"],
      "claims": [{"claim": "The INDEX.md text", "verdict": "confirmed | contradicted | not_found"}]
    }
  ],
  "handoffs": [{"key": "bundle:node.api_product", "fact": "acme_api reads field_external_id in a presave hook."}]
}
```

`key` is the item key of `frontier.php`. An inventory evidence entry is `inventory:{part}/{name}/{field}/{value}`: the top-level part of the slice, the `name` or `id` of the entry, its field, and the value. A file entry is `{file}:{line}`, with the file path from the project root. A sub-agent that inspects a route, a field, or a permission records it under the key of the item that owns it.

## Merge

When every sub-agent is done, check that each returned item has a `key` from its slice, a `candidate`, and at least one `evidence` entry. Give each `handoffs` fact to the item that it names. When a sub-agent failed, or misses frontier items of its slice, run it again for those items one tier up. When it already ran at the strongest tier, inspect those items yourself, or report the gap to the user.

**Completion criterion**: every item of the frontier has a returned record with evidence, and every `handoffs` fact is attached to an item.
