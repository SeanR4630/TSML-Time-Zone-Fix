<?php
/** Isolated PHP regression tests. No WordPress bootstrap and no real writes.
 * Run: php tests.php. The WordPress API below is an in-memory test double. */
define('ABSPATH', '/not-a-wordpress-install/');
define('HOUR_IN_SECONDS', 3600);
$test_upload_dir = sys_get_temp_dir() . '/tsmltzf-tests-' . bin2hex(random_bytes(6));
mkdir($test_upload_dir);
register_shutdown_function(function () {
    $dir = $GLOBALS['test_upload_dir'];
    foreach (glob($dir . '/tsml-time-zone-fix-geodata/*') ?: array() as $file) { if (is_file($file)) { unlink($file); } }
    if (is_dir($dir . '/tsml-time-zone-fix-geodata')) { rmdir($dir . '/tsml-time-zone-fix-geodata'); }
    foreach (glob($dir . '/*') ?: array() as $file) { if (is_file($file)) { unlink($file); } }
    rmdir($dir);
});
function wp_upload_dir($time = null, $create = true) { return array('basedir' => $GLOBALS['test_upload_dir'], 'error' => false); }
function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0777, true); }
function sanitize_file_name($name) { return preg_replace('/[^a-zA-Z0-9._-]/', '-', $name); }
function wp_convert_hr_to_bytes($value) {
    $n = (int) $value; $unit = strtolower(substr(trim($value), -1));
    return $n * ($unit === 'g' ? 1073741824 : ($unit === 'm' ? 1048576 : ($unit === 'k' ? 1024 : 1)));
}
$wp_version = '6.9';
class WP_Error {
    private $message;
    public function __construct($code, $message) { $this->message = $message; }
    public function get_error_message() { return $this->message; }
}
function is_wp_error($v) { return $v instanceof WP_Error; }
$posts = $meta = $options = $events = $transients = array();
$active = true; $role = 'administrator'; $uid = 1; $writes = 0; $cache_rebuilds = 0;
$tsml_cache_writable = true; $menu = array(); $submenu_added = false;
$actions = array(); $action_counts = array(); $active_hook = ''; $option_reads = array(); $policy_excluded = array();
function add_action($hook, $callback, $priority = 10, $accepted_args = 1) { $GLOBALS['actions'][$hook][$priority][] = array($callback, $accepted_args); }
function did_action($hook) { return isset($GLOBALS['action_counts'][$hook]) ? $GLOBALS['action_counts'][$hook] : 0; }
function current_filter() { return $GLOBALS['active_hook']; }
function do_action($hook, ...$args) {
    $before = $GLOBALS['active_hook']; $GLOBALS['active_hook'] = $hook;
    $GLOBALS['action_counts'][$hook] = did_action($hook) + 1;
    $callbacks = isset($GLOBALS['actions'][$hook]) ? $GLOBALS['actions'][$hook] : array(); ksort($callbacks);
    foreach ($callbacks as $group) { foreach ($group as $item) { call_user_func_array($item[0], array_slice($args,0,$item[1])); } }
    $GLOBALS['active_hook'] = $before;
}
function apply_filters($hook, $value, ...$args) { return $hook === 'tsmltzf_location_is_locally_managed' && in_array($args[0],$GLOBALS['policy_excluded'],true) ? false : $value; }
function clean_post_cache($id) {}
function wp_unschedule_hook($hook, $error = false) { unset($GLOBALS['events']['retry']); return 1; }
function wp_next_scheduled($hook, $args) { $event = wp_get_scheduled_event($hook,$args); return $event ? $event->timestamp : false; }

