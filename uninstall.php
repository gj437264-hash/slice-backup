<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Removes settings and temporary files. Stored bundles are deleted only when the
 * SLICE_BACKUP_DELETE_BUNDLES_ON_UNINSTALL constant is true, so backups are not lost by accident.
 *
 * @package SliceBackup
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

// The safety copy of the last restore must be read before its option is deleted below.
$slice_backup_rollback = get_site_option('slice_backup_rollback');

$slice_backup_options = array(
    'slice_backup_settings',
    'slice_backup_last_report',
    'slice_backup_db_version',
    'slice_backup_lock',
    'slice_backup_schedule_last',
    'slice_backup_retention_error',
    'slice_backup_rollback',
    'slice_backup_runs',
    'slice_backup_preupdate_last',
    'slice_backup_urlcheck',
    'slice_backup_redirects',
    'slice_backup_redirect_paths',
    'slice_backup_encrypted_names',
);
foreach ($slice_backup_options as $slice_backup_option) {
    delete_option($slice_backup_option);
    delete_site_option($slice_backup_option);
}
delete_site_transient('slice_backup_web_probe');
delete_site_transient('slice_backup_dropbox_access');
wp_clear_scheduled_hook('slice_backup_scheduled_backup');
wp_unschedule_hook('slice_backup_job_tick');
wp_unschedule_hook('slice_backup_cleanup_safety_copy');

// Site-to-site transfer's replay-protection markers (short-lived; this just sweeps any left).
// Bulk delete by a wildcarded option_name: no wp_cache_* equivalent applies, and the option
// names being swept were never individually cached by this plugin.
global $wpdb;
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->esc_like('slice_backup_peer_n_') . '%'
    )
);

require_once __DIR__ . '/includes/class-storage.php';

