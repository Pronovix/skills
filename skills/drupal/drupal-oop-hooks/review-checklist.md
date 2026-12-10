# OOP Hook Conversion Review Checklist

Audit a Drupal procedural-to-OOP hook conversion against its base ref (`<base_ref>`, e.g., target branch or `HEAD`) while leaving the working tree untouched.

## 1. Capture the diff state

Inspect tracked diffs and untracked files under `<module_path>`:

```bash
git status --short
git diff --name-status <base_ref> -- <module_path>
git diff --check <base_ref> -- <module_path>
git ls-files --others --exclude-standard -- <module_path>
git diff <base_ref> -- <module_path>
```

Read every untracked file under `<module_path>` (such as new `src/Hook/*.php` or `<module>.services.yml` files) alongside `git diff <base_ref> -- <module_path>`.

Done when: every modified, deleted, and untracked file under `<module_path>` has been read in full.

## 2. Check conversion rules line-by-line

Verify every converted hook, callback, service, and config file against the pre-conversion code:

1. **Hook coverage & ordering**:
    - Every converted procedural runtime hook has a matching method in `Drupal\<module>\Hook\*` (`#[Hook('hook_name')]` in Clean OOP; unannotated service method in Legacy-shim).
    - In Clean OOP, `hook_module_implements_alter()` is migrated to `order:`, `#[ReorderHook]`, or `#[RemoveHook]` and deleted from `.module`; in Legacy-shim, procedural ordering is preserved.
2. **Verbatim body & signature**:
    - Parameter types, `&` pass-by-reference markers, default values, and return types match the original hook contract.
    - Method bodies preserve control flow, array mutations, return values, `@var` annotations, and inline rationale comments verbatim, changing only static `\Drupal::` lookups and internal calls.
3. **DI & service boundaries**:
    - Hook classes use constructor DI and autowiring with zero new `\Drupal::` static service lookups, grouped cleanly by responsibility.
    - For any inlined and deleted pass-through service or interface, repository-wide search (`rg`) confirms zero remaining references to its service ID, class, or method across modules, plugins, forms, and tests.
4. **Procedural retention & module hygiene**:
    - Required procedural functions (`hook_install`, `hook_uninstall`, `hook_schema`, `hook_requirements`, `hook_update_N`, `hook_post_update_NAME`, `< 11.2` `preprocess` functions, and string-only callbacks) remain procedural.
    - Callbacks formerly pointing to converted `.module` functions (`#submit`, `#validate`, `#process`, `#pre_render`, `#after_build`) use valid class/service callables.
    - `<module>.module` is deleted and `<module>.skip_procedural_hook_scan: true` is set in `<module>.services.yml` if and only if zero procedural runtime hooks, callbacks, or `module_load_include` targets remain (Drupal 11.1+ clean mode).
5. **Test integrity**:
    - Every pre-existing test file, test method, and assertion remains intact; test edits only update direct calls to removed procedural hook functions.

Done when: every converted hook, callback, service, and test change in the diff has been verified against all five rules.

## 3. Run read-only verification

Run the project's non-mutating verification commands (linter, static analysis, and PHPUnit tests for `<module_path>`) when available, then re-run `git status --short` to confirm the working tree is unchanged.

## 4. Produce the review report

Output a concise report:

1. **Status**: `PASS` (ready), `NEEDS FIXES` (targeted fixes required), or `REVERT AND REDO` (logic rewrites, lost comments, or broken contracts — revert `<module_path>` and reconvert from scratch).
2. **Findings** (ordered highest-risk first, with `file:line` references; omit when `PASS`).
3. **Module summary**:
    - Hook classes added/updated (`src/Hook/*`).
    - `.module` and `<module>.services.yml` status.
    - Delegated services and test files status.
4. **Verification results**: Exact commands run and pass/fail counts.
