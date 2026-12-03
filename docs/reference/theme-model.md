I have everything needed. Here is the reference.

Source-derived reference generated September 20, 2026 from UAMS-Web/uams-2020 (v1.6.0) and uamswp-plugin-gutenberg (WDS-only, out of scope). Paths are relative to those repositories.

---

# UAMS Page/Post Composition Reference

Repos: `uams-2020` (Genesis child theme) and `uamswp-plugin-gutenberg` (WP plugin, v1.16.0).

**Big picture:** there are **three distinct, coexisting page-building systems**:

1. **ACF Flexible Content "modules"**, legacy, only on the `templates/modules.php` page template. Editor is disabled on that template.
2. **ACF Blocks (`acf/*`)**, registered by the theme in `lib/blocks.php`, rendered by `blocks/*.php`, share the same field definitions as the modules via `acf_fields/*.php` + a `$suffix` variable.
3. **Native JS blocks (`uamswp/*`)**, registered by `uamswp-plugin-gutenberg`, server-rendered via `render_callback`, no `block.json`.

---

## 1. Page templates & template selection

Templates are selected via WordPress `_wp_page_template` post meta, whose value is the path relative to the theme root (e.g. `templates/modules.php`). The `templates/` subfolder is registered by Genesis/WP's standard subdirectory template scan.

| `_wp_page_template` value | File | Template Name | What it does |
|---|---|---|---|
| `templates/marketing.php` | `uams-2020/templates/marketing.php` | **Marketing Landing Page** | Removes post meta, primary nav (`genesis_do_nav`, `custom_nav_menu`), breadcrumbs, and the child-page menu (`uamswp_list_child_pages`). Replaces the default `page_options` header hook with `mlp_header_options()` (L40-41), which supports only `landingpage` and `hero` title options. Calls `genesis()` (L87), content is the normal Gutenberg block editor, restricted to a whitelist (see §3). |
| `templates/modules.php` | `.../templates/modules.php` | **Modules** | Forces full-width layout, removes sidebar, **replaces `genesis_do_post_content` with `uamswp_modules_display()`** (L13-18) which calls `uamswp_modules()`. This is the ACF Flexible Content landing-page builder. |
| `templates/page_landing.php` | `.../templates/page_landing.php` | **Landing** | Nearly all logic commented out; only adds `sr-only` to `entry-title` (L48-53). Legacy. |
| `home.php` | `.../home.php` | **Posts Home** | Blog index. Filters `genesis_post_title_output` to `<h2 class="module-title">` (L6-10) and appends a "Read More" `btn btn-outline-primary` to the excerpt (L12-16). |
| `page_blog.php` | `.../page_blog.php` | **Blog** | Just `genesis()`. Adds body class `blog` via `uamswp_body_class` (`lib/misc.php:71-77`). |
| `page_archive.php` | `.../page_archive.php` | **Archive** | Replaces content with `genesis_sitemap()`. |
| `search.php` | `.../search.php` | (search results, 827 lines) | Not a page template. |

**Editor disabling by template**, `lib/misc.php:202-255`:
- `uamswp_disable_editor()` has `$excluded_templates = array( 'templates/modules.php' )` (L205).
- `uamswp_disable_gutenberg()` filters `use_block_editor_for_post_type` and `gutenberg_can_edit_post_type` (L237-238).
- `uamswp_disable_classic_editor()` calls `remove_post_type_support('page','editor')` (L250).

So: **`templates/modules.php` → no block editor at all, ACF Flexible Content only. Everything else → Gutenberg.**

---

## 2. ACF field groups

### 2.1 How the shared field files work

`acf_fields/*.php` each `return array(...)` of ACF field definitions. Every field `key` is suffixed with a PHP variable `$suffix` so the same file can be included twice with different keys:

- `lib/blocks.php:228`, `$suffix = '_b';` (**Blocks**)
- `lib/meta-box.php:2304`, `$suffix = "_m";` (**Modules**)

Field **`name`s are identical** in both contexts (e.g. `call_out_heading`); only keys differ. `lib/acf.php` is entirely commented out, it does nothing.

### 2.2 Field groups registered in `lib/meta-box.php`

| Line | Key | Title | Location |
|---|---|---|---|
| 34 | `group_uams_theme_settings` | Theme Settings | `options_page == uamswp-settings` |
| 1185 | `group_uamswp_phone` | Phone | `options_page == uamswp-settings` |
| 1424 | `group_uamswp_gtm` | Tag Manager | `options_page == uamswp-settings` |
| 1528 | `group_page_header_options` | Header Options | `post_type == page` **AND** `post_template != templates/marketing.php` |
| 1816 | `group_page_header_options_mlp` | Marketing Landing Page Header Options | `post_type == page` **AND** `post_template == templates/marketing.php` |
| 2014 | `group_post_header_options` | Header Options | `post_type == post` |
| 2123 | `group_page_attributes` | UAMS Page Attributes | `post_type == page`, `position => side` |
| 2250 | `group_5d893f05c1c49` | UAMS Post Options | `post_type == post`, `position => side` |
| 2322 | `group_5d1263f48f6fb` | **UAMS Modules** | **`page_template == templates/modules.php`**, `position => acf_after_title` |

Options page created at `lib/meta-box.php:19`, `acf_add_options_page(['menu_slug'=>'uamswp-settings','capability'=>'edit_posts'])`. ACF admin UI hidden from non-admins (`acf/settings/show_admin`, L9-15).

### 2.3 `group_uams_theme_settings` (options page), meta keys

All stored as ACF options (`options` post id), names as listed:

| name | type | req | choices |
|---|---|---|---|
| `uamswp_template` | select | 1 | `uams`=UAMS.edu, `health`=UAMS Health, `inside`=Inside, `institute`=Institute |
| `uamswp_location` | select | 1 | `uams`=Main Campus, `nw-campus`, `regional-campus`, `advancement` |
| `uamswp_regional_campus` | select | 0 | `main`, `regional-campus-e/ne/nw/nc/s/sw/sc/w`, `none` |
| `uamswp_institute` | select | 1 | `institute_aging`, `institute_eye`, `institute_spine`, `institute_digi-health`, `institute_pri`, `institute_tri`, `institute_cancer`, `institute_ichi` |
| `uamswp_institute_{aging,eye,spine,digi-health,pri,tri,cancer,ichi}_dept` | select | 0 | `main` / `dept` / `none` |
| `uamswp_uams_subsite` | select | 0 | `health-prof`, `medicine`, `nursing`, `pharmacy`, `public-health`, `grad-school`, `12th-st`, `cda`, `health-literacy`, `continuing-ed`, `get-healthy`, `gsa`, `ipe`, `library`, `employee_nurses`, `other`, `main` |
| `uamswp_uams_{cohp,com,con,cop,coph,grad-school,other}_dept` | select | 0 | `main`/`dept`/`none` (+ COM adds `emergency-medicine`, `family-medicine`, `orthopaedic-surgery`, `otolaryngology`, `pathology`, `pediatrics`, `urology`; COP adds `arpoison`) |
| `uamswp_uamshealth_subsite` | select | 0 | `main`, `uams-aux`, `dept`, `none` |
| `uamswp_inside_subsite` | select | 0 | `fitness-center`, `main`, `dept`, `none` |
| `uamswp_address` | repeater | 0 | sub: `address_title`, `address_street_1`, `address_street_2`, `address_city`, `address_state` (50-state select), `address_zip` |

`group_uamswp_phone`: `uamswp_primary_phone_text` (text, req), `uamswp_primary_phone_number` (maskfield or text), `uamswp_secondary_number_type` (button_group: `none`/`phone`/`link`), `uamswp_secondary_link_text`, `uamswp_secondary_link_url` (link), `uamswp_secondary_phone_text`, `uamswp_secondary_phone_number`.

`group_uamswp_gtm`: `google_tag_manager_disable` (true_false), `google_tag_manager_id` (text).

### 2.4 Page/post header & attribute meta keys (the important post meta)

**`group_page_header_options`** (`lib/meta-box.php:1528`, pages NOT on marketing template):

