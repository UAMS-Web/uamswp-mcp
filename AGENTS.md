# Agent instructions for uamswp-mcp

This file is the single source of agent instructions for this repository. Claude Code, Cursor and Codex all read it directly; there is no `CLAUDE.md`, because Claude Code reads `AGENTS.md` only when `CLAUDE.md` is absent. Put instructions here, never in a `CLAUDE.md`.

Everything above the generated section below belongs to this repository and is edited here. The generated section is rewritten by the sync from `UAMS-Web/uams-claude-skills`; edit the shared skills and rules there.

## UAMSWP MCP

WordPress plugin that registers UAMS content operations as WordPress Abilities and exposes them through the official MCP Adapter at `/wp-json/mcp/uamswp`. Owner: UAMS Web Services (Brent Passmore, Josh Daugherty). Read `docs/plan.md` for the why and `docs/architecture.md` for the how before changing anything.

## Non-negotiables

1. **Find-a-Doc writes go through `Services\Acf_Writer` only.** Never call `update_field()` or `update_post_meta()` for provider, location, expertise, condition, treatment, or clinical-resource ACF fields. The writer emulates the admin form save (`acf_validate_values()` then `acf_save_post($post_id, $values)`) so the plugin's `acf/save_post` chain runs. See `docs/acf-writer-contract.md`.
2. **Derived fields are rejected as input.** `Services\Clinical_Types::types()` lists them. Do not "helpfully" let a caller set `physician_full_name`, `physician_region`, `physician_portal`, `physician_asp_filter`, `clinical_resource_asp_filter`, or a location's `post_parent`.
3. **Writes default to draft.** Publishing is only through `set-status` with `confirm: true` and the type's publish capability. Nothing deletes permanently. One exception, decided by Brent on October 2, 2026: the Phase 0 gate deletes its own test copies (`Provider_Gate::remove_twin()`, only a draft or trashed provider titled "(MCP twin)"), with every link to them, because a trashed copy left stale links behind. No ability deletes permanently.
4. **Callers speak field names, never ACF keys.** Schemas come from the live ACF groups (`Services\Acf_Schema`), not from hand-written lists.
5. **Every ability is registered through `Abilities\Registry::register()`** so it gets the audit log, rate limit, `dry_run`, and annotations. Do not call `wp_register_ability` elsewhere.
6. **People Showcase writes must run with an empty `$_POST`** and with `uamspeople_save_info` detached (see `Abilities\People::write`). Its save handler blanks every field otherwise.
7. **Work on a branch cut from `main`, never on `main` itself.** `main` changes only through a pull request from that branch, and GitHub enforces the pull request. What must hold before a merge is in `.claude/rules/pre-merge-check.md`. There is no `staging` branch. Tag releases from `main` after the merge (README, "Branches and releases").

## Layout

```
uamswp-mcp.php                 bootstrap + autoloader (UAMSWP\MCP\* => includes/**/class-*.php)
includes/class-plugin.php      dependency checks, integration detection, hook wiring
includes/abilities/            registry + one class per category (discovery, content, kb, clinical, people)
includes/services/             acf-schema, acf-writer, reference-resolver, block-compiler, content-reader, media, audit-log, rate-limiter
includes/mcp/class-server.php  mcp_adapter_init: creates the "uamswp" server with a transport allowlist
includes/cli/class-command.php wp uamswp-mcp abilities|run|diff-provider|audit|install
admin/class-settings.php       Settings > UAMSWP MCP (allowlist, categories, limits, audit viewer, "AI-assisted" list column)
tests/Unit                     Pest 5 from the root; pure PHP (no WordPress)
tests/Integration              Pest 3.8 (PHPUnit 11.5) from its own composer.json; WP test suite; clinical tests skip unless ACF PRO + Find-a-Doc are loaded
docs/                          plan, architecture, contracts, test plan, source-derived references
```

## Commands

```bash
composer install
composer lint                       # phpcs (WordPress standard)
bin/setup-local-tests.sh             # once: WordPress 7.0.6 test site with the real ACF PRO, Find-a-Doc, People, theme
composer setup:integration           # once: the Integration suite's own Composer setup (Pest 3.8, PHPUnit 11.5) in tests/Integration
bin/run-tests.sh                     # Unit (Pest 5) + Integration (Pest 3.8) suites on PHP 8.4
composer stan                        # PHPStan (sets the 2G memory it needs)
wp uamswp-mcp abilities
wp uamswp-mcp run describe-site --user=<login>
wp uamswp-mcp run create-page --user=<login> --input='{"title":"T","sections":[{"type":"prose","markdown":"Hi"}],"dry_run":true}'
wp uamswp-mcp diff-provider --reference=<provider id> --user=<login>   # Phase 0 gate
```

Local dev: Laravel Herd site with WordPress 7.0.x, ACF PRO current, MCP Adapter plugin, and (for clinical work) a copy of UAMSWP-Find-a-Doc plus the uams-2020 theme. Connect Claude Code with `claude mcp add --transport http uamswp https://<site>/wp-json/mcp/uamswp --header "Authorization: Basic <base64 login:app-password>"`.

