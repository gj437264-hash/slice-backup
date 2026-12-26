<?php
/**
 * Bundle storage: the protected folder, file naming, listing, locking and downloads.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Manages the folder where bundles and temporary files live.
 */
final class Storage {
    public const DIR_NAME = 'slice-backup-temp';

    /** The files protectDirectory() writes; a folder holding only these counts as empty. */
    public const PROTECTION_FILES = array('.htaccess', 'web.config', 'index.php', 'index.html');

    private const LOCK_OPTION = 'slice_backup_lock';
    private const LOCK_TTL    = 7200;

    /** @var string|null */
    private static $dir = null;

    /**
     * Absolute path of the storage folder. Creates and protects it on first use.
     *
     * @throws \RuntimeException When the folder cannot be created.
     */
    public static function dir(): string {
        if (self::$dir !== null) {
            return self::$dir;
        }

        $root = self::root();
        if (!is_dir($root) && !wp_mkdir_p($root)) {
            throw new \RuntimeException(
                esc_html(sprintf(
                    /* translators: %s: folder path. */
                    __('Could not create the storage folder %s. Make sure the folder it is in exists and is writable.', 'slice-backup'),
                    $root
                ))
            );
        }
        self::protectDirectory($root);

        $segment = self::findVault($root);
        if ($segment === '' && $root !== self::defaultRoot()) {
            // The folder was moved with SLICE_BACKUP_DIR: bring the existing backups along, but let a
            // job that is working in the old folder finish there first.
            $busy = self::busyDefaultVault();
            if ($busy !== '') {
                self::$dir = $busy;
                return $busy;
            }
            $segment = self::adoptDefaultVault($root);
        }
        if ($segment === '') {
            if (is_file($root . '/jobs/active')) {
                // A job started by an earlier version still works in the old folder: finish
                // it there, and move everything into the new folder on a later request.
                self::$dir = $root;
                return $root;
            }

            $dir = $root . '/' . bin2hex(random_bytes(16));
            if (!wp_mkdir_p($dir)) {
                throw new \RuntimeException(
                    esc_html(sprintf(
                        /* translators: %s: folder path. */
                        __('Could not create the storage folder %s. Make sure the folder it is in exists and is writable.', 'slice-backup'),
                        $dir
                    ))
                );
            }
            self::markVault($root, basename($dir));
            self::protectDirectory($dir);

            // Two requests can create a folder at the same moment: everyone uses the first marked one by name.
            $segment = self::findVault($root);
            if ($segment === '') {
                // Its markers could not be written (a full disk): the shared top folder is never used instead.
                self::removeDirectory($dir);
                throw new \RuntimeException(
                    esc_html(sprintf(
                        /* translators: %s: folder path. */
                        __('Could not create the storage folder %s. Make sure the folder it is in exists and is writable.', 'slice-backup'),
                        $dir
                    ))
                );
            }
            if ($root . '/' . $segment !== $dir) {
                self::removeDirectory($dir);
            } else {
                self::moveLegacyContents($root, $dir);
            }
        }

        $dir = $root . '/' . $segment;
        if ($root !== self::defaultRoot()) {
            self::markVault($root, $segment); // Brings the folder's record of this site up to date.
        }
        self::protectDirectory($dir);
        self::$dir = $dir;
        return $dir;
    }

    /**
     * The folder that holds the storage folder: wp-content/uploads/slice-backup-temp. It
     * contains nothing but the storage folder, whose name is random and found by looking
     * inside, so it is not kept in the database and survives a restore that replaces it.
     *
     * SLICE_BACKUP_DIR in wp-config.php puts slice-backup-temp in another folder, best one that no
     * website serves.
     */
    public static function root(): string {
        $custom = self::customParent();
        return $custom !== '' ? $custom . '/' . self::DIR_NAME : self::defaultRoot();
    }

    /**
     * Where the folder is without SLICE_BACKUP_DIR (and where it was before that was set).
     */
    public static function defaultRoot(): string {
        $uploads = self::mainSiteUploads();
        return wp_normalize_path(trailingslashit((string) $uploads['basedir']) . self::DIR_NAME);
    }

    /**
     * The folder set with SLICE_BACKUP_DIR, or '' when it is not set or not a full path.
     */
    private static function customParent(): string {
        if (!defined('SLICE_BACKUP_DIR') || !is_string(SLICE_BACKUP_DIR)) {
            return '';
        }
        $path = rtrim(wp_normalize_path(trim(SLICE_BACKUP_DIR)), '/');
        $full = preg_match('#^(?:/|[A-Za-z]:/)#', $path) === 1 && preg_match('#(?:^|/)\.\.(?:/|$)#', $path) !== 1;
        return $full && is_dir($path) ? $path : '';
    }

    /**
     * Whether SLICE_BACKUP_DIR is set but cannot be used, so backups are still in the uploads folder.
     */
    public static function customParentIgnored(): bool {
        return defined('SLICE_BACKUP_DIR') && SLICE_BACKUP_DIR !== '' && self::customParent() === '';
    }

    /**
     * Moves the storage folder from the uploads folder to $root in one step. Returns its name, or ''
     * when there is none or the server cannot move it (another disk): it then stays where it is, and
     * the System tab says so.
     */
    private static function adoptDefaultVault(string $root): string {
        $from = self::defaultRoot();
        if (!is_dir($from)) {
            return '';
        }
        try {
            $name = self::findVault($from);
        } catch (\RuntimeException $e) {
            return '';
        }
        if ($name === '') {
            return '';
        }
        return @rename($from . '/' . $name, $root . '/' . $name) ? $name : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
    }

    /**
     * The storage folder inside the uploads folder while a job is running in it, or ''.
     */
    private static function busyDefaultVault(): string {
        $from = self::defaultRoot();
        foreach (is_dir($from) ? (array) scandir($from) : array() as $name) {
            if (!is_string($name) || preg_match('/^[a-f0-9]{32}$/', $name) !== 1 || !self::isMarkedVault($from, $name) || !is_dir($from . '/' . $name . '/jobs')) {
                continue;
            }
            foreach ((array) scandir($from . '/' . $name . '/jobs') as $entry) {
                if (is_string($entry) && preg_match('/^active(?:-[a-z0-9]{16})?$/', $entry) === 1) {
                    return $from . '/' . $name;
                }
            }
        }
        return '';
    }

