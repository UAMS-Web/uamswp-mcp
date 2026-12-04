# Server rules

These hold whatever the client is asked to do. Written against v0.5.6.

- New content is a draft. Publishing goes through `set-status` with `confirm: true` and the publish permission for that content type.
- Changes to published content wait for an administrator: see [Review and undo](Review-and-undo.md).
- Nothing is deleted permanently by a tool. `trash-content` moves a post to the trash.
- Find-a-Doc fields that the site computes cannot be set; its own save process fills them in.
- Pages on the legacy Modules template are read only.
- Images enter through `media-from-url`, which requires alt text unless the image is marked decorative.
- Every call is recorded in the audit log: who, what, which post and the outcome, without the values sent.
- A call needs both the site's access list and the account's own WordPress permissions.
