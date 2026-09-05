<?php

/**
 * Shared engine for the Notion syncs that key on a WordPress post ID (pages, patterns).
 *
 * One-way: WordPress is authoritative. Nothing is ever written back to WordPress, and no
 * Notion row is ever deleted or trashed. Only rows whose ID resolves to a live post of the
 * subclass's post type are touched; everything else is counted and reported.
 *
 * Subclasses supply the post type, the database, and the property map. Templates do NOT
 * extend this - they are theme files with no post ID (see cli-templates.php).
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

abstract class CT_Notion_Post_Sync
{
  /** Postmeta cache of the Notion row's UUID, so --id=<id> can skip the full query. */
  const META_KEY = '_ct_notion_page_id';

  /** WordPress post type this sync mirrors. */
  abstract protected function post_type();

  /** ct_notion_config() key holding the target database id. */
  abstract protected function db_key();

  /** Singular and plural nouns used in the command's output. */
  abstract protected function noun();
  abstract protected function nouns();

  /** @return array The values WordPress says the Notion row should hold. */
  abstract protected function desired_values($post, $context);

  /** @return array Full Notion property payload, for a create. */
  abstract protected function encode_all($desired);

  /** @return array Only the properties that actually differ, so a re-run writes nothing. */
  abstract protected function changed_props($row, $desired);

  /** Per-run values every desired_values() call needs. Pages overrides this for url_base. */
  protected function sync_context() {
    return [];
  }

  /** Whether this sync offers --adopt. Only pages does. */
  protected function supports_adopt() {
    return false;
  }

  protected function database_id() {
    $db_id = ct_notion_database_id($this->db_key());
    if (is_wp_error($db_id)) {
      WP_CLI::error($db_id->get_error_message());
    }

    return $db_id;
  }

  /** Read-only drift report. Writes nothing. */
  protected function run_status($assoc_args) {
    $index      = $this->build_index();
    $posts      = $index['posts'];
    $rows_by_id = $index['rows_by_id'];

    $missing          = [];
    $matched_posts    = 0;
    $duplicate_groups = [];

    foreach ($posts as $id => $post) {
      if (empty($rows_by_id[$id])) {
        $missing[] = [
          'ID'    => $id,
          'slug'  => $post->post_name,
          'title' => $post->post_title,
        ];
        continue;
      }

      $matched_posts++;

      if (count($rows_by_id[$id]) > 1) {
        $duplicate_groups[] = [
          'ID'    => $id,
          'rows'  => count($rows_by_id[$id]),
          'title' => $post->post_title,
          'urls'  => implode(' ', wp_list_pluck($rows_by_id[$id], 'url')),
        ];
      }
    }

    $matched_rows = 0;
    $orphans      = [];

    foreach ($index['all_rows'] as $row) {
      $row_id = $this->row_wp_id($row);

      if (null === $row_id) {
        continue;
      }

      if (isset($posts[$row_id])) {
        $matched_rows++;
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
    WP_CLI::log(sprintf('Notion rows              %d', count($index['all_rows'])));
    WP_CLI::log(sprintf('  matching a live %-8s %d rows covering %d %s', $this->noun(), $matched_rows, $matched_posts, $this->nouns()));
    WP_CLI::log(sprintf('  duplicate ID groups    %d (%d extra rows)', count($duplicate_groups), $matched_rows - $matched_posts));
    WP_CLI::log(sprintf('  matching nothing in WP %d', count($orphans)));
    WP_CLI::log(sprintf('  with no ID at all      %d', count($index['rows_no_id'])));
    WP_CLI::log(sprintf('%s with no Notion row: %d', ucfirst($this->nouns()), count($missing)));
    WP_CLI::log('');

    if ($missing) {
      WP_CLI::log(sprintf('Live %s missing from Notion:', $this->nouns()));
      WP_CLI\Utils\format_items('table', $missing, ['ID', 'slug', 'title']);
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

    WP_CLI::success(sprintf(
      '%d/%d %s present in Notion. %d orphan row(s), %d duplicate group(s).',
      $matched_posts,
      count($posts),
      $this->nouns(),
      count($orphans),
      count($duplicate_groups)
    ));
  }

  /** Push the mapped properties into Notion. */
  protected function run_sync($assoc_args) {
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
    $pending    = [];

    foreach ($posts as $id => $post) {
      $desired = $this->desired_values($post, $context);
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
      '%d written, %d created, %d adopted, %d unchanged, %d failed. %d %s sit on duplicate rows.',
      $written,
      $created,
      $adopted,
      $skipped,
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
   * @param  int $only_id Restrict the post set to this ID, 0 for all.
   * @return array{posts:WP_Post[],all_rows:array[],rows_by_id:array,rows_no_id:array[]}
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

    foreach ($rows as $row) {
      $row_id = $this->row_wp_id($row);

      if (null === $row_id) {
        $rows_no_id[] = $row;
        continue;
      }

      $rows_by_id[$row_id][] = $row;
    }

    return [
      'posts'      => $posts,
      'all_rows'   => $rows,
      'rows_by_id' => $rows_by_id,
      'rows_no_id' => $rows_no_id,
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

  protected function prop($row, $name) {
    return isset($row['properties'][$name]) ? $row['properties'][$name] : [];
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

  /** Case- and whitespace-insensitive, so "Join  Our Lists" matches "Join Our Lists". */
  protected function normalise($text) {
    return trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $text)));
  }

  protected function trim_col($text) {
    return mb_strlen($text) > 45 ? mb_substr($text, 0, 42) . '...' : $text;
  }
}