function register_deactivation_hook(...$args) {}
function is_plugin_active($name) { return $GLOBALS['active']; }
function post_type_exists($type) { return in_array($type, array('tsml_meeting', 'tsml_location')); }
function get_userdata($id) {
    if (in_array($id, isset($GLOBALS['deleted_users']) ? $GLOBALS['deleted_users'] : array(), true)) { return false; }
    return (object) array('ID' => $id,
        'roles' => array(isset($GLOBALS['roles_by_id'][$id]) ? $GLOBALS['roles_by_id'][$id] : $GLOBALS['role']),
        'display_name' => isset($GLOBALS['display_names'][$id]) ? $GLOBALS['display_names'][$id] : ($id === 1 ? 'Webmaster' : 'Meeting Editor'),
        'user_login' => 'account' . $id);
}
function get_current_user_id() { return $GLOBALS['uid']; }
function is_multisite() { return false; }
function is_super_admin($id) { return false; }
function user_can($u, $cap) { return true; } // Even a delegated manage_options editor must be denied.
function current_user_can($cap) { return true; }
function get_post_type_object($type) { return (object) array('show_ui' => true, 'show_in_menu' => true, 'cap' => (object) array('edit_posts' => 'edit_posts')); }
function add_submenu_page(...$args) { $GLOBALS['submenu_added'] = true; }
function get_posts($args) {
    return array_values(array_filter($GLOBALS['posts'], function ($p) use ($args) {
        return $p->post_type === $args['post_type'] && in_array($p->post_status, $args['post_status'], true);
    }));
}
function get_post($id) { return isset($GLOBALS['posts'][$id]) ? $GLOBALS['posts'][$id] : null; }
function get_post_meta($id, $key, $single = false) {
    $v = isset($GLOBALS['meta'][$id][$key]) ? $GLOBALS['meta'][$id][$key] : array();
    return $single ? (isset($v[0]) ? $v[0] : '') : $v;
}
function update_post_meta($id, $key, $value, $old = '') {
    $GLOBALS['writes']++;
    if (!empty($GLOBALS['fail_writes'])) { return false; }
    if (!isset($GLOBALS['meta'][$id][$key])) { return false; }
    if ($old !== '' && $GLOBALS['meta'][$id][$key] !== array($old)) { return false; }
    $GLOBALS['meta'][$id][$key] = array($value);
    do_action('updated_post_meta',1,$id,$key,$value);
    return true;
}
function add_post_meta($id, $key, $value, $unique = false) {
    if (!empty($GLOBALS['fail_writes'])) { return false; }
    if ($unique && !empty($GLOBALS['meta'][$id][$key])) { return false; }
    $GLOBALS['writes']++;
    $GLOBALS['meta'][$id][$key] = array($value); do_action('added_post_meta',1,$id,$key,$value); return true;
}
function delete_post_meta($id, $key) {
    if (!isset($GLOBALS['meta'][$id][$key])) { return false; }
    $old = $GLOBALS['meta'][$id][$key]; unset($GLOBALS['meta'][$id][$key]);
    do_action('deleted_post_meta',array(1),$id,$key,$old[0]); return true;
}
function get_option($key, $default = false) { $GLOBALS['option_reads'][$key] = isset($GLOBALS['option_reads'][$key]) ? $GLOBALS['option_reads'][$key] + 1 : 1; return isset($GLOBALS['options'][$key]) ? $GLOBALS['options'][$key] : $default; }
function update_option($key, $value, $autoload = null) { $GLOBALS['options'][$key] = $value; return true; }
function add_option($key, $value, $deprecated = '', $autoload = null) {
    if (array_key_exists($key, $GLOBALS['options'])) { return false; }
    return update_option($key, $value);
}
function delete_option($key) { unset($GLOBALS['options'][$key]); return true; }
function wp_cache_delete(...$args) {}
function maybe_serialize($v) { return serialize($v); }
function wp_get_scheduled_event($hook, $args) { $key = $hook === 'tsmltzf_retry_save_correction' ? 'retry' : $args[0]; return isset($GLOBALS['events'][$key]) ? $GLOBALS['events'][$key] : false; }
function wp_schedule_single_event($time, $hook, $args, $error = false) {
    $key = $hook === 'tsmltzf_retry_save_correction' ? 'retry' : $args[0]; $GLOBALS['events'][$key] = (object) array('timestamp' => $time, 'args' => $args); return true;
}
function wp_clear_scheduled_hook($hook, $args, $error = false) { unset($GLOBALS['events'][$args[0]]); return 1; }
function wp_generate_uuid4() { static $i = 0; return 'test-uuid-' . ++$i; }
function wp_json_encode($v) { return json_encode($v); }
function wp_timezone() { return new DateTimeZone('America/New_York'); }
function wp_date($f, $timestamp = null) { return (new DateTimeImmutable('@' . ($timestamp === null ? time() : $timestamp)))->setTimezone(wp_timezone())->format($f); }
function tsml_cache_rebuild() { $GLOBALS['cache_rebuilds']++; }
function wp_die($message, ...$args) { throw new RuntimeException($message); }
function check_admin_referer($action) { if (empty($GLOBALS['nonce_ok'])) { throw new RuntimeException('Bad nonce'); } }
function sanitize_key($v) { return preg_replace('/[^a-z0-9_-]/','',strtolower($v)); }
function wp_unslash($v) { return stripslashes($v); }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES); }
function esc_attr($v) { return esc_html($v); }
function esc_url($v) { return esc_html($v); }
function admin_url($v) { return 'https://example.test/wp-admin/' . $v; }
function checked($a, $b, $echo = true) { return $a === $b ? 'checked' : ''; }
function selected($a, $b, $echo = true) { return $a === $b ? 'selected' : ''; }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="test">'; }
function get_transient($key) { return isset($GLOBALS['transients'][$key]) ? $GLOBALS['transients'][$key] : false; }
function set_transient($key, $value, $ttl) { $GLOBALS['transients'][$key] = $value; return true; }
function delete_transient($key) { unset($GLOBALS['transients'][$key]); }
function submit_button($label, $type, $name = '', $wrap = true, $attrs = array()) {
    echo '<button ' . (isset($attrs['disabled']) ? 'disabled' : '') . '>' . esc_html($label) . '</button>';
}

require __DIR__ . '/tsml-time-zone-fix.php';

function expect($ok, $label) {
    static $n = 0; $n++;
    if (!$ok) { throw new RuntimeException('FAIL ' . $n . ': ' . $label); }
    echo 'PASS ' . $n . ': ' . $label . "\n";
}
function location($id, $lat, $lon, $zone, $status = 'publish') {
    $GLOBALS['posts'][$id] = (object) array('ID' => $id, 'post_type' => 'tsml_location', 'post_status' => $status,
        'post_title' => 'Location ' . $id, 'post_parent' => 0);
    $GLOBALS['meta'][$id] = array('latitude' => array($lat), 'longitude' => array($lon),
        'formatted_address' => array('622 E Maple St, Campbellsville, KY 42718, USA'));
    if ($zone !== null) { $GLOBALS['meta'][$id]['timezone'] = array($zone); }
}
function meeting($id, $parent, $source = null, $status = 'publish') {
    $GLOBALS['posts'][$id] = (object) array('ID' => $id, 'post_type' => 'tsml_meeting', 'post_status' => $status,
        'post_title' => 'Meeting ' . $id, 'post_parent' => $parent);
    $GLOBALS['meta'][$id] = $source === null ? array() : array('data_source' => array($source));
}
$class = 'TSML_Time_Zone_Fix';
$east = 'America/New_York'; $central = 'America/Chicago';
expect($class::allowed(), 'Administrator with active TSML is allowed');
$role = 'editor'; expect(!$class::allowed(), 'Editor with delegated capabilities denied'); $role = 'administrator';
$active = false; expect(!$class::allowed(), 'Inactive TSML denied'); $active = true;
$class::menu(); expect(!$submenu_added, 'No submenu without visible Meetings parent');
$menu = array(array('Meetings', 'edit_posts', 'edit.php?post_type=tsml_meeting'));
$class::menu(); expect($submenu_added, 'Submenu under actual Meetings parent');
// These deliberately simple test shapes are fictional, not usable boundary data.
function feature($zone, $ring, $holes = array()) {
    return array('type'=>'Feature', 'properties'=>array('tzid'=>$zone),
        'geometry'=>array('type'=>'Polygon','coordinates'=>array_merge(array($ring),$holes)));
}
function ingest($name, $data) {
    $path = $GLOBALS['test_upload_dir'] . '/incoming.json';
    file_put_contents($path, is_string($data) ? $data : json_encode($data));
    $method = new ReflectionMethod('TSML_Time_Zone_Fix','import_geodata');
    if (PHP_VERSION_ID < 80100) { $method->setAccessible(true); }
    return $method->invoke(null,$path,$name);
}
$no_data_writes = $writes;
expect(!$class::has_geodata() && is_wp_error($class::lookup(37.77,-87.11)), 'No embedded fallback or lookup is available before upload');
ob_start(); $class::page(); $html = ob_get_clean();
expect(strpos($html,'Time Zone Geodata') !== false && strpos($html,'multipart/form-data') !== false
    && strpos($html,'Automatic correction</h2>') === false && strpos($html,'Show Time Zone Fix History') === false,
    'Without geodata only upload instructions are shown; other controls are hidden');
