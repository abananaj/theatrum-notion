<?php

/**
 * Notion REST client. Core wp_remote_request() only - no SDK, no Composer dependency.
 *
 * Config comes from .env via getenv() (parsed by the loader at the top of wp-config.php):
 *   NOTION_TOKEN     internal integration token
 *   NOTION_POSTS_DB  "chance wp_posts" database id (NOTION_PAGES_DB is accepted as a fallback)
 *
 * Pages, patterns, templates and parts all live in that one database, told apart by the
 * wp_post_type property.
 *
 * Local-only tool. URLs are whatever this install serves (home_url()) - there is no
 * production origin involved anywhere.
 *
 * The integration must be added to the database in Notion (... > Connections) or every
 * request 404s.
 */

// Exit if accessed directly
if ( ! defined('ABSPATH')) {
  exit;
}

const CT_NOTION_API = 'https://api.notion.com/v1';

// Pinned. 2025-09-03 replaces databases/{id}/query with data-source endpoints; needed for file uploads.
const CT_NOTION_VERSION = '2025-09-03';

// Notion property names as the REST API reports them. Only wp_-prefixed ones are synced.
const CT_NOTION_PROP_TITLE    = 'wp_post_title';
const CT_NOTION_PROP_ID       = 'wp_post_id';
const CT_NOTION_PROP_SLUG     = 'wp_post_name';
const CT_NOTION_PROP_TYPE     = 'wp_post_type';
const CT_NOTION_PROP_URL      = 'wp_post_url';
const CT_NOTION_PROP_ORDER    = 'wp_menu_order';
const CT_NOTION_PROP_TAGS     = 'wp_post_tags';
const CT_NOTION_PROP_CATEGORY = 'wp_pattern_category';

// Notion<->WP bookkeeping: whether this row still resolves to a live post. Only ever 'Synced'.
const CT_NOTION_PROP_STATUS = 'wp_post_sync_status';

// Hand-maintained, un-prefixed, never written by any sync - unrelated to the constant
// above despite the similar name. A Notion "status"-type property (not "select"), so it
// needs its own reader. 'Ignore' here means every sync leaves the row alone entirely.
const CT_NOTION_PROP_ROW_STATUS = 'Status';

// Patterns only, and unrelated to the above: whether the pattern is synced or unsynced in
// WordPress. A WordPress fact, not Notion bookkeeping.
const CT_NOTION_PROP_SYNCED = 'wp_synced_pattern';

// The self-relation holding a row's directly embedded patterns. Its synced twin
// wp_included_in is maintained by Notion and must never be written by this tool.
const CT_NOTION_PROP_INCLUDES = 'wp_includes_pattern';

// Notion rejects a text value longer than this.
const CT_NOTION_TEXT_LIMIT = 2000;

/**
 * @return array{token:string,posts_db:string,url_base:string}|WP_Error
 */
function ct_notion_config() {
  $token = trim((string) getenv('NOTION_TOKEN'));
  if ('' === $token) {
    return new WP_Error('ct_notion_no_token', 'NOTION_TOKEN is not set in .env.');
  }

  // NOTION_PAGES_DB is the pre-merge name for the same database, still accepted.
  $posts_db = trim((string) getenv('NOTION_POSTS_DB'));
  if ('' === $posts_db) {
    $posts_db = trim((string) getenv('NOTION_PAGES_DB'));
  }

  return [
    'token'    => $token,
    'posts_db' => $posts_db,
    'url_base' => untrailingslashit(home_url()),
  ];
}

/**
 * The configured database id, or a WP_Error naming the .env key that is missing.
 *
 * @return string|WP_Error
 */
function ct_notion_database_id() {
  $config = ct_notion_config();
  if (is_wp_error($config)) {
    return $config;
  }

  if (empty($config['posts_db'])) {
    return new WP_Error('ct_notion_no_db', 'NOTION_POSTS_DB is not set in .env.');
  }

  return $config['posts_db'];
}

/**
 * Single choke point for every Notion call. Retries 429 (honouring Retry-After) and 5xx.
 *
 * @param  string     $method HTTP verb.
 * @param  string     $path   Path below /v1, with a leading slash.
 * @param  array|null $body   Decoded request body, or null for none.
 * @return array|WP_Error Decoded response body.
 */
