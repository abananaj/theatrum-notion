<?php

/**
 * `wp notion templates status` and `wp notion templates sync`.
 *
 * Templates are theme FILES, not posts - there is no post ID to key on, and the "chance
 * templates" database has no ID, post_name or URL property. Rows are matched by name, and
 * the only property ever written is Name (the filename), so Post type, notes and the
 * relations stay hand-maintained.
 *
 * Reads the child theme's templates/ only. chance-ollie's parent (ollie) ships templates
 * of its own; pulling those in would flood the database, so they are out of scope. So are
 * parts/*.html.
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

class CT_Notion_Templates_Command
{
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
    $index = $this->build_index();

    $missing = [];
    $matched = 0;

    foreach ($index['files'] as $key => $filename) {
      if (empty($index['rows_by_name'][$key])) {
        $missing[] = ['file' => $filename];
        continue;
      }
      $matched++;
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
          $extra[] = ['name' => $name, 'url' => $row['url']];
        }
      }
    }

    WP_CLI::log('');
    WP_CLI::log(sprintf('Theme template files     %d  (%s)', count($index['files']), $this->templates_dir()));
    WP_CLI::log(sprintf('Notion rows              %d', count($index['all_rows'])));
    WP_CLI::log(sprintf('  matching a file        %d', $matched));
    WP_CLI::log(sprintf('  matching no file       %d', count($extra)));
    WP_CLI::log(sprintf('  duplicate names        %d', count($duplicates)));
    WP_CLI::log(sprintf('Files with no Notion row %d', count($missing)));
    WP_CLI::log('');

    if ($missing) {
      WP_CLI::log('Template files missing from Notion:');
      WP_CLI\Utils\format_items('table', $missing, ['file']);
      WP_CLI::log('');
    }

    if ($duplicates) {
      WP_CLI::log('Duplicate rows (same name on more than one Notion row):');
      WP_CLI\Utils\format_items('table', $duplicates, ['name', 'rows', 'urls']);
      WP_CLI::log('');
    }

    if ($extra) {
      WP_CLI::log('Notion rows matching no template file (never touched by sync):');
      WP_CLI\Utils\format_items('table', $extra, ['name', 'url']);
      WP_CLI::log('');
    }

    WP_CLI::success(sprintf(
      '%d/%d template files present in Notion. %d row(s) match no file.',
      $matched,
      count($index['files']),
      count($extra)
    ));
  }

  /**
   * Create a Notion row for each template file that has none.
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
    $dry_run = ! empty($assoc_args['dry-run']);
    $db_id   = $this->database_id();
    $index   = $this->build_index();

    $skipped = 0;
    $failed  = 0;
    $pending = [];

    foreach ($index['files'] as $key => $filename) {
      if ( ! empty($index['rows_by_name'][$key])) {
        WP_CLI::log(sprintf('%-6s %s', 'SKIP', $filename));
        $skipped++;
        continue;
      }

      WP_CLI::log(sprintf('%-6s %s - no Notion row.', 'MISS', $filename));
      $pending[] = $filename;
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
      '%d created, %d unchanged, %d failed. %d Notion row(s) match no file (left alone).',
      $created,
      $skipped,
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
   * @param  string[] $pending Filenames with no Notion row.
   * @param  int      $failed  Incremented by reference on a per-row API failure.
   * @return int      Rows actually created.
   */
  private function create_missing($pending, $db_id, $assoc_args, $dry_run, &$failed) {
    if ( ! $pending) {
      return 0;
    }

    WP_CLI::log('');
    WP_CLI::log(sprintf('%d template file(s) have no Notion row:', count($pending)));
    foreach ($pending as $filename) {
      WP_CLI::log(sprintf('  %s', $filename));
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

    foreach ($pending as $filename) {
      WP_CLI::log(sprintf('%-6s %s', 'CREATE', $filename));

      $result = ct_notion_create_page($db_id, [
        CT_NOTION_PROP_TITLE => ct_notion_prop_title($filename),
      ]);

      if (is_wp_error($result)) {
        WP_CLI::warning(sprintf('%-6s %s - %s', 'FAIL', $filename, $result->get_error_message()));
        $failed++;
        continue;
      }

      $created++;
    }

    return $created;
  }

  /**
   * The theme's template files plus every Notion row, both keyed by normalised name.
   *
   * @return array{files:array<string,string>,all_rows:array[],rows_by_name:array}
   */
  private function build_index() {
    $files = [];

    foreach ((array) glob($this->templates_dir() . '/*.html') as $path) {
      $filename = basename($path);
      $files[$this->normalise($filename)] = $filename;
    }

    if ( ! $files) {
      WP_CLI::error(sprintf('No template files found in %s.', $this->templates_dir()));
    }

    ksort($files);

    $rows = ct_notion_query_all_rows($this->database_id());
    if (is_wp_error($rows)) {
      WP_CLI::error($rows->get_error_message());
    }

    $rows_by_name = [];

    foreach ($rows as $row) {
      $name = $this->normalise(ct_notion_read_plain($this->prop($row, CT_NOTION_PROP_TITLE)));
      if ('' === $name) {
        continue;
      }

      $rows_by_name[$name][] = $row;
    }

    return [
      'files'        => $files,
      'all_rows'     => $rows,
      'rows_by_name' => $rows_by_name,
    ];
  }

  private function templates_dir() {
    return get_stylesheet_directory() . '/templates';
  }

  private function database_id() {
    $db_id = ct_notion_database_id('templates_db');
    if (is_wp_error($db_id)) {
      WP_CLI::error($db_id->get_error_message());
    }

    return $db_id;
  }

  private function prop($row, $name) {
    return isset($row['properties'][$name]) ? $row['properties'][$name] : [];
  }

  /** Case- and whitespace-insensitive, so a row named "Single-Event.html" still matches. */
  private function normalise($text) {
    return trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $text)));
  }
}

WP_CLI::add_command('notion templates', 'CT_Notion_Templates_Command');