## Conventions

- PHP 8.2 syntax (the plugin requires 8.2). Nothing newer: no typed class constants or `#[\Override]` (8.3). Rector targets PHP 8.2. A callable passed to a hook stays a string or array, never a first-class callable, because WordPress matches hooks by identity: `ArrayToFirstClassCallableRector` is sweep-only for array callables, and `FunctionFirstClassCallableRector` leaves string callables alone only because `add_action()` and `add_filter()` have no native `callable` type. Check any new wrapper typed `callable` that registers hooks. Development and tests run on PHP 8.4.27.
- New Unit tests are written in Pest; existing PHPUnit classes are converted when they are touched. New Integration tests are PHPUnit 11.5 classes on `IntegrationTestCase`, run by Pest 3.8.
- WordPress coding standards, tabs, `phpcs.xml.dist` is the ruleset.
- Abilities are named `uamswp/<verb>-<noun>`; the adapter exposes them as `uamswp-<verb>-<noun>`.
- Every write ability returns `{post_id, status, edit_url, preview_url, warnings[], derived{}}`.
- Errors are `WP_Error` with code `uamswp_*`; validation errors carry `data.errors[] = {field, message, candidates?}`.
- Reference doc line numbers in `docs/reference/` were correct on September 20, 2026; re-check before citing.

## Phase status

- Phase 0 (upgrade + gate): the target install upgraded to WordPress 7.0.5 and current ACF PRO. Run `diff-provider` on staging; it must pass before Phase 2 work starts.
- Phase 1 (pages, posts, KB): scaffolded here; needs the serialized `acf/*` block format confirmed against a page saved in the real editor (see `docs/block-compiler.md`, "Verify before shipping").
- Phase 2 (clinical): writer and abilities scaffolded; gated on Phase 0.
- Phase 3 (multisite, people, connector auth): people abilities scaffolded; OAuth deferred.

<!-- uams-claude-skills:begin -->
## Shared skills and rules

