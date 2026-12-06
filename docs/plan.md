# UAMSWP MCP Server: Plugin Plan

Prepared September 20, 2026. Grounded in `UAMS-Web/uams-2020` (theme v1.6.0), `UAMS-Web/UAMSWP-Find-a-Doc` (plugin v2.3.0), and the current state of the WordPress Abilities API and MCP Adapter. Each claim is labeled **[verified]** (re-derived from source or primary docs today), **[inferred]** (follows from verified facts but not directly tested), or **[assumed]** (needs confirmation from you or a live install).

---

## 1. Recommendation

Build **UAMSWP MCP** as a single WordPress plugin that registers every action as a WordPress Ability (`wp_register_ability`) and exposes a curated subset through the official **WordPress MCP Adapter** as a dedicated server at `/wp-json/mcp/uamswp`. Do not write the MCP JSON-RPC layer yourself.

The one piece of real engineering is not MCP at all. It is a **content service layer** that writes Find-a-Doc and theme content the way the admin UI does, by emulating the ACF form save (`acf_validate_values()` then `acf_save_post($post_id, $values)`). That single decision preserves every derivation, validation, bidirectional relationship sync, excerpt rule, FacetWP re-index, and Provider Spotlight rule already in the plugin. Any approach that calls `update_field()` directly will silently create broken records.

Ship in three phases: uamshealth.com generic content (pages, posts) first because it exercises the whole stack with the lowest data risk, then the six Find-a-Doc types, then the multisite installs with pages and posts only.

Why this over a custom endpoint: the adapter already handles transport, sessions, protocol negotiation, tool schemas, and error handling, and it is the layer ACF 6.8, the WordPress AI team, and the wordpress.org plugin directory MCP server all build on. Your effort goes into the domain layer, which is where the value and the risk are. The trade-offs and the case for a custom endpoint are in section 3.

---

## 2. What the code actually requires (the constraints that shape the design)

### 2.1 Find-a-Doc data model [verified]

Six custom post types, all `show_in_rest`, all gated by **custom capabilities** rather than `edit_posts`:

| Post type | Slug | Capability family | Hierarchical | Notes |
|---|---|---|---|---|
| Provider | `provider` | `*_physician(s)` | no | Featured image relabeled "Headshot"; title, author, thumbnail, revisions only |
| Location | `location` | `*_location(s)` | yes | `post_parent` is **derived** from ACF `location_parent_id` on save |
| Area of Expertise | `expertise` | `*_expertise(s)` plus `page` caps | yes | Has editor and excerpt |
| Condition | `condition` | `*_condition(s)` | no | |
| Treatment | `treatment` | `*_treatment(s)` | no | Labeled "Treatments and Procedures" |
| Clinical Resource | `clinical-resource` | `*_clinical_resource(s)` | no | No editor, no thumbnail support; type radio drives required fields |

Thirty-one taxonomies are registered (`condition`, `treatment`, `service_line`, `degree`, `patient_type`, `clinical_title`, `affiliation`, `language`, `portal`, `region`, `location_type`, `building`, `parking`, `board`, `school`, `academic_department`, and others). All have `meta_box_cb => false`: terms are assigned **only through ACF taxonomy fields**, never through the core term UI. Roughly half are not `show_in_rest`, so the core REST API cannot even list them. Three taxonomies referenced by ACF fields (`specialty`, `department`, `medical_term`) are commented out and unregistered.

All fields are ACF PRO local JSON in `assets/json/acf-tables/` and `assets/json/acf-json/` (58 groups). Provider and Location fields are mapped to **ACF Custom Database Tables** (`uamswp_physicians`, `uamswp_locations`) with `store_acf_values_in_core_meta` disabled, so those values are **not in `wp_postmeta`** and `update_post_meta()` writes go nowhere useful.

### 2.2 The save pipeline is form-bound [verified]

Every derivation in Find-a-Doc hangs on `acf/save_post` and reads `$_POST['acf']` keyed by **field key**, not field name:

| Priority | Handler | What it derives |
|---|---|---|
| 5 | `physician_save_post` | `physician_full_name`, `physician_asp_filter`, `physician_region` (from linked locations), `physician_portal` (from first linked location) |
| 5 | `uamswp_sync_acf_save_post` | Bidirectional sync: provider↔location, provider↔expertise, location↔expertise, expertise↔expertise |
| 5 | `clinical_title_save_post`, spotlight reconcile hooks | Term inheritance, spotlight ontology mirroring |
| 6 | `resources_save_post` | `clinical_resource_asp_filter` |
| 7 | `location_save_post` | Featured↔wayfinding image cross-fill, region from parent |
| 10 | `_acf_do_save_post` (ACF core) | Actually writes the values |
| 10 | `update_facetwp_index` | FacetWP re-index (without this the record never appears in archives or facets) |
| 20 | `location_save_post_after`, `uamswp_spotlight_sync_title`, `uamswp_spotlight_save` | `post_parent` for locations; spotlight title "Get to Know …" and frozen slug |
| 50 | `custom_excerpt_acf` | `post_excerpt` from short bio, short description, or truncated long text |

