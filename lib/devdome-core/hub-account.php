<?php
/**
 * DevDome Tools — suite-wide account connection state + disconnect handler.
 *
 * The account exists for one user-facing purpose: the optional DevDome Monitoring service
 * (email alerts + the account dashboard). This file holds the server-verified
 * connection-state helper and the hub Disconnect handler. Nothing here gates any feature.
 */

defined('ABSPATH') || exit;

/**
 * Site identity = the DOMAIN (owner 2026-09-13). On a subdirectory multisite every blog shares
 * the network's host, so every blog shares ONE token and ONE site id: reads and writes of the two
 * identity options are routed to the main site through option filters, which covers every
 * plugin's own get_option() calls without touching them. Subdomain multisite blogs keep their own
 * host and their own identity, and so does a subdirectory blog mapped to its own domain (core 1.7.11).
 * Connection state stays per blog: each blog presses Connect once and the server treats it as the
 * same site. Core 1.7.0.
 */
if (!function_exists('devdcorev1_shared_identity')) {
    function devdcorev1_shared_identity()
    {
        return devdcorev1_identity_owner() > 0;
    }
    /**
     * The blog that holds the identity the CURRENT blog shares, or 0 when the current blog has its own.
     * Evaluated each time: switch_to_blog() can change the answer within one request. Everything is asked for the
     * network the current blog belongs to (core 1.7.18, Codex round 1): network_home_url() and is_main_site() answer
     * for the network the request STARTED on, which is another one after a switch across networks.
     */
    function devdcorev1_identity_owner()
    {
        if (!(function_exists('is_multisite') && is_multisite()
            && function_exists('is_subdomain_install') && !is_subdomain_install())) {
            return 0;
        }
        $site = function_exists('get_site') ? get_site() : null;
        $main = (int) get_main_site_id($site ? (int) $site->network_id : null);
        if ($main <= 0 || $main === (int) get_current_blog_id()) {
            return 0;
        }
        // Core 1.7.11: identity = the DOMAIN, so a subsite MAPPED to its own domain is its own site. It shares
        // the network's token + Site ID only while its host is still the network's host (Codex, Analytics 1.1.5).
        // The network's own domain, as network_home_url() gives it for the network the request started on (Codex
        // round 2): not the main blog's home, which may be mapped to another domain, and no blog switch per read.
        $net       = ($site && function_exists('get_network')) ? get_network((int) $site->network_id) : null;
        $blog_host = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        $net_host  = ($net && isset($net->domain)) ? strtolower((string) wp_parse_url('http://' . $net->domain, PHP_URL_HOST)) : '';
        return ('' !== $blog_host && $blog_host === $net_host) ? $main : 0;
    }
    /**
     * pre_option_<identity option>: on a blog that shares the network identity, the main site's value.
     * Decided on EVERY call (core 1.7.18, audit CORE-P1-1): the filters used to be installed for the blog the request
     * started on, so after switch_to_blog() a mapped-domain blog read (and could overwrite) the network's token, and
     * a request that started on the main site never shared at all. No copy is kept here either: WordPress caches the
     * main site's option itself, per blog.
     */
    function devdcorev1_identity_read($pre, $option, $reset = null)
    {
        static $reading = false;
        if (null !== $reset || $reading) {
            return $pre; // get_blog_option() below asking the main site: the blog's own row
        }
        $reading = true; // also covers the home_url() reads devdcorev1_identity_owner() makes
        $owner   = devdcorev1_identity_owner();
        if ($owner <= 0) {
            $reading = false;
            return $pre; // not a sharing blog right now: the blog's own row
        }
        $value   = (string) get_blog_option($owner, $option, '');
        $reading = false;
        return $value;
    }
    /** pre_update_option_<identity option>: on a sharing blog the write lands on the main site; the local row is never written. */
    function devdcorev1_identity_write($value, $old_value, $option)
    {
        static $writing = false;
        $owner = $writing ? 0 : devdcorev1_identity_owner();
        if ($owner <= 0) {
            return $value; // the blog's own row (also update_blog_option() below, which fires this same filter on the main site)
        }
        $writing = true;
        update_blog_option($owner, $option, $value);
        $writing = false;
        return $old_value; // unchanged locally = WordPress skips the local write
    }
    // Hooked on every blog of a subdirectory network; each call decides for the blog that is current at that moment.
    // devdcorev1_identity_rev (1.7.18) is the identity's revision: one value for every blog that shares the identity.
    if (function_exists('is_multisite') && is_multisite() && function_exists('is_subdomain_install') && !is_subdomain_install()) {
        foreach (array('devdcorev1_site_id', 'devdcorev1_site_token', 'devdcorev1_identity_rev', 'devdcorev1_identity_seq') as $devdcorev1_o) {
            add_filter('pre_option_' . $devdcorev1_o, 'devdcorev1_identity_read', 10, 2);
            add_filter('pre_update_option_' . $devdcorev1_o, 'devdcorev1_identity_write', 10, 3);
        }
        unset($devdcorev1_o);
    }
}

/**
 * The identity revision (core 1.7.18, audit CORE-P1-3 / P1-4 / P1-5): a random value that changes on every
 * Disconnect and every host change. A pending Connect, a stored connection and an inventory consent each name the
 * revision they were made under and are dead the moment it changes: a second open Connect cannot finish after a
 * Disconnect, a late account answer cannot write "connected" back, and on a subdirectory network (one shared
 * identity, the revision lives on the main site) a Disconnect on one blog ends the connection of every blog.
 */
