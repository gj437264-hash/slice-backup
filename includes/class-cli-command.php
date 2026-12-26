<?php
/**
 * WP-CLI commands. Recommended for large sites: no web server time limits apply.
 *
 * @package SliceBackup
 */

declare(strict_types=1);

namespace SliceBackup;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Back up, migrate and restore sites with Slice Backup.
 */
final class CliCommand {
    /**
     * Creates a bundle.
     *
     * ## OPTIONS
     *
     * [--preset=<preset>]
     * : What to include.
     * ---
     * default: full
     * options:
     *   - full
     *   - turnkey_full
     *   - db_only
     *   - media_only
     * ---
     *
     * [--components=<list>]
     * : Comma-separated components, overrides --preset. Any of: db, uploads, plugins, themes, mu_plugins, languages, root_files, wp_core.
     *
     * [--subsite=<id>]
     * : Multisite only: export a single network site.
     *
     * [--standalone]
     * : With --subsite, convert the site into a standalone single-site bundle.
     *
     * [--exclude-spam]
     * : Skip spam and trashed comments.
     *
     * [--exclude-revisions]
     * : Skip post revisions and trashed posts.
     *
     * [--exclude-transients]
     * : Skip cached transients.
     *
     * [--encrypt]
     * : Encrypt the bundle with AES-256-GCM.
     *
     * [--passphrase=<passphrase>]
     * : Passphrase for --encrypt. Defaults to the saved passphrase.
     *
     * [--upload]
     * : Upload the bundle to the configured cloud storage.
     *
     * [--push=<key>]
     * : Send the bundle to another site, using a transfer key created on that site.
     *
     * [--push-restore]
     * : With --push, restore the bundle on the other site (overwrites it).
     *
     * [--[no-]verify]
     * : Verify the finished bundle, or skip it (the "Verify backups" setting is used otherwise).
     *
     * ## EXAMPLES
     *
     *     wp slice-backup export
     *     wp slice-backup export --preset=db_only
     *     wp slice-backup export --components=db,uploads --exclude-revisions
     *
     * @param string[]             $args
     * @param array<string, mixed> $assocArgs
     */
    public function export(array $args, array $assocArgs): void {
        $options = array(
            'export_type'                => (string) ($assocArgs['preset'] ?? 'full'),
            'exclude_spam'               => !empty($assocArgs['exclude-spam']),
            'exclude_revisions'          => !empty($assocArgs['exclude-revisions']),
            'exclude_transients'         => !empty($assocArgs['exclude-transients']),
            'encrypt'                    => !empty($assocArgs['encrypt']),
            'passphrase'                 => (string) ($assocArgs['passphrase'] ?? ''),
            'upload'                     => !empty($assocArgs['upload']),
            'push_key'                   => (string) ($assocArgs['push'] ?? ''),
            'push_restore'               => !empty($assocArgs['push-restore']),
        );
        if (isset($assocArgs['verify'])) {
            $options['verify'] = (bool) $assocArgs['verify']; // Otherwise the "Verify backups" setting decides.
        }

        if (!empty($assocArgs['components'])) {
            $chosen = array_map('trim', explode(',', (string) $assocArgs['components']));
            $bad    = array_diff($chosen, MigratorEngine::COMPONENTS);
            if (!empty($bad)) {
                \WP_CLI::error('Unknown component(s): ' . implode(', ', $bad));
            }
            foreach (MigratorEngine::COMPONENTS as $key) {
                $options['include_' . $key] = in_array($key, $chosen, true);
            }
        }

        if (!empty($assocArgs['subsite'])) {
            $options['multisite_mode']             = 'subsite';
            $options['subsite_id']                 = (int) $assocArgs['subsite'];
            $options['convert_subsite_standalone'] = !empty($assocArgs['standalone']);
        }

        \WP_CLI::log('Creating bundle...');
        try {
            $job    = MigratorEngine::runToCompletion(MigratorEngine::startExport($options, 'cli'), array($this, 'progress'));
            if ($job->status !== 'done') {
                throw new \RuntimeException(esc_html($job->error));
            }
            $result = (array) $job->data['result'];
        } catch (\Throwable $e) {
            \WP_CLI::error(Plugin::errorText($e));
            return;
        }

        \WP_CLI::success(sprintf('Created %s (%s) in %s%s', $result['bundleFile'], $result['formattedSize'], Storage::dir(), !empty($result['uploaded']) ? ' and uploaded it to cloud storage' : ''));
        if (isset($result['verification'])) {
            $level = (string) $result['verification']['level'];
            if ($level === 'failed') {
                \WP_CLI::warning('Verification FAILED: ' . implode(' ', (array) $result['verification']['messages']));
            } else {
                \WP_CLI::log($level === 'verified' ? 'Verified.' : 'Verified (partial): some checks could not run.');
            }
        }
        foreach ($job->warnings as $warning) {
            \WP_CLI::warning((string) $warning);
        }
        foreach ($result['deletedOldBundles'] as $old) {
            \WP_CLI::log('Removed old bundle (retention setting): ' . $old);
        }
    }

