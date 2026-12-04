# Troubleshooting

Written against v0.5.6.

- [The plugin says it is inactive](#the-plugin-says-it-is-inactive)
- [The connection is refused without a reason](#the-connection-is-refused-without-a-reason)
- [Only administrators can use these tools](#only-administrators-can-use-these-tools)
- [The account is not on the list](#the-account-is-not-on-the-list)
- [A tool or category is missing](#a-tool-or-category-is-missing)
- [Rate limit exceeded](#rate-limit-exceeded)
- [held_for_review](#held_for_review)
- [Publishing is refused](#publishing-is-refused)
- [The page is read only](#the-page-is-read-only)
- [Section spec has errors](#section-spec-has-errors)
- [A change cannot be undone](#a-change-cannot-be-undone)

## The plugin says it is inactive

The admin notice names what is missing: WordPress 6.9 or later, or the MCP Adapter plugin. Update or activate it.

## The connection is refused without a reason

A 401 answer, with no word about the account list, means the request carried no valid login. Check the Application Password, that the header holds `<login>:<application password>` encoded in Base64, and that the address starts with `https://`.

## Only administrators can use these tools

Nobody is listed under **Settings > UAMSWP MCP** on this site. An administrator adds the account there.

## The account is not on the list

Other accounts are listed and this one is not. An administrator adds it. On a multisite network each site has its own list.

## A tool or category is missing

The category's plugin is not active, or the category is unchecked in [Settings](Settings.md).

## Rate limit exceeded

The account made more calls in one minute than the limit allows. Wait a minute, or an administrator raises the limit.

## held_for_review

Not an error. The change waits in **Tools > AI Changes**: see [Review and undo](Review-and-undo.md).

## Publishing is refused

`Publishing requires confirm: true.` means the call left out the confirmation. A refusal that says the account cannot publish means it lacks the permission; set the status to pending and ask someone who has it.

## The page is read only

The page uses the legacy Modules template, so its content cannot be edited. Rebuild it on the default template first.

## Section spec has errors

The error lists each field and what is wrong with it. A block that is not allowed on the template is named with the blocks that are. See [Page and post sections](Page-and-post-sections.md).

## A change cannot be undone

If the message names records that changed since, **Undo anyway** removes those later edits too. If it names ACF Custom Database Tables, edit the records by hand.