if (!function_exists('devdcorev1_identity_rev')) {
    /** An option straight from the table (never this request's cache): another request may have changed it. */
    function devdcorev1_fresh_option($name)
    {
        global $wpdb;
        $main = in_array($name, array('devdcorev1_identity_rev', 'devdcorev1_identity_seq', 'devdcorev1_site_token', 'devdcorev1_site_id'), true) ? devdcorev1_identity_owner() : 0;
        if ($main) {
            switch_to_blog($main);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- must see another request's write, not this request's cache.
        $value = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name));
        if ($main) {
            restore_current_blog();
        }
        return null === $value ? '' : (string) $value;
    }
    function devdcorev1_identity_rev($fresh = false)
    {
        return $fresh ? devdcorev1_fresh_option('devdcorev1_identity_rev') : (string) get_option('devdcorev1_identity_rev', '');
    }
    /**
     * A new revision, read back from the table. '' when the database did not keep it. $first marks the very first
     * revision of an identity ("0-" in front): it is created by a Connect, not by a Disconnect, so connections and
     * consents made before revisions existed (core older than 1.7.18, they name none) stay valid under it.
     */
    function devdcorev1_identity_rev_rotate($first = false)
    {
        $new = ($first ? '0-' : '') . wp_generate_password(24, false);
        if ($first) {
            // Insert only when there is none (Codex round 1): a Disconnect that wrote its revision a moment ago must
            // not be overwritten by a Connect that read "no revision yet". Whatever row won is the revision.
            $owner = devdcorev1_identity_owner();
            if ($owner) {
                switch_to_blog($owner);
            }
            // One statement that leaves an existing row alone (Codex round 2): add_option() checks first and then
            // writes with ON DUPLICATE KEY UPDATE, so it can still replace a row that appeared in between.
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- insert-if-absent has no options API.
            $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", 'devdcorev1_identity_rev', $new));
            wp_cache_delete('devdcorev1_identity_rev', 'options');
            wp_cache_delete('notoptions', 'options');
            wp_cache_delete('alloptions', 'options');
            if ($owner) {
                restore_current_blog();
            }
            return devdcorev1_identity_rev(true);
        }
        update_option('devdcorev1_identity_rev', $new, false);
        return devdcorev1_identity_rev(true) === $new ? $new : '';
    }
    /**
     * A plugin's own Connect (Codex round 3). DevDome Analytics has its own Connect button: it writes
     * devdcorev1_connect_started, then devdcorev1_account_id and devdcorev1_connected_at itself and knows nothing
     * about revisions. These two hooks give such a connect the same binding the hub's own Connect has, without a
     * change in the plugin: the start is tied to the revision of that moment, and the finished connection gets its
     * own connection id (so an inventory consent given to an earlier account never speaks for it) and the revision,
     * but only when no Disconnect happened since its start. $GLOBALS['devdcorev1_own_write'] marks the hub's own writes.
     */
    function devdcorev1_foreign_connect_started()
    {
        if ((int) get_option('devdcorev1_connect_started', 0) > 0) {
            delete_option('devdcorev1_conn_paused'); // a new Connect, the hub's or a plugin's: what finishes it is a new connection
        }
        if (empty($GLOBALS['devdcorev1_own_write']) && (int) get_option('devdcorev1_connect_started', 0) > 0) {
            update_option('devdcorev1_connect_started_rev', devdcorev1_identity_rev(true), false);
        }
    }
    /** The home host of the blog the identity lives on: what a new site id must be (Codex round 5). */
    function devdcorev1_identity_host()
    {
        $owner = devdcorev1_identity_owner();
        if ($owner) {
            switch_to_blog($owner);
        }
        $host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        if ($owner) {
            restore_current_blog();
        }
        return $host;
    }
    /**
     * The account this identity is connected to, one row where the identity lives (Codex round 5). True when $acct
     * is ANOTHER account than the one recorded: the blogs that share the identity then hold permissions that were
     * given for the earlier account, and the caller ends them by a new revision.
     */
    function devdcorev1_identity_account($acct, $connect = false)
    {
        $owner = devdcorev1_identity_owner();
        if ($owner) {
            switch_to_blog($owner);
        }
        $had = (string) get_option('devdcorev1_identity_acct', '');
        if ('' !== $had && $had !== (string) $acct) {
            update_option('devdcorev1_identity_acct', (string) $acct, false);
        }
        if ($owner) {
            restore_current_blog();
        }
        if ('' !== $had) {
            return $had !== (string) $acct;
        }
        // No row yet = a network connected before 1.7.18 (Codex round 7). A Connect that finishes now is an
        // account change when any blog that shares the identity still holds another account: asked on the blogs'
        // own rows, until the row above exists and answers.
        $other = false;
        if ($connect) {
            // This site's own rows first (single-site pass 3): the account id it still stores, or the one its last
            // verdict named when a plugin's Connect has already rewritten the id.
            $st0 = get_option('devdcorev1_conn_state', null);
            // The account the server last CONFIRMED for this blog decides alone when there is one, as it does for
            // the other blogs below (Codex review 10 Dec 2026): a blog that still stores the id of an account it
            // was moved away from is no account change when it connects to the account it was confirmed on. The
            // hub hands that account over, because it writes its fail-closed verdict before it asks here.
            $held0 = isset($GLOBALS['devdcorev1_own_confirmed']) ? (string) $GLOBALS['devdcorev1_own_confirmed'] : ((is_array($st0) && !empty($st0['ok']) && !empty($st0['account_id'])) ? (string) $st0['account_id'] : '');
            unset($GLOBALS['devdcorev1_own_confirmed']);
            foreach ('' !== $held0 ? array($held0) : array((string) get_option('devdcorev1_account_id', ''), (is_array($st0) && !empty($st0['account_id'])) ? (string) $st0['account_id'] : '') as $mine0) {
                if ('' !== $mine0 && $mine0 !== (string) $acct) {
                    $other = true;
                }
            }
        }
        foreach ((!$other && function_exists('devdcorev1_sharing_blog_ids')) ? devdcorev1_sharing_blog_ids() : array() as $id) {
            switch_to_blog((int) $id);
            // The account the server last confirmed for that blog comes before the id it stores (Codex round 8):
            // an older blog can keep the id of an account it was moved away from.
            $st    = get_option('devdcorev1_conn_state', null);
            $their = (is_array($st) && !empty($st['ok']) && !empty($st['account_id'])) ? (string) $st['account_id'] : (string) get_option('devdcorev1_account_id', '');
            restore_current_blog();
            if ('' !== $their && $their !== (string) $acct) {
                $other = true;
                break;
            }
        }
        // The row is written by a Connect, or by an account check that found every blog on this same account
        // (Codex round 8): a check on one blog must not settle the question for a blog that holds another account.
        if ($connect || !$other) {
            if ($owner) {
                switch_to_blog($owner);
            }
            update_option('devdcorev1_identity_acct', (string) $acct, false);
            if ($owner) {
                restore_current_blog();
            }
        }
        return $connect && $other;
    }
    /**
     * The plugin wrote the connected-at stamp (Codex round 4: the stamp, not the account id, because WordPress fires
     * no hook when the same account id is written again). A stamp = its Connect finished. An emptied stamp alone is
     * NOT a Disconnect (Codex round 5): the plugin also empties it when its own status address answers 401 or 403,
     * which a firewall can do. Its Disconnect is the emptied stamp FOLLOWED, in the same request, by the removal of
     * the account id: devdcorev1_foreign_disconnected().
     */
    function devdcorev1_foreign_stamp($old, $new)
    {
        if (!empty($GLOBALS['devdcorev1_own_write'])) {
            return;
        }
        $old   = is_scalar($old) ? (string) $old : '';
        $new   = is_scalar($new) ? (string) $new : '';
        $acct  = (string) get_option('devdcorev1_account_id', '');
        $state = get_option('devdcorev1_conn_state', null);
        $live  = devdcorev1_identity_rev_covers((string) get_option('devdcorev1_conn_rev', ''));
        $gen   = (string) get_option('devdcorev1_connection_gen', '');
        if ('' === $new) {
            // Remembered now, while the rows that prove a live connection are still there.
            $GLOBALS['devdcorev1_foreign_end'] = $live && ('' !== $old || '' !== $acct || (is_array($state) && !empty($state['ok'])));
            // The plugin also empties the stamp when its status address refuses it (401 / 403). When the same
            // connection is stamped again later for the same account, with no Connect in between, it is the same
            // connection and keeps its permission (Codex round 6): remembered by its connection id.
            if ($live && '' !== $old && '' !== $acct && strlen($gen) >= 20) {
                update_option('devdcorev1_conn_paused', array('gen' => $gen, 'acct' => $acct), false);
            }
            return;
        }
        if ('' === $acct) {
            return;
        }
        $paused = get_option('devdcorev1_conn_paused', null);
        delete_option('devdcorev1_conn_paused');
        if ($live && '' === $old && is_array($paused) && isset($paused['gen'], $paused['acct']) && strlen($gen) >= 20
            && hash_equals($gen, (string) $paused['gen']) && $acct === (string) $paused['acct']) {
            delete_transient('devdcorev1_conn_checked'); // the next read asks the server
            delete_transient('devdcorev1_conn_backoff');
            return; // the paused connection resumed: same connection id, same account, its permission stays
        }
        // (An empty earlier stamp too, single-site pass 3: the plugin stamps again after a refused status call, and by
        // then the core may hold a verdict for an account the site was moved to meanwhile.)
        if ($live && is_array($state) && !empty($state['ok']) && isset($state['account_id']) && (string) $state['account_id'] === $acct
            && strlen((string) get_option('devdcorev1_connection_gen', '')) >= 20) {
            return; // the live connection stamped again for the same account (the plugin's adoption path): nothing new, its permission stays
        }
        delete_transient('devdcorev1_conn_checked'); // the next read asks the server, whatever an earlier check cached
        delete_transient('devdcorev1_conn_backoff');
        // Every finished Connect is a new connection: its own id, and no inventory permission (the plugin's own
        // Connect screen shows no inventory text). Before anything else, on every path.
        update_option('devdcorev1_connection_gen', wp_generate_password(32, false), false);
        delete_option('devdcorev1_inventory_consent');
        devdcorev1_identity_seq_bump();
        $rev  = devdcorev1_identity_rev(true);
        $srev = get_option('devdcorev1_connect_started_rev', null);
        // The start must name the revision that is current now. No start row at all = a start made before 1.7.18
        // (a Disconnect since then leaves the word "ended" there, never nothing). A first revision ("0-") made
        // meanwhile is no Disconnect.
        $same = null === $srev || hash_equals($rev, (string) $srev) || ('' === (string) $srev && 0 === strpos($rev, '0-'));
        if ($same && devdcorev1_identity_account($acct, true)) {
            $moved = devdcorev1_identity_rev_rotate(); // another account now: what the sharing blogs were allowed under the earlier one is over
            $rev   = '' !== $moved ? $moved : $rev;
            devdcorev1_sweep_peers_later();
        }
        if (!$same) {
            update_option('devdcorev1_conn_rev', 'ended', false); // started before a Disconnect: the next state read removes it
        } elseif ('' !== $rev) {
            update_option('devdcorev1_conn_rev', $rev, false);
        } else {
            delete_option('devdcorev1_conn_rev');
        }
    }
    /**
     * The plugin's own Disconnect ends the identity's connection for every blog that shares it, exactly as the hub's
     * Disconnect does: the account id is removed after the stamp was emptied on a live connection in this request.
     */
    function devdcorev1_foreign_disconnected()
    {
        if (!empty($GLOBALS['devdcorev1_own_write']) || empty($GLOBALS['devdcorev1_foreign_end'])) {
            return;
        }
        $GLOBALS['devdcorev1_foreign_end'] = false;
        // Only the connection this Disconnect saw when its unlink left (Codex review 10 Dec 2026), the same rule the
        // end-of-request job follows: a Connect another blog finished while DevDome was answering stays.
        $job = isset($GLOBALS['devdcorev1_foreign_unlink']) && is_array($GLOBALS['devdcorev1_foreign_unlink']) && (int) $GLOBALS['devdcorev1_foreign_unlink']['blog'] === (int) get_current_blog_id() ? $GLOBALS['devdcorev1_foreign_unlink'] : null;
        // This blog's own rows first, the peers last (Codex round 2, 10 Dec 2026): the sweep of a large network takes
        // time, and a Connect started on this blog meanwhile had its request removed when the sweep came back.
        update_option('devdcorev1_conn_rev', 'ended', false);
        delete_option('devdcorev1_connect_rts');
        delete_option('devdcorev1_conn_paused');
        devdcorev1_disc_bump();
        devdcorev1_foreign_end_identity($job);
    }
    /**
     * End the identity's connection for every blog that shares it, when it is still the connection $job saw (no job =
     * nothing to compare, it ends). Decided under the lock a Connect finishes under. A lock that stays busy does not
     * cancel the Disconnect: the comparison is made without it, so what the user ended never stays connected.
     */
    function devdcorev1_foreign_end_identity($job)
    {
        $locked = devdcorev1_conn_lock(true);
        if (false === $locked) {
            $locked = devdcorev1_conn_lock(true);
        }
        $same = !is_array($job) || !isset($job['rev'], $job['seq'])
            || (devdcorev1_identity_rev(true) === (string) $job['rev'] && devdcorev1_fresh_option('devdcorev1_identity_seq') === (string) $job['seq']);
        if ($same) {
            devdcorev1_identity_rev_rotate();
        }
        if ($locked) {
            devdcorev1_conn_lock(false);
        }
        if ($same) {
            devdcorev1_connection_clear_sharing_blogs();
        }
        return $same;
    }
    /**
     * A Disconnect on THIS blog, counted on the blog itself (Codex round 8). A Disconnect that only removes the
     * blog's own rows changes neither the shared revision nor a connection id, so a Connect start whose answer is
     * still on its way, and an account check that was allowed by rows which are gone now, compare this value.
     */
    function devdcorev1_disc_bump()
    {
        update_option('devdcorev1_disc_gen', wp_generate_password(12, false), false);
    }
    /**
     * Every finished Connect on any blog that shares the identity changes this value, one row where the identity
     * lives (Codex round 8): a Disconnect that is finished at the end of its request ends the connection it saw,
     * never one that was made meanwhile.
     */
    function devdcorev1_identity_seq_bump()
    {
        update_option('devdcorev1_identity_seq', wp_generate_password(12, false), false);
    }
    /** The rows that allow an account check, straight from the table. Null = a read failed. */
    function devdcorev1_conn_evidence(&$rows = null)
    {
        global $wpdb;
        $rows = array();
        $bad  = false;
        foreach (array('devdcorev1_account_id', 'devdcorev1_connected_at', 'devdcorev1_connect_started', 'devdcorev1_connect_started_rev', 'devdcorev1_conn_state', 'devdcorev1_disc_gen') as $name) {
            $wpdb->last_error = '';
            $rows[$name]      = devdcorev1_fresh_option($name);
            $bad              = $bad || '' !== (string) $wpdb->last_error;
        }
        return $bad ? null : implode('|', $rows);
    }
    /**
     * After an account change the rows of the other blogs that share the identity are removed at the end of the
     * request, as after a Disconnect (Codex round 6): the revision already ended them for this core, but a plugin's
     * own readers go by the rows.
     */
    function devdcorev1_sweep_peers_later()
    {
        if (empty($GLOBALS['devdcorev1_sweep_peers'])) {
            $GLOBALS['devdcorev1_sweep_peers'] = true;
            add_action('shutdown', 'devdcorev1_connection_clear_sharing_blogs', 5, 0);
        }
    }
    function devdcorev1_foreign_unlink_finish()
    {
        $job = isset($GLOBALS['devdcorev1_foreign_unlink']) && is_array($GLOBALS['devdcorev1_foreign_unlink']) ? $GLOBALS['devdcorev1_foreign_unlink'] : null;
        $GLOBALS['devdcorev1_foreign_unlink'] = null;
        if (null === $job) {
            return;
        }
        $switch = function_exists('is_multisite') && is_multisite() && (int) get_current_blog_id() !== (int) $job['blog'];
        if ($switch) {
            switch_to_blog((int) $job['blog']);
        }
        global $wpdb;
        $wpdb->last_error = '';
        $rows = devdcorev1_fresh_option('devdcorev1_account_id') . devdcorev1_fresh_option('devdcorev1_connected_at') . devdcorev1_fresh_option('devdcorev1_connect_started') . devdcorev1_fresh_option('devdcorev1_conn_state');
        if ('' === $rows && '' === (string) $wpdb->last_error) { // the plugin's local Disconnect went through: nothing of a connection or a Connect is left
            foreach (array('devdcorev1_conn_state', 'devdcorev1_connect_started') as $o) {
                wp_cache_delete($o, 'options');
            }
            if (!empty($job['live']) && !empty($GLOBALS['devdcorev1_foreign_end'])) {
                $GLOBALS['devdcorev1_foreign_end'] = false; // the account id hook did not do it
                // Only the connection this Disconnect saw (Codex round 8), decided under the lock a Connect
                // finishes under: a Connect that was completed on another blog since the unlink left is a new
                // connection of the identity and stays.
                if (devdcorev1_foreign_end_identity($job)) {
                    update_option('devdcorev1_conn_rev', 'ended', false);
                }
            }
            update_option('devdcorev1_connect_started_rev', 'ended', false);
            delete_option('devdcorev1_connect_rts');
            delete_option('devdcorev1_conn_paused');
            devdcorev1_disc_bump();
        }
        if ($switch) {
            restore_current_blog();
        }
    }
    function devdcorev1_foreign_stamp_added($option, $value)
    {
        devdcorev1_foreign_stamp('', $value);
    }
    add_action('add_option_devdcorev1_connect_started', 'devdcorev1_foreign_connect_started', 10, 0);
    add_action('update_option_devdcorev1_connect_started', 'devdcorev1_foreign_connect_started', 10, 0);
    add_action('add_option_devdcorev1_connected_at', 'devdcorev1_foreign_stamp_added', 10, 2);
    add_action('update_option_devdcorev1_connected_at', 'devdcorev1_foreign_stamp', 10, 2);
    add_action('delete_option_devdcorev1_account_id', 'devdcorev1_foreign_disconnected', 10, 0);
    function devdcorev1_http_is_devdome($url)
    {
        $host = is_string($url) ? strtolower((string) wp_parse_url($url, PHP_URL_HOST)) : '';
        return 'api.devdome.com' === $host || 'analytics.devdome.com' === $host;
    }
    /**
     * Every Connect request, the hub's or a plugin's own, is tied to the revision it was started under (Codex round
     * 5). Recorded when DevDome answers the start, asked before the Claim leaves this site.
     */
    function devdcorev1_connect_request_seen($response, $args, $url)
    {
        if (devdcorev1_http_is_devdome($url) && preg_match('#/plugin/connect/start$#', (string) wp_parse_url($url, PHP_URL_PATH))
            && !is_wp_error($response) && 200 === (int) wp_remote_retrieve_response_code($response)) {
            $data = json_decode((string) wp_remote_retrieve_body($response), true);
            if (is_array($data) && isset($data['ok']) && true === $data['ok'] && !empty($data['request_token']) && is_string($data['request_token'])
                && !empty($data['nonce']) && is_string($data['nonce'])) { // the same answer the Connect handlers accept (single-site pass 2)
                devdcorev1_connect_request_record($data['request_token'], isset($GLOBALS['devdcorev1_start_rev']) ? (string) $GLOBALS['devdcorev1_start_rev'] : null);
            }
        }
        return $response;
    }
    /** Put a Connect request on record with the revision it was started under ($rev null = the current one). */
    function devdcorev1_connect_request_record($rt, $rev = null)
    {
        // A Disconnect on this blog while DevDome was answering the Start (Codex round 8): the request is not put
        // on record, so its Claim never leaves this site.
        $left = isset($GLOBALS['devdcorev1_start_disc']) && is_array($GLOBALS['devdcorev1_start_disc']) ? $GLOBALS['devdcorev1_start_disc'] : null;
        if (null !== $left && (int) $left['blog'] === (int) get_current_blog_id() && (string) $left['gen'] !== devdcorev1_fresh_option('devdcorev1_disc_gen')) {
            return;
        }
        $map = get_option('devdcorev1_connect_rts', array());
        $map = is_array($map) ? $map : array();
        $now = devdcorev1_identity_rev(true);
        foreach ($map as $k => $v) {
            if ((string) $v !== $now && !('' === (string) $v && ('' === $now || 0 === strpos($now, '0-')))) {
                unset($map[$k]); // requests the Claim would refuse anyway make room first (Codex rounds 6 and 7: the Claim's own rule)
            }
        }
        // The revision the Start LEFT under (Codex round 6): a Disconnect that lands while DevDome is still
        // answering must not hand the new revision to a request made before it.
        $map[(string) $rt] = null !== $rev ? (string) $rev : $now;
        update_option('devdcorev1_connect_rts', array_slice($map, -200, null, true), false);
        // Asked once more after the write (Codex round 2): a Disconnect that landed between the check above and this
        // write emptied the record first, and the request would have gone back on it.
        if (null !== $left && (int) $left['blog'] === (int) get_current_blog_id() && (string) $left['gen'] !== devdcorev1_fresh_option('devdcorev1_disc_gen')) {
            $map = get_option('devdcorev1_connect_rts', array());
            if (is_array($map) && isset($map[(string) $rt])) {
                unset($map[(string) $rt]);
                update_option('devdcorev1_connect_rts', $map, false);
            }
        }
    }
    add_filter('http_response', 'devdcorev1_connect_request_seen', 10, 3);
    /**
     * A plugin's status answer that arrives after a Disconnect or another Connect is about a connection that is gone
     * (single-site pass 1): the plugin never sees it, so it cannot stamp the site connected again.
     */
    function devdcorev1_status_answer_seen($response, $args, $url)
    {
        if (!isset($GLOBALS['devdcorev1_status_basis']) || !devdcorev1_http_is_devdome($url) || !preg_match('#/plugin/status$#', (string) wp_parse_url($url, PHP_URL_PATH))) {
            return $response;
        }
        $was = (string) $GLOBALS['devdcorev1_status_basis'];
        unset($GLOBALS['devdcorev1_status_basis']);
        $now = devdcorev1_identity_rev(true) . '|' . devdcorev1_fresh_option('devdcorev1_connection_gen') . '|' . devdcorev1_fresh_option('devdcorev1_account_id') . '|' . devdcorev1_fresh_option('devdcorev1_connect_started');
        if ($was !== $now && !is_wp_error($response)) {
            return new WP_Error('devdcorev1_connect_over', 'The connection changed while DevDome was answering. Nothing was applied.');
        }
        return $response;
    }
    add_filter('http_response', 'devdcorev1_status_answer_seen', 11, 3);
    function devdcorev1_connect_request_alive($rt)
    {
        $map = get_option('devdcorev1_connect_rts', null);
        $rev = devdcorev1_identity_rev(true);
        if (is_array($map) && isset($map[$rt])) {
            return hash_equals($rev, (string) $map[$rt]) || ('' === (string) $map[$rt] && 0 === strpos($rev, '0-'));
        }
        return null === get_option('devdcorev1_connect_started_rev', null); // not recorded: only a start from before 1.7.18 may still finish
    }
    /**
     * What never leaves this site (Codex rounds 4 and 5), whichever plugin sends it: the stored token while the
     * stored site id is another host's (a clone that could not be reset yet), and the Claim of a Connect request
     * that was started before the last Disconnect.
     */
    function devdcorev1_block_stale_identity($pre, $args, $url)
    {
        if (false !== $pre || !devdcorev1_http_is_devdome($url)) {
            return $pre;
        }
        $body = isset($args['body']) ? (is_string($args['body']) ? $args['body'] : (string) wp_json_encode($args['body'])) : '';
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if (preg_match('#/plugin/connect/start$#', $path)) {
            $GLOBALS['devdcorev1_start_rev']  = devdcorev1_identity_rev(true);
            $GLOBALS['devdcorev1_start_disc'] = array('blog' => (int) get_current_blog_id(), 'gen' => devdcorev1_fresh_option('devdcorev1_disc_gen'));
        }
        if (devdcorev1_identity_stale()) {
            global $wpdb;
            $wpdb->last_error = '';
            $token = devdcorev1_fresh_option('devdcorev1_site_token');
            $sent  = $body . (isset($args['headers']) ? (string) wp_json_encode($args['headers']) : '');
            if ('' !== (string) $wpdb->last_error || ('' !== $token && false !== strpos($sent, $token))) { // a token that could not be read may be in there
                if (preg_match('#/plugin/connect/start$#', $path)) {
                    // A plugin's own Connect on a moved site (single-site pass 2): this request carries the copied
                    // token and stays here, but the identity is reset now, so the next press starts clean.
                    devdcorev1_reconcile_identity();
                }
                return new WP_Error('devdcorev1_stale_identity', 'This site was moved or copied: its DevDome identity was reset. Press Connect again.');
            }
            return $pre;
        }
        // An unlink from a blog whose own connection is already over (Codex round 6): on a shared network identity
        // the site id now belongs to the connection another blog made, and this blog has nothing left to unlink.
        // The same for the request that deletes the collected data (Codex round 6): it carries the same site id and
        // token. And a plugin's own status call from such a blog would stamp it connected again: not sent either,
        // unless a Connect is under way there.
        if (preg_match('#/plugin/(disconnect|purge|status)$#', $path, $m)) {
            $dead = devdcorev1_connection_rows_dead('status' === $m[1]);
            if ('status' === $m[1] && false === $dead) {
                // A status call needs what an account check needs (single-site pass 1): a connection, or a Connect
                // started less than two hours ago under the current revision. A start left unfinished for longer
                // allows nothing (audit CORE-P1-13), whichever plugin asks.
                $started = (int) get_option('devdcorev1_connect_started', 0);
                $verdict = get_option('devdcorev1_conn_state', null);
                $fresh   = $started > 0 && time() - $started <= 2 * HOUR_IN_SECONDS && devdcorev1_identity_rev_covers((string) get_option('devdcorev1_connect_started_rev', ''));
                if (!$fresh && '' === (string) get_option('devdcorev1_account_id', '') && '' === (string) get_option('devdcorev1_connected_at', '') && !(is_array($verdict) && !empty($verdict['ok']))) {
                    return new WP_Error('devdcorev1_connect_over', 'This connect request has expired. Press Connect again.');
                }
                // What the answer will be about, for devdcorev1_status_answer_seen().
                $GLOBALS['devdcorev1_status_basis'] = devdcorev1_identity_rev(true) . '|' . devdcorev1_fresh_option('devdcorev1_connection_gen') . '|' . devdcorev1_fresh_option('devdcorev1_account_id') . '|' . devdcorev1_fresh_option('devdcorev1_connect_started');
            }
            if ('disconnect' === $m[1] && empty($GLOBALS['devdcorev1_own_write'])) {
                // A plugin's own Disconnect starts here. It is finished at the end of this request on what the
                // plugin left behind (Codex round 7): a blog connected by the shared answer alone has no account id
                // row whose removal could be noticed, and an unlink that is not sent (this blog's connection was
                // over) still ends the blog's own open Connect.
                if (empty($GLOBALS['devdcorev1_foreign_unlink'])) {
                    $GLOBALS['devdcorev1_foreign_unlink'] = array('blog' => (int) get_current_blog_id(), 'live' => false === $dead, 'rev' => devdcorev1_identity_rev(true), 'seq' => devdcorev1_fresh_option('devdcorev1_identity_seq'));
                    add_action('shutdown', 'devdcorev1_foreign_unlink_finish', 4, 0);
                }
                if (false === $dead) {
                    // (Codex round 6) the plugin writes an empty stamp next, and WordPress fires no hook when the
                    // stamp was empty already.
                    $GLOBALS['devdcorev1_foreign_end'] = true;
                }
            }
            if (false !== $dead) {
                return new WP_Error('devdcorev1_connect_over', 'This connection had already ended. Nothing was sent.');
            }
        }
        if (preg_match('#/plugin/connect/claim$#', $path)) {
            $data = json_decode($body, true);
            $rt   = (is_array($data) && isset($data['request_token']) && is_scalar($data['request_token'])) ? (string) $data['request_token'] : '';
            if ('' !== $rt && !devdcorev1_connect_request_alive($rt)) {
                return new WP_Error('devdcorev1_connect_over', 'This connect request was started before a Disconnect. Press Connect again.');
            }
        }
        return $pre;
    }
    add_filter('pre_http_request', 'devdcorev1_block_stale_identity', 10, 3);
    /**
     * Remove this blog's connection rows when they belong to a revision that is over, decided on the table and under
     * the lock every connection commit takes (Codex round 3): a connection that another request finished a moment ago
     * is never removed. True when the rows were removed or are already gone.
     */
    function devdcorev1_connection_clear_if_dead()
    {
        $locked = devdcorev1_conn_lock(true);
        if (false === $locked) {
            return false; // somebody is writing a connection right now
        }
        $dead = true === devdcorev1_connection_rows_dead(true); // a read that failed proves nothing
        if ($dead) {
            devdcorev1_connection_clear_local();
        }
        if ($locked) {
            devdcorev1_conn_lock(false);
        }
        return $dead;
    }
    /**
     * Do this blog's connection rows name a revision that is over? Read from the table. Null = a read failed.
     * With $start, a Connect under way under the current revision keeps them alive (Codex round 4: a Start made
     * after the Disconnect has no connection row yet).
     */
    function devdcorev1_connection_rows_dead($start)
    {
        global $wpdb;
        $bad = false; // each read is checked on its own (Codex round 5): the next query clears the error of the one before
        foreach (array('rev' => 'devdcorev1_identity_rev', 'named' => 'devdcorev1_conn_rev', 'srev' => 'devdcorev1_connect_started_rev') as $var => $name) {
            $wpdb->last_error = '';
            $$var = devdcorev1_fresh_option($name);
            $bad  = $bad || '' !== (string) $wpdb->last_error;
        }
        if ($bad) {
            return null;
        }
        return '' !== $rev && !hash_equals($rev, $named) && !('' === $named && 0 === strpos($rev, '0-'))
            && !($start && hash_equals($rev, $srev));
    }
    /** Does the current revision still cover a record that names $named ('' = a record older than 1.7.18)? */
    function devdcorev1_identity_rev_covers($named)
    {
        $rev   = devdcorev1_identity_rev();
        $named = (string) $named;
        if ('' === $rev || ('' !== $named && hash_equals($rev, $named))) {
            return true; // no revision yet (nobody disconnected since 1.7.18), or the record's own
        }
        return '' === $named && 0 === strpos($rev, '0-');
    }
    /**
     * Best-effort serialisation of the moments that decide a connection (the status write, Disconnect, the end of a
     * Connect): a named database lock, network-wide. True = held. False = another request holds it and did not let go
     * within three seconds: the caller writes NOTHING (Codex round 1). Null = this database has no named locks at
     * all; only there do the callers rely on their own fresh reads alone.
     */
    function devdcorev1_conn_lock($take = true)
    {
        global $wpdb;
        $name = 'devdcorev1_conn_' . md5((string) $wpdb->dbname . '|' . (string) $wpdb->base_prefix);
        $hide = $wpdb->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a database lock, nothing to cache.
        $got  = $take ? $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, 3)) : $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        $wpdb->suppress_errors($hide);
        $wpdb->last_error = '';
        if (!$take) {
            return '1' === (string) $got;
        }
        return null === $got ? null : '1' === (string) $got;
    }
    /** True when the stored identity names another host: the site was moved or cloned and has not been reset yet. */
    function devdcorev1_identity_stale()
    {
        // A sharing blog too (Codex round 1): its host IS the network's host, and the id it reads is the network's.
        // On a cloned network opened on a subsite first the two differ exactly as they do on the main site. Asked on
        // the owner blog with the owner's own host (Codex round 3), the same comparison devdcorev1_reconcile_identity()
        // makes there: a main blog whose home is mapped to another domain is not a moved site.
        $owner = devdcorev1_identity_owner();
        if ($owner) {
            switch_to_blog($owner);
            $stale = devdcorev1_identity_stale();
            restore_current_blog();
            return $stale;
        }
        $current = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        $stored  = strtolower((string) get_option('devdcorev1_site_id', ''));
        return '' !== $current && '' !== $stored && $stored !== $current;
    }
    /** Every local row of a connection (not the identity itself). Shared by Disconnect, a host change and a dead revision. */
    function devdcorev1_connection_clear_local()
    {
        $last = get_option('devdcorev1_connrt_last', null);
        if (is_array($last) && !empty($last['rt'])) {
            $rt = sanitize_key((string) $last['rt']);
            delete_transient('devdcorev1_connrt_' . $rt);
            delete_transient('devdcorev1_connret_' . $rt);
            delete_transient('devdcorev1_connpoll_' . $rt);
            delete_transient('devdcorev1_connok_' . $rt);
        }
        $own = !empty($GLOBALS['devdcorev1_own_write']);
        $GLOBALS['devdcorev1_own_write'] = true; // the core's own cleanup is not a plugin's Disconnect
        foreach (array('devdcorev1_conn_state', 'devdcorev1_connected_at', 'devdcorev1_account_id', 'devdcorev1_account_email', 'devdcorev1_connect_started', 'devdcorev1_inventory_consent', 'devdcorev1_connection_gen', 'devdcorev1_conn_rev', 'devdcorev1_connrt_last', 'devdcorev1_hub_connect_dismissed', 'devdcorev1_connect_rts', 'devdcorev1_conn_paused') as $o) {
            delete_option($o);
        }
        $GLOBALS['devdcorev1_own_write'] = $own;
        // Not removed but marked (Codex round 4): a plugin's own Connect that is still open in a browser tab comes
        // back later, and "no start row" would read as a start from before 1.7.18.
        update_option('devdcorev1_connect_started_rev', 'ended', false);
        devdcorev1_disc_bump();
        delete_transient('devdcorev1_conn_checked');
    }
}