    /**
     * Restores a bundle into this site.
     *
     * ## OPTIONS
     *
     * <file>
     * : Path to a bundle, or the name of a bundle already in the backup folder.
     *
     * [--restore=<list>]
     * : Comma-separated components to restore.
     * ---
     * default: db,uploads
     * ---
     *
     * [--old-url=<url>]
     * : URL to replace. Defaults to the source site URL stored in the bundle.
     *
     * [--new-url=<url>]
     * : Replacement URL. Defaults to this site's URL.
     *
     * [--isolate]
     * : Deactivate restored plugins that cannot run on this PHP version, and switch from an incompatible restored theme to one that is already installed. Off by default: without it, incompatible plugins and themes are only listed in the report.
     *
     * [--allow-damaged]
     * : Restore even if the backup failed verification, no longer matches its checksum, or its database could not be imported completely. Off by default: the restore stops before anything on the live site is changed.
     *
     * [--passphrase=<passphrase>]
     * : Passphrase of an encrypted (.slicebk) bundle. Defaults to the saved passphrase.
     *
     * [--yes]
     * : Skip the confirmation prompt.
     *
     * ## EXAMPLES
     *
     *     wp slice-backup import ~/example-com-full-20260101-120000-abc.zip --restore=db,uploads,plugins,themes
     *
     * @param string[]             $args
     * @param array<string, mixed> $assocArgs
     */
    public function import(array $args, array $assocArgs): void {
        $file = (string) $args[0];
        $name = $this->ensureInStorage($file);

        $restore = array_map('trim', explode(',', (string) ($assocArgs['restore'] ?? 'db,uploads')));
        $bad     = array_diff($restore, MigratorEngine::COMPONENTS);
        if (!empty($bad)) {
            \WP_CLI::error('Unknown component(s): ' . implode(', ', $bad));
        }

        \WP_CLI::confirm(sprintf('Restore %s into %s? This overwrites: %s.', $name, (string) get_option('siteurl'), implode(', ', $restore)), $assocArgs);

        $options = array(
            'old_url'           => (string) ($assocArgs['old-url'] ?? ''),
            'new_url'           => (string) ($assocArgs['new-url'] ?? ''),
            'isolate_conflicts' => (bool) \WP_CLI\Utils\get_flag_value($assocArgs, 'isolate', false),
            'allow_damaged'     => (bool) \WP_CLI\Utils\get_flag_value($assocArgs, 'allow-damaged', false),
            'passphrase'        => (string) ($assocArgs['passphrase'] ?? ''),
        );
        foreach (MigratorEngine::COMPONENTS as $key) {
            $options['restore_' . $key] = in_array($key, $restore, true);
        }

        \WP_CLI::log('Restoring ' . $name . '...');
        try {
            $job = MigratorEngine::runToCompletion(MigratorEngine::startRestore($name, $options, 'cli'), array($this, 'progress'));
            if ($job->status !== 'done') {
                throw new \RuntimeException(esc_html($job->error));
            }
            $result = (array) $job->data['result'];
        } catch (\Throwable $e) {
            \WP_CLI::error(Plugin::errorText($e));
            return;
        }
        // Parts the host does not let this site write were left out: say so as a warning, not only as a note.
        foreach ((array) ($job->data['skippedParts'] ?? array()) as $component => $reason) {
            \WP_CLI::warning(sprintf('Not restored: %s. %s', (string) $component, (string) $reason));
        }

        $db = $result['summary']['database'];
        if (is_array($db)) {
            \WP_CLI::log(sprintf('Database: %d statements, %d errors.', $db['statements'], $db['errors']));
            foreach ($db['errorSamples'] as $sample) {
                \WP_CLI::warning($sample);
            }
        }
        foreach ($result['summary']['notes'] as $note) {
            \WP_CLI::log('Note: ' . $note);
        }
        foreach ($result['compatibilityReport']['items'] as $item) {
            if ($item['status'] !== 'compatible') {
                \WP_CLI::warning(sprintf('%s %s: %s %s', ucfirst($item['type']), $item['name'], $item['issue'], $item['actionTaken']));
            }
        }
        if (!empty($result['summary']['skippedEntries'])) {
            \WP_CLI::warning(sprintf('%d damaged archive entries were skipped.', count($result['summary']['skippedEntries'])));
        }
        foreach ($job->warnings as $warning) {
            \WP_CLI::warning((string) $warning);
        }

        \WP_CLI::success('Restore finished.');
    }

