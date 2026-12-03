# Architecture

## Request path

```
Claude Code / Desktop
   | Streamable HTTP, Basic auth (Application Password)
   v
/wp-json/mcp/uamswp                      MCP Adapter HttpTransport
   | transport permission: logged in + edit_posts + allowlist (Mcp\Server::transport_permission)
   v
WP_Ability uamswp/<name>                 registered by Abilities\Registry
   | permission_callback (per-type capability, object-level for updates)
   | execute wrapper: Rate_Limiter -> ability execute -> Audit_Log
   v
Ability class (Discovery | Content | Kb | Clinical | People)
   | resolves references, builds post fields, compiles sections
   v
Services\Acf_Writer                      for anything with ACF fields (pages, posts, clinical)
   | name->key, resolve, merge, required + conditional check, acf_validate_values
   | wp_insert_post / wp_update_post
   | acf_save_post($id, $values)  ==>  acf/save_post chain (Find-a-Doc priority 5..50)
   v
Content_Reader                           canonical record back to the client
```

## Why abilities and not a custom endpoint

The adapter owns the protocol (sessions, tool listing, schema wrapping, error codes). Abilities are also callable through `/wp-json/wp-abilities/v1/uamswp/<name>/run` and `wp mcp-adapter serve`, so the domain layer is not tied to MCP. If the adapter ever has to be replaced, only `includes/mcp/class-server.php` changes.

## Integration detection

`Plugin::integration()` checks at runtime: `clinical` when ACF and the `provider` post type exist, `kb` when `MKB_Options` exists, `people` when `uamspeople_taxonomy_slots()` exists. `Registry::active_categories()` intersects that with the admin "enabled categories" setting. One build serves every install.

## Section spec (page content)

`Services\Block_Compiler` turns an ordered list of typed sections into block markup. `prose` handles a small Markdown subset, `html` wraps raw HTML in `core/html`, `section` wraps children in `acf/uams-section`, and any other type is treated as an ACF block short name whose `fields` are validated against that block's live field group. The theme's marketing-template whitelist (`functions.php`, `allowed_block_types`) is enforced through `get_allowed_block_types()`.

ACF block attributes follow the post-meta layout: `data.<name> = value`, `data._<name> = field_key`, repeaters as `<name>_<i>_<sub>` with `<name>` holding the row count. This must be confirmed against a real saved page before Phase 1 ships (see block-compiler.md).

## Security model

| Layer | Check |
|---|---|
| Transport | HTTPS, Application Password, `edit_posts`, user allowlist (admins only when the allowlist is empty) |
| Ability | `permission_callback` uses the post type's own capability family (`edit_physicians`, `publish_locations`, and so on) and `edit_post` on the specific ID for updates |
| Writer | Derived fields rejected; unknown fields rejected; references resolved without guessing; required and conditional logic enforced; ACF validators run |
| Status | Draft by default; `publish` needs `confirm: true` plus the publish cap; trash only, never delete |
| Rate limit | Per user per minute, reads and writes separately, in the ability wrapper |
| Audit | `uamswp_mcp_audit` table: who, ability, post, outcome, input hash and field names (never payloads), duration; provenance meta `_uamswp_mcp_origin` shows an "AI-assisted" badge in list tables |
| Output | `Content_Reader` strips tags and truncates long text, so stored content re-enters the model as data, not instructions |

## Out of scope by decision

`templates/modules.php` pages (read-only, listed by `list-modules-pages`), `uamswp-plugin-gutenberg` (WDS only), NPPES prefill (later, read-only), OAuth (Phase 3 decision), bulk import, taxonomy term creation for clinical taxonomies.
