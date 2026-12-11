---
name: drupal-review-module
description: Audit a Drupal contrib module in an isolated workspace for adoption, security, or fork maintenance. Use when asked to review, evaluate, or vet a Drupal contrib project or release.
compatibility: Requires bash, git, curl, php, composer, and internet access.
---

Execute this 5-step audit for the target Drupal contrib `<module>` (and optional `<version>`, defaulting to the latest stable release tag) named at the end of the user's prompt. Treat the host project as **read-only**: run all commands inside an **isolated workspace** (`.drupal-review-workspaces/<module>-<version>`), then write the final report to `docs/module-reviews/<module>-<version>-<YYYY-MM-DD>.md`.

`{skill-dir}` is the folder of this `SKILL.md`. The bundled scripts are in `{skill-dir}/scripts/`.

## Steps

### 1. Bind Target Module, Provision Shared Tooling & Select Version

1. **Bind `<module>` and provision `.drupal-review-workspaces/bin`**: If the user prompt omits `<module>`, stop and ask for one. Otherwise, run:

   ```bash
   bash {skill-dir}/scripts/provision-tools.sh "<module>"
   ```

2. **Select `<version>`**: When `<version>` is omitted from the prompt, select the latest stable release tag from the `project:releases` JSON output; if no stable release exists, stop and ask the user to choose a version or branch.

**Completion criterion**: `.drupal-review-workspaces/bin` holds `drupalorg.phar` and the patched `gitlab_templates` scripts, `drupalorg.phar --version` is recorded, and target `<version>` is resolved.

### 2. Clone Workspace & Collect Community, Release & Security Metrics

Clone `<module>` at `<version>` into `.drupal-review-workspaces/<module>-<version>` and query Drupal.org project metadata, Security Advisories (`type=sa`), Update Status release history (`updates.drupal.org`), git history, and issue velocity:

```bash
bash {skill-dir}/scripts/collect-metrics.sh "<module>" "<version>"
```

For `HAS_ISSUE_QUEUE=1` (legacy Drupal.org issue queue), `collect-metrics.sh` automatically queries Drupal.org API d7 (`type=project_issue`) to compute open bugs, closed bugs, and median first-response time across recent issues. Sample specific issues with `php .drupal-review-workspaces/bin/drupalorg.phar issue:show <nid> --with-comments --format=llm` when qualitative maintainer inspection is required.

**Completion criterion**: `.drupal-review-workspaces/<module>-<version>` is checked out at `<version>`, and active installs (`project_usage`), maintainer and supporting-organization counts, Security Advisory Policy coverage (`Covered` vs. `Not Covered`), 12-month release count, `release-history` branch support and `<version>` tags (`Supported`, `Security update`, `Insecure`, or `Unsupported`), every `type=sa` advisory (`SA-CONTRIB-...`, date, vulnerability class, criticality, CVEs, affected/fixed versions), open/closed bug ratio, open RTBC count, and median first-response time are recorded for `<module>`.

### 3. Provision Isolated QA Environment (`gitlab_templates`)

Build a standalone Drupal root and `phpunit.xml` inside `.drupal-review-workspaces/<module>-<version>`:

```bash
bash {skill-dir}/scripts/build-workspace.sh "<module>" "<version>"
```

**Completion criterion**: `.drupal-review-workspaces/<module>-<version>` contains `vendor/`, `web/core`, the module copied to `web/modules/custom/<module>`, and `phpunit.xml` configured with `bootstrap="web/core/tests/bootstrap.php"`.

### 4. Run Isolated DDQG Audit, Static Analysis & Test Suite

