=== Slice Backup – Backup, Restore & Migration ===
Contributors: gj437264
Tags: backup, migration, restore, cloud backup, encryption
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 2.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up, restore and migrate WordPress in small resumable steps: encrypted, scheduled, and sent to your own cloud storage or server.

== Description ==

**Slice Backup** packs your WordPress site into a single backup file (a "bundle") that you can keep on the server, download, send to your own cloud storage, or restore on another server.

Every feature is included for free. There are no paid add-ons, license keys or Slice Backup account, and you use your own storage.

= Features =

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

Links to the old address are replaced across the database, including `http://`, `https://` and scheme-less (`//`) forms, JSON-escaped ones and addresses inside other addresses, while serialized data stays valid. `unserialize()` is never called. Different database table prefixes are converted automatically.

On Multisite, you can restore the entire network, or turn one site into a standalone WordPress installation.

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

An encrypted backup cannot be opened without its passphrase. Keep your encryption passphrase somewhere safe — Slice Backup cannot recover a lost encryption passphrase.

= Do scheduled backups run if nobody visits the site? =

Scheduled backups use WP-Cron, which is normally triggered by site activity. For low-traffic websites, configure a server cron job to call `wp-cron.php`, for example every 5 minutes. The System tab warns when a scheduled backup is late.

= How do I know my site is protected? =

The System tab starts with a protection summary: when the last backup succeeded and when one was last verified, when the next scheduled run is due, where the backups are stored, whether the newest backup is encrypted, the retention rules and any recent failures. It reads only what is stored on this site, so it never contacts your cloud storage when the page opens. It shows "at risk" when there is no recent verified backup, the schedule is late, or the latest attempt failed, and "needs attention" for things like having no cloud copy.

= Does a backup list my site's web addresses? =

Yes. Every backup that includes the database also carries a list of the site's public addresses (home page, published posts and pages of public post types, and archives of public categories and tags that have content). Drafts, private and password-protected posts and media files are not listed. The list lets a site you restore the backup onto check which old addresses still exist, and it stays inside the backup file, which is encrypted when you encrypt the backup. The list stops at 250,000 addresses on very large sites.

= Can Slice Backup redirect visitors from an old address after I move a site? =

Yes, in limited cases, under Restore > Redirects after moving a site. A rule names an old domain (and optionally an old folder); visitors to it get a permanent (301) redirect to the same page on this site. The destination is always this site's own address: a rule never stores or accepts a destination. Rules start switched off so you can check them first. An old domain is redirected only if it is also pointed at this server, and an old folder only where this site has no page. Pages whose address changed (from the Address check) can be redirected the same way, only where this site would otherwise show "not found". Redirects never apply to the admin area, login, cron, AJAX, REST or XML-RPC, or to anything except GET and HEAD requests, and you can switch the feature off for everything by adding `define( 'SLICE_BACKUP_DISABLE_REDIRECTS', true );` to wp-config.php. The most reliable setup is to add the old domain as an alias (parked) domain of this site in your hosting control panel and point its DNS records (A, AAAA or CNAME) to the same place as the new domain, with an HTTPS certificate for it; the card explains these steps. If you are discontinuing the old domain, none of that is needed. If the old domain has to stay on the old server, the card shows copy-and-paste redirect rules for Apache, Nginx and IIS to use there: this plugin never edits server files and cannot redirect traffic that does not reach this site. "Test these redirects" sends a few requests to this site only (the old domain is sent as a Host header) and reports where each goes; it cannot check DNS. A CSV with the old and new addresses can be downloaded for a spreadsheet.

= What are the Basic and Advanced views? =

The Back up and Restore tabs open in a simple Basic view: three backup types (everything, content and settings only, files only), upload or saved-backup restore, and a clear progress indicator. Encryption, cloud storage, sending to another site, choosing exactly which parts to include, restoring from cloud storage, a link or another site, and editing the site addresses are under "Advanced options" on each tab. Both views use the same backup and restore engine and send the same settings, so a backup made in Basic is as complete and restorable as one made in Advanced. Options saved under Settings (such as encrypting by default or copying to cloud storage) still apply in Basic, and Basic lists them before you start.

