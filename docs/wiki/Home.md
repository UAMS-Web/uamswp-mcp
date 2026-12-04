# UAMSWP MCP

UAMSWP MCP lets an AI client such as Claude Code create and update content on a UAMS WordPress site through a fixed set of tools. New pages, posts and records are drafts, and changes to published content wait for an administrator.

This wiki covers using the plugin: connecting a client, the settings, the tools and what to do when something is refused. The [README](https://github.com/UAMS-Web/uamswp-mcp#readme) covers the requirements, installation and development.

## Getting started

- [Your first draft page](Your-first-draft-page.md): from a new install to a draft created by the client.
- [Connecting a client](Connecting-a-client.md): the endpoint, the account and the Application Password.

## Guides

- [Review and undo](Review-and-undo.md): what is held, and how an administrator approves, rejects or undoes a change.
- [Page and post sections](Page-and-post-sections.md): how content is described and turned into blocks.

## Reference

- [Settings](Settings.md): who may connect, which tool categories are on, rate limits and the audit log.
- [Tools](Tools.md): every tool, by category.
- [Server rules](Server-rules.md): what the server enforces whatever the client asks.
- [WP-CLI](WP-CLI.md): the `wp uamswp-mcp` commands.

## Troubleshooting

- [Troubleshooting](Troubleshooting.md): refusals and errors, by what is shown.
