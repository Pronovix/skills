---
name: drupal-oop-hooks
description: "Convert Drupal procedural hooks to #[Hook] classes. Use when migrating .module or .inc runtime hooks to src/Hook, replacing hook_module_implements_alter with ordering attributes, or auditing an OOP hook conversion diff."
---

Convert Drupal procedural runtime hooks to object-oriented `#[Hook]` classes.

- **Audit only**: When asked to review an existing OOP hook conversion, run [`review-checklist.md`](review-checklist.md) directly.
- **Convert**: Work on a **single module** (`<module_path>`: one `<module>.info.yml` directory, excluding any nested `*.info.yml` submodules). When multiple modules or submodules are requested, isolate each module across a fresh sub-agent context (or complete Steps 1–4 for one module and stop before loading the next into context).

## Steps

### 1. Inspect the single module and settle prerequisites

Read files only inside `<module_path>` (excluding child submodule directories), using repository-wide `rg` solely to find external callers of `<module_path>` symbols:

1. **Detect the core floor** from `<module>.info.yml` (`core_version_requirement`) and root `composer.json` (see [Core floor modes](#core-floor-modes)): **Clean OOP** (Drupal 11.1+; 11.2+ for theme/preprocess hooks) or **Legacy-shim** (Drupal 10.3–11.0).
2. **Inventory every hook, callback, and caller** in `<module_path>` (`*.module`, `*.inc`, `*.install`, `src/`, `<module>.services.yml`) plus external callers via `rg`:
    - Runtime hooks to convert to `#[Hook]`.
    - Hooks and callbacks that stay procedural (see [Procedural-only hooks and callbacks](#procedural-only-hooks-and-callbacks)).
    - `hook_module_implements_alter()` implementations to replace with ordering attributes.
    - Module services called by the procedural hooks and all cross-module or non-hook callers.
3. **Resolve pass-through service scope**: When procedural hooks delegate to module services and the user has not chosen a policy, ask the user to pick one:
    1. **Unwrap internal pass-throughs (Recommended)**: Inline and delete pass-through service methods/classes that have zero non-hook, cross-module, or public API callers; keep and inject reusable domain services.
    2. **Keep existing services**: Move `.module` / `.inc` bodies into `src/Hook/*` and inject the existing services via constructor DI.
    3. **Consolidate into `src/Hook/*`**: Move hook-specific implementation logic out of module services into the `Hook` classes and update callers and tests.

Done when: every hook and callback in the module is classified (`convert`, `keep procedural`, or `ordering attribute`), the core floor mode is identified, and any pass-through service policy is confirmed.

### 2. Convert and group hooks mechanically

Create PSR-4 hook classes under `src/Hook/` in namespace `Drupal\<module>\Hook`:

1. **Group by responsibility**: Match any existing `src/Hook/` naming convention in the repository, or follow [Hook class grouping](#hook-class-grouping).
2. **Inject dependencies via constructor property promotion** using interface/class type-hints for autowiring.
3. **Transplant bodies verbatim**: Copy each procedural body into its hook class method (using `#[Hook('hook_name')]` in Clean OOP, or an unannotated public method in Legacy-shim), changing only static container lookups (`\Drupal::service()`, `\Drupal::entityTypeManager()`, etc.) to injected properties and internal calls. Preserve parameter signatures (including `&` pass-by-reference markers), return values, control flow, `@var` annotations, and inline rationale comments. Use concise `Implements hook_FOO().` docblocks.
4. **Migrate hook ordering**: In Clean OOP, replace `hook_module_implements_alter()` with `order:` on `#[Hook]`, `#[ReorderHook]`, or `#[RemoveHook]` (see [Hook ordering attributes](#hook-ordering-attributes)); in Legacy-shim, retain procedural ordering.
5. **Update callbacks**: Repoint `#submit`, `#validate`, `#process`, `#pre_render`, and `#after_build` callbacks from converted `.module` functions to `[HookClass::class, 'methodName']` (or `'service_id:methodName'`) wherever Drupal supports class/service callables.
6. **Update `.module` and `<module>.services.yml`** according to [Core floor modes](#core-floor-modes).

Done when: every target runtime hook lives under `src/Hook/` (with `#[Hook]` attributes in Clean OOP or unannotated service methods in Legacy-shim), all callbacks and callers pointing to removed functions are updated, and `.module` / `<module>.services.yml` match the core floor mode.

### 3. Verify with project QA and existing tests

1. Format modified files with the project's code beautifier (`phpcbf` or equivalent), then run the project's linter (`phpcs`) and static analyzer (`phpstan`).
2. Rebuild Drupal caches if a live environment is available, then run the module's existing Unit, Kernel, and Functional tests.
3. Keep all existing tests, test names, and assertions intact; edit a test only to update a direct call to a removed procedural hook function so it invokes the new `Hook` class method.

Done when: formatting, linting, static analysis, and all existing covering tests pass with `0` errors.

### 4. Audit the diff

Load [`review-checklist.md`](review-checklist.md) and audit the module's `git diff` (dispatching a read-only sub-agent when supported, or running a dedicated read-only pass yourself).

If the audit uncovers logic rewrites, convoluted class hierarchies, lost comments, or broken service/test contracts, revert `<module_path>` cleanly (`git checkout -- <module_path>` and remove untracked files) and redo Step 2 from scratch rather than patching over drift.

Done when: the module passes [`review-checklist.md`](review-checklist.md) with `PASS` and zero unresolved findings.

---

## Reference

### Core floor modes

- **Clean OOP (Drupal 11.1+; 11.2+ for theme/preprocess hooks)**:
    - Delete converted procedural functions.
    - When zero procedural hooks, callbacks, or `module_load_include` targets remain in `<module>.module`, delete `<module>.module` and set `<module>.skip_procedural_hook_scan: true` in `<module>.services.yml` (creating it if needed):

        ```yaml
        parameters:
          <module>.skip_procedural_hook_scan: true
        ```

    - When any procedural runtime hook or callback remains in `*.module` or `*.inc`, keep `<module>.module` and omit `skip_procedural_hook_scan`.
- **Legacy-shim (Drupal 10.3–11.0)**:
    - Author `src/Hook/` classes as plain PHP service classes with unannotated public methods (hook attribute classes require Drupal 11.1+ core).
    - Register `Drupal\<module>\Hook\` services in `<module>.services.yml`.
    - Keep each procedural function in `<module>.module`, delegating its body to `\Drupal::service(HookClass::class)->method(...)`.

### Hook class grouping

Follow existing `src/Hook/` naming in the repository (`<ModuleCamel>FormHooks` vs. `FormHooks`).

- **Small modules ($\le 3$ hooks with shared dependencies)**: Single `<ModuleCamel>Hooks` class (`src/Hook/<ModuleCamel>Hooks.php`).
- **Larger modules or distinct dependency trees**: Split by hook family so heavy dependencies instantiate only when their family runs:
    - `<ModuleCamel>Hooks`: hooks defined by the module itself (`<module>_*`).
    - `<ModuleCamel>FormHooks`: `form_alter`, `form_*_alter`, and form callbacks.
    - `<ModuleCamel>EntityHooks`: `entity_*` and `<entity_type>_*` lifecycle, access, and storage hooks.
    - `<ModuleCamel>FieldHooks`: `field_*` and `field_ui_*` hooks.
    - `<ModuleCamel>ThemeHooks`: `theme`, `theme_suggestions_*`, `preprocess_*` (11.2+ only), and theme alters.
    - `<ModuleCamel>ViewsHooks`: `views_*` hooks.
    - `<ModuleCamel>HelpHooks`: `help` and `help_section_info_alter`.
    - `<ModuleCamel>PageHooks`: `page_attachments*`, `page_top`, `page_bottom`.
    - `<ModuleCamel><Contrib>Hooks`: hooks targeting an optional contrib module (e.g., `TokenHooks`, `PathautoHooks`, `JsonapiHooks`).

### Procedural-only hooks and callbacks

Keep these in their procedural files (`*.install`, `*.post_update.php`, `*.deploy.php`, `*.module`, `*.inc`):

- **Install, update, and schema hooks (`*.install`, `*.post_update.php`)**: `hook_install()`, `hook_uninstall()`, `hook_schema()`, `hook_requirements()`, `hook_update_N()`, `hook_update_last_removed()`, `hook_post_update_NAME()`.
- **Preprocess and template functions on Drupal < 11.2**: `template_preprocess_*()` and `hook_preprocess_*()`.
- **Meta hooks**: `hook_hook_info()`; in Clean OOP, replace `hook_module_implements_alter()` with ordering attributes and delete the procedural function (retain procedural in Legacy-shim).
- **String-only callbacks**: Batch callbacks, `hook_theme()` `function` callbacks, or third-party registrations that require a global function name or explicit file include.

### Hook ordering attributes

```php
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Attribute\RemoveHook;
use Drupal\Core\Hook\Attribute\ReorderHook;
use Drupal\Core\Hook\Order\Order;
use Drupal\Core\Hook\Order\OrderAfter;
use Drupal\Core\Hook\Order\OrderBefore;

// 1. Order this module's own hook implementation First or Last:
#[Hook('form_alter', order: Order::Last)]
public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {}

// 2. Order relative to other module(s) or a specific class/method:
#[Hook('entity_presave', order: new OrderAfter(['other_module']))]
public function entityPresave(EntityInterface $entity): void {}

// 3. Reorder or remove another module's hook implementation:
#[ReorderHook('form_alter', class: OtherModuleFormHooks::class, method: 'formAlter', order: Order::First)]
#[RemoveHook('form_alter', class: OtherModuleFormHooks::class, method: 'formAlter')]
```