/**
 * The stored identity must be THIS host. A site that moved (migration, clone, staging copy) keeps
 * the old domain's id in its options: it would show the old domain's connection and its reconnect
 * would fail the callback check on the server (review 2026-09-13). When the host changed, the id
 * follows the host and the connection is reset so the hub shows Connect again. The copied token goes too
 * (core 1.7.18, audit CORE-P1-2): a staging clone used to keep the production site's secret, so two installs held
 * one bearer token. The next Connect makes a new one and the new host proves it. Returns true when a move was handled.
 */
if (!function_exists('devdcorev1_reconcile_identity')) {
    function devdcorev1_reconcile_identity()
    {
        // A blog that shares the network's identity reconciles it where it lives (Codex round 1): a cloned network
        // opened on a subsite first used to skip this and go on with the copied token. A mapped-domain subsite does
        // not share (its host is not the network's), so it still never rewrites the network's identity.
        $owner = function_exists('devdcorev1_identity_owner') ? devdcorev1_identity_owner() : 0;
        if ($owner) {
            switch_to_blog($owner);
            $moved = devdcorev1_reconcile_identity();
            restore_current_blog();
            if ($moved) {
                devdcorev1_connection_clear_local(); // this blog's own copied rows
            }
            return $moved;
        }
        $current = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        $stored  = strtolower((string) get_option('devdcorev1_site_id', ''));
        if ('' === $current || '' === $stored || $stored === $current) {
            return false;
        }
        // The copied token and everything given on the old host go FIRST, proved on the table; only then is the host
        // marked as this one (Codex round 2). Until that the identity stays "stale" and nothing uses it.
        delete_option('devdcorev1_site_token');
        $rotated = '' !== devdcorev1_identity_rev_rotate(); // every Connect started and every consent given on the old host is dead
        devdcorev1_connection_clear_local();
        global $wpdb;
        $wpdb->last_error = '';
        $left = devdcorev1_fresh_option('devdcorev1_site_token');
        if ($rotated && '' === $left && '' === (string) $wpdb->last_error) { // a read that failed proves nothing (Codex round 3)
            update_option('devdcorev1_site_id', $current);
            // A fresh local token for the new host (single-site pass 1): a plugin's own Connect expects one to exist
            // and never makes it. Made here, sent nowhere until somebody presses Connect.
            update_option('devdcorev1_site_token', wp_generate_password(40, false));
        }
        return true;
    }
}