// What a restore leaves inside wp-content/plugins and wp-content/themes: the hidden safety-copy,
// staging and scratch folders (old, possibly vulnerable code), and the safety copy's database tables.
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
$slice_backup_cleaner = new WP_Filesystem_Direct(null);
foreach (array(WP_PLUGIN_DIR, get_theme_root()) as $slice_backup_root) {
    $slice_backup_root = wp_normalize_path(untrailingslashit($slice_backup_root));
    foreach ((array) $slice_backup_cleaner->dirlist($slice_backup_root, true, false) as $slice_backup_name => $slice_backup_entry) {
        if ('d' === $slice_backup_entry['type'] && preg_match('/^\.slice-backup-(old|staging|trash)/', (string) $slice_backup_name)) {
            \SliceBackup\Storage::removeDirectory($slice_backup_root . '/' . $slice_backup_name); // Removes links without entering them.
        }
    }
}
if (is_array($slice_backup_rollback)) {
    // Keys between the copied tables must not keep any of them from being deleted.
    $wpdb->query('SET FOREIGN_KEY_CHECKS = 0'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    foreach ((array) ($slice_backup_rollback['tables'] ?? array()) as $slice_backup_table) {
        $slice_backup_old = is_array($slice_backup_table) ? ($slice_backup_table['old'] ?? '') : '';
        if (is_string($slice_backup_old) && preg_match('/^slbko[a-z0-9]{3}_[^\x00-\x1F]+$/D', $slice_backup_old)) {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $slice_backup_old)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
        }
    }
    $wpdb->query('SET FOREIGN_KEY_CHECKS = 1'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

// The temporary restore guard (normally removed when a restore ends).
$slice_backup_mu = wp_normalize_path(untrailingslashit(WPMU_PLUGIN_DIR));
foreach (array('0-slice-backup-restore-guard.php', 'slice-backup-restore-guard.json') as $slice_backup_guard) {
    $slice_backup_guard = $slice_backup_mu . '/' . $slice_backup_guard;
    if (is_file($slice_backup_guard) && strpos((string) file_get_contents($slice_backup_guard, false, null, 0, 600), 'slice-backup-restore-guard') !== false) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the header of a local file this plugin wrote.
        wp_delete_file($slice_backup_guard);
    }
}

if (is_multisite()) {
    switch_to_blog(get_main_site_id());
}
$slice_backup_uploads = wp_upload_dir(null, false);
if (is_multisite()) {
    restore_current_blog();
}

// The storage folder is slice-backup-temp/<32 random hex characters>/ inside wp-content/uploads, or
// inside the folder set with SLICE_BACKUP_DIR. Bundles written by earlier versions sit directly in
// slice-backup-temp.
$slice_backup_roots = array(wp_normalize_path(trailingslashit($slice_backup_uploads['basedir']) . 'slice-backup-temp'));
if (defined('SLICE_BACKUP_DIR') && is_string(SLICE_BACKUP_DIR) && preg_match('#^(?:/|[A-Za-z]:[/\\\\])#', trim(SLICE_BACKUP_DIR)) === 1) {
    $slice_backup_roots[] = wp_normalize_path(trailingslashit(trim(SLICE_BACKUP_DIR)) . 'slice-backup-temp');
}

// A folder set with SLICE_BACKUP_DIR can be shared: only this site's own folders in it are touched.

$slice_backup_delete_bundles = defined('SLICE_BACKUP_DELETE_BUNDLES_ON_UNINSTALL') && SLICE_BACKUP_DELETE_BUNDLES_ON_UNINSTALL;
$slice_backup_fs             = new WP_Filesystem_Direct(null);

foreach (array_unique($slice_backup_roots) as $slice_backup_index => $slice_backup_root) {
    if (!is_dir($slice_backup_root)) {
        continue;
    }
    $slice_backup_shared = $slice_backup_index > 0;
    if ($slice_backup_delete_bundles && !$slice_backup_shared) {
        $slice_backup_fs->rmdir($slice_backup_root, true);
        continue;
    }

    $slice_backup_dirs = $slice_backup_shared ? array() : array($slice_backup_root);
    foreach ((array) $slice_backup_fs->dirlist($slice_backup_root, true, false) as $slice_backup_name => $slice_backup_entry) {
        if ('d' === $slice_backup_entry['type'] && preg_match('/^[a-f0-9]{32}$/', (string) $slice_backup_name)
            && (!$slice_backup_shared || \SliceBackup\Storage::ownsVault($slice_backup_root, (string) $slice_backup_name))) {
            $slice_backup_dirs[] = $slice_backup_root . '/' . $slice_backup_name;
        }
    }
    if ($slice_backup_delete_bundles) {
        foreach ($slice_backup_dirs as $slice_backup_dir) {
            $slice_backup_fs->rmdir($slice_backup_dir, true);
        }
        continue;
    }

    // Tables of a restore that never finished: only those its own job file names (another site can share the database).
    foreach ($slice_backup_dirs as $slice_backup_dir) {
        if (!is_dir($slice_backup_dir . '/jobs')) {
            continue;
        }
        foreach ((array) $slice_backup_fs->dirlist($slice_backup_dir . '/jobs', true, false) as $slice_backup_name => $slice_backup_entry) {
            $slice_backup_state  = $slice_backup_dir . '/jobs/' . $slice_backup_name . '/state.json';
            $slice_backup_state  = 'd' === $slice_backup_entry['type'] && is_file($slice_backup_state) ? json_decode((string) $slice_backup_fs->get_contents($slice_backup_state), true) : null;
            $slice_backup_prefix = is_array($slice_backup_state) && is_string($slice_backup_state['data']['stagePrefix'] ?? null) ? $slice_backup_state['data']['stagePrefix'] : '';
            if (1 !== preg_match('/^slbks[a-z0-9]{3}_$/D', $slice_backup_prefix)) {
                continue;
            }
            $wpdb->query('SET FOREIGN_KEY_CHECKS = 0'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            foreach ((array) $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($slice_backup_prefix) . '%')) as $slice_backup_table) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $slice_backup_table)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
            }
            $wpdb->query('SET FOREIGN_KEY_CHECKS = 1'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }
    }

    foreach ($slice_backup_dirs as $slice_backup_dir) {
        // Remove everything except finished bundles (and the storage folder itself in the top folder).
        foreach ((array) $slice_backup_fs->dirlist($slice_backup_dir, true, false) as $slice_backup_name => $slice_backup_entry) {
            $slice_backup_path = $slice_backup_dir . '/' . $slice_backup_name;
            if ('d' === $slice_backup_entry['type']) {
                if ($slice_backup_dir === $slice_backup_root && preg_match('/^[a-f0-9]{32}$/', (string) $slice_backup_name)) {
                    continue;
                }
                $slice_backup_fs->rmdir($slice_backup_path, true);
            } elseif (!preg_match('/\.(zip|slicebk)$/i', (string) $slice_backup_name) && !in_array($slice_backup_name, array('.htaccess', 'web.config', 'index.php', 'index.html', '.vault', '.site'), true)) { // The two markers say whose folder it is.
                wp_delete_file($slice_backup_path);
            }
        }

        // Keep the web protection for the bundles that remain.
        $slice_backup_fs->put_contents(
            $slice_backup_dir . '/.htaccess',
            "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n",
            0644
        );
        $slice_backup_fs->put_contents($slice_backup_dir . '/index.php', "<?php\n// Silence is golden.\n", 0644);
    }
}