$blocked = false;
try { $class::report(); } catch (RuntimeException $e) { $blocked = true; }
$class::cron('weekly');
expect($blocked && $writes === $no_data_writes && empty($events), 'Report and scheduled correction take no action without uploaded data');
$east_fixture = feature('America/New_York',array(array(-86,40),array(-86,37.2),array(-84,37.2),array(-84,35),array(-81,35),array(-81,40),array(-86,40)));
$central_fixture = feature('America/Chicago',array(array(-90,35),array(-84,35),array(-84,37.2),array(-86,37.2),array(-86,40),array(-90,40),array(-90,35)));
$east_id = ingest('eastern.geojson',$east_fixture); $central_id = ingest('central.geojson',$central_fixture);
expect(!is_wp_error($east_id) && !is_wp_error($central_id) && $class::has_geodata(), 'Multiple independent GeoJSON files can be added');
foreach (array(array(37.7719, -87.1112, $central), array(37.056, -85.088, $central),
    array(37.343, -85.341, $east), array(38.25, -85.76, $east)) as $p) {
    expect($class::lookup($p[0], $p[1]) === $p[2], 'Coordinate lookup: ' . implode(', ', $p));
}
expect(is_wp_error($class::lookup('', -85)), 'Missing coordinate rejected');
expect(is_wp_error($class::lookup(100, 500)), 'Out of range rejected');
expect(is_wp_error($class::lookup(37, -120)), 'Coordinates outside uploaded coverage are unresolved');
$ring = array(array(0,0), array(10,0), array(10,10), array(0,10), array(0,0));
expect($class::in_ring(5,5,$ring) === 1 && $class::in_ring(15,5,$ring) === 0 && $class::in_ring(0,5,$ring) === -1, 'Inside, outside, and boundary detection');
expect($class::timezone_identifier('America/Indiana/Tell_City') === 'America/Indiana/Tell_City', 'Tell City identifier is preserved rather than mapped to Chicago');
expect($class::timezone_identifier('America/New_York') === $east, 'New York identifier is preserved exactly');

location(1,37.7719,-87.1112,$east); meeting(101,1); meeting(102,1,'');
location(2,37.7719,-87.1112,$central); meeting(103,2);
location(3,37.343,-85.341,null); meeting(104,3);
location(4,37.343,-85.341,'America/Indiana/Tell_City'); meeting(105,4);
location(5,'',-85,null); meeting(106,5);
location(6,37.7719,-87.1112,$east); meeting(107,6,'https://external.test');
location(7,37.7719,-87.1112,$east); meeting(108,7); meeting(109,7,'external');
meeting(110,0);
location(9,37.343,-85.341,'America/New_York'); meeting(111,9);
location(10,37.7719,-87.1112,$east); meeting(112,10,'  ');
location(11,37.7719,-87.1112,$east); meeting(113,11,'0');
location(12,37.343,-85.341,null,'draft'); meeting(114,12,null,'draft');
meeting(115,1,null,'trash');
$before = serialize($meta); $preview = $class::report();
expect($before === serialize($meta) && !$writes, 'Report does not change location data');
expect($preview['counts']['meetings_scanned'] === 14 && $preview['counts']['external_meetings'] === 3 && $preview['counts']['local_meetings'] === 11, 'Meeting/source filtering counts');
expect($preview['counts']['local_location_instances'] === 10 && $preview['counts']['unique_local_locations'] === 9, 'Meeting instances and unique locations counted separately');
expect($preview['counts']['already_correct'] === 2 && count($preview['rows']) === 5 && count($preview['issues']) === 2, 'Correct, mismatched, and unresolved counts');
expect(!isset($preview['rows'][6]) && !isset($preview['rows'][7]) && !isset($preview['rows'][11]), 'Imported-only, shared, and nonempty zero-source locations excluded from correction');
expect($preview['rows'][3]['city'] === 'Campbellsville' && $preview['rows'][3]['state'] === 'KY', 'City and state parsed for display');
$meta[1]['latitude'][0] = 37.77;
$meta[104]['data_source'] = array('newly-imported');
$meta[4]['timezone'] = array($east);
$result = $class::correct($preview);
expect($result['updated'] === 2 && $result['skipped'] === 3 && $result['failed'] === 0, 'Only unchanged preview rows updated; changed coordinates/source/timezone skipped');
expect($meta[10]['timezone'] === array($central) && $meta[12]['timezone'] === array($east), 'Writes use exact identifiers from the matched GeoJSON features');
expect($cache_rebuilds === 1, 'TSML cache rebuilt after correction');
$result = $class::correct($class::report());
expect($result['failed'] === 0 && !$class::report()['rows'], 'Re-running report after corrections has no remaining correctable locations');

