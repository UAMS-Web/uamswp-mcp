# Connecting a client

The plugin serves one MCP server over HTTP at `https://<your-site>/wp-json/mcp/uamswp`. On a multisite network each site has its own endpoint and its own settings.

## What the account needs

- To be listed under **Settings > UAMSWP MCP**. With nobody listed, only administrators can connect.
- To be able to edit posts or, where Find-a-Doc is active, providers.
- Its own Application Password. Never share an administrator's.

Application Passwords are sent with every request, so connect over HTTPS only.

## Claude Code

```bash
claude mcp add --transport http uamswp https://<your-site>/wp-json/mcp/uamswp \
  --header "Authorization: Basic $(printf '<login>:<application password>' | base64)"
```

The command stores the header in the client's configuration. Treat that file as a secret, and revoke the Application Password under **Users > Profile** if it is exposed.

## Check the connection

Ask the client to describe the site. A reply naming the site's templates and blocks means the connection works. A refusal says why: see [Troubleshooting](Troubleshooting.md).