= What is the "Address check" after a restore? =

When a restored backup carries its list of web addresses, Slice Backup compares that list with the restored site and reports, on the Restore tab, which addresses are unchanged, which now have a different address (the same content, found by its ID), which may match something else (an item with the same type and slug but a different ID, shown for you to review) and which were not found. It also notes if the site's protocol, domain, www prefix or folder changed. The report can be downloaded as a CSV file. It only reports: it changes nothing and creates no redirects. Backups made before the list existed show no address check. `wp slice-backup url-check <file>` runs the same comparison for a stored backup.

= Can Slice Backup save a backup before an update? =

Yes, under Settings > Before updates (off by default). When WordPress is about to update a plugin, a theme or core, including automatic updates, Slice Backup first saves a small recovery point: the database plus only the plugin or theme folder that is about to be replaced (core updates save the database only). To roll one item back, restore that recovery point from the Restore tab and select the database and the plugin or theme. A recovery point is made inside the update request, so it is skipped for a folder over 100 MB, the database is left out above 150 MB (the files are still saved), and it takes at most about 25 seconds for all updates you start together (up to two minutes each for automatic updates and WP-CLI). It never stops an update, and it does not replace full or scheduled backups. The newest recovery points are kept (10 by default); other backups are never deleted by this.

= What does "Verified" mean? =

After a backup is created, Slice Backup reads it back and checks that the archive is complete: its structure, every file against its stored checksum, the end of the database file, the encrypted data (decrypted in memory only), and the size of the copy in cloud storage. A backup is marked **Verified**, **Verified (partial)** when something could not be checked or read (for example very large files, a cloud copy that could not be confirmed, or a database table with rows that could not be read), or **Verification failed**. A failed backup is kept, not deleted, and the newest verified backup is never removed by rotation. Verification shows that the file is intact; it does not test a restore on this server. You can turn it off under Settings > General.

= Where are backups stored? =

Temporary backup files are stored in `wp-content/uploads/slice-backup-temp/`, inside a folder with a random name. If cloud storage is configured, copies are also stored in your configured cloud bucket or storage account.

To keep them outside the website, create a folder that no website serves and PHP can write to, and add its full path to `wp-config.php`: `define( 'SLICE_BACKUP_DIR', '/home/me/backups' );`. Existing backups are moved there when the server can do it in one step; otherwise the System tab tells you which files to move.

= Will I be logged out after a restore? =

Usually, yes. A database restore replaces the site's users and authentication data, so existing sessions may become invalid. After the restore completes, log in using an account from the restored site; the restore process itself continues in the background.

= What happens to my backups when I delete the plugin? =

Settings, scheduled tasks, and temporary files are removed. Backup bundles are retained by default, and cloud backups are never deleted automatically during uninstall. To automatically delete local backup bundles during uninstall, define `SLICE_BACKUP_DELETE_BUNDLES_ON_UNINSTALL` as `true` in `wp-config.php`.

= Does the plugin send data anywhere? =

Only to destinations that you explicitly configure or use: your own cloud storage account, your SFTP server, your Dropbox account, a share link you paste in, another WordPress site for which you have created a transfer key, the email address you configure for notifications, or the webhook URL you configure. Slice Backup does not send your backup data to the plugin authors. See "External services" below for details on each one.

= How do I report a security vulnerability? =

Please do not open a public support topic for a security problem. Email gj437264+slice-backup-bugs@gmail.com with the plugin version, the steps to reproduce and the impact you see. We follow coordinated disclosure: we will work on a fix with you and publish details after a fixed version is available. See `SECURITY.md` in the plugin folder for more.

== Screenshots ==

