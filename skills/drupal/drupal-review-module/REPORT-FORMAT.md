# Quality & Maintenance Risk Rubric and Review Report Format

Reference for Step 5 of [`drupal-review-module`](SKILL.md).

## Quality & Maintenance Risk Rubric

Grade **Code Quality & Security**, **Dependencies & DDQG**, and **Self-Maintenance Burden** by test presence, verification completeness, security advisory history, and runtime dependency stability:

- **Modules with Automated Tests**:
  - **Low Risk**: Tests cover the module's behavioral **seams** (`Unit`, `Kernel`, `Functional`, `FunctionalJavascript`), all present seams execute and pass in `$WORKSPACE`, `phpcs` and `phpstan` are clean, codebase is compact (<2k LOC) using standard Drupal APIs, target `<version>` sits on a supported branch with zero unpatched SAs, any past SA fixes include regression tests with clean sibling code, and **runtime building blocks** pass DDQG on stable constraints.
  - **Medium Risk**: Partial **seam** coverage (e.g., `Unit` tests only on a module with routes, entities, or JS UI), moderate size (2k–8k LOC), minor static analysis findings, recent SAs whose fixes lack regression tests, `.info.yml` **runtime building blocks** misplaced in `require-dev` or targeting pre-release (`0.x`/`alpha`/`beta`/`rc`) constraints, **`Incomplete Verification (<unexecuted seams>)`** where `Functional` or `FunctionalJavascript` tests exist in the module and their runtime prerequisite is unavailable, or **environmental test failures** (tests fail purely due to test harness limitations while production code correctness is verified; see [Environmental test failures vs. code failures](#environmental-test-failures-vs-code-failures)).
  - **High Risk**: Verified code test failures in `$WORKSPACE` (defective production logic, API breakages, broken regressions), target `<version>` marked `Insecure` or on an unsupported/deprecated branch in `release-history`, SA **tracer bullet** audit exposing incomplete fixes or unpatched sibling vulnerabilities, recurring security advisories, critical source security flaws, large codebase (>8k LOC) with sparse tests, or insecure/unsupported/deprecated **runtime building blocks**.
- **Modules without Automated Tests (`tests/` absent or 0 test cases)**:
  - Passing `phpcs` and `phpstan` verifies static hygiene only; behavioral correctness requires automated tests.
  - **Code Quality & Security**: Minimum **Medium Risk**; elevate to **High Risk** if the module has past Security Advisories, sits on an unsupported/insecure release, or touches access control, cryptography, authentication, deserialization, user input rendering, or external APIs.
  - **Self-Maintenance Burden**: Minimum **Medium Risk** for small single-purpose modules (<1k LOC), and **High Risk** for larger or multi-subsystem modules where core upgrades require manual regression testing or writing a test suite from scratch.

### Environmental test failures vs. code failures

Distinguish verified code defects from test harness limitations:

- **Code failures**: Failures caused by regression, API incompatibility, missing classes, or broken logic indicate defective production code. Grade **Code Quality & Security** as **High Risk**.
- **Environmental harness limitations**: Failures caused purely by test harness constraints (e.g., single-worker CLI server deadlocks during synchronous loopback HTTP calls, unmocked external services) where production code correctness is verified:
  - **Rubric grading**: Grade **Code Quality & Security** as **Medium Risk** (not High Risk), recording the harness limitation as an explicit rubric variance.
  - **Recommendation bound**: Final recommendation must be **`Adopt with Caveats`** (never unconditional `Adopt`).
  - **Caveat documentation**: Document the operational caveat (e.g., risks of synchronous loopback calls, multi-worker web server or CI test harness requirements) in Section 1 (Scorecard Key Observations & Final Recommendation) and Section 3 (Test Suite Evaluation).

## Review Report Format

Write the report for `$MODULE` (`$VERSION`) to `docs/module-reviews/<module>-<version>-<YYYY-MM-DD>.md`:

````markdown
# Module Review: <Module Title> (`<module>`)

**Target Version**: `<version>`  
**Date**: `<YYYY-MM-DD>`  
**Security Advisory Coverage**: `[Covered / Not Covered]`  
**Target Version Status**: `[Supported / Security Update Release / Marked Insecure / Unsupported Branch / Uncovered Pre-release]`  
**Verification Status**: `[Complete / Incomplete Verification (<unexecuted seams>) / No Automated Test Suite]`  

## 1. Executive Summary & Risk Scorecard

| Dimension | Rating (Low / Medium / High Risk) | Key Observations |
| :--- | :--- | :--- |
| **Community Trust & Usage** | | Active installs: X, Maintainers: Y, Supported branches |
| **Maintainer Responsiveness** | | Issue velocity, RTBC queue, median response time, SA turnaround |
| **Code Quality & Security** | | `phpcs`, `phpstan`, SA history & tracer-bullet audit, test coverage & verification status |
| **Dependencies & DDQG** | | Runtime `require` & `*.info.yml` stability, defensive guards & `mxr576/ddqg-composer-audit` |
| **Self-Maintenance Burden** | | In-house effort if forked (LOC & test suite leverage) |

**Final Recommendation**: `[Adopt / Adopt with Caveats / Avoid / Fork Immediately]`

## 2. Community & Maintainer Health
* **Active Installs**: `<count>`
* **Release Frequency**: `<count>` releases in the past 12 months.
* **Release & Branch Support Status (`updates.drupal.org`)**: `<maintenance/development status, supported_branches, and target version release tags (Security update / Insecure / Supported)>`
* **Maintainers & Sponsoring Organizations**: `<maintainers and affiliations>`
* **Issue Queue Velocity (`drupalorg-cli` or GitLab REST/GraphQL)**:
  * Open vs. closed bug reports: `<counts / ratio>`
  * Open RTBC issues: `<count>`
  * Median time to first maintainer response: `<days>`

## 3. Code Quality, Security & Test Coverage
* **PHP Code Style (`phpcs`)**: `<errors and warnings summary>`
* **Static Analysis (`phpstan`)**: `<level 5 analysis findings>`
* **Security Advisories & Tracer-Bullet Audit**:
  * **Advisory History (`type=sa`)**: `<count and chronological summary: SA ID/URL, date, vulnerability class, criticality, CVEs, affected & fixed versions — or "0 advisories">`
  * **Tracer-Bullet Fix & Sibling Audit**: `<git diff evaluation of recent SA fixes, regression test presence, and findings across sibling classes/endpoints>`
  * **Source Security Audit**: `<access control, output sanitization, deserialization, SQL query safety>`
* **Test Suite Evaluation**:
  * **Suite Presence & Seam Breakdown**: `<Unit: N, Kernel: N, Functional: N, FunctionalJavascript: N — or "No Automated Test Suite (0 tests)">`
  * **Execution & Verification Status**: `<per-seam pass/fail/skip counts, TEST_RESULT, VERIFICATION_STATUS, and any environmental harness vs code defect analysis>`

## 4. Dependency Health & DDQG Audit
* **Runtime Building Blocks (`composer.json` `require` & `*.info.yml` `dependencies`)**: `<declared runtime packages, version constraint stability (stable vs. 0.x/alpha/beta/rc/dev), declaration mismatches between .info.yml and composer.json, and defensive coding guards>`
* **Dev-Only Dependencies (`composer.json` `require-dev`)**: `<test-only packages>`
* **JS Dependencies (`package.json`)**: `<declared frontend packages>`
* **DDQG & Vulnerability Audit (`mxr576/ddqg-composer-audit` & `updates.drupal.org`)**: `<advisories and quality gate findings for both locked dependencies and the target module version itself>`

## 5. Forkability & Self-Maintenance Outlook
* **Codebase Size**: `<LOC and file count>`
* **Test Suite Leverage**: `<whether existing tests protect core upgrades or must be written from scratch>`
* **Maintenance Burden Risk**: `[Low / Medium / High]`
* **Effort Drivers if Forked**: `<technical debt, deprecation exposure, test gaps, custom abstractions>`

## 6. Verification & Audit Evidence

### Environment, Tool Versions & Runtime Capabilities
* **`drupalorg-cli` Version**: `<output of $DRUPALORG_CLI --version>`
* **PHP Version**: `<output of php -v>`
* **Composer Version**: `<output of composer --version>`
* **Drupal Core Version (Resolved)**: `<output of composer -d "$WORKSPACE" show drupal/core | grep -E '^versions'>`
* **Isolated Workspace Path**: `.drupal-review-workspaces/<module>-<version>`
* **Runtime Test Capabilities**:
  * `Kernel` (`SIMPLETEST_DB`): `[Available / Unavailable — reason]`
  * `Functional` (`SIMPLETEST_BASE_URL`): `[Available / Unavailable — reason]`
  * `FunctionalJavascript` (`MINK_DRIVER_ARGS_WEBDRIVER`): `[Available / Unavailable — reason]`

### Fetched Resources & CLI Queries
* **Git Repository**: `https://git.drupalcode.org/project/<module>.git` (Tag/Branch: `<version>`)
* **Drupal.org Project API**: `https://www.drupal.org/api-d7/node.json?field_project_machine_name=<module>`
* **Drupal.org Security Advisories API**: `https://www.drupal.org/api-d7/node.json?type=sa&field_project=<project_nid>`
* **Drupal Update Status XML**: `https://updates.drupal.org/release-history/<module>/current`
* **`drupalorg-cli` Commands Executed**:
  * `<exact project:releases command>`
  * `<exact project:issues commands>`

### Raw Dependency Quality Gate Output (`composer audit`)
```text
<verbatim output of composer audit --format=table with mxr576/ddqg-composer-audit installed>
```

### Raw Test Execution Summary (`phpunit`)

```text
<verbatim summary output from vendor/bin/phpunit inside the isolated workspace>
```

````
