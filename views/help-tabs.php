<?php
/**
 * Text of the contextual Help tabs on the Slice Backup screen.
 *
 * Returns plain, translatable strings; Plugin::addHelpTabs() escapes them and wraps
 * each one in a paragraph. Every statement here describes existing behaviour.
 *
 * @package SliceBackup
 */

if (!defined('ABSPATH')) {
    exit;
}

return array(
    'overview'     => array(
        'title'      => __('Overview', 'slice-backup'),
        'paragraphs' => array(
            __('Slice Backup saves this site\'s database and files as one backup file, puts a backup back onto a site, and moves sites between servers.', 'slice-backup'),
            __('Home shows the backup status and leads to the main actions, with step-by-step guides. Back up creates a backup. Saved backups lists the backups on this server and in your cloud storage. Restore puts a backup back onto this site. Migration moves a site, with a file or directly between two sites. Settings holds cloud storage, scheduled backups, encryption and general options. System checks whether this server is ready.', 'slice-backup'),
            __('Backups and restores run on the server in small steps that continue automatically, so you can leave the page while they run.', 'slice-backup'),
        ),
    ),
    'backing-up'   => array(
        'title'      => __('Backing up', 'slice-backup'),
        'paragraphs' => array(
            __('Choose a backup type or pick exactly which parts to include. Full site is the usual choice for moving a site; Database only is a quick safety copy of your content and settings.', 'slice-backup'),
            __('Encryption protects the backup with a passphrase of at least 8 characters. Without the passphrase nobody can restore it, so keep it somewhere safe.', 'slice-backup'),
            __('Backups are kept in a protected folder on this server, shown under Settings > General. They may contain passwords and personal data: download them, store them somewhere safe, and delete copies you no longer need.', 'slice-backup'),
            __('After each new manual backup, older manual backups beyond the number set under Settings > General are deleted. Scheduled backups follow the schedule\'s own rules, and backups uploaded from other sites are never deleted automatically.', 'slice-backup'),
        ),
    ),
    'restoring'    => array(
        'title'      => __('Restoring and undo', 'slice-backup'),
        'paragraphs' => array(
            __('Choose a backup: upload a file, use one saved on this server, download one from cloud storage or a share link, or fetch another site on the Migration tab. Then check the addresses, choose the parts to restore and confirm.', 'slice-backup'),
            __('The database, plugins and themes are prepared next to the live ones and switched over in one step at the end. The versions they replace are kept as a safety copy for 7 days: "Undo this restore" puts them back, and "Delete safety copy" removes it sooner.', 'slice-backup'),
            __('Media, must-use plugins, translations, WordPress core and server config files are copied straight into place and are not covered by undo. WordPress core and server config files are restored only if you tick them, and wp-config.php is never restored.', 'slice-backup'),
            __('Restoring the database replaces this site\'s users, so you will be logged out. Log in with an account from the backup.', 'slice-backup'),
            __('Restored plugins and themes that cannot run on this server\'s PHP version are listed in the restore report. They are deactivated or switched only if you tick that option before restoring; it is off by default.', 'slice-backup'),
        ),
    ),
    'moving'       => array(
        'title'      => __('Moving a site', 'slice-backup'),
        'paragraphs' => array(
            __('With a file: back up this site and download the backup. On the new server, install WordPress and Slice Backup, then upload the file under Restore.', 'slice-backup'),
            __('Sending from this site: on the new site, create a transfer key on the Migration tab. On this site, paste it under Migration > Send this site to another site. You can choose to restore it there automatically.', 'slice-backup'),
            __('Fetching from the new site: on this site, create a transfer key. On the new site, paste it under Migration > Fetch another site to this one.', 'slice-backup'),
            __('Links in the database are changed from the old address to the new one during the restore. Anyone who has a transfer key can overwrite or copy the site that created it, so choose a short validity and revoke the key when you are done.', 'slice-backup'),
        ),
    ),
    'schedules'    => array(
        'title'      => __('Schedules and storage', 'slice-backup'),
        'paragraphs' => array(
            __('Scheduled backups run through WP-Cron, which runs when people visit the site. On low-traffic sites, add a server cron job that calls wp-cron.php every 5 minutes.', 'slice-backup'),
            __('Cloud storage uses your own account with an S3-compatible service, an SFTP server or Dropbox. Use Test connection to check the details.', 'slice-backup'),
            __('Encrypting scheduled backups needs a passphrase saved under Settings > Encryption, and uploading them needs cloud storage to be set up first.', 'slice-backup'),
            __('Emails follow the Email me setting. A webhook, if you set one, is called after every scheduled backup.', 'slice-backup'),
        ),
    ),
    'troubleshoot' => array(
        'title'      => __('Troubleshooting', 'slice-backup'),
        'paragraphs' => array(
            __('Start with the System tab: anything that needs fixing is listed first, with what to do. Copy report gives you text you can send to your host.', 'slice-backup'),
            __('PHP zip extension missing: backups cannot be created or restored until your host enables it.', 'slice-backup'),
            __('"Backups hidden from the web" shows No: your web server ignores the .htaccess protection (common with Nginx). Ask your host to add the rule shown on the System tab.', 'slice-backup'),
            __('Scheduled backups do not run on time: WP-Cron may be disabled or the site gets few visits. Add a server cron job.', 'slice-backup'),
            __('A backup or restore keeps failing with a time-out or memory error: lower "Seconds per work step" or "Database rows read at a time" under Settings > General.', 'slice-backup'),
            __('A large upload keeps failing: copy the backup file into the backup folder by FTP instead. It then appears under Saved backups.', 'slice-backup'),
            __('Logged out after a restore: this is expected when the database is restored. Log in with an account from the backup.', 'slice-backup'),
            __('Command line: wp slice-backup export, import, list, delete, pull, fetch-link, cloud-test, resume and rollback.', 'slice-backup'),
        ),
    ),
);
