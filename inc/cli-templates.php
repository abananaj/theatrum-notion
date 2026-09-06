<?php

/**
 * `wp notion templates status|sync` and `wp notion parts status|sync`.
 *
 * Templates and parts are theme FILES, so there is no post ID to key on - rows are matched
 * by wp_post_title, which holds the filename. What they do have is an optional DB shadow:
 * customising one in the site editor creates a wp_template / wp_template_part post that
 * silently overrides the file. Where that exists its ID is written to wp_post_id, so the
 * override is visible in Notion rather than being a trap.
 *
 * Reads the child theme only. chance-ollie's parent (ollie) ships templates of its own;
 * pulling those in would flood the database, so they are out of scope.
 *
 * No wp_post_url: neither has a public permalink.
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

abstract class CT_Notion_Files_Sync
{
  use CT_Notion_Field_Map;

  /** Directory under the child theme holding the .html files. */
  abstract protected function directory();

  /** The WordPress post type a site-editor customisation of these files creates. */
  abstract protected function override_post_type();

  abstract protected function noun();
  abstract protected function nouns();

  /** Filename and slug only - the ID comes from the override lookup, and may be null. */
  protected function extra_field_map() {
    return [];
  }

  protected function field_map() {
    return array_merge($this->common_field_map(), $this->extra_field_map());
  }

  /** Read-only drift report. Writes nothing. */
  protected function run_status($assoc_args) {
    $index = $this->build_index();

    $missing    = [];
    $matched    = 0;
    $overridden = [];
    $ignored    = [];

    foreach ($index['files'] as $key => $file) {
      // A DB shadow is a fact about the file, not about whether Notion knows it yet.
      if ($file['id']) {
        $overridden[] = ['file' => $file['name'], 'ID' => $file['id']];
      }

      if (empty($index['rows_by_name'][$key])) {
        $missing[] = ['file' => $file['name'], 'slug' => $file['slug']];
        continue;
      }

      $active_rows = array_values(array_filter($index['rows_by_name'][$key], function ($row) use (&$ignored, $file) {
        if ($this->is_ignored($row)) {
          $ignored[] = ['name' => $file['name'], 'url' => $row['url']];
          return false;
        }
        return true;
      }));

      if ($active_rows) {
        $matched++;
      }
    }

    $extra      = [];
    $duplicates = [];

    foreach ($index['rows_by_name'] as $key => $rows) {
      $name = ct_notion_read_plain($this->prop($rows[0], CT_NOTION_PROP_TITLE));

      if (count($rows) > 1) {
        $duplicates[] = [
          'name' => $name,
          'rows' => count($rows),
          'urls' => implode(' ', wp_list_pluck($rows, 'url')),
        ];
      }

      if ( ! isset($index['files'][$key])) {
        foreach ($rows as $row) {
          if ($this->is_ignored($row)) {
            $ignored[] = ['name' => $name, 'url' => $row['url']];
            continue;
          }
          $extra[] = ['name' => $name, 'url' => $row['url']];
        }
      }
    }

    WP_CLI::log('');
    WP_CLI::log(sprintf('Theme %-18s %d  (%s)', $this->nouns(), count($index['files']), $this->directory()));
    WP_CLI::log(sprintf('  shadowed by a DB row   %d', count($overridden)));
    WP_CLI::log(sprintf('Notion rows (all types)  %d', count($index['all_rows'])));
    WP_CLI::log(sprintf('  declaring %-14s %d', $this->type_value(), count($index['rows_mine'])));
    WP_CLI::log(sprintf('  matching a file        %d', $matched));
    WP_CLI::log(sprintf('  matching no file       %d', count($extra)));
    WP_CLI::log(sprintf('  duplicate names        %d', count($duplicates)));
    WP_CLI::log(sprintf('  Status=Ignore          %d (sync leaves these alone)', count($ignored)));
    WP_CLI::log(sprintf('Files with no Notion row %d', count($missing)));
    WP_CLI::log('');

    if ($missing) {
      WP_CLI::log(sprintf('%s files missing from Notion:', ucfirst($this->noun())));
      WP_CLI\Utils\format_items('table', $missing, ['file', 'slug']);
      WP_CLI::log('');
    }

    if ($overridden) {
      WP_CLI::log('Files shadowed by a site-editor customisation (wp_post_id is that post):');
      WP_CLI\Utils\format_items('table', $overridden, ['file', 'ID']);
      WP_CLI::log('');
    }

    if ($duplicates) {
      WP_CLI::log('Duplicate rows (same name on more than one Notion row):');
      WP_CLI\Utils\format_items('table', $duplicates, ['name', 'rows', 'urls']);
      WP_CLI::log('');
    }

    if ($extra) {
      WP_CLI::log(sprintf('Notion %s rows matching no file (never touched by sync):', $this->type_value()));
      WP_CLI\Utils\format_items('table', $extra, ['name', 'url']);
      WP_CLI::log('');
    }

    if ($ignored) {
      WP_CLI::log('Rows with Status=Ignore (sync leaves these alone):');
      WP_CLI\Utils\format_items('table', $ignored, ['name', 'url']);
      WP_CLI::log('');
    }

    WP_CLI::success(sprintf(
      '%d/%d %s files present in Notion. %d row(s) match no file, %d file(s) overridden in the DB, %d ignored (Status=Ignore).',
      $matched,
      count($index['files']),
      $this->noun(),
      count($extra),
      count($overridden),
      count($ignored)
    ));
  }

  /** Push filename, slug, type and any override ID into the Notion database. */
  protected function run_sync($assoc_args) {
    $dry_run = ! empty($assoc_args['dry-run']);
    $db_id   = $this->database_id();
    $index   = $this->build_index();

    $written = 0;
    $skipped = 0;
    $failed  = 0;
    $ignored = 0;
    $pending = [];

    foreach ($index['files'] as $key => $file) {
      $desired = $this->desired_common([
        'title' => $file['name'],
        'id'    => $file['id'],
        'slug'  => $file['slug'],
      ]);

      if (empty($index['rows_by_name'][$key])) {
        WP_CLI::log(sprintf('%-6s %s - no Notion row.', 'MISS', $file['name']));
        $pending[] = ['name' => $file['name'], 'desired' => $desired];
        continue;
      }

      // Update every row carrying this name so all copies stay correct.
      foreach ($index['rows_by_name'][$key] as $row) {
        if ($this->is_ignored($row)) {
          WP_CLI::log(sprintf('%-6s %s - Status is Ignore.', 'IGNORE', $file['name']));
          $ignored++;
          continue;
        }

        $changes = $this->changed_props($row, $desired);

        if ( ! $changes) {
          WP_CLI::log(sprintf('%-6s %s', 'SKIP', $file['name']));
          $skipped++;
          continue;
        }

        WP_CLI::log(sprintf(
          '%-6s %-45s [%s]',
          $dry_run ? 'WOULD' : 'WRITE',
          $this->trim_col($file['name']),
          implode(', ', array_keys($changes))
        ));

        if ( ! $dry_run) {
          $result = ct_notion_update_page($row['id'], $changes);
          if (is_wp_error($result)) {
            WP_CLI::warning(sprintf('%-6s %s - %s', 'FAIL', $file['name'], $result->get_error_message()));
            $failed++;
            continue;
          }
        }

        $written++;
      }
    }

    $created  = $this->create_missing($pending, $db_id, $assoc_args, $dry_run, $failed);
    $declined = count($pending) - $created;

    // Rows matching no file are counted only - never modified, never deleted.
    $extra = 0;
    foreach ($index['rows_by_name'] as $key => $rows) {
      if ( ! isset($index['files'][$key])) {
        $extra += count($rows);
      }
    }

    $summary = sprintf(
      '%d written, %d created, %d unchanged, %d ignored (Status=Ignore), %d failed. %d Notion row(s) match no file (left alone).',
      $written,
      $created,
      $skipped,
      $ignored,
      $failed,
      $extra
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
   * Create the rows held back during the run. Creation is never the default - the run
   * lists what is missing and stops to ask; --create (or --yes) answers in advance.
   *
   * @param  array $pending [['name' => string, 'desired' => array], ...]
   * @param  int   $failed  Incremented by reference on a per-row API failure.
   * @return int   Rows actually created.
   */
  private function create_missing($pending, $db_id, $assoc_args, $dry_run, &$failed) {
    if ( ! $pending) {
      return 0;
    }

    WP_CLI::log('');
    WP_CLI::log(sprintf('%d %s file(s) have no Notion row:', count($pending), $this->noun()));
    foreach ($pending as $item) {
      WP_CLI::log(sprintf('  %s', $item['name']));
    }
    WP_CLI::log('');

    if ($dry_run) {
      WP_CLI::log(sprintf('WOULD  create %d row(s) (dry run - nothing asked, nothing written).', count($pending)));
      return count($pending);
    }

    if (empty($assoc_args['create']) && empty($assoc_args['yes'])) {
      fwrite(STDOUT, sprintf('Create %d new row(s) in Notion? [y/N] ', count($pending)));
      $answer = strtolower(trim((string) fgets(STDIN)));

      if ('y' !== $answer && 'yes' !== $answer) {
        WP_CLI::log(sprintf('Skipped: %d row(s) not created.', count($pending)));
        return 0;
      }
    }

    $created = 0;

    foreach ($pending as $item) {
      WP_CLI::log(sprintf('%-6s %s', 'CREATE', $item['name']));

      $result = ct_notion_create_page($db_id, $this->encode_all($item['desired']));

      if (is_wp_error($result)) {
        WP_CLI::warning(sprintf('%-6s %s - %s', 'FAIL', $item['name'], $result->get_error_message()));
        $failed++;
        continue;
      }

      $created++;
    }

    return $created;
  }

  /**
   * The theme's files plus every Notion row. Files are keyed by normalised filename, which
   * is also how rows are matched.
   *
   * A row is matchable if it declares this type, or if it carries no wp_post_id at all. The
   * ID test is what stops a page or pattern row named "single.html" being claimed here; the
   * type test alone would not, and would also strand a mis-typed ID-less row - "search.html"
   * is currently typed `pattern` - by missing it and then creating a duplicate.
   *
   * @return array{files:array,all_rows:array[],rows_by_name:array,rows_mine:array[]}
   */
  private function build_index() {
    $overrides = $this->overrides();
    $files     = [];

    foreach ((array) glob($this->directory() . '/*.html') as $path) {
      $name = basename($path);
      $slug = basename($path, '.html');

      $files[$this->normalise($name)] = [
        'name' => $name,
        'slug' => $slug,
        'id'   => isset($overrides[$slug]) ? $overrides[$slug] : null,
      ];
    }

    if ( ! $files) {
      WP_CLI::error(sprintf('No %s files found in %s.', $this->noun(), $this->directory()));
    }

    ksort($files);

    $rows = ct_notion_query_all_rows($this->database_id());
    if (is_wp_error($rows)) {
      WP_CLI::error($rows->get_error_message());
    }

    $rows_by_name = [];
    $rows_mine    = [];

    foreach ($rows as $row) {
      $is_mine = ct_notion_read_select($this->prop($row, CT_NOTION_PROP_TYPE)) === $this->type_value();

      if ($is_mine) {
        $rows_mine[] = $row;
      }

      $name = $this->normalise(ct_notion_read_plain($this->prop($row, CT_NOTION_PROP_TITLE)));
      if ('' === $name) {
        continue;
      }

      // A row of another type is claimed only when it holds no ID and names one of our
      // files - the mis-typed-row repair, and nothing wider than that.
      if ( ! $is_mine) {
        $claimable = isset($files[$name])
          && null === ct_notion_read_number($this->prop($row, CT_NOTION_PROP_ID));

        if ( ! $claimable) {
          continue;
        }
      }

      $rows_by_name[$name][] = $row;
    }

    return [
      'files'        => $files,
      'all_rows'     => $rows,
      'rows_by_name' => $rows_by_name,
      'rows_mine'    => $rows_mine,
    ];
  }

  /**
   * Site-editor customisations of this theme's files, slug => post ID. The wp_theme term
   * matters: the same slug can be customised for more than one theme in a single install.
   *
   * @return array<string,int>
   */
  private function overrides() {
    $posts = get_posts([
      'post_type'        => $this->override_post_type(),
      'post_status'      => array_values(array_diff(array_keys(get_post_stati()), ['auto-draft', 'trash', 'inherit'])),
      'numberposts'      => -1,
      'suppress_filters' => false,
      'tax_query'        => [[
        'taxonomy' => 'wp_theme',
        'field'    => 'name',
        'terms'    => get_stylesheet(),
      ]],
    ]);

    $map = [];

    foreach ($posts as $post) {
      $map[$post->post_name] = (int) $post->ID;
    }

    return $map;
  }

  private function database_id() {
    $db_id = ct_notion_database_id();
    if (is_wp_error($db_id)) {
      WP_CLI::error($db_id->get_error_message());
    }

    return $db_id;
  }
}

class CT_Notion_Templates_Command extends CT_Notion_Files_Sync
{
  protected function type_value() {
    return 'template';
  }

  protected function directory() {
    return get_stylesheet_directory() . '/templates';
  }

  protected function override_post_type() {
    return 'wp_template';
  }

  protected function noun() {
    return 'template';
  }

  protected function nouns() {
    return 'templates';
  }

  /**
   * Report drift between the theme's template files and the Notion database. Read-only.
   *
   * ## EXAMPLES
   *
   *     wp notion templates status
   *
   * @when after_wp_load
   */
  public function status($args, $assoc_args) {
    $this->run_status($assoc_args);
  }

  /**
   * Push filename, slug, wp_post_type and any override ID into the Notion database.
   *
   * ## OPTIONS
   *
   * [--dry-run]
   * : Report what would change without writing anything.
   *
   * [--create]
   * : Create rows for files that have none, without stopping to ask. Without this the run lists what is missing and prompts.
   *
   * [--yes]
   * : Answer the creation prompt yes. Same effect as --create.
   *
   * ## EXAMPLES
   *
   *     wp notion templates sync --dry-run
   *     wp notion templates sync
   *     wp notion templates sync --create
   *
   * @when after_wp_load
   */
  public function sync($args, $assoc_args) {
    $this->run_sync($assoc_args);
  }
}

class CT_Notion_Parts_Command extends CT_Notion_Files_Sync
{
  protected function type_value() {
    return 'part';
  }

  protected function directory() {
    return get_stylesheet_directory() . '/parts';
  }

  protected function override_post_type() {
    return 'wp_template_part';
  }

  protected function noun() {
    return 'part';
  }

  protected function nouns() {
    return 'parts';
  }

  /**
   * Report drift between the theme's template part files and the Notion database. Read-only.
   *
   * ## EXAMPLES
   *
   *     wp notion parts status
   *
   * @when after_wp_load
   */
  public function status($args, $assoc_args) {
    $this->run_status($assoc_args);
  }

  /**
   * Push filename, slug, wp_post_type and any override ID into the Notion database.
   *
   * ## OPTIONS
   *
   * [--dry-run]
   * : Report what would change without writing anything.
   *
   * [--create]
   * : Create rows for files that have none, without stopping to ask. Without this the run lists what is missing and prompts.
   *
   * [--yes]
   * : Answer the creation prompt yes. Same effect as --create.
   *
   * ## EXAMPLES
   *
   *     wp notion parts sync --dry-run
   *     wp notion parts sync --create
   *
   * @when after_wp_load
   */
  public function sync($args, $assoc_args) {
    $this->run_sync($assoc_args);
  }
}

WP_CLI::add_command('notion templates', 'CT_Notion_Templates_Command');
WP_CLI::add_command('notion parts', 'CT_Notion_Parts_Command');
