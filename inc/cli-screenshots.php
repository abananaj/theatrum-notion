<?php

/**
 * `wp notion screenshots status|sync|verify` — fills the desktop/tablet/mobile file
 * properties on existing Notion rows from theatrum-design audit captures.
 *
 * Unlike the post/pattern/template syncs this never creates or retypes a Notion row - it
 * only attaches files to rows that already match. The contract with theatrum-design's audit/ is
 * manifest.json plus the PNGs on disk; this file reads that folder and knows nothing else
 * about how it was produced.
 *
 * Idempotency is the uploaded filename itself: "<capture-basename>.<hash8>.jpg", where hash8
 * is the first 8 hex chars of the source PNG's md5. Same content -> same filename -> the diff
 * (via CT_Notion_Field_Map::field_matches(), same as every other property) reports no change.
 * A re-captured screenshot gets a new hash and re-uploads automatically. No ledger files.
 */

if ( ! defined('WP_CLI') || ! WP_CLI) {
  return;
}

class CT_Notion_Screenshots_Command
{
  use CT_Notion_Field_Map;

  // Viewport key (matches theatrum-design/audit/config.json and capture filenames) -> the
  // Notion property it fills. These are deliberately not wp_-prefixed: they belong to this
  // sync, not to the wp_posts mirror.
  const BREAKPOINT_PROPS = [
    '1_desktop' => 'desktop',
    '2_tablet'  => 'tablet',
    '3_mobile'  => 'mobile',
  ];

  const KINDS = ['page', 'pattern', 'template'];

  // Notion's single-part upload cap is 20 MiB; leave headroom.
  const MAX_UPLOAD = 19 * 1024 * 1024;

  // Required by the trait; this command diffs one property at a time via encode_field()/
  // read_field()/field_matches() directly rather than the map-driven full-row diff.
  protected function field_map() {
    return [];
  }

  protected function type_value() {
    return '';
  }

  /**
   * Report drift between captures on disk and the desktop/tablet/mobile file properties.
   * Writes nothing.
   *
   * ## OPTIONS
   *
   * [--kind=<kind>]
   * : page, pattern or template. Default: all three.
   *
   * [--breakpoint=<breakpoint>]
   * : 1_desktop, 2_tablet or 3_mobile. Default: all three.
   *
   * [--run=<name>]
   * : Run folder under .audit/breakpoints. Default: today's, same naming as `wp audit`.
   *
   * ## EXAMPLES
   *
   *     wp notion screenshots status
   *     wp notion screenshots status --kind=page --breakpoint=1_desktop
   *
   * @when after_wp_load
   */
  public function status($args, $assoc_args) {
    $run_dir  = $this->run_dir($assoc_args);
    $manifest = $this->manifest($run_dir);

    foreach ($this->kinds($assoc_args) as $kind) {
      foreach ($this->breakpoints($assoc_args) as $bp) {
        $this->report_one($run_dir, $manifest, $kind, $bp, false);
      }
    }
  }