/**
 * Suite-wide, server-VERIFIED account connection state: {ok, account_id, email}.
 * "Connected" means the suite's site token (option devdcorev1_site_token, provisioned by the
 * one-click connect in any DevDome plugin) is linked to a DevDome account RIGHT NOW — the
 * alert service resolves token -> account -> email. Local option presence alone (stale or
 * test leftovers) never renders a connected UI. Cached: a transient marker skips the remote
 * call on normal page loads and a persistent last-known state survives transient outages.
 * function_exists-guarded so plugins can ship helpers of the same name safely.
 */
if (!function_exists('devdcorev1_connection_state')) {
    function devdcorev1_connection_state($force = false, $reconcile = true)
    {
        if ($reconcile) {
            devdcorev1_reconcile_identity(); // a moved site resets here (hub and plugin screens), never from a read-only ability
        }
        $state = get_option('devdcorev1_conn_state', array('ok' => 0, 'account_id' => '', 'email' => '', 'plan' => ''));
        if (!is_array($state)) {
            $state = array('ok' => 0, 'account_id' => '', 'email' => '', 'plan' => '');
        }
        $state += array('ok' => 0, 'account_id' => '', 'email' => '', 'plan' => ''); // states stored before the plan field existed, or a row that lost a field
        global $wpdb;
        if (isset($wpdb->last_error)) {
            $wpdb->last_error = '';
        }
        $token = (string) get_option('devdcorev1_site_token', '');
        if (isset($wpdb->last_error) && '' !== (string) $wpdb->last_error) {
            // The token could not be READ (core 1.7.1, Analytics round 1): an empty answer from a broken options
            // read is not "never connected". Last known state, nothing written, nothing called.
            return $state;
        }
        if ('' === $token) {
            // No token = never connected anywhere in the suite. Definitive, no remote call, and checked BEFORE the
            // cached answer (DeepSeek core round 1): a token removed elsewhere must not read as connected for the
            // rest of the cache window.
            if (!empty($state['ok']) || !get_transient('devdcorev1_conn_checked')) {
                $state = array('ok' => 0, 'account_id' => '', 'email' => '');
                update_option('devdcorev1_conn_state', $state, false);
                set_transient('devdcorev1_conn_checked', 1, 12 * HOUR_IN_SECONDS);
            }
            return array('ok' => 0, 'account_id' => '', 'email' => '', 'plan' => '');
        }
        // A connection made under an older identity revision is over (core 1.7.18, audit CORE-P1-5): somebody
        // disconnected the shared identity from another blog of the network. Checked before the cached answer.
        // Every row that allows a call is asked (Codex round 2), not only a positive verdict: a blog with an old
        // stamp or account id and a negative verdict used to go on calling after a Disconnect elsewhere.
        $named = (string) get_option('devdcorev1_conn_rev', '');
        if ((!empty($state['ok']) || '' !== (string) get_option('devdcorev1_connected_at', '') || '' !== (string) get_option('devdcorev1_account_id', ''))
            && !devdcorev1_identity_rev_covers($named)) {
            // (A plugin's own Connect names the revision through devdcorev1_foreign_stamp().) Removed on the
            // table's word and under the lock: another request may have just connected.
            devdcorev1_connection_clear_if_dead();
            return array('ok' => 0, 'account_id' => '', 'email' => '', 'plan' => '');
        }
        // The cached answer counts only while a verdict is stored (Codex round 3): a plugin's own Connect removes the
        // verdict, and an older "checked" mark must not turn that into twelve hours of "not connected".
        if (!$force && get_transient('devdcorev1_conn_checked') && is_array(get_option('devdcorev1_conn_state', null))) {
            return $state;
        }
        // A Connect that was started and never finished stops counting after two hours (core 1.7.18, audit
        // CORE-P1-13): the marker used to allow account checks for good on a site that never connected.
        $started = (int) get_option('devdcorev1_connect_started', 0);
        // ...and one started under another revision (before a Disconnect or a host change) is over as well: the
        // start names its revision, exactly (Codex round 3). A start from before 1.7.18 names none.
        if ($started > 0 && (time() - $started > 2 * HOUR_IN_SECONDS || !devdcorev1_identity_rev_covers((string) get_option('devdcorev1_connect_started_rev', '')))) {
            delete_option('devdcorev1_connect_started');
            update_option('devdcorev1_connect_started_rev', 'ended', false);
            $started = 0;
        }
        // No calling home before the user opts in (wp.org Guideline 7): the token is
        // auto-provisioned locally, so its mere presence is NOT consent. Until some explicit
        // connect action has been recorded on this site — a completed connect, a saved Account
        // ID, or the user pressing a Connect button (devdcorev1_connect_started, stamped by
        // devdcorev1_hub_handle_connect_go) — the state is definitively "not connected" and no
        // remote request is made. Deliberately NOT transient-cached: the first connect action
        // must be able to verify immediately.
        if (empty($state['ok'])
            && '' === (string) get_option('devdcorev1_connected_at', '')
            && '' === (string) get_option('devdcorev1_account_id', '')
            && !$started) {
            return array('ok' => 0, 'account_id' => '', 'email' => '', 'plan' => '');
        }
        if (devdcorev1_identity_stale()) {
            return array('ok' => 0, 'account_id' => '', 'email' => '', 'plan' => ''); // a move that could not be finished: the copied token is never sent
        }
        if (!$force && get_transient('devdcorev1_conn_backoff')) {
            return $state; // the account service did not answer a moment ago (Codex round 4): no second eight-second wait on the next page
        }
        // What this check speaks for, straight from the table (core 1.7.18, audit CORE-P1-4): the answer below is
        // written only when both are still the same after the request, so an answer that was on its way during a
        // Disconnect or a new Connect changes nothing.
        $rev0 = devdcorev1_identity_rev(true);
        $gen0 = devdcorev1_fresh_option('devdcorev1_connection_gen');
        // ...and the rows that allowed this check at all (Codex round 8): a blog whose Connect was only started is
        // asked on the strength of that start, and a plugin's local Disconnect during the request takes it away
        // without touching the revision or the connection id.
        // Every row that can allow it is in the comparison, and the rows as they are on the table must allow it
        // themselves: a verdict or a stamp that a Disconnect removed a moment ago allows nothing any more.
        $ev0  = array();
        $why0 = devdcorev1_conn_evidence($ev0);
        if (null === $why0) {
            return $state; // a read failed: last known state, nothing asked, nothing written
        }
        $v0 = maybe_unserialize($ev0['devdcorev1_conn_state']);
        if ('' === $ev0['devdcorev1_account_id'] && '' === $ev0['devdcorev1_connected_at'] && (int) $ev0['devdcorev1_connect_started'] <= 0 && !(is_array($v0) && !empty($v0['ok']))) {
            return array('ok' => 0, 'account_id' => '', 'email' => '', 'plan' => '');
        }
        if ($rev0 !== devdcorev1_identity_rev() || $gen0 !== (string) get_option('devdcorev1_connection_gen', '')) {
            // Another request disconnected or connected since this one read its rows (Codex round 1): what was decided
            // above was decided on a connection that is gone. Nothing is asked and nothing is written now.
            return $state;
        }
        $site = (string) get_option('devdcorev1_site_id', '');
        if ('' === $site) {
            $site = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        }
        // The site token is a long-lived secret: it travels in the Authorization header of a
        // POST, never in a URL (query strings end up in proxy, CDN and server logs). Core 1.6.0.
        $resp = wp_remote_post('https://api.devdome.com/plugin/account', array(
            'timeout' => 8,
            'headers' => array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $token,
            ),
            'body'    => wp_json_encode(devdcorev1_inventory_allowed() ? array('site' => $site, 'inventory' => devdcorev1_inventory_payload()) : array('site' => $site)),
        ));
        if (is_wp_error($resp)) {
            set_transient('devdcorev1_conn_checked', 1, 10 * MINUTE_IN_SECONDS); // outage: keep last known
            set_transient('devdcorev1_conn_backoff', 1, 10 * MINUTE_IN_SECONDS);
            return $state;
        }
        $code = (int) wp_remote_retrieve_response_code($resp);
        $data = json_decode(wp_remote_retrieve_body($resp), true);
        // Strict booleans (core 1.7.18, audit CORE-P1-34): {"ok":"false"} is neither a yes nor a structured no.
        $yes    = 200 === $code && is_array($data) && isset($data['ok']) && true === $data['ok'] && !empty($data['email']) && is_email($data['email']);
        $no     = in_array($code, array(400, 401, 403, 404), true) && is_array($data) && isset($data['ok']) && false === $data['ok'];
        $locked = false;
        if ($yes || $no) {
            $locked = devdcorev1_conn_lock(true);
            if (false === $locked) {
                // Disconnect or a Connect holds the lock right now: this answer is not written (Codex round 1). The
                // next check, a minute from now, speaks for whatever they leave behind.
                set_transient('devdcorev1_conn_checked', 1, MINUTE_IN_SECONDS);
                return $state;
            }
            if (devdcorev1_identity_rev(true) !== $rev0 || devdcorev1_fresh_option('devdcorev1_connection_gen') !== $gen0
                || $why0 !== devdcorev1_conn_evidence()) {
                // Disconnected or connected again while the server was answering: the answer is about a connection that
                // is gone. Nothing is written; the row as it is now is the state.
                if ($locked) {
                    devdcorev1_conn_lock(false);
                }
                wp_cache_delete('devdcorev1_conn_state', 'options');
                $now = get_option('devdcorev1_conn_state', array());
                return (is_array($now) ? $now : array()) + array('ok' => 0, 'account_id' => '', 'email' => '', 'plan' => '');
            }
        }
        if ($yes) {
            $acct = isset($data['account_id']) ? strtoupper(sanitize_text_field($data['account_id'])) : '';
            $state = array(
                'ok'         => 1,
                'account_id' => preg_match('/^DD\d{8}$/', $acct) ? $acct : '',
                'email'      => sanitize_email($data['email']),
                'plan'       => isset($data['plan']) ? sanitize_key((string) $data['plan']) : '',
            );
            update_option('devdcorev1_conn_state', $state, false);
            // What THIS request heard from the server, for a caller that needs more than a stored verdict (Codex round 6).
            $GLOBALS['devdcorev1_conn_verified'] = array('account_id' => $state['account_id'], 'gen' => $gen0, 'rev' => $rev0);
            if ('' !== $state['account_id']) {
                $mine = (string) get_option('devdcorev1_account_id', '');
                if ('' !== $mine && $mine !== $state['account_id']) {
                    // The identity answers for another account now (the site was moved to it on devdome.com). A new
                    // connection as far as this site is concerned (single-site pass 1): its own id, the account
                    // the server names, and none of the permissions given for the earlier one.
                    delete_option('devdcorev1_inventory_consent');
                    $GLOBALS['devdcorev1_own_write'] = true;
                    update_option('devdcorev1_account_id', $state['account_id']);
                    $GLOBALS['devdcorev1_own_write'] = false;
                    update_option('devdcorev1_connection_gen', wp_generate_password(32, false), false);
                    delete_option('devdcorev1_conn_paused');
                    $GLOBALS['devdcorev1_conn_verified']['gen'] = (string) get_option('devdcorev1_connection_gen', '');
                    // ...and a new revision (single-site pass 2): a Connect that was opened under the earlier account
                    // and comes back later must not put that account back.
                    $moved = devdcorev1_identity_rev_rotate();
                    if ('' !== $moved) {
                        update_option('devdcorev1_conn_rev', $moved, false);
                        $GLOBALS['devdcorev1_conn_verified']['rev'] = $moved;
                        delete_option('devdcorev1_connect_started');
                        update_option('devdcorev1_connect_started_rev', 'ended', false);
                        delete_option('devdcorev1_connect_rts');
                        devdcorev1_sweep_peers_later();
                    }
                }
                if ('' === $mine) {
                    // Connected by the server's answer alone (a plugin's Connect on a blog of an already connected
                    // network returns before it writes anything; Codex round 7): the blog gets the rows of its
                    // connection now, under the lock, so its Disconnect and its permissions have something to name.
                    $GLOBALS['devdcorev1_own_write'] = true;
                    update_option('devdcorev1_account_id', $state['account_id']);
                    $GLOBALS['devdcorev1_own_write'] = false;
                    if (strlen($gen0) < 20) {
                        update_option('devdcorev1_connection_gen', wp_generate_password(32, false), false);
                    }
                    if ('' !== $rev0) {
                        update_option('devdcorev1_conn_rev', $rev0, false);
                    }
                    $GLOBALS['devdcorev1_conn_verified']['gen'] = (string) get_option('devdcorev1_connection_gen', '');
                }
                devdcorev1_identity_account($state['account_id']); // seeds the shared row on a network connected before 1.7.18
            }
            // 15 min, not 12 h: the hub shows the account PLAN from this state, and a plan
            // change (upgrade/downgrade) must reach the dashboard within minutes.
            set_transient('devdcorev1_conn_checked', 1, 15 * MINUTE_IN_SECONDS);
        } elseif ($no) {
            // Definitive: the token is not linked to an account (or was unlinked server-side).
            // Only the account server's own structured refusal counts (core 1.7.0): a 404 page
            // from a proxy or a host outage carries no JSON and must not wipe a live connection.
            $state = array('ok' => 0, 'account_id' => '', 'email' => '', 'plan' => '');
            update_option('devdcorev1_conn_state', $state, false);
            delete_option('devdcorev1_inventory_consent'); // unlinked on the server: later checks carry the site only (1.7.6)
            delete_option('devdcorev1_connect_started'); // and a Connect that was only started no longer allows them (1.7.18, audit CORE-P1-13)
            set_transient('devdcorev1_conn_checked', 1, HOUR_IN_SECONDS);
        } else {
            set_transient('devdcorev1_conn_checked', 1, 10 * MINUTE_IN_SECONDS); // 5xx: keep last known
            set_transient('devdcorev1_conn_backoff', 1, 10 * MINUTE_IN_SECONDS);
        }
        if ($locked) {
            devdcorev1_conn_lock(false);
        }
        return $state;
    }
}