$stamp = (new DateTimeImmutable('2027-01-31 10:30:00', wp_timezone()))->getTimestamp();
$feb = $class::next_time('monthly',31,$stamp);
expect(wp_date('Y-m-d H:i',$feb) === '2027-02-28 10:30', 'Calendar monthly schedule clamps January 31 to February 28');
expect(wp_date('Y-m-d H:i',$class::next_time('monthly',31,$feb)) === '2027-03-31 10:30', 'Monthly anchor returns to March 31');
expect(wp_date('Y-m-d H:i',$class::next_time('weekly',1,$stamp)) === '2027-02-07 10:30', 'Weekly recurrence');
$dst = (new DateTimeImmutable('2027-03-13 10:30:00', wp_timezone()))->getTimestamp();
expect(wp_date('Y-m-d H:i',$class::next_time('daily',1,$dst)) === '2027-03-14 10:30', 'Daily recurrence preserves wall time across DST');
$save = new ReflectionMethod($class, 'save_schedule');
if (PHP_VERSION_ID < 80100) { $save->setAccessible(true); }
$save->invoke(null,true,'weekly');
expect(count($events) === 1 && isset($events['weekly']), 'Enable creates one weekly event');
$save->invoke(null,true,'monthly');
expect(count($events) === 1 && isset($events['monthly']), 'Frequency change replaces rather than duplicates event');
$save->invoke(null,false,'daily');
expect(!$events && !get_option($class::CONFIG), 'Disable removes all frequency variants and authorization');
$save->invoke(null,true,'daily'); unset($events['daily']); $role = 'editor';
$class::cron('daily');
expect(!$events && !get_option($class::CONFIG), 'Scheduled corrections stop when authorizing admin loses admin role'); $role = 'administrator';
$save->invoke(null,true,'weekly'); unset($events['weekly']);
$class::cron('weekly');
expect(isset($events['weekly']) && isset($options[$class::LAST]), 'Authorized cron schedules next occurrence and stores summary');
$save->invoke(null,true,'daily'); unset($events['daily']);
$options[$class::LOCK] = array('token' => 'another-worker', 'until' => time()+300);
$class::cron('daily'); expect(isset($events['daily']), 'Busy worker retries consumed single event'); delete_option($class::LOCK);

ob_start(); $class::page(); $html = ob_get_clean();
expect(strpos($html, '<button disabled>Correct Timezones</button>') !== false, 'Correction button disabled before report');
$empty = $class::report(); $transients['tsmltzf_preview_1'] = $empty;
ob_start(); $class::page(); $html = ob_get_clean();
expect(strpos($html, 'No automatically correctable locations remain.') !== false && strpos($html, '<button disabled>Correct Timezones</button>') !== false, 'No-mismatch report shows explanation and disabled button');
$meta[1]['timezone'] = array($east); $transients['tsmltzf_preview_1'] = $class::report();
ob_start(); $class::page(); $html = ob_get_clean();
expect(strpos($html, '<button >Correct Timezones</button>') !== false && strpos($html,'Filtering counts') !== false, 'Report renders results/counts and enables correction');
$_SERVER['REQUEST_METHOD'] = 'POST'; $role = 'editor'; $denied = false;
try { $class::handle(); } catch (RuntimeException $e) { $denied = true; }
expect($denied, 'Direct action endpoint rejects non-admin'); $role = 'administrator';
$nonce_ok = false; $denied = false;
try { $class::handle(); } catch (RuntimeException $e) { $denied = $e->getMessage() === 'Bad nonce'; }
expect($denied, 'Direct action endpoint rejects missing/invalid nonce');

// New 1.1 save-time automation and bounded/on-demand history coverage.
$wp_version = '5.6'; expect(!$class::ready(), 'WordPress below documented minimum is rejected'); $wp_version = '6.9';
do_action('init');
expect(empty($actions['wp_after_insert_post']) && empty($actions['updated_post_meta']), 'Save listeners are not registered by default');
$posts = $meta = array(); delete_option($class::HISTORY); delete_option($class::SAVE_LAST);
$auto = new ReflectionMethod($class, 'save_automatic_setting');
if (PHP_VERSION_ID < 80100) { $auto->setAccessible(true); }
$auto->invoke(null,true); $class::register_save_hooks();
expect(isset($actions['wp_after_insert_post']) && isset($actions['added_post_meta'])
    && isset($actions['updated_post_meta']) && isset($actions['deleted_post_meta']), 'Opt-in registers post-save and metadata add/update/delete listeners');
location(200,37.7719,-87.1112,null); meeting(201,200);
do_action('wp_after_insert_post',200,get_post(200),false,null);
update_post_meta(200,'latitude',37.7719);
add_post_meta(200,'timezone',$east,true);
expect($meta[200]['timezone'] === array($east), 'Save event queues work without changing intermediate TSML values');
$cache_before = $cache_rebuilds;
do_action('shutdown'); $history = get_option($class::HISTORY);
expect($meta[200]['timezone'] === array($central) && count($history) === 1 && $cache_rebuilds === $cache_before+1,
    'End-of-request check corrects a newly created location once and refreshes cache');
expect($history[0]['old_timezone'] === $east && $history[0]['new_timezone'] === $central
    && $history[0]['trigger'] === 'save_hook' && $history[0]['user_id'] === 1
    && in_array('added_post_meta',$history[0]['hooks'],true), 'Save-hook history stores before/after timezone, method, user, and originating hooks');
do_action('shutdown');
expect(count(get_option($class::HISTORY)) === 1, 'Own timezone correction cannot cause a second correction/history loop');

update_post_meta(200,'latitude',37.343);
update_post_meta(200,'longitude',-85.341);
do_action('shutdown');
expect($meta[200]['timezone'] === array($east) && count(get_option($class::HISTORY)) === 2,
    'Coordinate edits use the final coordinate pair and add one history entry');
delete_post_meta(200,'timezone'); do_action('shutdown'); $history = get_option($class::HISTORY);
expect(end($history)['old_timezone'] === null && $meta[200]['timezone'] === array($east), 'Deleted/missing timezone is repaired and logged distinctly');
update_post_meta(200,'timezone',''); do_action('shutdown'); $history = get_option($class::HISTORY);
expect(end($history)['old_timezone'] === '' && $meta[200]['timezone'] === array($east), 'Blank timezone is repaired and recorded as blank');

location(210,37.7719,-87.1112,$east); meeting(211,210);
do_action('wp_after_insert_post',211,get_post(211),false,null);
add_post_meta(211,'data_source','https://external.test/feed',true);
$history_count = count(get_option($class::HISTORY)); do_action('shutdown');
expect($meta[210]['timezone'] === array($east) && count(get_option($class::HISTORY)) === $history_count,
    'Import completed later in request is recognized as external and not corrected');
location(220,37.7719,-87.1112,$east); meeting(221,220); meeting(222,220,'external');
do_action('wp_after_insert_post',220,get_post(220),true,null); do_action('shutdown');
expect($meta[220]['timezone'] === array($east) && get_option($class::SAVE_LAST)['unresolved'] === 1,
    'Shared imported/local location remains a manual-review issue on save');