  /**
   * Upload pending captures and attach them to their matching Notion rows.
   *
   * ## OPTIONS
   *
   * [--kind=<kind>]
   * : page, pattern or template. Default: all three.
   *
   * [--breakpoint=<breakpoint>]
   * : 1_desktop, 2_tablet or 3_mobile. Default: all three.
   *
   * [--run=<name>]
   * : Run folder under .audit/breakpoints. Default: today's, same naming as `wp audit`.
   *
   * [--limit=<n>]
   * : Only process the first N pending rows, across the requested kinds/breakpoints.
   *
   * [--force]
   * : Re-upload and re-attach even where the filename already matches.
   *
   * [--dry-run]
   * : Report what would upload without writing anything.
   *
   * ## EXAMPLES
   *
   *     wp notion screenshots sync --kind=page --breakpoint=1_desktop --limit=1
   *     wp notion screenshots sync --dry-run
   *     wp notion screenshots sync --force
   *
   * @when after_wp_load
   */
  public function sync($args, $assoc_args) {
    $run_dir  = $this->run_dir($assoc_args);
    $manifest = $this->manifest($run_dir);
    $dry_run  = ! empty($assoc_args['dry-run']);
    $force    = ! empty($assoc_args['force']);
    $limit    = isset($assoc_args['limit']) ? (int) $assoc_args['limit'] : 0;

    $jobs       = [];
    $no_capture = 0;
    $no_row     = 0;
    $unchanged  = 0;
    $ignored    = 0;

    foreach ($this->kinds($assoc_args) as $kind) {
      foreach ($this->breakpoints($assoc_args) as $bp) {
        $prop = self::BREAKPOINT_PROPS[$bp];

        foreach ($this->build_report($run_dir, $manifest, $kind, $bp) as $r) {
          if ('matched' !== $r['status']) {
            if ('no_row' === $r['status'] || 'no_capture_no_row' === $r['status']) {
              $no_row++;
            }
            if ('no_capture' === $r['status'] || 'no_capture_no_row' === $r['status']) {
              $no_capture++;
            }
            continue;
          }

          $row = $r['rows'][0];

          if ($this->is_ignored($row)) {
            $ignored++;
            continue;
          }

          $current = $this->read_field($row, $prop, 'files');
          $changed = ! $this->field_matches('files', $current, ['filename' => $r['filename']]);

          if ( ! $force && ! $changed) {
            $unchanged++;
            continue;
          }

          $jobs[] = array_merge($r, ['kind' => $kind, 'bp' => $bp, 'prop' => $prop, 'row' => $row]);
        }
      }
    }

    if ($limit > 0 && count($jobs) > $limit) {
      $jobs = array_slice($jobs, 0, $limit);
    }

    $written = 0;
    $failed  = 0;

    foreach ($jobs as $job) {
      $label = sprintf('%-8s %-7s %s', $job['kind'], $job['prop'], $this->base_name($job['entry']));

      if ($dry_run) {
        WP_CLI::log(sprintf('%-6s %s -> %s', 'WOULD', $label, $job['filename']));
        $written++;
        continue;
      }

      $result = $this->upload_and_attach($job);
      if (is_wp_error($result)) {
        WP_CLI::warning(sprintf('%-6s %s - %s', 'FAIL', $label, $result->get_error_message()));
        $failed++;
        continue;
      }

      WP_CLI::log(sprintf('%-6s %s -> %s', 'WRITE', $label, $job['filename']));
      $written++;
    }

    $summary = sprintf(
      '%d written, %d unchanged, %d ignored (Status=Ignore), %d failed. %d no capture on disk, %d no Notion row.',
      $written,
      $unchanged,
      $ignored,
      $failed,
      $no_capture,
      $no_row
    );

    if ($failed) {
      WP_CLI::warning($summary);
      WP_CLI::halt(1);
    }

    WP_CLI::success($dry_run ? 'Dry run: ' . $summary : $summary);
  }

  /**
   * Independent re-read of Notion, compared against what's on disk right now. Same report as
   * `status` - there is no local ledger to go stale, so this is `status` under another name,
   * kept as its own command because "did the sync actually take" is a distinct question worth
   * asking explicitly after a run.
   *
   * ## OPTIONS
   *
   * [--kind=<kind>]
   * : page, pattern or template. Default: all three.
   *
   * [--breakpoint=<breakpoint>]
   * : 1_desktop, 2_tablet or 3_mobile. Default: all three.
   *
   * [--run=<name>]
   * : Run folder under .audit/breakpoints. Default: today's, same naming as `wp audit`.
   *
   * ## EXAMPLES
   *
   *     wp notion screenshots verify --kind=page --breakpoint=1_desktop
   *
   * @when after_wp_load
   */
  public function verify($args, $assoc_args) {
    $run_dir  = $this->run_dir($assoc_args);
    $manifest = $this->manifest($run_dir);

    foreach ($this->kinds($assoc_args) as $kind) {
      foreach ($this->breakpoints($assoc_args) as $bp) {
        $this->report_one($run_dir, $manifest, $kind, $bp, true);
      }
    }
  }

