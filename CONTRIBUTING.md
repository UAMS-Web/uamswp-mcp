# Contributing to uamswp-mcp

<!-- uams-claude-skills:begin -->
## Branches and environments

Every change starts as an issue, is built on a branch linked to that issue, and reaches production through `staging`, then `main`. This section covers that path and what each pull request's test plan has to cover.

| Branch | Role | Where its test plan runs |
| --- | --- | --- |
| `staging` | Pre-production | The local environment, before the pull request merges; its checks on the staging environment follow the deploy, under `## Follow-up` |
| `main` | Default branch, production | No test plan: it is reached through the release pull request |

## From issue to merge

1. **File or pick up an issue.** The work is described there, with acceptance criteria.
2. **Create a branch from `main`, linked to the issue.** Use the issue's **Create a branch** link, or:

   ```sh
   gh issue develop <number> --base main --name <number>-<short-slug> --checkout
   ```

   The link shows the branch, and later its pull requests, on the issue.
3. **Open a pull request from the branch to `staging`.** It carries the full description: what changed, why, and how it was verified. Its test plan holds what can be checked before it merges, run on the local environment, and its boxes are checked before review. The checks on the staging environment go under `## Follow-up` and are run once the change is deployed there.
4. **Release.** `staging` reaches `main` through its own pull request, from `staging` to `main`.

## Test plans

Every pull request ends with a `## Test plan` checklist. Its first line names the environment it was run on, and every item is something a reviewer can check there:

- **Pull request to `staging`:** "Run on the local environment before the merge. Checks on the staging environment go under `## Follow-up`, once this branch is deployed there." The plan holds what can be checked before the merge, as for any pull request. The checks that matter on a shared site (real content, real user roles, production-matching settings) go under `## Follow-up` as unchecked items, and whoever runs them there checks the boxes once the change is deployed.

The [pull request template](.github/pull_request_template.md) fills in the skeleton when a pull request is opened on GitHub.

## Changing code that has no tests

Before changing code that has no tests, add a test that captures what the code does now, whether or not that is what it should do, and see it pass. Commit that test on its own, then make the change. A test that now fails shows a behavior that changed: update the test if the change was intended, and fix the code if it was not.

The [`tests` skill](.claude/skills/tests/SKILL.md#pinning-legacy-behavior-before-a-change) has the detail: what to capture, how to show a test catches a change, and how to name it.

## Agents

Coding agents follow the same path. Their instructions are in [`AGENTS.md`](AGENTS.md) and the shared skills and rules under `.claude/`, which are synced from `UAMS-Web/uams-claude-skills`.
<!-- uams-claude-skills:end -->