location(230,37.7719,-87.1112,$east); meeting(231,230);
update_post_meta(200,'timezone',$central); do_action('shutdown');
expect($meta[230]['timezone'] === array($east), 'Save hook corrects affected IDs only, not unrelated existing problems');

update_post_meta(200,'timezone',$central); $auto->invoke(null,false); do_action('shutdown');
expect($meta[200]['timezone'] === array($central), 'Disabling option cancels pending save corrections');
$auto->invoke(null,true); $roles_by_id = array(1 => 'administrator',2 => 'editor'); $uid = 2; $role = 'editor';
update_post_meta(200,'timezone',$central); do_action('shutdown'); $history = get_option($class::HISTORY);
expect($meta[200]['timezone'] === array($east) && end($history)['user_id'] === 2 && end($history)['authorized_by'] === 1,
    'Permitted editor saves use the enabling administrator policy and record both identities');
$roles_by_id[1] = 'editor'; update_post_meta(200,'timezone',$central); do_action('shutdown');
expect($meta[200]['timezone'] === array($central), 'Revoked enabling administrator prevents save-time correction');
$roles_by_id = array(); $uid = 1; $role = 'administrator'; $auto->invoke(null,true);

$policy_excluded = array(200); update_post_meta(200,'timezone',$central); do_action('shutdown');
expect($meta[200]['timezone'] === array($central) && !isset($class::report()['rows'][200]),
    'Organization ownership filter is respected by report and save-time corrections'); $policy_excluded = array();

update_post_meta(200,'timezone',$central);
$options[$class::LOCK] = array('token' => 'busy-worker', 'until' => time()+300);
do_action('shutdown');
expect(isset($events['retry']) && $meta[200]['timezone'] === array($central), 'Busy correction queues a save-time retry without making an unlocked write');
$queue = $events['retry']->args[0]; unset($events['retry']); delete_option($class::LOCK);
$class::retry_save($queue);
expect($meta[200]['timezone'] === array($east), 'Deferred save retry applies the queued correction');
update_post_meta(200,'timezone',$central); $auto->invoke(null,false); $class::retry_save($queue);
expect($meta[200]['timezone'] === array($central) && !isset($events['retry']), 'Disabled save policy prevents deferred corrections and clears retries');

// No history entry for a failed metadata write; every correction method logs.
$preview = $class::report(); $preview['rows'] = array_intersect_key($preview['rows'],array(230=>true));
$history_count = count(get_option($class::HISTORY)); $fail_writes = true; $result = $class::correct($preview); $fail_writes = false;
expect($result['failed'] === 1 && count(get_option($class::HISTORY)) === $history_count, 'Failed metadata writes are not logged as successful corrections');
$result = $class::correct($preview); $history = get_option($class::HISTORY);
expect($result['updated'] === 1 && end($history)['trigger'] === 'manual', 'Manual corrections append to the same history');
$save->invoke(null,true,'daily'); unset($events['daily']); $class::cron('daily'); $history = get_option($class::HISTORY);
expect(end($history)['trigger'] === 'scheduled' && end($history)['authorized_by'] === 1, 'Scheduled corrections append to the same history with authorizer');

// Test bounded retention, escaping, ordering and lazy loading without any DB.
$seed = end($history); $entries = array();
for ($i=0;$i<510;$i++) {
    $entry = $seed; $entry['id'] = 'history-' . $i; $entry['location_id'] = 1000+$i;
    $entry['location'] = 'HistoryOnly<script>alert(1)</script>';
    $entries[] = $entry;
}
$append = new ReflectionMethod($class,'append_history');
if (PHP_VERSION_ID < 80100) { $append->setAccessible(true); } $append->invoke(null,$entries); $history = get_option($class::HISTORY);
expect(count($history) === 500 && $history[0]['id'] === 'history-10' && end($history)['id'] === 'history-509',
    'History retains exactly the latest 500 records');
delete_transient('tsmltzf_preview_1'); $option_reads[$class::HISTORY] = 0;
ob_start(); $class::page(); $html = ob_get_clean();
expect($option_reads[$class::HISTORY] === 0 && strpos($html,'HistoryOnly') === false && strpos($html,'Show Time Zone Fix History') !== false,
    'Normal page does not fetch or render history records; bottom button is present');
expect(strpos($html,'<h1>Time Zone Fix</h1>') !== false
    && strpos($html,'Enable automatic correction when') < strpos($html,'Enable scheduled correction'),
    'Time Zone Fix name and automatic-on-save option appear in the requested order');
set_transient('tsmltzf_preview_1_show_history',true,120);
ob_start(); $class::page(); $html = ob_get_clean();
expect($option_reads[$class::HISTORY] === 1 && strpos($html,'HistoryOnly&lt;script&gt;') !== false && strpos($html,'HistoryOnly<script>') === false,
    'Explicit history request loads records once and escapes stored location text');
expect(strpos($html,'#1509') < strpos($html,'#1010'), 'History displays newest entries first');
ob_start(); $class::page(); $html = ob_get_clean();
expect($option_reads[$class::HISTORY] === 1 && strpos($html,'HistoryOnly') === false, 'History request is consumed; refreshing hides records again');
set_transient('tsmltzf_preview_1_show_history',true,120); $uid = 2;
ob_start(); $class::page(); $html = ob_get_clean(); $uid = 1;
expect($option_reads[$class::HISTORY] === 1 && strpos($html,'HistoryOnly') === false, 'History request is isolated to the requesting administrator');
$auto->invoke(null,true); $class::deactivate();
expect(!get_option($class::SAVE_CONFIG) && !get_option($class::CONFIG) && count(get_option($class::HISTORY)) === 500,
    'Deactivation disables automation but preserves bounded history');


// Uploaded geodata behavior. Fictional polygons test topology and ordering;
// the optional provider-fixture runner below tests the actual download files.
function private_method($name) {
    $method = new ReflectionMethod('TSML_Time_Zone_Fix',$name);
    if (PHP_VERSION_ID < 80100) { $method->setAccessible(true); }
    return $method;
}
function drop_geodata() {
    $delete = private_method('delete_geodata');
    foreach (TSML_Time_Zone_Fix::geodata_files(true) as $id => $file) { $delete->invoke(null,$id); }
}
function fresh_geometry_cache() {
    foreach (array('geometry_cache'=>array(),'geometry_cache_bytes'=>0) as $name=>$value) {
        $property = new ReflectionProperty('TSML_Time_Zone_Fix',$name);
        if (PHP_VERSION_ID < 80100) { $property->setAccessible(true); }
        $property->setValue(null,$value);
    }
}
ob_start(); $class::page(); $html = ob_get_clean();
expect(strpos($html,'Time Zone Geodata</h2>') < strpos($html,'Automatic correction</h2>')
    && substr_count($html,'value="delete_geodata"') === count($class::geodata_files()),
    'Geodata upload and per-file delete controls precede automatic correction');