if (!function_exists('devdcorev1_inventory_allowed')) {
    /**
     * Plugin inventory sharing (core 1.7.6). True only when an administrator pressed Connect on a screen that showed the
     * inventory disclosure: the consent record is written by that connect and by nothing else, so a site connected before
     * 1.7.6, or connected from a button without the disclosure, never sends the list. Disconnect removes it.
     * The record names the connection it belongs to: devdcorev1_connection_gen, a random id written by every completed
     * connect (a date would repeat within one second). A record that outlived its connection because a delete failed can
     * never speak for a later one (Codex + DeepSeek 1.7.6 rounds 1 and 2).
     */
    function devdcorev1_inventory_allowed()
    {
        return devdcorev1_inventory_consent_version() > 0;
    }

    /**
     * Which disclosure the administrator agreed to (core 1.7.18, audit CORE-P1-6). 0 = none. 1 = the list of active
     * DevDome plugins and the software versions. 2 = that plus the site care figures (updates waiting, failed logins,
     * last backup), which the Connect text names since 1.7.18. A version 1 record never sends the care figures.
     * The record also names the identity revision it was given under (audit CORE-P1-5): after a Disconnect anywhere
     * on a shared network identity it speaks for nothing.
     */
    function devdcorev1_inventory_consent_version()
    {
        $c   = get_option('devdcorev1_inventory_consent', null);
        $gen = (string) get_option('devdcorev1_connection_gen', '');
        if (!is_array($c) || !isset($c['v'], $c['gen']) || !in_array((int) $c['v'], array(1, 2), true)
            || strlen($gen) < 20 || !hash_equals($gen, (string) $c['gen'])) {
            return 0;
        }
        if (!devdcorev1_identity_rev_covers(isset($c['rev']) ? $c['rev'] : '')) {
            return 0;
        }
        return (int) $c['v'];
    }

    /**
     * What a consenting connected site adds to its account status check: the ACTIVE DevDome plugins (slug + version) and the
     * library, WordPress and PHP versions. Only plugins that registered themselves with the DevDome suite AND carry a
     * devdome- slug are listed (the built-in catalog misses newer plugins such as Country Blocker); never another plugin of the site.
     */
    function devdcorev1_inventory_payload()
    {
        $live = apply_filters('devdcorev1_suite_register', array());
        $plugins = array();
        if (is_array($live)) {
            foreach ($live as $slug => $d) {
                $slug = sanitize_key((string) $slug);
                if (!preg_match('/^devdome-[a-z0-9-]{2,60}$/', $slug)) {
                    continue;
                }
                $ver = (is_array($d) && isset($d['version'])) ? preg_replace('/[^0-9A-Za-z.\-+]/', '', (string) $d['version']) : '';
                $plugins[] = array('slug' => $slug, 'version' => substr((string) $ver, 0, 20));
            }
        }
        $out = array(
            'v'       => 1,
            'plugins' => array_slice($plugins, 0, 40),
            'core'    => defined('DEVDCOREV1_VERSION') ? (string) DEVDCOREV1_VERSION : '',
            'wp'      => (string) get_bloginfo('version'),
            'php'     => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
        );
        if (devdcorev1_inventory_consent_version() >= 2) {
            $out['care'] = devdcorev1_care_payload(); // only under the disclosure that names these figures
        }
        return $out;
    }

    /**
     * Site Health item 32 (22 Oct 2026): what the site's DevDome plugins already detect, so the devdome.com Site
     * Health page can show it. Counts only, never names or addresses. WordPress updates due come from core's own
     * update data; each plugin adds its figure through the `devdcorev1_care` filter (Activity Log: failed logins in
     * the last 24 h; Backup: the last completed backup). Rides the inventory, and only under consent version 2 (1.7.18).
     */
    function devdcorev1_care_payload()
    {
        $care = array();
        // WordPress's own update checks, read as the SITE's (single-site pass 1): wp_get_update_data() answers for the
        // user who happens to be looking and says zero to one who may not update. A check that has not run yet is
        // left out, never sent as zero.
        $up = get_site_transient('update_plugins');
        $ut = get_site_transient('update_themes');
        $uc = get_site_transient('update_core');
        // Finished checks only (single-site pass 2): WordPress stores the object before it asks its update service, and
        // one that timed out has no result lists at all.
        if (is_object($up) && is_object($ut) && is_object($uc) && isset($up->response) && is_array($up->response)
            && isset($ut->response) && is_array($ut->response) && isset($uc->updates) && is_array($uc->updates) && !empty($uc->updates)
            // ...and one whose answer could not be read sorts no plugin into either list (single-site pass 3).
            && !(empty($up->response) && empty($up->no_update) && !empty($up->checked))) {
            $core_due = 0;
            foreach ((isset($uc->updates) && is_array($uc->updates)) ? $uc->updates : array() as $offer) {
                if (is_object($offer) && isset($offer->response) && 'upgrade' === $offer->response) {
                    $core_due = 1;
                }
            }
            $care['updates_plugins'] = (isset($up->response) && is_array($up->response)) ? count($up->response) : 0;
            $care['updates_themes']  = (isset($ut->response) && is_array($ut->response)) ? count($ut->response) : 0;
            $care['updates_core']    = $core_due;
            $care['updates_total']   = $care['updates_plugins'] + $care['updates_themes'] + $care['updates_core']; // not WordPress's own total: that one counts translations too, which the Connect text does not name (Codex round 1)
        }
        $extra = apply_filters('devdcorev1_care', array());
        if (is_array($extra)) {
            foreach (array('failed_logins_24h') as $k) {
                if (isset($extra[$k]) && is_numeric($extra[$k])) {
                    $care[$k] = max(0, (int) $extra[$k]);
                }
            }
            if (isset($extra['last_backup_at']) && is_numeric($extra['last_backup_at']) && (int) $extra['last_backup_at'] > 0) {
                $care['last_backup_at'] = gmdate('Y-m-d\\TH:i:s\\Z', (int) $extra['last_backup_at']);
            }
            foreach (array('failed_logins_source', 'backup_source') as $k) {
                if (isset($extra[$k]) && is_string($extra[$k]) && preg_match('/^devdome-[a-z0-9-]{2,60}$/', $extra[$k])) {
                    $care[$k] = $extra[$k];
                }
            }
        }
        return $care;
    }
}

if (!function_exists('devdcorev1_connection_clear_sharing_blogs')) {
    /**
     * Disconnect on a subdirectory network (Codex round 1): the identity is one for every blog on the network's host,
     * so the connection rows of those blogs go too. The revision already ends them for this core; a blog where only a
     * plugin with a core older than 1.7.18 is active knows no revisions and would go on sending with its old rows.
     * Only blogs on the network's own domain are asked for (a mapped-domain blog shares nothing), at most 500; a blog
     * without connection rows costs one read, and a connection made under the NEW revision is left alone.
     */
    function devdcorev1_sharing_blog_ids()
    {
        if (!(function_exists('is_multisite') && is_multisite() && function_exists('is_subdomain_install') && !is_subdomain_install() && function_exists('get_sites'))) {
            return array(); // a single site, or a subdomain network: nobody shares (an array on every path, Codex round 8)
        }
        $here  = (int) get_current_blog_id();
        $owner = devdcorev1_identity_owner();
        $site  = function_exists('get_site') ? get_site() : null;
        if (!$owner && (int) get_main_site_id($site ? (int) $site->network_id : null) !== $here) {
            return array(); // a mapped-domain blog: its identity is its own, nobody shares it
        }
        $owner = $owner ? $owner : $here;
        $net   = ($site && function_exists('get_network')) ? get_network((int) $site->network_id) : null;
        if (!$net || empty($net->domain)) {
            return array();
        }
        $ids   = array();
        for ($off = 0; $off < 20000; $off += 500) { // in pages (Codex review 10 Dec 2026): blog 501 shares the identity too
            $page = (array) get_sites(array('fields' => 'ids', 'number' => 500, 'offset' => $off, 'network_id' => (int) $site->network_id, 'domain' => (string) $net->domain, 'site__not_in' => array($here)));
            $ids  = array_merge($ids, $page);
            if (count($page) < 500) {
                break;
            }
        }
        $out   = array();
        foreach ((array) $ids as $id) {
            switch_to_blog((int) $id);
            if ((int) $id === $owner || devdcorev1_identity_owner() === $owner) {
                $out[] = (int) $id;
            }
            restore_current_blog();
        }
        if ($owner !== $here && !in_array($owner, $out, true)) {
            $out[] = $owner; // the blog the identity lives on, also when its own domain is mapped and the list above missed it (Codex round 8)
        }
        return $out;
    }
    function devdcorev1_connection_clear_sharing_blogs()
    {
        foreach (devdcorev1_sharing_blog_ids() as $id) {
            switch_to_blog((int) $id);
            if ((null !== get_option('devdcorev1_conn_state', null) || null !== get_option('devdcorev1_inventory_consent', null) || '' !== (string) get_option('devdcorev1_account_id', '') || (int) get_option('devdcorev1_connect_started', 0) > 0)) {
                devdcorev1_connection_clear_if_dead(); // decided again on that blog's table, under the lock (Codex round 3)
            }
            restore_current_blog();
        }
    }
}

/** Convenience: is the site connected to a DevDome account (server-verified, cached)? */
if (!function_exists('devdcorev1_account_is_connected')) {
    function devdcorev1_account_is_connected()
    {
        $state = devdcorev1_connection_state();
        return !empty($state['ok']);
    }
}

/**
 * The hub's "Connect your DevDome account" button posts here (admin-post). This is the explicit
 * opt-in: it stamps devdcorev1_connect_started — which is what first allows
 * devdcorev1_connection_state() to verify remotely — then registers a short-lived connect
 * request with DevDome (site-authenticated, the same two-sided flow Analytics 1.0.4 uses) and
 * sends the browser to devdome.com carrying ONLY the opaque request token. Before this click,
 * the suite makes no account request at all.
 */
/** Capability for connect/disconnect: the network's, when the identity is shared by every blog of a subdirectory multisite. */
function devdcorev1_connect_cap()
{
    // The main site of a subdirectory network holds the identity every sub-site reads (Codex high round 3): its
    // administrators need the network capability too, not only the sub-sites'.
    $network = function_exists('is_multisite') && is_multisite() && function_exists('is_subdomain_install') && !is_subdomain_install();
    return $network ? 'manage_network' : 'manage_options';
}

