# Decision log

The canonical record of why the project is the way it is: the reasoning and the rejected alternatives behind decisions that have closed. It guards against silently reopening a settled decision.

**Consult it before acting.** Before proposing a change, reopening a question or picking an approach, check here first. The path under consideration may already be a decided-and-recorded one, or an explicitly rejected one. If it is, follow the record, or make the case to revisit it.

**When a decision closes, record the verdict in both places.** Capture the what, the why and the rejected alternatives here (the cross-ticket index) and in the GitHub issue's `## Decision` section (the per-ticket record), keeping the two consistent. Put the full reasoning in the relevant `docs/` companion when the decision touches a documented area. The issue tracker stays the system of record for a single ticket's status.

## How to add an entry

Entries run oldest first, one per closed decision, so a new entry is appended to the end of the file. Keep it terse; the companion or the issue carries the depth.

Every entry heading is `## YYYY-MM-DD`, a space, and a short title. Leave exactly one blank line above each heading. The check (`decision-log` skill) fails on a heading dated earlier than the one before it, and on a heading that sits directly under the previous line.

```markdown
## YYYY-MM-DD <short decision title> (<#issue or area>)

**Decision.** <what was decided, in a sentence or two>

**Why.** <the reasoning that settled it>

**Rejected.** <the alternatives considered, and why each lost>

**Companion.** <link to the docs/ companion or the GitHub issue holding the full reasoning>
```

---

## 2026-11-14 Confirm #16 with a full local mutation run (#16)

**Decision.** The confirmation that a full mutation pass completes is a full local run, recorded on #16, in place of a scheduled run on the default branch.

**Why.** The repository was private and ran no remote CI, so no scheduled run could happen.

**Rejected.** Waiting for the scheduled trigger of #8: it could not run without remote CI.

**Companion.** #16. Superseded on 2026-12-07 (next entry).

## 2026-12-07 Confirm #16 with a dispatched Linux run (#101)

**Decision.** #16 records one `workflow_dispatch` run of `mutation.yml` over every class file with `covered_only` off. The chain's single-job timeout (180 minutes by default) becomes a criterion on #8, read from its first scheduled run.

**Why.** The repository is public and its CI runs, so the premise of the 2026-11-14 ruling no longer held. A run on the target runner (Ubuntu) measures that machine; a local Windows run measures another, and #15 records a Windows run counting undetected mutants as killed. Per-file legs cannot show whether one chain job fits its limit, so that question stays with the schedule.

**Rejected.** A full local run (the earlier ruling): wrong machine and platform. Waiting for #7 and #8 and reading the first scheduled run: weeks of delay for a question only the chain job's timeout needs.

**Companion.** #101 (`## Decision`); the run is recorded on #16.

## 2026-12-07 Move the clinical type table out of the abilities layer (#104)

