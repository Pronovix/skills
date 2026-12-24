# Lenses

Reference for Step 2 of [`drupal-spec-feature`](SKILL.md): how to inspect the feature's sliced inventory across four lenses, either with parallel sub-agents or inline one slice at a time.

## Slices

Write each active slice to `{temp}`:

```bash
php {skill-dir}/scripts/slice.php {slice options} --slice={slice} < {temp}/inventory.json > {temp}/slice-{slice}.json
```

`{slice options}` are `--index={index}`, `--feature={feature}`, and `--state={state}` (when present) from Step 1.

Start the `access` sub-agent first at the strongest tier so a harness with a parallel limit does not queue it behind `presentation`, `domain`, or `tests`.

### Access (`access`, strongest tier)

- **Owns**: `roles`, `custom_permissions`, `custom_access_checks`, `altered_access_routes`, `storage_audit`, `config_overridden`, and `governance` (`config_ignore`, `config_splits`, `config_drift`, `excluded_hits`).
- **Skip when**: all owned lists and `config_overridden` are empty.
- **Reading rules**: cite slice facts first; read PHP only for `custom_access_checks`, `altered_access_routes`, `storage_audit` (such as `node_access` or query-level grants), and role or tenant resolution in the owning extension's folder. Label every `config_overridden` finding as environment-specific (`environment_specific: true`).
- **Handoffs**: record route UI, form, or view entry-point behavior under `presentation`; record entity or bundle storage hooks, service contracts, or `config_overridden` domain-logic impacts under `domain`.

### Presentation (`presentation`, mid-tier)

- **Owns**: `routes`, `controllers_and_forms`, `views`, `blocks`, `libraries`, `templates`, `theme_files`, `theme_hooks`, and `package_json`.
- **Skip when**: all owned lists are empty.
- **Reading rules**: cite slice facts first; read controller, form, block, template, theme, or `package.json` files only when routes, views, or libraries in the slice leave user-facing flow or frontend bundle behavior unclear.
- **Handoffs**: record services, entities, bundles, or integrations invoked by presentation code under `domain`; record permission checks, access logic, or tenant checks spotted in controllers, forms, or views under `access`.

### Domain (`domain` or `domain:{n}`, mid-tier)

- **Owns**: `extensions`, `services`, `plugins`, `hooks`, `hook_candidates`, `event_listeners`, `entities`, `bundles`, `workflows`, `search_api_indexes`, `contrib`, `configs`, `sibling_overlaps`, and `owner_features`, plus external APIs, IdPs, webhooks, queues, secret stores, and telemetry channels. When `counts.domain_batches > 1`, dispatch one sub-agent per batch `domain:1`..`domain:{n}`.
- **Skip when**: `counts.domain_batches` is `0` and `in_scope.configs`, `in_scope.services`, `in_scope.plugins`, `in_scope.hooks`, and `hook_candidates` are all empty.
- **Reading rules**: cite slice facts first; run targeted code searches in each in-scope custom extension folder for **bundle IDs** (disguised entities), **service IDs**, **lifecycles** (PHP enums, state fields, and their transition sites), **frontend settings** (`drupalSettings` or `page_attachments`), **logger channels** (InfoSec or audit telemetry), external HTTP clients, webhooks, queues, and secret stores. When `warnings` is non-empty, check each in-scope custom extension for each warning's **search folder** (`src/{subdir}` from `subdir`, or `src/Plugin/` when `subdir` is `null`): search only inside search folders that exist for plugins of those managers (matching each manager's plugin attribute or annotation), record any discovered plugin as `{file}:{line}` evidence on the owning `extension:{name}` item, and list each checked extension name in `plugin_search`. Read only the files those matches name, plus the `*.services.yml`, event subscriber, and hook files that give the order of each in-scope event subscriber, service decorator, and hook. Record that order: the priority in `getSubscribedEvents()`, `decorates` and `decoration_priority` in `*.services.yml`, and hook order attributes or `hook_module_implements_alter`. When `configs` need deeper inspection, read `{config_sync}/{name}.yml` if `drupal.config_sync` is set, or run `{drush} config:get {name}` read-only if `drupal.config_sync` is `null`. Record each lifecycle with three or more states (`workflows`, list-field `allowed_values`, or a PHP enum or state field in custom code) as a `lifecycle:{name}` item. When code enforces its transitions, list every transition in `capability` as `{from} → {to} on {trigger}`, and cite in `evidence` the `workflows` transition or the `{file}:{line}` of the transition site or guard for each transition. When no code enforces the transitions (for example, a list field with only `allowed_values`), set `capability` to the value set only.
- **Handoffs**: record route or UI entry points and `drupalSettings` under `presentation`; record permission checks, custom access logic, tenant resolution, or audit telemetry governance controls under `access`.