| meta key | type | req | notes |
|---|---|---|---|
| `page_title_options` | button_group | 0 | `none` \| `hidden` \| `graphic` \| `landingpage` \| `hero`; default `none` (L1545) |
| `page_cover_image` | image (return `id`) | 0 | shown when `graphic` |
| `page_description` | textarea | 0 | "Graphic Title Lead Paragraph", when `graphic` |
| `page_landing_page_message` | message | – | when `landingpage` |
| `page_landing_page_cover_image` | image | **1** | when `landingpage`; 5120x1600 rec, 16:5 crop |
| `page_landing_page_cover_image_mobile` | image | 0 | 1984x1612 rec, 16:13 crop |
| `page_landing_page_heading` | text | **1** | `maxlength => 62` |
| `page_landing_page_description` | textarea | 0 | `maxlength => 117` |
| `page_hero` | group | 0 | `sub_fields => $hero` (the full hero repeater, see §2.6); when `hero` |

**`group_page_header_options_mlp`** (`lib/meta-box.php:1816`, marketing template only), same field **names**, different keys (`*_mlp`), and `page_title_options` is restricted to only `landingpage` | `hero` (L1832).

**`group_post_header_options`** (`lib/meta-box.php:2014`, posts):
- `post_title_options`, button_group, `none` | `cover` (default `none`)
- `post_cover_image`, image, req 0, 5120x1920 rec / 8:3 crop. (A `message` field at L2034 says "Cover image coming soon. Will not display yet.")

**`group_page_attributes`** (`lib/meta-box.php:2123`, side box on pages):
- `page_subsection` (true_false), "Page is a subsection"
- `page_hide_breadcrumbs` (true_false)
- `page_hide_from_menu` (true_false), "Hide from auto menus" (label is mislabeled "Hide Breadcrumbs")
- `page_hide_child_menu` (true_false), "Hide related page menu (children)"
- `page_nav_alt_name` (text), alternate title for auto-generated nav

**`group_5d893f05c1c49` "UAMS Post Options"** (`lib/meta-box.php:2250`, posts):
- `post_hide_author` (true_false), "Hide Author information"

### 2.5 `group_5d1263f48f6fb` "UAMS Modules", the flexible content field

- Registered `lib/meta-box.php:2322-2350`, location `page_template == templates/modules.php`.
- Field: key `field_uamswp_modules`, **name `uamswp_modules`**, type `flexible_content`, button label "Add Module" (`acf_fields/modules.php:33-36, 408`).
- Uses ACF Extended (`acfe_flexible_*`) settings.
- Read at runtime by `uamswp_modules()`, `lib/modules.php:18`: `get_field('uamswp_modules', $post_id)`; dispatched per-row on `$module['acf_fc_layout']` in `uamswp_module()` (L28-367).
- Note `'acfcdt_table_definition_file_name' => 'table_613x5d1263f5763bb'` (L2347), ACF Custom Database Tables, so module data may live in a custom table, not postmeta.

---

## 2.6 EXHAUSTIVE: every `uamswp_modules` layout and its subfields

Defined in `uams-2020/acf_fields/modules.php` (L46-407). Render switch in `uams-2020/lib/modules.php` (L32-362).

Every non-inline layout pulls its subfields from an `acf_fields/*.php` file included at `lib/meta-box.php:2305-2318` with `$suffix = "_m"`.

**Universal pattern across nearly every layout:** a `geo_valid` radio (`false`/`true`, auto-forced by `functions.php:1112-1125` based on whether `geoip_detect2_get_external_ip_adress()` exists), an accordion "Region Filter", a `*_geo` radio (`include`/`exclude`), and a `*_geo_region` multi-select with choices `central`, `northeast`, `northwest`, `southeast`, `southwest`. Region→city maps live in `lib/geo.php:7-22`; matching via `is_in_region()` / `is_not_in_region()` (`lib/geo.php:24`, `:66`).

**Universal background color choice set** (unless noted): `bg-auto`=Auto, `bg-white`, `bg-gray`, `bg-red`, `bg-black`, `bg-blue`, `bg-green`, `bg-teal`, `bg-eggplant`, `bg-orange`.

---

#### Layout 1, `modules_uams_content` · "Content"
Key `layout_content` (modules.php:56). Fields from `acf_fields/content.php`. Render: `blocks/content.php` (lib/modules.php:291-302).

| name | type | req | notes |
|---|---|---|---|
| `content_heading` | text | **1** | |
| `content_hide_heading` | true_false | 0 | |
| `content_content` | wysiwyg | **1** | label "Content / Text" |
| `content_background_color` | select | **1** | full 10-color set |
| (`field_content_locked`) | message | – | "Locked Content" |
| `geo_valid`, `content_geo`, `content_geo_region` | | | geo block |

#### Layout 2, `modules_action_bar` · "Action Bar"
Key `layout_modules_action_bar` (L65). `acf_fields/action-bar.php`. Render: `blocks/action-bar.php` (lib/modules.php:44-54).

| name | type | req | notes |
|---|---|---|---|
| `action_bar_heading` | text | **1** | default `Important Links` |
| `action_bar_background_color` | select | **1** | full 10-color |
| `action_bar_section` | **repeater** | 0 | button "Add Section", collapsed on heading |
| ↳ `action_bar_section_heading` | text | **1** | |
| ↳ `action_bar_section_body` | text | **1** | |
| ↳ `action_bar_section_button_text` | text | **1** | |
| ↳ `action_bar_section_button_url` | link (array) | **1** | |
| ↳ `action_bar_section_button_description` | text | **1** | a11y description |
| `geo_valid`, `action_bar_geo`, `action_bar_geo_region` | | | geo block |

(A commented-out `action_bar_section_button_target` true_false exists at action-bar.php:171-184.)

#### Layout 3, `modules_call_out` · "Call-Out"
Key `layout_modules_call_out` (L74). `acf_fields/call-out.php`. Render: `blocks/call-out.php` (lib/modules.php:56-68).

| name | type | req |
|---|---|---|
| `call_out_heading` | text | **1** |
| `call_out_body` | textarea | **1** |
| `call_out_background_color` | select | **1** (full 10-color) |
| `call_out_use_image` | true_false | 0 |
| `call_out_image` | image (return `id`) | **1** (conditional on use_image) |
| `geo_valid`, `call_out_geo`, `call_out_geo_region` | | geo block |

#### Layout 4, `modules_cta` · "Call-to-Action (CTA) Bar"
Key `layout_modules_cta` (L83). `acf_fields/cta.php`. Render: `blocks/cta.php` (lib/modules.php:70-90).

| name | type | req | choices |
|---|---|---|---|
| `cta_bar_heading` | text | **1** | |
| `cta_bar_body` | wysiwyg | **1** | |
| `cta_bar_action_type` | button_group | **1** | `url` \| `phone` \| `none` (default `url`) |
| `cta_bar_button_text` | text | **1** | URL accordion |
| `cta_bar_button_url` | link (array) | **1** | |
| `cta_bar_button_description` | text | **1** | |
| `cta_bar_phone_prepend` | text | **1** | default `Call` (Phone accordion) |
| `cta_bar_phone` | text | **1** | |
| `cta_bar_layout` | select | **1** | `cta-bar-centered` \| `cta-bar-weighted` |
| `cta_bar_size` | select | **1** | `small` \| `normal` \| `large` |
| `cta_bar_background_color` | select | **1** | full 10-color |
| `cta_bar_use_image` | true_false | 0 | |
| `cta_bar_image` | image (`id`) | **1** cond. | |
| `geo_valid`, `cta_bar_geo`, `cta_bar_geo_region` | | | geo block |

#### Layout 5, `modules_hero` · "Hero"
Key `layout_modules_hero` (L92). `acf_fields/hero.php`. Render: `blocks/hero.php` (lib/modules.php:92-100). Top-level field name is **`hero`**.

| name | type | req | notes |
|---|---|---|---|
| `hero` | **repeater** | 0 | label "Hero Slide(s)", button "Add Slide" |
| ↳ (accordion "Text Information") | | | |
| ↳ `hero_heading` | text | **1** | |
| ↳ `hero_body` | textarea | **1** | |
| ↳ `hero_button_text` | text | **1** | |
| ↳ `hero_button_url` | link (array) | **1** | |
| ↳ `hero_button_description` | text | **1** | |
| ↳ `hero_disable` | true_false | 0 | "Disable this slide?" |
| ↳ (accordion "Image Information") | | | |
| ↳ `hero_image_desktop` | image | **1** | |
| ↳ `hero_image_tablet` | image | 0 | |
| ↳ `hero_image_mobile` | image | 0 | |
| ↳ `hero_image_alt_text` | text | 0 | alt override |
| ↳ (accordion "Color Option") | | | |
| ↳ `hero_background_color` | select | 0 | **different set:** `auto`, `blue`, `green`, `teal-blue`, `eggplant`, `maroon`, `orange` (hero.php:403) |
| `geo_valid`, `hero_geo`, `hero_geo_region` | | | geo block |

