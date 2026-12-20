=== Slice Backup – Backup, Restore & Migration ===
Contributors: gj437264
Tags: backup, migration, restore, cloud backup, encryption
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Back up, move and restore WordPress sites in resumable steps, encrypted, scheduled, to your own cloud storage or another server.

== Description ==

**Slice Backup** packs your WordPress site into a single backup bundle that you can keep locally, send to your own cloud storage, or restore on another server.

All features are built in and available for free. There are:

* No paid add-ons
* No license keys
* No proprietary storage
* No storage resale
* No dependency on a Slice Backup cloud account

You bring your own storage account.

= Resumable backups & restores =

Backups and restores run as background jobs made up of short processing steps, with 20 seconds per step by default. Each step saves its current position, allowing the next step to continue from where the previous one stopped.

Jobs can be driven by:

* The open WordPress admin page
* WordPress loopback requests
* WP-Cron

This means host and proxy execution limits are less likely to interrupt large operations, closing the browser does not cancel a running job, interrupted steps resume instead of restarting from the beginning, and large WordPress sites can be processed without one long-running PHP request.

= AES-256 encryption =

* Bundles can be encrypted using AES-256-GCM.
* The encryption key is derived from your passphrase using PBKDF2-SHA256 with 310,000 iterations.
* Every 1 MB chunk is authenticated, allowing modifications, reordering, or truncation of the backup to be detected before restoration.
* Bundle metadata, including source-site and content information, is encrypted as well, and can only be viewed after entering the correct passphrase.
* Saved passphrases and cloud secret keys are encrypted using your site's WordPress security keys and are never stored in plain text.
* The encryption passphrase can alternatively be defined using `SLICE_BACKUP_ENCRYPTION_PASSPHRASE` in `wp-config.php`.

Important: if an encrypted backup's passphrase is lost, the backup cannot be decrypted.

= Your own cloud storage =

S3-compatible storage: Amazon S3, Cloudflare R2, Google Cloud Storage (HMAC keys), Wasabi, Backblaze B2, DigitalOcean Spaces, MinIO, and other S3-compatible servers.

Other storage options:

* SFTP / SSH servers — password authentication, private-key authentication, OpenSSH keys, PEM keys, passphrase-protected keys.
* Dropbox — your own Dropbox application, with files stored in the application's App folder.

The settings screen links to each provider's documentation, sign-up, pricing and key-creation pages.

"Test Connection" writes, lists and deletes a test file, and reports the provider's error. Large bundles are uploaded in resumable parts, and can be downloaded back to the server and restored.

SFTP connections pin the server's host-key fingerprint during the first connection; if the fingerprint changes later, Slice Backup refuses the connection. Dropbox authentication uses OAuth 2 PKCE with the App Key of a Dropbox application created in your own account — no app secret is required, and only an encrypted refresh token is stored.

= Site-to-site transfer =

Move a WordPress site directly from one server to another without first downloading the backup to your computer.

Push: on the receiving site, create a transfer key under Settings > Site-to-site Transfer, choose a validity period between 1 hour and 7 days; on the source site, enable "Send directly to another site", enter the transfer key, and optionally restore the backup automatically on the destination site.

Pull: on the destination site, go to Restore > From another site, enter the source site's transfer key, and start the transfer.

Every site-to-site request is authenticated using HMAC-SHA256 over the HTTP method, request route, request body, timestamp and a single-use nonce. Old, replayed, modified, or unsigned requests are rejected, and transfer keys can be revoked at any time. The one exception is following the progress of a backup or restore that the other site started: that request carries the job's random 40-character token, which only the site that started the job receives, because a restore replaces the database and with it the transfer key.

= Scheduled backups =

Automate backups on a recurring schedule: every 12 hours, daily, weekly, or monthly, at a chosen time according to the site's configured timezone.

