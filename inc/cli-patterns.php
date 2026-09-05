<?php

/**
 * `wp notion patterns status` and `wp notion patterns sync`.
 *
 * Mirrors post_title / ID / post_name / synced-status for post_type=wp_block into the
 * "Patterns" database. The engine lives in sync-base.php.
 *
 * No URL is written: a wp_block has no public permalink, and the database has no URL
 * property. `Synced` is a WordPress fact - whether the pattern is a synced or an unsynced
 * pattern - not Notion bookkeeping, so it is derived and written like any other field.
 *
 * No --adopt: every row in this database already carries an ID, so there is nothing
 * ID-less to claim.
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

class CT_Notion_Patterns_Command extends CT_Notion_Post_Sync
{
  protected function post_type() {
    return 'wp_block';
  }

  protected function db_key() {
    return 'patterns_db';
  }

  protected function noun() {
    return 'pattern';
  }

  protected function nouns() {
    return 'patterns';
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
   * Push pattern title, ID, post_name and synced status into the Notion database.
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
   * @return array{title:string,id:int,slug:string,synced:bool}
   */
  protected function desired_values($post, $context) {
    return [
      'title'  => ct_notion_clip($post->post_title),
      'id'     => (int) $post->ID,
      'slug'   => ct_notion_clip($post->post_name),
      'synced' => $this->is_synced_pattern($post->ID),
    ];
  }

  /** Unsynced patterns carry postmeta wp_pattern_sync_status = 'unsynced'; synced ones have none. */
  private function is_synced_pattern($post_id) {
    return 'unsynced' !== get_post_meta($post_id, 'wp_pattern_sync_status', true);
  }

  protected function encode_all($desired) {
    return [
      CT_NOTION_PROP_TITLE  => ct_notion_prop_title($desired['title']),
      CT_NOTION_PROP_ID     => ct_notion_prop_number($desired['id']),
      CT_NOTION_PROP_SLUG   => ct_notion_prop_rich_text($desired['slug']),
      CT_NOTION_PROP_SYNCED => ct_notion_prop_checkbox($desired['synced']),
    ];
  }

  protected function changed_props($row, $desired) {
    $changes = [];

    if (ct_notion_read_plain($this->prop($row, CT_NOTION_PROP_TITLE)) !== $desired['title']) {
      $changes[CT_NOTION_PROP_TITLE] = ct_notion_prop_title($desired['title']);
    }

    $current_id = ct_notion_read_number($this->prop($row, CT_NOTION_PROP_ID));
    if (null === $current_id || (int) $current_id !== $desired['id']) {
      $changes[CT_NOTION_PROP_ID] = ct_notion_prop_number($desired['id']);
    }

    if (ct_notion_read_plain($this->prop($row, CT_NOTION_PROP_SLUG)) !== $desired['slug']) {
      $changes[CT_NOTION_PROP_SLUG] = ct_notion_prop_rich_text($desired['slug']);
    }

    if (ct_notion_read_checkbox($this->prop($row, CT_NOTION_PROP_SYNCED)) !== $desired['synced']) {
      $changes[CT_NOTION_PROP_SYNCED] = ct_notion_prop_checkbox($desired['synced']);
    }

    return $changes;
  }
}

WP_CLI::add_command('notion patterns', 'CT_Notion_Patterns_Command');
