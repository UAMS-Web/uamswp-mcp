# Block Compiler

`Services\Block_Compiler::compile( array $sections, ?int $post_id, string $post_type )` returns serialized block markup or a `WP_Error` with `data.errors[]`.

## Section kinds

```json
[
  {"type": "prose", "markdown": "## Heading\n\nParagraph with **bold** and [a link](https://uams.edu).\n\n- item\n- item"},
  {"type": "html", "html": "<p>Raw HTML, kses-filtered.</p>"},
  {"type": "cta", "fields": {"cta_bar_heading": "Make an appointment", "cta_bar_body": "<p>Same-day visits.</p>", "cta_bar_action_type": "phone", "cta_bar_phone_prepend": "Call", "cta_bar_phone": "501-686-8000", "cta_bar_layout": "cta-bar-centered", "cta_bar_size": "normal", "cta_bar_background_color": "bg-red"}},
  {"type": "section", "heading": "About the clinic", "background_color": "bg-white", "sections": [ {"type": "prose", "markdown": "..."} ]},
  {"type": "fad-providers", "fields": {"block_fad_providers_heading": "Our team", "block_fad_providers_filter_aoe": ["Cardiology"], "block_fad_providers_count": 6}}
]
```

Any `type` other than `prose`, `html`, and `section` is treated as an ACF block short name (`acf/<type>`). Fields are validated against the block's live field group: unknown names, missing required fields, and invalid choices are errors. Taxonomy, post, and image references are resolved the same way as in the writer.

## Markdown subset

Headings (`#` through `######`, h1 is demoted to h2 because the page title is the h1), paragraphs, unordered and ordered lists, block quotes, inline bold, italic, code, and links. Everything else is plain text. HTML in Markdown is escaped; use an `html` section for markup.

## Whitelist enforcement

`allowed_blocks()` builds a `WP_Block_Editor_Context` for the target post and calls `get_allowed_block_types()`, which runs the theme's `allowed_block_types` filter (`uams-2020/functions.php`). On the marketing template that yields the marketing list, with `acf/uams-content` only for `manage_options` users. For a page that does not exist yet, `Content::check_marketing_whitelist()` re-runs the check after compilation.

## ACF block serialization

The compiler serializes each block with `serialize_block()` and joins top-level blocks with a blank line, as the editor does:

```
<!-- wp:acf/cta {"name":"acf/cta","data":{"cta_bar_heading":"...","_cta_bar_heading":"field_cta_bar_heading_b", ...},"align":"full","mode":"auto"} /-->
```

Repeater data is flattened as ACF stores meta: rows first, as `action_bar_section_0_action_bar_section_heading` and so on, each paired with an underscore key holding the field key; then `action_bar_section` holding the row count as an integer, and `_action_bar_section`.

### Verify before shipping (Phase 1 exit criterion)

**Status, September 27, 2026:** done locally on a copy of the site (WordPress 7.0.5, ACF PRO 6.8.10). A CTA Bar and an Action Bar with three sections were built in the real editor and saved; the compiler output for the same values is byte-identical except `"mode"` on the first block (see below). Fixture and spec: `tests/integration/fixtures/acf-cta-action-bar.html` and `.sections.json`; test: `BlockCompilerTest::test_acf_blocks_match_editor_markup` (skips unless the theme's ACF blocks are registered). Repeat on staging before production.

Findings that changed `compile()` and `flatten_into()`: attributes are ordered `name, data, align, mode`; the repeater row count is an integer placed after its rows; top-level blocks are separated by `\n\n`. The editor did not add an `id` attribute, and field keys keep the theme's `_b` suffix, as the compiler already emitted. Open: the editor saved the first block with `"mode":"preview"` although both blocks register `mode: auto`, and the second block kept `auto`. The cause was not found; mode only affects the editor UI, and the compiler keeps `auto`. Inner blocks (`acf/uams-section`) were not compared.

1. In the real editor on staging, add one UAMS CTA Bar block and one UAMS Action Bar block with three sections (the block requires at least three) to a scratch page, save.
2. `wp post get <id> --field=post_content` and compare with the compiler output for the same values (`wp uamswp-mcp run create-page --input='{...,"dry_run":true}'` returns `compiled_blocks`).
3. Differences to look for: the `id` attribute (`block_<uniqid>`) that the editor adds, key suffixes (`_b`), and how empty repeaters and false booleans are stored. Adjust `flatten_into()` to match, then add the captured markup to `tests/integration` as a fixture.

Neither repository contains a serialized `acf/*` example, so this step is not optional.