Additional options include optional encryption, automatic cloud upload, optional removal of the server-side copy after upload, email notifications after every backup or only when a backup fails, optional JSON webhook notifications, and "Run scheduled backup now" for testing.

Grandfather-Father-Son retention: keep the newest backup for each of the last N days, N weeks, and N months, applied to both local and cloud backups. Manual backups are never removed by the scheduled-retention rule.

Webhooks can be used with services such as Slack, Discord, Zapier, or any other service capable of receiving JSON POST requests.

= Migration & restore =

Choose from full site, full site + WordPress core, database only, media only, or custom combinations of site components. A live size estimate is provided before starting the operation.

Backup bundles of any size can be uploaded through the browser in smaller, chunked, resumable pieces designed to survive interrupted requests.

During migration, Slice Backup performs URL replacement across text columns while preserving serialized data structures: it does not call `unserialize()`, handles JSON-escaped URLs, handles both `http://` and `https://` variants, and processes text columns across the database. Differences in WordPress database table prefixes are automatically converted during restoration.

Slice Backup checks the destination site's PHP compatibility before restoring active plugins and themes. Incompatible plugins and themes are listed in the restore report with the PHP version they need, and nothing is changed by default; if one causes a fatal error, WordPress's own recovery mode pauses it. If you tick the option "Deactivate incompatible restored plugins and switch away from an incompatible restored theme" on the restore screen (or pass `--isolate` to WP-CLI), the restore deactivates those plugins (their files are kept) and replaces an incompatible active theme with another theme that is already installed. Nothing is downloaded.

WordPress Multisite installations can be restored as an entire network, or as a single site converted into a standalone WordPress installation.

= WP-CLI =

`wp slice-backup export [--encrypt] [--upload] [--push=<key> --push-restore]`
`wp slice-backup import <file>`
`wp slice-backup pull <key>`
`wp slice-backup list`
`wp slice-backup delete`
`wp slice-backup cloud-test`

= REST API =

Slice Backup provides a REST API under `/wp-json/slice-backup/v1/`, usable for automation with WordPress Application Passwords.

= Security =

Only administrators can use Slice Backup (on Multisite, only Super Administrators). Every admin request checks the required capability and a nonce; background processing steps are authorized by a random per-job token, and site-to-site requests as described above.

Backup bundles get long, random file names. The backup folder blocks direct web access on Apache and IIS, and the System tab tests whether bundles can be downloaded from the web and shows the rule to add on servers such as Nginx.

Archives are checked for path traversal (Zip Slip) before extraction. The wp-config.php copy in a bundle is a short summary, not the file itself: it lists only a fixed set of non-secret settings (such as DB_NAME, DB_HOST, WP_DEBUG and the table prefix) whose value is a plain literal. Authentication keys and salts, the cookie hash and the database user name and password are never copied, however wp-config.php declares them. A restore never applies wp-config.php: a WordPress core restore writes only the `wp-admin` and `wp-includes` folders and WordPress's own PHP files in the site root, and WordPress core and server config files are never restored at another site's request. The site's keys and salts are only used through `wp_salt()`, to derive the local key that encrypts saved passphrases and cloud secrets; that key never leaves the site.