**Decision.** The type table and its helpers (`types`, `edge_fields`, `mirrored`, `rejected_fields`, `load_bearing_slugs`) move from `Abilities\Clinical` to a new `Services\Clinical_Types`, callers are updated with no wrappers left, and a rule that services do not use abilities is adopted (#109).

**Why.** `Provider_Gate` and `Review_Queue` import `Abilities\Clinical`, which imports five services, so the layers depend on each other. The services use only the table and its helpers, so the cycle exists because the table sits in the abilities file.

**Rejected.** Leaving it as an intended dependency: keeps the cycle and leaves no layering rule adoptable. Moving it into `Acf_Schema`: mixes a hand-written table into the class that reads live ACF groups, against the rule that schemas come from the live groups.

**Companion.** #104 (`## Decision`); the move is #109.

## 2026-12-07 Run the Integration suite under mutation with the companions in CI (#123)

**Decision.** The Integration suite counts toward the mutation bar through a Pest runner (PHPUnit 11 or 12) installed in `tests/Integration` (#128), and ACF PRO, Find-a-Doc, People Showcase, MinervaKB and the uams-2020 theme are fetched into the CI test site (#129). A mutant only an Integration test can kill is not killed with mocks.

**Why.** The shared `wordpress-integration` environment runs the suite, but no runner `--mutate` can drive it exists there: `tests/Integration` is PHPUnit 9.6 without Pest, and the root's PHPUnit 13 cannot load `wp-phpunit`. Without the companions the suite reaches at most 642 of the six Integration-heavy classes' 2041 Unit-uncovered mutants (none of `Clinical` or `Acf_Writer`); with them, 1815. Only this arm measures those classes on the same Linux run as every other class.

**Rejected.** The runner without the companions: `Clinical`, `Acf_Writer` and `Provider_Gate` stay unmeasurable. Mutating those classes locally on Windows: a different instrument from every other slice, which the proven caller patches for mutant children. Killing the mutants with mocked Unit tests: pins the mock, not the behavior.

**Companion.** #123 (`## Decision` and the measurement record).

## 2026-12-10 Fetch the companions into CI without the theme (#129)

**Decision.** The CI `integration` job and the Integration mutation legs fetch ACF PRO, Find-a-Doc, People Showcase and MinervaKB, and not the uams-2020 theme. Decided by the project owner on #129. This narrows the 2026-12-07 entry, which named the theme.

**Why.** uams-2020 is a Genesis child theme, and CI has no source for Genesis: wordpress.org does not serve it and the organization holds no copy.

**Rejected.** Providing Genesis to CI with a token, which would have let the theme's block tests run there. Those tests keep skipping in CI and run only where the theme is installed. The tests of the custom database tables also skip there, because the pinned Find-a-Doc defines no `ACFCDT_JSON_DIR`.

**Companion.** #129 (`## Scope`).

## 2026-12-10 Refuse a taxonomy value the user may not assign (#147)

**Decision.** `Acf_Writer` refuses a write that carries a value for a Save Terms taxonomy field when the user lacks the taxonomy's `assign_terms` capability. The error names the field and nothing is saved. The check applies with every ACF PRO version. Decided by the project owner on #147.

**Why.** Since 6.8.13, ACF PRO ignores such a value on save and the write reports success. A create would leave required taxonomy fields empty, and an automated caller can miss a warning.

**Rejected.** Saving the rest with a warning: leaves a partly written record. Assigning the terms anyway: overrides the permission the site declares. Applying the check only from 6.8.13: sites would behave differently by installed version.

**Residual.** Which roles defined outside Find-a-Doc may write these records without the capability has not been checked.

**Companion.** #147 (`## Decision`).

## 2026-12-26 The Integration suite runs as a single site and as a multisite, and Dependabot proposes updates (#170)

**Decision.** The `integration` job runs twice, as a single site and as a multisite, with a 30-minute limit and the shared setup action. `.github/dependabot.yml` covers the GitHub Actions and both Composer setups. It leaves out WordPress stubs from 6.9, `wp-phpunit` from 7.1, and in `tests/Integration` Pest from 4 and PHPUnit from 12.

**Why.** `Plugin` installs its tables for each site of a network, on activation and when a site is added, and only mocked Unit tests ran that code. The versions left out are the ones this repository holds back on purpose: the stubs, and a Pest and PHPUnit that `wp-phpunit` runs under.

**Rejected.** The shared chain's own integration job: it installs no companion plugins (#129).

**Companion.** #170.

## 2026-12-27 The jobs follow the runners of the shared chain (#170)

**Decision.** The `checks` call sets `linux-only: false`, so each job runs on the systems the shared chain classifies it for: the Unit suite on Linux, Windows and macOS, the other jobs on Linux.

**Why.** `UAMS-Web/uams-claude-skills#1387` sets one rule for each type of job in every public plugin. Unit tests use file paths and run commands, which differ between systems, and the plugins are developed on Windows and macOS. Until the chain moves the audit of the mutation annotations to Linux (`UAMS-Web/uams-ci-workflows#266`), that job runs on three systems as well.

**Rejected.** `all-platform-jobs: pest`, which has to be edited in each plugin that turns on another job the chain runs on three systems.

**Companion.** #170.

## 2026-12-27 Run the Integration suite on the oldest supported WordPress and PHP (#169)

**Decision.** The `integration` job has a third leg, `floor`: WordPress 6.9 on PHP 8.2, as a single site. It installs only the suite's own Composer setup, with the same `wp-phpunit` 7.0 test library as the other legs. `tests/Integration` resolves its lock for PHP 8.2.

**Why.** The plugin header declares both versions, and until now nothing ran the plugin on either: PHPStan reads WordPress 6.8 stubs, and `lint-floor` only parses the files. Everything the job installs allows WordPress 6.9 and PHP 8.2. MCP Adapter 0.6.1 requires 6.9, ACF PRO 6.8.13.1 requires 6.2, and Find-a-Doc and MinervaKB require 6.8. People Showcase declares no WordPress version.

**Rejected.** The latest 6.9 release: a site may still run 6.9 itself. A second lock for the floor: two sets of test tools to keep current. The shared chain's own floor leg: it installs no companion plugins (#129).

**Residual.** The Unit suite does not run on PHP 8.2, because Pest 5 needs PHP 8.4.

**Companion.** #169.

## 2026-12-27 A plain `spell` job checks the whole repository (#172)

**Decision.** `ci.yml` has its own `spell` job, the plugin template's, which runs `npm run spell` (cspell) over every file on each pull request and on `main`. `package.json` holds cspell alone. A word that only some files use is allowed for those files in `cspell.json`, and `project-words.txt` holds the words used across the plugin.

**Why.** `cspell.json` and `project-words.txt` were here and no job read them, so 170 unknown words had collected in 55 files.

**Rejected.** The shared chain's `spell` input: on a pull request it reads the changed files only, so a change to the word list can break a file the pull request does not touch, and `main` then fails.

**Companion.** #172.