function ct_notion_request($method, $path, $body = null) {
  $config = ct_notion_config();
  if (is_wp_error($config)) {
    return $config;
  }

  $args = [
    'method'  => $method,
    'timeout' => 20,
    'headers' => [
      'Authorization'  => 'Bearer ' . $config['token'],
      'Notion-Version' => CT_NOTION_VERSION,
      'Content-Type'   => 'application/json',
    ],
  ];

  if (null !== $body) {
    $args['body'] = wp_json_encode($body);
  }

  $attempt = 0;

  while (true) {
    $attempt++;
    $response = wp_remote_request(CT_NOTION_API . $path, $args);

    if (is_wp_error($response)) {
      if ($attempt < 3) {
        sleep(2);
        continue;
      }
      return $response;
    }

    $code    = (int) wp_remote_retrieve_response_code($response);
    $decoded = json_decode(wp_remote_retrieve_body($response), true);

    if ($code >= 200 && $code < 300) {
      return is_array($decoded) ? $decoded : [];
    }

    if (429 === $code && $attempt < 4) {
      sleep(max(1, (int) wp_remote_retrieve_header($response, 'retry-after')));
      continue;
    }

    if ($code >= 500 && $attempt < 3) {
      sleep(2);
      continue;
    }

    return new WP_Error(
      'ct_notion_http_' . $code,
      sprintf(
        '%s %s -> HTTP %d [%s] %s',
        $method,
        $path,
        $code,
        isset($decoded['code']) ? $decoded['code'] : '-',
        isset($decoded['message']) ? $decoded['message'] : 'unknown error'
      )
    );
  }
}

/**
 * The database's data source id, derived from its database id and memoised per process.
 * 2025-09-03 moved querying from /databases/{id}/query to /data_sources/{id}/query.
 *
 * @param  string $db_id Notion database id.
 * @return string|WP_Error
 */
function ct_notion_data_source_id($db_id) {
  static $cache = [];

  if (isset($cache[$db_id])) {
    return $cache[$db_id];
  }

  $result = ct_notion_request('GET', '/databases/' . $db_id);
  if (is_wp_error($result)) {
    return $result;
  }

  $source_id = isset($result['data_sources'][0]['id']) ? $result['data_sources'][0]['id'] : '';
  if ('' === $source_id) {
    return new WP_Error('ct_notion_no_data_source', sprintf('Database %s reports no data sources.', $db_id));
  }

  $cache[$db_id] = $source_id;
  return $source_id;
}

/**
 * Every row in one database, following pagination. 100 rows per request.
 *
 * @param  string $db_id Notion database id.
 * @return array[]|WP_Error
 */
function ct_notion_query_all_rows($db_id) {
  $source_id = ct_notion_data_source_id($db_id);
  if (is_wp_error($source_id)) {
    return $source_id;
  }

  $rows   = [];
  $cursor = null;

  do {
    $body = ['page_size' => 100];
    if ($cursor) {
      $body['start_cursor'] = $cursor;
    }

    $result = ct_notion_request('POST', '/data_sources/' . $source_id . '/query', $body);
    if (is_wp_error($result)) {
      return $result;
    }

    $batch = isset($result['results']) && is_array($result['results']) ? $result['results'] : [];
    foreach ($batch as $row) {
      $rows[] = $row;
    }

    $cursor = ! empty($result['has_more']) && ! empty($result['next_cursor']) ? $result['next_cursor'] : null;
  } while ($cursor);

  return $rows;
}

/**
 * @return array|WP_Error
 */
function ct_notion_get_page($uuid) {
  return ct_notion_request('GET', '/pages/' . $uuid);
}

/**
 * @return array|WP_Error
 */
function ct_notion_update_page($uuid, $props) {
  $result = ct_notion_request('PATCH', '/pages/' . $uuid, ['properties' => $props]);
  ct_notion_throttle();
  return $result;
}

/**
 * @param  string $db_id Database to create the row in.
 * @return array|WP_Error
 */
function ct_notion_create_page($db_id, $props) {
  $result = ct_notion_request('POST', '/pages', [
    'parent'     => ['database_id' => $db_id],
    'properties' => $props,
  ]);

  ct_notion_throttle();
  return $result;
}

/** Notion allows roughly 3 requests/second averaged. */
function ct_notion_throttle() {
  usleep(350000);
}

function ct_notion_clip($text) {
  return mb_substr((string) $text, 0, CT_NOTION_TEXT_LIMIT);
}

function ct_notion_prop_title($text) {
  return ['title' => [['text' => ['content' => ct_notion_clip($text)]]]];
}

function ct_notion_prop_rich_text($text) {
  $text = ct_notion_clip($text);
  return ['rich_text' => '' === $text ? [] : [['text' => ['content' => $text]]]];
}

function ct_notion_prop_number($number) {
  return ['number' => null === $number ? null : (int) $number];
}

function ct_notion_prop_url($url) {
  return ['url' => '' === $url ? null : $url];
}

function ct_notion_prop_select($name) {
  return ['select' => '' === $name ? null : ['name' => $name]];
}