$files = $class::geodata_files();
expect($files[$east_id]['zones'] === array('America/New_York'), 'File listing preserves the uploaded IANA source identifier');
expect(is_wp_error(ingest('duplicate.geojson',$east_fixture)), 'Duplicate file content is rejected');
$invalids = array('not-json','[]',json_encode(array('type'=>'FeatureCollection','features'=>array())),
    json_encode(array('type'=>'Feature','properties'=>array('tzid'=>'not/a/timezone'),'geometry'=>array('type'=>'Polygon','coordinates'=>array(array(array(0,0),array(1,0),array(1,1),array(0,0)))))));
$all_rejected = true;
foreach ($invalids as $invalid) { $all_rejected = $all_rejected && is_wp_error($class::validate_geodata($invalid)); }
expect($all_rejected, 'Malformed JSON, metadata-only files, empty features, and unknown IANA zones are rejected');
$bad = $east_fixture; unset($bad['geometry']['type']);
expect(is_wp_error($class::validate_geodata(json_encode($bad))), 'Missing geometry type produces a validation error without warnings');
$bad = feature('America/Chicago',array(array(0,0),array(5,0),array(5,5),array(0,5)));
expect(is_wp_error($class::validate_geodata(json_encode($bad))), 'Unclosed polygon rings are rejected');
$bad = feature('America/Chicago',array(array(181,0),array(5,0),array(5,5),array(181,0)));
expect(is_wp_error($class::validate_geodata(json_encode($bad))), 'Invalid coordinate ranges are rejected');
$before = count($class::geodata_files()); $_FILES = array('geo_files'=>array('name'=>array('fake.geojson'),
    'tmp_name'=>array($test_upload_dir.'/incoming.json'),'error'=>array(UPLOAD_ERR_OK)));
$upload = private_method('upload_geodata'); $message = $upload->invoke(null);
expect(count($class::geodata_files()) === $before && strpos($message,'upload failed') !== false,
    'Upload handler rejects server paths that are not genuine PHP HTTP uploads');
$_FILES = array();
$large = $test_upload_dir.'/large.json'; file_put_contents($large,str_repeat('x',$class::MAX_FILE_BYTES+1));
$ingestion = private_method('import_geodata');
expect(is_wp_error($ingestion->invoke(null,$large,'large.geojson')), 'Per-file upload size limit is enforced before decoding'); unlink($large);
$delete = private_method('delete_geodata'); $before = $class::geodata_files();
$delete->invoke(null,'../../incoming.json');
expect($class::geodata_files() === $before && file_exists($test_upload_dir.'/incoming.json'), 'Deletion accepts registered IDs only, not arbitrary paths');

// New files invalidate old previews even if the old target timezone agrees.
$posts = $meta = array(); location(300,37.7719,-87.1112,$east); meeting(301,300);
$preview = $class::report();
$square = array(array(0,0),array(10,0),array(10,10),array(0,10),array(0,0));
$extra = ingest('other.geojson',feature('Europe/Berlin',$square));
$blocked = false; $before = $writes;
try { $class::correct($preview); } catch (RuntimeException $e) { $blocked = strpos($e->getMessage(),'Geodata files have changed') !== false; }
expect($blocked && $writes === $before, 'Changing uploaded data invalidates correction previews without writing locations');
$delete->invoke(null,$extra);

// Deleting the final available file disarms existing policies and gates every path.
$auto->invoke(null,true); $save->invoke(null,true,'weekly'); $history_count = count(get_option($class::HISTORY));
drop_geodata();
expect(!$class::has_geodata() && !get_option($class::SAVE_CONFIG) && !get_option($class::CONFIG)
    && count(get_option($class::HISTORY)) === $history_count, 'Deleting final file disables both automations and preserves history');
$before = $writes; $option_snapshot = $options;
$class::cron('weekly'); $class::retry_save(array(300=>array('updated_post_meta'=>true))); $class::flush_save_queue();
expect($writes === $before && $options === $option_snapshot, 'Scheduled, retry, and save-hook paths perform no work without geodata');
$blocked = false;
try { $class::correct($preview); } catch (RuntimeException $e) { $blocked = true; }
expect($blocked && $writes === $before, 'Direct correction call is also gated without geodata');
$nonce_ok = true; $_POST = array('operation'=>'report'); $blocked = false;
try { $class::handle(); } catch (RuntimeException $e) { $blocked = strpos($e->getMessage(),'Upload at least one') !== false; }
expect($blocked, 'Direct authenticated report POST cannot bypass no-geodata gate'); $_POST = array();
ob_start(); $class::page(); $html = ob_get_clean();
expect(strpos($html,'Automatic correction</h2>') === false && strpos($html,'Show Time Zone Fix History') === false,
    'Removing final file hides reports, automation, and history controls again');

// Polygon hole, MultiPolygon, and first-file-wins behavior.
$hole = array(array(4,4),array(6,4),array(6,6),array(4,6),array(4,4));
$id = ingest('hole.geojson',feature('Europe/Berlin',$square,array($hole)));
expect($class::lookup(2,2) === 'Europe/Berlin' && is_wp_error($class::lookup(5,5)), 'Polygon holes exclude their interior from a zone');
expect(is_wp_error($class::lookup(4,5)), 'Exact hole-boundary points are left for manual review');
$multi = feature('Pacific/Auckland',$square); $multi['geometry'] = array('type'=>'MultiPolygon','coordinates'=>array(
    array(array(array(4.5,4.5),array(5.5,4.5),array(5.5,5.5),array(4.5,5.5),array(4.5,4.5))),
    array(array(array(20,20),array(21,20),array(21,21),array(20,21),array(20,20)))));
