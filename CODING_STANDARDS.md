# Coding standards

`npx skills add` copies a skill's whole folder into the user's project. Everything under `skills/` ships; QA configuration, caches, and notes stay outside it.

## QA tools

### Setup

`ddev start` installs every tool through `.ddev/config.qa.yaml`. Outside DDEV, or when a tool is missing, run the same steps from the repo root:

```bash
composer install
composer install --working-dir=tests/drupal-discover-features/site --no-plugins --no-scripts
npm ci
bin/install-qa-tools.sh
```

`composer.lock`, `package-lock.json`, and `bin/install-qa-tools.sh` pin every version, and CI installs with the same commands. To change a binary's version, edit its version and SHA-256 in `bin/install-qa-tools.sh`.

### Checks

Run the check for every file type you changed and fix every finding before you commit. CI (`.github/workflows/qa.yml`) runs the same commands.

| Files | Tool | Check | Fix |
| --- | --- | --- | --- |
| PHP | PHP CS Fixer | `vendor/bin/php-cs-fixer fix --dry-run --diff` | `vendor/bin/php-cs-fixer fix` |
| PHP | Rector | `vendor/bin/rector process --dry-run` | `vendor/bin/rector process` |
| PHP | PHPStan | `vendor/bin/phpstan analyse` | by hand |
| `composer.json` | Composer | `composer validate --strict && composer normalize --dry-run` | `composer normalize` |
| Shell | shfmt | `.tools/bin/shfmt -d skills bin` | `.tools/bin/shfmt -w skills bin` |
| Shell | ShellCheck | `.tools/bin/shfmt -f skills bin \| xargs .tools/bin/shellcheck` | by hand |
| Markdown | markdownlint | `npx markdownlint-cli2` | `npx markdownlint-cli2 --fix` |
| Skills | agnix | `.tools/bin/agnix --target generic --strict skills AGENTS.md && .tools/bin/agnix --target claude-code --strict skills AGENTS.md` | by hand |
| Skills | bundled script paths | `bin/check-skill-script-paths.sh` | by hand |
| Skill scripts | offline CLI tests (PHP) | `for test in tests/*/*-test.php; do php "$test" \|\| exit 1; done` | by hand |
| Skill scripts | offline CLI tests (Node.js) | `for test in tests/*/*-test.mjs; do MERMAID_VALIDATOR_CACHE_DIR="$PWD" npm_config_offline=true node --test "$test" \|\| exit 1; done` | by hand |

Run Rector before PHP CS Fixer: Rector output is not always PHP CS Fixer clean.

agnix runs twice because each target checks different rules: `generic` checks the Agent Skills spec (name format, name matches the folder, description length), and `claude-code` checks for unknown frontmatter keys. `.agnix.toml` sets the rules that this repo turns off or makes stricter.

## Skill files

- In `name` and `description`, write placeholders as `{name}`. claude.ai and the Claude API reject a skill when either field contains an XML tag such as `<name>`. Use the same style in the skill body.
- `bin/check-skill-script-paths.sh` checks the **Bundled files** rule of `AGENTS.md`: each `scripts/` path in a skill's Markdown must exist in that skill, and no path uses an install folder such as `.agents/skills/`.
- When a skill bundles scripts, declare its runtime, CLI tool, and network prerequisites in the `compatibility` frontmatter field. Keep it short and factual (for example, `compatibility: Requires PHP 8.3+ and internet access.`).

## Allowlists

Each tool's scope is an **allowlist**: `skills/` plus named files outside it. When you add, rename, or remove a checked file outside `skills/`, update every allowlist that covers its type in the same change:

- PHP: `.php-cs-fixer.dist.php`, `rector.php`, `phpstan.dist.neon` (`skills` and `tests`) (each lists the PHP files outside `skills/`), and the syntax check of the `php` job in `.github/workflows/qa.yml`
- Markdown: `.markdownlint-cli2.jsonc`
- Shell: the `shell` job in `.github/workflows/qa.yml` (`skills` and `bin`)
- Skills: the `skills` job in `.github/workflows/qa.yml` (`skills` and `AGENTS.md`)

