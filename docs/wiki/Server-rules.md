# Server rules

These hold whatever the client is asked to do. Written against v0.5.6.

- New pages, posts and records are drafts. Publishing goes through `set-status` with `confirm: true` and the publish permission for that content type.
- Changes to published content wait for an administrator: see [Review and undo](Review-and-undo.md).
- Nothing is deleted permanently by a tool. `trash-content` moves a post to the trash.
- Find-a-Doc fields that the site computes cannot be set; its own save process fills them in.
- Pages on the legacy Modules template cannot be edited. Their status can still be changed and they can be trashed, with review where the page is published.
- Uploaded media, new knowledge base topics and new tags exist on the site at once, without review. A new topic cannot be undone from **Tools > AI Changes**.
- Images enter through `media-from-url`, which requires alt text unless the image is marked decorative.
- Tool calls are recorded in the audit log: who, what, which post and the outcome. The values sent are not stored as such, though an error message may quote one. A refused connection is not recorded.
- A call needs both the site's access list and the account's own WordPress permissions.
