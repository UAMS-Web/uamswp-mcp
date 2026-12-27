# Test Plan

## Automated

| Suite | Needs | Covers |
|---|---|---|
| `tests/unit` | PHP only | Conditional-logic evaluator, empty-value rules, inline Markdown |
| `tests/integration/BlockCompilerTest` | WP test suite | Prose to core blocks, unknown section errors |
| `tests/integration/AbilitiesRegisterTest` | WP 6.9+ | Registration, draft default, subscriber denied, publish needs confirm |
| `tests/integration/ClinicalWriterTest` | ACF PRO + Find-a-Doc in `WP_PLUGIN_DIR` | Provider create through the writer derives full name, region, portal, and mirrors the location side |

CI runs lint and unit on every push; integration runs with MySQL on the WordPress version `wp-phpunit` is locked to, and on WordPress 6.9 with PHP 8.2. The clinical test skips in CI unless the two plugins are vendored into the test install (they are private; add them as a CI secret checkout when ready).

## Phase 0 gate (manual, staging)

```
wp uamswp-mcp diff-provider --reference=<id of a provider saved through the admin form> --user=<login>
```

Rebuilds that provider through the writer as a draft twin and compares every ACF value (including derived ones), the post row, every taxonomy assignment, the `uamswp_physicians` custom-table row, and FacetWP index presence. Exit criterion: zero differences. Repeat with a resident provider (repeaters, resident profile group) and a provider with academic appointments.

## Phase 1 acceptance (staging, Brent and Josh on Claude Code)

1. `describe-site` reports the correct template/subsite and the user's capabilities.
2. `get-schema post_type=page` lists `page_title_options` choices and the 62/117 maxlengths.
3. `create-page` with prose + CTA + action bar on the default template renders identically to a hand-built page (compare `post_content`).
4. `create-page` with `template: templates/marketing.php` and an `acf/hero` section is refused (not whitelisted); with `acf/cta` it succeeds.
5. `update-page` on a `templates/modules.php` page is refused with the cleanup message.
6. `create-post` with `external_link` sets the `link` format and `post_custom_link`.
7. `media-from-url` without `alt` is refused; with alt it returns an ID that `featured_image` accepts.
8. `set-status publish` without `confirm` is refused; with `confirm` by a user lacking `publish_pages` is refused; by an editor on the allowlist succeeds and the audit row shows it. With the allowlist empty only administrators reach the tools at all (decided September 27, 2026: keep administrators-only as the default; add editors one by one in Settings > UAMSWP MCP).
9. Rate limit: 21 writes in a minute returns `uamswp_rate_limited` on the 21st.
10. Audit table has one row per call, no payloads, and the "AI-assisted" badge shows in Pages list.
11. KB: `create-kb-article` with topics and related articles shows correctly in MinervaKB; `create-kb-topic` settings appear in the topic edit screen.

## Phase 2 acceptance

1. Phase 0 gate passes on three reference providers.
2. Create a location with hours repeater and parent; `post_parent` follows `location_parent_id`.
3. `link-content provider→location` mirrors on the location, and `mirrored` in the response matches what actually happened: most relationship pairs, condition→provider included, are two-way through ACF Extended (checked September 27, 2026). A link to a deleted post is dropped and listed in `dropped_missing`.
4. A `doc_editor` on the allowlist can create and update a provider but `set-status publish` is refused; `set-status pending` stores the site's `pending-review`. Off the allowlist the doc_editor gets 403. (Decided September 27, 2026: allowlisted people with provider rights may use the tools.)
5. A provider spotlight clinical resource gets the "Get to Know" title and frozen slug from the plugin.
6. Location alert fields produce a `warnings[]` entry.
7. `physician_portal` in input is rejected as derived; omitting it passes required checks; after save it equals the first location's portal.

## Phase 3 acceptance

1. Network activation on a multisite: `describe-site` on two subsites shows different templates and no clinical category.
2. People: `list-people-groups` reflects that site's taxonomy names; `create-person` never blanks fields (check with `$_POST` populated in a browser-context test).
3. Allowlist: a user not on the allowlist gets 401 at the transport even with a valid Application Password.