When a new tool writes a cache or other local output, add it to `.gitignore`.

## Script languages

- Prefer **PHP** (standard library only) for **Drupal-specific** skill scripts.
- For non-Drupal skills, **Bash, Node.js or Python** is the standard.

## Script portability

- Read each environment-specific value from an option or an environment variable. Default to what works without a wrapper: `./vendor/bin/drush` in the project, then `drush` on the `PATH`.
- Create temporary files in a unique folder: `mktemp -d "${TMPDIR:-/tmp}/{skill}.XXXXXX"` with a cleanup `trap` (shell), or `tempnam(sys_get_temp_dir(), '{skill}')` (PHP).
- Keep a cache that later runs reuse (for example clones) in one folder for each user in the system temporary folder, `{temp}/{skill}-{uid}`. Let an environment variable override it. Refuse the folder when it is a symbolic link or another user owns it. `resolve-fixes.php` of `drupal-security-triage` is an example.

## PHP scripts in skills

Skill scripts run in the user's project, on the user's PHP:

- The lower bound of `composer.json` `require.php` is the minimum PHP version. It is the only place that sets it: Rector (`withPhpSets()`), PHP CS Fixer (`@autoPHPMigration`), and PHPStan (`phpstan.php-version.php`) read it from there. Do not set `config.platform.php`.
- When you change `composer.lock`, CI's job on the minimum PHP version must still install it. Composer resolves the lock file for the PHP that runs it, so update dependencies on the minimum version: `php8.3 /usr/local/bin/composer update` in DDEV.
- Use only the PHP standard library. A skill ships no `vendor/`.
- Start each file with `declare(strict_types=1);` and the MIT header. PHP CS Fixer adds the header and regenerates `LICENSE.md`; commit both.
- PHPStan runs at level `max` with strict rules and has no baseline. Fix the finding. When a fix is impossible, ignore one line with the error identifier and the reason: `// @phpstan-ignore argument.type (reason)`.

## Tests for skill scripts

Tests live in `tests/{skill}/`, outside `skills/`, so they do not ship. Each `*-test.php` file is a standalone script that runs the skill script as a CLI, prints one `ok` or `not ok` line for each test, and exits non-zero on a failure. A test that needs a network service replays a fixture through a local `php -S` server: CI runs offline. Node.js skill scripts use `*-test.mjs` files run with `node --test` against pre-installed dependencies in `package.json`; smoke scripts that require network access (such as `tests/mermaid/provision-smoke.mjs`) do not end in `-test.mjs`, so CI skips them.

A skill script that runs inside Drupal (`{drush} php:script`) cannot run offline. Test it with a fixture site: commit its `composer.json`, `composer.lock`, custom code, and exported config under `tests/{skill}/site/`, and a smoke script (its name does not end in `-test.php`, so CI does not run it) that builds the site and compares the script output with a committed expected file. Use that expected file as the input of the offline tests of the scripts that read it. Exclude the site folder from PHP CS Fixer, Rector, PHPStan, and the syntax check (`php -l` in the `php` job of `.github/workflows/qa.yml`): it is Drupal code, not skill code. PHPStan reads the Drupal API from the site's `vendor/` (`phpstan.drupal.php`), so the root `composer.json` stays free of Drupal; install it with `--no-plugins --no-scripts`, which builds no site. `tests/drupal-discover-features/site-smoke.php` is an example.

## Shell scripts

- Bash, with `set -euo pipefail`, and the `.sh` extension: shfmt applies the `.editorconfig` style only to `*.sh` files.
- `.sh` scripts assume Linux, macOS, or Windows with Git Bash/WSL and must stay portable across Linux and macOS: use portable flags rather than GNU-only flags (such as `sed -i` without a backup suffix or `ls --ignore`), and stick to Bash 3.2 features rather than Bash 4+ builtins (such as `mapfile`) so macOS Bash 3.2 works.
- `.shellcheckrc` disables SC2016 because scripts embed PHP in single-quoted `php -r '...'` arguments. Keep the shell variables outside those quotes.
