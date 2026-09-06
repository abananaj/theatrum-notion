# Theatrum Notion

One-way sync of WordPress pages, patterns, templates and template parts into the
`chance wp_posts` Notion database. WP-CLI only — no hooks, no cron, no admin UI, no runtime
cost on the site.

```bash
wp notion all status          # read-only drift report, all four targets
wp notion pages status
wp notion patterns status
wp notion templates status
wp notion parts status
wp notion <target> sync --dry-run
wp notion screenshots status  # fills desktop/tablet/mobile from theatrum-audit captures
```

> **Local-only tool.** A development aid. Not part of the deploy, never run from dev or
> prod. URLs come from `home_url()`, so rows get `chancetheater.local` links.
>
> WordPress is authoritative. Nothing is written back to WordPress, and no Notion row is
> ever deleted or trashed.
>
> **Only `wp_`-prefixed Notion properties are written.** Everything else in the database is
> hand-maintained and never touched.
>
> **Set `Status` to `Ignore` and every sync — including `screenshots` — leaves that row
> alone.** It still shows up in the counts, just as `ignored` instead of `unchanged`.

## Documentation

**[`.build/THEATRUM_NOTION.md`](../../../.build/THEATRUM_NOTION.md)** — the single source of
truth: setup, `.env` keys, how the diff engine works, per-target behaviour, and gotchas.
Update that file, not this one.

**[`.build/NOTION_SYNC.md`](../../../.build/NOTION_SYNC.md)** — condensed command sheet,
alongside the breakpoint-audit and screenshot-sync commands.

## Files

| File | |
|---|---|
| `theatrum-notion.php` | Bootstrap. `fields.php` then `sync-base.php` load before the commands. |
| `inc/client.php` | REST client, retry/throttle, property encoders + readers. |
| `inc/files.php` | File-upload support — reserve, send bytes, `files` property encode/read. |
| `inc/fields.php` | `CT_Notion_Field_Map` — declarative property map, shared by every engine. |
| `inc/sync-base.php` | `CT_Notion_Post_Sync` — post-ID-keyed engine (pages, patterns). |
| `inc/cli-pages.php` | `wp notion pages` |
| `inc/cli-patterns.php` | `wp notion patterns` |
| `inc/cli-templates.php` | `wp notion templates` / `wp notion parts` — filename-keyed; these are files, not posts. |
| `inc/cli-screenshots.php` | `wp notion screenshots` — fills `desktop`/`tablet`/`mobile` from `theatrum-audit` captures. |
| `inc/cli-all.php` | `wp notion all` — runs the four wp_posts commands in order. |

Loaded via `../theatrum-notion-loader.php` (mu-plugins don't recurse into subdirectories).
No Composer dependency — core `wp_remote_request()` only.
