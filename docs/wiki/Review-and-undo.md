# Review and undo

An AI change to content that visitors can see does not apply on its own. An administrator decides it. Written against v0.5.6.

## What is held

- A change to published or scheduled content: an edit, a link, a status change, trashing or reordering.
- Publishing or scheduling a draft.
- Creating or updating a draft clinical record when one of its two-way relationship fields would also change a published record.

The tool answers `held_for_review` with a change number, and nothing has changed yet. Other writes, such as a new draft or an edit to a draft, apply right away.

## Approve or reject

1. Open **Tools > AI Changes** as an administrator. Waiting changes show who asked, the tool, the live records and a summary of the proposed values, each cut to 140 characters.
2. Choose **Approve** to apply the change as the person who asked for it, or **Reject** to leave the content as it is.
3. A change that fails when approved without saving anything is listed under **Closed** with the error. One that fails after saving part of it is listed under **Applied changes** with the error, where the saved part can be undone.

The person who asked can have the client call `uamswp-get-change` with the change number to see whether it is held, applied, rejected, failed or undone.

## Undo

Applied changes that wrote to a post are listed under **Applied changes**, the 50 most recent. **Undo** puts the posts it touched back the way they were and moves posts it created to the trash.

- If one of those posts has changed since, **Undo** stops and names it. **Undo anyway** also removes the later edits.
- A change to a provider or location made while ACF Custom Database Tables kept their values cannot be undone after that plugin is turned off. Edit those records by hand.

**Note:** the change list stores what each call asked for, so that it can be reviewed and applied. The audit log does not: see [Settings](Settings.md).