$id2 = ingest('multipolygon.geojson',$multi);
expect($class::lookup(5,5) === 'Pacific/Auckland' && $class::lookup(20.5,20.5) === 'Pacific/Auckland', 'Later files and both MultiPolygon parts are checked when earlier files do not match');
$id3 = ingest('overlap.geojson',feature('Asia/Tokyo',$square));
expect($class::lookup(2,2) === 'Europe/Berlin', 'First uploaded file wins when multiple files cover a point');
$delete->invoke(null,$id);
expect($class::lookup(2,2) === 'Asia/Tokyo', 'Deleting the first match makes lookup use the next matching file');

drop_geodata();
$dateline = feature('Pacific/Auckland',array(array(170,-20),array(-170,-20),array(-170,-10),array(170,-10),array(170,-20)));
$id = ingest('dateline.geojson',$dateline);
expect($class::lookup(-15,179) === 'Pacific/Auckland' && $class::lookup(-15,-179) === 'Pacific/Auckland'
    && is_wp_error($class::lookup(-15,0)), 'Antimeridian polygons resolve both sides without false matches across the globe');
$collection = array('type'=>'FeatureCollection','features'=>array(feature('America/Los_Angeles',$square),
    feature('America/Phoenix',array(array(30,30),array(31,30),array(31,31),array(30,31),array(30,30)))));
$id2 = ingest('collection.json',$collection);
expect(!is_wp_error($id2) && $class::lookup(5,5) === 'America/Los_Angeles' && $class::lookup(30.5,30.5) === 'America/Phoenix',
    'FeatureCollection accepts multiple valid time zones, including non-DST Arizona');
expect($class::timezone_identifier('US/Pacific') === 'US/Pacific' && $class::timezone_identifier('Pacific/Honolulu') === 'Pacific/Honolulu',
    'Valid IANA aliases and Hawaii identifiers are accepted without replacement');
// Cache corruption is checked on a fresh load, as on the next PHP request.
$compiled = $test_upload_dir.'/tsml-time-zone-fix-geodata/'.$id2.'.lookup.json'; $original_cache = file_get_contents($compiled);
file_put_contents($compiled,'{}'); fresh_geometry_cache();
expect(is_wp_error($class::lookup(5,5)), 'Corrupt compiled geodata is rejected rather than used for corrections');
file_put_contents($compiled,$original_cache); fresh_geometry_cache();
$original = $test_upload_dir.'/tsml-time-zone-fix-geodata/'.$id.'.geojson'; unlink($original); clearstatcache();
expect(count($class::geodata_files(true)) === 2 && count($class::geodata_files()) === 1,
    'Missing original files remain deletable in the listing but are excluded from active coverage');



// Exact GeoJSON tzid storage, including pre-1.3.0 compiled uploads.
$identifiers = array('America/New_York','America/Kentucky/Louisville','America/Detroit',
    'America/Indiana/Tell_City','America/Chicago','US/Pacific');
$preserved = true;
foreach ($identifiers as $identifier) { $preserved = $preserved && $class::timezone_identifier($identifier) === $identifier; }
expect($preserved, 'Identifier validation preserves every supplied IANA region/alias without organization-specific mappings');
$compiled_feature = $class::validate_geodata(json_encode(feature('America/New_York',$square)));
expect($compiled_feature['polygons'][0]['zone'] === 'America/New_York'
    && $compiled_feature['polygons'][0]['source_zone'] === 'America/New_York', 'New York is compiled as New York, not Louisville');
$compiled_feature = $class::validate_geodata(json_encode(feature('America/Indiana/Tell_City',$square)));
expect($compiled_feature['polygons'][0]['zone'] === 'America/Indiana/Tell_City', 'Tell City is compiled without conversion to Chicago');
$compiled_feature = $class::validate_geodata(json_encode(feature('US/Pacific',$square)));
expect($compiled_feature['polygons'][0]['zone'] === 'US/Pacific', 'A valid uploaded alias is also retained exactly');
drop_geodata(); $posts = $meta = array();
$new_york_box = array(array(-80,40),array(-70,40),array(-70,45),array(-80,45),array(-80,40));
$ny_id = ingest('exact-new-york.geojson',feature('America/New_York',$new_york_box));
$cache_path = $test_upload_dir.'/tsml-time-zone-fix-geodata/'.$ny_id.'.lookup.json';
$legacy_cache = json_decode(file_get_contents($cache_path),true);
foreach ($legacy_cache['polygons'] as &$polygon) { $polygon['zone'] = 'America/Kentucky/Louisville'; } unset($polygon);
$legacy_cache_json = json_encode($legacy_cache); file_put_contents($cache_path,$legacy_cache_json);
$registry = get_option($class::GEODATA); $registry[$ny_id]['hash'] = hash('sha256',$legacy_cache_json);
update_option($class::GEODATA,$registry); fresh_geometry_cache();
expect($class::lookup(42,-74) === 'America/New_York', 'Existing normalized caches resolve their retained original source_zone without re-upload');
location(400,42,-74,'America/Kentucky/Louisville'); meeting(401,400);
location(402,42,-74,'America/New_York'); meeting(403,402);
location(404,42,-74,'US/Eastern'); meeting(405,404);
$preview = $class::report();
expect(isset($preview['rows'][400],$preview['rows'][404]) && !isset($preview['rows'][402])
    && $preview['rows'][400]['correct'] === 'America/New_York', 'Reports require exact source identity even when stored identifiers share current clock rules');
$result = $class::correct($preview); $history = get_option($class::HISTORY);
expect($result['updated'] === 2 && $meta[400]['timezone'] === array('America/New_York')
    && $meta[404]['timezone'] === array('America/New_York'), 'Manual corrections store the original tzid from pre-existing uploads exactly');
$matched_log = array_values(array_filter($history,function ($entry) { return $entry['location_id'] === 400; }));
expect(end($matched_log)['old_timezone'] === 'America/Kentucky/Louisville'
    && end($matched_log)['new_timezone'] === 'America/New_York', 'History records the exact previous and matched identifiers');