Slice Backup never activates or deactivates plugins or themes by itself, does not change automatic updates, and writes no code of its own into the must-use plugins folder (a restore only puts the site's own must-use plugins there, when you restore that part). A restore prepares the new database tables and plugin and theme folders next to the live ones, then switches over in one step. Restored plugins or themes that cannot run on this server are listed in the restore report, and are deactivated or replaced only if you tick the opt-in option on the restore screen. If you deactivate Slice Backup while a restore runs, the restore stops and the plugin stays deactivated.

Apart from the site files a restore puts back, Slice Backup writes only to the database and to `slice-backup-temp/` inside `wp_upload_dir()`, under a folder with a random 32-character name that denies direct web access. Uploaded, downloaded and pulled bundles, and partial uploads, get unguessable names too. The one exception is a restore's two hidden folders inside `wp-content/plugins` and `wp-content/themes` (the staging folder and the safety copy), which must sit there so they can be swapped in with a single rename. Both have random names and deny-all rules. The staging folder is removed at the switch-over, and the safety copy when you delete it, after 7 days, or when the plugin is deleted.

Webhook requests are sent with `wp_safe_remote_post()`, which refuses internal addresses.

== Installation ==

1. Download or clone the plugin, then upload the `slice-backup` folder to `/wp-content/plugins/`, or install the ZIP file through Plugins > Add New > Upload Plugin.
2. Activate the plugin (on Multisite, network-activate the plugin).
3. Open Tools > Slice Backup (on Multisite: Network Admin > Slice Backup).
4. Optionally open Settings to connect cloud storage, configure an encryption passphrase, set up scheduled backups, and configure notifications.

To migrate a site: create a backup on the existing site, install WordPress on the destination server, install and activate Slice Backup on the destination, upload the backup bundle or select it from configured cloud storage, then restore the backup.

== Frequently Asked Questions ==

= Do I need to pay for anything? =

No. Slice Backup is free and includes all of its features. Cloud storage is billed separately by the storage provider under your own account; the settings screen provides links to the relevant provider pricing pages.

= What happens if I lose the encryption passphrase? =

An encrypted backup cannot be opened without its passphrase. Keep your encryption passphrase somewhere safe — Slice Backup cannot recover a lost encryption passphrase.

= Do scheduled backups run if nobody visits the site? =

Scheduled backups use WP-Cron, which is normally triggered by site activity. For low-traffic websites, configure a server cron job to call `wp-cron.php`, for example every 5 minutes. The System tab warns when a scheduled backup is late.

= How do I know my site is protected? =

The Slice Backup screen opens with a protection summary: when the last backup succeeded and when one was last verified, when the next scheduled run is due, where the backups are stored, whether the newest backup is encrypted, the retention rules and any recent failures. It reads only what is stored on this site, so it never contacts your cloud storage when the page opens. It shows "at risk" when there is no recent verified backup, the schedule is late, or the latest attempt failed, and "needs attention" for things like having no cloud copy.

= Does a backup list my site's web addresses? =

Yes. Every backup that includes the database also carries a list of the site's public addresses (home page, published posts and pages of public post types, and archives of public categories and tags that have content). Drafts, private and password-protected posts and media files are not listed. The list lets a site you restore the backup onto check which old addresses still exist, and it stays inside the backup file, which is encrypted when you encrypt the backup. The list stops at 250,000 addresses on very large sites.

= Can Slice Backup redirect visitors from an old address after I move a site? =

Yes, in limited cases, under Restore > Redirects after moving a site. A rule names an old domain (and optionally an old folder); visitors to it get a permanent (301) redirect to the same page on this site. The destination is always this site's own address: a rule never stores or accepts a destination. Rules start switched off so you can check them first. An old domain is redirected only if it is also pointed at this server, and an old folder only where this site has no page. Pages whose address changed (from the Address check) can be redirected the same way, only where this site would otherwise show "not found". Redirects never apply to the admin area, login, cron, AJAX, REST or XML-RPC, or to anything except GET and HEAD requests, and you can switch the feature off for everything by adding `define( 'SLICE_BACKUP_DISABLE_REDIRECTS', true );` to wp-config.php. The most reliable setup is to add the old domain as an alias (parked) domain of this site in your hosting control panel and point its DNS records (A, AAAA or CNAME) to the same place as the new domain, with an HTTPS certificate for it; the card explains these steps. If you are discontinuing the old domain, none of that is needed. If the old domain has to stay on the old server, the card shows copy-and-paste redirect rules for Apache, Nginx and IIS to use there: this plugin never edits server files and cannot redirect traffic that does not reach this site. "Test these redirects" sends a few requests to this site only (the old domain is sent as a Host header) and reports where each goes; it cannot check DNS. A CSV with the old and new addresses can be downloaded for a spreadsheet.

= What are the Basic and Advanced views? =

The Back up and Restore tabs open in a simple Basic view: three backup types (everything, content and settings only, files only), upload or saved-backup restore, and a clear progress indicator. Encryption, cloud storage, sending to another site, choosing exactly which parts to include, restoring from cloud storage, a link or another site, and editing the site addresses are under "Advanced options" on each tab. Both views use the same backup and restore engine and send the same settings, so a backup made in Basic is as complete and restorable as one made in Advanced. Options saved under Settings (such as encrypting by default or copying to cloud storage) still apply in Basic, and Basic lists them before you start. Your choice of view is remembered in your browser only.

= What is the "Address check" after a restore? =

When a restored backup carries its list of web addresses, Slice Backup compares that list with the restored site and reports, on the Restore tab, which addresses are unchanged, which now have a different address (the same content, found by its ID), which may match something else (an item with the same type and slug but a different ID, shown for you to review) and which were not found. It also notes if the site's protocol, domain, www prefix or folder changed. The report can be downloaded as a CSV file. It only reports: it changes nothing and creates no redirects. Backups made before the list existed show no address check. `wp slice-backup url-check <file>` runs the same comparison for a stored backup.

= Can Slice Backup save a backup before an update? =

Yes, under Settings > Before updates (off by default). When WordPress is about to update a plugin, a theme or core, including automatic updates, Slice Backup first saves a small recovery point: the database plus only the plugin or theme folder that is about to be replaced (core updates save the database only). To roll one item back, restore that recovery point from the Restore tab and select the database and the plugin or theme. A recovery point is made inside the update request, so it is skipped for a folder over 100 MB, the database is left out above 150 MB (the files are still saved), and it takes at most about 25 seconds. It never stops an update, and it does not replace full or scheduled backups. The newest recovery points are kept (10 by default); other backups are never deleted by this.

= What does "Verified" mean? =

After a backup is created, Slice Backup reads it back and checks that the archive is complete: its structure, every file against its stored checksum, the end of the database file, the encrypted data (decrypted in memory only), and the size of the copy in cloud storage. A backup is marked **Verified**, **Verified (partial)** when something could not be checked (for example very large files, or a cloud copy that could not be confirmed), or **Verification failed**. A failed backup is kept, not deleted, and the newest verified backup is never removed by rotation. Verification shows that the file is intact; it does not test a restore on this server. You can turn it off under Settings > General.

= Where are backups stored? =

Temporary backup files are stored in `wp-content/uploads/slice-backup-temp/`, inside a folder with a random name. If cloud storage is configured, copies are also stored in your configured cloud bucket or storage account.

= Will I be logged out after a restore? =

Usually, yes. A database restore replaces the site's users and authentication data, so existing sessions may become invalid. After the restore completes, log in using an account from the restored site; the restore process itself continues in the background.

= What happens to my backups when I delete the plugin? =

Settings, scheduled tasks, and temporary files are removed. Backup bundles are retained by default, and cloud backups are never deleted automatically during uninstall. To automatically delete local backup bundles during uninstall, define `SLICE_BACKUP_DELETE_BUNDLES_ON_UNINSTALL` as `true` in `wp-config.php`.

= Does the plugin send data anywhere? =

Only to destinations that you explicitly configure or use: your own cloud storage account, your SFTP server, your Dropbox account, a share link you paste in, another WordPress site for which you have created a transfer key, the email address you configure for notifications, or the webhook URL you configure. Slice Backup does not send your backup data to the plugin authors. See "External services" below for details on each one.

== External services ==

Each external service below is contacted only after you configure or explicitly use it, with your own account, credentials, or a link you paste in. Slice Backup does not phone home and sends nothing to its own authors. No external service is contacted on a normal page load, on activation, or by a backup that is kept on the server.

**Cloud storage (S3-compatible).** Used to store and retrieve your backup bundles in a bucket you own. Contacted only when you have configured cloud storage and you run a backup, a restore, "Test Connection", or a retention cleanup. What is sent at that time: the bundle's bytes (upload or download), and the request metadata needed to address and sign the call — bucket name, object key, your access key ID, the AWS Signature V4 headers, and the object listing/delete requests retention needs. The host contacted is the endpoint of the provider you selected, shown in the settings screen: `s3.{region}.amazonaws.com`, `{account}.r2.cloudflarestorage.com`, `storage.googleapis.com`, `s3.{region}.wasabisys.com`, `s3.{region}.backblazeb2.com`, `{region}.digitaloceanspaces.com`, or the custom endpoint you enter yourself.

* Amazon S3 — [Terms](https://aws.amazon.com/agreement/), [Privacy](https://aws.amazon.com/privacy/)
* Cloudflare R2 — [Terms](https://www.cloudflare.com/service-specific-terms-application-services/), [Privacy](https://www.cloudflare.com/privacypolicy/)
* Google Cloud Storage (via HMAC keys) — [Terms](https://cloud.google.com/terms), [Privacy](https://policies.google.com/privacy)
* Wasabi — [Terms](https://wasabi.com/legal), [Privacy](https://wasabi.com/legal/privacy-policy)
* Backblaze B2 — [Terms](https://www.backblaze.com/company/terms.html), [Privacy](https://www.backblaze.com/company/privacy.html)
* DigitalOcean Spaces — [Terms](https://www.digitalocean.com/legal/terms-of-service-agreement), [Privacy](https://www.digitalocean.com/legal/privacy-policy)
* MinIO, or another custom S3-compatible endpoint you point the plugin at — this is infrastructure you (or your own host) operate or choose; review that provider's own terms and privacy policy. MinIO project: [min.io](https://min.io/)

**Dropbox** (storage destination, and importing a shared link). Contacted only when you connect a Dropbox account as a destination, run a backup, restore or "Test Connection" against it, or paste a Dropbox share link to import. Hosts contacted: `www.dropbox.com` (the OAuth 2 PKCE authorisation page you open yourself), `api.dropboxapi.com` and `content.dropboxapi.com`. What is sent: the bundle's bytes, the file name and folder path inside the app folder, and an OAuth 2 access token for the Dropbox app you created in your own account. Storage operations are confined to that app's App folder. [Dropbox Terms](https://www.dropbox.com/terms), [Dropbox Privacy Policy](https://www.dropbox.com/privacy).

**Google Drive and OneDrive/SharePoint** (importing a shared link). Used only by the "Import from a link" feature. Contacted only when you paste a public "share" link and start the import: Slice Backup sends an HTTP GET request (with a Range header, and no credentials) to the provider's file-content URL for that specific link, and receives the bundle's bytes. Hosts contacted: `drive.google.com`, `docs.google.com` and `drive.usercontent.google.com` for a Google Drive link; `1drv.ms`, `onedrive.live.com`, `api.onedrive.com` and your `*.sharepoint.com` host for a OneDrive or SharePoint link. Nothing else in your Google or Microsoft account is signed in to, browsed or accessed.

* Google Drive — [Terms](https://policies.google.com/terms), [Privacy Policy](https://policies.google.com/privacy)
* OneDrive / SharePoint — [Microsoft Services Agreement](https://www.microsoft.com/en-us/servicesagreement), [Microsoft Privacy Statement](https://www.microsoft.com/en-us/privacy/privacystatement)

**SFTP.** Contacted only when you configure an SFTP destination and run a backup, restore or "Test Connection". Slice Backup connects to the host and port you enter and sends the user name and the password or private key you provide, then transfers the bundle's bytes. This is typically your own server or one operated by your own host; review its operator's terms and privacy policy.

**Site-to-site transfer.** Contacted only when you create or enter a valid transfer key. Slice Backup then sends (or receives) the backup bundle directly between the two WordPress sites you control, over the REST API of the other site, with each request signed using HMAC-SHA256. The host contacted is the address of the other site, which you supply.

**Webhooks.** Contacted only when you configure a webhook URL. After each scheduled backup, Slice Backup sends a JSON summary to that URL via an HTTP POST: whether the backup succeeded or failed, your site's URL, the time, the bundle's file name and size, whether it was encrypted and uploaded to cloud storage, the job's identifier, and any error or warning text. No backup content, download link or other site data is sent. Since the URL is one you supply, review that destination's own terms and privacy policy.

**Email notifications.** Sent through WordPress's own `wp_mail()` to the address you configure, so they go out through your site's existing mail setup, not through any service of ours.

== Third-party libraries ==

Slice Backup bundles two libraries, both under the MIT license, which is GPL-compatible. Their unmodified source is included in the plugin, and each folder keeps the library's own license file.

* phpseclib 3.0.58 (`vendor/phpseclib`, [source](https://github.com/phpseclib/phpseclib), MIT) — the SSH and SFTP implementation used by the SFTP destination. If another plugin has already loaded phpseclib 3, Slice Backup uses that copy instead of its own.
* paragonie/constant_time_encoding 2.8.2 (`vendor/constant_time_encoding`, [source](https://github.com/paragonie/constant_time_encoding), MIT) — required by phpseclib.

Nothing else is bundled: everything WordPress already ships is used from WordPress.

== Hooks & Filters ==

Filters: `slice_backup_required_capability`, `slice_backup_chunk_size`, `slice_backup_export_exclude_paths`, `slice_backup_peer_sslverify` (default true).

Actions: `slice_backup_before_export`, `slice_backup_after_export`, `slice_backup_before_restore`, `slice_backup_after_restore`.

== Changelog ==

= 1.1.4 =
* A WordPress core restore now writes only the `wp-admin` and `wp-includes` folders and WordPress's own PHP files in the site root. A wp-config.php, or anything else, in a bundle's core folder is never written, and a wp-config.php among the server config files is recognised whatever its letter case.
* A restore that another site requests never restores WordPress core or server config files, whatever the request asks for.
* The site-to-site job-progress route checks the job's token in its REST permission callback.
* Every field of an admin request is sanitized where it is read. Passwords, passphrases and keys are kept byte for byte and only stored encrypted.
* Webhook notifications send only a summary (status, file name and size, errors and warnings), with no download link.
* readme: corrected what is said about the must-use plugins folder, site-to-site authentication and the webhook data.

= 1.1.3 =
* Restores no longer deactivate plugins or switch themes on their own. Doing so is an option on the restore screen (and `--isolate` in WP-CLI) that is off by default; when it is off, incompatible plugins and themes are only listed in the restore report. When it is on, plugins are deactivated with `deactivate_plugins()` and only a theme that is already installed is switched to. Slice Backup no longer downloads a theme from WordPress.org.
* A restore's safety copy (the replaced plugin and theme folders and database tables) is now deleted automatically after 7 days, and leftover staging folders and the safety copy are removed on uninstall.
* The wp-config.php copy in a bundle is now an allow-list summary: only a fixed set of non-secret settings with plain literal values are copied. Keys, salts, the cookie hash and the database password can no longer reach a bundle, even when wp-config.php assigns them to variables first.
* Removed the temporary must-use restore guard. Slice Backup no longer writes its own code into the must-use plugins folder, no longer disables automatic updates during a restore, and never re-activates itself: a deactivation during a restore is respected.
* Backups, partial uploads, job files and the active-job pointer now live in a folder with a random name inside wp-content/uploads/slice-backup-temp/; partial uploads, cloud downloads and the restore staging folder get unguessable names. Existing bundles are moved into the new folder automatically.
* Paths to must-use plugins and language files use WPMU_PLUGIN_DIR and WP_LANG_DIR directly.

= 1.1.2 =
* The folder a restore stages plugin and theme files in, inside wp-content/plugins and wp-content/themes, now carries the same deny-all rules as the safety copy, and is removed as soon as the files are switched in. Restored code waiting to be checked is no longer executable at a path that can be requested.
* Removed a `var_export()` call used to write a file path into the restore guard; the path is escaped directly instead.

= 1.1.1 =
* The wp-config.php copy kept in a bundle now has its authentication keys, salts, cookie hash and database password left out however they are declared — `define()` or `const`, and with any kind of value, including `getenv()` and other expressions.
* The redacted copy is written as a work file with a random name and a .txt extension, instead of a loose .php file.
* The restore guard no longer keeps its settings in the must-use plugins folder; they live with the restore job's other working files under wp-content/uploads. Only the must-use plugin itself, which can work nowhere else, is still written there.
* The restore guard stops choosing which plugins load at `plugins_loaded`, so activating or deactivating a plugin while a restore runs always reads and writes the site's real list. A restore can no longer switch other plugins off by saving a masked list back.
* The folder holding a restore's safety copy now gets a random name and deny-all rules, so replaced plugin and theme code is not left at a path that can be requested.
* The safety-copy record moved from a JSON file in the backup folder into the database.
* Bundles taken in from a browser upload, a share link, another site or WP-CLI are stored under an unguessable file name, like the ones this plugin creates itself.
* "Import from a link" now refuses a link that is not a public address and fetches with `wp_safe_remote_get()`, so neither a pasted link nor a redirect can make the site request a private or loopback address.
* Removed the placeholder translation template; translations are supplied by WordPress.org.
* readme: corrected the Wasabi and Microsoft policy links, documented every external service's hosts, the data sent, and the one case in which WordPress.org is contacted, and listed the bundled libraries and their licenses.

= 1.1.0 =
* Imports can now be fetched directly from a public Google Drive, OneDrive/SharePoint or Dropbox share link, without downloading the bundle locally first.
* Restores now stage the database and plugin/theme files and switch them in atomically, keeping a safety copy: a restore can be undone, or its safety copy discarded, from the Restore tab or `wp slice-backup rollback`.
* Conflicting plugins are deactivated and a conflicting theme falls back to an installed default theme (or downloads one) automatically, so a restore keeps going instead of leaving a broken site.
* A crashed step (out of memory, a host time limit) is now detected and retried in smaller pieces instead of repeating indefinitely; database export and search-replace batches are sized by memory rather than row count.
* Every restore now produces a detailed, downloadable report of what happened and any follow-up action needed.

= 1.0.0-beta =
First public beta release. Includes resumable backups and restores, AES-256-GCM encryption, S3-compatible cloud storage, SFTP support, Dropbox support, site-to-site push and pull, scheduled backups, Grandfather-Father-Son retention, serialization-safe URL replacement, PHP compatibility checks, WP-CLI integration, REST API, Multisite migration support, and security-focused backup and transfer workflows.

== Upgrade Notice ==

= 1.1.4 =
Security hardening: WordPress core restores write only WordPress's own files, site-to-site restores never touch core or server config files, and admin input is sanitized where it is read.

= 1.1.3 =
Security and file-location hardening: a safer wp-config.php summary in bundles, no must-use plugin written during restores, and backups stored in a randomly named folder.

= 1.1.2 =
A restore's staging folder inside wp-content/plugins and wp-content/themes is now closed to direct web access and cleared as soon as the restore switches the files in.

= 1.1.1 =
Security and file-location hardening: stronger wp-config.php redaction, unguessable private locations for a restore's safety copy and for imported bundles, and a restore guard that can no longer affect which plugins are active.

= 1.1.0 =
Restores now keep a safety copy and can be rolled back; see the Restore tab after upgrading.