#### Layout 6, `modules_link_list` · "Link List"
Key `layout_modules_link_list` (L101). `acf_fields/link-list.php`. Render: `blocks/link-list.php` (lib/modules.php:102-115).

| name | type | req |
|---|---|---|
| `link_list_heading` | text | **1** |
| `link_list_description` | textarea | 0 |
| `link_list_background_color` | select | **1** (full 10-color) |
| `link_list_section` | **repeater** | 0 ("Links" / "Add Link") |
| ↳ `link_list_section_title` | text | **1** |
| ↳ `link_list_section_body` | text | 0 ("Link Caption") |
| ↳ `link_list_section_url` | link | **1** |
| ↳ `link_list_section_description` | text | **1** ("Link Accessibility Description") |
| `geo_valid`, `link_list_geo`, `link_list_geo_region` | | geo block |

(`link_list_icons` and `link_list_section_icon` exist but are commented out, link-list.php:99, :209.)

#### Layout 7, `modules_news_grid` · "UAMS News"
Key `layout_modules_news_grid` (L110). `acf_fields/news.php`. Render: `blocks/news.php`, **guarded by `class_exists('UAMS_Syndicate_News_Base')`** (lib/modules.php:199-256).

| name | type | req | choices |
|---|---|---|---|
| `news_format` | select | 0 | `headlines`, `excerpts`, `cards` (4), `full` (1), `grid` (3), `side` (Side-by-Side Image & Text, 1) |
| `news_title` | text | 0 | |
| `news_hide_title` | true_false | 0 | |
| `news_category` | text | 0 | |
| `news_count` | number | 0 | **overridden** by format: grid→3, cards→4, full→1, side→1 (lib/modules.php:221-229) |
| `news_offset` | number | 0 | |
| `news_background_color` | button_group | 0 | **restricted:** `bg-auto`, `bg-white`, `bg-gray` |
| `news_hide_img` | true_false | 0 | |
| `news_hide_author` | true_false | 0 | |
| `news_hide_date` | true_false | 0 | |
| `news_include_link` | button_group | 0 | `1`=Yes, `0`=No |
| `news_position` | button_group | 0 | `left`, `right` |
| `news_article_id` | text | 0 | |
| `news_local` | true_false | 0 | (Advanced accordion) |
| `news_advanced_cat` | text | 0 | (Advanced accordion) |
| `geo_valid`, `news_geo`, `news_geo_region` | | | geo block |

Output is ultimately `do_shortcode('[uamswp_news output="…" news_title="…" hide_title="…" category="…" count="…" offset="…" advanced_cat="…" local="…" style="…" hide_img="…" hide_author="…" hide_date="…" include_link="…" news_position="…" id="…"]')`, `blocks/news.php:96`.

#### Layout 8, `modules_text_overlay` · "Text & Image Overlay"
Key `layout_modules_text_overlay` (L119). `acf_fields/overlay.php`. Render: `blocks/overlay.php` (lib/modules.php:142-150).

| name | type | req |
|---|---|---|
| `overlay_section` | **repeater** | **1** ("Sections"/"Add Section") |
| ↳ `overlay_section_heading` | text | **1** |
| ↳ `overlay_section_body` | textarea | **1** |
| ↳ `overlay_section_button_text` | text | **1** |
| ↳ `overlay_section_button_url` | link | **1** |
| ↳ `overlay_section_button_description` | text | **1** |
| ↳ `overlay_section_background_color` | select | **1**, **restricted, no white/gray/auto:** `bg-red`, `bg-black`, `bg-blue`, `bg-green`, `bg-teal`, `bg-eggplant`, `bg-orange` |
| ↳ `overlay_section_image` | image | **1** |
| `geo_valid`, `overlay_geo`, `overlay_geo_region` | | geo block |

#### Layout 9, `modules_post_tile` · "Post Category Tile (Single)"
Key `layout_modules_post_tile` (L128). `acf_fields/post-category-tile.php`. Render: `blocks/post-category-tile.php` (lib/modules.php:152-165). **Module-only**, the matching block is commented out in `lib/blocks.php:101-111` and `:430-451`.

| name | type | req | notes |
|---|---|---|---|
| `post_tile_heading` | text | **1** | |
| `post_tile_hide_heading` | true_false | 0 | |
| `post_tile_category` | **taxonomy** | **1** | |
| `post_tile_post_button_text` | text | 0 | default fallback `Read the Story` |
| `post_tile_category_button_text` | text | 0 | fallback `View {cat} Archive` |
| `post_tile_background_color` | select | **1** | restricted: `bg-auto`/`bg-white`/`bg-gray` |
| `geo_valid`, `post_tile_geo`, `post_tile_geo_region` | | | geo block |

#### Layout 10, `modules_post_tiles` · "Post Category Tile (Double)"
Key `layout_modules_post_tiles` (L137). `acf_fields/post-category-tiles.php`. Render: `blocks/post-category-tiles.php` (lib/modules.php:167-178). Module-only.

| name | type | req |
|---|---|---|
| `post_tiles_heading` | text | **1** |
| `post_tiles_hide_heading` | true_false | 0 |
| `post_tiles_background_color` | select | **1** (`bg-auto`/`bg-white`/`bg-gray`) |
| `post_tiles_section` | **repeater** | **1** ("Items"/"Add item") |
| ↳ `post_tiles_section_category` | taxonomy | **1** |
| ↳ `post_tiles_section_post_button_text` | text | 0 |
| ↳ `post_tiles_section_category_button_text` | text | 0 |
| `geo_valid`, `post_tiles_geo`, `post_tiles_geo_region` | | geo block |

#### Layout 11, `modules_image_side` · "Side-by-side Image & Text"
Key `layout_modules_image_side` (L146). `acf_fields/image-side-by-side.php`. Render: `blocks/image-side-by-side.php` (lib/modules.php:117-140).

| name | type | req | choices |
|---|---|---|---|
| `side_text_layout` | select | **1** | `body-only` \| `link-list` (default `body-only`), image-side-by-side.php:26-38 |
| `side_heading` | text | **1** | |
| `side_layout_body_text` | textarea | **1** | shown when `body-only` |
| `side_layout_link_text` | textarea | **1** | shown when `link-list` |
| `side_link_list` | **repeater** | **1** ("Add Link") | |
| ↳ `side_link_list_text` | text | **1** | |
| ↳ `side_link_list_url` | link | **1** | |
| ↳ `side_link_list_description` | text | **1** | |
| `side_link_include_more` | true_false | 0 | `and more` suffix |
| `side_cta` | **group** | 0 | |
| ↳ `side_cta_text` | text | 0 | |
| ↳ `side_cta_url` | link | **1** | |
| ↳ `side_cta_description` | text | **1** | |
| `side_image` | **group** | 0 | "Image Options" |
| ↳ `side_image_image` | image | **1** | |
| ↳ `side_image_alt_text` | text | 0 | |
| ↳ `side_image_crop` | button_group | **1** | `top` \| `center` \| `bottom` |
| ↳ `side_image_anchor` | button_group | **1** | `left` \| `center` \| `right` |
| `side_image_position` | select | **1** | `left`=Image on Left / `right`=Image on Right |
| `side_image_background_color` | select | **1** | restricted: `bg-auto`/`bg-white`/`bg-gray` |
| `geo_valid`, `side_image_geo`, `side_image_geo_region` | | | geo block |

#### Layout 12, `modules_text_stacked` · "Stacked Image & Text"
Key `layout_modules_text_stacked` (L155). `acf_fields/stacked.php`. Render: `blocks/stacked.php` (lib/modules.php:180-197).

