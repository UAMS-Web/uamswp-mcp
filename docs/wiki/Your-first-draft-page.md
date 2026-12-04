# Your first draft page

At the end of this walkthrough the client has created a draft page, and nothing on the site is published. Written against v0.5.6.

The account used here needs permission to edit pages, as an Editor has. Before starting, the plugin has to be installed and active: see [Installation (README)](https://github.com/UAMS-Web/uamswp-mcp#install).

1. A site administrator opens **Settings > UAMSWP MCP** and ticks the account that will connect. The page shows the endpoint address.
2. Sign in to WordPress with that account and create an Application Password under **Users > Profile**. WordPress shows it once.
3. Add the server to the client, as [Connecting a client](Connecting-a-client.md) shows. The client lists tools whose names start with `uamswp-`.
4. Ask the client to describe the site. It calls `uamswp-describe-site` and reports the integrations, templates, blocks and what the account may do.
5. Ask for a draft, for example: "Create a draft page called Test page with one paragraph that says Hello." It calls `uamswp-create-page` and returns the post ID with edit and preview links.
6. Open the edit link. The page is a draft, and **Settings > UAMSWP MCP** lists the calls under **Recent activity**.

**Note:** every tool that writes accepts `dry_run: true`, which reports what would be written without writing it. Some tools, such as `media-from-url`, do not check the request in a dry run.

Next: [Page and post sections](Page-and-post-sections.md) for richer content, and [Review and undo](Review-and-undo.md) before changing anything that is published.
