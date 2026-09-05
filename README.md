# Theatrum Notion

One-way sync of WordPress pages, patterns and templates into their Notion databases.
WP-CLI only — no hooks, no cron, no admin UI, no runtime cost on the site.

```bash
wp notion pages status        # read-only drift report
wp notion patterns status
wp notion templates status
wp notion <target> sync --dry-run
```

> **Local-only tool.** A development aid. Not part of the deploy, never run from dev or
> prod. URLs come from `home_url()`, so rows get `chancetheater.local` links.
>
> WordPress is authoritative. Nothing is written back to WordPress, and no Notion row is
> ever deleted or trashed.

## Documentation

**[`.build/THEATRUM_NOTION.md`](../../../.build/THEATRUM_NOTION.md)** — the single source of
truth: setup, `.env` keys, how the diff engine works, per-target behaviour, and gotchas.
Update that file, not this one.

**[`.build/NOTION_SYNC.md`](../../../.build/NOTION_SYNC.md)** — condensed command sheet,
alongside the breakpoint-audit and screenshot-sync commands.

## Files

| File | |
|---|---|
| `theatrum-notion.php` | Bootstrap. `sync-base.php` must load before the commands. |
| `inc/client.php` | REST client, retry/throttle, property encoders + readers. |
| `inc/sync-base.php` | `CT_Notion_Post_Sync` — shared post-ID-keyed engine. |
| `inc/cli-pages.php` | `wp notion pages` |
| `inc/cli-patterns.php` | `wp notion patterns` |
| `inc/cli-templates.php` | `wp notion templates` — standalone; templates are files, not posts. |

Loaded via `../theatrum-notion-loader.php` (mu-plugins don't recurse into subdirectories).
No Composer dependency — core `wp_remote_request()` only.
