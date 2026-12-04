# Page and post sections

Page, post and knowledge base content is sent as a list of sections, in order. The plugin turns them into the blocks the editor would have saved, checking each against the site's own block fields and the template's list of allowed blocks. Written against v0.5.6.

## Section types

| `type` | Keys | Result |
| --- | --- | --- |
| `prose` | `markdown` | Headings, paragraphs, lists and quotes |
| `html` | `html` | A Custom HTML block; unsafe markup is removed |
| `section` | `heading`, `hide_heading`, `background_color`, `sections` | A UAMS section holding other sections |
| a UAMS block's short name, such as `cta` | `fields` | That block, with its fields by name |

## Example

```json
[
  {"type": "prose", "markdown": "## About the clinic\n\nParagraph with **bold** and [a link](https://example.org)."},
  {"type": "section", "heading": "Visit us", "sections": [
    {"type": "prose", "markdown": "- Parking is free.\n- Walk-ins are welcome."}
  ]}
]
```

## Rules

- The Markdown understood is headings, paragraphs, ordered and unordered lists, block quotes, bold, italic written with `*`, inline code and links. Fenced code blocks, nested lists and underscore emphasis are not supported. A level 1 heading becomes level 2, since the page title is level 1.
- Ask for a block's fields with `uamswp-get-schema` and `block`. Unknown fields, missing required fields and invalid choices are errors, and each error names the field.
- Images are referenced after `uamswp-media-from-url` has added them to the media library, which requires alt text unless the image is marked decorative.
- Updating content replaces it, unless `content_mode` is `append`.