    /**
     * Lists stored bundles.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format.
     * ---
     * default: table
     * options:
     *   - table
     *   - json
     *   - csv
     * ---
     *
     * @subcommand list
     *
     * @param string[]             $args
     * @param array<string, mixed> $assocArgs
     */
    public function list_(array $args, array $assocArgs): void {
        $rows = array();
        foreach (Storage::listBundles() as $bundle) {
            $rows[] = array(
                'file'       => $bundle['filename'],
                'size'       => $bundle['formattedSize'],
                'created'    => gmdate('Y-m-d H:i:s', (int) $bundle['created']),
                'source'     => is_array($bundle['manifest']) ? $bundle['manifest']['siteurl'] : '',
                'components' => is_array($bundle['manifest']) ? implode(',', $bundle['manifest']['components']) : '',
                'verified'   => (string) $bundle['verification']['level'],
            );
        }
        \WP_CLI\Utils\format_items((string) ($assocArgs['format'] ?? 'table'), $rows, array('file', 'size', 'created', 'source', 'components', 'verified'));
    }

    /**
     * Verifies a stored bundle: archive structure, every file against its checksum, the end of the
     * database file, and (for encrypted bundles) the encrypted data. Updates the bundle's stored result.
     *
     * An encrypted bundle is decrypted to a temporary file while it is checked, so allow free disk
     * space for one plain copy. Verification shows the file is intact; it does not test a restore.
     *
     * ## OPTIONS
     *
     * <file>
     * : Bundle file name in the backup folder.
     *
     * [--passphrase=<passphrase>]
     * : Passphrase of an encrypted bundle. Defaults to the saved passphrase.
     *
     * ## EXAMPLES
     *
     *     wp slice-backup verify my-site-full-20261220-101500-abcd1234.zip
     *
     * @param string[]             $args
     * @param array<string, mixed> $assocArgs
     */
    public function verify(array $args, array $assocArgs): void {
        $name = sanitize_file_name(basename((string) ($args[0] ?? '')));
        try {
            $passphrase = (string) ($assocArgs['passphrase'] ?? '');
            if ($passphrase === '') {
                $passphrase = Plugin::storedPassphrase();
            }
            \WP_CLI::log('Verifying ' . $name . '...');
            $result = Verifier::verifyStored($name, $passphrase);
        } catch (\Throwable $e) {
            \WP_CLI::error(Plugin::errorText($e));
            return;
        }

        foreach ($result['messages'] as $message) {
            \WP_CLI::warning($message);
        }
        if ($result['level'] === 'failed') {
            \WP_CLI::error('Verification failed. Keep this file and create a new backup.');
            return;
        }
        if ($result['level'] === 'partial') {
            \WP_CLI::warning(sprintf('Verified (partial): %d large file(s) were not read back.', $result['skipped']));
        }
        \WP_CLI::success($result['level'] === 'verified' ? 'Verified.' : 'Checks passed (partial).');
    }

    /**
     * Compares the web addresses listed in a stored bundle with this site: which still exist,
     * which have a new address, which may match something else, which are gone. Writes the
     * report shown under "Address check" on the Restore tab. Nothing is changed or redirected.
     *
     * ## OPTIONS
     *
     * <file>
     * : Bundle file name in the backup folder.
     *
     * [--passphrase=<passphrase>]
     * : Passphrase of an encrypted bundle. Defaults to the saved passphrase.
     *
     * ## EXAMPLES
     *
     *     wp slice-backup url-check my-site-full-20261220-101500-abcd1234.zip
     *
     * @subcommand url-check
     *
     * @param string[]             $args
     * @param array<string, mixed> $assocArgs
     */
    public function url_check(array $args, array $assocArgs): void {
        $name = sanitize_file_name(basename((string) ($args[0] ?? '')));
        try {
            $passphrase = (string) ($assocArgs['passphrase'] ?? '');
            if ($passphrase === '') {
                $passphrase = Plugin::storedPassphrase();
            }
            \WP_CLI::log('Checking ' . $name . '...');
            $summary = UrlCheck::runStored($name, $passphrase);
        } catch (\Throwable $e) {
            \WP_CLI::error(Plugin::errorText($e));
            return;
        }
        $c = $summary['counts'];
        \WP_CLI::log(sprintf('%d addresses compared: %d unchanged, %d with a new address, %d to review, %d not found.', $c['total'], $c['same'], $c['moved'], $c['suggested'], $c['unresolved']));
        if (!empty($summary['change']['codes'])) {
            \WP_CLI::log(sprintf('Site address changed (%s): %s to %s', implode(', ', $summary['change']['codes']), $summary['change']['oldBase'], $summary['change']['newBase']));
        }
        if (!empty($summary['truncated']) || !empty($summary['listCut'])) {
            \WP_CLI::warning('The list was cut because the site has a very large number of addresses.');
        }
        \WP_CLI::success('Report saved. Open Slice Backup > Restore > Address check to review it.');
    }

