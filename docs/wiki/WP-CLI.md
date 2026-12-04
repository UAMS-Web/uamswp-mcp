# WP-CLI

The plugin adds `wp uamswp-mcp`. On a multisite network, add `--url=<site address>`. Written against v0.5.6.

| Command | What it does |
| --- | --- |
| `wp uamswp-mcp abilities` | List the tools registered on the site. |
| `wp uamswp-mcp run <tool> --user=<login> [--input=<json>]` | Run one tool as a user. The tool name has no prefix. |
| `wp uamswp-mcp audit [--limit=<n>]` | Show recent audit rows. |
| `wp uamswp-mcp install` | Create or repair the audit table. |
| `wp uamswp-mcp diff-provider --reference=<id> --user=<login> [--keep]` | Create a copy of a provider through the plugin and compare its fields, terms, ordering and table rows with the original's. |
| `wp uamswp-mcp compare-provider --reference=<id> --twin=<id>` | Compare a kept copy again. |

```bash
wp uamswp-mcp run describe-site --user=<login>
wp uamswp-mcp run create-page --user=<login> --input='{"title":"Test","dry_run":true}'
```

**Warning:** `diff-provider` writes a real provider copy. Without `--keep` it deletes that copy and its links afterward. Use it to check an upgrade, not as a routine command.