| name | type | req |
|---|---|---|
| `stacked_heading` | text | **1** ("Module Heading") |
| `stacked_hide_heading` | true_false | 0 |
| `stacked_description` | textarea | 0 |
| `stacked_background_color` | select | **1** (`bg-auto`/`bg-white`/`bg-gray`) |
| `stacked_section` | **repeater** | 0 ("Items") |
| ↳ `stacked_section_heading` | text | **1** |
| ↳ `stacked_section_body` | textarea | **1** |
| ↳ `stacked_section_image` | image | **1** |
| ↳ `stacked_section_alt_override` | text | 0 |
| ↳ `stacked_section_button_text` | text | 0 |
| ↳ `stacked_section_button_url` | link | **1** |
| ↳ `stacked_section_button_description` | text | **1** |
| `stacked_more` | true_false | 0 ("Include link to something?") |
| `stacked_more_text` | text | **1** cond. |
| `stacked_more_button_text` | text | **1** cond. |
| `stacked_more_button_url` | link | **1** cond. |
| `stacked_more_button_description` | text | **1** cond. |
| `geo_valid`, `stacked_geo`, `stacked_geo_region` | | geo block |

Note bug: the geo_valid field key here is `field_action_bar_geo_valid` copy-pasted (`acf_fields/stacked.php:441`), colliding with action-bar's key.

#### Layout 13, `modules_uams_livewhale` · "Livewhale Calendar"
Key `layout_modules_uams_livewhale` (L164). `acf_fields/livewhale.php`. Render: `blocks/livewhale.php` (lib/modules.php:304-314).

| name | type | req |
|---|---|---|
| `livewhale_heading` | text | **1** |
| `livewhale_id` | number | **1** ("ID Number of Widget") |
| `livewhale_background_color` | select | **1** (`bg-auto`/`bg-white`/`bg-gray`) |
| `geo_valid`, `livewhale_geo`, `livewhale_geo_region` | | geo block |

#### Layout 14, `modules_uams_gallery` · "Gallery"
Key `layout_modules_uams_gallery` (L173). `acf_fields/gallery.php`. Render: `blocks/gallery.php` (lib/modules.php:258-289).

| name | type | req | choices |
|---|---|---|---|
| `gallery_heading` | text | **1** | |
| `gallery_hide_heading` | true_false | 0 | |
| `gallery_description` | wysiwyg | 0 | |
| `gallery_columns` | button_group | **1** | `2`,`3`,`4`,`6` (default 3) |
| `gallery_images` | **gallery** (return array) | 0 | |
| `gallery_crop` | select | **1** | `none`, `1.7778` (16:9), `1.3333` (4:3), `1` (1:1), `0.75` (3:4). `none` → `$gallery_crop = -1` (lib/modules.php:266-268) |
| `gallery_background_color` | select | **1** | full 10-color |
| `gallery_modal` | true_false | 0 | lightbox, default 1 |
| `gallery_more` | true_false | 0 | default 0 |
| `gallery_more_text` | text | **1** cond. | default "Would you like to see more photos like this?" |
| `gallery_more_button_text` | text | **1** cond. | default "View More Photos" |
| `gallery_more_button_url` | link | **1** cond. | |
| `gallery_more_button_description` | text | **1** cond. | |
| `geo_valid`, `gallery_geo`, `gallery_geo_region` | | | geo block |

#### Layout 15, `modules_uams_section` · "Section" (INLINE, defined directly in modules.php)
Key `layout_modules_uams_section` (`acf_fields/modules.php:182-406`). **Rendered inline** in `lib/modules.php:316-362` (no separate block file).

| name | key | type | req | choices |
|---|---|---|---|---|
| `modules_uams_section_heading` | `field_modules_uams_section_heading` | text | **1** | |
| `modules_uams_section_hide_heading` | `field_modules_uams_section_hide_heading` | true_false | 0 | |
| `modules_uams_section_background_color` | `field_modules_uams_section_background_color` | select | 0 | full 10-color, default `bg-auto` |
| `modules_uams_section_flexible_layout` | `field_modules_uams_section_flexible_layout` | **nested flexible_content** | 0 | button "Add Row", modal edit xlarge |

**Nested layouts** inside `modules_uams_section_flexible_layout`:

| layout key | `acf_fc_layout` name | label | subfields |
|---|---|---|---|
| `layout_modules_uams_section_wysiwyg` | **`uams_section_wysiwyg`** | HTML | `section_wysiwyg_html`, wysiwyg, **required**, full toolbar, media upload on |
| `layout_modules_uams_section_youtube` | **`modules_uams_section_youtube`** | Embed / YouTube | `section_youtube_width`, select (`aligncenter` Center/Content Width, `alignwide` Wide, `alignfull` Full; default `aligncenter`); `section_youtube_url`, url, **required** |

Rendering note (`lib/modules.php:340-352`): wysiwyg rows echo raw HTML; YouTube rows use `lyte_parse()` (UAMSWP YouTube Lyte plugin) with `https`→`httpv` rewrite if the URL contains "youtu", else `wp_oembed_get()` wrapped in `embed-responsive-16by9`.

#### Commented-out / absent layouts
- `modules_heading` (`layout_5d126463e2192`), commented out at `acf_fields/modules.php:47-55`.
- `content` and `save_recipes_cta` cases remain in the switch (lib/modules.php:35-42, :416).
- **Counter List is NOT a module**, it exists only as an ACF block.

#### Module rendering helpers
`uamswp_module_open()` / `uamswp_module_close()` now only emit HTML comments `<!-- // Begin Module - {acf_fc_layout}// -->` (lib/modules.php:388, :408). `uamswp_has_module($name, $post_id)` at L424. `uamswp_module_disable()` at L414 (only disables `save_recipes_cta` for logged-in users).

---

## 3. ACF blocks (theme), `lib/blocks.php` + `blocks/*.php`

All registered with `acf_register_block_type()` inside `add_action('acf/init', 'uams_register_blocks')` (`lib/blocks.php:9-223`). All use `mode => 'auto'`, `align => 'full'`, `supports => ['anchor' => true]`, category `common`, except `uams-section`.

| # | block name | full block name | title | icon | render_template | field group key (line) |
|---|---|---|---|---|---|---|
| 1 | `action-bar` | `acf/action-bar` | UAMS Action Bar | admin-links | `blocks/action-bar.php` | `group_5cf9847426451` (248) |
| 2 | `call-out` | `acf/call-out` | UAMS Call-Out | megaphone | `blocks/call-out.php` | `group_5cf980995ac56` (272), **also `widget == uamswp_callout_widget`** |
| 3 | `cta` | `acf/cta` | UAMS CTA Bar | format-status | `blocks/cta.php` | `group_5cf938222421c` (303), **also `widget == uamswp_cta_widget`** |
| 4 | `hero` | `acf/hero` | UAMS Hero | images-alt2 | `blocks/hero.php` | `group_5ceef46c9fe82` (334) |
| 5 | `link-list` | `acf/link-list` | UAMS Link List | admin-links | `blocks/link-list.php` | `group_uams_link_list` (358) |
| 6 | `uams-news` | `acf/uams-news` | UAMS News | rss | `blocks/news.php` | `group_uams_news` (382), **only registered if `class_exists('UAMS_Syndicate_News_Base')`** (L75) |
| 7 | `text-overlay` | `acf/text-overlay` | UAMS Text & Image Overlay | format-image | `blocks/overlay.php` | `group_5cfa9e13cb394` (406) |
| 8 | `image-side` | `acf/image-side` | UAMS Side-by-Side Image & Text | id | `blocks/image-side-by-side.php` | `group_5cefe13df1b97` (478) |
| 9 | `text-stacked` | `acf/text-stacked` | UAMS Stacked Image & Text | screenoptions | `blocks/stacked.php` | `group_5cfab4f342f6d` (502) |
| 10 | `livewhale-calendar` | `acf/livewhale-calendar` | UAMS LiveWhale Calendar | calendar-alt | `blocks/livewhale.php` | `group_livewhale` (526) |
| 11 | `uams-gallery` | `acf/uams-gallery` | UAMS Gallery | format-gallery | `blocks/gallery.php` | `group_uams_gallery` (550) |
| 12 | `uams-content` | `acf/uams-content` | UAMS Content Block | analytics | `blocks/content.php` | `group_uams_content` (574) |
| 13 | `counter-list` | `acf/counter-list` | UAMS Counter List | clock | `blocks/counter.php` | `group_uams_counter_list` (598) |
| 14 | `uams-section` | `acf/uams-section` | UAMS Section | (none) | `blocks/section.php` | `group_uams_section` (622), `mode => 'preview'`, `supports: align, anchor, customClassName, jsx` (InnerBlocks) |

