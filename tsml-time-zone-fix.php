<?php
/**
 * Plugin Name: Time Zone Fix
 * Description: Administrator-only local TSML timezone reports, corrections, and optional scheduling.
 * Version: 1.2.1
 * License: GPL-2.0-or-later
 * Requires at least: 5.7
 * Requires PHP: 7.4
 *
 * DEPENDENCIES / INTERFACES:
 * - WordPress 5.7+ (wp_after_insert_post, added/updated/deleted_post_meta,
 *   shutdown, Options/Transients APIs, wp_date/wp_timezone, and WP-Cron APIs
 *   with WP_Error support). PHP 7.4+ with JSON and binary pack/unpack.
 * - Active 12 Step Meeting List (TSML); tested against 3.19.22. Requires
 *   tsml_meeting/tsml_location post types; post_parent location associations;
 *   latitude, longitude, timezone, formatted_address and data_source metadata;
 *   tsml_cache_rebuild() and the tsml_cache_writable global.
 * - Administrator role plus manage_options and TSML Meetings access for UI
 *   and settings. Automation is authorized by the administrator enabling it.
 * - Administrator-uploaded GeoJSON boundary files are REQUIRED. Uses the
 *   WordPress uploads directory (wp_upload_dir/wp_mkdir_p), PHP upload/file
 *   APIs, and a per-file compact lookup cache. No HTTP service/API key used.
 * - Optional ownership filter: tsmltzf_location_is_locally_managed(bool,
 *   location_id, association_array). Return false to exclude a location.
 *
 * CODE SNIPPETS: paste this file WITHOUT the opening <?php line. Select
 * "Run everywhere" so WP-Cron can execute it. Do not activate a second copy.
 * Alternatively, install the supplied plugin ZIP (no snippet needed).
 *
 * Only location "timezone" metadata is changed by correction operations.
 * Reports also store a temporary, administrator-specific preview. Scheduling
 * stores its own options/events. A bounded history records corrections.
 * No global TSML/WordPress timezone is changed.
 *
 * GEODATA: Download timezone-geojson.zip from
 * https://www.geoapify.com/data-share/timezones/ and extract it locally.
 * Upload the individual .geojson files needed; do not upload the ZIP or
 * timezone-info.json. GeoJSON Feature/FeatureCollection with tzid properties
 * and Polygon/MultiPolygon geometries are supported, including holes and
 * antimeridian crossings. Files are tested in upload order; first match wins.
 * No embedded boundaries or fallback. No correction/report/automation runs
 * until at least one uploaded, validated file is present and readable.
 * Data licensing/attribution remains with its source; Geoapify boundaries
 * derive from OpenStreetMap/Timezone Boundary Builder under ODbL 1.0.
 */

if (!defined('ABSPATH')) {
    return;
}