    /**
     * Deletes a stored bundle.
     *
     * ## OPTIONS
     *
     * <file>
     * : Bundle file name.
     *
     * [--yes]
     * : Skip the confirmation prompt.
     *
     * @param string[]             $args
     * @param array<string, mixed> $assocArgs
     */
    public function delete(array $args, array $assocArgs): void {
        \WP_CLI::confirm(sprintf('Delete %s?', $args[0]), $assocArgs);
        try {
            Storage::delete((string) $args[0]);
        } catch (\Throwable $e) {
            \WP_CLI::error(Plugin::errorText($e));
        }
        \WP_CLI::success('Deleted.');
    }

    /**
     * Fetches a bundle from another site into this site's backup folder.
     *
     * ## OPTIONS
     *
     * <key>
     * : Transfer key created on the other site (Migration tab).
     *
     * [--preset=<preset>]
     * : What to copy.
     * ---
     * default: full
     * options:
     *   - full
     *   - db_only
     *   - media_only
     * ---
     *
     * ## EXAMPLES
     *
     *     wp slice-backup pull slicebk1.eyJ1Ijoi... && wp slice-backup list
     *
     * @param string[]             $args
     * @param array<string, mixed> $assocArgs
     */
    public function pull(array $args, array $assocArgs): void {
        try {
            $job = MigratorEngine::runToCompletion(MigratorEngine::startPull((string) $args[0], array('export_type' => (string) ($assocArgs['preset'] ?? 'full')), 'cli'), array($this, 'progress'));
            if ($job->status !== 'done') {
                throw new \RuntimeException(esc_html($job->error));
            }
        } catch (\Throwable $e) {
            \WP_CLI::error(Plugin::errorText($e));
            return;
        }
        \WP_CLI::success(sprintf('Fetched %s. Restore it with: wp slice-backup import %s', $job->data['result']['bundleFile'], $job->data['result']['bundleFile']));
    }

    /**
     * Imports a bundle straight from a publicly-shared link (Google Drive, OneDrive,
     * SharePoint, Dropbox, or a direct URL), without downloading it locally first.
     *
     * <url>
     * : The "share" link. It must have open access ("anyone with the link").
     *
     * ## EXAMPLES
     *
     *     wp slice-backup fetch-link "https://drive.google.com/file/d/XXXX/view?usp=sharing" && wp slice-backup list
     *
     * @subcommand fetch-link
     *
     * @param string[] $args
     */
    public function fetch_link(array $args): void {
        try {
            $job = MigratorEngine::runToCompletion(MigratorEngine::startLinkImport((string) $args[0], 'cli'), array($this, 'progress'));
            if ($job->status !== 'done') {
                throw new \RuntimeException(esc_html($job->error));
            }
        } catch (\Throwable $e) {
            \WP_CLI::error(Plugin::errorText($e));
            return;
        }
        \WP_CLI::success(sprintf('Fetched %s. Restore it with: wp slice-backup import %s', $job->data['result']['bundleFile'], $job->data['result']['bundleFile']));
    }

    /**
     * Tests the saved cloud storage settings.
     *
     * @subcommand cloud-test
     *
     * @param string[]             $args
     * @param array<string, mixed> $assocArgs
     */
    public function cloud_test(array $args, array $assocArgs): void {
        try {
            \WP_CLI::success(Cloud::test(Cloud::config())['message']);
        } catch (\Throwable $e) {
            \WP_CLI::error(Plugin::errorText($e));
        }
    }