**Commented out:** `post-category-tile`, `post-category-tiles` (L101-122, L430-475), `block` (L195-205).

Block field names are identical to the module field names above (same `acf_fields/*.php` files, `$suffix = '_b'`). Two blocks have fields not present in any module:

- **`acf/counter-list`** (`acf_fields/counter.php`), `counter_list_heading` (text, req), `counter_list_hide_heading` (true_false), `counter_list_description` (textarea), `counter_list_start` (select req: `day`/`week`/`month`/`year`/`custom`), `counter_list_start_custom` (date_time_picker, `Y-m-d H:i:s`), `counter_list_background_color` (select req, full 10-color), `counter_list_section` (repeater "Counter Items"/"Add Counter Item") with subfields `counter_list_section_title` (req), `counter_list_section_unit` (req, singular), `counter_list_section_units` (req, plural), `counter_list_section_rate` (number, req), `counter_list_section_start_inherit` (true_false, default 1), `counter_list_section_start_override` (select req), `counter_list_section_start_custom` (date_time_picker req).
- **`acf/uams-section`** (`acf_fields/section.php`, only 83 lines), `section_heading` (text, req), `section_hide_heading` (true_false), `section_background_color` (select req, full 10-color). Renders `<InnerBlocks allowedBlocks=... />` (`blocks/section.php:47`) with allowed: `core/heading`, `core/paragraph`, `core/embed`, `core/list`, `core/quote`, `core/image`, `core/shortcode`, `core/table`, `core/file`, `gravityforms/form`, `formidable/simple-form`.

### Block comment markup

There are **no examples of `<!-- wp:acf/... -->` markup anywhere in either repo**, `html/` (`html_template/`, `instructions.txt`, `social.txt`) is a static Bootstrap-4 HTML kit for hand-coding, not Gutenberg serialization. ACF blocks serialize in the standard ACF form:

```
<!-- wp:acf/cta {"id":"block_...","name":"acf/cta","data":{"cta_bar_heading":"...","_cta_bar_heading":"field_cta_bar_heading_b",...},"align":"full","mode":"auto"} /-->
```

(self-closing, since none of the ACF blocks except `uams-section` use InnerBlocks; `data` keys are the field **names**, each paired with an underscore-prefixed key holding the field **key** with the `_b` suffix.)

**Real block-comment examples do exist for the plugin's `uamswp/*` blocks**, `uamswp-plugin-gutenberg/includes/make-to-gutenberg.php`:
- L142-148: `<!-- wp:uamswp/hero {"title":"…","caption":"…","imageId":123,"imageSrc":"…","imageFocalPoint": {"x":".5","y":".5"}} /-->`
- L160-164: `<!-- wp:uamswp/pagetitle {"title":"…"} /-->`
- L183: `<!-- wp:uamswp/row {"layout":"halves","className":"…"} -->` … L206: `<!-- /wp:uamswp/row -->`
- L190/203: `<!-- wp:uamswp/column {"className":"…"} -->` … `<!-- /wp:uamswp/column -->`

### Block whitelists

- `functions.php:1082-1109`, `allowed_block_types` filter: **if `get_page_template_slug($post) == 'templates/marketing.php'`**, returns only: `acf/action-bar`, `acf/call-out`, `acf/cta`, `acf/link-list`, `acf/uams-news`, `acf/text-overlay`, `acf/image-side`, `acf/text-stacked`, `acf/livewhale-calendar`, `acf/uams-gallery`, `acf/fad-providers`, `acf/fad-locations`, `acf/logo-list`, plus `acf/uams-content` **only for `manage_options` users** (L1101-1104). `acf/hero` and `acf/uams-content` are commented out of the base list.
- `lib/misc.php:115-190`, `uamswp_allowed_block_types()`, a core-block whitelist, but the `add_filter` is **commented out** (L114).
- Plugin-side whitelist: `includes/blocks.php:39-101` `$allowed_blocks` (also hooked to `allowed_block_types`, L131), this one *replaces* the list entirely and includes `acf/call-out`, `acf/cta`, `acf/hero`, `acf/link-list`, `acf/uams-news`, `acf/text-overlay`, `acf/image-side`, `acf/text-stacked`, `acf/uams-gallery`, `acf/uams-section` (`acf/action-bar` commented out at L90), plus `gravityforms/form` and `bcn/breadcrumb-trail`.

---

## 4. `lib/meta-box.php`, there are no Meta Box (RWMB) fields

Despite the filename, `uams-2020/lib/meta-box.php` (2352 lines) contains **only ACF**, `acf_add_options_page()` and nine `acf_add_local_field_group()` calls. No `rwmb_meta_boxes` filter exists anywhere in either repo. The Meta Box plugin ZIPs in `plugins/` are all commented out in `lib/tgm.php`. All field groups and their meta keys are enumerated in §2.2-2.5.

---

## 5. `lib/page.php`, `extras.php`, `misc.php`, `geo.php`, `users.php`

### `lib/page.php` (417 lines)
`page_options()` hooked to `genesis_after_header` priority 5 (L8). Reads `get_field('page_title_options', $id)` (L11) and branches:

- `hidden` (L13) → `uamswp_attributes_entry_header` adds `sr-only` to entry-header.
- `graphic` (L16) → moves the entry header to `genesis_before_content`, wraps with `uamswp_graphic_title_*`; reads `page_cover_image` (L87, L107) and `page_description` (L178).
- `landingpage` (L36) → same shuffle using `uamswp_landing_page_title_*`; reads `page_landing_page_cover_image` (L200, L220), `page_landing_page_cover_image_mobile` (L223), `page_landing_page_heading` (L291), `page_landing_page_description` (L310).
- `hero` (L57) → hides the title (`sr-only`) and adds `uamswp_page_hero()` at `genesis_before_content` 20; that reads `get_field('page_hero', get_the_id())['hero']` (L331).

Post meta read directly:
- `page_hide_breadcrumbs`, `get_post_meta(..., 'page_hide_breadcrumbs', true)` (L348), used by `uamswp_hide_breadcrumbs()` / `remove_breadcrumbs()` on `template_redirect` (L366-367).
- `page_hide_child_menu`, (L411) in `uamswp_list_child_pages()`, hooked `genesis_after_entry` (L418).
- `post_hide_author`, `get_field('post_hide_author')` in `uamswp_post_info_filter` on `genesis_post_info` (L392-405). `genesis_post_info` re-added to `genesis_entry_footer` priority 9 (L407).
- `uamswp_entry_title_h1()` filters `genesis_post_title_output` (L377-388).

### `lib/extras.php` (330 lines)
No CPTs/taxonomies. Notable:
- `uamswp_title()` (L141-330) filters `seopress_titles_title` (L330). Reads post meta **`_seopress_titles_title`** (L159) as a title override; falls back to `get_the_title()`, `single_term_title()` for term archives, "Search Results" for search. Builds titles from `uams_get_site_info()['site'] / ['subsite']`.
- `the_content` filters: `uamswp_image_responsive_class` (L15), `uamswp_filter_ptags_on_images` (L112), `uamswp_filter_download_button` (L118, wraps download links, `add_download_title()` L127).
- `page_blog_class` body class (L26), `wp_list_categories` / `get_archives_link` post-count filter (L37-39), custom password form (L45), viewport (L57), widget area defaults (L62), `wp_link_pages` styling (L87-93), footer credits (L103), custom logo (L135).

### `lib/misc.php` (254 lines)
- `uamswp_do_meta()` on `genesis_meta` (L39), adds `uamswp_body_class` (L71: adds `blog` for `page_blog.php`) and the (commented) home-featured jumbotron.
- `uamswp_site_add_css_attr()` on `genesis_attr_body` (L79-85), appends `uams_get_site_info()['site']` and `['subsite']` to the body class.
- `genesis_markup_site-inner` nulled (L87); most Genesis layouts unregistered (L92-106); default layout forced to `full-width-content` (L106-108).
- `uamswp_allowed_block_types()` (L115, filter disabled).
- Editor disabling by template, see §1.

