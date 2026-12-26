=== Slice Backup – Backup, Restore & Migration ===
Contributors: gj437264
Tags: backup, migration, restore, cloud backup, encryption
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 2.4.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up, restore and migrate WordPress in small resumable steps: encrypted, scheduled, and sent to your own cloud storage or server.

== Description ==

**Slice Backup** packs your WordPress site into a single backup file (a "bundle") that you can keep on the server, download, send to your own cloud storage, or restore on another server.

Every feature is included for free. There are no paid add-ons, license keys or Slice Backup account, and you use your own storage.

= Documentation and Help =

* [Documentation](https://gj437264-hash.github.io/slice-backup-main/docs.html) – all guides on one page.
* [Getting started](https://gj437264-hash.github.io/slice-backup-main/docs.html#getting-started) – install the plugin and make a first backup.
* [Creating a backup](https://gj437264-hash.github.io/slice-backup-main/docs.html#backups) – what each backup type contains.
* [Restoring a backup](https://gj437264-hash.github.io/slice-backup-main/docs.html#restoring) – what a restore replaces, and [how to undo it](https://gj437264-hash.github.io/slice-backup-main/docs.html#rollback).
* [Migrating a site](https://gj437264-hash.github.io/slice-backup-main/docs.html#migration) – move with a file, or directly between two sites.
* [Cloud storage](https://gj437264-hash.github.io/slice-backup-main/docs.html#cloud-storage), [scheduled backups](https://gj437264-hash.github.io/slice-backup-main/docs.html#scheduling) and [encryption](https://gj437264-hash.github.io/slice-backup-main/docs.html#encryption) – set up automatic, off-site and protected backups.
* [Multisite](https://gj437264-hash.github.io/slice-backup-main/docs.html#multisite) and [WP-CLI](https://gj437264-hash.github.io/slice-backup-main/docs.html#wp-cli) – networks, and the command reference.
* [Troubleshooting](https://gj437264-hash.github.io/slice-backup-main/docs.html#troubleshooting) – common messages and how to fix them.
* [Changelog](https://gj437264-hash.github.io/slice-backup-main/changelog.html) – what changed in each version.
* [Support forum](https://wordpress.org/support/plugin/slice-backup/) – ask a question.

= Features =

* **Home tab** – backup status, the next scheduled run and step-by-step guides.
* **Resumable backups and restores** – work runs in short steps and continues from the last saved position.
* **Choose what to back up** – full site, full site + WordPress core, database only, media only, or a custom selection, with a size estimate before you start.
* **AES-256 encryption** – protect a bundle with your own passphrase.
* **Your own cloud storage** – S3-compatible storage, SFTP or Dropbox.
* **Site-to-site transfer** – move a site directly between two servers.
* **Scheduled backups** – with automatic rotation, email and webhook notifications.
* **Undo a restore** – the replaced database, plugins and themes are kept as a safety copy for 7 days.
* **Safe address changes** – links are rewritten without breaking serialized data.
* **System check** – see whether your server is ready before you need a backup.
* **Multisite, WP-CLI and REST API** support.

= Resumable backups and restores =

Backups and restores run as background jobs, with 20 seconds per step by default. They are driven by the open admin page, WordPress loopback requests and WP-Cron, so host and proxy time limits are less likely to interrupt them, and closing the browser does not cancel a running job.

= Restore and undo =

Restore from an uploaded file of any size (sent in resumable pieces), a saved backup, cloud storage, a public Google Drive, OneDrive/SharePoint or Dropbox share link, or another site.

The new database tables and the plugin and theme folders are prepared next to the live ones, then switched over in one step. You can undo that part for 7 days. Uploads, WordPress core, translations and loose root files are copied in place and cannot be undone, so back up the site first if you may need them. On a host that manages WordPress for you, Slice Backup checks first which folders it may write and leaves out the parts it cannot, telling you which, rather than failing halfway.

Before restoring, Slice Backup checks whether the plugins and themes can run on this server's PHP version, and lists the result in a downloadable report. Nothing is deactivated or switched unless you tick that option on the restore screen (or pass `--isolate` in WP-CLI).

= Migration =

The Migration tab has every way to move a site in one place: export, import, and direct transfer between two sites.

Links to the old address are replaced across the database, including `http://`, `https://` and scheme-less (`//`) forms, JSON-escaped ones and addresses inside other addresses, while serialized data stays valid. `unserialize()` is never called. Different database table prefixes are converted automatically.

On Multisite, you can restore the entire network, or turn one site into a standalone WordPress installation. Plugins that were network-activated, usually including Slice Backup, must then be activated again on the new site.

= Encryption =

* Bundles are encrypted with AES-256-GCM, using a key derived from your passphrase with PBKDF2-SHA256 (310,000 iterations).
* Every 1 MB chunk is authenticated, so changes, reordering or truncation are detected before a restore.
* Details about the source site and contents are encrypted too.
* Saved passphrases and storage keys are encrypted with your site's security keys, never stored in plain text.
* The passphrase can also be set with `SLICE_BACKUP_ENCRYPTION_PASSPHRASE` in `wp-config.php`.

Important: if the passphrase of an encrypted backup is lost, the backup cannot be opened.

= Your own cloud storage =

* **S3-compatible:** Amazon S3, Cloudflare R2, Google Cloud Storage (HMAC keys), Wasabi, Backblaze B2, DigitalOcean Spaces, MinIO and other S3-compatible servers (an endpoint on plain http or a private network needs a tick box, and cloud metadata addresses are never accepted).
* **SFTP / SSH:** password or private key. The first "Test connection" to a new server only shows its host key fingerprint; click it again to log in, then save. No login is tried before you have seen the fingerprint, and the connection is refused if the key changes.
* **Dropbox:** through a Dropbox app in your own account, limited to its App folder. No app secret is needed.

"Test connection" writes, lists and deletes a test file and shows the provider's own error. Large bundles are uploaded in resumable parts.

= Site-to-site transfer =

* **Push:** on the receiving site, create a transfer key on the Migration tab (valid for 1 hour by default, up to 7 days; it stops working once the other site has started the restore, and it is only accepted for sites on https). On the source site, paste the key under Migration > Send this site to another site.
* **Pull:** on the destination site, open Migration > Fetch another site to this one and paste the source site's key.

Requests are signed with HMAC-SHA256 and a single-use nonce, so old, replayed, changed or unsigned requests are rejected. The one exception is following the progress of a job the other site started, which uses that job's random 40-character token. Keys can be revoked at any time.

= Scheduled backups =

Back up every 12 hours, daily, weekly or monthly, at a time in your site's time zone. Keep the newest backup of each of the last N days, weeks and months, on the server and in the cloud. Manual backups are never removed by this rule.

Get an email after every scheduled backup or only when one fails, or send a JSON summary to a webhook.

= Security =

* Only administrators can use Slice Backup (on Multisite, only Super Admins). Admin requests check the capability and a nonce.
* Bundles get long random names in a folder with a random name. Direct web access is blocked on Apache and IIS. On servers such as Nginx, the System tab tests access and shows the rule to add, or you can keep the backups outside the website with `SLICE_BACKUP_DIR` (see the FAQ).
* The bundle holds only a short summary of wp-config.php with non-secret settings. Security keys, salts and the database user name and password are never copied, and a restore never applies wp-config.php.
* Archives are checked for path traversal (Zip Slip) before extraction.

= WP-CLI =

* `wp slice-backup export` – create a backup (`--preset`, `--encrypt`, `--upload`, `--push=<key>`)
* `wp slice-backup import <file>` – restore a backup
* `wp slice-backup pull <key>` – fetch a backup from another site
* `wp slice-backup fetch-link <url>` – import from a public share link
* `wp slice-backup rollback [status|undo|discard]` – manage the last restore's safety copy
* `wp slice-backup resume` – continue an interrupted job
* `wp slice-backup verify <file>` – check that a backup is intact
* `wp slice-backup url-check <file>` – compare a backup's web addresses with this site
* `wp slice-backup list`, `delete <file>` and `cloud-test`

= REST API =

Available under `/wp-json/slice-backup/v1/`, for automation with WordPress Application Passwords.

== Installation ==

1. In your dashboard, go to Plugins > Add New, search for "Slice Backup", then install and activate it. On Multisite, network-activate it.
2. Open Tools > Slice Backup (on Multisite: Network Admin > Slice Backup).
3. Check the System tab for anything your server needs.
4. Create your first backup on the Back up tab. Cloud storage, encryption and schedules are optional and found under Settings.

To migrate a site: create a full site backup on the old site, install WordPress and Slice Backup on the new server, then upload the bundle on the Restore tab.

== Frequently Asked Questions ==

= Do I need to pay for anything? =

No. Slice Backup is free and includes all of its features. Cloud storage is billed separately by the storage provider under your own account; the settings screen provides links to the relevant provider pricing pages.

= What happens if I lose the encryption passphrase? =

An encrypted backup cannot be opened without its passphrase. Keep your encryption passphrase somewhere safe — Slice Backup cannot recover a lost encryption passphrase. See [About encryption](https://gj437264-hash.github.io/slice-backup-main/docs.html#encryption).

= Do scheduled backups run if nobody visits the site? =

Scheduled backups use WP-Cron, which is normally triggered by site activity. For low-traffic websites, configure a server cron job to call `wp-cron.php`, for example every 5 minutes. The System tab warns when a scheduled backup is late. See [Scheduling and retention](https://gj437264-hash.github.io/slice-backup-main/docs.html#scheduling).

= How do I know my site is protected? =

The System tab starts with a protection summary: the last backup and the last verified one, the next scheduled run, where backups are stored, whether the newest one is encrypted, and recent failures. It reads only what is stored on this site and does not contact your cloud storage when the page opens. See [Verification and the health summary](https://gj437264-hash.github.io/slice-backup-main/docs.html#verification).

= Does a backup list my site's web addresses? =

Yes. A backup with the database also lists the site's public addresses, so a restored site can check which old addresses still exist. Drafts, private and password-protected posts and media files are not listed. The list stays inside the backup file and is encrypted when the backup is.

= Can Slice Backup redirect visitors from an old address after I move a site? =

Yes, under Restore > Redirects after moving a site. A rule names an old domain (and optionally an old folder), and visitors get a permanent (301) redirect to the same page on this site, never to another site. Rules start switched off. The old domain must point at this server; if it stays on the old server, the card shows rules to copy for Apache, Nginx and IIS. See [Address check and redirects](https://gj437264-hash.github.io/slice-backup-main/docs.html#address-check).

= Can I undo a restore? =

Yes, for 7 days, from the Restore tab or with `wp slice-backup rollback undo`. Undo puts back the database, plugins and themes. Media, must-use plugins, translations, WordPress core and server config files are copied straight into place and cannot be undone. See [Rollback and safety copy](https://gj437264-hash.github.io/slice-backup-main/docs.html#rollback).

= Why are some plugins inactive after I moved a site out of a network? =

Plugins that were network-activated are not in the site's own list of active plugins, so they are inactive on the standalone site, usually including Slice Backup. Activate them on the Plugins screen; the restore report and "Undo this restore" are then available again. See [Multisite](https://gj437264-hash.github.io/slice-backup-main/docs.html#multisite).

= Which PHP version do I need? =

PHP 8.2 or newer. Sites on PHP 7.4 to 8.1 stay on version 2.2.0, which does not have the later security fixes, so ask your host for PHP 8.3 or newer.

= What are the Basic and Advanced views? =

Back up and Restore open in a simple Basic view. Encryption, cloud storage, choosing exact parts and editing the site addresses are under "Advanced options". Both views use the same engine, so a Basic backup is just as complete. Options saved under Settings still apply in Basic, which lists them before you start. See [Basic and Advanced views](https://gj437264-hash.github.io/slice-backup-main/docs.html#views).

= What is the "Address check" after a restore? =

It compares the backup's list of web addresses with the restored site and reports which are unchanged, which have a new address, which need a look and which were not found. You can download it as a CSV file. It changes nothing. `wp slice-backup url-check <file>` runs the same comparison for a stored backup.

= Can Slice Backup save a backup before an update? =

Yes, under Settings > Before updates (off by default). Before a plugin, theme or core update, also an automatic one, it saves the database and the plugin or theme folder that is about to be replaced. It never stops an update and does not replace full backups. Folders over 100 MB and databases over 150 MB are left out. See [Recovery points before updates](https://gj437264-hash.github.io/slice-backup-main/docs.html#recovery-points).

= What does "Verified" mean? =

**Verified** means Slice Backup read the backup back after creating it and found it complete: every file matches its stored checksum. **Verified (partial)** means something could not be checked, and **Verification failed** means the backup should not be relied on; it is kept, not deleted. Verification does not test a restore on this server.

= Where are backups stored? =

Temporary backup files are stored in `wp-content/uploads/slice-backup-temp/`, inside a folder with a random name. If cloud storage is configured, copies are also stored in your configured cloud bucket or storage account.

To keep them outside the website, create a folder that no website serves and PHP can write to, and add its full path to `wp-config.php`: `define( 'SLICE_BACKUP_DIR', '/home/me/backups' );`. Existing backups are moved there when the server can do it in one step; otherwise the System tab tells you which files to move. Several sites can use the same folder: each keeps its own subfolder in it. See [Backup file protection](https://gj437264-hash.github.io/slice-backup-main/docs.html#security).

= Will I be logged out after a restore? =

Usually, yes. A database restore replaces the site's users and authentication data, so existing sessions may become invalid. After the restore completes, log in using an account from the restored site; the restore process itself continues in the background. See [Troubleshooting](https://gj437264-hash.github.io/slice-backup-main/docs.html#troubleshooting).

= What happens to my backups when I delete the plugin? =

Settings, scheduled tasks, and temporary files are removed. Backup bundles are retained by default, and cloud backups are never deleted automatically during uninstall. To automatically delete local backup bundles during uninstall, define `SLICE_BACKUP_DELETE_BUNDLES_ON_UNINSTALL` as `true` in `wp-config.php`. See [Uninstalling](https://gj437264-hash.github.io/slice-backup-main/docs.html#uninstall).

= Does the plugin send data anywhere? =

Only to destinations that you explicitly configure or use: your own cloud storage account, your SFTP server, your Dropbox account, a share link you paste in, another WordPress site for which you have created a transfer key, the email address you configure for notifications, or the webhook URL you configure. Slice Backup does not send your backup data to the plugin authors. See "External services" below for details on each one.

= How do I report a security vulnerability? =

Please do not open a public support topic for a security problem. Email gj437264+slice-backup-bugs@gmail.com with the plugin version, the steps to reproduce and the impact you see. We follow coordinated disclosure: we will work on a fix with you and publish details after a fixed version is available. See `SECURITY.md` in the plugin folder for more.

== Screenshots ==

1. Home: backup status, the main actions and a getting-started checklist.
2. Back up: choose what to include and see the estimated size first.
3. Saved backups: download, restore or delete, with verified and encrypted backups marked.
4. Restore: check the backup's details and what it replaces.
5. Confirmation: what is replaced, and what can be undone.
6. After a restore: a detailed report, and the option to undo it.
7. Migration: move with a file, or directly between two sites.
8. Cloud storage: connect your own S3-compatible, SFTP or Dropbox account.
9. Scheduled backups: frequency, rotation and notifications.
10. System: see how the site is protected and whether the server is ready.
11. Multisite: back up the whole network, or turn one site into a standalone site.

== External services ==

Each external service below is contacted only after you configure or explicitly use it, with your own account, credentials, or a link you paste in. Slice Backup does not phone home and sends nothing to its own authors. No external service is contacted on a normal page load, on activation, or by a backup that is kept on the server.

**Cloud storage (S3-compatible).** Used to store and retrieve your backup bundles in a bucket you own. Contacted only when you have configured cloud storage and you run a backup, a restore, "Test Connection", or a retention cleanup, or open the Backups or Restore tab, which lists the backups stored there. What is sent at that time: the bundle's bytes (upload or download), and the request metadata needed to address and sign the call — bucket name, object key, your access key ID, the AWS Signature V4 headers, and the object listing/delete requests retention needs. The host contacted is the endpoint of the provider you selected, shown in the settings screen: `s3.{region}.amazonaws.com`, `{account}.r2.cloudflarestorage.com`, `storage.googleapis.com`, `s3.{region}.wasabisys.com`, `s3.{region}.backblazeb2.com`, `{region}.digitaloceanspaces.com`, or the custom endpoint you enter yourself.

* Amazon S3 — [Terms](https://aws.amazon.com/agreement/), [Privacy](https://aws.amazon.com/privacy/)
* Cloudflare R2 — [Terms](https://www.cloudflare.com/service-specific-terms-application-services/), [Privacy](https://www.cloudflare.com/privacypolicy/)
* Google Cloud Storage (via HMAC keys) — [Terms](https://cloud.google.com/terms), [Privacy](https://policies.google.com/privacy)
* Wasabi — [Terms](https://wasabi.com/legal), [Privacy](https://wasabi.com/legal/privacy-policy)
* Backblaze B2 — [Terms](https://www.backblaze.com/company/terms.html), [Privacy](https://www.backblaze.com/company/privacy.html)
* DigitalOcean Spaces — [Terms](https://www.digitalocean.com/legal/terms-of-service-agreement), [Privacy](https://www.digitalocean.com/legal/privacy-policy)
* MinIO, or another custom S3-compatible endpoint you point the plugin at — this is infrastructure you (or your own host) operate or choose; review that provider's own terms and privacy policy. MinIO project: [min.io](https://min.io/)

**Dropbox** (storage destination, and importing a shared link). Contacted only when you connect a Dropbox account as a destination, run a backup, restore or "Test Connection" against it, open the Backups or Restore tab (which lists the backups stored there), or paste a Dropbox share link to import. Hosts contacted: `www.dropbox.com` (the OAuth 2 PKCE authorisation page you open yourself, and the file behind a share link), `api.dropboxapi.com` and `content.dropboxapi.com`. What is sent: the bundle's bytes, the file name and folder path inside the app folder, and an OAuth 2 access token for the Dropbox app you created in your own account. Storage operations are confined to that app's App folder. [Dropbox Terms](https://www.dropbox.com/terms), [Dropbox Privacy Policy](https://www.dropbox.com/privacy).

**Google Drive and OneDrive/SharePoint** (importing a shared link). Used only by the "Import from a link" feature. Contacted only when you paste a public "share" link and start the import: Slice Backup sends an HTTP GET request (with a Range header, and no credentials) to the provider's file-content URL for that specific link, and receives the bundle's bytes. Hosts contacted: `drive.google.com`, `docs.google.com` and `drive.usercontent.google.com` for a Google Drive link; `1drv.ms`, `onedrive.live.com`, `api.onedrive.com` and your `*.sharepoint.com` host for a OneDrive or SharePoint link. Nothing else in your Google or Microsoft account is signed in to, browsed or accessed. "Import from a link" also accepts any other public web address that serves a bundle (and follows the redirects that address sends, up to five, always through WordPress's safe-request rules that refuse private and local addresses); those hosts are whichever server you paste a link for, for example `dl.dropboxusercontent.com` after a Dropbox link.

* Google Drive — [Terms](https://policies.google.com/terms), [Privacy Policy](https://policies.google.com/privacy)
* OneDrive / SharePoint — [Microsoft Services Agreement](https://www.microsoft.com/en-us/servicesagreement), [Microsoft Privacy Statement](https://www.microsoft.com/en-us/privacy/privacystatement)

**SFTP.** Contacted only when you configure an SFTP destination and run a backup, restore or "Test Connection", or open the Backups or Restore tab, which lists the backups stored there. Slice Backup connects to the host and port you enter and sends the user name and the password or private key you provide, then transfers the bundle's bytes. This is typically your own server or one operated by your own host; review its operator's terms and privacy policy.

**Site-to-site transfer.** Contacted only when you create or enter a valid transfer key. Slice Backup then sends (or receives) the backup bundle directly between the two WordPress sites you control, over the REST API of the other site, with each request, and each answer, signed using HMAC-SHA256. The host contacted is the address of the other site, which you supply; it must be a public https address (a private-network or http address is refused unless a developer allows it with the `slice_backup_peer_allow_insecure` filter).

**Webhooks.** Contacted only when you configure a webhook URL. After each scheduled backup, Slice Backup sends a JSON summary to that URL via an HTTP POST: whether the backup succeeded or failed, your site's URL, the time, the bundle's file name and size, whether it was encrypted and uploaded to cloud storage, the result of its verification, the job's identifier, and any error or warning text. No backup content, download link or other site data is sent. Since the URL is one you supply, review that destination's own terms and privacy policy.

**Email notifications.** Sent through WordPress's own `wp_mail()` to the address you configure, so they go out through your site's existing mail setup, not through any service of ours.

== Third-party libraries ==

Slice Backup bundles two libraries, both under the MIT license, which is GPL-compatible. Their unmodified source is included in the plugin, and each folder keeps the library's own license file.

* phpseclib 3.0.60 (`vendor/phpseclib`, [source](https://github.com/phpseclib/phpseclib), MIT) — the SSH and SFTP implementation used by the SFTP destination. If another plugin has already loaded phpseclib 3, Slice Backup uses that copy instead of its own.
* paragonie/constant_time_encoding 2.8.2 (`vendor/constant_time_encoding`, [source](https://github.com/paragonie/constant_time_encoding), MIT) — required by phpseclib.

Nothing else is bundled: everything WordPress already ships is used from WordPress.

== Hooks & Filters ==

Filters: `slice_backup_required_capability`, `slice_backup_chunk_size`, `slice_backup_export_exclude_paths`, `slice_backup_peer_sslverify` (default true).

Actions: `slice_backup_before_export`, `slice_backup_after_export`, `slice_backup_before_restore`, `slice_backup_after_restore`.

== Changelog ==

= 2.4.1 =
Data-safety release.

* Fixed: sites sharing one `SLICE_BACKUP_DIR` folder could run each other's restores. Each site now keeps its own folder there.
* Fixed: lost or repeated rows, or an endless backup, for large tables with a binary primary key. Make a new backup if you have such tables.
* Fixed: restoring a different WordPress core version from the browser could stop the site; it is now refused before anything changes.
* Fixed: a hidden file such as `.DS_Store` in plugins or themes removed "Undo this restore".
* Fixed: a site whose address is set in `wp-config.php` could get the wrong address after a migration. Works with existing backups too.
* Fixed: plugin tables in which the old address could not be changed are now named in the restore report.
* Fixed: updating more than ten plugins in one run deleted the recovery point with the database.
* Fixed: a `wp-config.php` written with capital letters was backed up with its passwords and keys.
* Fixed: the Home tab counting another site's or a files-only backup, and clean-up deleting the only full backup.
* Fixed: unreadable files are now reported; another site's tables in the same database are left alone; failed file copies and oversized database values stop a restore before the switch-over; an interrupted Undo can be run again.
* Changed: with `DISALLOW_FILE_MODS`, or without the right to install plugins, code parts can be restored only with WP-CLI.
* Faster backups and restores of large sites; a database-only restore no longer unpacks the media.
* Faster uploads of large backups from the browser.
* The page scrolls to the progress when a backup or restore starts.
* Fixed many smaller problems in restores, address changes, cloud storage and redirects; see `changelog.txt`.
* Changed: redirects for moved pages are created switched off.

= 2.4.0 =
Security and data-safety release. Includes 2.3.0, which was not released separately. PHP 8.2 or newer is now required.

New:

* Home tab with backup status, step-by-step guides and a getting-started checklist.
* Migration tab with export, import and site-to-site transfer in one place.
* More detailed restore report, and confirmations that name the site, the backup and the parts replaced.
* Scheduled backups show the next and last run in the site's time zone and your own.
* `SLICE_BACKUP_DIR` in `wp-config.php` keeps backups in a folder outside the website.
* Help tab, and a better layout on phones.

Data safety:

* Every file is compared with its stored size and checksum while a backup is unpacked. A damaged backup stops the restore before the live site is changed.
* Fixed: rows or values lost from tables with unusual keys or column types, from very large binary rows, and special characters on sites with a database connection that is not UTF-8. Make a new backup if this applies to your site.
* Fixed: no recovery point was made before a WordPress core update.
* Fixed: a database restore stopped scheduled backups until the schedule was saved again.
* Fixed: automatic clean-up could delete backups it should keep.
* Fixed: "Undo this restore" failed when a table had been removed since, and could delete folders when started twice.
* Foreign keys and CHECK constraints are restored. Backups leave out the safety copy of an earlier restore.

Security:

* Stricter checks on database statements, translation files, media folders and server config files in a backup. A crafted backup can no longer run code or replace this plugin's settings through them.
* The saved webhook address is no longer sent to the Settings page.
* SFTP: a new server only shows its fingerprint first; nothing is sent before you have seen it.
* S3-compatible storage on plain http or a private network needs a tick box.
* An encrypted backup made here can no longer be swapped for a plain file of the same name.
* phpseclib updated to 3.0.60.

Other fixes:

* Site-to-site transfer to a site with plain permalinks works. Update the receiving site.
* Interrupted SFTP and Dropbox uploads are finished or repeated correctly.
* "Test these redirects" no longer reports a correct redirect as wrong when the address has non-Latin letters.

The full list, and all older versions, are in `changelog.txt`, included with the plugin, and on the changelog page linked above.

== Upgrade Notice ==

= 2.4.1 =
Data-safety fixes for backups, restores and shared backup folders, and faster large sites. If several sites use one SLICE_BACKUP_DIR, check the backups each one lists after updating.

= 2.4.0 =
Security fixes for restoring backups. Requires PHP 8.2 or newer. The webhook address is now hidden in Settings, a new SFTP server needs a first test before login, and a plain-http or private S3 endpoint needs a tick box. New Home tab.
