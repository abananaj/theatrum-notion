<?php

/**
 * `wp notion all status` and `wp notion all sync` - the four syncs in one pass.
 *
 * Pages first, then patterns, templates and parts. Order only matters for readability;
 * the syncs never touch each other's rows.
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

class CT_Notion_All_Command
{
  /** Command class per target, in the order they run. */
  private function targets() {
    return [
      'pages'     => 'CT_Notion_Pages_Command',
      'patterns'  => 'CT_Notion_Patterns_Command',
      'templates' => 'CT_Notion_Templates_Command',
      'parts'     => 'CT_Notion_Parts_Command',
    ];
  }

  /**
   * Report drift for pages, patterns, templates and parts. Read-only.
   *
   * ## OPTIONS
   *
   * [--orphan-limit=<n>]
   * : How many orphan rows to list per target before summarising. Default 25.
   *
   * ## EXAMPLES
   *
   *     wp notion all status
   *
   * @when after_wp_load
   */
  public function status($args, $assoc_args) {
    $this->each('status', $args, $assoc_args);
  }

  /**
   * Push every mapped property for all four targets into the Notion database.
   *
   * ## OPTIONS
   *
   * [--dry-run]
   * : Report what would change without writing anything.
   *
   * [--create]
   * : Create missing rows without stopping to ask. Without this each target prompts in turn.
   *
   * [--yes]
   * : Answer the creation prompts yes. Same effect as --create.
   *
   * [--adopt]
   * : Passed through to the pages sync only.
   *
   * ## EXAMPLES
   *
   *     wp notion all sync --dry-run
   *     wp notion all sync --create
   *
   * @when after_wp_load
   */
  public function sync($args, $assoc_args) {
    $this->each('sync', $args, $assoc_args);
  }

  /**
   * Run one subcommand across every target. A failure in one is reported and the rest still
   * run, so a single bad target cannot hide the state of the other three.
   */
  private function each($method, $args, $assoc_args) {
    $failed = [];

    foreach ($this->targets() as $name => $class) {
      WP_CLI::log('');
      WP_CLI::log(str_repeat('-', 72));
      WP_CLI::log(sprintf('  %s %s', $name, $method));
      WP_CLI::log(str_repeat('-', 72));

      $command = new $class();

      try {
        $command->$method($args, $assoc_args);
      } catch (Exception $e) {
        WP_CLI::warning(sprintf('%s %s failed: %s', $name, $method, $e->getMessage()));
        $failed[] = $name;
      }
    }

    WP_CLI::log('');

    if ($failed) {
      WP_CLI::error(sprintf('Failed: %s.', implode(', ', $failed)));
    }

    WP_CLI::success(sprintf('All four targets %s.', 'status' === $method ? 'reported' : 'synced'));
  }
}

WP_CLI::add_command('notion all', 'CT_Notion_All_Command');