### `lib/geo.php` (114 lines)
No meta. Defines five global city arrays, `$region_northwest` (L9), `$region_northeast` (L12), `$region_southwest` (L15), `$region_southeast` (L18), `$region_central` (L21), and `is_in_region(array $regions)` (L24) / `is_not_in_region(array $regions)` (L66), which use `geoip_detect2_get_info_from_current_ip()` and require `$state === 'Arkansas'`.

### `lib/users.php` (93 lines)
- `uamswp_editor_users()` on `init` priority 0 (L7-8), role capability adjustments.
- `custom_admin_menu()` on `admin_menu` (L26).
- **User meta `last_login`**, written by `uamswp_user_last_login()` on `wp_login` via `update_user_meta($user->ID, 'last_login', time())` (L48-51).
- `[lastlogin]` shortcode (L58-69), and a "Last Login" users-list column via `manage_users_columns` / `manage_users_custom_column` (L76-94).

### Other post meta the theme reads
- **`post_custom_link`**, `uams_get_permalink()` (`functions.php:483`): if this meta is set **and** the post format is `link`, it is used instead of the permalink.
- **`_media_credit`**, `_wp_attachment_source_url`, `_wp_attachment_source_name`, `lib/media-credit.php` (L16, L54, L72, L105, L174, L182, L339); photo credit system for attachments.
- `page_subsection`, `page_hide_from_menu`, read in `lib/nav.php:25, 32, 99, 176` for auto-generated navigation.
- `_wp_attachment_image_alt`, read for alt-text fallbacks in `blocks/stacked.php:113`, `blocks/image-side-by-side.php:76`, `blocks/hero.php:138`, `blocks/post-category-tile.php:82`, `blocks/post-category-tiles.php:103`.

---

## 6. `theme.json` and required plugins

### `theme.json` (`uams-2020/theme.json`, 103 lines)
`version: 2`. Deliberately **locks down** the editor: `appearanceTools: false`; all border controls false; **all color controls false** with empty `palette`, `gradients`, `duotone`, `defaultPalette: false`, `defaultGradients: false`, `link: false`; empty `spacing.units` with `margin`/`padding` false; typography almost entirely false (`customFontSize`, `dropCap`, `fontWeight`, `lineHeight`, `letterSpacing`, `textTransform`, `textDecoration` all false), empty `fontFamilies` / `fontSizes`.

Layout: `contentSize: 630px`, `wideSize: 1020px`, these correspond to the `content-image-center` (630) and `content-image-wide` (1020) image sizes in `functions.php:118-119`.

Styles: background `#fff`, text `#212121`, font-size `18px`, family `var(--wp--preset--font-family--system-fonts)`, line-height `1.5`, link color `#9d2235` (UAMS maroon). `customTemplates` and `templateParts` are empty arrays.

### `lib/tgm.php`, TGM Plugin Activation (`uamswp_do_plugins_register()` L16)

**Required (`'required' => true`):**
| Plugin | Slug | Source |
|---|---|---|
| Better Image Sizes | `better-image-sizes` | wp.org |
| UAMSWP YouTube Lyte | `uamswp-youtube-lyte` | bundled `plugins/uamswp-youtube-lyte.zip` |
| Advanced Custom Fields PRO | `advanced-custom-fields-pro` | bundled `plugins/advanced-custom-fields-pro.zip` |
| ACF: Mask Field | `acf-maskfield` | bundled `plugins/acf-maskfield.zip` |

**Recommended (`'required' => false`):** Widget CSS Classes (`widget-css-classes`).

**Commented out** (ZIPs still shipped in `plugins/`): ACF Blocks, Meta Box Text Limiter, MB Admin Columns, MB Term Meta, MB Custom Table, Meta Box Group, Meta Box Columns, Meta Box Updater, MB Settings Page, MB Revision, Meta Box Conditional Logic, Meta Box Include Exclude. Also `acf-intl-tel-input.zip` in `plugins/` is never referenced. `disable_plugin_updates()` at L168.

**Soft dependencies detected at runtime (not TGM):** `UAMS_Syndicate_News_Base` (news syndication plugin, gates the news block/module), `geoip_detect2_*` (GeoIP Detection), `lyte_parse`/`lyte_preparse` (YouTube Lyte), `po_acf_plugin_maskfield` (mask field, `lib/meta-box.php:1229, 1343`), ACF Extended (`acfe_*` keys), ACF Custom Database Tables (`acfcdt_*`), Gravity Forms / Formidable (allowed inner blocks), SEOPress.

---

## 7. `uamswp-plugin-gutenberg`, every block

**Registration mechanism** (`includes/blocks.php:138-168`): a `$register_blocks` map of `block name => PHP class`; for each, the folder is the name with `/` → `-`; `blocks/<folder>/block.php` is required; if `Class::get('register_block')` is truthy, `register_block_type($name, ['api_version'=>2, 'render_callback'=>[$class,'render_block'], 'editor_script'=>'uamswp-theme-wds-2-blocks'])`.

**These are native JS blocks, not ACF blocks.** There is **no `block.json` anywhere** in the plugin. The editor half lives in `blocks/<folder>/editor/{block.js, edit.js, save.js, _style.scss}` (JSX, bundled by gulp into `assets/dist`). Attributes are **not declared** in `registerBlockType`, they are stored ad-hoc in the block comment JSON and normalized server-side by `Block::parse_attrs()` (`classes/class-block.php:44-82`) against the `$default_attrs` array in each `block.php`. `parse_attrs` also: prepends the default `className`; falls back to `get_theme_mod('uamswp_wds_component__<block>_<attr>')`; coerces `'true'`/`'false'` strings to booleans; expands `imageFocalPoint{x,y}` into `imageFocalPointX/Y` percentages.

### 7.1 Full block list (27 registered)

Order is the `$register_blocks` map (`includes/blocks.php:7-36`); title/category from `blocks/*/editor/block.js`.

