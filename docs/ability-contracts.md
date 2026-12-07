# Ability Contracts

All abilities are namespaced `uamswp/` (MCP tool names use `uamswp-`). Every write accepts `dry_run: true`. Every error is a `WP_Error` with code `uamswp_*`; validation errors carry `data.errors[]` of `{field, message, candidates?}`.

Common write result:

```json
{"post_id": 123, "post_type": "page", "status": "draft", "title": "…", "slug": "…", "parent": 0,
 "edit_url": "…", "preview_url": "…", "permalink": "…", "derived": {"physician_full_name": "…"}, "warnings": []}
```

## uamswp-discovery (read-only)

| Ability | Input | Output |
|---|---|---|
| `describe-site` | none | site identity, theme options, integrations, active categories, page templates, ACF blocks, user caps, rules |
| `list-content-types` | none | post types with caps, taxonomies, applicable abilities |
| `get-schema` | `post_type` or `taxonomy` or `block` | JSON schema by field name; `derived_readonly`, `deprecated_hidden`, `conditional_logic`, `load_bearing_slugs` |
| `list-terms` | `taxonomy`, `search?`, `limit?` | terms with id, name, slug, parent, count |
| `search-content` | `post_type?`, `query?`, `status?`, `parent?`, `limit?` | results with id, title, slug, status, template, urls |
| `get-content` | `post_id`, `full?` | canonical record (`Content_Reader`) |
| `resolve-reference` | `reference`, `post_type?` or `taxonomy?` | `resolved` id or `candidates` |
| `list-modules-pages` | none | pages on `templates/modules.php` |
| `list-audit` | `limit?` (admins) | audit rows |

## uamswp-content

| Ability | Key inputs | Notes |
|---|---|---|
| `create-page` | `title`, `slug?`, `parent?`, `template?`, `excerpt?`, `featured_image?`, `sections?`, `fields?`, `client_token?` | `fields` are the page ACF fields (`page_title_options`, landing page heading/description, page attributes) |
| `update-page` | `post_id` + any of the above, `content_mode: replace|append` | refuses Modules-template pages |
| `create-post` | as page plus `categories?`, `tags?`, `external_link?` | `external_link` sets format `link` and `post_custom_link` |
| `update-post` | `post_id` + above | |
| `media-from-url` | `url`, `alt` (or `decorative`), `title?`, `caption?`, `credit?`, `source_url?`, `source_name?`, `attach_to?` | 20 MB cap; sets `_media_credit` and source meta the theme reads |
| `set-status` | `post_id`, `status: draft|pending|publish|private`, `confirm?` | publish/private require `confirm` and the type's publish cap |
| `trash-content` | `post_id`, `confirm` | destructive hint; trash only |

## uamswp-kb (MinervaKB detected)

| Ability | Key inputs |
|---|---|
| `create-kb-article` / `update-kb-article` | `title`, `sections`, `topics[]`, `tags[]`, `related_articles[]`, `restrict_role?`, `featured_image?`, `excerpt?` |
| `search-kb` | `query`, `topic?`, `limit?` |
| `list-kb-topics` | none |
| `create-kb-topic` | `name`, `slug?`, `description?`, `parent?`, `icon?`, `color?`, `image?` (writes `taxonomy_<tax>_<id>` option) |
| `create-faq` | `question`, `answer` (Markdown), `category?` |
| `kb-feedback-summary` | `limit?` (views, likes, dislikes per article, worst first) |

## uamswp-clinical (Find-a-Doc detected)

`create-<type>` and `update-<type>` for `provider`, `location`, `expertise`, `condition`, `treatment`, `clinical-resource`. Inputs: `title`, `slug?`, `excerpt?` (expertise only), `featured_image?`, `menu_order?`, `parent?` (expertise only; locations derive theirs), `fields` (by name; see `get-schema`), `client_token?`.

Permission: the type's `edit_*` capability (`edit_physicians`, `edit_locations`, …); updates check `edit_post` on the ID. Publishing is through `set-status` and needs `publish_physicians` and so on, which `doc_editor` and `doc_admin` do not hold.

Derived and rejected: provider `physician_full_name`, `physician_asp_filter`, `physician_region`, `physician_portal`; clinical resource `clinical_resource_asp_filter`; every field under a "Deprecated" tab.

Warnings: location `location_alert_*`, `location_closing`, `location_modified_hours`, `location_hidden` are accepted but flagged.

`link-content`: `{from, from_type, to, to_type, action: add|remove}`. Edge table in `Services\Clinical_Types::edge_fields()`. Response says whether Find-a-Doc mirrors the edge (`physician_locations`, `physician_expertise`, `location_expertise`, `expertise_associated`) or the caller must link the reverse side too.

## uamswp-people (People Showcase detected)

| Ability | Key inputs |
|---|---|
| `create-person` / `update-person` | `name`, `bio_markdown?`, `fields{}` (site-specific `_ps*` fields, schema from `list-people-groups`), `groups{}` (taxonomy => terms), `featured_image?`, `menu_order?` |
| `search-people` | `query`, `limit?` |
| `list-people-groups` | none: enabled taxonomies with labels and terms, plus field list |
| `reorder-people` | `ordered_ids[]` |

`_ps_lastname` ("Last, First") is derived on save; `_pssorttext` defaults to the title.
