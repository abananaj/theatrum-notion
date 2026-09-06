<?php

/**
 * `wp notion pull-terms status|sync` — the one command in this plugin that writes to
 * WordPress. Every other command here is WordPress -> Notion; this reverses exactly two
 * properties and nothing else: wp_post_tags -> post_tag (pages), wp_pattern_category ->
 * wp_pattern_category (patterns).
 *
 * Matching is an exact string match, Notion option name against WP term name - no
 * bracket/" pg" normalisation, no reverse-index. wp_post_tags' forward mapping
 * (cli-pages.php's tags()) is lossy - "[form pg]", "[form]" and bare "form" all collapse to
 * the same Notion option - so this only works because WP term names are kept an exact match
 * for their Notion option by hand. This is not a general-purpose reconciler.
 *
 * An option with no matching WP term is skipped and reported, never created - this command
 * reads and reports, it never invents taxonomy vocabulary. The skip is per-option: a row
 * with three tags where one has no match gets the other two applied and the third flagged,
 * not the whole row held back.
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

class CT_Notion_Pull_Terms_Command
{
  use CT_Notion_Field_Map;

  const TARGETS = [
    'page'    => ['post_type' => 'page',     'taxonomy' => 'post_tag',           'prop' => CT_NOTION_PROP_TAGS],
    'pattern' => ['post_type' => 'wp_block', 'taxonomy' => 'wp_pattern_category', 'prop' => CT_NOTION_PROP_CATEGORY],
  ];

  // Required by the trait; this command diffs term IDs directly, not via the map-driven
  // encode/read/field_matches path every other sync here uses.
  protected function field_map() {
    return [];
  }

  protected function type_value() {
    return '';
  }

  /**
   * Read-only drift report: what `sync` would set, without writing anything.
   *
   * ## OPTIONS
   *
   * [--target=<target>]
   * : page, pattern, comma-separated. Default: both.
   *
   * ## EXAMPLES
   *
   *     wp notion pull-terms status
   *     wp notion pull-terms status --target=page
   *
   * @when after_wp_load
   */
  public function status($args, $assoc_args) {
    $failed = $this->run($assoc_args, false);

    if ($failed) {
      WP_CLI::halt(1);
    }
  }

  /**
   * Set post_tag / wp_pattern_category terms from the matching Notion property.
   *
   * The one wp notion command that writes to WordPress - stops to ask before touching
   * anything unless --yes or --dry-run.
   *
   * ## OPTIONS
   *
   * [--target=<target>]
   * : page, pattern, comma-separated. Default: both.
   *
   * [--dry-run]
   * : Report what would change. Write nothing.
   *
   * [--yes]
   * : Skip the confirmation prompt.
   *
   * ## EXAMPLES
   *
   *     wp notion pull-terms sync --dry-run
   *     wp notion pull-terms sync --target=pattern --yes
   *
   * @when after_wp_load
   */
  public function sync($args, $assoc_args) {
    $dry_run = ! empty($assoc_args['dry-run']);

    if ( ! $dry_run && ! $this->confirm($assoc_args)) {
      WP_CLI::log('Aborted: nothing written.');
      return;
    }

    $failed = $this->run($assoc_args, ! $dry_run);

    if ($failed) {
      WP_CLI::halt(1);
    }
  }

  /** --yes answers in advance; otherwise ask. A non-interactive run (no TTY) reads EOF and declines. */
  private function confirm($assoc_args) {
    if ( ! empty($assoc_args['yes'])) {
      return true;
    }

    fwrite(STDOUT, 'This writes post_tag / wp_pattern_category terms into WordPress from Notion. Continue? [y/N] ');
    $answer = strtolower(trim((string) fgets(STDIN)));

    return 'y' === $answer || 'yes' === $answer;
  }

  /** --target, comma-separated or omitted for both. */
  private function targets($assoc_args) {
    if (empty($assoc_args['target']) || 'all' === $assoc_args['target']) {
      return array_keys(self::TARGETS);
    }

    $requested = array_map('trim', explode(',', (string) $assoc_args['target']));
    $unknown   = array_diff($requested, array_keys(self::TARGETS));

    if ($unknown) {
      WP_CLI::error(sprintf('Unknown --target "%s". Expected one of: %s.', implode(',', $unknown), implode(', ', array_keys(self::TARGETS))));
    }

    return $requested;
  }

  /** @return int Total rows that failed to write, across every requested target. */
  private function run($assoc_args, $write) {
    $failed = 0;

    foreach ($this->targets($assoc_args) as $key) {
      $failed += $this->process_target($key, $write);
    }

    return $failed;
  }

  /** One target (page or pattern), start to finish. @return int rows failed. */
  private function process_target($key, $write) {
    $target = self::TARGETS[$key];
    $rows   = $this->rows_by_id($key);

    $set       = 0;
    $unchanged = 0;
    $ignored   = 0;
    $no_post   = 0;
    $duplicate = 0;
    $failed    = 0;
    $unmapped  = [];

    foreach ($rows as $wp_id => $group) {
      $post = get_post($wp_id);

      if ( ! $post || $target['post_type'] !== $post->post_type || 'trash' === $post->post_status) {
        $no_post++;
        continue;
      }

      if (count($group) > 1) {
        $duplicate++;
        continue;
      }

      $row = $group[0];

      if ($this->is_ignored($row)) {
        $ignored++;
        continue;
      }

      $options  = ct_notion_read_multi_select($this->prop($row, $target['prop']));
      $term_ids = [];

      foreach ($options as $name) {
        $term = get_term_by('name', $name, $target['taxonomy']);

        if ($term && ! is_wp_error($term)) {
          $term_ids[] = (int) $term->term_id;
        } else {
          $unmapped[] = sprintf('%-7d "%s" - no matching %s term', $wp_id, $name, $target['taxonomy']);
        }
      }

      $current = wp_get_post_terms($wp_id, $target['taxonomy'], ['fields' => 'ids']);
      if (is_wp_error($current)) {
        WP_CLI::warning(sprintf('%-6s %-7d %s', 'FAIL', $wp_id, $current->get_error_message()));
        $failed++;
        continue;
      }

      $current = array_map('intval', $current);
      $desired = $term_ids;
      sort($current);
      sort($desired);

      if ($desired === $current) {
        $unchanged++;
        continue;
      }

      $note = $options && ! $term_ids ? ' (clears all terms - every option was unmapped)' : '';
      WP_CLI::log(sprintf(
        '%-6s %-7d %-45s -> %s%s',
        $write ? 'SET' : 'WOULD',
        $wp_id,
        $this->trim_col($post->post_title),
        $options ? implode(', ', $options) : '(none)',
        $note
      ));

      if ($write) {
        $result = wp_set_object_terms($wp_id, $term_ids, $target['taxonomy'], false);
        if (is_wp_error($result)) {
          WP_CLI::warning(sprintf('%-6s %-7d %s', 'FAIL', $wp_id, $result->get_error_message()));
          $failed++;
          continue;
        }
      }

      $set++;
    }

    foreach ($unmapped as $line) {
      WP_CLI::warning('UNMAPPED ' . $line);
    }

    WP_CLI::log(sprintf(
      '%s: %d %s, %d unchanged, %d ignored, %d post missing, %d duplicate, %d failed. %d option(s) had no matching term.',
      $key,
      $set,
      $write ? 'set' : 'would set',
      $unchanged,
      $ignored,
      $no_post,
      $duplicate,
      $failed,
      count($unmapped)
    ));

    return $failed;
  }

  /** Every Notion row declaring this type, grouped by the wp_post_id it claims. */
  private function rows_by_id($key) {
    $db_id = ct_notion_database_id();
    if (is_wp_error($db_id)) {
      WP_CLI::error($db_id->get_error_message());
    }

    $rows = ct_notion_query_all_rows($db_id);
    if (is_wp_error($rows)) {
      WP_CLI::error($rows->get_error_message());
    }

    $by_id = [];

    foreach ($rows as $row) {
      if ($this->row_type($row) !== $key) {
        continue;
      }

      $id = $this->row_wp_id($row);
      if (null !== $id) {
        $by_id[$id][] = $row;
      }
    }

    return $by_id;
  }

  /** The WP post ID a Notion row claims, or null. Same read sync-base.php's engine uses. */
  private function row_wp_id($row) {
    $number = ct_notion_read_number($this->prop($row, CT_NOTION_PROP_ID));
    return null === $number ? null : (int) $number;
  }

  /** The wp_post_type a Notion row declares, or '' when unset. */
  private function row_type($row) {
    return ct_notion_read_select($this->prop($row, CT_NOTION_PROP_TYPE));
  }
}

WP_CLI::add_command('notion pull-terms', 'CT_Notion_Pull_Terms_Command');
