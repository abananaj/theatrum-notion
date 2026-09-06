<?php

/**
 * `wp notion pages status` and `wp notion pages sync`.
 *
 * Mirrors title / ID / slug / permalink / menu_order / tags for post_type=page into the
 * "chance wp_posts" database. The engine lives in sync-base.php.
 *
 * Only rows whose wp_post_id resolves to a live page are touched, and wp_post_sync_status
 * is only ever written as 'Synced' - never 'Unsynced', which would clobber the bookkeeping
 * on rows this command does not own. Orphans are surfaced by `status` and by filtering
 * "wp_post_url is empty" in Notion.
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

class CT_Notion_Pages_Command extends CT_Notion_Post_Sync
{
  protected function post_type() {
    return 'page';
  }

  protected function type_value() {
    return 'page';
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

  protected function sync_reminder() {
    return 'wp_post_tags is WordPress -> Notion here. If tags were hand-edited in Notion since the last pull, run `wp notion pull-terms sync` first or this overwrites them.';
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
   * Push page title, ID, slug, URL, menu_order and tags into the Notion database.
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
   * @return array{title:string,id:int,slug:string,url:string,order:int,tags:string[]}
   */
  protected function desired_values($post, $context) {
    return [
      'title' => ct_notion_clip($post->post_title),
      'id'    => (int) $post->ID,
      'slug'  => ct_notion_clip($post->post_name),
      'url'   => $context['url_base'] . wp_make_link_relative($this->permalink($post)),
      'order' => (int) $post->menu_order,
      'tags'  => $this->tags($post->ID),
    ];
  }

  protected function extra_field_map() {
    return [
      CT_NOTION_PROP_URL   => ['kind' => 'url',          'key' => 'url'],
      CT_NOTION_PROP_ORDER => ['kind' => 'number',       'key' => 'order'],
      CT_NOTION_PROP_TAGS  => ['kind' => 'multi_select', 'key' => 'tags'],
    ];
  }

  /**
   * post_tag term names normalised to the Notion option names: each "[...]" group becomes
   * one option with a trailing " pg" dropped, so "[ICONS] [2-column pg]" is two options and
   * an unbracketed name like "For Members" is kept whole. Notion creates any option name it
   * has not seen, so a tag with no existing option is added rather than skipped.
   *
   * @return string[] Sorted, so the diff against Notion is order-insensitive.
   */
  private function tags($post_id) {
    $options = [];

    foreach ($this->term_names($post_id, 'post_tag') as $name) {
      $groups = [];

      if (preg_match_all('/\[([^\]]+)\]/', $name, $matches)) {
        $groups = $matches[1];
      } elseif ('' !== trim($name)) {
        $groups = [$name];
      }

      foreach ($groups as $group) {
        $option = trim(preg_replace('/\s+pg$/', '', trim($group)));
        if ('' !== $option) {
          $options[$option] = true;
        }
      }
    }

    $options = array_keys($options);
    sort($options);

    return $options;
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
}

WP_CLI::add_command('notion pages', 'CT_Notion_Pages_Command');