expect(!$class::report()['rows'], 'Fresh report excludes locations after their exact identifiers are saved');
$tell_city_box = array(array(-88,37),array(-86,37),array(-86,39),array(-88,39),array(-88,37));
$tc_id = ingest('exact-tell-city.geojson',feature('America/Indiana/Tell_City',$tell_city_box));
location(410,37.95,-86.77,'America/Chicago'); meeting(411,410);
$save->invoke(null,true,'weekly'); unset($events['weekly']); $class::cron('weekly'); $history = get_option($class::HISTORY);
expect($meta[410]['timezone'] === array('America/Indiana/Tell_City')
    && end($history)['trigger'] === 'scheduled' && end($history)['new_timezone'] === 'America/Indiana/Tell_City',
    'Scheduled corrections store Tell City exactly rather than normalizing to Chicago');
$auto->invoke(null,true); update_post_meta(400,'timezone','America/Kentucky/Louisville'); $class::flush_save_queue();
$history = get_option($class::HISTORY);
expect($meta[400]['timezone'] === array('America/New_York')
    && end($history)['trigger'] === 'save_hook' && end($history)['new_timezone'] === 'America/New_York',
    'Save-hook corrections use exact source identifiers and log them');
$auto->invoke(null,false); $meta[400]['timezone'] = array('America/Kentucky/Louisville');
$old_preview = $class::report(); $old_revision = array();
foreach ($class::geodata_files() as $id=>$file) { $old_revision[] = array($id,$file['hash']); }
$old_preview['geodata_revision'] = hash('sha256',wp_json_encode($old_revision));
$blocked = false; $writes_before = $writes;
try { $class::correct($old_preview); } catch (RuntimeException $e) { $blocked = strpos($e->getMessage(),'Geodata files have changed') !== false; }
expect($blocked && $writes === $writes_before, 'Pre-upgrade previews are invalidated by the exact-identifier policy without applying normalized targets');
// Never silently fall back to an old normalized value if source provenance is missing.
$without_source = $legacy_cache;
foreach ($without_source['polygons'] as &$polygon) { unset($polygon['source_zone']); } unset($polygon);
$json = json_encode($without_source); file_put_contents($cache_path,$json);
$registry = get_option($class::GEODATA); $registry[$ny_id]['hash'] = hash('sha256',$json);
update_option($class::GEODATA,$registry); fresh_geometry_cache();
expect(is_wp_error($class::lookup(42,-74)), 'A cache missing its original source identifier is rejected, never normalized as a fallback');
file_put_contents($cache_path,$legacy_cache_json); $registry[$ny_id]['hash'] = hash('sha256',$legacy_cache_json);
update_option($class::GEODATA,$registry); fresh_geometry_cache();

// History identity display and compatibility with older ID-only records.
$identity = private_method('history_user_name');
expect($identity->invoke(null,1) === 'Webmaster', 'History resolves the WordPress display name instead of User #1');
$display_names[1] = '';
expect($identity->invoke(null,1) === 'account1', 'Blank display names fall back to the username'); unset($display_names[1]);
expect($identity->invoke(null,0) === 'System / background', 'Background correction actor is identified as system');
$deleted_users = array(77);
expect($identity->invoke(null,77,'Former Webmaster') === 'Former Webmaster'
    && $identity->invoke(null,77) === 'Deleted user (#77)', 'Deleted accounts retain recorded names; old nameless records have a clear fallback');
$display_names[1] = 'Renamed Webmaster';
expect($identity->invoke(null,1,'Webmaster') === 'Webmaster', 'New history entries preserve the name at the time of the change'); unset($display_names[1]);
$history = get_option($class::HISTORY); $last_entry = end($history);
expect(isset($last_entry['user_name'],$last_entry['authorized_by_name'])
    && $last_entry['user_name'] === 'Webmaster' && $last_entry['authorized_by_name'] === 'Webmaster',
    'New corrections record both actor and authorizing administrator names while retaining IDs');
$legacy = $last_entry; unset($legacy['user_name'],$legacy['authorized_by_name']);
$legacy['user_id'] = 1; $legacy['authorized_by'] = 1;
update_option($class::HISTORY,array($legacy));
$render_history = private_method('history'); ob_start(); $render_history->invoke(null); $html = ob_get_clean();
expect(strpos($html,'Webmaster') !== false && strpos($html,'Authorized by Webmaster') !== false
    && strpos($html,'User #1') === false && strpos($html,'Authorized by user #') === false,
    'Legacy ID-only history renders names for both actor and authorizer');
$legacy['user_id'] = 0; update_option($class::HISTORY,array($legacy));
ob_start(); $render_history->invoke(null); $html = ob_get_clean();
expect(strpos($html,'System / background') !== false && strpos($html,'Authorized by Webmaster') !== false,
    'Background history shows its authorizing administrator by name');
$legacy['user_id'] = 1; $legacy['user_name'] = '<script>name</script>';
$legacy['authorized_by_name'] = '<b>Admin</b>'; update_option($class::HISTORY,array($legacy));
ob_start(); $render_history->invoke(null); $html = ob_get_clean();
expect(strpos($html,'&lt;script&gt;name&lt;/script&gt;') !== false && strpos($html,'<script>name</script>') === false
    && strpos($html,'&lt;b&gt;Admin&lt;/b&gt;') !== false, 'Stored user names are escaped before history display');
update_option($class::HISTORY,$history); $deleted_users = array();

// Optional actual provider fixtures supplied by the validation runner. No
// provider data is bundled or installed as default runtime coverage.
if (isset($provider_files)) {
    drop_geodata();
    $all_added = true;
    foreach ($provider_files as $name=>$body) {
        $result = ingest($name,gzdecode(base64_decode($body)));
        if (is_wp_error($result)) { echo $name . ': ' . $result->get_error_message() . PHP_EOL; $all_added = false; }
    }
    expect($all_added, 'Actual Geoapify files validate and remain individually registered');
    $all_matched = true;
    foreach ($provider_points as $p) {
        $actual = $class::lookup($p[1],$p[0]);
        if ($p[2] === null ? !is_wp_error($actual) : $actual !== $p[2]) { echo 'Coordinate mismatch: '.json_encode($p).PHP_EOL; $all_matched=false; }
    }
    expect($all_matched, count($provider_points) . ' actual-provider coordinate checks agree with independent Shapely reference');
}
echo "All isolated tests passed. No live WordPress records were touched.\n";
