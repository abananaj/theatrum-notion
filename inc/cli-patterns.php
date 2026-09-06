<?php

/**
 * `wp notion patterns status` and `wp notion patterns sync`.
 *
 * Mirrors title / ID / slug / synced flag / categories for post_type=wp_block into the
 * "chance wp_posts" database. The engine lives in sync-base.php.
 *
 * No wp_post_url is written: a wp_block has no public permalink.
 *
 * wp_synced_pattern is a WordPress fact - whether the pattern is a synced or an unsynced
 * pattern - and is unrelated to wp_post_sync_status, which is Notion<->WP bookkeeping.
 *
 * wp_pattern_category mirrors the taxonomy term names, x_Archived included: WordPress wins,
 * so a pattern archived in WordPress loses whatever category Notion had for it.
 *
 * No --adopt: every pattern row already carries an ID, so there is nothing ID-less to claim.
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

class CT_Notion_Patterns_Command extends CT_Notion_Post_Sync
{
  protected function post_type() {
    return 'wp_block';
  }

  protected function type_value() {
    return 'pattern';
  }

  protected function noun() {
    return 'pattern';
  }

  protected function nouns() {
    return 'patterns';
  }

  protected function sync_reminder() {
    return 'wp_pattern_category is WordPress -> Notion here. If categories were hand-edited in Notion since the last pull, run `wp notion pull-terms sync` first or this overwrites them.';
  }

  /**
   * Report drift between WordPress patterns and the Notion database. Read-only.
   *
   * ## OPTIONS
   *
   * [--orphan-limit=<n>]
   * : How many orphan rows to list before summarising. Default 25.
   *
   * ## EXAMPLES
   *
   *     wp notion patterns status
   *     wp notion patterns status --orphan-limit=200
   *
   * @when after_wp_load
   */
  public function status($args, $assoc_args) {
    $this->run_status($assoc_args);
  }

  /**
   * Push pattern title, ID, slug, synced flag and categories into the Notion database.
   *
   * ## OPTIONS
   *
   * [--dry-run]
   * : Report what would change without writing anything.
   *
   * [--id=<id>]
   * : Sync a single pattern by WordPress post ID.
   *
   * [--create]
   * : Create rows for patterns that have none, without stopping to ask. Without this the run lists what is missing and prompts.
   *
   * [--yes]
   * : Answer the creation prompt yes. Same effect as --create.
   *
   * ## EXAMPLES
   *
   *     wp notion patterns sync --dry-run
   *     wp notion patterns sync
   *     wp notion patterns sync --create
   *     wp notion patterns sync --id=115493
   *
   * @when after_wp_load
   */
  public function sync($args, $assoc_args) {
    $this->run_sync($assoc_args);
  }
  /**
   * @return array{title:string,id:int,slug:string,synced:bool,categories:string[]}
   */
  protected function desired_values($post, $context) {
    return [
      'title'      => ct_notion_clip($post->post_title),
      'id'         => (int) $post->ID,
      'slug'       => ct_notion_clip($post->post_name),
      'synced'     => $this->is_synced_pattern($post->ID),
      'categories' => $this->term_names($post->ID, 'wp_pattern_category'),
    ];
  }

  protected function extra_field_map() {
    return [
      CT_NOTION_PROP_SYNCED   => ['kind' => 'checkbox',     'key' => 'synced'],
      CT_NOTION_PROP_CATEGORY => ['kind' => 'multi_select', 'key' => 'categories'],
    ];
  }

  /** Unsynced patterns carry postmeta wp_pattern_sync_status = 'unsynced'; synced ones have none. */
  private function is_synced_pattern($post_id) {
    return 'unsynced' !== get_post_meta($post_id, 'wp_pattern_sync_status', true);
  }
}

WP_CLI::add_command('notion patterns', 'CT_Notion_Patterns_Command');
