# Theatrum Notion

Mirrors WordPress pages, patterns, templates and template parts into the **`chance wp_posts`** Notion database so the Notion index stops drifting from the site. Driven by WP-CLI — a command you run yourself, no AI in the loop, no hooks, no cron, no admin UI, no runtime cost on the site.

- **Code**: `wp-content/mu-plugins/theatrum-notion/` (mu-plugin, and its own git submodule — see `.gitmodules`).
- **Direction is one-way**: WordPress → Notion, with one deliberate exception — `wp notion pull-terms` pulls `post_tag`/`wp_pattern_category` terms the other way and touches nothing else. See [`## Pull terms from Notion`](#pull-terms-from-notion).
- **No Notion row is ever deleted or trashed.** Rows that match nothing are counted and reported; cleanup stays a human decision in Notion.
- **Local only.** This is a development aid. It is not part of the deploy, must not be run from dev or prod, and has no production origin anywhere in it — URLs come from `home_url()`, so rows get `chancetheater.local` links.

**This file is the source of truth.**

```bash
wp notion all status          # read-only drift report, all four targets
wp notion pages status
wp notion patterns status
wp notion templates status
wp notion parts status
wp notion <target> sync --dry-run
wp notion screenshots status  # fills desktop/tablet/mobile from theatrum-design audit captures
wp notion pull-terms status   # the exception: reads post_tag/wp_pattern_category FROM Notion
```

## What syncs where

All four targets share **one** database — `chance wp_posts` `394f07d0…18094d` — and are told apart by the `wp_post_type` property. It is the former pages database, renamed and grown; `NOTION_PATTERNS_DB` and `NOTION_TEMPLATES_DB` are gone.

| Command                 | WordPress source                              | `wp_post_type`               | Fields written on top of the common four       |
| ----------------------- | --------------------------------------------- | ---------------------------- | ---------------------------------------------- |
| `wp notion pages`       | `post_type=page`                              | `page`                       | `wp_post_url`, `wp_menu_order`, `wp_post_tags` |
| `wp notion patterns`    | `post_type=wp_block`                          | `pattern`                    | `wp_synced_pattern`, `wp_pattern_category`     |
| `wp notion templates`   | `templates/*.html`                            | `template`                   | —                                              |
| `wp notion parts`       | `parts/*.html`                                | `part`                       | —                                              |
| `wp notion all`         | all four, in that order                       | —                            | —                                              |
| `wp notion screenshots` | `.audit/breakpoints/<run>/` (theatrum-design) | (matches existing rows only) | `desktop`, `tablet`, `mobile`                  |
| `wp notion nesting`     | the `wp_block` graph (theatrum-design)        | (matches existing rows only) | `wp_includes_pattern`                          |

The common four, written by every command except `screenshots` and `nesting`, neither of which ever creates or retypes a row: `wp_post_title`, `wp_post_id`, `wp_post_name`, `wp_post_type` — plus `wp_post_sync_status` as bookkeeping.

**The `wp_` prefix is the contract**: a prefixed property is sync-owned and WordPress wins. Everything else — `Status`, `Page type`, `Layout type`, `Data type`, `notes`, `Show in Nav?`, `Parent item`, `Sub-item`, `ct tasks` — is hand-maintained and never touched. The `wp_includes_pattern` relation belongs to `wp notion nesting` and the `desktop` / `tablet` / `mobile` file properties to `wp notion screenshots` ([`NOTION_SCREENSHOT_SYNC.md`](../../../.build/NOTION_SCREENSHOT_SYNC.md)) — a separate command in this same plugin, never touched by `pages`/`patterns`/`templates`/`parts`/`all`. It never creates or retypes a row either: it only attaches files to rows the other commands already matched.

**`Status` doubles as a per-row kill switch.** It's a Notion "status"-type property (not "select" — a different wire shape, read by `ct_notion_read_status()`), and it is hand-maintained like everything else un-prefixed. But every `sync` — `pages`, `patterns`, `templates`, `parts`, `screenshots` — checks it first via `CT_Notion_Field_Map::is_ignored()` and skips the row entirely when it reads `Ignore`, logging `IGNORE` and counting it separately from `unchanged` in the summary. `status`/`verify` are unaffected; only writes skip an ignored row.

### The two taxonomy mirrors

`wp_pattern_category` maps **1:1** — every Notion option is a `wp_pattern_category` term *name*, so no translation is needed.

`wp_post_tags` does not. The Notion options are a normalisation of the `post_tag` term names: each `[...]` group becomes one option with a trailing ` pg` dropped, so `[form pg]` → `form`, `[MAIN]` → `MAIN`, and the single WP term `[ICONS] [2-column pg]` contributes **two** options. An unbracketed name like `For Members` passes through whole. Normalising first is load-bearing: sending the raw `[form pg]` would make Notion create a *second* option beside the existing `form`. Notion creates any option name it has not seen, so a tag with no option yet is added rather than skipped — that is deliberate, and it is why the normalisation has to be right.

## Setup

1. Create a Notion **internal integration** at <https://www.notion.so/my-integrations> and copy the token.
2. Open the database → **⋯ → Connections** → add the integration. Skipping this returns HTTP 404 on every request.
3. Add to the **local** `wp_root/.env`:

```
# notion
NOTION_TOKEN=ntn_xxxxxxxxxxxx
NOTION_POSTS_DB=394f07d0536780f88ddbdd272318094d
```

Values must be **unquoted** — the hand-rolled `.env` parser at the top of `wp-config.php` does no quote stripping, so `"ntn_…"` would send the quote marks to Notion. `.env` is gitignored and not carried by the deploy, which is what keeps this local.

`NOTION_PAGES_DB` is still accepted as a fallback for the same value, so an `.env` written before the merge keeps working untouched.

## How it works

`status` is always **read-only** — run it first. `sync` pushes.

Pages and patterns key on the **WordPress post ID**, held in the Notion `ID` property. Both run the same engine (`inc/sync-base.php`):

1. Fetch every live post of the type, and every Notion row, once each (100 rows/request).
2. For each post, find the row(s) whose `ID` matches.
3. Diff each property and `PATCH` **only what actually differs** — so a second run writes nothing.
4. A post with no row is **held back** for the confirmation step below; a row matching no live post is counted and left completely alone.
5. If several rows share an ID, **all** of them are updated so every copy is correct, and the duplicate is reported. Merging them is a human decision.

The Notion page UUID is cached in postmeta `_ct_notion_page_id`, so `--id=<id>` can skip the full fetch.

Templates and parts don't fit that model at all and get their own engine — see below.

### Sharing one database

WordPress post IDs are unique **across** post types, so keying on `wp_post_id` alone is still unambiguous now that everything lives together. What the merge changes is scoping:

- A row whose ID is a live post of this command's type belongs to this command **whatever its `wp_post_type` currently says** — the run corrects that property rather than skipping the row. `status` counts these under `wrong wp_post_type`.
- Orphan reporting is scoped to rows *declaring* this command's type, so a pages run no longer calls all 157 pattern rows orphans.
- ID-less rows are adoptable only if they declare this type or none at all.

`wp_post_type` is written from a fixed whitelist (`page`, `pattern`, `template`, `part`). Notion silently creates a select option for any name it has not seen, so an unrecognised value would quietly grow the property rather than failing.

### Creating rows is never automatic

Updating a row that already exists is safe and idempotent. **Adding** rows is the one thing here that a human then has to undo by hand, and a stale or half-imported WordPress install would otherwise quietly fill a shared Notion database with junk. So every `sync`:

1. Updates everything that already matches.
2. Lists whatever has no row.
3. **Stops and asks** — `Create 12 new row(s) in Notion? [y/N]`.

`--create` (or `--yes`) answers in advance. `--dry-run` never asks and never writes. A non-interactive run — piped, scripted, no TTY — reads EOF and **declines**, so nothing is created unattended by accident. Declining still prints the summary, with a `N not created - re-run with --create` reminder.

This applies to all four commands. `wp notion all sync` runs them in turn, so it asks up to four times unless you pass `--create`.

### Which posts are included

Everything except `auto-draft`, `trash` and `inherit` (revisions). So drafts, private pages and custom statuses like `archive` are all synced; trashed patterns are not.

### Rate limits and failures

Notion allows roughly 3 requests/second. The client throttles 350 ms after each write, retries HTTP 429 up to 3 times honouring `Retry-After`, and retries 5xx once. A per-item failure warns and continues; the command exits non-zero if anything failed. `Notion-Version` is pinned to `2025-09-03` in `inc/client.php`, which queries `/data_sources/{id}/query` rather than the pre-2025 `/databases/{id}/query`; `ct_notion_data_source_id()` derives the data source id from `NOTION_POSTS_DB` (`GET /v1/databases/{id}` → `data_sources[0]`) so the UUID lives in `.env`, not in code.

## Pages

`wp_post_title` ← `post_title`, `wp_post_id` ← post ID, `wp_post_name` ← slug, `wp_post_url` ← permalink, `wp_menu_order` ← `menu_order`, `wp_post_tags` ← normalised `post_tag` names.

**Draft and private pages** get the permalink they *would* have once published, rather than the `?page_id=` link `get_permalink()` returns for them. The exception is a page with no slug yet, which keeps `?page_id=` because "as published" would resolve to its parent and be wrong.

**`wp_post_sync_status` is only ever set to `Synced`, never to `Unsynced`.** The original reason (pattern rows squatting in the pages database) is gone now that the merge is deliberate, but there is still no WordPress *fact* that means "Unsynced" — it is Notion bookkeeping, and the sync should not invent it. Rows the sync has never reached are found by filtering **`wp_post_sync_status` is empty** in Notion.

Do not confuse it with `wp_synced_pattern`, which is a WordPress fact about patterns and is unrelated despite the similar name.

### `--adopt`

For a first run only. Several pages had hand-written Notion rows carrying **no `ID`** — without `--adopt`, sync would create a second row alongside each and strand the notes.

It claims an ID-less row on an exact match, tried in order: WP slug against the row's `wp_post_name`, then title against title, then **WP slug against the slugified row title**. That third key exists because the pattern-workshop pages are titled `[sections]`, `[tables]`, `[cards & queries]`, `[demos]`, `[color system]` in WordPress but named "Sections", "Tables", "Cards", "Website Manual", "Development" in Notion — exact title matching alone caught only 3 of 9. Matching is case- and whitespace-insensitive; anything ambiguous is reported and skipped, never guessed. A claimed row is consumed so two pages can't take the same one.

## Patterns

`wp_post_title` ← `post_title`, `wp_post_id` ← post ID, `wp_post_name` ← slug, `wp_synced_pattern` ← synced-pattern flag, `wp_pattern_category` ← taxonomy term names.

`wp_pattern_category` mirrors the term names verbatim, **`x_Archived` included**: WordPress wins, so a pattern archived in WordPress loses whatever category Notion had for it.

The first run did exactly that to 31 rows, which had held semantic categories and now read `x_Archived`. What they held beforehand — id, categories and title for all 156 pattern rows — is recorded in [`notes/notion-pattern-categories-pre-sync-2026-09-05.md`](../../../.build/notes/notion-pattern-categories-pre-sync-2026-09-05.md). There is no way to recover it from WordPress, so take a fresh snapshot before ever changing this mapping again.

**`wp_synced_pattern` is a WordPress fact, not Notion bookkeeping.** It records whether the pattern is a *synced* or an *unsynced* pattern, so the sync derives and writes it like any other field:

```php
$synced = 'unsynced' !== get_post_meta($id, 'wp_pattern_sync_status', true);
```

Unsynced patterns carry postmeta `wp_pattern_sync_status = 'unsynced'`; synced ones carry no such meta. This install stores it as **postmeta** — there is no `wp_pattern_sync_status` taxonomy. If you have been using that checkbox for anything else, the sync will overwrite it with WordPress's answer.

**No `wp_post_url` is written**, and none should be: a `wp_block` has no public permalink. **No `--adopt`** either — every pattern row already carries an ID, so there is nothing ID-less to claim.

## Templates and parts

Both run the same file-backed engine (`CT_Notion_Files_Sync`), which does **not** extend `CT_Notion_Post_Sync`: these are theme *files*, so there is no post ID to key on and rows are matched by `wp_post_title`, which holds the filename (e.g. `single-event.html`).

Written: `wp_post_title` ← filename, `wp_post_name` ← filename minus `.html`, `wp_post_type` ← `template` / `part`, and `wp_post_id` ← **the override post, when one exists**.

That last one is the point. Customising a template in the site editor creates a `wp_template` / `wp_template_part` post that silently shadows the file at render time — the long-standing "check the DB before editing `templates/*.html`" trap. Where such a post exists its ID is written to `wp_post_id`, and `status` lists it under *shadowed by a DB row*, so the override is visible in Notion instead of being a surprise. The lookup is filtered by the `wp_theme` term, since the same slug can be customised for more than one theme in one install.

Scope is the **child theme's `templates/` and `parts/` only**. `chance-ollie` is a child of `ollie` and the parent ships templates of its own; pulling those in would flood the database.

Rows matching no file are counted and reported, never modified or deleted. Duplicate names are reported, not merged. A row of *another* type is only ever claimed when it holds no ID **and** names one of our files — the mis-typed-row repair, and nothing wider, so a template row can never be swallowed by the parts sync.

## Screenshots

`wp notion screenshots status|sync|verify` fills the `desktop`/`tablet`/`mobile` file properties from `theatrum-design` audit captures. Full doc: [`NOTION_SCREENSHOT_SYNC.md`](../../../.build/NOTION_SCREENSHOT_SYNC.md).

It reads the `manifest.json` and PNGs written by `theatrum-design`'s `audit/` tooling and knows nothing else about how they were produced — that tooling has no Notion code, and this one has no capture code. It never creates or retypes a Notion row, only attaches files to rows the other commands here already matched, so it is safe to run against a database this tool hasn't finished syncing yet (unmatched entries are just reported).

## Pattern nesting

`wp notion nesting status|sync` (`inc/cli-nesting.php`) fills the **`wp_includes_pattern`** relation — which pages, templates, parts and patterns embed which synced patterns. It answers "what breaks if I change this pattern?" in Notion, the same question `.audit/patterns/<run>/PATTERN_NESTING.md` answers in a file.

```bash
wp notion nesting status                    # read-only, full drift report
wp notion nesting sync --dry-run            # preview
wp notion nesting sync                      # write
wp notion nesting sync --post-type=page     # narrow the sources scanned
```

**`wp_includes_pattern` and `wp_included_in` are one property, not two.** Notion has them configured as a `dual_property` synced pair, so writing one side fills the other automatically. This command writes `wp_includes_pattern` and **must never write `wp_included_in`** — that would be two writers fighting over the same edge. Of the 275 rows, 119 hold an outgoing relation and 62 gained an incoming one without the sync ever touching that property.

**Each row lists only what its own markup embeds, never the whole nested tree.** The nesting is still fully traversable — you follow the chain — and `wp_included_in` keeps the honest meaning "what *directly* embeds me". Flattening the transitive closure would collapse "embeds" and "reaches" into one property and put a low-level pattern on dozens of unrelated rows.

**The graph comes from theatrum-design's `audit/` folder, live.** It calls `ct_np_build()` rather than parsing the generated markdown; the computation is database-only and takes seconds, so recomputing is simpler than reading a snapshot and can never be stale. (`screenshots` reads `manifest.json` because PNGs are a node artifact on disk — there is no equivalent here.) If Theatrum Design is inactive or has no `audit/` folder, the command says so and stops.

**It never creates a row**, exactly like `screenshots` — it only relates rows the other commands already matched. That has a consequence worth knowing: `wp_post_type` is a whitelist of `page`/`pattern`/`template`/`part`, so the 16 CPT posts that embed patterns directly (8 productions, 7 events, 1 post) have nowhere to be recorded. They are reported on every run, not invented, which also means a pattern used only by a production reads as less-used in `wp_included_in` than it truly is.

Everything else it cannot place is reported rather than guessed:

| Case                                               | Handling                                                                                       |
| --------------------------------------------------- | ------------------------------------------------------------------------------------------------ |
| Source is a production, event or post              | No row type exists for it — counted and listed                                                 |
| Source has no Notion row                           | Listed; the relation is left alone                                                             |
| Target pattern has no row (e.g. trashed `105236`)  | Edge dropped and reported — `patterns sync` excludes trash, so no row can exist                |
| Several rows share a `wp_post_id`                  | All copies are written, as sources and as targets, and the duplicate is reported for merging   |
| `Status = Ignore`                                  | Skipped as a source **and** excluded as a target                                               |

That last row is stricter than it first looks, and deliberately so. Because the twin is synced, relating *to* an ignored row would still rewrite its `wp_included_in` — so an ignored row is dropped from both ends and every edge lost that way is listed.

**`wp notion nesting` is not part of `wp notion all`.** Like `screenshots`, it depends on rows the other four commands create, so it belongs after them rather than inside them.

A second run must report `0 differ`. If it does not, the diff is not converging — see the relation-truncation note in [`## Gotchas`](#gotchas).

## Pull terms from Notion

`wp notion pull-terms status|sync` (`inc/cli-pull-terms.php`) is the one command in this plugin that writes to WordPress. It pulls exactly two properties the other way — `wp_post_tags` → `post_tag` (pages) and `wp_pattern_category` → `wp_pattern_category` (patterns) — and nothing else, ever. No title, no sync status, no other `wp_`-prefixed field.

```bash
wp notion pull-terms status                     # read-only, both targets
wp notion pull-terms sync --dry-run             # preview
wp notion pull-terms sync --target=page --yes   # write, skip the confirmation prompt
```

**Matching is an exact string match** — a Notion option name against a WP term name, nothing else. `wp_pattern_category` already mirrors 1:1 in the forward direction, so this is just the same lookup run backwards. `wp_post_tags`' forward mapping is lossy (`cli-pages.php`'s `tags()` explodes bracket groups and strips a trailing `" pg"`, so `[form pg]`, `[form]` and bare `form` all collapse to the same Notion option), which makes it unreversible from the option name alone — so this command doesn't try. **WP `post_tag` term names are kept an exact match for their Notion option by hand**; this command is not a general reconciler and will never guess a bracket format back into existence.

A Notion option with no matching WP term of the right taxonomy is **skipped and reported**, never created — `UNMAPPED <id> "<option>" - no matching <taxonomy> term`. The skip is per-option: a row with three tags where one has no match still gets the other two applied, rather than holding back the whole row. If every option on a row is unmapped, the row's term set is cleared (Notion said "no tags that exist," so WordPress ends up with none) — logged with an explicit note so a full clear never reads like an ordinary write.

`sync` stops and asks (`This writes post_tag / wp_pattern_category terms into WordPress from Notion. Continue? [y/N]`) before touching anything, unless `--dry-run` (never asks, never writes) or `--yes` (answers in advance). A non-interactive run with neither flag reads EOF from stdin and declines — same non-destructive-by-default posture as the forward sync's row-creation prompt.

Same duplicate/ignore handling as everywhere else here: a WP post ID claimed by more than one Notion row is reported and skipped (a human merges the duplicate in Notion first), and `Status = Ignore` skips the row entirely.

**Known limitation, not a bug**: if Notion's stored options are themselves stale relative to a WordPress-side term rename or consolidation, this command will faithfully reproduce that staleness — exact-match is deliberately naive about which side is "more correct." Keep Notion's tag options in sync with WordPress's actual term names by hand; `status`/`dry-run` surface the diff before anything is written; design reasoning in [`notion-pull-terms-plan.md`](../../../.build/notes/notion-pull-terms-plan.md).

**`pages sync` and `patterns sync` still write these same two properties forward** — dropping them from those commands' field maps was considered and rejected, so both directions remain live. Each prints a one-time `WP_CLI::warning()` before writing anything (`CT_Notion_Post_Sync::sync_reminder()`, overridden per command; the base class default is silent) naming `wp notion pull-terms sync` as the thing to run first if Notion's side was hand-edited since the last pull. `templates`/`parts` don't touch either property and print nothing. This also surfaces under `wp notion all sync`, since it calls each command's `sync()` directly.

## Files

```
wp-content/mu-plugins/theatrum-notion-loader.php   3-line require shim (mu-plugins don't recurse)
wp-content/mu-plugins/theatrum-notion/
  theatrum-notion.php     bootstrap; fields.php then sync-base.php load before the commands
  inc/client.php          REST client, retry/throttle, property encoders + readers
  inc/files.php           file-upload support (reserve, send bytes, encode/read the files kind)
  inc/fields.php          CT_Notion_Field_Map — declarative property map, shared by every engine
  inc/sync-base.php       CT_Notion_Post_Sync — post-ID-keyed engine (pages, patterns)
  inc/cli-pages.php       CT_Notion_Pages_Command
  inc/cli-patterns.php    CT_Notion_Patterns_Command
  inc/cli-templates.php   CT_Notion_Files_Sync + Templates/Parts commands (filename-keyed)
  inc/cli-screenshots.php CT_Notion_Screenshots_Command — fills desktop/tablet/mobile
  inc/cli-all.php         CT_Notion_All_Command — runs the four wp_posts commands in order
  inc/cli-pull-terms.php  CT_Notion_Pull_Terms_Command — the one command that writes to WordPress
  inc/cli-nesting.php     CT_Notion_Nesting_Command — fills the wp_includes_pattern relation
  README.md
```

Each command declares `field_map()` — Notion property ⇒ `{kind, key}` — and `type_value()`; `fields.php` handles encoding, reading back and diffing once for all of them. That is why it is a trait rather than a base-class method: the filename-keyed engine needs the same machinery without inheriting the post-ID one. Adding a property is a one-line map entry plus the value in `desired_values()`.

Pages additionally overrides `supports_adopt()` and `sync_context()`.

No Composer dependency — core `wp_remote_request()` only. There is no other outbound HTTP anywhere in this project, so this establishes the convention.

Note these files are **not** covered by any `phpcs.xml.dist` and are not scanned by `.build/sh/audit.sh`, which only walks the five submodules.

## Gotchas

- **404 on every request** → the integration wasn't added to that database's Connections.
- **`Error: NOTION_TOKEN is not set in .env.`** → the `.env` line didn't parse. Check for quotes or a space around `=`.
- **A sync that wants to rewrite every row** → a property was renamed in Notion. They're the `CT_NOTION_PROP_*` constants at the top of `inc/client.php`. Renaming a property in the Notion UI breaks the match **silently**, because a missing property reads as empty and looks like drift. This is exactly what the pages/patterns/templates merge did, and it is worth re-reading before blaming the data.
- **An unexpected new select option** → something sent Notion a name it had not seen. Notion creates options on write; it never rejects them. Wanted for `wp_post_tags`, never wanted for `wp_post_type`, which is why that one is whitelisted.
- **A junk WordPress title propagates.** WordPress wins unconditionally, with no sanity check: four patterns (114900–114903) titled literally `XXX` in WordPress overwrote Spring/Summer/Fall/Winter Classes in Notion on the first run. Fix the title in WordPress and re-sync — never the other way round, because the next sync would just undo it.
- **A relation sync that never reports `0 differ`** → Notion caps a relation at 25 entries in a query response and sets `has_more`; the rest only comes from `GET /pages/{id}/properties/{prop_id}`. `ct_notion_read_relation()` pages past that cap, and without it a row holding more than 25 would read as 25, never match its true set, and be rewritten on every run. No row is near that today — the deepest holds 7 — so the fallback is a guard, not a hot path.
- **`wp_included_in` looks wrong** → it is not written by anything here. Notion maintains it as the synced twin of `wp_includes_pattern`, so fix the outgoing side and the incoming one follows.
- **Notion rows are shared.** The URLs written are `chancetheater.local` and resolve only on this machine; anyone else opening those rows gets dead links.
- Filling `wp_post_url` for patterns (the `?ctpattern=<id>` preview) or templates (a site-editor deep link) was considered and **declined**: those links are local-only, and keeping the column meaning "public permalink" is what makes it a usable filter.
