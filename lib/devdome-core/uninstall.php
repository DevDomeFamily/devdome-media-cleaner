<?php
/**
 * Shared-core uninstall coordination. Each DevDome plugin's uninstall.php calls
 * devdcorev1_uninstall_cleanup() with its OWN plugin basename. The shared-core artifacts
 * (the daily feed cron + the cached feed option) are removed only when the plugin being
 * uninstalled is the LAST DevDome plugin still installed — so removing one plugin never
 * orphans the core for the others. (The beacon flood-guard transients auto-expire on their
 * own, so there's nothing to sweep.)
 */

defined('ABSPATH') || exit;

if (!function_exists('devdcorev1_uninstall_cleanup')) {
    function devdcorev1_uninstall_cleanup($self_basename)
    {
        // Detect suite plugins dynamically (a hardcoded list goes stale as the suite
        // grows): any OTHER installed devdome-*/devdome-*.php plugin that vendors the
        // shared core still needs the shared artifacts.
        // The plugins folder is asked from WordPress' own filesystem class. When that class cannot be loaded it
        // cannot be told whether another DevDome plugin is still installed: the shared rows are kept.
        try {
            if (!class_exists('WP_Filesystem_Base')) {
                @include_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
            }
            if (class_exists('WP_Filesystem_Base') && !class_exists('WP_Filesystem_Direct')) {
                @include_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
            }
        } catch (Throwable $e) {
            return; // (a class file that is cut off: the same as one that is not there)
        }
        if (!class_exists('WP_Filesystem_Direct')) {
            return;
        }
        $fs_direct   = new WP_Filesystem_Direct(false);
        $plugins_dir = rtrim(str_replace('\\', '/', (string) $fs_direct->wp_plugins_dir()), '/');
        // The plugin being removed is still on disk while this runs. A list that does not hold it is cut short or
        // stale (Codex round 1) and proves nothing about the others: the shared rows are kept.
        $listed = get_plugins();
        if (!is_array($listed) || !isset($listed[$self_basename])) {
            return;
        }
        // The folders themselves are asked too: a plugin WordPress does not list (unreadable header, a list cached
        // before it was uploaded) still uses the shared core.
        $self_dir = dirname((string) $self_basename);
        $names = function_exists('scandir') ? @scandir($plugins_dir) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a folder that cannot be listed is handled on the next line.
        if (!is_array($names)) {
            return; // the plugins folder could not be listed: nothing is proved, the shared rows are kept
        }
        foreach ($names as $name) {
            if ('.' === $name || '..' === $name || $name === $self_dir) {
                continue;
            }
            if (preg_match('/^\\.[A-Za-z0-9._-]+\\.stale-[0-9]{14}-[0-9]{4}$/', $name)) {
                continue; // a folder the update healer set aside: a leftover, not an installed plugin (single-site pass 1)
            }
            if (is_dir($plugins_dir . '/' . $name . '/lib/devdome-core')) {
                return; // another DevDome plugin still uses the shared core: keep it
            }
            if (is_dir($plugins_dir . '/' . $name) && !is_readable($plugins_dir . '/' . $name)) {
                return; // a plugin folder that cannot be looked into may be one
            }
            // ...and so may one whose inside cannot be inspected (Codex rounds 3 and 4): a folder PHP may list but not
            // enter shows the names and answers "no" to every question about them.
            foreach (array('', '/lib') as $sub) {
                $inside = is_dir($plugins_dir . '/' . $name . $sub) ? @scandir($plugins_dir . '/' . $name . $sub) : array(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the failure is the answer.
                if (!is_array($inside) || in_array('' === $sub ? 'lib' : 'devdome-core', $inside, true) && !is_dir($plugins_dir . '/' . $name . $sub . '/' . ('' === $sub ? 'lib' : 'devdome-core'))) {
                    return;
                }
            }
        }
        foreach (array_keys($listed) as $p) {
            if ($p === $self_basename) {
                continue;
            }
            // Any folder name (core 1.7.18, audit CORE-P2-1): a DevDome plugin kept in a renamed folder still uses the
            // shared core, and the old "devdome-*/devdome-*.php" test declared the suite gone and wiped its connection.
            if ('.' === dirname($p)) {
                continue; // a single-file plugin has no lib folder
            }
            if (is_dir($plugins_dir . '/' . dirname($p) . '/lib/devdome-core')) {
                return; // another DevDome plugin still uses the shared core — keep it
            }
        }

        // Last one out — remove the shared-core artifacts.
        wp_unschedule_hook('devdcorev1_refresh_feeds'); // argument-independent (DeepSeek core round 1)
        delete_site_transient('devdcorev1_hub_catalog_remote'); // the 12 h remote catalog is a SITE transient, outside the sweep below
        delete_option('devdcorev1_feeds');
        delete_transient('devdcorev1_feed_init');

        // ...and the shared hub/account state written by the bundled hub.
        delete_option('devdcorev1_account_connected');
        delete_option('devdcorev1_connected_at');
        delete_option('devdcorev1_hub_connect_dismissed');
        delete_option('devdcorev1_connect_started');
        delete_option('devdcorev1_connrt_last'); // core 1.7.15: the hub's connect re-poll handle
        delete_option('devdcorev1_inventory_consent');
        $GLOBALS['devdcorev1_own_write'] = true; // not a plugin's Disconnect, should a newer core copy still be listening
        delete_option('devdcorev1_connection_gen');
        delete_option('devdcorev1_conn_rev');     // core 1.7.18
        delete_option('devdcorev1_connect_started_rev'); // core 1.7.18
        delete_option('devdcorev1_identity_acct');        // core 1.7.18
        delete_option('devdcorev1_connect_rts');          // core 1.7.18
        delete_option('devdcorev1_conn_paused');          // core 1.7.18
        delete_option('devdcorev1_identity_seq');         // core 1.7.18
        delete_option('devdcorev1_disc_gen');             // core 1.7.18
        delete_option('devdcorev1_identity_rev'); // core 1.7.18
        // Core audit 2026-10-16: the Analytics mention card dismissal (1.7.13), the update-heal records
        // (1.7.2) and the per-user "Report a bug" bubble flag (1.7.0) were never swept.
        delete_option('devdcorev1_an_card_dismissed');
        delete_option('devdcorev1_heal_leftovers');
        delete_option('devdcorev1_heal_untracked');
        delete_metadata('user', 0, 'devdcorev1_bug_hint_seen', '', true);
        // The connection itself (core 1.6.1): identifiers, the site token, the cached account
        // and connection state, and every short-lived connect/beacon transient.
        foreach (array('devdcorev1_telemetry', 'devdcorev1_telemetry_salt', 'devdcorev1_site_id', 'devdcorev1_site_token', 'devdcorev1_account_id', 'devdcorev1_account_email', 'devdcorev1_account', 'devdcorev1_conn_state', 'devdcorev1_conn_checked', 'devdcorev1_hub_catalog') as $opt) {
            delete_option($opt);
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall sweep of this library's own transients.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
            $wpdb->esc_like('_transient_devdcorev1_') . '%',
            $wpdb->esc_like('_transient_timeout_devdcorev1_') . '%'
        ));
    }
}