1. Back up: choose what to include and follow the progress. The job runs in the background.
2. Saved backups: download, restore or delete, with encrypted backups marked.
3. Restore: choose a backup, check its details and set the new address.
4. After a restore: a report of what was restored, and the option to undo it.
5. Cloud storage: connect your own S3-compatible, SFTP or Dropbox account.
6. Scheduled backups: frequency, rotation and notifications.
7. System check: see whether the server is ready.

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

**Dropbox** (storage destination, and importing a shared link). Contacted only when you connect a Dropbox account as a destination, run a backup, restore or "Test Connection" against it, or paste a Dropbox share link to import. Hosts contacted: `www.dropbox.com` (the OAuth 2 PKCE authorisation page you open yourself), `api.dropboxapi.com` and `content.dropboxapi.com`. What is sent: the bundle's bytes, the file name and folder path inside the app folder, and an OAuth 2 access token for the Dropbox app you created in your own account. Storage operations are confined to that app's App folder. [Dropbox Terms](https://www.dropbox.com/terms), [Dropbox Privacy Policy](https://www.dropbox.com/privacy).

**Google Drive and OneDrive/SharePoint** (importing a shared link). Used only by the "Import from a link" feature. Contacted only when you paste a public "share" link and start the import: Slice Backup sends an HTTP GET request (with a Range header, and no credentials) to the provider's file-content URL for that specific link, and receives the bundle's bytes. Hosts contacted: `drive.google.com`, `docs.google.com` and `drive.usercontent.google.com` for a Google Drive link; `1drv.ms`, `onedrive.live.com`, `api.onedrive.com` and your `*.sharepoint.com` host for a OneDrive or SharePoint link. Nothing else in your Google or Microsoft account is signed in to, browsed or accessed. "Import from a link" also accepts any other public web address that serves a bundle (and follows the redirects that address sends, up to five, always through WordPress's safe-request rules that refuse private and local addresses); those hosts are whichever server you paste a link for, for example `dl.dropboxusercontent.com` after a Dropbox link.

* Google Drive — [Terms](https://policies.google.com/terms), [Privacy Policy](https://policies.google.com/privacy)
* OneDrive / SharePoint — [Microsoft Services Agreement](https://www.microsoft.com/en-us/servicesagreement), [Microsoft Privacy Statement](https://www.microsoft.com/en-us/privacy/privacystatement)

**SFTP.** Contacted only when you configure an SFTP destination and run a backup, restore or "Test Connection". Slice Backup connects to the host and port you enter and sends the user name and the password or private key you provide, then transfers the bundle's bytes. This is typically your own server or one operated by your own host; review its operator's terms and privacy policy.

**Site-to-site transfer.** Contacted only when you create or enter a valid transfer key. Slice Backup then sends (or receives) the backup bundle directly between the two WordPress sites you control, over the REST API of the other site, with each request, and each answer, signed using HMAC-SHA256. The host contacted is the address of the other site, which you supply; it must be a public https address (a private-network or http address is refused unless a developer allows it with the `slice_backup_peer_allow_insecure` filter).

**Webhooks.** Contacted only when you configure a webhook URL. After each scheduled backup, Slice Backup sends a JSON summary to that URL via an HTTP POST: whether the backup succeeded or failed, your site's URL, the time, the bundle's file name and size, whether it was encrypted and uploaded to cloud storage, the job's identifier, and any error or warning text. No backup content, download link or other site data is sent. Since the URL is one you supply, review that destination's own terms and privacy policy.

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

= 2.4.0 =
Security release: storage endpoints, SFTP, the webhook and encrypted backups.
* Fixed: a damaged backup file could be restored over the site and reported as successful. Every file is now compared with the size and checksum stored in the backup while it is unpacked. A damaged file stops the restore before anything on the live site is changed, unless you tick "Restore even if the backup looks damaged" (WP-CLI: `--allow-damaged`); the damaged files are then named in the report.
* Fixed: backups could leave out rows, or change values, in tables with an unusual primary key (ENUM, SET, FLOAT, very large unsigned numbers, or a key column named "b") and in BIT, FLOAT, invisible and generated columns. WordPress's own tables were not affected. Make a new backup if a plugin on your site uses such tables.
* Fixed: rows of several megabytes that hold binary data could be left out of a restore.
* Fixed: sites with a database connection in latin1, or another character set than UTF-8, lost accented and other special characters in backups and restores. Backups that earlier versions made on such a site cannot be repaired: make a new one.
* A backup now counts the rows of each table (up to 500,000 rows). If some could not be read, the backup is marked "Verified (partial)" and the tables are named. WP-CLI now also prints the warnings of a backup or restore.
* Fixed: with recovery points before updates turned on, none was made before a WordPress core update.
* Fixed: restoring over a site with plugin tables that use foreign keys could leave a table out and stop the plugin from saving new data. Foreign keys and CHECK constraints are now restored, and tables the backup does not hold keep pointing at the live tables.
* Fixed: "Undo this restore" failed completely when one table had been removed since (for example by deleting a plugin), and was not offered at all when a table name contained a character such as a hyphen.
* Fixed: a crafted backup could replace this site's own Slice Backup settings by writing their name with an invisible or accented character.
* Fixed: automatic clean-up could delete backups it should keep: manual backups and recovery points of a site with "-auto-" in its address, scheduled backups uploaded from another site, backups of another site in the same cloud folder, and the last good cloud copy after a failed backup. New backups carry a short mark of the site that made them. Scheduled backups that earlier versions stored in the cloud are only cleaned up when they are in this site's backup history; delete older ones by hand.
* Fixed: an SFTP or Dropbox upload that was interrupted at its very end could be reported as finished although the file was damaged or missing.
* Fixed: for SFTP, "Test connection" used a folder starting with "/" as a full path, but backups left the "/" out. Both now use the folder as you type it. If you typed a full path before, your backups are in a folder of that name inside the login folder: check the folder under Settings and save it again.
* The Home tab no longer says a copy is in cloud storage when backups are not uploaded, and it warns when the web server would hand out backups to anyone who has their address.
* New: set `SLICE_BACKUP_DIR` in `wp-config.php` to keep backups in a folder outside the website.
* Fixed: a restore that was cut off right after the database was switched over, and then ended, could leave the old plugins next to the new database without a way to undo it.
* Address changes also cover addresses without a scheme (`//old.com`) and addresses written inside other addresses (`https%3A%2F%2Fold.com`). A new address that contains the old one (old.com to old.com/blog) is no longer applied twice in very large texts.
* Restore, checks: a function name in backticks in a table definition, and an `.htaccess` line split with a backslash, no longer get past the checks. A plain file that replaced an encrypted backup in cloud storage is now also noticed when its name is not one of this site's.
* Cloud storage: more spellings of internal addresses are recognised for a custom S3 endpoint; bundles over 78 GB can be uploaded to S3-compatible storage; a listing that is too long gives an error instead of a part of the list; downloads are checked for size, free space and a readable archive.
* Uploading a bundle: a piece that is sent twice at the same time is stored once. A disk that fills up during encrypting, decrypting or uploading is noticed at once.
* Scheduled backups stay at the chosen time of day when summer time begins or ends, and after a late run.
* Recovery points before updates share one time limit when several plugins are updated together, so the site does not stay in maintenance mode for minutes.
* The plugin can be deactivated when the backup folder cannot be opened, and a restore that is running is then ended safely. Deleting the plugin also removes the tables of a restore that never finished.
* Redirects: a rule that would loop after the site's address changed is skipped, addresses with non-Latin letters are matched, and an old folder with %-codes is kept as typed.
* Home tab: backups uploaded from another site, or without the database, no longer count as this site's last backup. Old cloud backups that could not be deleted are reported. The compatibility report says when a plugin was too large to check completely.
* Page views of visitors no longer make the plugin write to or check the backup folder's protection files.
* Fixed: starting "Undo this restore" again while it was still running could delete the original plugin or theme folders. Undo, deleting the safety copy and starting a job can no longer overlap.
* Fixed: site-to-site transfer to a site with plain permalinks was refused as an invalid signature. Update the receiving site.
* Fixed: a crafted translation file (.l10n.php) in a backup could carry PHP that ran, even when only Translations were restored. A translation file is now copied only when it is plain data. Plural translation files that WordPress writes, which were wrongly left out before, are restored.
* Fixed: a crafted database file in a backup could read data from the live tables past the restore's checks. INSERT and UPDATE statements are now accepted only in the exact shape Slice Backup writes, and table definitions may not read other tables, hide parts in comments or use a storage engine that reaches outside the table.
* Fixed: changing the site address could break serialized data stored inside JSON.
* Fixed: restoring a database stopped scheduled backups until the schedule was saved again.
* Updated the bundled phpseclib (used for SFTP) from 3.0.58 to 3.0.60, which fixes published security advisories.
* Fixed: a backup made after a restore no longer includes the safety copy of the replaced plugins and themes, which could double or triple its size. Restoring an older backup that contains such copies now leaves them out.
* The restore report now shows each part's result, the address change, what to check next and the step-by-step log, and the downloaded report starts with a plain-language summary. A finished restore is no longer logged as "running".
* Advanced options on Back up and Restore start closed every time.
* Plugin Check findings cleared.
* New Home tab, shown first: backup status, the next scheduled run, storage used and the three main actions (Migrate / Export, Import / Restore, Back up now).
* Step-by-step guides for moving to a new host, copying to staging, scheduling backups, restoring and, on multisite, extracting a subsite, with server checks first and what to do next.
* Confirmations before a restore or an overwrite of another site now name the site, the backup and the parts replaced, and say what can be undone. Removing redirects asks first.
* Failures and warnings from a job stay on screen with what to do next. The backup form shows the free space on this server.
* Getting-started checklist that you can dismiss, a Help tab with best practices, and fuller empty states.
* Phones: tables become cards, controls are easier to tap, and the tab bar wraps instead of scrolling.
* The webhook address is no longer sent to the Settings page. It is a secret (Slack and Discord keep the key in the address), so the page now only shows that one is saved and which host it is on. Leave the field empty to keep it, type a new address to replace it, or tick "Remove the saved webhook address".
* SFTP: the first "Test connection" to a new server only fetches and shows its fingerprint; nothing is sent to it. Check the fingerprint with your host, click "Test connection" again to log in, then save. A fingerprint shown for one server is forgotten when you change the host or port.
* S3-compatible storage with your own endpoint: plain http, an address on this server or a private network, and local-looking names now need you to tick "My storage server is on my own network, or uses plain http". An existing destination that already works that way is ticked for you when you update. Cloud metadata and link-local addresses (169.254.x.x, fe80::), "this host", and addresses with a user name or password in them are never accepted. The bucket name is checked, and the test says so when the endpoint uses plain http.
* An encrypted backup that this site made can no longer be swapped for a plain file of the same name: the plugin remembers which of its own bundles were encrypted, and refuses to restore (or to download from your cloud account) a plain file under such a name, saying why. A backup uploaded or fetched from elsewhere is not affected.
* New Migration tab, before Settings, with export, import and site-to-site transfer in one place. Sending and fetching a site and the transfer key moved there from Back up, Restore and Settings; they work as before.
* Scheduled backups show the next and last run in both the site's time zone and your own. Before, the next run changed to your browser's time after saving, without saying so.
* PHP 8.2 or newer is now required.
* S3-compatible storage: listing stored backups stops with a clear message after 30 seconds, and waits before a retry no longer run past the time limit of a step.
* Added a security contact (SECURITY.md and a FAQ entry) and removed unused extraction code.

= 2.3.0 =
Security release: restoring a bundle you did not make yourself is safer.
* Restore, storage folder: a bundle's `uploads` folder can no longer bring its own copy of this plugin's storage folder (`wp-content/uploads/slice-backup-temp`). Before, such a copy could be taken for the real storage folder and its job file run by the plugin. The storage folder now carries a marker only this site can write, and a job file must name the job whose folder it is in. A site with a single existing storage folder is adopted automatically; if several unmarked folders are found, the plugin says so instead of guessing.
* Restore, files: a "Silence is golden" `index.php` is now recognised with PHP's own tokenizer, so a stub that hides a second PHP block after `?>` is left out. A `.htaccess` copied into a media folder must consist only of protecting lines (deny, require, options with a minus, IfModule/Files wrappers); a `web.config` must be the one this plugin writes. A translation file ending `.l10n.php` is copied only if it is plain data (`return array(...)` of text and numbers), not code. For the root folder ("Server config files"), a `.htaccess` or `web.config` that hands files to a script handler or another content type, changes PHP settings or proxies to another address is not applied.
* Restore, database: the values of every `INSERT` and `UPDATE` are checked as well, not only the statement's start: a sub-query that reads another table, or SLEEP, BENCHMARK, LOAD_FILE and similar, makes the statement be skipped and reported (ordinary text that happens to contain the word SELECT is fine, even in a very large row). `SET SQL_MODE` accepts only the two values the dump writes, and a `CREATE TABLE` with a MERGE, FEDERATED or CONNECT engine, a data folder or `LIKE` is skipped.
* Restore: the details file `bundle.json` is limited to 256 KB when it is read (backup list, verification and restore); a restore of a bundle with a larger one stops before it touches the site.
* Recovery points before updates are no longer made unencrypted when backups are meant to be encrypted but the passphrase cannot be read; the update goes on and the Recovery point note says why none was made.
* A settings request that leaves out the chunk size, rotation count or step time (REST API) keeps the saved values instead of resetting them. A job state that cannot be encoded no longer replaces the saved one with an empty file. The plugin's own temporary options are no longer put in bundles. Restore logs no longer contain row data or the value of a duplicate key. The safety copy for "Undo this restore" accepts plugin and theme folders with spaces or non-ASCII letters in their names.

= 2.2.0 =
Restores on hosts that manage WordPress for you.
* Before a restore starts, Slice Backup checks which folders it is allowed to write: the media library, plugins, themes, must-use plugins, translations, the WordPress folder (server config files) and WordPress core. A part whose folder the host does not let the site change is left out of the restore up front, with the reason, instead of failing file by file halfway through. The rest of the restore carries on. If nothing is left to restore, it does not start and says why. The check only reads: it creates and changes nothing, and it can only take parts out of a restore, never add one.
* The Restore screen shows the same result: a part the host locks is greyed out with the reason (for example "Your host does not let this site change wp-content/themes."). The server applies the check as well, so a request that still asks for the part (WP-CLI, REST, another site) has it left out and noted in the report.
* The restore report names each server config file or must-use plugin file that could not be written, with what to do about it. A part that was left out is listed under "Not restored" with the steps to upload it by hand from the backup.
* Restore log lines can no longer be split into several lines by a name that came from a bundle.
* A folder the host does not let this site list no longer produces a PHP warning when a restore tidies up its helper folders.
* A damaged backup can no longer break the site. If a backup failed its verification check, no longer matches its checksum, or its database cannot be imported completely (a table WordPress needs could not be built or filled, or the database file is cut off), the restore now stops before anything on the live site is changed and says why. Before, it carried on and swapped the half-imported database in, which could leave the site unable to start. To restore such a backup anyway, tick "Restore even if the backup looks damaged" under Advanced options (WP-CLI: `--allow-damaged`); a restore started by another site never does.
* S3-compatible storage (Amazon S3, R2, B2, Wasabi, MinIO and others): fixed a bug that stopped uploads and downloads on current WordPress versions. The storage's ETag and file size were read wrongly, so an upload could not confirm a part and a download of a bundle saw a size of 0. A download from S3-compatible storage or Dropbox now also stops, with a clear message, if the storage returns something other than the part that was asked for.
* Rotation of old scheduled backups in cloud storage only touches bundles this site created (a folder shared with another site is never cleaned by this site), and a date written into a file name can no longer outrank the storage's own modified time.
* Background progress requests no longer send the job's secret token. They carry a short-lived signature made from it, so a wrong or spoofed address can never learn the token. The job's state file is now readable by the server's user only.

= 2.1.0 =
Follow-up security release.
* Site-to-site transfer: the receiving site now signs every answer (HMAC-SHA256 over the body, the HTTP status, the route and the request's own nonce), and the sending site checks it before using a bundle chunk, a size, a file name or a job state. A wrong signature is always refused; a missing one is accepted only from an older Slice Backup over https. Over plain http (allowed only with the `slice_backup_peer_allow_insecure` filter) both sites need 2.1.
* Backups and restores no longer move Slice Backup's own options: this site's settings (with the sealed cloud secrets), transfer key, redirect rules and job state are left out of a bundle, and a restore keeps this site's own copy instead of the bundle's (also for bundles made by earlier versions). A bundle from another site can no longer change your cloud destination, schedule, webhook or transfer key.
* Database backup: a table without a primary key is now read in a fixed order (by every column), and a table with a composite primary key in key order, so rows can no longer be read twice or skipped when the table is dumped over several requests.
* "Undo this restore": the safety-copy record is checked before an undo or a discard uses it; it may only name folders directly inside the plugins or themes folder (and their hidden "old" copy) and tables of this site or this plugin's own safety-copy tables.
* SFTP: no password or key is sent to a server until its host key has been confirmed. Click "Test connection", check the fingerprint and save the settings. Backups and restores no longer trust a new server on their own (an existing destination that never saved a fingerprint must be tested once and saved again).
* "Import from a link": the confirmation form of a Google Drive page is followed only when it goes to a Google host over https.

= 2.0.0 =
Security release. It includes everything in 1.2.0 (Basic and Advanced views, verification and a health summary, recovery points before updates, the address check and optional redirects) and fixes the findings of a full security audit.
* Restore, database: every statement of a bundle's database file is now checked as a whole before it runs. A statement that lists more than one table (`DROP TABLE a, b`), joins a second table (`UPDATE a JOIN b`), selects from a table, or sets anything other than the dump's own session settings is skipped and reported, so a bundle can no longer drop or change a table outside its own staging copy. Only the first words of a skipped statement are logged.
* Restore, files: restoring media or translations no longer copies PHP files, `.user.ini` or `php.ini` from a bundle's `uploads` or `languages` folder (WordPress's own `*.l10n.php` translation files and empty "Silence is golden" `index.php` files are kept). A `.htaccess` or `web.config` is copied when it only protects a folder, and left out when it hands files to a script handler or changes PHP settings. Each file left out is listed in the restore report. Plugins, themes and core are still restored only when you choose them.
* Disk and size limits: a bundle is refused before anything is written when the sizes it declares do not fit in the free disk space (with a 64 MB margin) or when it holds more than 2 million entries, and the restore stops if an entry turns out larger than the archive says. Uploads, "Import from a link" and site-to-site pulls check the size they announce against the free space and stop at the announced size. Optional hard limits: the `slice_backup_max_unpacked_bytes` and `slice_backup_max_bundle_bytes` filters.
* Site-to-site transfer: a transfer key now defaults to 1 hour and stops working as soon as the other site has started the restore (progress is followed with the job's own token). Keys for sites without https are refused, so are addresses that point at this server, a private network or an unusual port, and the other site is contacted with WordPress's "safe" HTTP rules. A transfer between two local or intranet sites needs `add_filter( 'slice_backup_peer_allow_insecure', '__return_true' );`. Creating a key on a site without https now shows a warning. A site can no longer send more data than the bundle holds.
* REST API: `/settings` no longer returns the encrypted secret values; it returns the same data as the admin screen.
* Cloud storage: a saved password, key or secret is no longer sent to a different SFTP server, endpoint or provider: if you change the destination, enter the secret again. The connection test follows the same rule.
* A backup no longer follows a symbolic link to a single file (a link to `wp-config.php`, for example, could pull it into a bundle). An encrypted bundle whose header asks for an absurd key-derivation count is refused. On servers that ignore letter case, a bundle folder named like this plugin ("Slice-Backup") is no longer copied over the running plugin.
* readme: documented the transfer-key rules, the limits and filters, and the outbound requests ("Import from a link" accepts any public address; an S3-compatible endpoint may be your own server).

= 1.2.0 =
* New Basic and Advanced views on the Back up and Restore tabs. Basic offers three backup types and a simple restore; encryption, cloud storage, site-to-site transfer, choosing exact parts and more are under "Advanced options". Both views run the same engine with the same settings.
* Every backup is now verified after it is created, and a health summary at the top of the screen shows the last backup, the last verified backup, the next scheduled run and whether the host's storage is safe. Retention can keep the newest verified backups.
* Optional recovery points before plugin, theme and core updates (Settings > Before updates, off by default), including bulk and automatic updates.
* Each backup carries a list of the site's public addresses. After a restore, an "Address check" reports which addresses are unchanged, moved or missing, with CSV downloads.
* Optional redirects after moving a site (off until you turn them on): old-domain and old-folder rules and a moved-address map, always to this site's own address; alias-domain guidance, a tester and copy-and-paste rules for the old server.
* Interface: clearer wording, a Getting started panel, better keyboard and screen-reader support, and a contextual Help tab.

= 1.1.4 =
* A WordPress core restore now writes only the `wp-admin` and `wp-includes` folders and WordPress's own PHP files in the site root. A wp-config.php, or anything else, in a bundle's core folder is never written, and a wp-config.php among the server config files is recognised whatever its letter case.
* A restore that another site requests never restores WordPress core or server config files, whatever the request asks for.
* The site-to-site job-progress route checks the job's token in its REST permission callback.
* Every field of an admin request is sanitized where it is read. Passwords, passphrases and keys are kept byte for byte and only stored encrypted.
* Webhook notifications send only a summary (status, file name and size, errors and warnings), with no download link.
* readme: corrected what is said about the must-use plugins folder, site-to-site authentication and the webhook data.

Older versions are listed in changelog.txt, included with the plugin.

== Upgrade Notice ==

= 2.4.0 =
Security fixes for restoring backups. Requires PHP 8.2 or newer. The webhook address is now hidden in Settings, a new SFTP server needs a first test before login, and a plain-http or private S3 endpoint needs a tick box. New Home tab.

= 2.3.0 =
Security release: a restored bundle can no longer replace the plugin's own storage folder, smuggle PHP into media or translation folders, or run sub-queries in its database values. Update before restoring any bundle you did not make yourself.

= 2.2.0 =
Restores on managed hosting: parts of a restore whose folder the host does not let the site write are left out up front, with the reason, instead of failing halfway. A restore of a damaged backup now stops before anything is changed (an option on the restore screen lets you restore it anyway).

= 2.1.0 =
Site-to-site answers are now signed, your Slice Backup settings are no longer put in bundles or replaced by a restore, and SFTP servers must be confirmed with "Test connection" before a login is tried (re-test and save an existing SFTP destination once).

= 2.0.0 =
Security release: a restore can no longer run statements on tables outside the bundle's own copy or copy PHP files from media folders, bundles that do not fit the disk are refused, and site-to-site keys are short-lived, https-only and stop after the restore starts. Includes everything in 1.2.0.

= 1.2.0 =
New Basic and Advanced views, backup verification and a health summary, optional recovery points before updates, an address check after restores and optional redirects for moved sites. Your saved settings are unchanged.

= 1.1.4 =
Security hardening: WordPress core restores write only WordPress's own files, site-to-site restores never touch core or server config files, and admin input is sanitized where it is read.
