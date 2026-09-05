<?php

/**
 * `wp notion pages status` and `wp notion pages sync`.
 *
 * Mirrors post_title / ID / post_name / permalink for post_type=page into the
 * "chance pages" database. The engine lives in sync-base.php.
 *
 * Only rows whose ID resolves to a live page are touched. A prior, unrelated pattern sync
 * left wp_block rows in this same database carrying sync_status=Synced, so this command
 * never writes sync_status=Unsynced - that would clobber their bookkeeping. Orphans are
 * surfaced by `status` and by filtering "URL is empty" in Notion.
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

class CT_Notion_Pages_Command extends CT_Notion_Post_Sync
{
  protected function post_type() {
    return 'page';
  }

  protected function db_key() {
    return 'pages_db';
  }

  protected function noun() {
    return 'page';
  }

  protected function nouns() {
    return 'pages';
  }

  /** Pages are the only sync that offers --adopt: 8 hand-written rows carried no ID. */
  protected function supports_adopt() {
    return true;
  }

  protected function sync_context() {
    $config = ct_notion_config();
    if (is_wp_error($config)) {
      WP_CLI::error($config->get_error_message());
    }

    WP_CLI::log(sprintf('URL origin: %s', $config['url_base']));

    return ['url_base' => $config['url_base']];
  }

  /**
   * Report drift between WordPress pages and the Notion database. Read-only.
   *
   * ## OPTIONS
   *
   * [--orphan-limit=<n>]
   * : How many orphan rows to list before summarising. Default 25.
   *
   * ## EXAMPLES
   *
   *     wp notion pages status
   *     wp notion pages status --orphan-limit=200
   *
   * @when after_wp_load
   */
  public function status($args, $assoc_args) {
    $this->run_status($assoc_args);
  }

  /**
   * Push page title, ID, post_name and URL into the Notion database.
   *
   * ## OPTIONS
   *
   * [--dry-run]
   * : Report what would change without writing anything.
   *
   * [--id=<id>]
   * : Sync a single page by WordPress post ID.
   *
   * [--create]
   * : Create rows for pages that have none, without stopping to ask. Without this the run lists what is missing and prompts.
   *
   * [--yes]
   * : Answer the creation prompt yes. Same effect as --create.
   *
   * [--adopt]
   * : Claim ID-less Notion rows matching an unmatched page by post_name or title, rather than creating a duplicate. For the first run.
   *
   * ## EXAMPLES
   *
   *     wp notion pages sync --dry-run --adopt
   *     wp notion pages sync --adopt
   *     wp notion pages sync --create
   *     wp notion pages sync --id=4
   *
   * @when after_wp_load
   */
  public function sync($args, $assoc_args) {
    $this->run_sync($assoc_args);
  }

  /**
   * @return array{title:string,id:int,slug:string,url:string}
   */
  protected function desired_values($post, $context) {
    return [
      'title' => ct_notion_clip($post->post_title),
      'id'    => (int) $post->ID,
      'slug'  => ct_notion_clip($post->post_name),
      'url'   => $context['url_base'] . wp_make_link_relative($this->permalink($post)),
    ];
  }

  /**
   * get_permalink() hands back an unpretty ?page_id= link for draft and private pages, so
   * ask for the permalink the page would have once published. A slugless draft has no
   * such path (it would resolve to its parent), so that one keeps the ?page_id= form.
   */
  private function permalink($post) {
    if ('publish' === $post->post_status || '' === $post->post_name) {
      return get_permalink($post);
    }

    $as_published = clone $post;
    $as_published->post_status = 'publish';

    return get_permalink($as_published);
  }

  protected function encode_all($desired) {
    return [
      CT_NOTION_PROP_TITLE  => ct_notion_prop_title($desired['title']),
      CT_NOTION_PROP_ID     => ct_notion_prop_number($desired['id']),
      CT_NOTION_PROP_SLUG   => ct_notion_prop_rich_text($desired['slug']),
      CT_NOTION_PROP_URL    => ct_notion_prop_url($desired['url']),
      CT_NOTION_PROP_STATUS => ct_notion_prop_select('Synced'),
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

    if (ct_notion_read_url($this->prop($row, CT_NOTION_PROP_URL)) !== $desired['url']) {
      $changes[CT_NOTION_PROP_URL] = ct_notion_prop_url($desired['url']);
    }

    if ('Synced' !== ct_notion_read_select($this->prop($row, CT_NOTION_PROP_STATUS))) {
      $changes[CT_NOTION_PROP_STATUS] = ct_notion_prop_select('Synced');
    }

    return $changes;
  }
}

WP_CLI::add_command('notion pages', 'CT_Notion_Pages_Command');