  /** Shared status/verify report for one kind+breakpoint pair. */
  private function report_one($run_dir, $manifest, $kind, $bp, $is_verify) {
    $prop   = self::BREAKPOINT_PROPS[$bp];
    $report = $this->build_report($run_dir, $manifest, $kind, $bp);

    $filled      = 0;
    $pending     = 0;
    $no_capture  = 0;
    $no_row      = 0;
    $duplicates  = 0;
    $ignored     = 0;

    foreach ($report as $r) {
      if (count($r['rows']) > 1) {
        $duplicates++;
      }

      switch ($r['status']) {
        case 'matched':
          if ($this->is_ignored($r['rows'][0])) {
            $ignored++;
            break;
          }

          $current = $this->read_field($r['rows'][0], $prop, 'files');
          if ($this->field_matches('files', $current, ['filename' => $r['filename']])) {
            $filled++;
          } else {
            $pending++;
          }
          break;
        case 'no_row':
          $no_row++;
          break;
        case 'no_capture':
          $no_capture++;
          break;
        case 'no_capture_no_row':
          $no_capture++;
          $no_row++;
          break;
      }
    }

    WP_CLI::log('');
    WP_CLI::log(sprintf('--- %s %s %s @ %s (run %s) ---', $is_verify ? 'verify' : 'status', $kind, $prop, $bp, basename($run_dir)));
    WP_CLI::log(sprintf('Manifest entries          %d', count($report)));
    WP_CLI::log(sprintf('  carrying a file          %d', $filled));
    WP_CLI::log(sprintf('  pending upload           %d', $pending));
    WP_CLI::log(sprintf('  no capture on disk       %d', $no_capture));
    WP_CLI::log(sprintf('  no Notion row            %d', $no_row));
    WP_CLI::log(sprintf('  duplicate rows           %d', $duplicates));
    WP_CLI::log(sprintf('  Status=Ignore            %d (sync leaves these alone)', $ignored));

    WP_CLI::success(sprintf('%s/%s %s @ %s carry a file. %d ignored (Status=Ignore).', $filled, count($report), $kind, $prop, $ignored));
  }

  /**
   * One entry per manifest row matching this kind, joined to its Notion row and capture file.
   *
   * @return array{entry:array,rows:array[],png:?string,filename:?string,status:string}[]
   */
  private function build_report($run_dir, $manifest, $kind, $bp) {
    $manifest_kinds = 'pattern' === $kind ? ['pattern', 'archived'] : [$kind];

    $entries = array_values(array_filter($manifest, function ($e) use ($manifest_kinds) {
      return in_array($e['kind'], $manifest_kinds, true);
    }));

    [$by_id, $by_name] = $this->notion_index($kind);

    $report = [];

    foreach ($entries as $entry) {
      $png = $this->find_capture($run_dir, $entry, $bp);

      if ('template' === $kind) {
        $file_map = $this->template_file_map();
        $name     = isset($file_map[$entry['slug']]) ? $file_map[$entry['slug']] : $entry['slug'];
        $rows     = isset($by_name[$name]) ? $by_name[$name] : [];
      } else {
        $rows = isset($by_id[(int) $entry['id']]) ? $by_id[(int) $entry['id']] : [];
      }

      if ( ! $png && ! $rows) {
        $report[] = ['entry' => $entry, 'rows' => [], 'png' => null, 'filename' => null, 'status' => 'no_capture_no_row'];
        continue;
      }

      if ( ! $png) {
        $report[] = ['entry' => $entry, 'rows' => $rows, 'png' => null, 'filename' => null, 'status' => 'no_capture'];
        continue;
      }

      if ( ! $rows) {
        $report[] = ['entry' => $entry, 'rows' => [], 'png' => $png, 'filename' => null, 'status' => 'no_row'];
        continue;
      }

      $hash     = substr(md5_file($png), 0, 8);
      $filename = pathinfo($png, PATHINFO_FILENAME) . '.' . $hash . '.jpg';

      $report[] = ['entry' => $entry, 'rows' => $rows, 'png' => $png, 'filename' => $filename, 'status' => 'matched'];
    }

    return $report;
  }

  /** @return array{0:array<int,array[]>,1:array<string,array[]>} wp_post_id => rows, wp_post_name => rows. */
  private function notion_index($kind) {
    $db_id = ct_notion_database_id();
    if (is_wp_error($db_id)) {
      WP_CLI::error($db_id->get_error_message());
    }

    $rows = ct_notion_query_all_rows($db_id);
    if (is_wp_error($rows)) {
      WP_CLI::error($rows->get_error_message());
    }

    $by_id   = [];
    $by_name = [];

    foreach ($rows as $row) {
      if (ct_notion_read_select($this->prop($row, CT_NOTION_PROP_TYPE)) !== $kind) {
        continue;
      }

      $id = ct_notion_read_number($this->prop($row, CT_NOTION_PROP_ID));
      if (null !== $id) {
        $by_id[(int) $id][] = $row;
      }

      // Exact match: build_index() in cli-templates.php sets wp_post_name to the bare
      // filename (basename($path, '.html')), with no normalisation on either side.
      $name = ct_notion_read_plain($this->prop($row, CT_NOTION_PROP_SLUG));
      if ('' !== $name) {
        $by_name[$name][] = $row;
      }
    }

    return [$by_id, $by_name];
  }