// A conditional class declaration also prevents duplicate snippet copies.
if (!class_exists('TSML_Time_Zone_Fix', false)) {
final class TSML_Time_Zone_Fix {
    const PAGE = 'tsml-time-zone-fix';
    // Retain existing schedule/storage identifiers for in-place upgrades.
    const HOOK = 'a26_tsml_timezone_fix_run';
    const CONFIG = 'a26_tsml_timezone_fix_schedule';
    const LAST = 'a26_tsml_timezone_fix_last_run';
    const LOCK = 'a26_tsml_timezone_fix_lock';
    const SAVE_CONFIG = 'tsmltzf_save_correction';
    const SAVE_LAST = 'tsmltzf_last_save_correction';
    const RETRY_HOOK = 'tsmltzf_retry_save_correction';
    const HISTORY = 'tsmltzf_history';
    const HISTORY_LIMIT = 500;
    const GEODATA = 'tsmltzf_geodata_files';
    const MAX_FILE_BYTES = 8388608; // 8 MiB per original GeoJSON file.
    const MAX_BATCH_BYTES = 33554432; // 32 MiB per upload request.
    const MAX_CACHE_BYTES = 8388608;
    const EAST = 'America/Kentucky/Louisville';
    const CENTRAL = 'America/Chicago';
    const STATUSES = array('publish', 'draft', 'pending', 'private', 'future');
    private static $queued = array();
    private static $dirty_meetings = array();
    private static $running = false;
    private static $listening = false;
    private static $geometry_cache = array();
    private static $geometry_cache_bytes = 0;

    public static function boot() {
        add_action('admin_menu', array(__CLASS__, 'menu'), 9999);
        add_action('admin_post_tsmltzf_action', array(__CLASS__, 'handle'));
        add_action(self::HOOK, array(__CLASS__, 'cron'), 10, 1);
        add_action('init', array(__CLASS__, 'register_save_hooks'), 100);
        add_action(self::RETRY_HOOK, array(__CLASS__, 'retry_save'), 10, 1);
        if (did_action('init')) {
            self::register_save_hooks();
        }
        // This works for the plugin form; Code Snippets users disable the
        // checkbox BEFORE deactivating the snippet (see the instructions).
        register_deactivation_hook(__FILE__, array(__CLASS__, 'deactivate'));
    }

    /** Verify activation as well as the actual runtime API and post types. */
    public static function ready() {
        if (!function_exists('is_plugin_active')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        global $wp_version;
        return version_compare(PHP_VERSION, '7.4', '>=')
            && version_compare($wp_version, '5.7', '>=')
            && is_plugin_active('12-step-meeting-list/12-step-meeting-list.php')
            && function_exists('tsml_cache_rebuild')
            && post_type_exists('tsml_meeting') && post_type_exists('tsml_location');
    }

    /** A delegated editor with manage_options alone is NOT an administrator. */
    private static function administrator($user_id) {
        $user = get_userdata($user_id);
        return $user && user_can($user, 'manage_options')
            && (in_array('administrator', $user->roles, true)
                || (is_multisite() && is_super_admin($user_id)));
    }

    public static function allowed($user_id = 0) {
        $user_id = $user_id ?: get_current_user_id();
        if (!self::administrator($user_id) || !self::ready()) {
            return false;
        }
        $type = get_post_type_object('tsml_meeting');
        return $type && $type->show_ui && $type->show_in_menu
            && user_can($user_id, $type->cap->edit_posts);
    }

    public static function menu() {
        global $menu;
        if (!self::allowed()) {
            return;
        }
        // Require the real TSML Meetings menu, not merely a matching role.
        foreach ((array) $menu as $item) {
            if (isset($item[2]) && $item[2] === 'edit.php?post_type=tsml_meeting'
                && current_user_can($item[1])) {
                add_submenu_page($item[2], 'Time Zone Fix', 'Time Zone Fix',
                    'manage_options', self::PAGE, array(__CLASS__, 'page'));
                break;
            }
        }
    }

    /** Files live in a dedicated uploads subdirectory. Only generated IDs,
     * never submitted paths or original filenames, identify disk files. */
    private static function geodata_dir($create = false) {
        $uploads = wp_upload_dir(null, false);
        if (!empty($uploads['error']) || empty($uploads['basedir'])) {
            return new WP_Error('storage', 'The WordPress uploads directory is unavailable.');
        }
        $dir = rtrim($uploads['basedir'], '/\\') . '/tsml-time-zone-fix-geodata';
        if ($create && !wp_mkdir_p($dir)) {
            return new WP_Error('storage', 'Could not create the time zone geodata directory.');
        }
        return $dir;
    }

    private static function geodata_path($id, $suffix) {
        if (!is_string($id) || !preg_match('/^[a-z0-9-]{1,64}$/D', $id)) { return false; }
        $dir = self::geodata_dir();
        return is_wp_error($dir) ? false : $dir . '/' . $id . $suffix;
    }

    public static function geodata_files($include_missing = false) {
        $registry = get_option(self::GEODATA, array());
        if (!is_array($registry)) { return array(); }
        $files = array();
        foreach ($registry as $id => $file) {
            if (!is_array($file) || empty($file['bounds']) || empty($file['zones']) || empty($file['hash'])) { continue; }
            $original = self::geodata_path($id, '.geojson');
            $compiled = self::geodata_path($id, '.lookup.json');
            if (!$original || !$compiled) { continue; }
            clearstatcache(true, $original); clearstatcache(true, $compiled);
            $file['available'] = is_readable($original) && is_readable($compiled)
                && filesize($original) > 0 && filesize($compiled) > 0;
            if ($file['available'] || $include_missing) { $files[$id] = $file; }
        }
        return $files;
    }

    public static function has_geodata() { return (bool) self::geodata_files(); }

    private static function require_geodata() {
        if (!self::has_geodata()) {
            throw new RuntimeException('Upload at least one valid time zone geodata file before using reports or corrections.');
        }
    }

    private static function geodata_revision() {
        $revision = array();
        foreach (self::geodata_files() as $id => $file) { $revision[] = array($id, $file['hash']); }
        return hash('sha256', wp_json_encode($revision));
    }

    /** Pure GeoJSON validation/compilation. Compact binary coordinate strings
     * preserve double precision while avoiding large nested PHP point arrays
     * during repeated lookups. Each uploaded file keeps its own cache file. */
    public static function validate_geodata($json) {
        try {
            $data = json_decode($json, true, 24);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
                throw new RuntimeException('Invalid GeoJSON JSON content.');
            }
            $type = isset($data['type']) ? $data['type'] : '';
            if ($type === 'Feature') { $features = array($data); }
            elseif ($type === 'FeatureCollection' && isset($data['features']) && is_array($data['features'])) { $features = $data['features']; }
            else { throw new RuntimeException('Use a GeoJSON Feature or FeatureCollection with timezone tzid properties.'); }
            if (!$features || count($features) > 2048) { throw new RuntimeException('The file must contain between 1 and 2048 features.'); }
            $polygons = array(); $points = 0;
            foreach ($features as $feature) {
                if (!is_array($feature) || !isset($feature['type']) || $feature['type'] !== 'Feature'
                    || empty($feature['properties']['tzid']) || !is_string($feature['properties']['tzid'])) {
                    throw new RuntimeException('Every feature must specify properties.tzid as an IANA time zone identifier.');
                }
                $zone = self::canonical($feature['properties']['tzid']);
                if (!$zone) { throw new RuntimeException('Unknown IANA time zone: ' . $feature['properties']['tzid']); }
                $geometry = isset($feature['geometry']) ? $feature['geometry'] : array();
                if (!is_array($geometry) || !isset($geometry['type']) || empty($geometry['coordinates']) || !is_array($geometry['coordinates'])) {
                    throw new RuntimeException('Missing Polygon/MultiPolygon coordinates.');
                }
                if ($geometry['type'] === 'Polygon') { $parts = array($geometry['coordinates']); }
                elseif ($geometry['type'] === 'MultiPolygon') { $parts = $geometry['coordinates']; }
                else { throw new RuntimeException('Only Polygon and MultiPolygon geometry is supported.'); }
                foreach ($parts as $part) {
                    if (!is_array($part) || !$part) { throw new RuntimeException('A polygon must contain an outer ring.'); }
                    $rings = array(); $bbox = null;
                    foreach ($part as $ring) {
                        $compiled = self::compile_ring($ring, $bbox ? ($bbox[0] + $bbox[2]) / 2 : null, $points);
                        $rings[] = $compiled['data'];
                        if ($bbox === null) { $bbox = $compiled['bbox']; }
                    }
                    $polygons[] = array('zone' => $zone, 'source_zone' => $feature['properties']['tzid'], 'bbox' => $bbox, 'rings' => $rings);
                    if (count($polygons) > 5000) { throw new RuntimeException('Too many polygons in one file.'); }
                }
            }
            if (!$polygons) { throw new RuntimeException('The file contains no usable timezone polygons.'); }
            return array('schema' => 'tsmltzf-geodata-1', 'polygons' => $polygons);
        } catch (Throwable $e) { return new WP_Error('geodata', $e->getMessage()); }
    }

    private static function compile_ring($ring, $align, &$points) {
        if (!is_array($ring) || count($ring) < 4) { throw new RuntimeException('Polygon rings need at least four closed positions.'); }
        $buffer = ''; $first = null; $previous = null; $bbox = array(INF, INF, -INF, -INF); $area = 0;
        foreach ($ring as $position) {
            if (++$points > 400000 || !is_array($position) || !isset($position[0], $position[1])
                || !(is_int($position[0]) || is_float($position[0])) || !(is_int($position[1]) || is_float($position[1]))) {
                throw new RuntimeException('Invalid coordinate positions or more than 400,000 positions in a file.');
            }
            $x = (float) $position[0]; $y = (float) $position[1];
            if (!is_finite($x) || !is_finite($y) || $x < -180 || $x > 180 || $y < -90 || $y > 90) {
                throw new RuntimeException('GeoJSON positions must be numeric longitude/latitude in valid ranges.');
            }
            if ($first === null) {
                $first_raw = array($x, $y);
                if ($align !== null) { $x += 360 * round(($align - $x) / 360); }
                $first = array($x, $y);
            } else {
                while ($x - $previous[0] > 180) { $x -= 360; }
                while ($x - $previous[0] < -180) { $x += 360; }
                $area += $previous[0] * $y - $x * $previous[1];
            }
            $bbox = array(min($bbox[0], $x), min($bbox[1], $y), max($bbox[2], $x), max($bbox[3], $y));
            $buffer .= pack('e2', $x, $y); // Little-endian IEEE 754 doubles.
            $previous = array($x, $y); $last_raw = array((float) $position[0], (float) $position[1]);
        }
        if ($last_raw !== $first_raw || abs($previous[0] - $first[0]) > 1.0e-9
            || abs($area) < 1.0e-12 || $bbox[2] - $bbox[0] > 360) {
            throw new RuntimeException('Polygon rings must be closed and non-degenerate.');
        }
        return array('data' => base64_encode($buffer), 'bbox' => $bbox);
    }

    /** Return longitude on this polygon's unwrapped branch, or false. */
    private static function in_bounds($x, $y, $bbox) {
        $x += 360 * round((($bbox[0] + $bbox[2]) / 2 - $x) / 360);
        return $x >= $bbox[0] && $x <= $bbox[2] && $y >= $bbox[1] && $y <= $bbox[3] ? $x : false;
    }

    private static function in_packed_ring($x, $y, $encoded) {
        $bytes = base64_decode($encoded, true); $length = strlen($bytes);
        if ($length < 64 || $length % 16) { return -1; }
        $last = unpack('ex/ey', $bytes, $length - 16); $inside = false;
        for ($offset = 0; $offset < $length; $offset += 16) {
            $point = unpack('ex/ey', $bytes, $offset);
            $ax = $last['x']; $ay = $last['y']; $bx = $point['x']; $by = $point['y'];
            $dx = $bx - $ax; $dy = $by - $ay;
            if (abs(($x - $ax) * $dy - ($y - $ay) * $dx) <= 1.0e-12
                && $x >= min($ax, $bx) - 1.0e-10 && $x <= max($ax, $bx) + 1.0e-10
                && $y >= min($ay, $by) - 1.0e-10 && $y <= max($ay, $by) + 1.0e-10) { return -1; }
            if (($ay > $y) !== ($by > $y) && $x < $ax + ($y - $ay) * $dx / $dy) { $inside = !$inside; }
            $last = $point;
        }
        return $inside ? 1 : 0;
    }

    private static function load_geodata($id, $file) {
        $key = $id . ':' . $file['hash'];
        if (isset(self::$geometry_cache[$key])) { return self::$geometry_cache[$key]; }
        $path = self::geodata_path($id, '.lookup.json');
        if (!$path || !is_readable($path) || filesize($path) > 20971520) {
            return new WP_Error('geodata', 'Uploaded geodata is unavailable: ' . $file['name']);
        }
        $json = file_get_contents($path);
        if ($json === false || hash('sha256', $json) !== $file['hash']) {
            return new WP_Error('geodata', 'Uploaded geodata failed its integrity check. Delete and upload again: ' . $file['name']);
        }
        $data = json_decode($json, true, 16);
        if (!is_array($data) || !isset($data['schema'], $data['polygons']) || $data['schema'] !== 'tsmltzf-geodata-1') {
            return new WP_Error('geodata', 'Uploaded geodata cache is invalid: ' . $file['name']);
        }
        if (strlen($json) <= self::MAX_CACHE_BYTES) {
            if (self::$geometry_cache_bytes + strlen($json) > self::MAX_CACHE_BYTES) {
                self::$geometry_cache = array(); self::$geometry_cache_bytes = 0;
            }
            self::$geometry_cache[$key] = $data; self::$geometry_cache_bytes += strlen($json);
        }
        return $data;
    }

    /** Called only for PHP-verified uploads by upload_geodata(). Tests can
     * invoke this private ingestion helper with isolated temporary fixtures. */
    private static function import_geodata($path, $name) {
        if (!is_file($path) || !is_readable($path)) { return new WP_Error('upload', 'Could not read the uploaded GeoJSON file.'); }
        $size = filesize($path);
        if (!$size || $size > self::MAX_FILE_BYTES) { return new WP_Error('upload', 'Each GeoJSON file must be nonempty and at most 8 MiB.'); }
        $limit = wp_convert_hr_to_bytes(ini_get('memory_limit'));
        if ($limit > 0 && memory_get_usage(true) + $size * 32 + 16777216 > $limit) {
            return new WP_Error('memory', 'This file exceeds the available PHP memory budget; increase the server memory limit or use a smaller geographic subset.');
        }
        $json = file_get_contents($path);
        if ($json === false) { return new WP_Error('upload', 'Could not read the uploaded file.'); }
        $source_hash = hash('sha256', $json);
        $registry = get_option(self::GEODATA, array());
        if (!is_array($registry)) { $registry = array(); }
        foreach ($registry as $file) {
            if (isset($file['source_hash']) && $file['source_hash'] === $source_hash) {
                return new WP_Error('duplicate', 'This exact geodata file is already uploaded.');
            }
        }
        if (count($registry) >= 512) { return new WP_Error('limit', 'A maximum of 512 geodata files is supported.'); }
        $data = self::validate_geodata($json);
        if (is_wp_error($data)) { return $data; }
        $dir = self::geodata_dir(true);
        if (is_wp_error($dir)) { return $dir; }
        $id = wp_generate_uuid4();
        $original = self::geodata_path($id, '.geojson'); $compiled = self::geodata_path($id, '.lookup.json');
        $packed = wp_json_encode($data);
        if (!is_string($packed) || strlen($packed) > 20971520) { return new WP_Error('size', 'Compiled geodata exceeds the supported file size.'); }
        if (file_put_contents($original, $json, LOCK_EX) !== strlen($json)
            || file_put_contents($compiled, $packed, LOCK_EX) !== strlen($packed)) {
            if (is_file($original)) { unlink($original); } if (is_file($compiled)) { unlink($compiled); }
            return new WP_Error('storage', 'Could not save the geodata files.');
        }
        $zones = array(); $bounds = array();
        foreach ($data['polygons'] as $polygon) { $zones[$polygon['source_zone']] = true; $bounds[] = $polygon['bbox']; }
        $registry[$id] = array('name' => sanitize_file_name($name), 'bytes' => $size, 'uploaded' => time(),
            'zones' => array_keys($zones), 'bounds' => $bounds, 'hash' => hash('sha256', $packed), 'source_hash' => $source_hash);
        if (!update_option(self::GEODATA, $registry, false)) {
            unlink($original); unlink($compiled);
            return new WP_Error('storage', 'Could not register the uploaded geodata file.');
        }
        self::$geometry_cache = array(); self::$geometry_cache_bytes = 0;
        return $id;
    }

    private static function upload_geodata() {
        $input = isset($_FILES['geo_files']) ? $_FILES['geo_files'] : array();
        if (empty($input['name']) || !is_array($input['name']) || count($input['name']) > 20) {
            return 'Select between 1 and 20 extracted GeoJSON files to upload.';
        }
        $verified = array(); $total = 0; $messages = array(); $added = 0;
        foreach ($input['name'] as $i => $name) {
            $tmp = isset($input['tmp_name'][$i]) ? $input['tmp_name'][$i] : '';
            $error = isset($input['error'][$i]) ? $input['error'][$i] : UPLOAD_ERR_NO_FILE;
            if (!is_string($name) || !is_string($tmp) || $error !== UPLOAD_ERR_OK || !is_uploaded_file($tmp)
                || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), array('geojson', 'json'), true)) {
                $messages[] = 'An upload failed or was not an extracted .geojson/.json file. Check server upload limits; ZIP files are not accepted.';
                continue;
            }
            $total += filesize($tmp); $verified[] = array($tmp, $name);
        }
        if ($total > self::MAX_BATCH_BYTES) { return 'The selected files exceed 32 MiB. Upload them in smaller batches.'; }
        foreach ($verified as $file) {
            $result = self::import_geodata($file[0], $file[1]);
            if (is_wp_error($result)) { $messages[] = sanitize_file_name($file[1]) . ': ' . $result->get_error_message(); }
            else { $added++; }
        }
        return sprintf('Geodata files added: %d. ', $added) . implode(' ', $messages);
    }

    private static function delete_geodata($id) {
        $registry = get_option(self::GEODATA, array());
        if (!is_string($id) || !is_array($registry) || !isset($registry[$id]) || !self::geodata_path($id, '.geojson')) {
            return 'The selected geodata file was not found.';
        }
        foreach (array('.geojson', '.lookup.json') as $suffix) {
            $path = self::geodata_path($id, $suffix);
            if (is_file($path) && !unlink($path)) { return 'Could not delete the geodata file. Check filesystem permissions and try again.'; }
        }
        unset($registry[$id]);
        if (!update_option(self::GEODATA, $registry, false)) { return 'Could not update the geodata file list. Try deleting the entry again.'; }
        self::$geometry_cache = array(); self::$geometry_cache_bytes = 0;
        if (!self::has_geodata()) {
            // Removing the last usable file also disarms both automations.
            self::save_automatic_setting(false); self::clear_events(); delete_option(self::CONFIG);
        }
        return 'Geodata file deleted. Generate a new report after any geodata changes.';
    }

    private static function geodata_section() {
        echo '<h2>Time Zone Geodata</h2>';
        echo '<p>These files let Time Zone Fix determine each meeting location\'s time zone from its coordinates. Add boundaries covering the locations your organization serves. Download <code>timezone-geojson.zip</code> from the <a href="https://www.geoapify.com/data-share/timezones/" target="_blank" rel="noopener noreferrer">Geoapify time zone download folder</a>, extract the ZIP on your computer, then upload the individual <code>.geojson</code> files you need. Do not upload the ZIP archive or <code>timezone-info.json</code>.</p>';
        echo '<p>You may select multiple files, such as <code>America__New_York.geojson</code> and <code>America__Chicago.geojson</code>. Files stay separate and are checked in the upload order shown below until a time zone is found. Locations outside all uploaded files are left unchanged and reported for manual review. No meeting data is sent to Geoapify.</p>';
        echo '<p>Upload every regional time zone file needed for your locations. Some states require multiple files even within the same broad time zone; for example, a separate <code>America__Kentucky__Louisville.geojson</code> file is provided. The report will identify locations outside your selected files.</p>';
        echo '<p>Each file must contain valid GeoJSON Polygon/MultiPolygon boundaries with an IANA identifier in <code>properties.tzid</code>. Limit: 8 MiB per file, 32 MiB per batch, and 20 files per request, also subject to your server\'s upload and memory limits. Coverage is determined entirely by your uploaded files; no embedded or global fallback is used.</p>';
        self::form_start('upload_geodata', true);
        echo '<p><label for="tsmltzf-geodata">Choose time zone GeoJSON files</label><br><input id="tsmltzf-geodata" type="file" name="geo_files[]" accept=".geojson,.json,application/geo+json,application/json" multiple required></p>';
        submit_button('Upload Geodata Files', 'secondary'); echo '</form>';
        $files = self::geodata_files(true);
        if (!$files) { echo '<p>No time zone geodata files have been uploaded.</p>'; }
        else {
            echo '<table class="widefat striped"><thead><tr><th>Lookup order</th><th>Uploaded file</th><th>Time zones</th><th>Bytes</th><th>Uploaded</th><th>Status</th><th>Action</th></tr></thead><tbody>';
            $order = 0;
            foreach ($files as $id => $file) {
                echo '<tr><td>' . esc_html(++$order) . '</td><td>' . esc_html($file['name']) . '</td><td>' . esc_html(implode(', ', $file['zones'])) . '</td><td>' . esc_html($file['bytes']) . '</td>';
                echo '<td>' . esc_html(wp_date('Y-m-d H:i T', $file['uploaded'])) . '</td><td>' . ($file['available'] ? 'Available' : 'Unavailable; delete and upload again') . '</td><td>';
                self::form_start('delete_geodata');
                echo '<input type="hidden" name="file_id" value="' . esc_attr($id) . '"><button class="button">Delete</button></form></td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<p>Adding or deleting a file invalidates old reports. Deleting the last available file disables both automatic correction options. Your existing correction history is retained.</p>';
        echo '<p><small>Geoapify packages boundaries derived from OpenStreetMap and Timezone Boundary Builder under <a href="https://opendatacommons.org/licenses/odbl/1-0/">ODbL 1.0</a>. Keep the source attribution and obtain updated files when time zone boundaries change.</small></p>';
    }

    /** Only an explicitly enabled, still-authorized setting installs the
     * save listeners. Meeting editors need not themselves be administrators:
     * they save through TSML's existing permissions; the enabling admin
     * authorizes this automatic policy, including background imports. */
    private static function save_enabled() {
        $config = get_option(self::SAVE_CONFIG);
        return self::has_geodata() && is_array($config) && !empty($config['enabled']) && !empty($config['user'])
            && self::allowed((int) $config['user']);
    }

    public static function register_save_hooks() {
        if (self::$listening || !self::save_enabled()) {
            return;
        }
        self::$listening = true;
        add_action('wp_after_insert_post', array(__CLASS__, 'post_saved'), 100, 4);
        foreach (array('added_post_meta', 'updated_post_meta', 'deleted_post_meta') as $hook) {
            add_action($hook, array(__CLASS__, 'meta_saved'), 100, 4);
        }
        // TSML writes coordinates, timezone and source metadata AFTER some
        // post-save events. Defer until all those writes have completed, and
        // check each affected location just once using its final state.
        add_action('shutdown', array(__CLASS__, 'flush_save_queue'), PHP_INT_MAX);
    }

    private static function queue_location($id, $hook) {
        $id = (int) $id;
        if ($id > 0) {
            self::$queued[$id][$hook] = true;
        }
    }

    public static function post_saved($id, $post, $update, $before = null) {
        if (self::$running || !self::save_enabled()
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)) {
            return;
        }
        if ($post->post_type === 'tsml_location') {
            self::queue_location($id, 'wp_after_insert_post');
        } elseif ($post->post_type === 'tsml_meeting') {
            self::$dirty_meetings[(int) $id] = true;
            self::queue_location($post->post_parent, 'wp_after_insert_post');
            if ($before) {
                self::queue_location($before->post_parent, 'wp_after_insert_post');
            }
        }
    }

    public static function meta_saved($meta_ids, $id, $key, $value) {
        if (self::$running || !self::save_enabled()) {
            return;
        }
        $post = get_post($id);
        if (!$post) { return; }
        $hook = current_filter();
        if ($post->post_type === 'tsml_location'
            && in_array($key, array('latitude', 'longitude', 'timezone', 'formatted_address'), true)) {
            self::queue_location($id, $hook);
        } elseif ($post->post_type === 'tsml_meeting' && $key === 'data_source') {
            self::$dirty_meetings[(int) $id] = true;
            self::queue_location($post->post_parent, $hook);
        }
    }

    public static function flush_save_queue() {
        if (self::$running || !self::save_enabled()) {
            self::$queued = self::$dirty_meetings = array();
            return;
        }
        // TSML sometimes changes post_parent directly with SQL. Discard stale
        // post objects and collect the actual final location association.
        foreach (self::$dirty_meetings as $id => $unused) {
            clean_post_cache($id);
            $post = get_post($id);
            if ($post && $post->post_type === 'tsml_meeting') {
                self::queue_location($post->post_parent, 'final_meeting_association');
            }
        }
        $last_error = error_get_last();
        if ($last_error && in_array($last_error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR), true)) {
            self::$queued = self::$dirty_meetings = array();
            update_option(self::SAVE_LAST, array('finished' => time(),
                'error' => 'Save-time correction skipped because the request ended with a fatal error. Run a report after resolving it.'), false);
            return;
        }
        $queue = self::$queued;
        self::$queued = self::$dirty_meetings = array();
        if ($queue) { self::run_save_queue($queue); }
    }

    public static function retry_save($queue) {
        if (is_array($queue) && self::save_enabled()) {
            self::run_save_queue($queue);
        }
    }

    private static function run_save_queue($queue) {
        if (self::$running || !self::save_enabled()) { return; }
        $lock = self::lock();
        if (!$lock) {
            // Preserve affected IDs when another request is correcting data.
            // WP-Cron consumes this single event before calling retry_save.
            $args = array($queue);
            $pending = wp_next_scheduled(self::RETRY_HOOK, $args);
            $retry = $pending ?: wp_schedule_single_event(time() + 60, self::RETRY_HOOK, $args, true);
            update_option(self::SAVE_LAST, array('finished' => time(), 'error' =>
                is_wp_error($retry) || !$retry ? 'Could not queue save-time correction retry; run a report.'
                    : 'Save-time correction deferred because another correction is running. A retry is queued.'), false);
            return;
        }
        self::$running = true;
        try {
            if (!self::save_enabled()) { return; }
            // Read final source associations: an importing meeting must not
            // be mistaken for local before its data_source field is written.
            $preview = self::report();
            $preview['rows'] = array_intersect_key($preview['rows'], $queue);
            $result = self::correct($preview, 'save_hook', $queue);
            $result['unresolved'] = count(array_filter($preview['issues'], function ($row) use ($queue) {
                return isset($queue[$row['id']]);
            }));
            // Per-location changes live exclusively in the bounded history.
            unset($result['details']);
            update_option(self::SAVE_LAST, $result, false);
        } catch (Throwable $e) {
            update_option(self::SAVE_LAST, array('finished' => time(),
                'error' => 'Save-time correction failed: ' . $e->getMessage()), false);
        } finally {
            self::$running = false;
            self::unlock($lock);
        }
    }

    private static function save_automatic_setting($enabled) {
        if ($enabled) { self::require_geodata(); }
        if ($enabled) {
            update_option(self::SAVE_CONFIG, array('enabled' => true, 'user' => get_current_user_id()), false);
            return 'Automatic correction on save enabled. Future saves will check affected local locations.';
        }
        delete_option(self::SAVE_CONFIG);
        self::$queued = self::$dirty_meetings = array();
        wp_unschedule_hook(self::RETRY_HOOK, true);
        return 'Automatic correction on save disabled.';
    }

    /** Raw metadata is intentional: never audit a feed's effective fallback. */
    private static function raw($id, $key) {
        return get_post_meta($id, $key, false);
    }

    private static function has_source($meeting_id) {
        foreach (self::raw($meeting_id, 'data_source') as $value) {
            // Missing, empty, and whitespace-only are local. "0" is a value.
            if (!is_scalar($value) || trim((string) $value) !== '') {
                return true;
            }
        }
        return false;
    }

    /** Build the complete association index, counting meetings separately. */
    private static function index() {
        $meetings = get_posts(array(
            'post_type' => 'tsml_meeting', 'post_status' => self::STATUSES,
            'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC',
            'suppress_filters' => true,
        ));
        $counts = array('meetings_scanned' => count($meetings), 'external_meetings' => 0,
            'local_meetings' => 0, 'local_meetings_without_location' => 0,
            'local_location_instances' => 0, 'unique_local_locations' => 0,
            'shared_locations' => 0, 'already_correct' => 0, 'unresolved' => 0,
            'locations_to_correct' => 0, 'meetings_at_locations_to_correct' => 0);
        $index = array();
        foreach ($meetings as $meeting) {
            $external = self::has_source($meeting->ID);
            $counts[$external ? 'external_meetings' : 'local_meetings']++;
            $id = (int) $meeting->post_parent;
            $location = $id ? get_post($id) : null;
            if (!$location || $location->post_type !== 'tsml_location'
                || !in_array($location->post_status, self::STATUSES, true)) {
                if (!$external) {
                    $counts['local_meetings_without_location']++;
                }
                continue;
            }
            if (!isset($index[$id])) {
                $index[$id] = array('local' => array(), 'external' => array());
            }
            $index[$id][$external ? 'external' : 'local'][] = (int) $meeting->ID;
            if (!$external) {
                $counts['local_location_instances']++;
            }
        }
        foreach ($index as $id => $links) {
            if (!$links['local']) {
                unset($index[$id]);
            }
        }
        $counts['unique_local_locations'] = count($index);
        return array($index, $counts);
    }

    /** Preserve already-correct US Eastern/Central IANA aliases. New writes
     * always use the site's established Louisville/Chicago field values. */
    public static function canonical($value) {
        $east = array(self::EAST, 'America/New_York', 'America/Detroit',
            'America/Kentucky/Monticello', 'America/Indiana/Indianapolis',
            'America/Indiana/Marengo', 'America/Indiana/Petersburg',
            'America/Indiana/Vevay', 'America/Indiana/Vincennes',
            'America/Indiana/Winamac', 'America/Indianapolis', 'America/Louisville',
            'America/Fort_Wayne', 'US/Eastern', 'US/Michigan', 'US/East-Indiana');
        $central = array(self::CENTRAL, 'America/Indiana/Tell_City',
            'America/Indiana/Knox', 'America/Knox_IN', 'US/Central', 'US/Indiana-Starke',
            'America/Menominee', 'America/North_Dakota/Center',
            'America/North_Dakota/New_Salem', 'America/North_Dakota/Beulah');
        if (in_array($value, $east, true)) {
            return self::EAST;
        }
        if (in_array($value, $central, true)) { return self::CENTRAL; }
        $aliases = array('US/Mountain' => 'America/Denver', 'US/Pacific' => 'America/Los_Angeles',
            'US/Arizona' => 'America/Phoenix', 'US/Alaska' => 'America/Anchorage',
            'US/Aleutian' => 'America/Adak', 'US/Hawaii' => 'Pacific/Honolulu', 'Etc/UTC' => 'UTC');
        if (is_string($value) && isset($aliases[$value])) { $value = $aliases[$value]; }
        static $valid = null;
        if ($valid === null) { $valid = array_fill_keys(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true); }
        return is_string($value) && isset($valid[$value]) ? $value : null;
    }

    private static function label($value) {
        $zone = self::canonical($value);
        return $zone === self::EAST ? 'Eastern' : ($zone === self::CENTRAL ? 'Central' : ($zone ?: 'Unset / invalid'));
    }

    /** Display-only address parsing; geography is NEVER inferred from text. */
    private static function city_state($address) {
        if (preg_match('/(?:^|,)\s*([^,]+),\s*([A-Z]{2})\b(?:\s+[^,]*)?(?:,\s*(?:USA|US|United States))?$/i', $address, $m)) {
            return array(trim($m[1]), strtoupper($m[2]));
        }
        return array('Not available', 'Not available');
    }

    /** Ray casting with explicit boundary detection: 1 inside, 0 outside,
     * -1 on the edge. Longitude is x; latitude is y (GeoJSON order). */
    public static function in_ring($x, $y, $ring) {
        $inside = false;
        $n = count($ring);
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            list($ax, $ay) = $ring[$j];
            list($bx, $by) = $ring[$i];
            $dx = $bx - $ax; $dy = $by - $ay;
            $cross = ($x - $ax) * $dy - ($y - $ay) * $dx;
            if (abs($cross) <= 1.0e-12
                && $x >= min($ax, $bx) - 1.0e-10 && $x <= max($ax, $bx) + 1.0e-10
                && $y >= min($ay, $by) - 1.0e-10 && $y <= max($ay, $by) + 1.0e-10) {
                return -1;
            }
            if (($ay > $y) !== ($by > $y)
                && $x < $ax + ($y - $ay) * $dx / $dy) {
                $inside = !$inside;
            }
        }
        return $inside ? 1 : 0;
    }

    /** Files remain independent and are checked in upload order. */
    public static function lookup($latitude, $longitude) {
        if (!self::has_geodata()) {
            return new WP_Error('geodata', 'Upload at least one valid time zone geodata file first.');
        }
        if (!is_numeric($latitude) || !is_numeric($longitude)) {
            return new WP_Error('coordinates', 'Missing or invalid coordinates.');
        }
        $y = (float) $latitude; $x = (float) $longitude;
        if (!is_finite($x) || !is_finite($y) || $x < -180 || $x > 180 || $y < -90 || $y > 90) {
            return new WP_Error('coordinates', 'Coordinates are outside valid latitude/longitude ranges.');
        }
        foreach (self::geodata_files() as $id => $file) {
            // Only open geometry that could contain this point. The files are
            // never merged; bounds are a lightweight per-file index.
            $candidate = false;
            foreach ($file['bounds'] as $bounds) {
                if (self::in_bounds($x, $y, $bounds) !== false) { $candidate = true; break; }
            }
            if (!$candidate) { continue; }
            $data = self::load_geodata($id, $file);
            if (is_wp_error($data)) { return $data; }
            foreach ($data['polygons'] as $polygon) {
                $px = self::in_bounds($x, $y, $polygon['bbox']);
                if ($px === false) { continue; }
                $outer = self::in_packed_ring($px, $y, $polygon['rings'][0]);
                if ($outer < 0) { return new WP_Error('boundary', 'Coordinates lie on a time zone boundary; review manually.'); }
                if (!$outer) { continue; }
                foreach (array_slice($polygon['rings'], 1) as $hole) {
                    $hit = self::in_packed_ring($px, $y, $hole);
                    if ($hit < 0) { return new WP_Error('boundary', 'Coordinates lie on a time zone boundary; review manually.'); }
                    if ($hit) { continue 2; }
                }
                return $polygon['zone'];
            }
        }
        return new WP_Error('not_found', 'No uploaded time zone file contains these coordinates. Add the required geodata file or review manually.');
    }

    /** Include every location with a local meeting, but do not change a
     * location also shared by imported meetings: metadata affects them too. */
    public static function report() {
        self::require_geodata();
        list($index, $counts) = self::index();
        $rows = array(); $issues = array();
        foreach ($index as $id => $links) {
            $raw = array();
            foreach (array('timezone', 'latitude', 'longitude', 'formatted_address') as $key) {
                $raw[$key] = self::raw($id, $key);
            }
            $address = isset($raw['formatted_address'][0]) && is_scalar($raw['formatted_address'][0])
                ? (string) $raw['formatted_address'][0] : '';
            list($city, $state) = self::city_state($address);
            $current = isset($raw['timezone'][0]) && is_scalar($raw['timezone'][0]) ? (string) $raw['timezone'][0] : '';
            $location = get_post($id);
            $row = array('id' => $id, 'name' => $location->post_title,
                'city' => $city, 'state' => $state, 'address' => $address,
                'current' => $current, 'local_meetings' => count($links['local']),
                'fingerprint' => hash('sha256', wp_json_encode(array($raw, $links, $location->post_status))));
            $problem = '';
            if (count($raw['latitude']) !== 1 || count($raw['longitude']) !== 1
                || count($raw['timezone']) > 1 || !is_scalar($raw['latitude'][0])
                || !is_scalar($raw['longitude'][0])
                || (isset($raw['timezone'][0]) && !is_scalar($raw['timezone'][0]))) {
                $problem = 'Missing, duplicated, or malformed coordinate/timezone metadata.';
            } else {
                $correct = self::lookup($raw['latitude'][0], $raw['longitude'][0]);
                if (is_wp_error($correct)) {
                    $problem = $correct->get_error_message();
                } else {
                    $row['correct'] = $correct;
                }
            }
            if ($links['external']) {
                $counts['shared_locations']++;
                if (!$problem && self::canonical($current) === $row['correct']) {
                    $counts['already_correct']++;
                    continue;
                }
                $problem = 'Shared with imported meetings; separate the location or review manually.';
            }
            // Optional organization-specific ownership/boundary policy. This
            // can only further restrict the local/no-external-source scope.
            if (!apply_filters('tsmltzf_location_is_locally_managed', true, $id, $links)) {
                $problem = 'Excluded by the site\'s location ownership policy; correct at its responsible source.';
            }
            if ($problem) {
                $row['problem'] = $problem;
                $issues[] = $row; $counts['unresolved']++;
            } elseif (self::canonical($current) === $row['correct']) {
                $counts['already_correct']++;
            } else {
                $rows[$id] = $row;
                $counts['locations_to_correct']++;
                $counts['meetings_at_locations_to_correct'] += count($links['local']);
            }
        }
        return array('created' => time(), 'token' => wp_generate_uuid4(), 'geodata_revision' => self::geodata_revision(),
            'counts' => $counts, 'rows' => $rows, 'issues' => $issues);
    }

    /** Serialize snippet updates; a crashed worker's expired lock can be
     * removed only if the stored value is still the one we inspected. */
    private static function lock() {
        global $wpdb;
        $value = array('token' => wp_generate_uuid4(), 'until' => time() + 300);
        $old = get_option(self::LOCK);
        if (is_array($old) && isset($old['until']) && $old['until'] < time()) {
            $wpdb->delete($wpdb->options, array('option_name' => self::LOCK, 'option_value' => maybe_serialize($old)));
            wp_cache_delete(self::LOCK, 'options');
        }
        return add_option(self::LOCK, $value, '', false) ? $value : false;
    }

    private static function unlock($lock) {
        if ($lock && get_option(self::LOCK) === $lock) {
            delete_option(self::LOCK);
        }
    }

    /** Only the stored preview's rows are eligible. Rebuild from current DB
     * values first; changed coordinates/source/metadata invalidate a row. */
    public static function correct($preview, $trigger = 'manual', $hooks = array()) {
        self::require_geodata();
        if (empty($preview['geodata_revision']) || $preview['geodata_revision'] !== self::geodata_revision()) {
            throw new RuntimeException('Geodata files have changed. Generate a new report before correcting locations.');
        }
        $was_running = self::$running;
        self::$running = true;
        try {
            $fresh = self::report();
            $entries = array();
            $result = array('finished' => time(), 'attempted' => count($preview['rows']),
                'updated' => 0, 'skipped' => 0, 'failed' => 0, 'details' => array(),
                'cache' => 'No changes; cache rebuild not needed.');
            foreach ($preview['rows'] as $id => $row) {
                $now = isset($fresh['rows'][$id]) ? $fresh['rows'][$id] : null;
                if (!$now || $now['fingerprint'] !== $row['fingerprint'] || $now['correct'] !== $row['correct']) {
                    $result['skipped']++;
                    $result['details'][] = 'Location ' . $id . ': changed since preview or no longer needs correction.';
                    continue;
                }
                // Re-check immediately before writing (also protects long reports).
                $old = self::raw($id, 'timezone');
                if (count($old) > 1 || (isset($old[0]) ? $old[0] : '') !== $row['current']) {
                    $result['skipped']++;
                    continue;
                }
                $ok = $old ? update_post_meta($id, 'timezone', $row['correct'], $old[0])
                    : add_post_meta($id, 'timezone', $row['correct'], true);
                if ($ok && self::raw($id, 'timezone') === array($row['correct'])) {
                    $result['updated']++;
                    $config = get_option($trigger === 'scheduled' ? self::CONFIG : self::SAVE_CONFIG);
                    $actor = get_current_user_id();
                    $authorizer = $trigger === 'manual' ? $actor
                        : (isset($config['user']) ? (int) $config['user'] : 0);
                    $entries[] = array('id' => wp_generate_uuid4(), 'timestamp' => time(),
                        'location_id' => (int) $id, 'location' => $row['name'],
                        'address' => $row['address'], 'city' => $row['city'], 'state' => $row['state'],
                        'old_timezone' => $old ? $old[0] : null, 'new_timezone' => $row['correct'],
                        'trigger' => $trigger, 'user_id' => $actor,
                        'user_name' => self::history_user_name($actor),
                        'authorized_by' => $authorizer,
                        'authorized_by_name' => self::history_user_name($authorizer),
                        'hooks' => isset($hooks[$id]) ? array_keys($hooks[$id]) : array());
                    $result['details'][] = sprintf('Location %d: %s → %s.', $id,
                        $row['current'] !== '' ? $row['current'] : '(unset)', $row['correct']);
                } else {
                    $result['failed']++;
                    $result['details'][] = 'Location ' . $id . ': update failed or could not be verified.';
                }
            }
            if ($entries) {
                $saved = self::append_history($entries);
                $result['history'] = $saved ? 'Changes recorded in the time zone history.'
                    : 'WARNING: timezones were updated but history could not be saved. Further investigation is required.';
                if ($saved) {
                    foreach ($entries as $entry) {
                        do_action('tsmltzf_timezone_corrected', $entry);
                    }
                }
            }
            if ($result['updated'] || $result['failed']) {
                try {
                    tsml_cache_rebuild();
                    global $tsml_cache_writable;
                    $result['cache'] = $tsml_cache_writable
                        ? 'TSML cache rebuilt.' : 'TSML file cache unavailable; the feed will read current database values.';
                } catch (Throwable $e) {
                    $result['cache'] = 'Metadata saved, but TSML cache rebuild failed. Rebuild the TSML cache before relying on the feed.';
                }
            }
            return $result;
        } finally {
            self::$running = $was_running;
        }
    }

    /** Called under the same operation lock by manual, scheduled, and save
     * corrections. Only successful, verified timezone writes are recorded.
     * Keep the latest 500 entries; do not autoload a growing history option. */
    private static function append_history($entries) {
        $history = get_option(self::HISTORY, array());
        if (!is_array($history)) { $history = array(); }
        $history = array_slice(array_merge($history, $entries), -self::HISTORY_LIMIT);
        return update_option(self::HISTORY, $history, false);
    }

    /** Keep names recorded with new entries so they survive account deletion
     * or renaming. Older ID-only entries resolve through WordPress on display.
     * IDs remain in storage for auditing; ordinary rows display names only. */
    private static function history_user_name($id, $recorded_name = '') {
        $id = (int) $id;
        if (!$id) { return 'System / background'; }
        if (is_string($recorded_name) && trim($recorded_name) !== '') { return $recorded_name; }
        $user = get_userdata($id);
        if ($user) {
            if (!empty($user->display_name) && trim($user->display_name) !== '') { return $user->display_name; }
            if (!empty($user->user_login)) { return $user->user_login; }
        }
        return 'Deleted user (#' . $id . ')';
    }

    /** Fetch and render history ONLY after the explicit history button POST.
     * The request marker is user-scoped and consumed on the next page load. */
    private static function history() {
        $history = get_option(self::HISTORY, array());
        $history = is_array($history) ? array_reverse(array_slice($history, -self::HISTORY_LIMIT)) : array();
        echo '<h2>Time Zone Fix history</h2><p>Newest first. Maximum retained records: 500.</p>';
        if (!$history) { echo '<p>No location time zone corrections have been logged.</p>'; return; }
        echo '<table class="widefat striped"><thead><tr><th>When</th><th>Location / ID</th><th>Previous time zone</th><th>New time zone</th><th>Method / hooks</th><th>User / authorization</th></tr></thead><tbody>';
        $methods = array('manual' => 'Manual correction', 'scheduled' => 'Scheduled correction', 'save_hook' => 'Automatic on save');
        foreach ($history as $entry) {
            $method = isset($methods[$entry['trigger']]) ? $methods[$entry['trigger']] : $entry['trigger'];
            $old = $entry['old_timezone'] === null ? '(missing)'
                : ($entry['old_timezone'] === '' ? '(blank)' : $entry['old_timezone']);
            echo '<tr><td>' . esc_html(wp_date('Y-m-d H:i:s T', $entry['timestamp'])) . '</td><td>';
            echo esc_html($entry['location']) . ' (#' . esc_html($entry['location_id']) . ')<br><small>' . esc_html($entry['address']) . '</small></td>';
            echo '<td><code>' . esc_html($old) . '</code></td><td><code>' . esc_html($entry['new_timezone']) . '</code></td>';
            echo '<td>' . esc_html($method) . '<br><small>' . esc_html(implode(', ', $entry['hooks'])) . '</small></td>';
            $actor_name = self::history_user_name($entry['user_id'], isset($entry['user_name']) ? $entry['user_name'] : '');
            $authorizer_name = self::history_user_name($entry['authorized_by'], isset($entry['authorized_by_name']) ? $entry['authorized_by_name'] : '');
            echo '<td>' . esc_html($actor_name)
                . '<br><small>Authorized by ' . esc_html($authorizer_name) . '</small></td></tr>';
        }
        echo '</tbody></table>';
    }

    /** We use single events to support real calendar months, not 30-day
     * intervals. Keep the chosen day (Jan 31 → Feb 28 → Mar 31). */
    public static function next_time($frequency, $anchor, $now = null) {
        $date = (new DateTimeImmutable('@' . ($now === null ? time() : $now)))->setTimezone(wp_timezone());
        if ($frequency === 'monthly') {
            $date = $date->modify('first day of next month');
            $date = $date->setDate((int) $date->format('Y'), (int) $date->format('n'),
                min(max(1, (int) $anchor), (int) $date->format('t')));
        } else {
            $date = $date->modify($frequency === 'daily' ? '+1 day' : '+1 week');
        }
        return $date->getTimestamp();
    }

    private static function event() {
        $events = array();
        foreach (array('daily', 'weekly', 'monthly') as $frequency) {
            $event = wp_get_scheduled_event(self::HOOK, array($frequency));
            if ($event) {
                $events[] = $event;
            }
        }
        usort($events, function ($a, $b) { return $a->timestamp <=> $b->timestamp; });
        return $events ? $events[0] : false;
    }

    private static function clear_events() {
        foreach (array('daily', 'weekly', 'monthly') as $frequency) {
            $result = wp_clear_scheduled_hook(self::HOOK, array($frequency), true);
            if (is_wp_error($result)) {
                return $result;
            }
        }
        return true;
    }

    public static function deactivate() {
        self::clear_events();
        delete_option(self::CONFIG);
        delete_option(self::SAVE_CONFIG);
        wp_unschedule_hook(self::RETRY_HOOK, true);
        // History is deliberately retained across deactivation/reactivation.
    }

    private static function save_schedule($enabled, $frequency) {
        if ($enabled) { self::require_geodata(); }
        $cleared = self::clear_events();
        if (is_wp_error($cleared)) {
            return $cleared;
        }
        delete_option(self::CONFIG);
        if (!$enabled) {
            return 'Automatic correction disabled; scheduled tasks removed.';
        }
        $config = array('user' => get_current_user_id(), 'frequency' => $frequency,
            'anchor' => (int) wp_date('j'));
        $result = wp_schedule_single_event(self::next_time($frequency, $config['anchor']),
            self::HOOK, array($frequency), true);
        if (is_wp_error($result) || !$result) {
            return new WP_Error('schedule', 'Could not schedule the task. Automatic correction is disabled; try again.');
        }
        update_option(self::CONFIG, $config, false);
        return 'Automatic correction enabled (' . $frequency . '). The next run is shown below.';
    }

    /** Background execution is authorized by the administrator who enabled
     * it. Revoke their admin rights and the task stops rather than bypasses. */
    public static function cron($frequency) {
        if (!self::has_geodata()) { return; }
        // Use the same lock as manual corrections and schedule changes.
        $lock = self::lock();
        if (!$lock) {
            // Single events are consumed before callbacks run. Retry instead
            // of losing the schedule when an administrator is working.
            $config = get_option(self::CONFIG);
            if (is_array($config) && $config['frequency'] === $frequency
                && !wp_get_scheduled_event(self::HOOK, array($frequency))) {
                wp_schedule_single_event(time() + 300, self::HOOK, array($frequency));
            }
            return;
        }
        try {
            $config = get_option(self::CONFIG);
            if (!is_array($config) || $config['frequency'] !== $frequency) {
                return;
            }
            if (!self::allowed((int) $config['user'])) {
                self::clear_events();
                delete_option(self::CONFIG);
                update_option(self::LAST, array('finished' => time(),
                    'error' => 'Schedule disabled: TSML inactive or enabling administrator no longer authorized.'), false);
                return;
            }
            // Queue the next run before working, so a failure does not silently
            // cancel the recurring schedule. WP-Cron is triggered by site traffic.
            if (!wp_get_scheduled_event(self::HOOK, array($frequency))) {
                $queued = wp_schedule_single_event(self::next_time($frequency, $config['anchor']),
                    self::HOOK, array($frequency), true);
                if (is_wp_error($queued) || !$queued) {
                    update_option(self::LAST, array('finished' => time(),
                        'error' => 'Could not queue the next automatic run. Re-enable the schedule.'), false);
                    return;
                }
            }
            $preview = self::report();
            $result = self::correct($preview, 'scheduled');
            $result['counts'] = $preview['counts'];
            $result['issues'] = $preview['issues'];
            update_option(self::LAST, $result, false);
        } catch (Throwable $e) {
            update_option(self::LAST, array('finished' => time(), 'error' => 'Automatic run failed: ' . $e->getMessage()), false);
        } finally {
            self::unlock($lock);
        }
    }

    private static function preview_key() {
        return 'tsmltzf_preview_' . get_current_user_id();
    }

    /** All actions are authenticated POSTs with a nonce. Report row IDs and
     * target timezones are NEVER trusted from browser input. */
    public static function handle() {
        if (!self::allowed()) {
            wp_die('Administrator access and an active TSML Meetings menu are required.', '', array('response' => 403));
        }
        if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
            wp_die('POST required.', '', array('response' => 405));
        }
        check_admin_referer('tsmltzf_action');
        $operation = isset($_POST['operation']) && is_string($_POST['operation'])
            ? sanitize_key(wp_unslash($_POST['operation'])) : '';
        if (!in_array($operation, array('upload_geodata', 'delete_geodata'), true) && !self::has_geodata()) {
            wp_die('Upload at least one valid time zone geodata file first.', '', array('response' => 400));
        }
        if ($operation === 'history') {
            // Viewing history never needs a correction lock or enables saves.
            set_transient(self::preview_key() . '_show_history', true, 120);
            wp_safe_redirect(admin_url('edit.php?post_type=tsml_meeting&page=' . self::PAGE));
            exit;
        }
        $notice = ''; $lock = self::lock();
        if (!$lock) {
            $notice = 'Another timezone operation is in progress. Try again shortly.';
        } else {
            try {
                if ($operation === 'upload_geodata') {
                    $notice = self::upload_geodata();
                } elseif ($operation === 'delete_geodata') {
                    $id = isset($_POST['file_id']) && is_string($_POST['file_id']) ? wp_unslash($_POST['file_id']) : '';
                    $notice = self::delete_geodata($id);
                } elseif ($operation === 'save_hooks') {
                    $notice = self::save_automatic_setting(!empty($_POST['enabled']));
                } elseif ($operation === 'schedule') {
                    $frequency = isset($_POST['frequency']) && is_string($_POST['frequency'])
                        ? sanitize_key(wp_unslash($_POST['frequency'])) : '';
                    if (!in_array($frequency, array('daily', 'weekly', 'monthly'), true)) {
                        throw new RuntimeException('Invalid schedule frequency.');
                    }
                    $saved = self::save_schedule(!empty($_POST['enabled']), $frequency);
                    $notice = is_wp_error($saved) ? $saved->get_error_message() : $saved;
                } elseif ($operation === 'report') {
                    $preview = self::report();
                    set_transient(self::preview_key(), $preview, HOUR_IN_SECONDS);
                    delete_transient(self::preview_key() . '_result');
                    $notice = 'Report generated. No meeting location values were changed.';
                } elseif ($operation === 'correct') {
                    $preview = get_transient(self::preview_key());
                    $token = isset($_POST['report_token']) && is_string($_POST['report_token'])
                        ? wp_unslash($_POST['report_token']) : '';
                    if (!$preview || time() - $preview['created'] > HOUR_IN_SECONDS
                        || !hash_equals($preview['token'], $token) || !$preview['rows']) {
                        throw new RuntimeException('No matching, unexpired report with corrections. Generate a new report.');
                    }
                    // Consume the preview before writes, preventing re-submission.
                    delete_transient(self::preview_key());
                    $result = self::correct($preview);
                    set_transient(self::preview_key() . '_result', $result, HOUR_IN_SECONDS);
                    $notice = 'Correction finished. Generate the report again to verify the remaining locations.';
                } else {
                    throw new RuntimeException('Unknown action.');
                }
            } catch (Throwable $e) {
                $notice = 'Operation stopped: ' . $e->getMessage();
            } finally {
                self::unlock($lock);
            }
        }
        set_transient(self::preview_key() . '_notice', $notice, 120);
        wp_safe_redirect(admin_url('edit.php?post_type=tsml_meeting&page=' . self::PAGE));
        exit;
    }

    private static function form_start($operation, $multipart = false) {
        echo '<form method="post"' . ($multipart ? ' enctype="multipart/form-data"' : '') . ' action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="tsmltzf_action">';
        echo '<input type="hidden" name="operation" value="' . esc_attr($operation) . '">';
        wp_nonce_field('tsmltzf_action');
    }

    private static function counts($counts) {
        $labels = array('meetings_scanned' => 'Meetings scanned (all active statuses)',
            'external_meetings' => 'External-source meetings excluded',
            'local_meetings' => 'Local meetings (no external source)',
            'local_meetings_without_location' => 'Local meetings without an active location',
            'local_location_instances' => 'Local meeting/location instances (one per meeting)',
            'unique_local_locations' => 'Unique locations associated with local meetings',
            'shared_locations' => 'Locations also shared with external meetings',
            'already_correct' => 'Locations already correct and excluded',
            'unresolved' => 'Locations requiring manual review (not corrected)',
            'locations_to_correct' => 'Locations in correction report',
            'meetings_at_locations_to_correct' => 'Local meetings at locations needing correction');
        echo '<table class="widefat striped" style="max-width:850px"><tbody>';
        foreach ($labels as $key => $label) {
            echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . esc_html($counts[$key]) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function rows($rows, $issues = false) {
        echo '<table class="widefat striped"><thead><tr><th>Location / ID</th><th>City</th><th>State</th>';
        echo '<th>Local meetings</th><th>Existing timezone</th><th>Correct timezone</th>';
        if ($issues) { echo '<th>Manual review reason</th>'; }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><td>' . esc_html($row['name']) . ' (#' . esc_html($row['id']) . ')<br><small>' . esc_html($row['address']) . '</small></td>';
            echo '<td>' . esc_html($row['city']) . '</td><td>' . esc_html($row['state']) . '</td>';
            echo '<td>' . esc_html($row['local_meetings']) . '</td><td>' . esc_html(self::label($row['current'])) . '<br><code>';
            echo esc_html($row['current'] !== '' ? $row['current'] : '(unset)') . '</code></td><td>';
            if (isset($row['correct'])) {
                echo esc_html(self::label($row['correct'])) . '<br><code>' . esc_html($row['correct']) . '</code>';
            } else { echo 'Unresolved'; }
            echo '</td>';
            if ($issues) { echo '<td>' . esc_html($row['problem']) . '</td>'; }
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    private static function result($result) {
        if (isset($result['error'])) {
            echo '<p>' . esc_html($result['error']) . '</p>';
            return;
        }
        echo '<p>' . esc_html(sprintf('Locations attempted: %d. Updated: %d. Skipped because changed: %d. Failed: %d.',
            $result['attempted'], $result['updated'], $result['skipped'], $result['failed'])) . '</p>';
        echo '<p>' . esc_html($result['cache']) . '</p>';
        if (isset($result['history'])) { echo '<p>' . esc_html($result['history']) . '</p>'; }
        if (!empty($result['details'])) {
            echo '<details><summary>Update details</summary><ul>';
            foreach ($result['details'] as $detail) { echo '<li>' . esc_html($detail) . '</li>'; }
            echo '</ul></details>';
        }
    }

    public static function page() {
        if (!self::allowed()) {
            wp_die('Administrator access and active TSML are required.', '', array('response' => 403));
        }
        echo '<div class="wrap"><h1>Time Zone Fix</h1>';
        $notice = get_transient(self::preview_key() . '_notice');
        if ($notice) {
            delete_transient(self::preview_key() . '_notice');
            echo '<div class="notice notice-info"><p>' . esc_html($notice) . '</p></div>';
        }
        self::geodata_section();
        if (!self::has_geodata()) {
            echo '<p><strong>Add at least one valid geodata file to enable the rest of Time Zone Fix.</strong> Reporting, manual correction, automatic save hooks, and scheduled correction are inactive until a usable file is uploaded.</p></div>';
            return;
        }
        // Read the actual event rather than displaying a stale saved checkbox.
        $event = self::event();
        $frequency = $event ? $event->args[0] : 'weekly';
        echo '<h2>Automatic correction</h2>';
        self::form_start('save_hooks');
        echo '<p><label><input type="checkbox" name="enabled" value="1" ' . checked(self::save_enabled(), true, false)
            . ' onchange="this.form.requestSubmit()"> Enable automatic correction when a local meeting location is created or updated</label> '
            . '<button class="button">Save automatic correction option</button></p></form>';
        echo '<p>When checked, watches TSML meeting/location saves and coordinate or time zone metadata changes. After TSML finishes saving, checks each affected locally maintained location once and corrects a missing or incorrect time zone from its final coordinates. Imported-only locations and locations shared with imported meetings are not changed. Every successful correction is added to the history log. This option is independent of the schedule below and is off by default.</p>';
        echo '<p>Checkbox changes save immediately with JavaScript; otherwise use Save automatic correction option. Enabling authorizes corrections during future saves by permitted meeting editors and background processes. A busy correction is retried through WP-Cron.</p>';
        $save_last = get_option(self::SAVE_LAST);
        if ($save_last) {
            echo '<details><summary>Last save-time check: ' . esc_html(wp_date('Y-m-d H:i T', $save_last['finished'])) . '</summary>';
            self::result($save_last);
            if (isset($save_last['unresolved'])) {
                echo '<p>Affected locations requiring manual review: ' . esc_html($save_last['unresolved']) . '.</p>';
            }
            echo '</details>';
        }
        self::form_start('schedule');
        echo '<p><label><input type="checkbox" name="enabled" value="1" ' . checked((bool) $event, true, false)
            . ' onchange="this.form.requestSubmit()"> Enable scheduled correction of local meeting location timezones</label> ';
        echo '<label>Frequency <select name="frequency" onchange="this.form.requestSubmit()">';
        foreach (array('daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly (calendar month)') as $value => $label) {
            echo '<option value="' . esc_attr($value) . '" ' . selected($frequency, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></label> <button class="button">Save schedule</button></p></form>';
        echo '<p>Changes save immediately when JavaScript is enabled. Otherwise use Save schedule. Enabling this option authorizes automatic database corrections without a preview approval on each run.</p>';
        echo '<p>' . ($event ? 'Next run: ' . esc_html(wp_date('Y-m-d H:i T', $event->timestamp)) : 'No scheduled task is enabled. Default frequency: weekly.') . '</p>';
        echo '<p>WP-Cron runs when the site receives traffic, so execution may be later than the displayed time. Turn both automatic options off before disabling a Code Snippets copy.</p>';
        $last = get_option(self::LAST);
        if ($last) {
            echo '<details><summary>Last automatic run: ' . esc_html(wp_date('Y-m-d H:i T', $last['finished'])) . '</summary>';
            unset($last['details']);
            self::result($last);
            if (isset($last['counts'])) { self::counts($last['counts']); }
            if (!empty($last['issues'])) { self::rows($last['issues'], true); }
            echo '</details>';
        }
        echo '<hr><h2>Local meeting timezone report</h2>';
        echo '<p>Find and correct location timezone metadata using the stored latitude and longitude and uploaded timezone boundaries. Report generation does not change meeting/location values.</p>';
        echo '<ol><li>Click <strong>Generate local meeting timezone report</strong>.</li><li>Review the locations and counts below.</li><li>Click <strong>Correct Timezones</strong> to apply only the listed corrections.</li><li>Generate the report again to confirm that no further locations need correction.</li></ol>';
        echo '<p>Scope: published, draft, pending, private, and scheduled meetings/locations; trash and auto-drafts are excluded. Local means no nonempty raw <code>data_source</code> metadata. Each unique location is updated once, regardless of its meeting count. Locations shared with imported meetings that need correction are listed for manual review. Already-correct time zones are excluded.</p>';
        echo '<p>New values use the IANA time zone from the first matching uploaded file. For compatibility, US Eastern aliases use <code>' . esc_html(self::EAST) . '</code> and US Central aliases use <code>' . esc_html(self::CENTRAL) . '</code>. Other IANA time zones are supported. Missing/invalid coordinates, boundary points, or locations outside the uploaded coverage are reported for manual review.</p>';
        self::form_start('report');
        submit_button('Generate local meeting timezone report', 'secondary');
        echo '</form><div aria-live="polite">';
        $result = get_transient(self::preview_key() . '_result');
        if ($result) { echo '<h2>Correction summary</h2>'; self::result($result); }
        $preview = get_transient(self::preview_key());
        if ($preview) {
            echo '<h2>Locations requiring correction</h2><p>Generated: ' . esc_html(wp_date('Y-m-d H:i T', $preview['created'])) . '. Preview expires after one hour.</p>';
            if ($preview['rows']) { self::rows($preview['rows']); }
            else { echo '<p><strong>No automatically correctable locations remain.</strong> Correct Timezones is disabled.</p>'; }
            if ($preview['issues']) {
                echo '<h2>Manual review required</h2><p>These locations were not verified as correct and will not be changed.</p>';
                self::rows($preview['issues'], true);
            } elseif (!$preview['rows']) {
                echo '<p>All eligible local locations have the correct timezone.</p>';
            }
            echo '<h2>Filtering counts</h2>'; self::counts($preview['counts']);
        } else { echo '<p>Generate a report to see the locations and filtering counts.</p>'; }
        self::form_start('correct');
        echo '<input type="hidden" name="report_token" value="' . esc_attr($preview ? $preview['token'] : '') . '">';
        submit_button('Correct Timezones', 'primary', 'submit', true,
            $preview && $preview['rows'] ? array() : array('disabled' => 'disabled'));
        echo '</form></div><hr>';
        self::form_start('history');
        submit_button('Show Time Zone Fix History', 'secondary');
        echo '</form>';
        if (get_transient(self::preview_key() . '_show_history')) {
            delete_transient(self::preview_key() . '_show_history');
            self::history();
        }
        echo '</div>';
    }


}

TSML_Time_Zone_Fix::boot();
}
