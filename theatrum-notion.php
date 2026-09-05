<?php

/**
 * Plugin Name: Theatrum Notion
 * Plugin URI: https://chancetheater.org
 * Description: Local-only one-way WP-CLI sync of pages, patterns and templates into their Notion databases.
 * Version: 1.0.0
 * Author: Chance Theater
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

// Shared post-ID-keyed engine; must load before the commands that extend it.
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/sync-base.php';

// `wp notion <target> status|sync` (each self-guards on WP_CLI)
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/cli-pages.php';
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/cli-patterns.php';
require_once THEATRUM_NOTION_PLUGIN_DIR . 'inc/cli-templates.php';
