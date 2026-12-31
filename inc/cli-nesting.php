<?php

/**
 * `wp notion nesting status|sync` - fills the wp_includes_pattern relation.
 *
 * Pushes theatrum-design's pattern reference graph into Notion so "what breaks if I change
 * this pattern?" is answerable there and not only in .audit/patterns/<run>/.
 *
 * Two things shape everything here:
 *
 * 1. wp_includes_pattern is a dual_property synced with wp_included_in. Notion maintains
 *    the twin, so this command writes one side and never the other.
 * 2. Relation values are Notion page uuids, not WP post ids, so every edge is an ID join
 *    against the row index - the same index cli-screenshots.php builds.
 *
 * Like screenshots, it never creates or retypes a row: it only relates rows that pages,
 * patterns, templates and parts have already matched.
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

class CT_Notion_Nesting_Command
{
  use CT_Notion_Field_Map;

  // Section keys ct_np_build() returns that this database has no row type for. wp_post_type
  // is a whitelist, so a production row cannot be created without widening that whitelist.
  const UNMAPPED_SECTIONS = ['production', 'event', 'post'];

  // Default sources: page and template/part (pattern is unconditional in ct_np_build). The
  // wider CPTs theatrum-design's audit also tracks (production, event, post) are out of scope for this
  // database by default - pass --post-type explicitly to widen the scan.
  const DEFAULT_TYPES = ['page', 'template'];

  /** Required by the trait; this command diffs one property, not a whole row. */
  protected function field_map() {
    return [];
  }

  protected function type_value() {
    return '';
  }

  /**
   * Report what the relation would become, against what it holds. Writes nothing.
   *
   * ## OPTIONS
   *
   * [--post-type=<types>]
   * : Restrict the sources scanned. Comma-separated. Default: page,template — pass production,event,post explicitly to widen it.
   *
   * ## EXAMPLES
   *
   *     wp notion nesting status
   *     wp notion nesting status --post-type=page
   *
   * @when after_wp_load
   */
  public function status($args, $assoc_args) {
    $this->run(true, $assoc_args);
  }

  /**
   * Write wp_includes_pattern on every row whose relation differs.
   *
   * ## OPTIONS
   *
   * [--post-type=<types>]
   * : Restrict the sources scanned. Comma-separated. Default: page,template — pass production,event,post explicitly to widen it.
   *
   * [--dry-run]
   * : Report what would be written and stop.
   *
   * ## EXAMPLES
   *
   *     wp notion nesting sync --dry-run
   *     wp notion nesting sync
   *
   * @when after_wp_load
   */
  public function sync($args, $assoc_args) {
    $this->run(false, $assoc_args);
  }

  private function run($read_only, $assoc_args) {
    $dry_run = $read_only || \WP_CLI\Utils\get_flag_value($assoc_args, 'dry-run', false);
    $graph   = $this->graph($assoc_args);
    $index   = $this->index();
    $plan    = $this->plan($graph, $index);

    $this->report($plan, $index);

    if ( ! $plan['changes']) {
      WP_CLI::success(sprintf('%d row(s) already correct; nothing to write.', $plan['matched']));
      return;
    }

    if ($dry_run) {
      WP_CLI::log('');
      WP_CLI::success(sprintf(
        '%d row(s) would change. Re-run as `wp notion nesting sync` to write.',
        count($plan['changes'])
      ));
      return;
    }

    $this->write($plan['changes']);
  }

  /** The reference graph, from theatrum-design's audit/. */
  private function graph($assoc_args) {
    if ( ! function_exists('ct_np_build')) {
      WP_CLI::error('The nesting graph comes from theatrum-design\'s audit/ folder, which is not loaded. Check that the Theatrum Design plugin is active and audit/ exists.');
    }

    $types = \WP_CLI\Utils\get_flag_value($assoc_args, 'post-type', '');
    $types = $types ? array_map('trim', explode(',', $types)) : self::DEFAULT_TYPES;

    return ct_np_build(ct_audit_config(), ['post_types' => $types]);
  }

  /**
   * Every row once, indexed the two ways sources are identified.
   *
   * Templates and parts mostly carry no wp_post_id - only the ones a DB row shadows do -
   * so they are found by wp_post_name, which cli-templates.php sets to the bare filename.
   */
  private function index() {
    $db_id = ct_notion_database_id();
    if (is_wp_error($db_id)) {
      WP_CLI::error($db_id->get_error_message());
    }

    $rows = ct_notion_query_all_rows($db_id);
    if (is_wp_error($rows)) {
      WP_CLI::error($rows->get_error_message());
    }

    $by_id = [];
    $by_file = [];
    $ignored = [];
    $ignored_files = [];
    $duplicates = [];

    foreach ($rows as $row) {
      $type = ct_notion_read_select($this->prop($row, CT_NOTION_PROP_TYPE));
      $id   = ct_notion_read_number($this->prop($row, CT_NOTION_PROP_ID));

      // An ignored row is skipped as a source, and excluded as a target too: the synced
      // twin means relating *to* it would still rewrite its wp_included_in.
      if ($this->is_ignored($row)) {
        $ignored[null === $id ? $row['id'] : (int) $id] = $this->row_label($row);

        // Templates and parts are found by filename, so an ignored one needs the same key.
        if ('template' === $type || 'part' === $type) {
          $name = ct_notion_read_plain($this->prop($row, CT_NOTION_PROP_SLUG));
          if ('' !== $name) {
            $ignored_files[$type . ':' . $name] = $this->row_label($row);
          }
        }

        continue;
      }

      if (null !== $id) {
        $by_id[(int) $id][] = $row;
        if (count($by_id[(int) $id]) > 1) {
          $duplicates[(int) $id] = $this->row_label($row);
        }
      }

      if ('template' === $type || 'part' === $type) {
        $name = ct_notion_read_plain($this->prop($row, CT_NOTION_PROP_SLUG));
        if ('' !== $name) {
          $by_file[$type . ':' . $name][] = $row;
        }
      }
    }

    return compact('by_id', 'by_file', 'ignored', 'ignored_files', 'duplicates', 'rows');
  }

  /**
   * Turn the graph into a set of per-row relation writes.
   *
   * Only the top level of each tree is used: a row records what its own markup embeds,
   * and the nesting is carried by the children's own rows.
   */
  private function plan($graph, $index) {
    $changes = [];
    $matched = 0;
    $unmapped = [];
    $no_row = [];
    $ignored_rows = [];
    $no_target = [];
    $ignored_edges = [];

    foreach ($graph['sections'] as $section) {
      foreach ($section['rows'] as $row) {
        $sources = $this->rows_for($section, $row, $index);

        if ('unmapped' === $sources) {
          $unmapped[] = $section['key'] . ': ' . $row['label'];
          continue;
        }

        if ( ! $sources) {
          // A row with no patterns and no Notion row is not worth reporting as a gap.
          if ($row['tree']) {
            $label = $this->ignored_source($section, $row, $index);
            if (null !== $label) {
              $ignored_rows[] = $label;
            } else {
              $no_row[] = $section['key'] . ': ' . $row['label'];
            }
          }
          continue;
        }

        $uuids = [];
        foreach ($row['tree'] as $node) {
          $targets = $this->targets_for($node, $index, $ignored_edges, $no_target, $row['label']);
          foreach ($targets as $uuid) {
            $uuids[] = $uuid;
          }
        }

        foreach ($sources as $source) {
          $matched++;
          $change = $this->diff($source, $uuids);
          if ($change) {
            $changes[] = $change;
          }
        }
      }
    }

    // Patterns nested inside patterns - the same relation, keyed off the pattern rows.
    foreach ($graph['patterns'] as $pattern) {
      if ('publish' !== $pattern['status']) {
        continue;
      }

      $sources = isset($index['by_id'][$pattern['id']]) ? $index['by_id'][$pattern['id']] : [];
      if ( ! $sources) {
        if ($pattern['children']) {
          if (isset($index['ignored'][$pattern['id']])) {
            $ignored_rows[] = $index['ignored'][$pattern['id']];
          } else {
            $no_row[] = 'pattern: ' . $pattern['title'];
          }
        }
        continue;
      }

      $uuids = [];
      foreach ($pattern['children'] as $child) {
        $node = ['id' => $child];
        $targets = $this->targets_for($node, $index, $ignored_edges, $no_target, $pattern['title']);
        foreach ($targets as $uuid) {
          $uuids[] = $uuid;
        }
      }

      foreach ($sources as $source) {
        $matched++;
        $change = $this->diff($source, $uuids);
        if ($change) {
          $changes[] = $change;
        }
      }
    }

    return compact('changes', 'matched', 'unmapped', 'no_row', 'ignored_rows', 'no_target', 'ignored_edges');
  }

  /** The Notion row(s) a graph source belongs to, 'unmapped' if its type has none. */
  private function rows_for($section, $row, $index) {
    if (in_array($section['key'], self::UNMAPPED_SECTIONS, true)) {
      return 'unmapped';
    }

    if ('template' === $section['key']) {
      // A DB-only template has an id but no file, so try the id first either way.
      if ( ! empty($row['id']) && isset($index['by_id'][(int) $row['id']])) {
        return $index['by_id'][(int) $row['id']];
      }

      $key = $row['kind'] . ':' . $row['slug'];
      return isset($index['by_file'][$key]) ? $index['by_file'][$key] : [];
    }

    return isset($index['by_id'][(int) $row['id']]) ? $index['by_id'][(int) $row['id']] : [];
  }

  /** The row label when a source resolved to nothing because its row is Ignored. */
  private function ignored_source($section, $row, $index) {
    if ('template' === $section['key']) {
      $key = $row['kind'] . ':' . $row['slug'];
      return isset($index['ignored_files'][$key]) ? $index['ignored_files'][$key] : null;
    }

    $id = (int) $row['id'];
    return isset($index['ignored'][$id]) ? $index['ignored'][$id] : null;
  }

  /** The uuid(s) a single reference resolves to, recording why it resolved to none. */
  private function targets_for($node, $index, &$ignored_edges, &$no_target, $from) {
    $id = (int) $node['id'];

    if ( ! isset($index['by_id'][$id])) {
      // Either the pattern has no Notion row, or it has one but it is ignored.
      if (isset($index['ignored'][$id])) {
        $ignored_edges[] = sprintf('%s -> %s', $from, $index['ignored'][$id]);
        return [];
      }

      $no_target[] = sprintf('%s -> %d', $from, $id);
      return [];
    }

    return wp_list_pluck($index['by_id'][$id], 'id');
  }

  /** A PATCH job, or null when the row already holds exactly this set. */
  private function diff($row, $uuids) {
    $current = $this->read_field($row, CT_NOTION_PROP_INCLUDES, 'relation');
    $desired = array_values(array_unique($uuids));

    if ($this->field_matches('relation', $current, $desired)) {
      return null;
    }

    return [
      'uuid'  => $row['id'],
      'label' => $this->row_label($row),
      'from'  => count((array) $current),
      'to'    => count($desired),
      'props' => [CT_NOTION_PROP_INCLUDES => $this->encode_field('relation', $desired)],
    ];
  }

  private function write($changes) {
    $failed = 0;
    WP_CLI::log('');

    foreach ($changes as $change) {
      $result = ct_notion_update_page($change['uuid'], $change['props']);

      if (is_wp_error($result)) {
        WP_CLI::warning(sprintf('%s: %s', $change['label'], $result->get_error_message()));
        $failed++;
        continue;
      }

      WP_CLI::log(sprintf('  WROTE  %s  (%d -> %d)', $change['label'], $change['from'], $change['to']));
    }

    $wrote = count($changes) - $failed;

    if ($failed) {
      WP_CLI::error(sprintf('%d row(s) written, %d failed.', $wrote, $failed));
    }

    WP_CLI::success(sprintf('%d row(s) written.', $wrote));
  }

  private function report($plan, $index) {
    WP_CLI::log(sprintf(
      'Matched %d row(s); %d differ from WordPress.',
      $plan['matched'],
      count($plan['changes'])
    ));

    $this->report_list(
      $plan['unmapped'],
      'source(s) have no row type in this database (wp_post_type is a whitelist)'
    );
    $this->report_list($plan['ignored_rows'], 'source(s) skipped because the row is Ignored');
    $this->report_list($plan['no_row'], 'source(s) use patterns but have no Notion row');
    $this->report_list($plan['no_target'], 'reference(s) point at a pattern with no Notion row');
    $this->report_list($plan['ignored_edges'], 'edge(s) dropped because the target row is Ignored');

    if ($index['duplicates']) {
      $this->report_list(
        array_values($index['duplicates']),
        'wp_post_id(s) are claimed by more than one row; all copies are written'
      );
    }

    if ($plan['changes']) {
      WP_CLI::log('');
      foreach ($plan['changes'] as $change) {
        WP_CLI::log(sprintf('  DIFF   %s  (%d -> %d)', $change['label'], $change['from'], $change['to']));
      }
    }
  }

  private function report_list($items, $noun) {
    if ( ! $items) {
      return;
    }

    WP_CLI::log('');
    WP_CLI::warning(sprintf('%d %s:', count($items), $noun));

    foreach (array_slice($items, 0, 20) as $item) {
      WP_CLI::log('    ' . $item);
    }

    if (count($items) > 20) {
      WP_CLI::log(sprintf('    ... and %d more', count($items) - 20));
    }
  }

  private function row_label($row) {
    $id    = ct_notion_read_number($this->prop($row, CT_NOTION_PROP_ID));
    $title = ct_notion_read_plain($this->prop($row, CT_NOTION_PROP_TITLE));

    return sprintf('%s %s', null === $id ? '-' : (int) $id, $this->trim_col($title));
  }
}

WP_CLI::add_command('notion nesting', 'CT_Notion_Nesting_Command');