  /** Templates are named by slug alone; pages and patterns carry their post ID too. */
  private function base_name($entry) {
    return 'template' === $entry['kind'] ? $entry['slug'] : $entry['slug'] . '_' . $entry['id'];
  }

  /** First capture file that exists across the entry's dirs, or null. */
  private function find_capture($run_dir, $entry, $bp) {
    $base = $this->base_name($entry);

    foreach ((array) $entry['dirs'] as $dir) {
      $path = $run_dir . '/' . $dir . '/' . $base . '_' . $bp . '.png';
      if (file_exists($path)) {
        return $path;
      }
    }

    return null;
  }

  /**
   * Re-encode PNG -> JPEG q85, reusing a sibling .jpg newer than the source PNG (the escape
   * hatch for outliers too large to decode within memory_limit - pre-generate that one file
   * with sharp or any other tool and this will pick it up untouched).
   *
   * @return string|WP_Error Path to the JPEG.
   */
  private function prepare_jpeg($png_path) {
    $jpg_path = preg_replace('/\.png$/i', '.jpg', $png_path);

    if (file_exists($jpg_path) && filemtime($jpg_path) >= filemtime($png_path)) {
      return $jpg_path;
    }

    if (function_exists('wp_raise_memory_limit')) {
      wp_raise_memory_limit('image');
    }

    // wp_get_image_editor() decoding an oversized PNG (past-productions_3782 is ~1440x48544,
    // roughly 280MB as raw pixels) can hit a hard PHP fatal that no try/catch stops. Refuse
    // before that happens and report one failed row instead of aborting the whole run.
    $dimensions = getimagesize($png_path);
    if ($dimensions) {
      $decoded_bytes = $dimensions[0] * $dimensions[1] * 4;
      $limit_str     = ini_get('memory_limit');
      $limit_bytes   = function_exists('wp_convert_hr_to_bytes') ? wp_convert_hr_to_bytes($limit_str) : -1;

      if ($limit_bytes > 0 && $decoded_bytes * 2 > $limit_bytes) {
        return new WP_Error(
          'ct_notion_too_large_to_decode',
          sprintf(
            '%s is %dx%d (~%s to decode) - over the %s memory_limit. Pre-generate %s next to it (e.g. with sharp) and re-run.',
            basename($png_path),
            $dimensions[0],
            $dimensions[1],
            size_format($decoded_bytes),
            $limit_str,
            basename($jpg_path)
          )
        );
      }
    }

    $editor = wp_get_image_editor($png_path);
    if (is_wp_error($editor)) {
      return $editor;
    }

    $editor->set_quality(85);
    $saved = $editor->save($jpg_path, 'image/jpeg');
    if (is_wp_error($saved)) {
      return $saved;
    }

    return $jpg_path;
  }

  /** Prepares the JPEG, uploads it and attaches it to the matched row. */
  private function upload_and_attach($job) {
    $jpg = $this->prepare_jpeg($job['png']);
    if (is_wp_error($jpg)) {
      return $jpg;
    }

    if (filesize($jpg) > self::MAX_UPLOAD) {
      return new WP_Error(
        'ct_notion_too_large',
        sprintf('%s is %s, over the %s cap.', basename($jpg), size_format(filesize($jpg)), size_format(self::MAX_UPLOAD))
      );
    }

    $upload = ct_notion_create_file_upload($job['filename'], 'image/jpeg');
    if (is_wp_error($upload)) {
      return $upload;
    }

    $sent = ct_notion_send_file_bytes($upload['upload_url'], $jpg, $job['filename'], 'image/jpeg');
    if (is_wp_error($sent)) {
      return $sent;
    }

    $encoded = $this->encode_field('files', ['upload_id' => $upload['id'], 'filename' => $job['filename']]);
    $result  = ct_notion_update_page($job['row']['id'], [$job['prop'] => $encoded]);
    if (is_wp_error($result)) {
      return $result;
    }

    return true;
  }

  /** --kind, comma-separated or omitted for all three. */
  private function kinds($assoc_args) {
    if (empty($assoc_args['kind']) || 'all' === $assoc_args['kind']) {
      return self::KINDS;
    }

    $requested = array_map('trim', explode(',', (string) $assoc_args['kind']));
    $unknown   = array_diff($requested, self::KINDS);

    if ($unknown) {
      WP_CLI::error(sprintf('Unknown --kind "%s". Expected one of: %s.', implode(',', $unknown), implode(', ', self::KINDS)));
    }

    return $requested;
  }