function devdcorev1_hub_handle_connect_go()
{
    if (!current_user_can(devdcorev1_connect_cap())) {
        wp_die('You are not allowed to do that.');
    }
    check_admin_referer('devdcorev1_connect_go');
    devdcorev1_reconcile_identity();
    $tools = admin_url('admin.php?page=' . (defined('DEVDCOREV1_TOOLS_MENU_SLUG') ? DEVDCOREV1_TOOLS_MENU_SLUG : 'devdome-tools'));
    if (devdcorev1_identity_stale()) { // the move could not be finished (the copied token is still there): nothing is sent with it
        wp_safe_redirect(add_query_arg(array('dd_error' => 'start', 'dd_why' => rawurlencode('the database did not keep the site identity')), $tools));
        exit;
    }
    // This Connect is tied to the identity revision of this moment (core 1.7.18, audit CORE-P1-3): a Disconnect
    // changes the revision, and a Connect that was still open can no longer finish.
    $rev = devdcorev1_identity_rev(true);
    if ('' === $rev) {
        $rev = devdcorev1_identity_rev_rotate(true);
    }
    if ('' === $rev) {
        wp_safe_redirect(add_query_arg(array('dd_error' => 'start', 'dd_why' => rawurlencode('the database did not keep the connect request')), $tools));
        exit;
    }
    $GLOBALS['devdcorev1_own_write'] = true;
    update_option('devdcorev1_connect_started_rev', $rev, false);
    update_option('devdcorev1_connect_started', time(), false);
    $GLOBALS['devdcorev1_own_write'] = false;
    // Inventory sharing (1.7.6): only a Connect form that printed the disclosure carries this field. Any other entry point
    // (a plugin's own Connect button, an older screen) clears it, so the connection is made without the inventory permission.
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() above.
    // The value is the version of the disclosure that form printed: 2 names the site care figures too (1.7.18).
    $inventory_v = isset($_POST['devdcorev1_inventory']) ? (int) sanitize_text_field(wp_unslash($_POST['devdcorev1_inventory'])) : 0;
    $inventory_v = in_array($inventory_v, array(1, 2), true) ? $inventory_v : 0;
    // A new connect decides again, when it COMMITS (Codex round 2): the callback writes its own record or removes the
    // old one. Until then (the start may fail, the owner may never come back) the existing connection keeps its grant;
    // the old record names the OLD connection's id, so it is dead the moment this connect writes its own id.
    // Optional `return`: the plugin screen the user came from, shown again once the connect
    // completes (1.5.9). Same-site URLs only (wp_validate_redirect); anything else = the hub.
    $return = isset($_GET['return']) && is_string($_GET['return']) ? wp_validate_redirect(esc_url_raw(wp_unslash($_GET['return'])), '') : '';
    // Auto-provision the suite identity so connecting is one click (mirrors the plugins'
    // activation provisioning; covers a suite where no plugin has provisioned it yet).
    $site = (string) get_option('devdcorev1_site_id', '');
    if ('' === $site) {
        $site = devdcorev1_identity_host(); // the host of the blog the identity lives on, not of the blog that asks (Codex round 5)
        update_option('devdcorev1_site_id', $site);
    }
    $token = (string) get_option('devdcorev1_site_token', '');
    if ('' === $token) {
        $token = wp_generate_password(40, false);
        update_option('devdcorev1_site_token', $token);
    }
    // What the server is told is what the table holds (Codex round 1): after a write that did not land the proof file
    // and the claim would speak for another token (or none) than the one sent here.
    if ('' === $token || $token !== devdcorev1_fresh_option('devdcorev1_site_token') || '' === $site || $site !== (string) get_option('devdcorev1_site_id', '')) {
        delete_option('devdcorev1_connect_started');
        wp_safe_redirect(add_query_arg(array('dd_error' => 'start', 'dd_why' => rawurlencode('the database did not keep the site identity')), $tools));
        exit;
    }
    // Two-sided connect, step 1: register the request server-to-server. The single-use nonce
    // stays in a transient here — it is never placed in a browser URL.
    $resp = wp_remote_post('https://analytics.devdome.com/api/plugin/connect/start', array(
        'timeout' => 15,
        'headers' => array('Content-Type' => 'application/json'),
        'body'    => wp_json_encode(array(
            'site_id'     => $site,
            'site_domain' => $site,
            'site_token'  => $token,
            'return_url'  => $tools,
        )),
    ));
    $code = is_wp_error($resp) ? 0 : (int) wp_remote_retrieve_response_code($resp);
    $data = is_wp_error($resp) ? null : json_decode(wp_remote_retrieve_body($resp), true);
    if (200 !== $code || !is_array($data) || !isset($data['ok']) || true !== $data['ok'] // the server's own yes (single-site pass 1), as the plugins' own Connect requires
        || empty($data['request_token']) || !is_string($data['request_token']) || empty($data['nonce']) || !is_string($data['nonce'])) {
        // Carry the reason (review 2026-09-11 round 2): a callback-URL refusal (HTTP admin URL,
        // custom port, other admin host) used to read like "cannot reach DevDome".
        $why = is_wp_error($resp)
            ? 'network: ' . $resp->get_error_message()
            : 'server ' . $code . (is_array($data) && !empty($data['error']) ? ': ' . (string) $data['error'] : '');
        delete_option('devdcorev1_connect_started'); // nothing was started: no account checks from this press (1.7.18, audit CORE-P1-13)
        wp_safe_redirect(add_query_arg(array('dd_error' => 'start', 'dd_why' => rawurlencode(substr(sanitize_text_field($why), 0, 160))), $tools));
        exit;
    }
    // On record here too (single-site pass 2): a site whose HTTP layer answers through pre_http_request never runs
    // the response filter that records it, and the Claim below would be refused as unknown.
    devdcorev1_connect_request_record((string) $data['request_token'], isset($GLOBALS['devdcorev1_start_rev']) ? (string) $GLOBALS['devdcorev1_start_rev'] : null);
    $rt = sanitize_key((string) $data['request_token']);
    // 60 min (core 1.7.15, M049; was 20): the server now keeps the request 60 min to be authorized and
    // then 60 min for the claim. A first-time owner signs up and verifies an email inside this window;
    // a quarter of the live connect attempts died between the plugin and devdome.com, many past 20 min.
    // The browser comes back with the opaque request token only. Storing the starting user + a WP
    // nonce with it binds the completion to the session that pressed Connect (wp.org review
    // 2026-09-16); the remote nonce authenticates the server-to-server claim.
    set_transient('devdcorev1_connrt_' . $rt, array(
        'remote_nonce' => (string) $data['nonce'],
        'user_id'      => get_current_user_id(),
        'wp_nonce'     => wp_create_nonce('devdcorev1_connect_complete_' . $rt),
        'inventory'    => $inventory_v, // bound to this request and this user; a parallel attempt cannot lend it (Codex 1.7.6 round 1)
        'rev'          => $rev,
    ), 2 * HOUR_IN_SECONDS); // one hour to approve at devdome.com plus the hour the server then waits for the claim (1.7.19)
    if (!is_array(get_transient('devdcorev1_connrt_' . $rt))) { // the request must be on record before the browser leaves (1.7.18, audit CORE-P1-14)
        delete_option('devdcorev1_connect_started');
        wp_safe_redirect(add_query_arg(array('dd_error' => 'start', 'dd_why' => rawurlencode('the database did not keep the connect request')), $tools));
        exit;
    }
    if ('' !== $return) {
        set_transient('devdcorev1_connret_' . $rt, $return, 2 * HOUR_IN_SECONDS);
    }
    // The hub re-asks the server for this request while it is alive (devdcorev1_hub_maybe_poll_connect).
    update_option('devdcorev1_connrt_last', array('rt' => $rt, 'user_id' => get_current_user_id(), 'at' => time()), false);
    $account_url = rtrim((string) apply_filters('devdcorev1_account_url', 'https://devdome.com'), '/');
    wp_redirect($account_url . '/connect/?' . http_build_query(array('rt' => $rt))); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed first-party host, never user input.
    exit;
}
add_action('admin_post_devdcorev1_connect_go', 'devdcorev1_hub_handle_connect_go');

/**
 * Two-sided connect, step 3: devdome.com sends the browser back to the hub page with
 * ?dd_connect=1&rt=. The rt must match a request THIS site started (its single-use nonce is
 * in our transient) — that correlation is the CSRF guard. The Account ID itself is claimed
 * server-to-server with the site token; it never rides the browser.
 */
