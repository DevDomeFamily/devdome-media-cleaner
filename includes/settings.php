<?php
/**
 * Settings storage — a single name/value table (the suite's Bot Protection /
 * Redirect Manager convention) with a process-level read cache. Arrays are
 * serialized on write and unserialized with allowed_classes => false on read.
 */

defined('ABSPATH') || exit;
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- every query targets this plugin's own fixed-name tables ($wpdb->prefix . 'devdsame_*') or core tables filtered by hardcoded key allowlists; table names never contain user input and all values are bound through $wpdb->prepare() (IN() lists use counted %s placeholders built with array_fill()).

function devdsame_settings_table()
{
    global $wpdb;
    return $wpdb->prefix . 'devdsame_settings';
}

/** Read a setting, falling back to $default when unset. Arrays are unserialized. */
function devdsame_get_setting($name, $default = '')
{
    global $wpdb;

    $table = devdsame_settings_table(); // the cache is per table: another site of the network has settings of its own
    if (!isset($GLOBALS['devdsame_cache'][$table]) || !is_array($GLOBALS['devdsame_cache'][$table])) {
        $GLOBALS['devdsame_cache'][$table] = array();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- internal prefix table; whole-table read cached for the request in $GLOBALS.
        $rows = $wpdb->get_results("SELECT setting_name, setting_value FROM $table", ARRAY_A);
        if ($wpdb->last_error !== '') {
            // A failed read is not an empty table: hand back the default, cache nothing, and flag
            // it so a running scan can stop instead of treating protections as unset.
            unset($GLOBALS['devdsame_cache'][$table]);
            if (function_exists('devdsame_db_read_failed')) {
                devdsame_db_read_failed();
            }
            return $default;
        }
        if ($rows) {
            foreach ($rows as $r) {
                $GLOBALS['devdsame_cache'][$table][$r['setting_name']] = $r['setting_value'];
            }
        }
    }

    if (!array_key_exists($name, $GLOBALS['devdsame_cache'][$table])) {
        return $default;
    }

    $value = $GLOBALS['devdsame_cache'][$table][$name];
    $unser = @unserialize($value, array('allowed_classes' => false));
    if ($unser !== false || $value === 'b:0;') {
        return $unser;
    }
    return $value;
}

/** Write a setting (insert or update). Arrays are serialized. Invalidates the cache. Refuses inside a failed guard window (DESIGN.md 24). */
function devdsame_update_setting($name, $value)
{
    if (function_exists('devdsame_db_guard_active') && devdsame_db_guard_active()) {
        return false; // no write after a failed read inside this action
    }
    return devdsame_raw_write_setting($name, $value);
}

/**
 * The write itself. Only devdsame_update_setting() and devdsame_record_error() call it: the error record is
 * the one write that must land AFTER a failure (it is how the failure is reported), every other write refuses.
 */
function devdsame_raw_write_setting($name, $value)
{
    global $wpdb;
    $table = devdsame_settings_table();
    $stored = is_array($value) ? serialize($value) : $value;

    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- internal prefix table; values bound via prepare; settings table is not cacheable.
    $result = $wpdb->query($wpdb->prepare(
        "INSERT INTO $table (setting_name, setting_value) VALUES (%s, %s)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
        $name,
        $stored
    ));

    unset($GLOBALS['devdsame_cache']);
    // false = the query failed. 0 rows is fine: MySQL reports 0 when the value did not change.
    return $result !== false;
}

/**
 * CDN base URLs as the Settings form and the Abilities API store them: one absolute URL per entry,
 * trailing slash dropped, invalid or empty lines skipped. Returns the stored map (url => '').
 */
function devdsame_sanitize_cdn_list($lines)
{
    $cdn = array();
    foreach ((array) $lines as $line) {
        $line = trim((string) $line);
        if ($line === '') {
            continue;
        }
        $url = esc_url_raw($line);
        if ($url !== '' && preg_match('#^https?://#i', $url) && filter_var($url, FILTER_VALIDATE_URL)) {
            $cdn[untrailingslashit($url)] = '';
        }
    }
    return $cdn;
}

/** Never-scan folders as stored: uploads-relative, no traversal, no leading or trailing slashes, unique. */
function devdsame_sanitize_folder_list($lines)
{
    $nf = array();
    foreach ((array) $lines as $line) {
        $line = trim(str_replace('..', '', (string) $line), " \t/\\");
        if ($line !== '') {
            $nf[] = devdsame_clean_line($line);
        }
    }
    return array_values(array_unique(array_filter($nf)));
}

/** sanitize_text_field() that keeps %20 and friends: the WordPress function deletes every %XX, and "client%2Dfiles" became another folder. */
function devdsame_clean_line($text)
{
    $mark = "\xEE\x80\xA5"; // a private-use character stands in for the percent sign
    return str_replace($mark, '%', sanitize_text_field(str_replace('%', $mark, (string) $text)));
}