1. **Dependencies, DDQG, static analysis & source inspection**: Run:

   ```bash
   bash {skill-dir}/scripts/run-static-checks.sh "<module>" "<version>"
   ```

   Audit the module against [Runtime building blocks](#runtime-building-blocks) and [Security tracer-bullet & source audit](#security-tracer-bullet--source-audit).
2. **PHPUnit verification across seams**: Discover tests across [Verification seams](#verification-seams), check runtime capabilities, and execute all supported seams in a single isolated run:

   ```bash
   bash {skill-dir}/scripts/run-tests.sh "<module>" "<version>"
   ```

   Record the reported `SEAM_COUNTS`, `CAPABILITY_*` lines, verbatim PHPUnit summary, `TEST_RESULT`, and `VERIFICATION_STATUS` (`Complete`, `Incomplete Verification (<unexecuted seams>)`, or `No Automated Test Suite (0 tests)`).
3. **Record environment & clean up**: Capture tool and resolved Drupal core versions, then remove the module workspace while keeping `.drupal-review-workspaces/bin`:

   ```bash
   WORKSPACE="$PWD/.drupal-review-workspaces/<module>-<version>"
   php -v | head -n 1
   composer --version
   composer -d "$WORKSPACE" show drupal/core | grep -E '^versions' || true
   rm -rf "$WORKSPACE"
   ```

**Completion criterion**: [Runtime building blocks](#runtime-building-blocks) analysis, verbatim `composer audit` table, `phpcs` and `phpstan` findings, [Security tracer-bullet & source audit](#security-tracer-bullet--source-audit) findings, file/LOC counts, per-seam test counts, `CAPABILITY_*` statuses, verbatim `phpunit` summary, `TEST_RESULT`, `VERIFICATION_STATUS`, and `php`/`composer`/`drupalorg`/resolved `drupal/core` versions are recorded for `<module>`, and `.drupal-review-workspaces/<module>-<version>` is removed.

### 5. Rate Risk & Write Review Report

Read [`REPORT-FORMAT.md`](REPORT-FORMAT.md) for the **Quality & Maintenance Risk Rubric** and **Review Report Format**, grade each dimension for `<module>` (`<version>`), and write the report to `docs/module-reviews/<module>-<version>-<YYYY-MM-DD>.md`.

**Completion criterion**: `docs/module-reviews/<module>-<version>-<YYYY-MM-DD>.md` is newly written on disk for `<module>` with all six sections populated, risk ratings aligned with [`REPORT-FORMAT.md`](REPORT-FORMAT.md), and verbatim CLI evidence in Section 6.

## Reference

### Runtime building blocks

Separate **runtime building blocks** (`composer.json` `require` and `*.info.yml` `dependencies:`) from test-only `require-dev`:

- **Constraint stability**: Flag runtime dependencies pinned to unstable constraints (`0.x`, `alpha`, `beta`, `rc`, `dev`) where consumer `composer update` runs can introduce breaking changes.
- **Declaration mismatches**: Flag `*.info.yml` runtime dependencies omitted from `composer.json` `require` or misplaced in `require-dev`.
- **Defensive guards**: Check whether optional or submodule integrations guard runtime calls with `moduleExists()`, `hasService()`, or interface checks.
- **Root-package & `.info.yml` coverage**: Because `composer audit` skips the root package, evaluate `<module>` (`<version>`) and any `.info.yml`-only dependencies directly against Step 2's `release-history` branch support and `Insecure` tags.

### Security tracer-bullet & source audit

- **SA tracer bullets**: When Step 2 found past Security Advisories (`type=sa`), run `git -C "$WORKSPACE" diff "<prev_tag>..<fixed_tag>"` on the fixing release as a **tracer bullet**: verify whether the fix addressed the root cause with regression tests, and scan sibling classes, plugins, controllers, and endpoints for the same vulnerability class.
- **Source security audit**: Scan `web/modules/custom/<module>` for unsanitized output (`Markup::create`, raw `#markup`), route/entity/block access enforcement (`_permission`, `_custom_access`, `#access`, `$entity->access()`), unsafe deserialization (`unserialize()` without `allowed_classes: FALSE`), and raw SQL string interpolation.

### Verification seams

`scripts/run-tests.sh` passes the module's standard `tests/src/{Unit,Kernel,Functional,FunctionalJavascript}` directories to PHPUnit and evaluates each present **seam**'s prerequisite:

- **`Unit`**: Standalone PHP CLI execution.
- **`Kernel`**: SQLite database via `pdo_sqlite`, in a unique folder of the system temporary folder that the script removes when PHPUnit exits.
- **`Functional`**: SQLite database plus an ephemeral `PHP_BINARY -S 127.0.0.1:<free_port>` server rooted at `$WORKSPACE/web` with `$WORKSPACE/web/.ht.router.php`, cleaned up automatically when PHPUnit exits.
- **`FunctionalJavascript`**: Requires a ready local WebDriver on `127.0.0.1`/`localhost` that shares loopback with the ephemeral `$WORKSPACE/web` server; remote container WebDrivers cannot reach the workspace's loopback server and are reported in `Incomplete Verification (FunctionalJavascript)`.
- **`MISPLACED_TEST`**: Flag any `*Test.php` files placed outside `tests/src/{Unit,Kernel,Functional,FunctionalJavascript}` as PSR-4 test-discovery violations (skipped by standard Drupal testsuites).
- **`Incomplete Verification (<unexecuted seams>)`**: Reserved strictly for present seams whose runtime prerequisite is unavailable; tests that execute and fail are `Complete` verification with failing tests.
- **Environmental failures vs. code failures**: Tests failing purely due to harness limitations (e.g., loopback server deadlocks, external service dependencies) with verified code correctness are `Complete` verification with environmental failures; consult [`REPORT-FORMAT.md`](REPORT-FORMAT.md) to record the rubric variance, cap recommendation at `Adopt with Caveats`, and document operational caveats.
