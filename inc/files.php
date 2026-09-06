<?php

/**
 * File-upload support: the one Notion capability ct_notion_request() cannot carry, because it
 * always sends JSON. Screenshot sync (inc/cli-screenshots.php) is the only caller.
 */

// Exit if accessed directly
if ( ! defined('ABSPATH')) {
  exit;
}

/**
 * Reserves an upload slot. Valid roughly an hour, so no need to race a sync run.
 *
 * @return array{id:string,upload_url:string}|WP_Error
 */
function ct_notion_create_file_upload($filename, $content_type) {
  return ct_notion_request('POST', '/file_uploads', [
    'filename'     => $filename,
    'content_type' => $content_type,
  ]);
}

/**
 * Sends the file's bytes to an upload_url from ct_notion_create_file_upload(). This is the one
 * Notion call that cannot go through ct_notion_request() - it needs a multipart body instead of
 * JSON, so it builds the request by hand and calls wp_remote_post() directly.
 *
 * @return true|WP_Error
 */
function ct_notion_send_file_bytes($upload_url, $path, $filename, $content_type) {
  $config = ct_notion_config();
  if (is_wp_error($config)) {
    return $config;
  }

  $bytes = file_get_contents($path);
  if (false === $bytes) {
    return new WP_Error('ct_notion_read_failed', sprintf('Could not read %s.', $path));
  }

  $boundary = 'ct-notion-' . wp_generate_password(24, false);

  $body  = "--{$boundary}\r\n";
  $body .= "Content-Disposition: form-data; name=\"file\"; filename=\"{$filename}\"\r\n";
  $body .= "Content-Type: {$content_type}\r\n\r\n";
  $body .= $bytes;
  $body .= "\r\n--{$boundary}--\r\n";

  $response = wp_remote_post($upload_url, [
    'method'  => 'POST',
    'timeout' => 30,
    'headers' => [
      'Authorization'  => 'Bearer ' . $config['token'],
      'Notion-Version' => CT_NOTION_VERSION,
      'Content-Type'   => 'multipart/form-data; boundary=' . $boundary,
    ],
    'body'    => $body,
  ]);

  if (is_wp_error($response)) {
    return $response;
  }

  $code    = (int) wp_remote_retrieve_response_code($response);
  $decoded = json_decode(wp_remote_retrieve_body($response), true);

  if ($code < 200 || $code >= 300) {
    return new WP_Error(
      'ct_notion_upload_http_' . $code,
      sprintf('Upload of %s -> HTTP %d [%s] %s', $filename, $code, isset($decoded['code']) ? $decoded['code'] : '-', isset($decoded['message']) ? $decoded['message'] : 'unknown error')
    );
  }

  $status = isset($decoded['status']) ? $decoded['status'] : '';
  if ('uploaded' !== $status) {
    return new WP_Error('ct_notion_upload_status', sprintf('Upload of %s reported status "%s", not "uploaded".', $filename, $status));
  }

  return true;
}

/** Mirrors ct_notion_prop_multi_select() etc. Replaces whatever the property already held. */
function ct_notion_prop_files($upload_id, $filename) {
  return ['files' => [[
    'type'        => 'file_upload',
    'file_upload' => ['id' => $upload_id],
    'name'        => $filename,
  ]]];
}

/** Mirrors ct_notion_read_multi_select(): the attached filenames, sorted. */
function ct_notion_read_files($prop) {
  $names = [];

  if (isset($prop['files']) && is_array($prop['files'])) {
    foreach ($prop['files'] as $file) {
      if (isset($file['name'])) {
        $names[] = (string) $file['name'];
      }
    }
  }

  sort($names);

  return $names;
}