| # | Block name | Title | Category | PHP class | Attributes (defaults) |
|---|---|---|---|---|---|
| 1 | `uamswp/news-list` | News List | feeds | `Block_UAMSWP_News_List` | `className='uams-news-list'`, `postIn`, `hideDate=false`, `hideCaption=false`, `taxonomy='category'`, `terms`, `queryTerms=[]`, `count='3'`, `offset='0'`, `host`, `useAndLogic=false` |
| 2 | `uamswp/row` | Columns | design | `Block_UAMSWP_Row` | `layout='single'`, `className`, `id` |
| 3 | `uamswp/column` | Column | design | `Block_UAMSWP_Column` | `className`, `id`, `layout='single'`, `width` |
| 4 | `uamswp/banner` | Page Banner (Beta) | design | `Block_UAMSWP_Banner` | `className='uams-page-banner'`, `id`, `imageSize='full'`, `imageId='0'`, `imageSrc`, `imageAlt`, `imageSrcSet`, `imageSizes`, `imageFocalPoint`, `imageFocalPointX='50%'`, `imageFocalPointY='50%'` |
| 5 | `uamswp/decorator` | Decorator | design | `Block_UAMSWP_Decorator` | `className='uams-decorator'`, `top`, `bottom`, `left`, `right`, `height`, `width` |
| 6 | `uamswp/news` | **News (Deprecated)** | feeds | `Block_UAMSWP_News` | 33 attrs: `className`, `type='index'`, `postIn`, `imageSrc/Srcset/Sizes/Alt`, `caption`, `publishDate`, `authorName`, `authorAffiliation`, `link`, `hideDate`, `hideCaption`, `hideImage`, `hideLink`, `requireFirstImage`, `requireImage`, `imageSize='large'`, `taxonomy='category'`, `terms`, `count='5'`, `offset='0'`, `useFeed`, `excludePosts`, `hideShownPosts`, `buttonText='More News'`, `buttonLink`, `showHeader=false`, `headerText`, `headerTag='h3'`, `headerLink`, `perRow='1'` |
| 7 | `uamswp/callout` | Aside / Callout | design | `Block_UAMSWP_Callout` | `className='uams-callout'`, `id`, `layout='title'`, `headingTag='h3'`, `useAsideTag=false` |
| 8 | `uamswp/note` | Note | design | `Block_UAMSWP_Note` | `className='uams-note'`, `icon`, `showTitle=true`, `title`, `titleTag='div'`, `useAsideTag=false` |
| 9 | `uamswp/hero` | Hero Banner | design | `Block_UAMSWP_Hero` | 26 attrs: `className='uams-hero uams-width--full uams-pattern--uams-light-radial-left'`, `requiredClassName`, `imageSize='full'`, `imageId='0'`, `imageSrc/Alt/SrcSet/Sizes`, `title`, `headingTag='div'`, `caption`, `link`, `imageFocalPoint(+X/Y='50%')`, `eyebrowHeading`, `buttonText`, `photoCredit`, `lightOverlay=false`, `pattern='uams-light-radial-left'`, `overlay='dark-left'`, `backgroundVideo=false`, `backgroundType`, `sliderImages=[]`, `sliderEffect='fade'`, `sliderDelay=5000` |
| 10 | `uamswp/hero-slider` | Hero Slider | design | `Block_UAMSWP_Hero_Slider` | `className`, `autoplay=false`, `autoplayDelay=5000` |
| 11 | `uamswp/image` | UAMS Image Block | design | `Block_UAMSWP_Image` | `className='uams-image'`, `link`, `imageSize='large'`, `imageId`, `imageSrc/Alt/SrcSet/Sizes`, `imageFocalPoint(+X/Y)`. **`parent: ['uamswp/card']`** |
| 12 | `uamswp/pagetitle` | Page Title | design | `Block_UAMSWP_Page_Title` | `className`, `title`, `shareTitle`, `shareLink` |
| 13 | `uamswp/news-cards` | News Cards | feeds | `Block_UAMSWP_News_Cards` | 37 attrs: `className='uams-card-wrapper uams-card-wrapper--news'`, `source='feed'`, `buttonText='More News'`, `buttonLink`, `perRow='1'`, `postIn`, image fields, `caption`, `publishDate`, `authorName`, `authorAffiliation`, `link`, `hideDate`, `hideCaption=true`, `hideImage`, `hideLink`, `requireFirstImage`, `requireImage`, `imageSize='medium'`, `taxonomy='category'`, `terms`, `queryTerms=[]`, `count='1'`, `offset='0'`, `host`, `excludePosts`, `hideShownPosts`, `showButton=false`, `showHeading=false`, `headingText`, `headingTag='h3'`, `linkHeading=false`, `useAndLogic=false`, `cardClassName` |
| 14 | `uamswp/accordion` | Accordion | design | `Block_UAMSWP_Accordion` | `className='uams-accordion'`, `title`, `headingTag='h3'` |
| 15 | `uamswp/section` | Section | design | `Block_UAMSWP_Section` | `className='uams-section'`, `id` |
| 16 | `uamswp/people-list` | People List | common | `Block_UAMSWP_People_List` | 35 attrs: `count='10'`, `page='1'`, `nid`, `data_source='global'`, `custom_data_source`, `classification[]`, `university_category[]`, `university_location[]`, `university_organization[]`, `tag[]`, `profile_order`, `display_fields[]`, `focus_area_label='Focus Area'`, `website_link_text='Website'`, `profile_link`, `headingTag='h2'`, `columns='3'`, `photo_size='medium'`, `photo_srcset`, `filters[]`, `only_show_selected_term_values=false`, `exclude_term_values[]`, `include_term_values[]`, and `{category,classification,location,organization,tag}_filter_label` + `_filter_terms[]`, `search_filter_label='Type to search'` |
| 17 | `uamswp/button` | Button | text | `Block_UAMSWP_Button` | `buttonClassName`, `buttonAriaLabel`, `className`, `buttonText`, `buttonUrl`, `iconBefore`, `iconAfter`, `id` |
| 18 | `uamswp/card` | Card | design | `Block_UAMSWP_Card` | 23 attrs: `className='uams-card'`, `imageRatio='16-9'`, `title`, `headingTag='h3'`, `headingClass`, `caption`, `link`, `linkCard`, `imageSize='full'`, `imageId`, `imageSrc/Alt/SrcSet/Sizes`, `imageFocalPoint(+X/Y='50%')`, `showImage=true`, `showHeading=true`, `showCaption=true`, `showContent=false`, `version='1'`, `customImageAlt=false` |
| 19 | `uamswp/card-group` | Card Group | design | `Block_UAMSWP_Card_Group` | 22 attrs: `className='uams-card-wrapper'`, `id`, `columns=3`, `useFeed=false`, `hideDate`, `hideCaption`, `imageRatio='16-9'`, `headingTag='h3'`, `taxonomy='category'`, `terms`, `count='3'`, `offset='0'`, `host`, `useAndLogic=false`, `doRelated=false`, `relatedTaxonomy='category'`, `cardClassName`, `allowCustomCards=false`, `showImage/Heading/Caption=true`, `termsSelected=[]` |
| 20 | `uamswp/carousel` | Carousel | design | `Block_UAMSWP_Carousel` | same 22 attrs as card-group but `className='uams-carousel'` |
| 21 | `uamswp/container` | Generic Container | design | `Block_UAMSWP_Container` | `className='uams-container'`, `id`, `tag='div'` |
| 22 | `uamswp/menu` | Menu | text | `Block_UAMSWP_Menu` | `className='uams-navigation'`, `slug`, `menuClassname`, `tag='nav'`, `custom=false` |
| 23 | `uamswp/stat` | Stat | text | `Block_UAMSWP_Stat` | `className`, `id`, `stat`, `caption`, `citation`, `icon`, `unit` |
| 24 | `uamswp/sticky-nav` | Sticky Navigation | design | `Block_UAMSWP_Sticky_Nav` | `className='uams-sticky-nav'` |
| 25 | `uamswp/outline-header` | (Experimental) Outline Header | design | `Block_UAMSWP_Outline_Header` | `className='uams-decorator'`, `before`, `outline`, `after`, `tag='h2'` |
| 26 | `uamswp/overlap-advanced` | (BETA) Overlap Advanced | design | `Block_UAMSWP_Overlap_Advanced` | `className='uams-overlap'` |
| 27 | `uamswp/overlap-column` | Overlap Column | design | `Block_UAMSWP_Overlap_Column` | `className='uams-overlap__column'` |
| 28 | `uamswp/overlap-spotlight` | Overlap Spotlight | design | `Block_UAMSWP_Overlap_Spotlight` | `className='uams-overlap uams-overlap-spotlight'`, `captionClasses`, `overlap`, `imageClasses`, `imageSize='large'`, `imageId='0'`, `imageSrc/Alt/SrcSet/Sizes`, `imageFocalPoint(+X/Y)`, `customImageAlt=false` |
| 29 | `uamswp/action-bar` | UAMSWP Action Bar | design | `Block_UAMSWP_Action_Bar` | `className`, `headingText`, `backgroundColor`, `columns` |
| 30 | `uamswp/action-bar-item` | UAMSWP Action Bar Item | design | `Block_UAMSWP_Action_Bar_Item` | `className`, `headingText`, `bodyText`, `url`, `linkTarget`, `linkText`, `linkLabel`, `parentColumns`. **`parent: ['uamswp/action-bar']`** |

(30 entries; the map in `includes/blocks.php` lists 30 keys. `uamswp/az-index` and `uamswp/programs-list` appear in `$allowed_blocks` at L61-62 but are **not registered here**, they come from another plugin.)

### 7.2 Core-block modifications (`blocks/core-*/`)
Not registered blocks, JS filters/overrides only, no `block.php`:
- `blocks/core-button/blockEditFilter.js`
- `blocks/core-embed/editor/`, `core-heading/editor/`, `core-image/editor/`, `core-list/editor/`, `core-paragraph/editor/`, `core-quote/editor/`

`includes/block-categories.php` renames the core `text` category to **"Content"** (L15-20) and adds two categories: **`feeds` → "Feeds"** and **`advanced` → "Advanced"** (L27-34); `$BLOCK_CATEGORY_MAP` (L5-10) reassigns `core/code`→advanced, `core/html`→advanced, `core/buttons`→text, `core/shortcode`→text.