function ct_notion_prop_checkbox($checked) {
  return ['checkbox' => (bool) $checked];
}

/** Notion creates any option name it has not seen before. */
function ct_notion_prop_multi_select($names) {
  $options = [];

  foreach (array_unique((array) $names) as $name) {
    if ('' !== (string) $name) {
      $options[] = ['name' => (string) $name];
    }
  }

  return ['multi_select' => $options];
}

/** Flattens a title or rich_text property to a plain string. */
function ct_notion_read_plain($prop) {
  $type  = isset($prop['type']) ? $prop['type'] : '';
  $parts = isset($prop[$type]) ? $prop[$type] : [];

  if ( ! is_array($parts)) {
    return '';
  }

  $out = '';
  foreach ($parts as $part) {
    $out .= isset($part['plain_text']) ? $part['plain_text'] : '';
  }

  return $out;
}

function ct_notion_read_number($prop) {
  return isset($prop['number']) ? $prop['number'] : null;
}

function ct_notion_read_url($prop) {
  return isset($prop['url']) ? (string) $prop['url'] : '';
}

function ct_notion_read_select($prop) {
  return isset($prop['select']['name']) ? (string) $prop['select']['name'] : '';
}

/** Notion's native "status" property type - a different wire shape than "select". */
function ct_notion_read_status($prop) {
  return isset($prop['status']['name']) ? (string) $prop['status']['name'] : '';
}

function ct_notion_read_checkbox($prop) {
  return ! empty($prop['checkbox']);
}

/** Sorted, so comparing against the desired set is order-insensitive. */
function ct_notion_read_multi_select($prop) {
  $names = [];

  if (isset($prop['multi_select']) && is_array($prop['multi_select'])) {
    foreach ($prop['multi_select'] as $option) {
      if (isset($option['name'])) {
        $names[] = (string) $option['name'];
      }
    }
  }

  $names = array_unique($names);
  sort($names);

  return $names;
}

/**
 * One page of a single property, for values a query response truncates.
 *
 * @param  string $page_id Notion page uuid.
 * @param  string $prop_id Property id (not its name); url-encoded already by Notion.
 * @return array|WP_Error
 */
function ct_notion_page_property($page_id, $prop_id, $cursor = null) {
  $path = '/pages/' . $page_id . '/properties/' . $prop_id;

  if ($cursor) {
    $path .= '?start_cursor=' . rawurlencode($cursor);
  }

  return ct_notion_request('GET', $path);
}

function ct_notion_prop_relation($uuids) {
  $items = [];

  foreach (array_unique((array) $uuids) as $uuid) {
    if ('' !== (string) $uuid) {
      $items[] = ['id' => (string) $uuid];
    }
  }

  return ['relation' => $items];
}

/**
 * Related page uuids, sorted so comparing against the desired set is order-insensitive.
 *
 * A query response caps a relation at 25 entries and sets has_more; the rest only comes
 * from the property endpoint. One page here embeds 48 patterns, so without the fallback
 * its 25 would never match its 48 and the row would be rewritten on every run.
 *
 * @param  array  $prop    The property as the query returned it.
 * @param  string $page_id Needed only to page past the cap.
 * @return string[]
 */
function ct_notion_read_relation($prop, $page_id = '') {
  $ids = [];

  if (isset($prop['relation']) && is_array($prop['relation'])) {
    foreach ($prop['relation'] as $item) {
      if (isset($item['id'])) {
        $ids[] = (string) $item['id'];
      }
    }
  }

  if ( ! empty($prop['has_more']) && '' !== $page_id && isset($prop['id'])) {
    $ids = ct_notion_relation_rest($page_id, $prop['id'], $ids);
  }

  $ids = array_unique($ids);
  sort($ids);

  return $ids;
}

/** Follows next_cursor until the whole relation is in hand. */
function ct_notion_relation_rest($page_id, $prop_id, $ids) {
  $cursor = null;

  do {
    $result = ct_notion_page_property($page_id, $prop_id, $cursor);

    if (is_wp_error($result)) {
      // Report what we have rather than failing the run; the diff errs toward rewriting.
      if (defined('WP_CLI') && WP_CLI) {
        WP_CLI::warning(sprintf('Could not page relation on %s: %s', $page_id, $result->get_error_message()));
      }
      return $ids;
    }

    foreach (isset($result['results']) ? (array) $result['results'] : [] as $item) {
      if (isset($item['relation']['id'])) {
        $ids[] = (string) $item['relation']['id'];
      }
    }

    $cursor = ! empty($result['has_more']) && ! empty($result['next_cursor']) ? $result['next_cursor'] : null;
  } while ($cursor);

  return $ids;
}
