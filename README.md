# UAMSWP MCP

WordPress plugin that lets Claude (Claude Code, Claude Desktop) create and update UAMS content through a curated MCP server: pages and posts on any UAMS 2020 site, MinervaKB articles, uamshealth.com Find-a-Doc clinical content, and People Showcase entries.

Built on the WordPress Abilities API (6.9+) and the official [MCP Adapter](https://github.com/WordPress/mcp-adapter).

## Requirements

- WordPress 7.0.x (6.9 minimum), PHP 8.2+
- MCP Adapter plugin, active
- ACF PRO (current) for page header fields and clinical content
- Optional: UAMSWP Find-a-Doc, UAMSWP MinervaKB, UAMSWP People Showcase; each unlocks its ability category when detected

## Install

1. Upload to `wp-content/plugins/uamswp-mcp` and activate (creates the audit table).
2. Settings > UAMSWP MCP: tick the users allowed to connect. With nobody ticked, only administrators can reach the endpoint.
3. Each user creates an Application Password (Users > Profile) for their own account. Never share an administrator's.

## Connect

```bash
claude mcp add --transport http uamswp https://uamshealth.com/wp-json/mcp/uamswp \
  --header "Authorization: Basic $(printf 'login:xxxx xxxx xxxx xxxx xxxx xxxx' | base64)"
```

Then in Claude Code: "Describe this site" runs `uamswp-describe-site`; "Draft a page called X under Y with a CTA to call 501-686-8000" runs `create-page` with a section spec. Everything lands as a draft.

## Documentation

The [wiki](https://github.com/UAMS-Web/uamswp-mcp/wiki) covers connecting, the settings, the tools, review and undo, the rules the server enforces and troubleshooting. Its pages are edited in [`docs/wiki/`](docs/wiki/Home.md).

## Branches and releases

- All work goes on a branch cut from `main`. Never push to `main`; it only changes through a pull request from that branch. GitHub enforces the pull request for everyone. What must hold before a merge is in [`.claude/rules/pre-merge-check.md`](.claude/rules/pre-merge-check.md). There is no `staging` branch.
- CI (lint, PHPStan, unit and integration tests) runs on every push and pull request.
- A release is tagged from `main` after the merge, named `vX.Y.Z`, with the zip built from that commit (`uamswp-mcp-X.Y.Z-<short sha>.zip`) and its SHA-256 in the notes.
- The rollout kit, [UAMS-Web/uamshealth-upgrade](https://github.com/UAMS-Web/uamshealth-upgrade), links to the latest release; update its links and checksum through a pull request there.

## Develop

See `AGENTS.md` and `docs/`.


## Tests

Two suites, each in its own process and its own Composer setup: `tests/Unit` runs on Pest 5 from the root and needs no WordPress and no database (WordPress functions are mocked with Brain Monkey); `tests/Integration` runs on Pest 3.8 (PHPUnit 11.5) from `tests/Integration/composer.json` and boots WordPress through `wp-phpunit`. Pest 5 needs PHPUnit 13, and `yoast/phpunit-polyfills`, which WordPress' test bootstrap requires, stops at PHPUnit 12, so the two cannot share one `vendor/`.

```bash
composer install
composer setup:integration   # the Integration suite's own setup, in tests/Integration
composer test:unit
```

The Integration suite needs a WordPress core (the version `wp-phpunit/wp-phpunit` is locked to, or 6.9 to test the oldest supported one), a database it may wipe, and the MCP Adapter plugin in that core's `wp-content/plugins`. Tests that need ACF PRO, Find-a-Doc, People Showcase or the UAMS 2020 theme skip themselves when those are absent.

```bash
WP_TESTS_ABSPATH=/path/to/wordpress \
WP_TESTS_DB_NAME=uamswp_mcp_tests WP_TESTS_DB_USER=root WP_TESTS_DB_PASSWORD= WP_TESTS_DB_HOST=127.0.0.1 \
composer test:integration
```

Set `WP_MULTISITE=1` to run the Integration suite as a multisite. CI runs it both ways on PHP 8.4, and once more as a single site on the oldest versions the plugin supports, WordPress 6.9 and PHP 8.2.

**The test installer drops every table in `WP_TESTS_DB_NAME`.** Never point it at a site's database; the bootstrap refuses when the name matches the `wp-config.php` beside `WP_TESTS_ABSPATH`. On a Mac with Herd, `bin/setup-local-tests.sh` builds a test site linked to the real site's plugins and theme, and `bin/run-tests.sh` runs both suites against it.

Two PHP versions, with different jobs. The supported floor is PHP 8.2 (`require.php` and the plugin header's `Requires PHP`): the `floor` leg of the CI `integration` job runs the Integration suite on it, and every shipped file is parsed with it by the `lint-floor` job (the local CI runner, and the Actions workflow). The Unit suite does not run on it, because Pest 5 needs PHP 8.4. Development and both suites run on PHP 8.4.27 (`config.platform.php`), as the shared `tests` skill sets for every UAMS-Web WordPress repository.


## Spell check

```bash
npm ci
npm run spell
```

CI runs the same check over the whole repository. Reword first. A word that only some files use goes in an `overrides` entry of `cspell.json`, with its reason, and a word used across the plugin goes in `project-words.txt`.


## Local CI

```bash
node .claude/skills/local-ci/local-ci.mjs --dry-run
node .claude/skills/local-ci/local-ci.mjs --all
```

Private repositories validate with this runner rather than billed Actions minutes.

`.githooks/pre-commit` refuses a commit that stages a file `local-ci.json`'s `guard.deny` forbids: database dumps, `wp-config.php`, `.env` files, spreadsheets and keys. Git runs it only once a clone sets `core.hooksPath`; `composer install` and `composer update` do that through `bin/setup-git-hooks.php`. Without Composer, run it once per clone:

```bash
git config core.hooksPath .githooks
```

## Credits

Developed and maintained by UAMS Web Services.

Developers:

- Josh Daugherty
- Brent Passmore

This sentnce is misspelled on purpose and is removed again.