function devdcorev1_hub_maybe_complete_connect()
{
    if (!current_user_can(devdcorev1_connect_cap())) {
        return;
    }
    $slug = defined('DEVDCOREV1_TOOLS_MENU_SLUG') ? DEVDCOREV1_TOOLS_MENU_SLUG : 'devdome-tools';
    // This IS the connect return: the CSRF guard is the single-use `rt` correlation whose stored WP nonce is verified below.
    if (!isset($_GET['page'], $_GET['dd_connect'], $_GET['rt']) || !is_string($_GET['page']) || !is_string($_GET['rt']) || $slug !== sanitize_key(wp_unslash($_GET['page']))) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified below against the rt record
        return;
    }
    $tools = admin_url('admin.php?page=' . (defined('DEVDCOREV1_TOOLS_MENU_SLUG') ? DEVDCOREV1_TOOLS_MENU_SLUG : 'devdome-tools'));
    $rt      = sanitize_key(wp_unslash($_GET['rt'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified on the next lines
    $pending = '' !== $rt ? get_transient('devdcorev1_connrt_' . $rt) : false;
    $nonce   = false;
    if (is_array($pending) && isset($pending['remote_nonce'], $pending['user_id'], $pending['wp_nonce'])
        && get_current_user_id() === (int) $pending['user_id']
        && wp_verify_nonce((string) $pending['wp_nonce'], 'devdcorev1_connect_complete_' . $rt)) {
        $nonce = (string) $pending['remote_nonce'];
    }
    // The request must belong to the identity revision of this moment (core 1.7.18, audit CORE-P1-3): after a
    // Disconnect (or a host change) every Connect that was still open is over, also one started by an older core.
    $prev = (is_array($pending) && isset($pending['rev'])) ? (string) $pending['rev'] : '';
    // This blog's Disconnect generation, read BEFORE the record is asked (Codex round 2): a Disconnect before this
    // line has emptied the record, one after it changes the generation that is compared under the lock.
    $disc_before = devdcorev1_fresh_option('devdcorev1_disc_gen');
    // ...and it must still be on this blog's record (Codex round 8): a Disconnect made on this blog alone removes it
    // without a new revision, and a retry with a Claim the server already accepted asks nobody else.
    if (false === $nonce || '' === $prev || devdcorev1_identity_rev(true) !== $prev || !devdcorev1_connect_request_alive($rt)) { // no record, another user, an older revision: start Connect again
        wp_safe_redirect(add_query_arg('dd_error', 'expired', $tools));
        exit;
    }
    // This blog's Disconnect generation as it stands before the Claim (Codex review 10 Dec 2026): the Claim can take
    // half a minute, and a Disconnect made on this blog alone in that time changes no revision. Compared under the lock.
    // The handshake transients stay until the claim SUCCEEDS (review 2026-09-11): a timeout, an
    // outbound block or a server refusal used to burn the nonce first, so a refresh of this same
    // callback said "expired" while the account server still had the request as authorized.
    // Now a refresh retries the claim; the server side stays single-use on its own.
    $back  = get_transient('devdcorev1_connret_' . $rt);
    if (devdcorev1_reconcile_identity() || devdcorev1_identity_stale()) { // a copied pending Connect on a cloned site claims nothing (Codex round 2)
        wp_safe_redirect(add_query_arg('dd_error', 'expired', $tools));
        exit;
    }
    $site  = (string) get_option('devdcorev1_site_id', '');
    $token = (string) get_option('devdcorev1_site_token', '');
    // A claim the server already accepted for this request (kept below when the local lock was busy): the server's
    // side is single-use, so it is not asked again (Codex round 2).
    $held  = get_transient('devdcorev1_connok_' . $rt);
    $resp  = (is_string($held) && preg_match('/^DD\d{8}$/', $held)) ? array('devdcorev1_held' => $held) : wp_remote_post('https://analytics.devdome.com/api/plugin/connect/claim', array(
        'timeout' => 30, // several sequential DB round trips server-side; 15 s abandoned live claims
        'headers' => array('Content-Type' => 'application/json'),
        'body'    => wp_json_encode(array(
            'site_id'       => $site,
            'site_domain'   => $site,
            'site_token'    => $token,
            'request_token' => $rt,
            'nonce'         => (string) $nonce,
        )),
    ));
    $kept = is_array($resp) && isset($resp['devdcorev1_held']);
    $data = (is_wp_error($resp) || $kept) ? null : json_decode(wp_remote_retrieve_body($resp), true);
    // HTTP 200 as well as the payload (core 1.7.0): success-shaped JSON on an error status is not a claim.
    $acct = ( !$kept && !is_wp_error($resp) && 200 === (int) wp_remote_retrieve_response_code($resp) && is_array($data) && isset($data['ok']) && true === $data['ok'] && !empty($data['account_id']) )
        ? strtoupper(sanitize_text_field((string) $data['account_id'])) : '';
    if ($kept) {
        $acct = (string) $resp['devdcorev1_held'];
    }
    if (!preg_match('/^DD\d{8}$/', $acct)) {
        // Core 1.7.15 (M049): the hub's own re-poll (dd_poll) asks before the owner has authorized on
        // devdome.com; "no authorized connect request" (409) is then not an error. The page renders again
        // and asks again later.
        if (isset($_GET['dd_poll']) && !is_wp_error($resp) && 409 === (int) wp_remote_retrieve_response_code($resp)) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag; the rt correlation above is the guard
            wp_safe_redirect($tools);
            exit;
        }
        // Say WHY (the hub renders dd_error + dd_why): transport error text, or the server's
        // HTTP code and error field. The user can press Connect again; nothing is lost locally.
        if (is_wp_error($resp)) {
            $why = 'network: ' . $resp->get_error_message();
        } else {
            $why = 'server ' . (int) wp_remote_retrieve_response_code($resp)
                . (is_array($data) && !empty($data['error']) ? ': ' . (string) $data['error'] : '');
        }
        // dd_retry: the hub renders a "Try again" link back to this callback (same rt, the kept
        // nonce), so the retained request is actually retried instead of a fresh Connect.
        wp_safe_redirect(add_query_arg(array('dd_error' => 'verify', 'dd_why' => rawurlencode(substr(sanitize_text_field($why), 0, 160)), 'dd_retry' => $rt), $tools));
        exit;
    }
    // The server's yes is kept at once (Codex round 3), before the lock and every local write that can fail: "Try again"
    // then finishes without asking the server a second time (its side is single-use). Where even that could not be
    // kept, a failure below sends the owner to a fresh Connect instead of a retry that can only be refused.
    if (!$kept) {
        set_transient('devdcorev1_connok_' . $rt, $acct, 60 * MINUTE_IN_SECONDS);
    }
    $again = get_transient('devdcorev1_connok_' . $rt) === $acct ? array('dd_error' => 'verify', 'dd_retry' => $rt) : array('dd_error' => 'expired');
    if (!isset($again['dd_retry'])) {
        // The yes could not be kept: nothing may ask the server for this request again, the automatic poll included (Codex round 4).
        delete_transient('devdcorev1_connrt_' . $rt);
        delete_option('devdcorev1_connrt_last');
    }
    $stamp = gmdate('c');
    // Checked again now that the server has answered, under the lock Disconnect takes (1.7.18): a Disconnect that
    // finished during the claim wins, and this Connect writes nothing.
    $locked = devdcorev1_conn_lock(true);
    if (false === $locked) {
        // A Disconnect or another Connect is writing right now (Codex round 1): nothing is written here. The request
        // stays with the server's yes, "Try again" finishes it without asking the server a second time.
        wp_safe_redirect(add_query_arg($again + array('dd_why' => rawurlencode('another connect or disconnect was running, try again')), $tools));
        exit;
    }
    if (devdcorev1_identity_rev(true) !== $prev || devdcorev1_fresh_option('devdcorev1_disc_gen') !== $disc_before) {
        if ($locked) {
            devdcorev1_conn_lock(false);
        }
        delete_transient('devdcorev1_connrt_' . $rt);
        delete_transient('devdcorev1_connret_' . $rt);
        wp_safe_redirect(add_query_arg('dd_error', 'expired', $tools));
        exit;
    }
    // Fail closed FIRST (Codex Analytics round 7): a negative verdict with no account is written and read back before
    // any identity row changes. Whatever fails from here on, every reader sees "not connected" and the retry link
    // (the correlation transient stays) finishes the handshake; a verdict that did not even land changes nothing.
    $neg = array('ok' => 0, 'account_id' => '', 'email' => '', 'plan' => '');
    $was = get_option('devdcorev1_conn_state', null); // read before it is overwritten: devdcorev1_identity_account() asks for it
    $GLOBALS['devdcorev1_own_confirmed'] = (is_array($was) && !empty($was['ok']) && !empty($was['account_id'])) ? (string) $was['account_id'] : '';
    update_option('devdcorev1_conn_state', $neg, false);
    $chk = get_option('devdcorev1_conn_state', null);
    if (!is_array($chk) || !empty($chk['ok']) || '' !== (string) (isset($chk['account_id']) ? $chk['account_id'] : '')) {
        if ($locked) {
            devdcorev1_conn_lock(false);
        }
        wp_safe_redirect(add_query_arg($again + array('dd_why' => rawurlencode('the connection could not be saved: the database did not keep it')), $tools));
        exit;
    }
    if (devdcorev1_identity_account($acct, true)) {
        // Another account than the identity was connected to (Codex round 5): what the blogs that share it were
        // allowed under the earlier account ends here, by a new revision; this connection lives under the new one.
        $moved = devdcorev1_identity_rev_rotate();
        $prev  = '' !== $moved ? $moved : $prev;
        devdcorev1_sweep_peers_later();
    }
    $GLOBALS['devdcorev1_own_write'] = true;
    update_option('devdcorev1_account_id', $acct);
    update_option('devdcorev1_connected_at', $stamp);
    $GLOBALS['devdcorev1_own_write'] = false;
    // Every completed connect gets its own random id, consent or not: an older consent record names an older id.
    $gen = wp_generate_password(32, false);
    update_option('devdcorev1_connection_gen', $gen, false);
    devdcorev1_identity_seq_bump();
    update_option('devdcorev1_conn_rev', $prev, false); // the identity revision this connection lives under
    $inv_v = (is_array($pending) && isset($pending['inventory']) && in_array((int) $pending['inventory'], array(1, 2), true)) ? (int) $pending['inventory'] : 0;
    if ($inv_v > 0) {
        update_option('devdcorev1_inventory_consent', array('v' => $inv_v, 'at' => time(), 'user' => get_current_user_id(), 'gen' => $gen, 'rev' => $prev), false);
    } else {
        delete_option('devdcorev1_inventory_consent');
    }
    // The claim itself is the proof of connection: record it locally FIRST, so the UI lands
    // connected even when the follow-up account lookup below fails (it then keeps this state).
    update_option('devdcorev1_conn_state', array('ok' => 1, 'account_id' => $acct, 'email' => '', 'plan' => ''), false);
    // Proved before the retry handle goes (core 1.7.1, Analytics round 2): a lost write used to end in a clean
    // redirect with no connection and no way to retry. update_option() leaves the cache untouched when the row
    // did not take, so the read-back is the row's answer.
    $st = get_option('devdcorev1_conn_state', array());
    $cs = get_option('devdcorev1_inventory_consent', null); // the chosen permission too (Codex round 1)
    $cs_ok = $inv_v > 0 ? (is_array($cs) && isset($cs['v'], $cs['gen']) && (int) $cs['v'] === $inv_v && (string) $cs['gen'] === $gen) : !is_array($cs);
    // The stamp too (Codex Analytics round 5): the plugins lift their own stop markers from devdcorev1_connected_at,
    // so a lost stamp write would leave Analytics stopped on a site the hub calls connected.
    if ((string) get_option('devdcorev1_account_id', '') !== $acct || (string) get_option('devdcorev1_connected_at', '') !== $stamp
        || (string) get_option('devdcorev1_connection_gen', '') !== $gen
        || (string) get_option('devdcorev1_conn_rev', '') !== $prev || !$cs_ok
        || !is_array($st) || empty($st['ok']) || (string) (isset($st['account_id']) ? $st['account_id'] : '') !== $acct) { // the verdict's own account too (Codex Analytics round 6)
        // Half a connection is no connection: back to the negative verdict and no stamp, each step read back; when
        // even the verdict cannot be rewritten the rows that would paint "connected" are dropped instead.
        update_option('devdcorev1_conn_state', $neg, false);
        delete_option('devdcorev1_connected_at');
        delete_option('devdcorev1_inventory_consent');
        $GLOBALS['devdcorev1_own_write'] = true;
        delete_option('devdcorev1_connection_gen');
        $GLOBALS['devdcorev1_own_write'] = false;
        delete_option('devdcorev1_conn_rev');
        $chk = get_option('devdcorev1_conn_state', null);
        if (!is_array($chk) || !empty($chk['ok'])) {
            delete_option('devdcorev1_conn_state');
            delete_option('devdcorev1_account_id');
        }
        if ($locked) {
            devdcorev1_conn_lock(false);
        }
        wp_safe_redirect(add_query_arg($again + array('dd_why' => rawurlencode('the connection could not be saved: the database did not keep it')), $tools));
        exit;
    }
    delete_transient('devdcorev1_connrt_' . $rt);
    delete_transient('devdcorev1_connret_' . $rt);
    delete_transient('devdcorev1_connok_' . $rt);
    delete_transient('devdcorev1_conn_checked');
    delete_option('devdcorev1_connrt_last'); // nothing left to re-ask
    if ($locked) {
        devdcorev1_conn_lock(false);
    }
    $now_state = devdcorev1_connection_state(true); // fetch email + plan now so the UI shows them
    // The lock is released and an account check has run since the commit (Codex review 10 Dec 2026): a Disconnect
    // made meanwhile, a refusal, or another account in the answer means this Connect is not what stands now, so no
    // plugin is told "connected" (a plugin lifts its own stop markers on that word).
    // (Codex round 2: the refusal writes its verdict and leaves the claimed id in place, so the verdict is asked too.)
    if (devdcorev1_fresh_option('devdcorev1_disc_gen') !== $disc_before || devdcorev1_fresh_option('devdcorev1_account_id') !== (string) $acct
        || (is_array($now_state) && array_key_exists('ok', $now_state) && empty($now_state['ok']))) {
        wp_safe_redirect($tools);
        exit;
    }
    /**
     * The site just connected (core 1.7.1): plugins that keep their own "disconnected" markers lift them here
     * instead of watching devdcorev1_connected_at.
     *
     * @param string $acct The account id (DD + 8 digits).
     */
    do_action('devdcorev1_connected', $acct);
    // Back to the screen the user connected from (a plugin's own page), else the hub. Core 1.7.16 (M116): the
    // landing page shows the "Connected as" banner once (dd_connected, stripped by the banner's own script).
    wp_safe_redirect(add_query_arg('dd_connected', '1', (is_string($back) && '' !== $back) ? $back : $tools));
    exit;
}
add_action('admin_init', 'devdcorev1_hub_maybe_complete_connect');

/**
 * Core 1.7.16 (M116): the connect return used to say nothing, the page simply rendered again. One flash on the
 * screen the owner lands on (the plugin page they connected from, or the hub) names the account and ONE next step:
 * install DevDome Analytics when it is not active, else open the devdome.com dashboard. The flag is dropped from
 * the address and the banner fades after a few seconds (DESIGN.md 22). Nothing is stored; no literal script tag.
 */
function devdcorev1_connected_banner()
{
    if (empty($_GET['dd_connected']) || !current_user_can(devdcorev1_connect_cap())) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag from our own connect redirect
        return;
    }
    // Only on a DevDome screen (the connect return lands on one): the flag in the address of any other admin
    // screen shows nothing.
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check
    $hub  = defined('DEVDCOREV1_TOOLS_MENU_SLUG') ? DEVDCOREV1_TOOLS_MENU_SLUG : 'devdome-tools';
    if ($page !== $hub && strpos($page, 'devdome-') !== 0) {
        return;
    }
    $state = devdcorev1_connection_state();
    if (empty($state['ok'])) {
        return;
    }
    $an_file = 'devdome-analytics/devdome-analytics.php';
    $active  = in_array($an_file, (array) get_option('active_plugins', array()), true)
        || (is_multisite() && array_key_exists($an_file, (array) get_site_option('active_sitewide_plugins', array())));
    if ($active) {
        $url = 'https://devdome.com/account/';
        $txt = 'Open your DevDome dashboard';
        $ext = true;
    } elseif (current_user_can('install_plugins')) {
        $url = add_query_arg(array('s' => 'devdome-analytics', 'tab' => 'search', 'type' => 'term'), admin_url('plugin-install.php'));
        $txt = 'Install DevDome Analytics';
        $ext = false;
    } else {
        $url = 'https://wordpress.org/plugins/devdome-analytics/';
        $txt = 'Get DevDome Analytics';
        $ext = true;
    }
    $who = '' !== (string) $state['email'] ? (string) $state['email'] : (string) $state['account_id'];
    $acct = '' !== (string) $state['email'] && '' !== (string) $state['account_id'] ? ' (' . (string) $state['account_id'] . ')' : '';
    wp_register_script('devdcorev1-connected', false, array(), DEVDCOREV1_VERSION, true);
    wp_enqueue_script('devdcorev1-connected');
    wp_add_inline_script('devdcorev1-connected', "(function(){var n=document.querySelector('.devdcorev1-connected');if(!n){return;}if(window.history&&window.history.replaceState){try{var u=new URL(window.location.href);u.searchParams.delete('dd_connected');window.history.replaceState(null,'',u.toString());}catch(e){}}setTimeout(function(){n.style.transition='opacity .4s ease';n.style.opacity='0';setTimeout(function(){if(n.parentNode){n.parentNode.removeChild(n);}},450);},8000);})();");
    ?>
    <div class="devdcorev1-connected" role="status" style="margin:12px 20px 0 2px;padding:12px 16px;border:1px solid #a7f3d0;border-radius:10px;background:#ecfdf5;color:#065f46;font-size:13px;line-height:1.5;display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
        <span style="flex:0 0 auto;width:28px;height:28px;border-radius:8px;background:#059669;color:#fff;display:inline-flex;align-items:center;justify-content:center;font-weight:800;font-size:12px;">DD</span>
        <span style="flex:1 1 auto;min-width:200px;"><strong style="font-weight:700;">Connected as <?php echo esc_html($who . $acct); ?>.</strong> <?php echo $active ? 'Every DevDome plugin on this site now reports to your account.' : 'Next step: DevDome Analytics shows your real visitors and the bots, free up to 50,000 pageviews a month.'; ?></span>
        <a href="<?php echo esc_url($url); ?>"<?php echo $ext ? ' target="_blank" rel="noopener noreferrer"' : ''; ?> style="flex:0 0 auto;background:#059669;color:#fff;font-weight:700;font-size:13px;padding:8px 14px;border-radius:8px;text-decoration:none;white-space:nowrap;"><?php echo esc_html($txt); ?></a>
    </div>
    <?php
}
// in_admin_header, not admin_notices: Admin Cleaner's one-click "hide all notices" removes every admin_notices
// callback on every screen (owner rule), and this banner is our own confirmation, not a notice.
add_action('in_admin_header', 'devdcorev1_connected_banner');

/**
 * Core 1.7.15 (M049): the owner authorized on devdome.com but the browser never came back (tab closed,
 * redirect lost): 3 of 51 live attempts ended that way, "authorized" on the server and nothing on the site.
 * While a request THIS site started is still alive and the site is not connected, every open of the hub by
 * the user who started it re-asks the server, at most once a minute, through the same callback (dd_poll), so
 * the connect finishes without a fresh Connect. Reads only; the callback does the claim with its own guards.
 */