    /**
     * Number of bundles left behind in the uploads folder after SLICE_BACKUP_DIR was set.
     */
    public static function leftBehind(): int {
        $from = self::defaultRoot();
        if (self::root() === $from || !is_dir($from)) {
            return 0;
        }
        $count = 0;
        foreach ((array) scandir($from) as $entry) {
            if (is_string($entry) && preg_match('/^[a-f0-9]{32}$/', $entry) === 1 && is_dir($from . '/' . $entry)) {
                $count += count(array_filter((array) scandir($from . '/' . $entry), static function ($file): bool {
                    return is_string($file) && self::isBundleName($file);
                }));
            }
        }
        return $count;
    }

    /** Marker file inside the storage folder (see vaultMarker()). */
    private const VAULT_MARKER = '.vault';

    /** Which site a storage folder in SLICE_BACKUP_DIR belongs to (see ownsVault()). */
    private const SITE_MARKER = '.site';

    /**
     * What the marker file of the storage folder $name must contain: a keyed hash of its name.
     * Only this site can write it, so a folder that arrives from outside (for example inside a
     * restored bundle's uploads) can never be taken for the storage folder.
     */
    private static function vaultMarker(string $name): string {
        return hash_hmac('sha256', 'slice-backup-vault|' . $name, wp_salt('auth'));
    }

    private static function markVault(string $root, string $name): void {
        self::writeIfChanged($root . '/' . $name . '/' . self::VAULT_MARKER, self::vaultMarker($name));
        if ($root !== self::defaultRoot()) {
            self::writeIfChanged($root . '/' . $name . '/' . self::SITE_MARKER, (string) wp_json_encode(self::siteIdentity()));
        }
    }

