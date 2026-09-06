<?php

/**
 * Shared engine for the Notion syncs that key on a WordPress post ID (pages, patterns).
 *
 * One-way: WordPress is authoritative. Nothing is ever written back to WordPress, and no
 * Notion row is ever deleted or trashed. Only rows whose ID resolves to a live post of the
 * subclass's post type are touched; everything else is counted and reported.
 *
 * Pages, patterns, templates and parts now share one database, told apart by wp_post_type.
 * WordPress post IDs are unique across post types, so keying on the ID alone is still safe
 * - what the merge changes is the reporting, which is scoped to rows declaring this
 * command's type so a pages run stops calling every pattern row an orphan.
 *
 * Templates and parts do NOT extend this - they are theme files keyed by filename, with a
 * post ID only where a DB customisation shadows the file (see cli-templates.php).
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

abstract class CT_Notion_Post_Sync
{
  use CT_Notion_Field_Map;

  /** Postmeta cache of the Notion row's UUID, so --id=<id> can skip the full query. */
  const META_KEY = '_ct_notion_page_id';

  /** WordPress post type this sync mirrors. */
  abstract protected function post_type();

  /** Singular and plural nouns used in the command's output. */
  abstract protected function noun();
  abstract protected function nouns();

  /** @return array The values WordPress says the Notion row should hold. */
  abstract protected function desired_values($post, $context);

  /** Properties this sync writes on top of the common ones. */
  abstract protected function extra_field_map();

  protected function field_map() {
    return array_merge($this->common_field_map(), $this->extra_field_map());
  }

  /** Per-run values every desired_values() call needs. Pages overrides this for url_base. */
  protected function sync_context() {
    return [];
  }

  /** Whether this sync offers --adopt. Only pages does. */
  protected function supports_adopt() {
    return false;
  }

  /**
   * One-line heads-up printed before this sync writes anything. Empty = none.
   *
   * Pages and patterns write a property (wp_post_tags, wp_pattern_category) that
   * `wp notion pull-terms` also writes, the other direction - this sync would silently
   * overwrite a Notion-side tag/category edit that pull-terms hasn't pulled in yet.
   */
  protected function sync_reminder() {
    return '';
  }

  protected function database_id() {
    $db_id = ct_notion_database_id();
    if (is_wp_error($db_id)) {
      WP_CLI::error($db_id->get_error_message());
    }

    return $db_id;
  }

  /** Subclass values plus wp_post_type and wp_post_sync_status, which the base owns. */
  protected function desired($post, $context) {
    return $this->desired_common($this->desired_values($post, $context));
  }

  /** Read-only drift report. Writes nothing. */
  protected function run_status($assoc_args) {
    $index      = $this->build_index();
    $posts      = $index['posts'];
    $rows_by_id = $index['rows_by_id'];

    $missing          = [];
    $matched_posts    = 0;
    $matched_rows     = 0;
    $retyped          = [];
    $duplicate_groups = [];
    $ignored          = [];

    foreach ($posts as $id => $post) {
      if (empty($rows_by_id[$id])) {
        $missing[] = [
          'ID'    => $id,
          'slug'  => $post->post_name,
          'title' => $post->post_title,
        ];
        continue;
      }

      $active_rows = [];

      foreach ($rows_by_id[$id] as $row) {
        if ($this->is_ignored($row)) {
          $ignored[] = [
            'ID'    => $id,
            'title' => $this->trim_col($post->post_title),
            'url'   => $row['url'],
          ];
          continue;
        }

        $active_rows[] = $row;
      }

      if ( ! $active_rows) {
        continue;
      }

      $matched_posts++;
      $matched_rows += count($active_rows);

      foreach ($active_rows as $row) {
        $declared = $this->row_type($row);

        if ($declared !== $this->type_value()) {
          $retyped[] = [
            'ID'       => $id,
            'title'    => $this->trim_col($post->post_title),
            'declared' => '' === $declared ? '(empty)' : $declared,
            'url'      => $row['url'],
          ];
        }
      }

      if (count($active_rows) > 1) {
        $duplicate_groups[] = [
          'ID'    => $id,
          'rows'  => count($active_rows),
          'title' => $post->post_title,
          'urls'  => implode(' ', wp_list_pluck($active_rows, 'url')),
        ];
      }
    }

    // Scoped to rows claiming to be this type - a pattern row is not a missing page.
    $orphans = [];

    foreach ($index['all_rows'] as $row) {
      $row_id = $this->row_wp_id($row);

      if (null === $row_id || isset($posts[$row_id]) || $this->row_type($row) !== $this->type_value()) {
        continue;
      }

      if ($this->is_ignored($row)) {
        $ignored[] = [
          'ID'    => $row_id,
          'title' => ct_notion_read_plain($this->prop($row, CT_NOTION_PROP_TITLE)),
          'url'   => $row['url'],
        ];
        continue;
      }

      $orphans[] = [
        'ID'    => $row_id,
        'title' => ct_notion_read_plain($this->prop($row, CT_NOTION_PROP_TITLE)),
        'url'   => $row['url'],
      ];
    }

    WP_CLI::log('');
    WP_CLI::log(sprintf('WordPress %-14s %d', $this->nouns(), count($posts)));
    WP_CLI::log(sprintf('Notion rows (all types)  %d', count($index['all_rows'])));
    WP_CLI::log(sprintf('  declaring %-14s %d', $this->type_value(), count($index['rows_mine'])));
    WP_CLI::log(sprintf('  matching a live %-8s %d rows covering %d %s', $this->noun(), $matched_rows, $matched_posts, $this->nouns()));
    WP_CLI::log(sprintf('  duplicate ID groups    %d (%d extra rows)', count($duplicate_groups), $matched_rows - $matched_posts));
    WP_CLI::log(sprintf('  wrong wp_post_type     %d (sync corrects these)', count($retyped)));
    WP_CLI::log(sprintf('  matching nothing in WP %d', count($orphans)));
    WP_CLI::log(sprintf('  Status=Ignore          %d (sync leaves these alone)', count($ignored)));
    WP_CLI::log(sprintf('  with no ID at all      %d', count($index['rows_no_id'])));
    WP_CLI::log(sprintf('%s with no Notion row: %d', ucfirst($this->nouns()), count($missing)));
    WP_CLI::log('');

    if ($missing) {
      WP_CLI::log(sprintf('Live %s missing from Notion:', $this->nouns()));
      WP_CLI\Utils\format_items('table', $missing, ['ID', 'slug', 'title']);
      WP_CLI::log('');
    }

    if ($retyped) {
      WP_CLI::log(sprintf('Rows whose ID is a live %s but whose wp_post_type says otherwise:', $this->noun()));
      WP_CLI\Utils\format_items('table', $retyped, ['ID', 'title', 'declared', 'url']);
      WP_CLI::log('');
    }

    if ($duplicate_groups) {
      WP_CLI::log('Duplicate rows (same WP ID on more than one Notion row):');
      WP_CLI\Utils\format_items('table', $duplicate_groups, ['ID', 'rows', 'title', 'urls']);
      WP_CLI::log('');
    }

    if ($orphans) {
      $limit = isset($assoc_args['orphan-limit']) ? (int) $assoc_args['orphan-limit'] : 25;
      WP_CLI::log(sprintf('Notion rows whose ID matches no live %s (never touched by sync):', $this->noun()));
      WP_CLI\Utils\format_items('table', array_slice($orphans, 0, $limit), ['ID', 'title', 'url']);
      if (count($orphans) > $limit) {
        WP_CLI::log(sprintf('  ... and %d more. Raise --orphan-limit to see them all.', count($orphans) - $limit));
      }
      WP_CLI::log('');
    }

    if ($ignored) {
      WP_CLI::log('Rows with Status=Ignore (sync leaves these alone):');
      WP_CLI\Utils\format_items('table', $ignored, ['ID', 'title', 'url']);
      WP_CLI::log('');
    }

    WP_CLI::success(sprintf(
      '%d/%d %s present in Notion. %d orphan row(s), %d duplicate group(s), %d mistyped, %d ignored (Status=Ignore).',
      $matched_posts,
      count($posts),
      $this->nouns(),
      count($orphans),
      count($duplicate_groups),
      count($retyped),
      count($ignored)
    ));
  }

  /** Push the mapped properties into Notion. */
  protected function run_sync($assoc_args) {
    $reminder = $this->sync_reminder();
    if ($reminder) {
      WP_CLI::warning($reminder);
    }

    $dry_run = ! empty($assoc_args['dry-run']);
    $adopt   = $this->supports_adopt() && ! empty($assoc_args['adopt']);
    $context = $this->sync_context();
    $db_id   = $this->database_id();

    $only_id = isset($assoc_args['id']) ? (int) $assoc_args['id'] : 0;
    $index   = $this->build_index($only_id);
    $posts   = $index['posts'];

    if ($only_id && empty($posts)) {
      WP_CLI::error(sprintf('No %s found with ID %d.', $this->noun(), $only_id));
    }

    $rows_by_id = $index['rows_by_id'];
    $adoptable  = $adopt ? $this->adoption_map($index['rows_no_id']) : [];

    $written    = 0;
    $skipped    = 0;
    $adopted    = 0;
    $failed     = 0;
    $duplicates = 0;
    $ignored    = 0;
    $pending    = [];

    foreach ($posts as $id => $post) {
      $desired = $this->desired($post, $context);
      $rows    = isset($rows_by_id[$id]) ? $rows_by_id[$id] : [];

      // No row yet: try to adopt a hand-written one before creating a duplicate.
      if ( ! $rows && $adopt) {
        $claimed = $this->claim_row($adoptable, $post);

        if ('ambiguous' === $claimed) {
          WP_CLI::warning(sprintf('%-6s %-7d %s - more than one ID-less row matches; resolve by hand.', 'ADOPT', $id, $post->post_title));
          $failed++;
          continue;
        }

        if (is_array($claimed)) {
          WP_CLI::log(sprintf('%-6s %-7d %-45s <- %s', $dry_run ? 'WOULD' : 'ADOPT', $id, $this->trim_col($post->post_title), $claimed['url']));

          if ( ! $dry_run) {
            $result = ct_notion_update_page($claimed['id'], $this->encode_all($desired));
            if (is_wp_error($result)) {
              WP_CLI::warning(sprintf('%-6s %-7d %s', 'FAIL', $id, $result->get_error_message()));
              $failed++;
              continue;
            }
            update_post_meta($post->ID, self::META_KEY, $claimed['id']);
          }

          $adopted++;
          continue;
        }
      }

      // Held back and confirmed at the end, so creation is never a silent side effect.
      if ( ! $rows) {
        WP_CLI::log(sprintf('%-6s %-7d %s - no Notion row.', 'MISS', $id, $this->trim_col($post->post_title)));
        $pending[$id] = ['post' => $post, 'desired' => $desired];
        continue;
      }

      if (count($rows) > 1) {
        $duplicates++;
      }

      // Update every row carrying this ID so all copies stay correct. Merging them is a
      // human decision in Notion.
      foreach ($rows as $row) {
        if ($this->is_ignored($row)) {
          WP_CLI::log(sprintf('%-6s %-7d %s - Status is Ignore.', 'IGNORE', $id, $this->trim_col($post->post_title)));
          $ignored++;
          continue;
        }

        $changes = $this->changed_props($row, $desired);

        if ( ! $changes) {
          WP_CLI::log(sprintf('%-6s %-7d %s', 'SKIP', $id, $this->trim_col($post->post_title)));
          $skipped++;
          continue;
        }

        WP_CLI::log(sprintf(
          '%-6s %-7d %-45s [%s]',
          $dry_run ? 'WOULD' : 'WRITE',
          $id,
          $this->trim_col($post->post_title),
          implode(', ', array_keys($changes))
        ));

        if ( ! $dry_run) {
          $result = ct_notion_update_page($row['id'], $changes);
          if (is_wp_error($result)) {
            WP_CLI::warning(sprintf('%-6s %-7d %s', 'FAIL', $id, $result->get_error_message()));
            $failed++;
            continue;
          }
          update_post_meta($post->ID, self::META_KEY, $row['id']);
        }

        $written++;
      }
    }

    $created  = $this->create_missing($pending, $db_id, $assoc_args, $dry_run, $failed);
    $declined = count($pending) - $created;

    $summary = sprintf(
      '%d written, %d created, %d adopted, %d unchanged, %d ignored (Status=Ignore), %d failed. %d %s sit on duplicate rows.',
      $written,
      $created,
      $adopted,
      $skipped,
      $ignored,
      $failed,
      $duplicates,
      $this->nouns()
    );

    if ($declined > 0 && ! $dry_run) {
      $summary .= sprintf(' %d not created - re-run with --create.', $declined);
    }

    if ($failed) {
      WP_CLI::warning($summary);
      WP_CLI::halt(1);
    }

    WP_CLI::success($dry_run ? 'Dry run: ' . $summary : $summary);
  }

  /**
   * Create the rows held back during the run.
   *
   * Creation is never the default. Adding rows to a shared Notion database is the one
   * irreversible-ish thing this tool does, and a stale or half-imported WordPress install
   * would otherwise quietly fill it with junk. So the run lists what is missing and stops
   * to ask; --create (or --yes) answers in advance.
   *
   * @param  array $pending  id => ['post' => WP_Post, 'desired' => array]
   * @param  int   $failed   Incremented by reference on a per-row API failure.
   * @return int   Rows actually created.
   */
  protected function create_missing($pending, $db_id, $assoc_args, $dry_run, &$failed) {
    if ( ! $pending) {
      return 0;
    }

    WP_CLI::log('');
    WP_CLI::log(sprintf('%d %s have no Notion row:', count($pending), $this->nouns()));
    foreach ($pending as $id => $item) {
      WP_CLI::log(sprintf('  %-7d %s', $id, $this->trim_col($item['post']->post_title)));
    }
    WP_CLI::log('');

    if ($dry_run) {
      WP_CLI::log(sprintf('WOULD  create %d row(s) (dry run - nothing asked, nothing written).', count($pending)));
      return count($pending);
    }

    if ( ! $this->confirm_create(count($pending), $assoc_args)) {
      WP_CLI::log(sprintf('Skipped: %d row(s) not created.', count($pending)));
      return 0;
    }

    $created = 0;

    foreach ($pending as $id => $item) {
      WP_CLI::log(sprintf('%-6s %-7d %s', 'CREATE', $id, $this->trim_col($item['post']->post_title)));

      $result = ct_notion_create_page($db_id, $this->encode_all($item['desired']));
      if (is_wp_error($result)) {
        WP_CLI::warning(sprintf('%-6s %-7d %s', 'FAIL', $id, $result->get_error_message()));
        $failed++;
        continue;
      }

      update_post_meta($item['post']->ID, self::META_KEY, $result['id']);
      $created++;
    }

    return $created;
  }

  /**
   * --create or --yes answers in advance; otherwise ask. A non-interactive run (no TTY)
   * reads EOF and declines, so creation never happens unattended by accident.
   */
  protected function confirm_create($count, $assoc_args) {
    if ( ! empty($assoc_args['create']) || ! empty($assoc_args['yes'])) {
      return true;
    }

    fwrite(STDOUT, sprintf('Create %d new row(s) in Notion? [y/N] ', $count));
    $answer = strtolower(trim((string) fgets(STDIN)));

    return 'y' === $answer || 'yes' === $answer;
  }

  /**
   * Every live post plus every Notion row, fetched once and keyed for lookup.
   *
   * rows_by_id spans the whole database rather than this command's type: a row whose ID is
   * a live post of this type belongs to this sync whatever its wp_post_type currently says,
   * and the run corrects that property rather than skipping the row. Only the ID-less and
   * reporting buckets are type-scoped.
   *
   * @param  int $only_id Restrict the post set to this ID, 0 for all.
   * @return array{posts:WP_Post[],all_rows:array[],rows_by_id:array,rows_no_id:array[],rows_mine:array[]}
   */
  protected function build_index($only_id = 0) {
    $posts = [];

    foreach ($this->wp_posts($only_id) as $post) {
      $posts[(int) $post->ID] = $post;
    }

    $rows = ct_notion_query_all_rows($this->database_id());
    if (is_wp_error($rows)) {
      WP_CLI::error($rows->get_error_message());
    }

    $rows_by_id = [];
    $rows_no_id = [];
    $rows_mine  = [];

    foreach ($rows as $row) {
      $row_id = $this->row_wp_id($row);
      $type   = $this->row_type($row);

      if ($type === $this->type_value()) {
        $rows_mine[] = $row;
      }

      if (null === $row_id) {
        // Only this type's rows, or untyped ones, are adoptable - a template row must not
        // be claimed by a page.
        if ($type === $this->type_value() || '' === $type) {
          $rows_no_id[] = $row;
        }
        continue;
      }

      $rows_by_id[$row_id][] = $row;
    }

    return [
      'posts'      => $posts,
      'all_rows'   => $rows,
      'rows_by_id' => $rows_by_id,
      'rows_no_id' => $rows_no_id,
      'rows_mine'  => $rows_mine,
    ];
  }

  /**
   * Every post except auto-drafts, trash and revisions - so drafts, private posts and
   * custom statuses are all included.
   *
   * @return WP_Post[]
   */
  protected function wp_posts($only_id = 0) {
    $statuses = array_diff(array_keys(get_post_stati()), ['auto-draft', 'trash', 'inherit']);

    $query = [
      'post_type'        => $this->post_type(),
      'post_status'      => array_values($statuses),
      'numberposts'      => -1,
      'orderby'          => 'ID',
      'order'            => 'ASC',
      'suppress_filters' => false,
    ];

    if ($only_id) {
      $query['include'] = [$only_id];
    }

    return get_posts($query);
  }

  /** The WP post ID a Notion row claims, or null. */
  protected function row_wp_id($row) {
    $number = ct_notion_read_number($this->prop($row, CT_NOTION_PROP_ID));
    return null === $number ? null : (int) $number;
  }

  /** The wp_post_type a Notion row declares, or '' when unset. */
  protected function row_type($row) {
    return ct_notion_read_select($this->prop($row, CT_NOTION_PROP_TYPE));
  }

  /** The three keys an ID-less row is indexed under, in the order a post tries them. */
  protected function adoption_keys() {
    return ['slug', 'title', 'titleslug'];
  }

  /**
   * Index the ID-less rows so an unmatched post can claim one. Three keys, because the
   * hand-written rows and the posts they describe rarely agree exactly: a page titled
   * "[sections]" with slug `sections` has to find the Notion row named "Sections".
   *
   * @return array<string,array>
   */
  protected function adoption_map($rows_no_id) {
    $map = array_fill_keys($this->adoption_keys(), []);

    foreach ($rows_no_id as $row) {
      // A row already declaring another type is not ours to claim - an ID-less template
      // row must not be adopted by a page whose slug happens to match.
      $declared = $this->row_type($row);
      if ('' !== $declared && $declared !== $this->type_value()) {
        continue;
      }

      $notion_title = ct_notion_read_plain($this->prop($row, CT_NOTION_PROP_TITLE));

      $keys = [
        'slug'      => $this->normalise(ct_notion_read_plain($this->prop($row, CT_NOTION_PROP_SLUG))),
        'title'     => $this->normalise($notion_title),
        'titleslug' => sanitize_title($notion_title),
      ];

      foreach ($keys as $key => $needle) {
        if ('' !== $needle) {
          $map[$key][$needle][] = $row;
        }
      }
    }

    return $map;
  }

  /**
   * Slug against the row's post_name, then title against title, then slug against the
   * slugified row title. Consumes the row so two posts can't claim the same one.
   *
   * @return array|string|null The row, 'ambiguous', or null for no match.
   */
  protected function claim_row(&$map, $post) {
    $attempts = [
      'slug'      => $this->normalise($post->post_name),
      'title'     => $this->normalise($post->post_title),
      'titleslug' => $post->post_name,
    ];

    foreach ($attempts as $key => $needle) {
      if ('' === $needle || empty($map[$key][$needle])) {
        continue;
      }

      if (count($map[$key][$needle]) > 1) {
        return 'ambiguous';
      }

      $row = $map[$key][$needle][0];
      $this->forget_row($map, $row['id']);

      return $row;
    }

    return null;
  }

  /** Drop a claimed row from every index. */
  protected function forget_row(&$map, $row_id) {
    foreach ($this->adoption_keys() as $key) {
      foreach ($map[$key] as $needle => $rows) {
        $kept = [];
        foreach ($rows as $row) {
          if ($row['id'] !== $row_id) {
            $kept[] = $row;
          }
        }

        if ($kept) {
          $map[$key][$needle] = $kept;
        } else {
          unset($map[$key][$needle]);
        }
      }
    }
  }
}
