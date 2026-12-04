# Tools

Each tool is a WordPress ability named `uamswp/<name>`; MCP clients see it as `uamswp-<name>`. Which ones a site offers depends on its plugins and [Settings](Settings.md). Every tool also checks that the account may do what is asked. Written against v0.5.6.

## Discovery (read only)

| Tool | What it does |
| --- | --- |
| `describe-site` | Site identity, integrations, templates, blocks, the account's permissions and the rules. Call it first. |
| `list-content-types` | Post types on the site, whether the account can edit and publish each, and the tools that apply. |
| `get-schema` | Fields of a post type, taxonomy or block, from the live field groups. |
| `list-terms` | Terms in a taxonomy. |
| `search-content` | Find posts by title or text. |
| `get-content` | The record of one post; long text is cut short unless `full` is set. |
| `resolve-reference` | Turn a name or slug into an ID, or list the candidates. |
| `list-modules-pages` | Pages still on the legacy Modules template. |
| `get-change` | The state of one change, by number. |
| `list-audit` | Recent activity (administrators). |

## Pages and posts

| Tool | What it does |
| --- | --- |
| `create-page`, `update-page` | Create a draft page, or change the supplied parts of one. |
| `create-post`, `update-post` | The same for posts, with categories, tags and an external link. |
| `media-from-url` | Add an image or document to the media library (files reported as over 20 MB are refused; alt text required unless `decorative`). |
| `set-status` | Move content between draft, pending, publish and private. Publishing and private need `confirm: true`. |
| `trash-content` | Move a post to the trash; needs `confirm: true`. |

## Knowledge base

`create-kb-article`, `update-kb-article`, `search-kb`, `list-kb-topics`, `create-kb-topic`, `create-faq` and `kb-feedback-summary`.

## Clinical content

`create-<type>` and `update-<type>` for `provider`, `location`, `expertise`, `condition`, `treatment` and `clinical-resource`, and `link-content` to add or remove one relationship between two records. Fields are sent by name; ask `get-schema` for them. Values the site computes itself, such as a provider's full name, are refused as input; a provider spotlight's title and slug are accepted and then overwritten.

## People

`create-person`, `update-person`, `search-people`, `list-people-groups` and `reorder-people`.