function devdcorev1_hub_maybe_poll_connect()
{
    $slug = defined('DEVDCOREV1_TOOLS_MENU_SLUG') ? DEVDCOREV1_TOOLS_MENU_SLUG : 'devdome-tools';
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check; nothing is written from these values
    if (!isset($_GET['page']) || !is_string($_GET['page']) || $slug !== sanitize_key(wp_unslash($_GET['page'])) || isset($_GET['dd_connect']) || isset($_GET['dd_error'])) {
        return;
    }
    if (!current_user_can(devdcorev1_connect_cap())) {
        return;
    }
    $last = get_option('devdcorev1_connrt_last', null);
    if (!is_array($last) || empty($last['rt']) || !isset($last['user_id']) || (int) $last['user_id'] !== get_current_user_id()) {
        return;
    }
    $state = get_option('devdcorev1_conn_state', array());
    if (is_array($state) && !empty($state['ok'])) {
        delete_option('devdcorev1_connrt_last');
        return;
    }
    $rt = sanitize_key((string) $last['rt']);
    if ('' === $rt || false === get_transient('devdcorev1_connrt_' . $rt)) {
        delete_option('devdcorev1_connrt_last'); // the request expired: nothing left to finish
        return;
    }
    if (false !== get_transient('devdcorev1_connpoll_' . $rt)) {
        return; // asked within the last minute
    }
    set_transient('devdcorev1_connpoll_' . $rt, 1, MINUTE_IN_SECONDS);
    wp_safe_redirect(add_query_arg(array('page' => $slug, 'dd_connect' => 1, 'rt' => $rt, 'dd_poll' => 1), admin_url('admin.php')));
    exit;
}
add_action('admin_init', 'devdcorev1_hub_maybe_poll_connect', 9); // before the callback handler (priority 10)

/**
 * Serve /.well-known/devdome-connect-proof.txt — the sha256 of THIS site's token. It lets the
 * DevDome server adopt a fresh install's auto-provisioned token at connect start (only someone
 * who controls the site can serve the file); the hash is one-way, reading it reveals nothing
 * usable. Analytics 1.0.4+ ships the same handler — identical output, first one to run exits.
 */
if (!function_exists('devdcorev1_serve_connect_proof')) {
    function devdcorev1_serve_connect_proof()
    {
        $path = isset($_SERVER['REQUEST_URI'])
            ? (string) wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH)
            : '';
        // Query form (core 1.6.6): hosts that answer /.well-known/* from the web server never let
        // this handler run, so the same proof is also served on the home URL with a query flag.
        $query_form = isset($_GET['devdome-connect-proof']) && is_string($_GET['devdome-connect-proof']) && '1' === sanitize_key(wp_unslash($_GET['devdome-connect-proof'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public one-way hash, no state change.
        if ('/.well-known/devdome-connect-proof.txt' !== $path && !$query_form) {
            return;
        }
        $token = (string) get_option('devdcorev1_site_token', '');
        if ('' === $token) {
            return;
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo esc_html(hash('sha256', $token));
        exit;
    }
    add_action('init', 'devdcorev1_serve_connect_proof');
}

/**
 * Handle the hub Disconnect: unlink the site from the account server-side (authenticated by
 * sending the site id + site token to the DevDome API), then clear every local connect
 * artifact so the verified state flips to disconnected everywhere.
 */
function devdcorev1_hub_handle_account()
{
    if (empty($_POST['devdcorev1_disconnect']) || !current_user_can(devdcorev1_connect_cap())) {
        return;
    }
    check_admin_referer('devdcorev1_account', '_ddacct');
    delete_option('devdcorev1_account_connected'); // legacy flag: nothing reads it since 1.5.0 — delete, don't zero
    // The lock comes before ANY side effect (Codex round 3): a busy lock used to be noticed after the server had
    // already unlinked the site, which then answered "failed" with the local connection intact.
    $locked = devdcorev1_conn_lock(true);
    if (false === $locked) {
        wp_safe_redirect(add_query_arg(array('page' => DEVDCOREV1_TOOLS_MENU_SLUG, 'ddacct' => 'disconnect-failed'), admin_url('admin.php')));
        exit;
    }
    devdcorev1_reconcile_identity(); // a cloned site drops the copied token here and never unlinks the original (Codex round 2)
    // This blog's connection is already over (Codex round 6): another blog of the network disconnected, or connected
    // another account. Only its own leftover rows go; the identity's current connection is not this blog's to end.
    $dead = devdcorev1_connection_rows_dead(false);
    if (null === $dead) { // the rows could not be read: nothing is unlinked, rotated or swept on a guess
        if ($locked) {
            devdcorev1_conn_lock(false);
        }
        wp_safe_redirect(add_query_arg(array('page' => DEVDCOREV1_TOOLS_MENU_SLUG, 'ddacct' => 'disconnect-failed'), admin_url('admin.php')));
        exit;
    }
    if (true === $dead) {
        devdcorev1_connection_clear_local();
        if ($locked) {
            devdcorev1_conn_lock(false);
        }
        wp_safe_redirect(add_query_arg(array('page' => DEVDCOREV1_TOOLS_MENU_SLUG, 'ddacct' => 'disconnected'), admin_url('admin.php')));
        exit;
    }
    $site  = (string) get_option('devdcorev1_site_id', '');
    $token = (string) get_option('devdcorev1_site_token', '');
    $remote_ok = true; // nothing to unlink when the site was never registered
    if ($site !== '' && $token !== '' && !devdcorev1_identity_stale()) { // a copied identity that could not be reset is never sent (Codex round 3)
        $GLOBALS['devdcorev1_own_write'] = true; // the hub's own unlink: finished right below, not by the plugin watcher
        $res = wp_remote_post('https://api.devdome.com/plugin/disconnect', array(
            'timeout' => 10,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(array('site' => $site, 'token' => $token)),
        ));
        $GLOBALS['devdcorev1_own_write'] = false;
        // The local state is cleared either way (the owner asked to disconnect), but a timeout or a refusal means
        // the account server still lists this site: say so instead of "Disconnected" (review 2026-09-10).
        $code      = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
        $rbody     = is_wp_error($res) ? null : json_decode(wp_remote_retrieve_body($res), true);
        // 2xx alone is not an unlink (core 1.7.0): a proxy page or {"ok":false} on 200 leaves the site listed.
        $remote_ok = $code >= 200 && $code < 300 && is_array($rbody) && isset($rbody['ok']) && true === $rbody['ok']; // strict: {"ok":"false"} is not an unlink (Codex round 6)
    }
    // The identity revision changes FIRST (core 1.7.18, audit CORE-P1-3 / P1-4 / P1-5): every Connect that is still
    // open, every account answer still on its way and, on a shared network identity, every other blog's connection
    // and inventory consent name the old revision and are dead from here on.
    $rotated = '' !== devdcorev1_identity_rev_rotate();
    // Every local row: the state, the account id (a surviving id re-paints "connected" UIs), the consent stamp, the
    // inventory consent (1.7.6), the pending Connect with its re-ask handle, and the dismissal (the card reappears).
    devdcorev1_connection_clear_local();
    if ($locked) {
        devdcorev1_conn_lock(false);
    }
    devdcorev1_connection_clear_sharing_blogs(); // after the lock: the revision already ended them, this is the sweep for older cores
    // The local clear is proved on the rows, not assumed (core 1.7.0, Codex high round 24): a delete that did not
    // land leaves the site connected and every cloud switch on while the screen said "Disconnected".
    global $wpdb;
    // The consent stamp too (Codex round 6): a surviving devdcorev1_connect_started let the next verification
    // call home and re-paint "connected" without another Connect action.
    $left = $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name IN (%s, %s, %s, %s, %s)",
        'devdcorev1_conn_state', 'devdcorev1_account_id', 'devdcorev1_connected_at', 'devdcorev1_connect_started', 'devdcorev1_inventory_consent'
    ));
    $local_ok = $rotated && $left !== null && (int) $left === 0 && (string) $wpdb->last_error === '';
    $state    = devdcorev1_connection_state(true); // re-verify now so the UI flips immediately
    if (is_array($state) && !empty($state['ok'])) {
        $local_ok = false; // still verified as connected after the clear: nothing was disconnected (the state key is "ok"; DeepSeek core round 1)
    }
    wp_safe_redirect(add_query_arg(
        array('page' => DEVDCOREV1_TOOLS_MENU_SLUG, 'ddacct' => !$local_ok ? 'disconnect-failed' : ($remote_ok ? 'disconnected' : 'disconnected-local')),
        admin_url('admin.php')
    ));
    exit;
}
add_action('admin_init', 'devdcorev1_hub_handle_account');

/**
 * The words beside "Share these counts" (core 1.7.18). $have = the disclosure the site already agreed to: 1 = the
 * plugin list and the software versions are shared already, 0 = nothing is (a connection made through a plugin's
 * own Connect), and the press then covers those too, so the text names them.
 */
function devdcorev1_care_text($have)
{
    $care = 'how many plugin, theme and WordPress updates are waiting, how many logins failed in the last 24 hours when DevDome Activity Log is active, and the time of the last backup when DevDome Backup is active';
    return ($have >= 1
        ? 'This site was connected before these three figures existed, so it does not send them. Press the button to add them to the recurring account checks: ' . $care . '.'
        : 'This site does not send them yet. Press the button to add these to the recurring account checks: the active DevDome plugins and their versions, the DevDome library, WordPress and PHP versions, and three site care figures (' . $care . ').')
        . ' They go to api.devdome.com. Nothing about users, content or visitors. Disconnect stops it.';
}
/**
 * "Share these counts" in the connected panel (core 1.7.18, owner 9 Dec 2026): the administrator of a site that is
 * already connected agrees to the disclosure that names the site care figures. Same record a new Connect writes,
 * bound to the live connection and the identity revision; written under the connection lock and read back.
 */
function devdcorev1_care_binding($have)
{
    return wp_hash(implode('|', array(get_current_blog_id(), (string) get_option('devdcorev1_connection_gen', ''), (string) get_option('devdcorev1_conn_rev', ''), (string) get_option('devdcorev1_account_id', ''), (int) $have)), 'nonce');
}
function devdcorev1_hub_handle_care()
{
    if (empty($_POST['devdcorev1_care_on']) || !current_user_can(devdcorev1_connect_cap())) {
        return;
    }
    check_admin_referer('devdcorev1_care', '_ddcare');
    $to     = admin_url('admin.php');
    // The form names the connection, the account and the disclosure it showed (Codex round 5): a form left open
    // across a Disconnect or another Connect grants nothing.
    $for    = isset($_POST['devdcorev1_care_for']) && is_string($_POST['devdcorev1_care_for']) ? sanitize_text_field(wp_unslash($_POST['devdcorev1_care_for'])) : '';
    delete_transient('devdcorev1_conn_backoff');
    unset($GLOBALS['devdcorev1_conn_verified']);
    $state  = devdcorev1_connection_state(true); // asked now: the permission is given to a connection the server confirms
    // The server's own yes, heard in THIS request (Codex round 6): a stored verdict returned because the token could
    // not be read, the lock was busy or the answer was thrown away confirms nothing.
    $heard  = isset($GLOBALS['devdcorev1_conn_verified']) && is_array($GLOBALS['devdcorev1_conn_verified']) ? $GLOBALS['devdcorev1_conn_verified'] : null;
    $locked = devdcorev1_conn_lock(true);
    $ok     = false;
    if (false !== $locked && null !== $heard && !get_transient('devdcorev1_conn_backoff')
        && hash_equals(devdcorev1_care_binding(devdcorev1_inventory_consent_version()), $for)) {
        $gen   = devdcorev1_fresh_option('devdcorev1_connection_gen');
        $named = devdcorev1_fresh_option('devdcorev1_conn_rev');
        $mine  = devdcorev1_fresh_option('devdcorev1_account_id');
        // ...and for the account this blog is connected to and the form showed, on the connection it was asked for.
        if (!empty($state['ok']) && !devdcorev1_identity_stale() && devdcorev1_identity_rev_covers($named)
            && '' !== $mine && $mine === (string) $heard['account_id'] && $gen === (string) $heard['gen'] && devdcorev1_identity_rev(true) === (string) $heard['rev']) {
            if (strlen($gen) < 20) { // a connection from before connection ids existed gets one now
                $gen = wp_generate_password(32, false);
                update_option('devdcorev1_connection_gen', $gen, false);
            }
            update_option('devdcorev1_inventory_consent', array('v' => 2, 'at' => time(), 'user' => get_current_user_id(), 'gen' => $gen, 'rev' => $named), false);
            wp_cache_delete('devdcorev1_inventory_consent', 'options');
            $ok = 2 === devdcorev1_inventory_consent_version() && devdcorev1_fresh_option('devdcorev1_connection_gen') === $gen;
            if (!$ok) {
                delete_option('devdcorev1_inventory_consent'); // half a permission is none
            }
            delete_transient('devdcorev1_conn_checked'); // the next account check carries the figures
        }
    }
    if ($locked) {
        devdcorev1_conn_lock(false);
    }
    wp_safe_redirect(add_query_arg(array('page' => DEVDCOREV1_TOOLS_MENU_SLUG, 'ddacct' => $ok ? 'care-on' : 'care-failed'), $to));
    exit;
}
add_action('admin_init', 'devdcorev1_hub_handle_care');
