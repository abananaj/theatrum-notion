<?php

/**
 * The declarative property map shared by every sync.
 *
 * Each command declares which Notion property mirrors which desired_values() key and what
 * wire format it takes; encoding, reading back and diffing are handled here once. Both
 * engines use it - the post-ID-keyed one (pages, patterns) and the filename-keyed one
 * (templates, parts) - which is why it is a trait rather than a base-class method.
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

trait CT_Notion_Field_Map
{
  /** The wp_post_type values this database accepts. Notion silently creates any select
   * option it has not seen, so an unrecognised value would quietly grow the property. */
  protected static $type_values = ['page', 'pattern', 'template', 'part'];

  /** @return array<string,array{kind:string,key:string}> Notion property => spec. */
  abstract protected function field_map();

  /** The wp_post_type this command mirrors. One of self::$type_values. */
  abstract protected function type_value();

  /** Properties every sync writes, whatever it mirrors. */
  protected function common_field_map() {
    return [
      CT_NOTION_PROP_TITLE  => ['kind' => 'title',  'key' => 'title'],
      CT_NOTION_PROP_ID     => ['kind' => 'number', 'key' => 'id'],
      CT_NOTION_PROP_SLUG   => ['kind' => 'text',   'key' => 'slug'],
      CT_NOTION_PROP_TYPE   => ['kind' => 'select', 'key' => 'type'],
      CT_NOTION_PROP_STATUS => ['kind' => 'select', 'key' => 'sync_status'],
    ];
  }

  /** Subclass values plus the two the base owns outright. */
  protected function desired_common($values) {
    $type = $this->type_value();

    if ( ! in_array($type, self::$type_values, true)) {
      WP_CLI::error(sprintf('"%s" is not a valid wp_post_type value.', $type));
    }

    return array_merge($values, [
      'type'        => $type,
      'sync_status' => 'Synced',
    ]);
  }

  /** Full property payload, for a create. */
  protected function encode_all($desired) {
    $props = [];

    foreach ($this->field_map() as $name => $spec) {
      $props[$name] = $this->encode_field($spec['kind'], $desired[$spec['key']]);
    }

    return $props;
  }

  /** Only the properties that actually differ, so a re-run writes nothing. */
  protected function changed_props($row, $desired) {
    $changes = [];

    foreach ($this->field_map() as $name => $spec) {
      $value   = $desired[$spec['key']];
      $current = $this->read_field($row, $name, $spec['kind']);

      if ($this->field_matches($spec['kind'], $current, $value)) {
        continue;
      }

      $changes[$name] = $this->encode_field($spec['kind'], $value);
    }

    return $changes;
  }

  protected function encode_field($kind, $value) {
    switch ($kind) {
      case 'title':
        return ct_notion_prop_title($value);
      case 'text':
        return ct_notion_prop_rich_text($value);
      case 'number':
        return ct_notion_prop_number($value);
      case 'url':
        return ct_notion_prop_url($value);
      case 'select':
        return ct_notion_prop_select($value);
      case 'checkbox':
        return ct_notion_prop_checkbox($value);
      case 'multi_select':
        return ct_notion_prop_multi_select($value);
      case 'relation':
        return ct_notion_prop_relation($value);
      case 'files':
        return ct_notion_prop_files($value['upload_id'], $value['filename']);
    }

    WP_CLI::error(sprintf('Unknown Notion property kind "%s".', $kind));
  }

  /** A row's current value, in the shape desired_values() produces. */
  protected function read_field($row, $name, $kind) {
    $prop = $this->prop($row, $name);

    switch ($kind) {
      case 'title':
      case 'text':
        return ct_notion_read_plain($prop);
      case 'number':
        return ct_notion_read_number($prop);
      case 'url':
        return ct_notion_read_url($prop);
      case 'select':
        return ct_notion_read_select($prop);
      case 'checkbox':
        return ct_notion_read_checkbox($prop);
      case 'multi_select':
        return ct_notion_read_multi_select($prop);
      case 'relation':
        return ct_notion_read_relation($prop, isset($row['id']) ? $row['id'] : '');
      case 'files':
        return ct_notion_read_files($prop);
    }

    return null;
  }

  protected function field_matches($kind, $current, $desired) {
    if ('number' === $kind) {
      return null === $desired ? null === $current : (null !== $current && (int) $current === (int) $desired);
    }

    if ('checkbox' === $kind) {
      return (bool) $current === (bool) $desired;
    }

    // Order is Notion's to choose, so compare as sets.
    if ('multi_select' === $kind || 'relation' === $kind) {
      $a = array_unique(array_map('strval', (array) $current));
      $b = array_unique(array_map('strval', (array) $desired));
      sort($a);
      sort($b);

      return $a === $b;
    }

    // The uploaded filename encodes a content hash, so a filename match is a content match.
    if ('files' === $kind) {
      return (array) $current === [(string) $desired['filename']];
    }

    return (string) $current === (string) $desired;
  }

  protected function prop($row, $name) {
    return isset($row['properties'][$name]) ? $row['properties'][$name] : [];
  }

  /** Hand-set escape hatch: a row with Status = Ignore is never written to by any sync. */
  protected function is_ignored($row) {
    return 'Ignore' === ct_notion_read_status($this->prop($row, CT_NOTION_PROP_ROW_STATUS));
  }

  /**
   * Term names for one taxonomy, sorted so the diff against Notion is order-insensitive.
   *
   * @return string[]
   */
  protected function term_names($post_id, $taxonomy) {
    $terms = get_the_terms($post_id, $taxonomy);

    if (is_wp_error($terms) || ! $terms) {
      return [];
    }

    $names = wp_list_pluck($terms, 'name');
    sort($names);

    return $names;
  }

  /** Case- and whitespace-insensitive, so "Join  Our Lists" matches "Join Our Lists". */
  protected function normalise($text) {
    return trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $text)));
  }

  protected function trim_col($text) {
    return mb_strlen($text) > 45 ? mb_substr($text, 0, 42) . '...' : $text;
  }
}