  /** --breakpoint, comma-separated or omitted for all three. */
  private function breakpoints($assoc_args) {
    if (empty($assoc_args['breakpoint']) || 'all' === $assoc_args['breakpoint']) {
      return array_keys(self::BREAKPOINT_PROPS);
    }

    $requested = array_map('trim', explode(',', (string) $assoc_args['breakpoint']));
    $unknown   = array_diff($requested, array_keys(self::BREAKPOINT_PROPS));

    if ($unknown) {
      WP_CLI::error(sprintf('Unknown --breakpoint "%s". Expected one of: %s.', implode(',', $unknown), implode(', ', array_keys(self::BREAKPOINT_PROPS))));
    }

    return $requested;
  }

  /** Resolves --run to an absolute, existing directory. Never creates one - that is `wp audit`'s job. */
  private function run_dir($assoc_args) {
    $name = isset($assoc_args['run']) ? (string) $assoc_args['run'] : $this->default_run_name();
    $base = defined('THEATRUM_AUDIT_OUTPUT') ? untrailingslashit(THEATRUM_AUDIT_OUTPUT) : untrailingslashit(ABSPATH) . '/.audit/breakpoints';
    $dir  = $base . '/' . $name;

    if ( ! is_dir($dir)) {
      $available = $this->list_runs($base);
      WP_CLI::error(sprintf(
        'No run folder at %s.%s Pass --run=<name>, or capture one first with `wp audit run`.',
        $dir,
        $available ? ' Available: ' . implode(', ', $available) . '.' : ''
      ));
    }

    return $dir;
  }

  private function list_runs($base) {
    if ( ! is_dir($base)) {
      return [];
    }

    return array_values(array_filter(scandir($base), function ($name) use ($base) {
      return '' !== $name && '.' !== $name[0] && is_dir($base . '/' . $name);
    }));
  }

  /** theatrum-design's audit/config.json - read-only, for the two things it defines that
   * this sync needs to agree with: the run-folder naming and the template name/file aliases. */
  private function breakpoints_config() {
    static $config = null;

    if (null !== $config) {
      return $config;
    }

    $path = defined('THEATRUM_AUDIT_DIR')
      ? untrailingslashit(THEATRUM_AUDIT_DIR) . '/config.json'
      : untrailingslashit(WP_PLUGIN_DIR) . '/theatrum-design/audit/config.json';

    $decoded = file_exists($path) ? json_decode(file_get_contents($path), true) : null;
    $config  = is_array($decoded) ? $decoded : [];

    return $config;
  }

  /** Same "sept5" naming as CT_Audit_Command::today(). */
  private function default_run_name() {
    $months = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sept', 'oct', 'nov', 'dec'];
    $config = $this->breakpoints_config();

    if ( ! empty($config['runMonths'])) {
      $months = $config['runMonths'];
    }

    $index = (int) current_time('n') - 1;
    $month = isset($months[$index]) ? $months[$index] : strtolower(current_time('M'));

    return $month . (int) current_time('j');
  }

  /**
   * A fixed template entry's manifest slug (its capture identity, e.g. "archive-press") can
   * differ from the theme file it actually renders (config.json's per-entry "file" override,
   * e.g. "archive") - two capture identities are allowed to share one underlying template.
   * Notion's wp_post_name always holds the real file, so the join needs this alias resolved.
   *
   * @return array<string,string> manifest slug => real template file slug.
   */
  private function template_file_map() {
    $config  = $this->breakpoints_config();
    $entries = isset($config['presets']['template']['entries']) ? $config['presets']['template']['entries'] : [];
    $map     = [];

    foreach ($entries as $spec) {
      if (isset($spec['name'], $spec['file'])) {
        $map[$spec['name']] = $spec['file'];
      }
    }

    return $map;
  }

  private function manifest($run_dir) {
    $path = $run_dir . '/manifest.json';

    if ( ! file_exists($path)) {
      WP_CLI::error(sprintf('No manifest.json in %s. Run `wp audit manifest` first.', $run_dir));
    }

    $decoded = json_decode(file_get_contents($path), true);
    if ( ! is_array($decoded)) {
      WP_CLI::error(sprintf('%s is not valid JSON.', $path));
    }

    return $decoded;
  }
}

WP_CLI::add_command('notion screenshots', 'CT_Notion_Screenshots_Command');