    private static function writeIfChanged(string $file, string $content): void {
        if (is_file($file) && (string) file_get_contents($file) === $content) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a small marker file this plugin wrote.
            return;
        }
        // Written beside it and moved into place, so no request ever reads half a marker.
        $part = $file . '.' . bin2hex(random_bytes(4));
        if (file_put_contents($part, $content) !== strlen($content) || !@rename($part, $file)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
            if (is_file($part)) {
                wp_delete_file($part);
            }
        }
    }

    /**
     * What tells this site apart from another one that uses the same SLICE_BACKUP_DIR: its address, and
     * where it runs (server name, path and database). The address is enough to recognise it. The place
     * alone is not, because containers often share a path and database name: it counts only together
     * with this site's security keys (see ownsVault()), so a new domain does not lose the folder.
     *
     * @return array{url: string, install: string}
     */
    private static function siteIdentity(): array {
        global $wpdb;
        $url = strtolower((string) preg_replace('#^https?://#i', '', rtrim((string) network_home_url(), '/')));
        return array(
            'url'     => hash('sha256', $url),
            'install' => hash('sha256', php_uname('n') . '|' . wp_normalize_path(ABSPATH) . '|' . (defined('DB_HOST') ? DB_HOST : '') . '|' . (defined('DB_NAME') ? DB_NAME : '') . '|' . (isset($wpdb->base_prefix) ? $wpdb->base_prefix : '')),
        );
    }

    /**
     * Whether the storage folder $name inside $root belongs to this site.
     */
    public static function ownsVault(string $root, string $name): bool {
        return $root === self::defaultRoot() ? self::isMarkedVault($root, $name) : self::claimOn($root, $name) > 0;
    }

    /**
     * How good this site's claim on a folder in SLICE_BACKUP_DIR is, which several sites can share.
     * The site takes the folder with the best claim; 0 means it is not this site's.
     *
     *  5  its security keys (the marker), its address and its place (server, path, database)
     *  4  its security keys and its place: the address has changed
     *  3  its security keys and its address: it has moved. This ranks below 4, because a copy of a site
     *     (same keys) that is given the original's address must still find its own folder.
     *  2  no record of a site (made by 2.4.0, or damaged): the marker, or nothing but this site's backups
     *  1  only the address: the keys have changed. Another site that now has this address also gets
     *     this far, which is why its own folder, found above, comes first.
     */
    private static function claimOn(string $root, string $name): int {
        $file   = $root . '/' . $name . '/' . self::SITE_MARKER;
        $stored = is_file($file) && (int) filesize($file) <= 512 ? json_decode((string) file_get_contents($file), true) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a small marker file this plugin wrote.
        $marked = self::isMarkedVault($root, $name);

        if (!is_array($stored) || !isset($stored['url'], $stored['install']) || !is_string($stored['url']) || !is_string($stored['install'])) {
            $made = self::backupsMadeHere($root . '/' . $name);
            if ($made === 'all') {
                return 2;
            }
            // A job left by another address speaks against the marker only where no backup of this site lies.
            return $marked && ($made === 'some' || !self::runsOtherSitesJob($root . '/' . $name)) ? 2 : 0;
        }
        $site  = self::siteIdentity();
        $url   = hash_equals($site['url'], $stored['url']);
        $place = hash_equals($site['install'], $stored['install']);
        if ($marked && $place) {
            return $url ? 5 : 4;
        }
        if ($url) {
            return $marked ? 3 : 1;
        }
        return 0;
    }

    /**
     * Whether the backups in a folder have names this site gives: 'all' of them, 'some' or 'none'.
     * Names from before the site mark hold only the host, which sites in folders of one host share, so
     * they count only for a site at the top of its host.
     */
    private static function backupsMadeHere(string $dir): string {
        $own   = 0;
        $other = 0;
        $top   = trim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/') === '';
        foreach ((array) scandir($dir) as $file) {
            if (is_string($file) && self::isBundleName($file)) {
                if (self::hasSiteMark($file) || ($top && self::isOwnName($file))) {
                    ++$own;
                } else {
                    ++$other;
                }
            }
        }
        if ($own === 0) {
            return 'none';
        }
        return $other === 0 ? 'all' : 'some';
    }

    /** Whether the job registered in $dir was started by a site with another host name. */
    private static function runsOtherSitesJob(string $dir): bool {
        foreach (is_dir($dir . '/jobs') ? (array) scandir($dir . '/jobs') : array() as $entry) {
            if (!is_string($entry) || preg_match('/^active(?:-[a-z0-9]{16})?$/', $entry) !== 1) {
                continue;
            }
            $id    = trim((string) file_get_contents($dir . '/jobs/' . $entry)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            $state = preg_match('/^[0-9]{8}-[0-9]{6}-[a-z0-9]{8}$/', $id) === 1 ? $dir . '/jobs/' . $id . '/state.json' : '';
            $job   = $state !== '' && is_file($state) ? json_decode((string) file_get_contents($state), true) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
            $host  = is_array($job) && is_string($job['options']['_siteUrl'] ?? null) ? strtolower((string) wp_parse_url($job['options']['_siteUrl'], PHP_URL_HOST)) : '';
            $here  = array(strtolower((string) wp_parse_url(network_home_url(), PHP_URL_HOST)), strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST)));
            // On a network, subsites have addresses of their own, so a host says nothing there.
            if ($host !== '' && !is_multisite() && !in_array($host, $here, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Number of folders next to this site's own that it does not use (another site's, or this site's
     * from before it moved). Only possible with SLICE_BACKUP_DIR.
     */
    public static function otherSitesFolders(): int {
        $root  = self::root();
        $count = 0;
        if ($root === self::defaultRoot() || !is_dir($root)) {
            return 0;
        }
        foreach ((array) scandir($root) as $entry) {
            if (is_string($entry) && preg_match('/^[a-f0-9]{32}$/', $entry) === 1 && is_dir($root . '/' . $entry) && !self::ownsVault($root, $entry)) {
                $count++;
            }
        }
        return $count;
    }

    private static function isMarkedVault(string $root, string $name): bool {
        $file = $root . '/' . $name . '/' . self::VAULT_MARKER;
        if (!is_file($file) || (int) filesize($file) > 128) {
            return false;
        }
        return hash_equals(self::vaultMarker($name), trim((string) file_get_contents($file))); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a small marker file this plugin wrote.
    }

    /**
     * Name of the random folder inside $root, or an empty string when there is none yet.
     *
     * Only a folder carrying this site's marker counts. A folder without one is a storage folder made
     * by an earlier version: it is adopted (and marked) only when it is the single candidate, so a
     * second folder that appeared from outside is never chosen; with several unmarked folders and no
     * marked one, nothing is guessed.
     *
     * @throws \RuntimeException When the storage folder cannot be told apart from other folders.
     */
    private static function findVault(string $root): string {
        $found = array();
        foreach ((array) scandir($root) as $entry) {
            if (is_string($entry) && preg_match('/^[a-f0-9]{32}$/', $entry) === 1 && is_dir($root . '/' . $entry) && !is_link($root . '/' . $entry)) {
                $found[] = $entry;
            }
        }
        sort($found);
        if ($root !== self::defaultRoot()) {
            // SLICE_BACKUP_DIR: the best claim wins, and a folder nothing speaks for is never taken.
            $best  = '';
            $claim = 0;
            foreach ($found as $entry) {
                $score = self::claimOn($root, $entry);
                if ($score > $claim) {
                    $best  = $entry;
                    $claim = $score;
                }
            }
            return $best;
        }
        foreach ($found as $entry) {
            if (self::isMarkedVault($root, $entry)) {
                return $entry;
            }
        }
        if (count($found) === 1) {
            self::markVault($root, $found[0]); // Made by an earlier version, or the site's keys changed: adopt it.
            return $found[0];
        }
        if ($found !== array()) {
            throw new \RuntimeException(
                esc_html__('The backup folder could not be identified because more than one candidate exists. Remove the extra folders inside wp-content/uploads/slice-backup-temp, keeping the one that holds your backups.', 'slice-backup')
            );
        }
        return '';
    }

    /**
     * Moves what earlier versions kept directly in the root folder into the random folder.
     */
    private static function moveLegacyContents(string $root, string $dir): void {
        foreach ((array) scandir($root) as $entry) {
            if (!is_string($entry) || $entry === '.' || $entry === '..' || in_array($entry, self::PROTECTION_FILES, true) || strpos($root . '/' . $entry, $dir) === 0) {
                continue;
            }
            if (preg_match('/^[a-f0-9]{32}$/', $entry) === 1) {
                continue;
            }
            @rename($root . '/' . $entry, $dir . '/' . $entry); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename
        }
    }

    /**
     * Public URL of the storage folder (used only to test that it is NOT reachable), or '' when it is
     * outside the WordPress folder and so has none.
     */
    public static function url(): string {
        $uploads = self::mainSiteUploads();
        $base    = trailingslashit(wp_normalize_path((string) $uploads['basedir']));
        $dir     = self::dir();
        if (strpos($dir, $base) === 0) {
            return trailingslashit((string) $uploads['baseurl']) . substr($dir, strlen($base));
        }
        $root = trailingslashit(wp_normalize_path(ABSPATH));
        return strpos($dir, $root) === 0 ? trailingslashit(site_url()) . substr($dir, strlen($root)) : '';
    }

    /**
     * Upload dir info of the main site, so every network site shares one storage folder.
     *
     * @return array<string, mixed>
     */
    private static function mainSiteUploads(): array {
        $switched = false;
        if (is_multisite() && !is_main_site()) {
            switch_to_blog(get_main_site_id());
            $switched = true;
        }
        $uploads = wp_upload_dir(null, false);
        if ($switched) {
            restore_current_blog();
        }
        return $uploads;
    }

    /**
     * Blocks direct web access to a folder this plugin created: deny-all rules for Apache
     * and IIS plus empty index files. Nginx ignores these files; the System tab tests and
     * explains that case. Used for the backup folder and for the hidden working folder a
     * restore keeps inside wp-content/plugins and wp-content/themes, which has to sit next
     * to the live folders to be swapped in with a single rename but must never be reachable
     * over the web.
     */
    public static function protectDirectory(string $dir): void {
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            return;
        }

        $files = array(
            '.htaccess'  => "# Slice Backup: deny all web access to backups.\n"
                . "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
            'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<requestFiltering>\n\t\t\t\t<fileExtensions allowUnlisted=\"false\" />\n\t\t\t</requestFiltering>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n",
            'index.php'  => "<?php\n// Silence is golden.\n",
            'index.html' => '',
        );

        foreach ($files as $name => $content) {
            $path = $dir . '/' . $name;
            $current = is_file($path) ? (string) file_get_contents($path) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a small local protection file this plugin wrote.
            if ($current === null || ($name === '.htaccess' && strpos($current, 'Require all denied') === false)) {
                file_put_contents($path, $content); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes the deny-all protection files into this plugin's own folder.
            }
        }
    }

    /**
     * Whether a file name is an acceptable bundle name (no paths, known extension).
     */
    public static function isBundleName(string $name): bool {
        return $name !== ''
            && $name === sanitize_file_name($name)
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.(zip|slicebk)$/i', $name) === 1;
    }

    /**
     * Resolves a bundle name to its absolute path.
     *
     * @throws \InvalidArgumentException When the name is invalid.
     * @throws \RuntimeException When the file does not exist.
     */
    public static function path(string $name): string {
        if (!self::isBundleName($name)) {
            throw new \InvalidArgumentException(esc_html__('Invalid bundle file name.', 'slice-backup'));
        }
        $path = self::dir() . '/' . $name;
        if (!is_file($path)) {
            throw new \RuntimeException(
                esc_html(/* translators: %s: file name. */
                sprintf(__('Bundle not found: %s', 'slice-backup'), $name))
            );
        }
        return $path;
    }

    /**
     * A new, hard-to-guess bundle file name, e.g. example-com-full-20260101-120000-3f9a1ck3j9x0a1b2c4.zip.
     * The last part is this site's mark (see siteMark()) followed by 12 random characters.
     */
    public static function newBundleName(string $type, bool $scheduled = false): string {
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $slug = sanitize_title($host !== '' ? $host : 'site');
        $type = sanitize_key($type);

        return sprintf(
            '%s-%s%s-%s-%s%s.zip',
            $slug,
            $scheduled ? 'auto-' : '',
            $type !== '' ? $type : 'bundle',
            gmdate('Ymd-His'),
            self::siteMark(),
            strtolower(wp_generate_password(12, false))
        );
    }

    /**
     * Six characters that stand for this site's address (host and folder). Two sites on one host,
     * or on example.com and example.com.au, can share a cloud folder: the readable start of a name
     * does not tell their bundles apart, this does.
     */
    private static function siteMark(): string {
        $url  = wp_parse_url(home_url());
        $host = strtolower((string) ($url['host'] ?? 'site')) . (isset($url['port']) ? ':' . $url['port'] : '');
        return substr(hash('sha256', 'slice-backup-site|' . $host . rtrim((string) ($url['path'] ?? ''), '/')), 0, 6);
    }

    /** What the plugin itself writes between the site's name and the date. */
    private const TYPE_PATTERN = '(?:site\d+-)?(?:full-core|full|db|media|custom|bundle)';

    /**
     * Whether a bundle was made by the schedule. Only the marker right before the kind of backup and
     * its date counts: "-auto-" can also be a part of the site's name (joes-auto-repair.com).
     */
    public static function isScheduledName(string $name): bool {
        return preg_match('/-auto-' . self::TYPE_PATTERN . '-\d{8}-\d{6}-[a-z0-9]+(?:-[a-z0-9]+)*\.(?:zip|slicebk)$/', $name) === 1;
    }

    /**
     * Whether a name carries this site's mark, so it can only have been made here.
     */
    public static function hasSiteMark(string $name): bool {
        return preg_match('/-\d{8}-\d{6}-([0-9a-f]{6})[a-z0-9]{12}\.(?:zip|slicebk)$/', $name, $m) === 1 && $m[1] === self::siteMark();
    }

    /**
     * Whether a stored bundle was made by this site. One that came from another site is never
     * deleted automatically.
     *
     * @param array<string, mixed> $bundle An item of listBundles().
     */
    public static function isOwnBundle(array $bundle): bool {
        $name = (string) $bundle['filename'];
        if (self::hasSiteMark($name)) {
            return true;
        }
        if (!empty($bundle['encrypted'])) {
            return self::isOwnName($name);
        }
        $manifest = $bundle['manifest'] ?? null;
        return is_array($manifest) && untrailingslashit((string) $manifest['siteurl']) === untrailingslashit((string) get_option('siteurl'));
    }

    /**
     * A hard-to-guess name for a bundle taken in from outside: uploaded in the browser,
     * fetched from a share link or another site, or copied in with WP-CLI. The incoming
     * name is only a label; a random token is always added so a stored bundle can never be
     * requested by guessing its name, on top of the folder's deny rules.
     */
    public static function importName(string $name): string {
        $name      = sanitize_file_name($name);
        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        if ($extension !== 'slicebk') {
            $extension = 'zip';
        }

        $base = (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) pathinfo($name, PATHINFO_FILENAME));
        $base = ltrim(substr($base, 0, 60), '._-');
        if ($base === '') {
            $base = 'bundle';
        }

        return $base . '-' . strtolower(wp_generate_password(12, false)) . '.' . $extension;
    }

    /**
     * Absolute path for a new temporary file inside the storage folder.
     */
    public static function tempFile(string $prefix, string $extension): string {
        return self::dir() . '/' . $prefix . '-' . strtolower(wp_generate_password(20, false)) . '.' . $extension;
    }

    /**
     * Lists stored bundles, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function listBundles(): array {
        $dir   = self::dir();
        $items = array();

        foreach ((array) scandir($dir) as $file) {
            if (!is_string($file) || !self::isBundleName($file)) {
                continue;
            }
            $path = $dir . '/' . $file;
            if (!is_file($path)) {
                continue;
            }

            $size  = self::filesize($path);
            $mtime = (int) filemtime($path);

            $items[] = array(
                'filename'      => $file,
                'sizeBytes'     => $size,
                'formattedSize' => size_format($size, 1),
                'created'       => $mtime,
                'createdDate'   => wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $mtime),
                'downloadUrl'   => self::downloadUrl($file),
                'encrypted'     => Crypto::isEncryptedFile($path),
                'scheduled'     => self::isScheduledName($file),
                'manifest'      => self::summarizeManifest(self::readManifest($path)),
                'verification'  => Verifier::summary($file),
            );
        }

        usort(
            $items,
            static function (array $a, array $b): int {
                return $b['created'] <=> $a['created'];
            }
        );

        return $items;
    }

    /**
     * Reads bundle.json from an archive without extracting it.
     *
     * @return array<string, mixed>|null
     */
    public static function readManifest(string $path): ?array {
        if (!class_exists('ZipArchive')) {
            return null;
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return null;
        }
        $json = Verifier::manifestText($zip);
        $zip->close();

        if (!is_string($json)) {
            return null;
        }
        $data = json_decode($json, true);
        return is_array($data) ? $data : null;
    }

    /**
     * Normalises a manifest into the small shape the UI needs.
     *
     * @param array<string, mixed>|null $manifest
     * @return array<string, mixed>|null
     */
    public static function summarizeManifest(?array $manifest): ?array {
        if ($manifest === null) {
            return null;
        }

        $map = array(
            'database'   => 'db',
            'uploads'    => 'uploads',
            'plugins'    => 'plugins',
            'themes'     => 'themes',
            'mu_plugins' => 'mu_plugins',
            'languages'  => 'languages',
            'root_files' => 'root_files',
            'wp_core'    => 'wp_core',
        );

        $components = array();
        $raw        = isset($manifest['components']) && is_array($manifest['components']) ? $manifest['components'] : array();
        foreach ($map as $manifestKey => $key) {
            if (!empty($raw[$manifestKey])) {
                $components[] = $key;
            }
        }

        $multisite = isset($manifest['multisite']) && is_array($manifest['multisite']) ? $manifest['multisite'] : array();

        return array(
            'siteurl'       => isset($manifest['siteurl']) ? esc_url_raw((string) $manifest['siteurl']) : '',
            'home'          => isset($manifest['home']) ? esc_url_raw((string) $manifest['home']) : '',
            'wpVersion'     => isset($manifest['wp_version']) ? sanitize_text_field((string) $manifest['wp_version']) : '',
            'phpVersion'    => isset($manifest['php_version']) ? sanitize_text_field((string) $manifest['php_version']) : '',
            'pluginVersion' => isset($manifest['plugin_version']) ? sanitize_text_field((string) $manifest['plugin_version']) : (isset($manifest['version']) ? sanitize_text_field((string) $manifest['version']) : ''),
            'createdAt'     => isset($manifest['created_at']) ? sanitize_text_field((string) $manifest['created_at']) : '',
            'tablePrefix'   => isset($manifest['table_prefix']) ? sanitize_key((string) $manifest['table_prefix']) : '',
            'urlCount'      => isset($manifest['urls']['count']) ? max(0, (int) $manifest['urls']['count']) : null,
            'components'    => $components,
            'isMultisite'   => !empty($multisite['is_multisite']),
            'multisiteMode' => isset($multisite['multisite_mode']) ? sanitize_key((string) $multisite['multisite_mode']) : 'entire_network',
            'subsiteId'     => isset($multisite['subsite_id']) ? (int) $multisite['subsite_id'] : 0,
            'standalone'    => !empty($multisite['convert_subsite_standalone']),
            'networkDomain' => isset($multisite['network_domain']) ? sanitize_text_field((string) $multisite['network_domain']) : '',
        );
    }

    /**
     * Deletes a bundle.
     */
    public static function delete(string $name): bool {
        $path = self::path($name);
        wp_delete_file($path);
        if (!file_exists($path)) {
            Verifier::deleteSidecar($name);
            UrlCheck::deleteReport($name);
        }
        return !file_exists($path);
    }

    /**
     * Keeps only the newest $keep bundles that were exported from this site.
     * Bundles uploaded from other sites are never deleted automatically.
     *
     * @return string[] Deleted file names.
     */
    public static function applyRetention(int $keep, string $protect = ''): array {
        if ($keep <= 0) {
            return array();
        }

        // Counted apart, so that backups of files alone never push out the ones that hold the database.
        // What an encrypted backup holds cannot be read from it: the history noted it when it was made.
        $own        = array('db' => array(), 'files' => array());
        $keepAlways = array(
            $protect,
            Verifier::newestVerified(), // Never rotate out the newest backup that passed verification,
        );
        $newestWithDb = '';
        $newestFull   = '';
        $history      = Verifier::history();
        foreach (self::listBundles() as $bundle) { // Newest first.
            if ($bundle['scheduled'] || PreUpdate::isRecoveryPoint($bundle['filename'])) {
                continue; // Scheduled backups and recovery points follow their own retention rules.
            }
            if (!self::isOwnBundle($bundle)) {
                continue;
            }
            $name  = (string) $bundle['filename'];
            $holds = self::holds($bundle);
            if (empty($bundle['manifest']['components']) && isset($history[$name]['db'])) {
                $holds['db'] = $history[$name]['db'];
            }
            $own[$holds['db'] ? 'db' : 'files'][] = $name;

            $record = Verifier::readSidecar($name);
            if (!$holds['db'] || ($record !== null && $record['level'] === 'failed') || ($history[$name]['level'] ?? '') === 'failed') {
                continue;
            }
            $newestWithDb = $newestWithDb !== '' ? $newestWithDb : $name; // nor the newest one with the database,
            $newestFull   = $newestFull !== '' || !$holds['uploads'] ? $newestFull : $name; // or with media too.
        }
        array_push($keepAlways, $newestWithDb, $newestFull);

        $deleted = array();
        foreach ($own as $files) {
            foreach (array_slice($files, $keep) as $file) {
                if (!in_array($file, $keepAlways, true) && self::delete($file)) {
                    $deleted[] = $file;
                }
            }
        }
        return $deleted;
    }

    /**
     * Whether a listed backup holds the database and the media files: from its manifest, or from the
     * kind of backup in its name when the manifest cannot be read (encrypted).
     *
     * @param array<string, mixed> $bundle
     * @return array{db: bool, uploads: bool}
     */
    private static function holds(array $bundle): array {
        if (is_array($bundle['manifest'] ?? null) && !empty($bundle['manifest']['components'])) {
            $components = (array) $bundle['manifest']['components'];
            return array('db' => in_array('db', $components, true), 'uploads' => in_array('uploads', $components, true));
        }
        $type = preg_match('/-(full-core|full|db|media|custom|bundle)-\d{8}-\d{6}-/', (string) $bundle['filename'], $m) === 1 ? $m[1] : '';
        return array('db' => $type !== 'media', 'uploads' => in_array($type, array('full', 'full-core', 'media'), true));
    }

    /**
     * Appends one piece of an incoming upload (browser or another site) and, when the
     * last piece arrives, validates the bundle and stores it.
     *
     * @param string|null $tmpFile Uploaded temp file, or null to use $data.
     * @return array{complete: bool, received?: float, filename?: string, expected?: float}
     *         'expected' is set when the offset does not match (the caller should resume from there).
     * @throws \InvalidArgumentException|\RuntimeException On invalid input or I/O errors.
     */
    public static function receiveChunk(string $uploadId, float $offset, float $total, string $name, ?string $tmpFile, string $data = ''): array {
        $uploadId = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $uploadId));
        $name     = sanitize_file_name($name);
        if (strlen($uploadId) < 16 || strlen($uploadId) > 64) {
            throw new \InvalidArgumentException(esc_html__('Invalid upload ID.', 'slice-backup'));
        }
        if (!preg_match('/\.(zip|slicebk)$/i', $name)) {
            throw new \InvalidArgumentException(esc_html__('Only .zip and .slicebk bundles can be uploaded.', 'slice-backup'));
        }
        if ($total <= 0) {
            throw new \InvalidArgumentException(esc_html__('The file is empty.', 'slice-backup'));
        }

        // The upload ID comes from the sender and is only a label: the file on disk is named
        // from a keyed hash of it, so it cannot be predicted (and the same ID always finds
        // the same file, which is what lets an interrupted upload resume).
        $part    = self::dir() . '/' . substr(hash_hmac('sha256', $uploadId, basename(self::dir())), 0, 40) . '.part';
        $current = is_file($part) ? self::filesize($part) : 0.0;
        if ($current < 0.5) {
            self::assertRoomFor($total); // The size is the sender's claim: check it before the first piece is stored.
        }
        if (abs($offset - $current) > 0.5) {
            return array('complete' => false, 'expected' => $current);
        }

        $stored = self::appendPiece($part, $current, $tmpFile, $data);
        if ($stored === null) {
            // The same piece arrived twice at once (a retry): the other request is storing it.
            clearstatcache(true, $part);
            return array('complete' => false, 'expected' => is_file($part) ? self::filesize($part) : 0.0);
        }
        if (!$stored) {
            throw new \RuntimeException(esc_html__('Could not write the uploaded data. Check free disk space.', 'slice-backup'));
        }

        clearstatcache(true, $part);
        $received = self::filesize($part);
        if ($received < $total) {
            return array('complete' => false, 'received' => $received);
        }
        if ($received > $total) {
            wp_delete_file($part);
            throw new \RuntimeException(esc_html__('The uploaded file is larger than expected. Please upload it again.', 'slice-backup'));
        }

        if (Crypto::isEncryptedFile($part)) {
            $name = (string) preg_replace('/\.zip$/i', '.slicebk', $name);
        } else {
            if (!class_exists('ZipArchive')) {
                wp_delete_file($part);
                throw new \RuntimeException(esc_html__('The PHP zip extension (ZipArchive) is required. Ask your host to enable it.', 'slice-backup'));
            }
            $zip = new \ZipArchive();
            if ($zip->open($part) !== true) {
                wp_delete_file($part);
                throw new \InvalidArgumentException(esc_html__('The uploaded file is not a valid zip archive.', 'slice-backup'));
            }
            $hasContent = $zip->locateName('bundle.json') !== false || $zip->locateName('database.sql') !== false;
            $zip->close();
            if (!$hasContent) {
                wp_delete_file($part);
                throw new \InvalidArgumentException(esc_html__('This zip file is not a Slice Backup bundle (bundle.json is missing).', 'slice-backup'));
            }
            $name = (string) preg_replace('/\.slicebk$/i', '.zip', $name);
        }

        $final = wp_unique_filename(self::dir(), self::importName($name));
        if (!rename($part, self::dir() . '/' . $final)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
            throw new \RuntimeException(esc_html__('Could not save the uploaded bundle.', 'slice-backup'));
        }
        return array('complete' => true, 'filename' => $final);
    }

    /**
     * Reads a byte range of a stored bundle (used when another site pulls a bundle).
     *
     * @throws \RuntimeException When the file cannot be read.
     */
    public static function readRange(string $name, float $offset, int $length): string {
        $path   = self::path($name);
        $handle = fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$handle) {
            throw new \RuntimeException(esc_html__('Could not read the bundle.', 'slice-backup'));
        }
        Crypto::seek($handle, $offset);
        $data = (string) fread($handle, max(1, min($length, 16777216))); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
        fclose($handle); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        return $data;
    }

    /**
     * Adds one piece to an upload, if the file still has the size $expected once this request alone
     * may write to it. A piece that could be stored only partly (disk full) is taken back.
     *
     * @return bool|null Whether it was stored; null when another request was faster.
     */
    private static function appendPiece(string $part, float $expected, ?string $tmpFile, string $data): ?bool {
        $out = fopen($part, 'cb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$out) {
            return false;
        }
        try {
            if (!flock($out, LOCK_EX)) {
                return false;
            }
            clearstatcache(true, $part);
            if (abs(self::filesize($part) - $expected) > 0.5) {
                return null;
            }
            fseek($out, 0, SEEK_END);
            if ($tmpFile !== null) {
                $in = fopen($tmpFile, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                $ok = false;
                if ($in) {
                    $ok = (float) stream_copy_to_stream($in, $out) === (float) filesize($tmpFile);
                    fclose($in); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                }
            } else {
                $ok = fwrite($out, $data) === strlen($data); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
            }
            $ok = fflush($out) && $ok;
            if (!$ok && PHP_INT_SIZE >= 8) {
                ftruncate($out, (int) $expected); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_ftruncate
            }
            return $ok;
        } finally {
            fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing releases the lock.
        }
    }

    /**
     * The storage folder if there is one, or ''. Creates, marks and protects nothing, so it is cheap
     * enough for every page view.
     */
    public static function existingDir(): string {
        if (self::$dir !== null) {
            return self::$dir;
        }
        foreach (array_unique(array(self::root(), self::defaultRoot())) as $root) {
            if (!is_dir($root)) {
                continue;
            }
            if (is_file($root . '/jobs/active')) {
                return $root; // A job of an earlier version.
            }
            foreach ((array) scandir($root) as $entry) {
                if (is_string($entry) && preg_match('/^[a-f0-9]{32}$/', $entry) === 1 && self::ownsVault($root, $entry)) {
                    return $root . '/' . $entry;
                }
            }
        }
        return '';
    }

    /** Site option holding which of this site's own bundles were encrypted when they were made. */
    public const ENCRYPTED_NAMES_OPTION = 'slice_backup_encrypted_names';

    private static function nameKey(string $name): string {
        return substr(hash('sha256', $name), 0, 24);
    }

    /**
     * Remembers that a bundle this site made was encrypted. Whether a file is encrypted is otherwise read
     * from the file itself, so someone who can replace the file (a bucket, a shared folder) could put a
     * plain archive under the same name and the plugin would restore it without asking for a passphrase.
     */
    public static function rememberEncrypted(string $name): void {
        $list = get_site_option(self::ENCRYPTED_NAMES_OPTION, array());
        $list = is_array($list) ? $list : array();
        $list[self::nameKey($name)] = time();
        if (count($list) > 500) {
            asort($list);
            $list = array_slice($list, -500, null, true);
        }
        if (is_multisite()) {
            update_site_option(self::ENCRYPTED_NAMES_OPTION, $list);
        } else {
            update_option(self::ENCRYPTED_NAMES_OPTION, $list, false); // Not loaded on every request.
        }
    }

    /**
     * Whether this site made the bundle encrypted. A file of that name that is not encrypted now has been replaced.
     */
    public static function wasEncrypted(string $name): bool {
        $list = get_site_option(self::ENCRYPTED_NAMES_OPTION, array());
        return is_array($list) && isset($list[self::nameKey($name)]);
    }

    /**
     * The message for a bundle that was encrypted when it was made and is a plain file now.
     */
    public static function downgradeMessage(): string {
        return __('This backup was encrypted when this site made it, but the file is not encrypted now. It may have been replaced by someone else, so it was not used. Download the backup again from where you stored it.', 'slice-backup');
    }

    /**
     * Whether a bundle name was generated by this site (encrypted bundles have no readable manifest).
     * Names from versions before 2.4.0 have no site mark: for those the site's name must be followed
     * directly by the kind of backup, which another site on the same host can still match.
     */
    public static function isOwnName(string $name): bool {
        if (self::hasSiteMark($name)) {
            return true;
        }
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $slug = sanitize_title($host !== '' ? $host : 'site');
        return preg_match('/^' . preg_quote($slug, '/') . '-(?:(?:auto-)?' . self::TYPE_PATTERN . '|preupdate-[a-z0-9_-]+)-\d{8}-\d{6}-[a-z0-9]{12}\.(?:zip|slicebk)$/', $name) === 1;
    }

    /**
     * Removes leftovers from interrupted runs. Call only while holding the lock.
     */
    public static function cleanupStale(): void {
        $dir = self::dir();
        $now = time();

        foreach ((array) scandir($dir) as $entry) {
            if (!is_string($entry) || $entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;

            if (strpos($entry, 'extract_') === 0 && is_dir($path)) {
                self::removeDirectory($path);
            } elseif (preg_match('/^(?:(?:verify|urlcheck)-[a-z0-9]{20}\.(?:zip|tmp)|urls-[a-z0-9]{20}\.ndjson|replace-(?:in|out)-[a-z0-9]{20}\.tmp)$/', $entry) === 1 && is_file($path) && ($now - (int) filemtime($path)) > HOUR_IN_SECONDS) {
                wp_delete_file($path); // A decrypted copy or a piece of the database, left by a request that was stopped.
            } elseif (strpos($entry, 'rootfiles-') === 0 && is_dir($path) && ($now - (int) filemtime($path)) > 7 * DAY_IN_SECONDS) {
                self::removeDirectory($path);
            } elseif (preg_match('/^database-[a-z0-9]+\.sql$/', $entry) && is_file($path)) {
                wp_delete_file($path);
            } elseif (substr($entry, -5) === '.part' && is_file($path) && ($now - (int) filemtime($path)) > DAY_IN_SECONDS) {
                wp_delete_file($path);
            }
        }
    }

    /**
     * Recursively removes a directory.
     */
    public static function removeDirectory(string $dir): void {
        $dir = rtrim($dir, '/\\');
        if (@lstat($dir) === false) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            return;
        }
        if (self::isLink($dir)) { // The folder itself can be a link or junction: it goes, its target stays.
            self::removeLink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) scandir($dir) as $entry) {
            if (!is_string($entry) || $entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            // A link is removed, never entered: what it points at may be anywhere on the server.
            if (is_file($path) && !is_link($path)) {
                wp_delete_file($path); // Checked first: asking where every file resolves to is slow.
            } elseif (self::isLink($path)) {
                self::removeLink($path);
            } elseif (is_dir($path)) {
                self::removeDirectory($path);
            } else {
                wp_delete_file($path);
            }
        }
        @rmdir($dir); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
    }

    /**
     * Whether a path is a link. is_link() does not see a Windows junction, so there anything that
     * resolves to another place than where it sits counts too.
     */
    private static function isLink(string $path): bool {
        if (is_link($path)) {
            return true;
        }
        if (DIRECTORY_SEPARATOR !== '\\') {
            return false;
        }
        $real   = realpath($path);
        $parent = realpath(dirname($path));
        if ($real === false || $parent === false) {
            return !is_dir($path) && !is_file($path); // A junction whose target is gone.
        }
        $path = str_replace('\\', '/', $path);
        return strcasecmp($real, rtrim($parent, '\\') . '\\' . substr($path, (int) strrpos($path, '/') + 1)) !== 0;
    }

    /** Removes a link or junction itself. */
    private static function removeLink(string $path): void {
        if (!@unlink($path)) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- wp_delete_file() cannot remove a link to a folder on Windows.
            @rmdir($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
        }
    }

    /**
     * Direct-access WordPress filesystem for the plugin's own working folder.
     *
     * The working folder is created by PHP itself, so direct access is always
     * the correct method; no credentials prompt is ever needed.
     */
    public static function filesystem(): \WP_Filesystem_Direct {
        static $fs = null;
        if (null === $fs) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
            $fs = new \WP_Filesystem_Direct(null);
        }
        return $fs;
    }

    /** Free space that must be left after a download or upload. */
    private const DISK_MARGIN_BYTES = 67108864;

    /**
     * Bytes a download or upload may still use here: the free disk space minus a safety margin,
     * and never more than the limit set with the slice_backup_max_bundle_bytes filter (0 = none).
     */
    public static function availableBytes(): float {
        $free = function_exists('disk_free_space') ? @disk_free_space(self::dir()) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Not available on every host; only the limit applies then.
        $room = $free === false ? INF : max(0.0, (float) $free - self::DISK_MARGIN_BYTES);
        $max  = (float) apply_filters('slice_backup_max_bundle_bytes', 0);
        return $max > 0 ? min($room, $max) : $room;
    }

    /**
     * Refuses a bundle that would not fit, before any of it is stored.
     *
     * @throws \RuntimeException When there is not enough room (or the bundle exceeds the limit).
     */
    public static function assertRoomFor(float $bytes): void {
        $room = self::availableBytes();
        if ($bytes > $room) {
            throw new \RuntimeException(
                esc_html(sprintf(
                    /* translators: 1: size of the bundle, 2: room available. */
                    __('This bundle (%1$s) does not fit: only %2$s can be stored here. Free up disk space or delete old bundles, then try again.', 'slice-backup'),
                    size_format($bytes, 1),
                    is_infinite($room) ? '-' : size_format($room, 1)
                ))
            );
        }
    }

    /**
     * Prevents two exports/restores from running at the same time.
     *
     * @throws \RuntimeException When another operation holds the lock.
     */
    public static function acquireLock(string $operation): void {
        $existing = get_site_option(self::LOCK_OPTION);
        if (is_array($existing) && (time() - (int) ($existing['time'] ?? 0)) > self::LOCK_TTL) {
            delete_site_option(self::LOCK_OPTION);
        }

        if (!add_site_option(self::LOCK_OPTION, array('op' => $operation, 'time' => time()))) {
            throw new \RuntimeException(esc_html__('Another backup or restore is already running. Wait for it to finish, then try again.', 'slice-backup'));
        }
    }

    /**
     * Releases the operation lock.
     */
    public static function releaseLock(): void {
        delete_site_option(self::LOCK_OPTION);
    }

    /**
     * Nonce-protected admin-ajax download URL for a bundle.
     */
    public static function downloadUrl(string $name): string {
        if ($name === '') {
            return '';
        }
        return add_query_arg(
            array(
                'action' => 'slice_backup_download',
                'file'   => rawurlencode($name),
                'nonce'  => wp_create_nonce('slice_backup_download'),
            ),
            admin_url('admin-ajax.php')
        );
    }

    /**
     * File size that stays correct above 2 GB on 32-bit PHP builds.
     */
    public static function filesize(string $path): float {
        if (!is_file($path)) {
            return 0.0;
        }

        $size = 0.0;
        $raw  = @filesize($path); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        if ($raw !== false && $raw >= 0) {
            $size = (float) sprintf('%u', $raw);
        }

        $fp = @fopen($path, 'rb'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if ($fp) {
            if (fseek($fp, 0, SEEK_END) === 0) {
                $tell = ftell($fp);
                if ($tell !== false && $tell > 0) {
                    $size = max($size, (float) sprintf('%u', $tell));
                }
            }
            fclose($fp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        }

        return $size;
    }

    /**
     * Streams a file to the browser in 2 MB chunks with HTTP Range (resume) support.
     * Ends the request.
     */
    public static function streamFile(string $filePath, string $contentType = 'application/zip'): void {
        if (!is_file($filePath) || !is_readable($filePath)) {
            wp_die(esc_html__('The requested bundle does not exist or cannot be read.', 'slice-backup'), '', array('response' => 404));
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- long-running step; each step is still time-budgeted.
        }
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_apache_setenv -- Compression would corrupt the binary bundle download.
        }
        @ini_set('zlib.output_compression', 'Off'); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.IniSet.Risky, Squiz.PHP.DiscouragedFunctions.Discouraged -- compression would corrupt the binary download.

        // Output buffers would hold the whole file in memory.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $fileSize = self::filesize($filePath);
        $fp       = fopen($filePath, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$fp) {
            wp_die(esc_html__('Unable to open the bundle for reading.', 'slice-backup'), '', array('response' => 500));
        }

        $start   = 0.0;
        $end     = $fileSize > 0.0 ? $fileSize - 1.0 : 0.0;
        $partial = false;

        $range = isset($_SERVER['HTTP_RANGE']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_RANGE'])) : '';
        if ($range !== '' && preg_match('/bytes=\s*(\d*)-(\d*)/i', $range, $m)) {
            if ($m[1] !== '') {
                $start = (float) $m[1];
                if ($m[2] !== '') {
                    $end = min((float) $m[2], $fileSize - 1.0);
                }
            } elseif ($m[2] !== '') {
                $start = max(0.0, $fileSize - (float) $m[2]);
            }

            if ($start > $end || $start >= $fileSize) {
                status_header(416);
                header('Content-Range: bytes */' . sprintf('%.0f', $fileSize));
                fclose($fp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                exit;
            }
            $partial = true;
        }

        $length = max(0.0, $end - $start + 1.0);

        nocache_headers();
        header('X-Accel-Buffering: no');
        header('Content-Type: ' . $contentType);
        header('Content-Disposition: attachment; filename="' . basename($filePath) . '"');
        header('Accept-Ranges: bytes');
        header('X-Content-Type-Options: nosniff');
        if ($partial) {
            status_header(206);
            header('Content-Range: bytes ' . sprintf('%.0f-%.0f/%.0f', $start, $end, $fileSize));
        } else {
            status_header(200);
        }
        header('Content-Length: ' . sprintf('%.0f', $length));

        if ($start > 0.0) {
            // Seek in 1 GB steps so offsets above 2 GB work on 32-bit builds.
            $remaining = $start;
            while ($remaining > 0.0) {
                $step = (int) min($remaining, 1073741824.0);
                fseek($fp, $step, SEEK_CUR);
                $remaining -= $step;
            }
        }

        $chunk = 2097152;
        $left  = $length;
        while ($left > 0.0 && !feof($fp)) {
            if (connection_status() !== CONNECTION_NORMAL) {
                break;
            }
            $buffer = fread($fp, (int) min((float) $chunk, $left)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
            if ($buffer === false || $buffer === '') {
                break;
            }
            echo $buffer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file download.
            flush();
            $left -= strlen($buffer);
        }

        fclose($fp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }
}