/** A posted text field as typed (valid UTF-8). Callers have verified the nonce, and clean the value for its own format before storing it. */
function devdsame_posted($key)
{
    return isset($_POST[$key]) && is_string($_POST[$key]) ? wp_check_invalid_utf8(wp_unslash($_POST[$key])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see above: the typed text is compared with what is stored
}

/** The lines of a list field: what is on the list plus what was typed beside it and not added yet. $exact keeps the spaces at the ends of a line. */
function devdsame_posted_lines($store, $editor, $exact = false)
{
    $lines = (array) preg_split('/\r\n|\r|\n/', devdsame_posted($store) . "\n" . devdsame_posted($editor));
    if (!$exact) {
        $lines = array_map('trim', $lines);
    }
    return array_values(array_unique(array_filter($lines, function ($line) use ($exact) { return ($exact ? $line : trim($line)) !== ''; })));
}

/** A mark of the settings the form shows: an older form never undoes a newer change in silence. */
function devdsame_settings_mark()
{
    $now = array();
    foreach (array('recent_upload_protection_days', 'scheduled_scan_days', 'scheduled_scan_days_last', 'scheduled_scan', 'auto_delete_after_days', 'confidence_threshold', 'protect_recent', 'protect_woocommerce', 'protect_theme_assets', 'cdn_mappings', 'never_scan_folders', 'email_notifications', 'notification_frequency_days', 'unused_growth_alert', 'unused_growth_alert_last') as $name) {
        $now[$name] = devdsame_get_setting($name, null);
    }
    return md5((string) wp_json_encode($now));
}

/**
 * One settings save at a time, per site: the comparison of the mark and the write belong together. The lock is a row in
 * the options table, the same for everybody: named database locks do not exist on every host, and two kinds of lock let
 * two saves in. A row older than three minutes belongs to a request that died. False = another save is running.
 */
function devdsame_settings_lock($take)
{
    global $wpdb;
    $held = isset($GLOBALS['devdsame_lock_row']) ? $GLOBALS['devdsame_lock_row'] : null;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- a lock: nothing to cache
    if (!$take) {
        if ($held !== null) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = 'devdsame_settings_lock' AND option_value = %s", $held));
        }
        unset($GLOBALS['devdsame_lock_row']);
        return true;
    }
    if ($held !== null) {
        return true;
    }
    $me = time() . '|' . wp_generate_password(12, false);
    for ($i = 0; $i < 5; $i++) {
        $took = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('devdsame_settings_lock', %s, 'no')", $me)) === 1;
        if (!$took) {
            $old = (string) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'devdsame_settings_lock'");
            $took = $old !== '' && time() - (int) $old > 3 * MINUTE_IN_SECONDS
                && $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'devdsame_settings_lock' AND option_value = %s", $me, $old)) === 1;
        }
        if ($took) {
            $GLOBALS['devdsame_lock_row'] = $me;
            add_action('shutdown', function () { devdsame_settings_lock(false); }); // a request that ended in an error answer
            unset($GLOBALS['devdsame_cache']); // what the other save stored is seen from here on
            return true;
        }
        sleep(1);
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery
    return false;
}

/**
 * True when this request holds no lock, or still owns it: its time is renewed, and inside a transaction the row stays
 * taken until the write is committed. A save that slept longer than its lock writes nothing over a newer one.
 */
function devdsame_settings_lock_hold()
{
    global $wpdb;
    if (!isset($GLOBALS['devdsame_lock_row'])) {
        return true;
    }
    $mine = $GLOBALS['devdsame_lock_row'];
    $next = time() . strstr($mine, '|');
    // phpcs:disable WordPress.DB.DirectDatabaseQuery -- compare-and-set on this request's own lock
    if ($wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = 'devdsame_settings_lock' AND option_value = %s", $next, $mine)) === 1) {
        $GLOBALS['devdsame_lock_row'] = $next;
        return true;
    }
    $now = (string) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'devdsame_settings_lock' FOR UPDATE");
    // phpcs:enable WordPress.DB.DirectDatabaseQuery
    return $now === $mine; // the same second: there was nothing to change
}

/**
 * Write settings as one unit and read them back. Returns the names that are NOT stored as requested (empty = all saved).
 * $unchanged tells after a failure whether every setting is still what it was before.
 */
function devdsame_write_settings($writes, &$unchanged = null)
{
    global $wpdb;
    $before = array();
    foreach ($writes as $name => $value) {
        $before[$name] = devdsame_get_setting($name, null);
    }
    $ok = $wpdb->query('START TRANSACTION') !== false && devdsame_settings_lock_hold(); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- several rows, one save
    foreach ($writes as $name => $value) {
        $ok = $ok && devdsame_update_setting($name, $value);
    }
    $ok = $ok && $wpdb->query('COMMIT') !== false; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above
    if (!$ok) {
        $wpdb->query('ROLLBACK'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see above
    }
    unset($GLOBALS['devdsame_cache']);
    $failed = array();
    $unchanged = true;
    foreach ($writes as $name => $value) {
        $stored = devdsame_get_setting($name, null);
        $unchanged = $unchanged && $stored === $before[$name];
        if (is_array($value) ? ($stored != $value) : ((string) $stored !== (string) $value)) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- arrays compare by content
            $failed[] = $name;
        }
    }
    return $failed;
}

/** Convenience: read an array setting, always returning an array. */
function devdsame_get_array($name, $default = array())
{
    $v = devdsame_get_setting($name, $default);
    return is_array($v) ? $v : (array) $default;
}

/** Read an integer setting. */
function devdsame_get_int($name, $default = 0)
{
    return (int) devdsame_get_setting($name, $default);
}
