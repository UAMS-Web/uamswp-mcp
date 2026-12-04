# Settings

**Settings > UAMSWP MCP**, for administrators, per site. Written against v0.5.6.

| Setting | Default | Effect |
| --- | --- | --- |
| Allowed users | none | The accounts that may use the tools. With none listed, administrators only. Saving keeps allowed accounts the page did not list. |
| Enabled categories | all | Which tool categories are offered. A category also needs its plugin to be active. Leaving every box checked, or none, enables every detected category. |
| Rate limits per user per minute: reads | 120 | Read calls per user. `0` removes the limit. |
| Rate limits per user per minute: writes | 20 | Write calls per user. `0` removes the limit. |
| Audit retention (days) | 180 | How long audit rows are kept. At least 7. |
| Provider Brand organization | off | Shown where providers exist. Makes the Brand tab visible and editable on the provider edit screen. |

## Categories

| Category | Needs |
| --- | --- |
| Discovery | nothing more |
| Pages and posts | nothing more |
| Knowledge base | MinervaKB |
| Clinical content | ACF PRO and UAMSWP Find-a-Doc |
| People | UAMSWP People Showcase |

## Recent activity

The page lists the latest audit rows: when, who, which tool, which post, the outcome, the time taken and any message. The audit log records the names of the fields sent and a fingerprint of the request. The values are not stored as such, though an error message may quote one.

Posts changed through the tools are marked **AI-assisted** in the post and page lists. Changes made by `link-content` or `reorder-people`, and the other side of a two-way link, are not marked.