Required-field validation is `acf/validate_value`, also form-only. Image aspect-ratio validation and spotlight Q&A minimums live there too.

**Consequence:** `wp_insert_post()` plus `update_field()` bypasses all of it. The MCP layer must reproduce the form save. ACF's own API supports this: `acf_save_post( $post_id, $values )` overrides `$_POST['acf']` with `$values` and fires `acf/save_post` [verified in ACF PRO source bundled with the theme; the signature is unchanged in current ACF 6.x per ACF documentation, **inferred**]. `acf_validate_values( $values, 'acf' )` runs the same validators and populates `acf_get_validation_errors()`.

### 2.3 Roles that exist today [verified]

`doc_editor` (Doc Profile Editor) and `doc_admin` (Doc Profile Admin) can edit providers and locations but **cannot publish** them. Administrators are granted the full custom cap set on `admin_init`. This maps directly onto the MCP permission model: an MCP service account with `doc_editor` can draft, and only a human with `publish_physicians` can publish.

### 2.4 How pages are composed in UAMS 2020 [verified]

Three coexisting systems, selected by `_wp_page_template`:

| Template value | Editor | Content model |
|---|---|---|
| default (empty) | Gutenberg | Core blocks plus 14 theme ACF blocks (`acf/action-bar`, `acf/call-out`, `acf/cta`, `acf/hero`, `acf/link-list`, `acf/uams-news`, `acf/text-overlay`, `acf/image-side`, `acf/text-stacked`, `acf/livewhale-calendar`, `acf/uams-gallery`, `acf/uams-content`, `acf/counter-list`, `acf/uams-section` with InnerBlocks) plus Find-a-Doc's `acf/fad-providers`, `acf/fad-locations`, `acf/fad-recognitions` |
| `templates/marketing.php` | Gutenberg, whitelisted | Only the marketing block list in `functions.php:1083-1109`; `acf/uams-content` only for `manage_options` users; no nav, no breadcrumbs, header restricted to `landingpage` or `hero` |
| `templates/modules.php` | **No editor** | ACF Flexible Content field `uamswp_modules` with 15 layouts (same field names as the blocks, keys suffixed `_m` instead of `_b`), stored in an ACF custom table |

Page header behavior is ACF post meta: `page_title_options` (`none`, `hidden`, `graphic`, `landingpage`, `hero`), `page_landing_page_heading` (max 62 chars), `page_landing_page_description` (max 117), `page_landing_page_cover_image` (required for `landingpage`), `page_hero` group. Sidebar attributes: `page_subsection`, `page_hide_breadcrumbs`, `page_hide_from_menu`, `page_hide_child_menu`, `page_nav_alt_name`. Posts: `post_title_options`, `post_cover_image`, `post_hide_author`, and `post_custom_link` with the `link` post format for external stories.

`theme.json` locks down colors, spacing, and typography entirely; the design vocabulary is the background-color choice set (`bg-auto`, `bg-white`, `bg-gray`, `bg-red`, `bg-black`, `bg-blue`, `bg-green`, `bg-teal`, `bg-eggplant`, `bg-orange`) and the block field schemas, not editor styles. That is good news: an LLM given the block schema cannot produce off-brand pages.

`uamswp-plugin-gutenberg` (the WSU-derived `uamswp/*` native blocks) registers no post types and appears to belong to the separate WDS 2.0 theme line, not UAMS 2020 [**inferred** from its plugin header and the absence of `uamswp/*` names in the theme whitelists]. Brent confirms it is WDS-only; it is out of scope.

### 2.5 Prerequisites on the hosting side [verified versions, stated by Brent]

The Abilities API shipped in WordPress 6.9 (December 2025); the MCP Adapter 0.6.1 requires 6.9+ and PHP 7.4+, and since 0.6.0 no longer supports the standalone Abilities API feature plugin [verified].

An install can run the recommended stack only on WordPress 6.9 or later, where the Abilities API is in core. The Phase 1 and Phase 2 target install must meet that before any of the plugin ships to it; the other installs on the same theme already do, so theme compatibility is already proven.