### 7.3 `block-templates/`
**Not post-type block templates.** It contains exactly one file, `uamswp-plugin-gutenberg/block-templates/card.php`, a **shared PHP partial** for rendering a card, consumed by block render callbacks. It normalizes `$card` (`imageSrc`, `imageSrcSet`, `imageSizes`, `imageAlt`, `imageFocalPointX/Y`, `title`, `caption`, `content`, `link`) and `$card_attrs` (`className`, `showCaption`, `showImage`, `showHeading`, `imageRatio`, `showContent`, `headingTag`, `headingClass`, `linkCard`) via `Blocks::parse_block_template_args()` (`includes/blocks.php:183-194`), then emits `<article>` with `.uams-image-frame`, `.uams-card__content`, `.uams-title`, `.uams-caption`, `.uams-card__link`.

Per-block markup partials live in `blocks/<block>/templates/`:
- `uamswp-hero/templates/`: `default.php`, `default.background-image.php`, `default.background-slider.php`, `default.background-video.php`, `v3-boxed.php`
- `uamswp-news/templates/`: `after.php`, `before.php`, `card.php`, `default.php`, `index.php`, `list.php`, `placeholder.php`
- `uamswp-card/templates/`: `card.php`, `card-v2.php`, `image-frame.php`
- `uamswp-news-cards/templates/`: `card.php`, `default.php`
- single `default.php`: `uamswp-button`, `uamswp-callout`, `uamswp-column`, `uamswp-hero-slider`, `uamswp-menu`, `uamswp-note`, `uamswp-overlap-spotlight`, `uamswp-pagetitle`, `uamswp-people-list`, `uamswp-row`, `uamswp-stat`

### 7.4 Plugin support classes and endpoints
- `classes/class-block.php`, base `Block` class (see above).
- `classes/class-uams-query.php`, `classes/class-query-posts.php`, post querying for the feed blocks.
- `classes/class-uams-image.php`, image helpers.
- `includes/query.php`, `get_show_posts()` / `add_shown_post()` (dedupe across feed blocks, supporting `hideShownPosts`).
- `includes/rest-api.php`, namespace **`wsu-gutenberg/v1`** (note: WSU, not UAMS): `render-block/(?P<block_name>[a-zA-Z0-9-]+)` (GET/POST), `search-posts`, `get-posts-by-id`, `get-latest-posts`, `get-wp-menus`. All `permission_callback => '__return_true'`.
- `includes/make-to-gutenberg.php`, one-shot converter from the **Make page builder** (`_ttfmake-section-ids`, `_ttfmake:{id}:…` post meta, L105-114) into `uamswp/*` block markup. `$parsing_config` maps section types `banner`, `uamswpheader`, `uamswpsingle`/`halves`/`thirds`/`quarters`/`sidebarright`/`sidebarleft` to row layouts `single`/`halves`/`thirds`/`quarters`/`sidebar-right`/`sidebar-left` (L5-40). `$color_class_map` (L48-68) maps legacy `*-back` classes to `uams-color-background--gray-{0,5,15,25,40,55,75,80,95}`. Runs on `page` post type only, when content has no blocks yet.
- `includes/disable-drop-cap.php`, `includes/scripts.php` (registers `uams_design_system_script_people_list`, editor/frontend styles and scripts).
- `uams-design-variables/`, Nunjucks-based design-token build (`data/`, `_templates/`, `_template-partials/`, `_assets/`).

---

## 8. Custom post types and taxonomies

**None.** `grep -rn "register_post_type\|register_taxonomy"` across both repos returns **zero matches**. Both repos work exclusively with the built-in `page` and `post` types and the built-in `category` taxonomy. (Custom types the code *consumes*, providers, locations, people, come from other plugins: `UAMSWP-Find-a-Doc` supplies `acf/fad-providers` and `acf/fad-locations`, and `uamswp/people-list` queries an external design-system data source.)

Taxonomy *references*:
- ACF `taxonomy`-type fields in `acf_fields/post-category-tile.php:68` (`post_tile_category`) and `acf_fields/post-category-tiles.php:115` (`post_tiles_section_category`).
- Plugin feed blocks default `taxonomy => 'category'` with `terms` / `queryTerms` / `useAndLogic` / `relatedTaxonomy` attributes.

---

## 9. Posts: categories, images, excerpt, byline, news syndication

**Post-specific ACF field groups:**
- `group_post_header_options` (`lib/meta-box.php:2014`), `post_title_options` (`none` | `cover`) and `post_cover_image` (8:3 crop, 5120×1920 recommended). A message field warns "Cover image coming soon. Will not display yet." (L2034-2041), **post cover images are defined but not yet rendered**.
- `group_5d893f05c1c49` "UAMS Post Options" (`lib/meta-box.php:2250`), `post_hide_author` (true_false, side box).

**Byline / post info:** `uamswp_post_info_filter()` (`lib/page.php:393-405`) hooks `genesis_post_info`, reads `get_field('post_hide_author')` and strips the author from the post-info string. `genesis_post_info` is moved to `genesis_entry_footer` priority 9 (`lib/page.php:407`), and `genesis_post_meta` is removed on the modules and marketing templates (`templates/modules.php:20`, `templates/marketing.php:26`).

**Featured images:** moved from `genesis_entry_content` to `genesis_entry_header` priority 0 (`functions.php:102-103`). **No requirement is enforced anywhere**, no validation hook, no admin notice, no save-time check. Fallbacks exist instead: `uamswp_post_image()` (`lib/misc.php:15`) and `uamswp_get_first_image()` (`lib/misc.php:26`) scrape the first `<img>` from content when there is no thumbnail. Custom sizes registered at `functions.php:105-122`: `bootstrap-featured` (730×0), `aspect-16-9` (1024×576), `aspect-16-9-small`, `aspect-8-3` (1024×384), `aspect-4-3`, `aspect-2-1`, `aspect-1-1`, `hero-tablet` (455×256), `portrait-3-4` (243×324), `content-image-side` (299), `content-image-center` (630), `content-image-wide` (1020), `content-image-full` (1920). The last four are exposed in the editor's size dropdown via `image_size_names_choose` (`functions.php:124-133`).

**Excerpt:** `add_post_type_support('page', 'excerpt')`, excerpts enabled on **pages** too (`functions.php:85`). On the blog index (`home.php:12-16`), `get_the_excerpt` is filtered to append `</p><p><a href="…" class="btn btn-outline-primary" rel="bookmark" aria-label="{title}">Read More</a>`.

**Categories:** built-in only. `wp_list_categories` and `get_archives_link` are filtered by `uamswp_categories_postcount_filter` (`lib/extras.php:37-43`) to reformat post counts. Category archives feed the `post_tile_category` / `post_tiles_section_category` ACF taxonomy fields and the plugin's `taxonomy`/`terms` block attributes.

**External post links:** post meta **`post_custom_link`** combined with post format `link` makes `uams_get_permalink()` (`functions.php:473-493`) return the external URL instead of the permalink, used for syndicated/linked posts.

**News syndication:** driven by the external `UAMS_Syndicate_News_Base` class.
- The ACF block `acf/uams-news` is registered **only if that class exists** (`lib/blocks.php:75-88`).
- The `modules_news_grid` module case is likewise class-gated (`lib/modules.php:200`).
- Both render `blocks/news.php`, which ends in `do_shortcode('[uamswp_news output="…" news_title="…" hide_title="…" category="…" count="…" offset="…" advanced_cat="…" local="…" style="…" hide_img="…" hide_author="…" hide_date="…" include_link="…" news_position="…" id="…"]')` (`blocks/news.php:96`), wrapped in geo include/exclude logic (L77-95; in admin, geo is bypassed and a "Include/Exclude region(s): …" notice is printed at L92-95).
- `news_format` drives a forced `count`: `grid`→3, `cards`→4, `full`→1, `side`→1.
- `news_local` ("Include Local") and `news_advanced_cat` sit under an "Advanced" accordion.
- The plugin has its own independent syndication stack: `uamswp/news` (marked **Deprecated**), `uamswp/news-list`, `uamswp/news-cards`, with a `host` attribute for cross-site feeds, `useAndLogic` for multi-term queries, `excludePosts` / `hideShownPosts` for dedupe (backed by `includes/query.php`), and `requireImage` / `requireFirstImage` filters.

**Media credit / photo byline:** `lib/media-credit.php` (391 lines) adds a `_media_credit` attachment meta field with an attachment-form field (L54-72), injects credits into captions and content (L105, L174-182), and exposes `_wp_attachment_source_url` / `_wp_attachment_source_name`. The plugin's `uamswp/hero` block has a matching `photoCredit` attribute.