<?php

/**
 * Plugin Name: Theatrum Notion
 * Plugin URI: https://theatrum.dev
 * Description: Local-only WP-CLI sync of pages, patterns, templates and parts into the chance wp_posts Notion database. WordPress -> Notion, except one command (pull-terms) that pulls post_tag/wp_pattern_category the other way.
 * Version: 1.0.0
 * Author: Anna Jennings (Theatrum Mundi)
 * Text Domain: theatrum-notion
 * License: GPL v2 or later
 */

// Exit if accessed directly
if ( ! defined('ABSPATH')) {
  exit;
}

define('THEATRUM_NOTION_PLUGIN_DIR', plugin_dir_path(__FILE__));

// Notion REST client + property encoders/readers
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/client.php';

// File-upload support (screenshots); needs client.php's request choke point and config.
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/files.php';

// Declarative property map; must load before the engines that `use` the trait.
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/fields.php';

// Shared post-ID-keyed engine; must load before the commands that extend it.
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/sync-base.php';

// `wp notion <target> status|sync` (each self-guards on WP_CLI)
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/cli-pages.php';
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/cli-patterns.php';
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/cli-templates.php';
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/cli-screenshots.php';
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/cli-all.php';

// `wp notion pull-terms status|sync` — the one command that writes to WordPress.
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/cli-pull-terms.php';

// `wp notion nesting status|sync` — fills the wp_includes_pattern relation from theatrum-design's audit/.
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/cli-nesting.php';