**This is the single gating item.** If the target install is below 6.9, the fix is a WordPress core upgrade to 7.0.x. ACF PRO should move to a current release in the same window: `acf_save_post($post_id, $values)` exists in both old and current releases, so the writer design does not depend on the ACF upgrade, but an older ACF release has not been tested against WordPress 7.0 by its vendor and falls behind on security releases.

Phase 0 therefore starts with confirming the target install's WordPress and ACF PRO releases and the reason for any gap (a plugin incompatibility, a hosting policy, or simply not yet done), then a staging clone upgraded to 7.0.5 with Find-a-Doc, FacetWP, and the Press Ganey cron exercised before production follows.

If the upgrade is blocked, the fallback is the custom endpoint path from section 3 for that one install only: the same abilities registered through a thin compatibility shim that calls them from a plugin-owned REST route. That is roughly two extra weeks and a second transport to maintain, so it is the fallback, not the plan.

---

## 3. Architecture decision: Abilities API + MCP Adapter versus a custom endpoint

| Criterion | Abilities API + MCP Adapter | Custom MCP endpoint in the plugin |
|---|---|---|
| Protocol work | None. Adapter implements Streamable HTTP, sessions, tool listing, schema wrapping, error codes | You implement JSON-RPC, `initialize`, `tools/list`, `tools/call`, session or stateless handling, and keep up with spec revisions (2025-11-25 today, 2026-07-28 next) |
| Auth | WordPress REST auth: Application Passwords over HTTPS, plus a transport permission callback. No OAuth server included | Same options; you could add OAuth 2.1 yourself, which is a large surface to get right |
| Reuse | Every ability is also callable via `/wp-json/wp-abilities/v1/…/run`, by WP-CLI (`wp mcp-adapter serve`), and by future core AI features. ACF 6.8 already registers abilities for ACF-managed content | Locked to your endpoint |
| Maturity | 0.x semver, three breaking releases so far, library bundling deprecated in favor of the canonical plugin, wordpress.org listing not yet live | Fully under your control |
| Protocol version | 2025-11-25 sessions; 2026-07-28 support is an open PR (#310) | You choose |
| Maintenance owner | WordPress project | Your team of four |

**Verdict:** Adapter. The maturity risk is real but bounded: pin the adapter version, declare `Requires Plugins: mcp-adapter`, and keep all domain logic in abilities so the transport can be swapped. The one scenario that would flip this is the target install staying below WordPress 6.9 (section 2.5); then a custom endpoint for that one site becomes the fallback, and the abilities layer is still the right investment.

Build the abilities so they work with **or without** the adapter: they are useful through REST and WP-CLI on day one, and the MCP surface is a configuration on top.

---

## 4. Plugin design

### 4.1 Layout

```
uamswp-mcp/
  uamswp-mcp.php                 header: Requires Plugins: mcp-adapter, advanced-custom-fields-pro
  includes/
    class-plugin.php             bootstrap, dependency checks, feature flags
    abilities/
      registry.php               wp_abilities_api_init: registers categories + all abilities
      discovery/                 describe-site, list-content-types, list-terms, search-content, get-content, get-schema
      generic/                   create-page, update-page, create-post, update-post, set-header, set-status, media-from-url
      fad/                       create/update provider, location, expertise, condition, treatment, clinical-resource; link-relationships
    services/
      class-acf-writer.php       the form-save emulation (validate, save, collect errors)
      class-block-compiler.php   section spec -> Gutenberg block markup for acf/* blocks
      class-modules-compiler.php section spec -> uamswp_modules flexible content rows
      class-reference-resolver.php  names -> post IDs / term IDs with fuzzy match and disambiguation
      class-media.php            sideload from URL, alt text required, aspect-ratio pre-check
      class-audit-log.php        custom table uamswp_mcp_audit
      class-rate-limiter.php     transient/object-cache counters per user + ability
    schemas/                     JSON Schema files, one per ability, generated from ACF groups where possible
  admin/                         settings page: enabled abilities, service accounts, log viewer
  tests/                         PHPUnit + WP test suite; fixtures for each post type
```

### 4.2 The ACF writer (the load-bearing component)

```php
$values = [ 'field_physician_first_name' => 'Jane', /* keyed by FIELD KEY */ ];
acf_validate_values( $values, 'acf' );
$errors = acf_get_validation_errors();
if ( $errors ) { return structured error list; }
$post_id = wp_insert_post( [ 'post_type' => 'provider', 'post_status' => 'draft', 'post_title' => $title ] );
acf_save_post( $post_id, $values );   // fires the full acf/save_post chain, priority 5 through 50
```

Design rules:

1. Callers pass **field names**; the writer maps names to keys using `acf_get_field_groups()` for the target post type and rejects unknown names. The LLM never sees ACF keys.
2. Taxonomy fields accept term **names or slugs**; the resolver returns IDs and refuses ambiguous matches with a candidate list rather than guessing. Load-bearing slugs are documented in the schema: `uams-mychart` (portal), `english` (language), `central` (region).
3. Relationship fields accept titles or IDs, resolved the same way. For provider↔location and the other synced pairs, only one side is written; the plugin's own sync handles the reverse.
4. Derived fields (`physician_full_name`, `physician_region`, `physician_portal`, `physician_asp_filter`, `post_parent` on locations, `post_excerpt`, spotlight title and slug) are **rejected as input** so callers cannot desynchronize them.
5. Every write runs inside a transaction-like guard: insert as `draft` or `auto-draft`, validate, save, then re-read and return the canonical record. On validation failure the auto-draft is deleted.
6. `dry_run: true` runs validation and resolution and returns what would be written, nothing else. Every write ability supports it.
7. Updates accept partial payloads: the writer loads current values via `get_fields($post_id, false)` (raw), overlays the changes, and submits the merged set so the priority-5 handlers see the whole record the way the form would send it.

### 4.3 Page composition compiler

Rather than asking the model to emit raw block HTML, the `create-page` and `update-page` abilities take a **section spec**: an ordered array of typed sections whose schemas mirror the ACF block field groups (heading, body, background color, CTA link with accessibility description, and so on). The compiler emits `<!-- wp:acf/cta {"name":"acf/cta","data":{...},"mode":"auto","align":"full"} /-->` markup for Gutenberg pages, or `uamswp_modules` rows for `templates/modules.php` pages, from the same spec. Prose sections compile to core `paragraph`, `heading`, `list`, and `image` blocks from Markdown.

This gives three things: the model gets a small, typed vocabulary; the compiler enforces the marketing-template whitelist and the `manage_options` rule for `acf/uams-content`; and every generated page is structurally identical to a hand-built one. The exact ACF block `data` serialization (field name plus underscore-prefixed key with `_b` suffix) must be confirmed against a page saved in the live editor before Phase 1 ships [**inferred** from ACF block conventions; no serialized example exists in either repo].

### 4.4 Ability catalog

Naming: `uamswp/<verb>-<noun>`; the adapter exposes them as `uamswp-<verb>-<noun>`. Annotations set honestly so clients can gate confirmations and REST picks the right HTTP method.

**Discovery (readonly, idempotent)**

| Ability | Purpose |
|---|---|
| `describe-site` | Site identity from theme options (`uamswp_template`, `uamswp_location`, subsite), active templates, whether Find-a-Doc is active, current user's effective caps |
| `list-content-types` | Post types with their capability families, supported templates, and which abilities apply |
| `get-schema` | Field schema for a post type, block, or module layout, generated from ACF groups: names, types, required, choices, maxlengths, load-bearing slugs |
| `list-terms` | Terms for any taxonomy, including the ones not exposed to core REST |
| `search-content` | Title, slug, and ACF-aware search across a post type with status filter; returns IDs, titles, URLs, edit links |
| `get-content` | Full canonical record (post fields, ACF values by name, resolved relationships, template, header options), sanitized for LLM consumption |
| `resolve-reference` | Name → ID for locations, providers, expertise, terms, with candidates on ambiguity |

**Generic content (all sites)**

| Ability | Annotations | Notes |
|---|---|---|
| `create-page` | idempotent via `client_token` | Title, slug, parent, template, header options, section spec, page attributes; returns draft ID and preview URL |
| `update-page` | idempotent | Partial update; optional section replacement or append |
| `create-post` / `update-post` | idempotent | Categories, featured image, excerpt, `post_hide_author`, external link via `post_custom_link` + `link` format |
| `set-featured-image` | idempotent | By attachment ID or `media-from-url`; alt text required |
| `media-from-url` | | Sideloads, sets alt, credit (`_media_credit`), source URL; enforces size and aspect ratio for the target field |
| `set-status` | **destructive: false, but gated** | `draft` → `pending` always allowed; → `publish` requires the publish cap for that type **and** `confirm: true`; `trash` is a separate ability |
| `trash-content` | destructive | Never deletes permanently |

**uamshealth.com Find-a-Doc**

| Ability | Notes |
|---|---|
| `create-provider` / `update-provider` | Required set enforced: first and last name, gender, languages, five yes/no clinical flags, clinical title, service line, NPI, PID, patient types, portal, locations, affiliation, GMB category and exclusion. NPI checked with the Luhn-style check digit before save. NPPES lookup is deferred: the registry is public and free, so a read-only `lookup-npi` ability can be added later to prefill degree and specialty once the content manager who owns profiles says it would save time |
| `create-location` / `update-location` | Address, region, phone masks, hours repeater, parent location; alert and closing blocks accepted but flagged in the response as high-visibility changes |
| `create-expertise` / `update-expertise` | Excerpt and featured image required; associated expertise, providers, locations |
| `create-condition` / `create-treatment` and updates | MedlinePlus code type and ID, alternate names, CTA repeater, relationships, schema.org clones by name |
| `create-clinical-resource` / `update-clinical-resource` | Type-driven required fields; `provider_spotlight` type accepts a provider and Q&A rows and lets the plugin set title and slug |
| `link-content` | One ability for relationship edges: `{from, to, edge}` where edge is one of the documented field pairs; writes the owning side and reports the mirrored result |

Every write returns `{id, status, edit_url, preview_url, warnings[], derived{}}` where `derived` shows what the save chain computed (full name, region, portal, excerpt) so the model can confirm it to the user.

### 4.5 Ability categories and MCP servers

Register three ability categories: `uamswp-discovery`, `uamswp-content`, `uamswp-clinical`. Create one MCP server, `uamswp`, whose tool list is the union, but let the admin settings page toggle abilities per site. Leave the adapter's default server disabled (`mcp_adapter_create_default_server` → `__return_false`) so the only MCP surface on a UAMS site is the curated one.

On the multisite installs (Phase 3) the same plugin activates network-wide with `uamswp-clinical` absent, because Find-a-Doc is not active there.

---

## 5. Authentication, authorization, and governance

**Identity.** One WordPress user per human operator, never a shared account. Application Passwords over HTTPS are the transport credential for both Claude Code (`claude mcp add --transport http uamswp https://uamshealth.com/wp-json/mcp/uamswp --header "Authorization: Basic …"`) and Claude Desktop via the `@automattic/mcp-wordpress-remote` proxy. Claude.ai custom connectors and Cowork need either the static-headers connector path (beta, org-admin only, and whether it accepts a Basic scheme is unverified) or an OAuth 2.1 authorization server on the site. Treat OAuth as a Phase 3 decision after the Claude approval packet lands with the AI Governance Committee; do not build it in Phase 1.

**Transport gate.** Server permission callback: `current_user_can('edit_posts')` and the user is in an allowlist option `uamswp_mcp_users`. Subscribers and unlisted editors get a 401 even with a valid application password.

**Per-ability gate.** `permission_callback` checks the exact capability the admin UI would check: `edit_physicians` to draft a provider, `publish_physicians` to publish one, `edit_post` on the specific ID for updates. Existing `doc_editor` and `doc_admin` roles carry over unchanged; a new `uamswp_mcp_operator` role is not needed.

**Human in the loop.** Default status is `draft`. Publishing requires `confirm: true` in the call, the publish capability, and is logged with the operator identity. Location alerts, closings, and modified hours are accepted but returned with a `warnings[]` entry so the client surfaces them. Nothing is ever permanently deleted through MCP.

**Rate limiting.** Neither core nor the adapter ships one [verified]. Implement in the transport callback: per-user sliding window (for example 60 calls per minute, 10 writes per minute) using the object cache, with `429` and a JSON-RPC error.

**Audit.** Hook `wp_ability_invoked` (WordPress 7.1, fires on every attempt including denied and invalid) and the adapter's observability handler to write `{time, user, ability, post_id, input_hash, outcome, session}` to `uamswp_mcp_audit`. Expose it in the admin page and as a readonly `list-audit` ability for administrators. Retain 180 days [assumed].

**Prompt injection.** Content returned by `get-content` and `search-content` is data written by other editors and, for clinical resources, syndicated sources. Return structured fields, strip tags from free text (`wp_strip_all_tags`), truncate long WYSIWYG fields with a `truncated: true` flag and a separate `get-field` call to fetch the rest, and mark those fields `untrusted` in the schema description.

**HIPAA and PHI.** These content types are marketing content, not patient data. The plugin should still refuse to write anything into fields that look like free-text contact submissions, and the audit log must not store full input payloads, only hashes and field names, so a pasted PHI mistake is not persisted twice.

---

## 6. Phased roadmap

**Phase 0: Upgrade and gating (2 to 3 weeks)**
Establish why the target install is below WordPress 6.9, upgrade a staging clone to WordPress 7.0.5 and ACF PRO current, regression-test Find-a-Doc (archives, FacetWP facets, provider save, Press Ganey cron), then schedule the production upgrade; install MCP Adapter on the staging clone; verify `acf_save_post($id, $values)` fires the Find-a-Doc chain by creating one provider programmatically on staging and diffing against a form-created twin (full name, region, portal, excerpt, FacetWP index, custom table rows). Capture one serialized `acf/cta` block from a saved page to lock the compiler format. Run the `list-modules-pages` query (below) so the remaining `templates/modules.php` pages can be cleaned up by hand. Exit criterion: the staging clone on 7.0.5 with the diff empty.

**Phase 1: Generic content on uamshealth.com (3 to 4 weeks)**
Discovery abilities, `create-page`, `update-page`, `create-post`, `update-post`, `media-from-url`, `set-status`, block compiler for the default and marketing templates, audit log, rate limiter, admin settings page. Add the MinervaKB abilities (section 8.2) here; they reuse the same compiler and cost about two days. Integration tests against the WP test suite with the theme active. Pilot operators are Brent and Josh using Claude Code with Application Passwords on staging, then production with draft-only rights. No OAuth work in this phase.

**Phase 2: Find-a-Doc types (4 to 6 weeks)**
The ACF writer hardened for custom tables and repeaters; providers and locations first (largest field sets, strictest requirements), then expertise, conditions, treatments, clinical resources, `link-content`. NPI validation. Pilot with the content manager who owns provider profiles. Exit criterion: 20 real provider edits made through MCP with zero manual cleanup.

**Phase 3: Multisite rollout and connector auth (3 to 4 weeks)**
Network activation on the 30+ installs with the clinical category disabled; per-site ability toggles; People Showcase abilities (section 8.1); decide OAuth versus static headers for Claude.ai and Cowork based on the governance outcome; training materials in the communications.uams.edu/web KB; no modules compiler: the handful of remaining `templates/modules.php` pages are a cleanup backlog, so the plugin ships a read-only `list-modules-pages` discovery ability (pages by template, with edit links) and `update-page` refuses to write to a modules page with a message pointing at the cleanup.

**Deferred, deliberately:** NPPES prefill, the modules compiler, bulk import abilities, taxonomy term creation (the term field groups such as `clinical_title` with ~48 NUCC fields are a governance question, not a tooling one), Press Ganey or PubMed refresh triggers, anything that touches www.uams.edu (static HTML, outside WordPress).

---

## 7. Risks, ranked

1. **Form-save emulation drifts from the admin path.** Mitigation: the Phase 0 diff test becomes a permanent CI test that creates a provider both ways and compares every column and meta row. Highest impact, moderate likelihood.
2. **MCP Adapter breaking changes.** 0.x, three breaking releases in a year, protocol 2026-07-28 not yet supported. Mitigation: pin the version, abilities are transport-independent, budget a half day per adapter upgrade.
3. **Hosting version gate.** If any install is below WordPress 6.9, the Abilities API is absent. Mitigation: Phase 0 check; fallback is the abilities layer behind a thin custom REST route until the host upgrades.
4. **Block serialization mismatch.** A wrong `data` shape renders as an empty block with no error. Mitigation: capture real markup in Phase 0; add a render-and-compare test.
5. **Over-permissive service accounts.** An admin application password handed to an agent bypasses every gate. Mitigation: allowlist option, no admin accounts in the allowlist, audit log review as part of the quarterly sitemap-diff routine.
6. **Governance.** Claude is a registered addition to Copilot, and a BAA is not available below Enterprise. The plugin never handles PHI, but the approval packet should name it explicitly so the Committee sees a tool that drafts marketing content under existing WordPress roles, not a new data flow.
7. **Editor trust.** Content managers embedded in Cancer, Regional Campuses, and Medicine will see AI-drafted pages appear in their queues. Mitigation: drafts carry a post meta `_uamswp_mcp_origin` and an admin-column badge so provenance is visible before publish.

---

## 8. Additional integrations: People Showcase and MinervaKB

Both plugins were read from the unzipped copies in your Downloads folder (People Showcase 2.2.6.4, MinervaKB 1.6.6.3). Both fit the plan without changing the architecture; each becomes one ability category, toggled per site. Neither uses ACF, so neither goes through the ACF writer. Both are simpler than Find-a-Doc, with one trap each.

### 8.1 UAMSWP People Showcase [verified]

A UAMS fork of a commercial team-showcase plugin. One post type, `uamspeople`, `capability_type => post` (so ordinary `edit_posts` and `publish_posts` govern it), supports title, editor, thumbnail, excerpt-less, page-attributes (menu_order drives display order), author. `show_in_rest` is **only true when the "block editor" option is enabled** in plugin settings; on sites where it is off, the core REST API cannot see people at all, which is one more reason the abilities layer, not core REST, is the integration surface.

Up to four hierarchical taxonomies, all named from settings: `uamspeople-categories` (always on, default label "Groups"), and `uamspeople-taxonomy`, `uamspeople-ctaxonomy`, `uamspeople-dtaxonomy` (each enabled by an option). Labels vary per site, so `get-schema` must read `uamspeople_taxonomy_slots()` at runtime rather than hardcoding names.

Fields are plain post meta with `_ps` prefix, defined by the `uamspeople_custom_fields` filter: `_psfreehtml` (short bio, wysiwyg), `_psposition` (job title), `_psemail`, `_pslocation`, `_pstel`, `_psfax`, `_pspersonal` and `_pspersonalanchor` (UAMS Health provider profile URL and link text), `_psdeptweb` and `_psdeptwebanchor` (academic profile), `_pstriweb` and `_pstriwebanchor` (TRI research profile), `_pstwitter`, `_psyoutube`, `_psuser` (linked WP user), `_pssorttext`, `_pssortpriority`, plus `_psbirthday`. Administrators can add more through a semicolon-delimited textarea in settings, which the same filter parses into `_ps<name>` keys, so the schema must be generated from the filter output per site, not from a static list.

Save-time behavior on `save_post_uamspeople`: `uamspeople_lastname_custom_field` derives `_ps_lastname` as "Last, First Middle" from the title (safe for programmatic saves, it reads the post, not the form); `uamspeople_save_info` writes every custom field from `$_POST` **only when `$_POST` is non-empty**; `uamspeople_metabox_save` bails unless its own nonce and field are present. The trap: a JSON MCP request has an empty `$_POST`, so a programmatic save is clean, but any future ability that is triggered from an admin-ajax or form-post context would have `uamspeople_save_info` blank every `_ps*` field. The writer must call `wp_insert_post` and `update_post_meta` with `$_POST` guaranteed empty (assert it, and unset the `uamspeople_save_info` hook for the duration of the write as belt and braces).

Display is by shortcode (`[show-people]`, `[show-people-search]`, `[show-people-info]`, `[show-people-count]`) and a per-person `_uamspeople_page_template` meta. The People Showcase link to uamshealth.com provider profiles is a plain URL in `_pspersonal`, not a relationship, so cross-site linking is string-level.

Abilities (`uamswp-people` category): `create-person`, `update-person`, `search-people`, `get-person`, `list-people-groups` (runtime taxonomy names and terms), `reorder-people` (writes `menu_order`, since the admin drag-to-reorder is AJAX-only), and a section type in the page compiler that emits the `[show-people]` shortcode with validated attributes so a page can include a filtered staff list. Effort: small. This lands in **Phase 3** alongside the multisite rollout, because People Showcase is a departmental-site plugin, not a uamshealth.com one [assumed; confirm which installs run it].

### 8.2 UAMSWP MinervaKB [verified]

A UAMS fork of the commercial MinervaKB plugin (KonstruktStudio) with template modifications: the article and topic wrappers emit UAMS 2020 module classes (`uams-module alignfull bg-auto`, `graphic-title bg-red`), and MinervaKB's own breadcrumbs, topic titles, and home-page topic customization are disabled in favor of theme behavior. The fork does not change the data model.

Post types and taxonomies are named from options: article CPT default `kb` (option `article_cpt`), topics `kbtopic` (hierarchical, option `article_cpt_category`), tags `kbtag`, optional `mkb_version`, plus `mkb_faq` with `mkb_faq_category` (unless FAQ is disabled) and `mkb_feedback`. All are `show_in_rest => true`, `capability_type => post`, and articles support title, editor, excerpt, thumbnail, author, comments, revisions. Article body is ordinary block or classic content, with MinervaKB shortcodes for tips, warnings, and related links.

Article meta is small: `_mkb_related_articles`, `_mkb_article_attachments`, `_mkb_restrict_role`, and the counters `_mkb_views`, `_mkb_likes`, `_mkb_dislikes` (never written by MCP). The `save_post` handler requires the `mkb_save_article` nonce, so it is form-only, but since it only does `update_post_meta`, a programmatic write that sets the same keys directly is equivalent and complete. Topic settings (icon, image, color, `topic_parent` home page) are stored in a **site option** named `taxonomy_<topic_taxonomy>_<term_id>`, not term meta, so `create-kb-topic` must write that option array. The KB home page is a normal page with a `_mkb_page_sections` layout array; leave that to humans.

Abilities (`uamswp-kb` category): `create-kb-article` (title, Markdown or section spec body, topics, tags, excerpt, related articles, restriction role), `update-kb-article`, `search-kb`, `get-kb-article`, `list-kb-topics`, `create-kb-topic`, `create-faq`, and a read-only `kb-feedback-summary` that exposes `mkb_feedback` and the like/dislike counters so a content manager can ask which articles are underperforming. Effort: small. Two things make this worth **Phase 1** rather than Phase 3: the KB is the natural home for the web governance and training content on communications.uams.edu/web, so "draft a KB article from this Markdown" is immediately useful to your own team, and the article content model is the same Gutenberg pipeline the page compiler already has to support, so it costs almost nothing extra [assumed that communications.uams.edu runs MinervaKB; confirm].

### 8.3 Revised catalog and phasing

| Category | Post types | Writer | Phase |
|---|---|---|---|
| `uamswp-discovery` | all | read-only | 1 |
| `uamswp-content` | page, post | block compiler | 1 |
| `uamswp-kb` | kb, kbtopic, kbtag, mkb_faq | post meta + block compiler | 1 |
| `uamswp-clinical` | provider, location, expertise, condition, treatment, clinical-resource | ACF form-save emulation | 2 |
| `uamswp-people` | uamspeople + 4 taxonomies | post meta, `$_POST` guard | 3 |

The admin settings page detects which of Find-a-Doc, People Showcase, and MinervaKB are active and registers only the matching categories, so a single plugin build serves every install.

## 9. Decisions recorded and what remains open

Settled by Brent on September 20, 2026: the Phase 1 and Phase 2 target install is the one that has to move to WordPress 7.0.x, and every other install already runs it; `uamswp-plugin-gutenberg` is WDS-only and out of scope; a small number of pages remain on `templates/modules.php` and are a cleanup backlog rather than a supported target; MinervaKB and People Showcase may be active on any install, with People Showcase not active on the target install; Phase 1 pilots are Brent and Josh on Claude Code, so Application Passwords are sufficient until Phase 3; the Statamic timeline does not change scope; NPPES prefill is undecided and is deferred as a later read-only ability.

Still open:

1. Why the target install is below WordPress 6.9, and who owns the production upgrade window. This gates everything.
2. Which install hosts the MinervaKB instance for web governance content (assumed communications.uams.edu).
3. Whether the People Showcase block-editor option is enabled on any install (it controls `show_in_rest` and therefore whether the core editor is even in play for people).

## Appendix A: Source anchors

- CPT registration: `UAMSWP-Find-a-Doc/includes/class.fad-custom-post.php` lines 71, 143, 219, 293, 367, 441
- Roles: same file, lines 2906 to 2963; caps on `admin_init` lines 2978 to 3040
- Save chain: `includes/class.fad-acf-functions.php` lines 185, 207, 441, 657, 728, 933, 1113, 2193, 2319
- `$_POST['acf']` dependency: same file, lines 216 to 330 and 935 to 1006
- Custom tables: same file, lines 16 to 26; `assets/json/acf-tables/table_uamswp_physicians.json`, `table_uamswp_locations.json`
- ACF `acf_save_post($post_id, $values)`: `includes/acf-form-functions.php` line 115 in the bundled ACF PRO 5.8.3
- Marketing block whitelist: `uams-2020/functions.php` lines 1083 to 1109
- Editor disabled on modules template: `uams-2020/lib/misc.php` lines 202 to 255
- Theme ACF blocks: `uams-2020/lib/blocks.php` lines 13 to 223; field groups in `lib/meta-box.php` lines 1528, 1816, 2014, 2123, 2250, 2322
- Modules layouts: `uams-2020/acf_fields/modules.php` lines 46 to 407; renderer `lib/modules.php`

## Appendix B: External references

- Abilities API in WordPress 6.9: make.wordpress.org/core/2025/11/10/abilities-api-in-wordpress-6-9/
- Abilities API improvements in 7.1 (including `wp_ability_invoked`): make.wordpress.org/core/2026/07/31/abilities-api-improvements-in-wordpress-7-1/
- MCP Adapter repository and docs (0.6.1, August 13, 2026): github.com/WordPress/mcp-adapter
- Adapter transport permissions guide: `docs/guides/transport-permissions.md` in that repository
- ACF 6.8 Abilities API support: advancedcustomfields.com/resources/abilities-api/
- MCP specification 2026-07-28 changelog: modelcontextprotocol.io/specification/2026-07-28/changelog
- Claude custom connectors and auth types: support.claude.com/en/articles/11175166
- Claude Code MCP configuration: code.claude.com/docs/en/mcp