    /**
     * Continues the backup or restore that is still running, for example after its PHP
     * process was stopped by the server. It carries on from the last saved position.
     *
     * [--cancel]
     * : Cancel the running job safely instead of continuing it.
     *
     * ## EXAMPLES
     *
     *     wp slice-backup resume
     *     wp slice-backup resume --cancel
     *
     * @param string[]             $args
     * @param array<string, mixed> $assocArgs
     */
    public function resume(array $args, array $assocArgs): void {
        $job = Job::active();
        if ($job === null) {
            \WP_CLI::success('No backup or restore is running.');
            return;
        }
        if (!empty($assocArgs['cancel'])) {
            $now = MigratorEngine::cancel($job);
            \WP_CLI::success($now ? 'Cancelled.' : 'Another process is working on the job; it will stop at its next safe point.');
            return;
        }
        \WP_CLI::log(sprintf('Continuing the %s job %s...', $job->type, $job->id));
        $job = MigratorEngine::runToCompletion($job, array($this, 'progress'));
        if ($job->status !== 'done') {
            \WP_CLI::error($job->error !== '' ? $job->error : 'The job did not finish (' . $job->status . ').');
        }
        \WP_CLI::success('Finished.');
    }

    /**
     * Shows, undoes, or discards the safety copy kept from the last restore.
     *
     * ## OPTIONS
     *
     * [<action>]
     * : What to do.
     * ---
     * default: status
     * options:
     *   - status
     *   - undo
     *   - discard
     * ---
     *
     * [--yes]
     * : Skip the confirmation prompt for undo/discard.
     *
     * ## EXAMPLES
     *
     *     wp slice-backup rollback
     *     wp slice-backup rollback undo
     *     wp slice-backup rollback discard --yes
     *
     * @param string[]             $args
     * @param array<string, mixed> $assocArgs
     */
    public function rollback(array $args, array $assocArgs): void {
        $action = (string) ($args[0] ?? 'status');
        $info   = RestoreRollback::info();

        if ($action === 'status') {
            if ($info === null) {
                \WP_CLI::success('No safety copy is available.');
                return;
            }
            \WP_CLI::log(sprintf('Safety copy from %s: %d database tables, %d plugin/theme folders. Bundle: %s', $info['when'], $info['tables'], $info['folders'], $info['bundle']));
            return;
        }

        if ($info === null) {
            \WP_CLI::error('No safety copy is available.');
        }

        if ($action === 'undo') {
            \WP_CLI::confirm('Put the database, plugins and themes back as they were before the last restore?', $assocArgs);
            try {
                $result = RestoreRollback::undo();
            } catch (\Throwable $e) {
                \WP_CLI::error(Plugin::errorText($e));
            }
            \WP_CLI::success(sprintf('Restore undone: %d tables, %d folders.', $result['tables'], $result['folders']));
            return;
        }

        \WP_CLI::confirm('Delete the safety copy? You will no longer be able to undo the last restore.', $assocArgs);
        try {
            $result = RestoreRollback::discard();
        } catch (\Throwable $e) {
            \WP_CLI::error(Plugin::errorText($e));
        }
        \WP_CLI::success(sprintf('Safety copy deleted: %d tables, %d folders.', $result['tables'], $result['folders']));
    }

    /**
     * Prints job progress (used as a callback).
     *
     * @internal
     */
    public function progress(Job $job): void {
        static $last = '';
        $line = sprintf('[%5.1f%%] %s %s', (float) $job->progress['percent'], $job->progress['label'], $job->progress['detail']);
        if ($line !== $last) {
            \WP_CLI::log($line);
            $last = $line;
        }
    }

    /**
     * Copies a bundle given by path into the backup folder and returns its file name.
     */
    private function ensureInStorage(string $file): string {
        $dir = Storage::dir();

        if (is_file($file)) {
            $real = wp_normalize_path((string) realpath($file));
            if (dirname($real) === $dir) {
                return basename($real);
            }
            // The copy is given an unguessable name: the backup folder denies web access,
            // but a bundle must not be reachable by guessing its file name either.
            $name = wp_unique_filename($dir, Storage::importName(basename($file)));
            if (!Storage::isBundleName($name)) {
                \WP_CLI::error('The bundle must be a .zip file.');
            }
            \WP_CLI::log('Copying bundle into ' . $dir . '...');
            if (!copy($file, $dir . '/' . $name)) {
                \WP_CLI::error('Could not copy the bundle into the backup folder.');
            }
            return $name;
        }

        $name = sanitize_file_name(basename($file));
        if (!is_file($dir . '/' . $name)) {
            \WP_CLI::error('Bundle not found: ' . $file);
        }
        return $name;
    }
}
