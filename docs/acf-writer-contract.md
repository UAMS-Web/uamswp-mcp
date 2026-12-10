# ACF Writer Contract

`UAMSWP\MCP\Services\Acf_Writer::write( array $args )` is the only path that writes ACF-backed content.

## Input

| Key | Type | Meaning |
|---|---|---|
| `post_type` | string | Required. Must be registered. |
| `post_id` | int | 0 to create, else the post to update (type must match). |
| `post` | array | `wp_insert_post` fields: `post_title`, `post_name`, `post_status`, `post_parent`, `post_content`, `post_excerpt`, `menu_order`, `page_template`, `meta_input`. |
| `fields` | array | Field **names** to values. Groups and repeaters nest by name. Repeater rows are plain arrays. |
| `reject` | string[] | Names that may not be set (derived and deprecated). |
| `dry_run` | bool | Validate and resolve only. |
| `after_save` | callable | Runs after `acf_save_post`, receives the post ID. |

## Value shapes by ACF type

| ACF type | Accepted input | Stored as |
|---|---|---|
| text, textarea, url, email, maskfield | string | string |
| wysiwyg | HTML string | `wp_kses_post` filtered |
| number | number | string |
| true_false | bool or truthy | `"1"` / `"0"` |
| select, radio, button_group | choice value | string (or array for multi-select) |
| checkbox | array of choice values | array of strings |
| taxonomy | term ID, slug, or name (array when the field is multi-select or checkbox) | term ID string(s) |
| post_object, relationship | post ID, slug, or title (array when multiple) | post ID string(s) |
| image, file | attachment ID or media-library URL | attachment ID string |
| gallery | array of attachment IDs | array |
| link | `{url, title?, target?}` or a URL string | link array |
| date_picker | `Ymd` | as given |
| time_picker | `H:i:s` | as given |
| google_map | `{address, lat, lng}` | array |
| group | object by sub-field name | object by sub-field key |
| repeater | array of objects by sub-field name | `row-N` objects by sub-field key |
| flexible_content | not supported | error |

A value for a taxonomy field with Save Terms on is refused when the user lacks the taxonomy's `assign_terms` capability, because ACF PRO 6.8.13 and later ignores it and reports the save as done. The check applies with every ACF PRO version, and an empty value is refused too.

Remote image URLs are refused; call `media-from-url` first so alt text is supplied on purpose.

## Steps

1. Reject unknown names and names in `reject`. Errors list every problem at once.
2. Convert names to keys, resolving references. Ambiguous references return `candidates`.
3. On update, load every other top-level field raw (`get_field($key, $id, false)`) and merge, so priority-5 handlers see the full record as the form would post it.
4. Required check over the merged set, skipping `reject` names, honoring ACF conditional logic (`Acf_Writer::conditions_met`, OR of AND groups; missing targets fall back to defaults).
5. `acf_reset_validation_errors()`, `acf_validate_values($merged, 'acf')`, collect `acf_get_validation_errors()` (image ratios, spotlight rules, min/max).
6. Dry run stops here and returns `would_write` by name.
7. `wp_insert_post` / `wp_update_post` with `wp_slash`.
8. `$_POST = []`, `acf_save_post($id, $merged)`, restore `$_POST`, `clean_post_cache`.
9. `after_save`, then return the canonical result including `derived` (scalar values the chain produced for fields the caller did not send).

## What the save chain does for Find-a-Doc (verified in class.fad-acf-functions.php)

Priority 5: `physician_save_post` (full name, ASP filter, region and portal from locations), `uamswp_sync_acf_save_post` (bidirectional provider/location/expertise/expertise), `clinical_title_save_post`, spotlight reconcile hooks. Priority 6: `resources_save_post`. Priority 7: `location_save_post`. Priority 10: ACF writes values; `update_facetwp_index`. Priority 20: `location_save_post_after` sets `post_parent`; spotlight title, slug, image. Priority 50: `custom_excerpt_acf`.

All of them read `$_POST['acf']` by field key, which is exactly what `acf_save_post($id, $values)` populates.

## Custom database tables

Provider and location fields are mapped to `uamswp_physicians` and `uamswp_locations` (ACF Custom Database Tables) with core meta storage disabled. The writer never touches those tables; ACF's `acf/update_value` pipeline does, which is why `update_post_meta` would be wrong.

## Known gaps

- Flexible content (the `uamswp_modules` builder) is unsupported by design.
- ACF's server-side validation only inspects supplied values; the writer's own required check covers omissions.
- `acf_save_post` applies `wp_kses_post_deep` for users without `unfiltered_html`; on multisite that is everyone but super admins, so raw script embeds in WYSIWYG fields will be stripped. That matches the admin form.
