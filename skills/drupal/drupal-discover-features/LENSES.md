# Lenses

Reference for Step 2 of [`drupal-discover-features`](SKILL.md): how to give the inspection of the inventory to parallel sub-agents, one lens or batch each.

## Slices

Each sub-agent gets one slice of the inventory, not the full inventory. A slice holds every item of its lens; the sub-agent inspects only the frontier items in it. Emit every slice for the current `--scope` to `{temp}/slices` in one pass:

```bash
php {skill-dir}/scripts/frontier.php {frontier options} --slices-dir={temp}/slices < {inventory}
```

`{frontier options}` are the `--index`, `--state`, `--scope`, and `--batch-size` options of Step 1, unchanged: the batch numbers come from them. It writes one slice for each batch in `batches.code` and `batches.contrib`, plus `access` and `data` when they have items in `--scope`, and prints the path of each slice file.

| Lens | Slice | Owns | Model tier |
| --- | --- | --- | --- |
| **Code and integrations** | `code:{n}`, one sub-agent for each batch in `batches.code` | The `extension:` items of the batch: their routes, hooks, event listeners, plugins, services, and `config_entities`, and the external API clients, webhooks, queues, auth providers, telemetry, and secret stores in that code. | Mid-tier |
| **Contrib modules** | `contrib:{n}`, one sub-agent for each batch in `batches.contrib` | The `contrib:` items of the batch: their `config_entities`, `configs` (`modified` and `custom`), and `access` participants. | Mid-tier |
| **Data model and workflows** | `data` | The `bundle:` and `workflow:` items: entity types, bundles and their fields, workflows, and `core_config_entities`. | Mid-tier |
| **Access and governance** | `access` | The `role:` items (`user_role` and non-core permission-bearing config entities), the access requirements of custom routes (including custom access checker classes), and `contrib_access` participants. | Strongest |

Start the `access` sub-agent first. It uses the strongest tier and takes the most time, so a harness that limits parallel sub-agents does not hold it behind the `code:{n}`, `contrib:{n}`, and `data` slices.

Each item has one owner, the lens that returns its record. A sub-agent that finds a fact about an item of another lens puts it in `handoffs`, and does not inspect that item. The access lens records its findings about a route under `handoffs` for the `extension:` item that owns the route, and its findings about `contrib_access` under `handoffs` for the `contrib:` item that owns it. The code lens records each bundle that custom code reads or changes under `handoffs` for that `bundle:` item: the data lens needs it for the disguised entity rubric. The code and contrib lenses record each auth provider, claim mapping, or access condition that splits a role into context-resolved personas under `handoffs` for that `role:` item (`role:authenticated` when no narrower role applies).

## Brief

Give each sub-agent:

- The path of its slice file (from the paths that the command in [Slices](#slices) prints), the lens, the absolute paths of the project root and the Drupal root (the folder of `index.php`, for example `web/`), `{drush}` (for targeted read-only config lookups when `drupal.config_sync` is `null`), `drupal.config_sync` from `{frontier}`, and (for `code:{n}` slices when `warnings` is non-empty) the `warnings` list from `{frontier}`. Each `path` in the slice is relative to the Drupal root.
- The rule for reading: the slice facts are the primary evidence. Cite them, and open a file only to answer a question that the facts cannot answer. The routes, services, and roles in the slice replace their `*.routing.yml`, `*.services.yml`, and role config files.
  - The code lens does one or two targeted searches in each extension folder (for example, for entity storage calls, HTTP clients, `drupalSettings`/`page_attachments`, logger channels, or secret-store calls). When `warnings` is non-empty, it also checks each frontier custom extension for each warning's **search folder** (`src/{subdir}` from `subdir`, or `src/Plugin/` when `subdir` is `null`): it searches only inside search folders that exist for plugins of those managers (matching each manager's plugin attribute or annotation), cites any discovered plugin in `evidence` on that `extension:` item, and lists each checked extension name in `plugin_search`. Then it reads only the files that the matches name.
  - The access lens reads PHP only for `_custom_access` callbacks, custom access checker classes, and `contrib_access` participants in the folder of their extension.
  - The contrib lens inspects each project's `config_entities`, `configs` (`modified` and `custom`), `config_ignore`, and `access` in the slice. When `config_ignore` is non-empty, treat the project as production-managed and cite the matched patterns in `evidence`. When a `modified` or `custom` config or a `config_entities` entry needs deeper inspection, read `{config_sync}/{name}.yml` when `drupal.config_sync` is set, or run `{drush} config:get {name}` as a targeted read-only fallback when `drupal.config_sync` is `null` (and check site `services.yml` when no config file exists).
  - The data lens inspects `entity_types`, `bundles`, `workflows`, and `core_config_entities` in the slice, reading `{config_sync}/{name}.yml` (or `{drush} config:get {name}` when `drupal.config_sync` is `null`) only for non-default `core_config_entities` that need deeper inspection, where `{name}` is the entity's config name (for example `views.view.{id}`).
- The [**Personas**](SKILL.md#personas) and [**Value loops**](SKILL.md#value-loops) rubrics for every lens, plus the [**Disguised entities**](SKILL.md#disguised-entities) rubric for the data lens.
- The `handoffs` rules for its lens from [Slices](#slices).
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
  "handoffs": [{"key": "bundle:node.api_product", "fact": "acme_api reads field_external_id in a presave hook."}],
  "plugin_search": ["acme_api"]
}
```

`key` is the item key of `frontier.php`. An inventory evidence entry is `inventory:{part}/{name}/{field}/{value}`: the top-level part of the slice, the `name`, `project`, or `id` of the entry, its field, and the value. A file entry is `{file}:{line}`, with the file path from the project root. A sub-agent that inspects a route, a field, or a permission records it under the key of the item that owns it. Include `plugin_search` on `code:{n}` slices (empty when `warnings` is empty).

## Merge

When every sub-agent is done, check that each returned item has a `key` from its slice, a `candidate`, and at least one `evidence` entry, and (when `warnings` is non-empty) that `plugin_search` lists every frontier custom extension in each `code:{n}` slice. Scan every returned record for cross-lens facts matching [Slices](#slices) and promote them to `handoffs`. Attach each `handoffs` fact to the item it names, or carry it with its target key into Step 3 when that item is outside the frontier. When a sub-agent failed, or misses frontier items of its slice, run it again for those items one tier up. When it already ran at the strongest tier, inspect those items yourself, or report the gap to the user.

**Completion criterion**: every item of the frontier has a returned record with evidence; when `warnings` is non-empty, `plugin_search` lists every frontier custom extension in each `code:{n}` slice; and every cross-lens fact under [Slices](#slices) (returned in `handoffs` or present in a returned record) is attached to its target item or carried with its target key into Step 3.