### Tests (`tests`, mid-tier)

- **Owns**: `extension_tests` and `site_tests`, plus untested behavioral paths across the feature.
- **Skip when**: `extension_tests` and `site_tests` are both empty.
- **Reading rules**: cite slice facts first; read test files only as needed to classify the verification seam (`Unit`, `Kernel`, `Functional`, `FunctionalJavascript`, `E2E`) and identify untested behavioral paths.
- **Handoffs**: record tested or untested behavioral paths that clarify contracts owned by `presentation`, `domain`, or `access` under the owning lens.

## Brief

Give each sub-agent:

- Its slice file path, lens name, absolute paths of the project root and Drupal root (the folder of `index.php`, for example `web/`), `{drush}`, `drupal.config_sync` from `{temp}/summary.json`, and (for `domain` / `domain:{n}` slices when `warnings` is non-empty) the `warnings` list from `{temp}/summary.json`. Each `path` in the slice is relative to the Drupal root.
- The reading and handoff rules for its lens from [Slices](#slices).
- The relevant [Reference](SKILL.md#reference) rubrics (`Disguised entities`, `Intent, drift, and sediment`, `Personas`, `Verification seams`).
- **Claims to verify**: every relevant claim from `{index}`, any existing `docs/features/{feature-slug}.md`, in-repo `README`s, and external inputs.
- **Output contract**: return one JSON object and nothing else:

```json
{
  "lens": "domain:1",
  "items": [
    {
      "key": "extension:acme_api",
      "capability": "What the artifact does in the feature (one sentence; for lifecycle:{name}, the transition list or the value set).",
      "evidence": ["inventory:extensions/acme_api/services/acme_api.client", "web/modules/custom/acme_api/src/Client.php:42"],
      "unmapped": false,
      "environment_specific": false,
      "claims": [
        {"claim": "Text from INDEX.md, existing spec, README, or external input", "verdict": "confirmed"}
      ]
    }
  ],
  "handoffs": [
    {"target_lens": "access", "key": "service:acme_api.client", "fact": "Logs InfoSec audit events to channel acme_audit."}
  ],
  "plugin_search": ["acme_api"]
}
```

Use `inventory:{part}/{name}/{field}/{value}` for slice evidence and `{file}:{line}` (relative to project root) for file evidence. Set `verdict` to `confirmed`, `contradicted`, or `not_found`. Set `unmapped: true` for artifacts missed by an existing spec or catalog footprint, and `environment_specific: true` for `config_overridden` findings. Include `plugin_search` on `domain` / `domain:{n}` slices (empty when `warnings` is empty).

## Inline fallback and merge

- **Inline sequential fallback**: when the harness lacks sub-agents or the feature is small (`counts.domain_batches <= 1` and at most 10 total items in `in_scope`), inspect the active slices yourself one at a time using the same reading, handoff, evidence, and verdict rules.
- **Merge and retry**: verify every returned item has a `key`, at least one `evidence` entry, and a verdict (`confirmed`, `contradicted`, or `not_found`) for each claim in its brief, and (when `warnings` is non-empty) that `plugin_search` lists every in-scope custom extension in each `domain` / `domain:{n}` slice. Promote any cross-lens facts to `handoffs` and attach each handoff to its owning lens findings. When a sub-agent fails or omits items from its slice, rerun it for the missing items one model tier up; if it already ran at the strongest tier, inspect those items yourself or report the gap to the user.

**Completion criterion**: every active slice has returned valid JSON items with evidence and claim verdicts; every baseline claim has a verdict; when `warnings` is non-empty, `plugin_search` lists every in-scope custom extension in each `domain` / `domain:{n}` slice; `config_overridden` findings are labeled environment-specific; unmapped artifacts are flagged; cross-lens handoffs are attached to their owning lens findings; and any missing items have been retried or resolved.
