<?php
/**
 * devdome-core version-guarded loader (the Action-Scheduler pattern).
 *
 * Every DevDome plugin ships its OWN vendored copy of this folder and does, early
 * in its main file:
 *     require_once __DIR__ . '/lib/devdome-core/loader.php';
 *
 * Each copy REGISTERS its version + library path without loading anything. On
 * `plugins_loaded` (very early) the loader picks the HIGHEST version present across
 * all installed DevDome plugins and loads that single copy. So:
 *   - one plugin installed  -> its own copy loads (works standalone)
 *   - several installed      -> only the newest copy loads; they share one cron/cache
 *
 * The loader class is intentionally tiny and STABLE so an older copy's loader can
 * safely load a newer copy's library. Bump BOTH this register() literal and
 * DEVDCOREV1_VERSION in devdome-core.php together on every release.
 */

defined('ABSPATH') || exit;

if (!function_exists('devdcorev1_loader_complete')) {
    /**
     * Can this copy be loaded (Codex round 1)? The entry file and every file it requires without asking must be
     * readable: a copy cut off in the middle of an upload used to be picked and then end the request on a missing file.
     */
    function devdcorev1_loader_complete($dir)
    {
        foreach (array('devdome-core.php', 'hub.php', 'hub-account.php', 'hub-report.php', 'hub-error-report.php', 'abilities.php', 'hub-bug-hint.php') as $f) {
            if (!is_readable($dir . '/' . $f)) {
                return false;
            }
        }
        return true;
    }
}

if (!class_exists('DEVDCOREV1_Loader')) {
    class DEVDCOREV1_Loader
    {
        /** @var array<string,string[]> version => every registered library path of that version */
        private static $copies = array();
        private static $loaded = false;

        public static function register($version, $file)
        {
            self::$copies[(string) $version][] = $file;
        }

        public static function load()
        {
            if (self::$loaded) {
                return;
            }
            // Newest first, and the first copy that can actually be read (core 1.7.18, audit CORE-P2-6): a half-deployed
            // plugin whose loader is there but whose library is not used to switch the shared core off for every plugin.
            uksort(self::$copies, 'version_compare');
            foreach (array_reverse(self::$copies, true) as $files) {
                foreach ((array) $files as $file) {
                    if ($file && devdcorev1_loader_complete(dirname($file))) {
                        self::$loaded = true;
                        require_once $file;
                        return;
                    }
                }
            }
        }
    }

    add_action('plugins_loaded', array('DEVDCOREV1_Loader', 'load'), -100);
}

// An incomplete copy (cut off in the middle of an upload) tells nobody about itself (Codex round 2): an older loader
// class would pick its entry file and end the request on the first file that is missing.
if (devdcorev1_loader_complete(__DIR__)) {
    DEVDCOREV1_Loader::register('1.7.18', __DIR__ . '/devdome-core.php');
}

/*
 * Every copy also lists its folder here (core 1.7.18, audit CORE-P1-9 / P2-6 / P2-7). The class above belongs to
 * whichever plugin loaded first and may be an older one that keeps a single path per version, so the list does not
 * depend on it. It serves two things: the optional modules a build may leave out (update healing, the installers,
 * usage reports) are found in ANY copy that ships them, whichever copy won (devdome-core.php), and when an older
 * loader class picked a copy it could not read, the newest readable copy is loaded instead.
 */
if (devdcorev1_loader_complete(__DIR__)) {
    $GLOBALS['devdcorev1_copies'][] = array('1.7.18', __DIR__);
}

if (!function_exists('devdcorev1_loader_copies')) {
    /** The registered core folders, newest version first. */
    function devdcorev1_loader_copies()
    {
        $copies = isset($GLOBALS['devdcorev1_copies']) && is_array($GLOBALS['devdcorev1_copies']) ? $GLOBALS['devdcorev1_copies'] : array();
        $copies = array_values(array_filter($copies, function ($c) {
            return is_array($c) && isset($c[0], $c[1]) && is_string($c[0]) && is_string($c[1]);
        }));
        // Copies older than 1.7.18 list no folder here; what they told the loader class is read from the class
        // (Codex round 1), so a healthy older copy can still stand in, and still lend a module it ships.
        try {
            $prop = new ReflectionProperty('DEVDCOREV1_Loader', 'copies');
            if (PHP_VERSION_ID < 80100) {
                $prop->setAccessible(true); // needed before PHP 8.1, deprecated from 8.5
            }
            $have = array();
            foreach ($copies as $c) {
                $have[$c[1]] = true;
            }
            foreach ((array) $prop->getValue() as $ver => $files) {
                foreach ((array) $files as $file) {
                    if (is_string($file) && '' !== $file && !isset($have[dirname($file)])) {
                        $have[dirname($file)] = true;
                        $copies[]             = array((string) $ver, dirname($file));
                    }
                }
            }
        } catch (Throwable $e) {
            unset($e); // another loader class shape: the listed folders are all there is
        }
        usort($copies, function ($a, $b) {
            return version_compare($b[0], $a[0]);
        });
        return $copies;
    }
    /** After the loader class ran: nothing loaded (its pick was unreadable) = the newest readable copy. */
    function devdcorev1_loader_fallback()
    {
        if (defined('DEVDCOREV1_LOADED')) {
            return;
        }
        foreach (devdcorev1_loader_copies() as $copy) {
            if (devdcorev1_loader_complete($copy[1])) {
                $file = $copy[1] . '/devdome-core.php'; // a registered copy's own main file, checked complete on the line above
                require_once $file;
                return;
            }
        }
    }
    add_action('plugins_loaded', 'devdcorev1_loader_fallback', -99);
}