The files listed here are synced from [UAMS-Web/uams-claude-skills](https://github.com/UAMS-Web/uams-claude-skills) (`shared/`) and are edited there, never here; a sync pull request brings changes into this repository. This section is generated; everything outside it belongs to this repository.

Each rule below is a standing instruction for every task in this repository. Its full text is delivered three times: `.claude/rules/<name>.md`, which Claude Code loads in every session; `.cursor/rules/<name>.mdc`, which Cursor always applies; and the skill `.agents/skills/rule-<name>/`, which Codex selects by its description. Before work a rule governs, read its full text. Skills are in `.claude/skills/` and, as the same files, in `.agents/skills/`, and load when their description matches the task.

Profiles for this repository: core, php, pest, wordpress-plugin, tests, quality, local-ci.

### Contributing

Follow [`CONTRIBUTING.md`](CONTRIBUTING.md) for the issue-to-merge path: a branch from `main` linked to the issue and a pull request to `main`. It also maps each branch to the environment its pull request's test plan is run on. Start each pull request body from [`.github/pull_request_template.md`](.github/pull_request_template.md).

### Rules

- `adversarial-review`: Adversarially verify before it reaches anyone else. Full text: [`.claude/rules/adversarial-review.md`](.claude/rules/adversarial-review.md).
- `american-english-prose`: American English for prose, and a dictionary entry that overrides it needs a stated reason. Full text: [`.claude/rules/american-english-prose.md`](.claude/rules/american-english-prose.md).
- `an-empty-result-is-not-evidence`: A result is not evidence until the instrument has been shown to tell the two answers apart. Full text: [`.claude/rules/an-empty-result-is-not-evidence.md`](.claude/rules/an-empty-result-is-not-evidence.md).
- `closing-a-ticket`: Finish a ticket where it is visible, not just where it builds. Full text: [`.claude/rules/closing-a-ticket.md`](.claude/rules/closing-a-ticket.md).
- `coordination-plumbing-stays-out-of-artifacts`: Keep session-coordination plumbing out of GitHub artifacts and documentation. Full text: [`.claude/rules/coordination-plumbing-stays-out-of-artifacts.md`](.claude/rules/coordination-plumbing-stays-out-of-artifacts.md).
- `cutting-releases`: Cut a release each business day at 10:00 Central when there is unreleased work. Full text: [`.claude/rules/cutting-releases.md`](.claude/rules/cutting-releases.md).
- `design-decision-forks`: Presenting design-decision forks (lead with a compare/contrast). Full text: [`.claude/rules/design-decision-forks.md`](.claude/rules/design-decision-forks.md).
- `filing-defects-across-repos`: File a defect in the repository that owns it, and claim it first when a race is likely. Full text: [`.claude/rules/filing-defects-across-repos.md`](.claude/rules/filing-defects-across-repos.md).
- `github-api-budget`: Spend the REST quota to preserve the GraphQL one. Full text: [`.claude/rules/github-api-budget.md`](.claude/rules/github-api-budget.md).
- `impersonal-voice-in-github-artifacts`: Write GitHub artifacts in an impersonal voice. Full text: [`.claude/rules/impersonal-voice-in-github-artifacts.md`](.claude/rules/impersonal-voice-in-github-artifacts.md).
- `keep-the-download-to-what-runs`: Keep a WordPress download to what the plugin runs. Full text: [`.claude/rules/keep-the-download-to-what-runs.md`](.claude/rules/keep-the-download-to-what-runs.md).
- `long-running-commands`: Bound every long-running command, and resolve what you kill. Full text: [`.claude/rules/long-running-commands.md`](.claude/rules/long-running-commands.md).
- `measurement-parity`: Mirror the *job*, not the command, before comparing to a baseline. Full text: [`.claude/rules/measurement-parity.md`](.claude/rules/measurement-parity.md).
- `no-em-dashes`: No em dashes in prose, docs, comments, or strings. Full text: [`.claude/rules/no-em-dashes.md`](.claude/rules/no-em-dashes.md).
- `no-emoji-in-durable-records`: No emoji in durable records. Full text: [`.claude/rules/no-emoji-in-durable-records.md`](.claude/rules/no-emoji-in-durable-records.md).
- `pre-merge-check`: Re-verify at the merge, not only at the build. Full text: [`.claude/rules/pre-merge-check.md`](.claude/rules/pre-merge-check.md).
- `pre-push-check`: Run the fast local checks before every push. Full text: [`.claude/rules/pre-push-check.md`](.claude/rules/pre-push-check.md).
- `reading-exit-status`: Read the result, not the exit code. Full text: [`.claude/rules/reading-exit-status.md`](.claude/rules/reading-exit-status.md).
- `supported-platforms`: MacOS and Windows are both supported; name the platform, write paths repo-relative. Full text: [`.claude/rules/supported-platforms.md`](.claude/rules/supported-platforms.md).
- `sync-pr-branch`: Sync every PR branch from `origin/main` before the gating run. Full text: [`.claude/rules/sync-pr-branch.md`](.claude/rules/sync-pr-branch.md).
- `verify-claims-before-a-third-party-post`: Verify every claim three independent ways before a post to a third-party tracker. Full text: [`.claude/rules/verify-claims-before-a-third-party-post.md`](.claude/rules/verify-claims-before-a-third-party-post.md).
- `worktrees`: Work from stable, pre-bootstrapped worktree slots (branch work never happens in the primary checkout). Full text: [`.claude/rules/worktrees.md`](.claude/rules/worktrees.md).

Skills: [`code-quality`](.claude/skills/code-quality/SKILL.md), [`decision-log`](.claude/skills/decision-log/SKILL.md), [`disposable-wordpress-site`](.claude/skills/disposable-wordpress-site/SKILL.md), [`download-archive-check`](.claude/skills/download-archive-check/SKILL.md), [`evidence-behind-rules`](.claude/skills/evidence-behind-rules/SKILL.md), [`github-wiki`](.claude/skills/github-wiki/SKILL.md), [`handed-back-label`](.claude/skills/handed-back-label/SKILL.md), [`local-ci`](.claude/skills/local-ci/SKILL.md), [`managing-linked-stacks`](.claude/skills/managing-linked-stacks/SKILL.md), [`pcov-setup`](.claude/skills/pcov-setup/SKILL.md), [`pest-testing`](.claude/skills/pest-testing/SKILL.md), [`php-coding-standards`](.claude/skills/php-coding-standards/SKILL.md), [`php-documentation`](.claude/skills/php-documentation/SKILL.md), [`phpunit-to-pest`](.claude/skills/phpunit-to-pest/SKILL.md), [`repository-settings`](.claude/skills/repository-settings/SKILL.md), [`security-audit`](.claude/skills/security-audit/SKILL.md), [`spell-check`](.claude/skills/spell-check/SKILL.md), [`synced-files`](.claude/skills/synced-files/SKILL.md), [`tests`](.claude/skills/tests/SKILL.md), [`update-dependencies-ticket`](.claude/skills/update-dependencies-ticket/SKILL.md), [`upstream-patch-lifecycle`](.claude/skills/upstream-patch-lifecycle/SKILL.md), [`writing-comments`](.claude/skills/writing-comments/SKILL.md), [`writing-commits`](.claude/skills/writing-commits/SKILL.md), [`writing-issues`](.claude/skills/writing-issues/SKILL.md), [`writing-pull-requests`](.claude/skills/writing-pull-requests/SKILL.md), [`writing-release-notes`](.claude/skills/writing-release-notes/SKILL.md).

Pre-commit guard: if `.githooks/pre-commit` exists, run `git config core.hooksPath .githooks` once per clone, or the hook never runs. The local CI runner warns when this is missing.
<!-- uams-claude-skills:end -->
