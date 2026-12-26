# Slice Backup – Backup, Restore & Migration

[![WordPress](https://img.shields.io/badge/WordPress-6.2%2B-21759B?logo=wordpress&logoColor=white)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-GPLv2%2B-blue)](https://www.gnu.org/licenses/gpl-2.0.html)

**Contributors:** gj437264  
**Tags:** backup, migration, restore, cloud backup, encryption  
**Requires at least:** 6.2  
**Tested up to:** 7.2  
**Requires PHP:** 8.2  
**Stable tag:** 2.4.0
**License:** GPLv2 or later

Back up, move and restore WordPress sites in resumable steps, encrypted, scheduled, to your own cloud storage or another server.

---

## Description

**Slice Backup** packs your WordPress site into a single backup bundle that you can keep locally, send to your own cloud storage, or restore on another server.

All features are built in and available for free. There are:

- No paid add-ons
- No license keys
- No proprietary storage
- No storage resale
- No dependency on a Slice Backup cloud account

**You bring your own storage account.**

---

## Key Features

### 🔄 Resumable Backups & Restores

Backups and restores run as background jobs made up of short processing steps, with **20 seconds per step by default**.

Each step saves its current position, allowing the next step to continue from where the previous one stopped.

Jobs can be driven by:

- The open WordPress admin page
- WordPress loopback requests
- WP-Cron

This means:

- Host and proxy execution limits are less likely to interrupt large operations.
- Closing the browser does not cancel a running job.
- Interrupted steps resume instead of restarting from the beginning.
- Large WordPress sites can be processed without requiring one long-running PHP request.

---

### 🔐 AES-256 Encryption

Slice Backup supports strong encryption for backup bundles.

- Bundles can be encrypted using **AES-256-GCM**.
- The encryption key is derived from your passphrase using **PBKDF2-SHA256 with 310,000 iterations**.
- Every **1 MB chunk** is authenticated, allowing modifications, reordering, or truncation of the backup to be detected before restoration.
- Bundle metadata, including source-site and content information, is encrypted as well.
- Encrypted metadata can only be viewed after entering the correct passphrase.
- Saved passphrases and cloud secret keys are encrypted using your site's WordPress security keys and are never stored in plain text.
- The encryption passphrase can alternatively be defined using `SLICE_BACKUP_ENCRYPTION_PASSPHRASE` in `wp-config.php`.

> **Important:** If an encrypted backup's passphrase is lost, the backup cannot be decrypted.

---

### ☁️ Your Own Cloud Storage

Slice Backup works with your own storage accounts rather than requiring proprietary cloud storage.

#### S3-Compatible Storage

Supported services include:

- Amazon S3
- Cloudflare R2
- Google Cloud Storage using HMAC keys
- Wasabi
- Backblaze B2
- DigitalOcean Spaces
- MinIO
- Other S3-compatible servers

#### Other Storage Options

- **SFTP / SSH servers**
  - Password authentication
  - Private-key authentication
  - OpenSSH keys
  - PEM keys
  - Passphrase-protected keys
- **Dropbox**
  - Your own Dropbox application
  - Files stored in the application's App folder

The settings screen provides links to provider documentation, signup pages, pricing information, and key-creation instructions.

#### Connection Testing

The **Test Connection** feature performs an actual storage operation by:

1. Writing a test file.
2. Listing the storage location.
3. Deleting the test file.

If something fails, Slice Backup reports the provider's error where available, such as:

- Invalid credentials
- Missing bucket
- Incorrect region
- Missing permissions

Large bundles are uploaded in parts and can resume after interruptions.

Bundles can also be downloaded back to the WordPress server and restored.

#### SFTP Security

SFTP connections pin the server's **host-key fingerprint** during the first connection.

If the fingerprint changes later, Slice Backup refuses the connection. This helps protect against man-in-the-middle attacks.

#### Dropbox Security

Dropbox authentication uses **OAuth 2 PKCE** with the App Key of a Dropbox application created in your own account.

- No app secret is required.
- Only an encrypted refresh token is stored.
- Setup instructions are provided directly on the Slice Backup settings screen.

---

### 🔁 Site-to-Site Transfer

Move a WordPress site directly from one server to another without first downloading the backup to your computer.

#### Push

1. On the receiving site, create a transfer key on the **Migration** tab.
2. Choose a validity period between **1 hour and 7 days**.
3. On the source site, open **Migration → Send this site to another site**.
4. Enter the transfer key.
5. Optionally restore the backup automatically on the destination site.

#### Pull

On the destination site:

1. Go to **Migration → Fetch another site to this one**.
2. Enter the source site's transfer key.
3. Start the transfer.

#### Transfer Security

Every site-to-site request is authenticated using **HMAC-SHA256** over:

- HTTP method
- Request route
- Request body
- Timestamp
- Single-use nonce

Old, replayed, modified, or unsigned requests are rejected.

Transfer keys can be revoked at any time.

---

### ⏰ Scheduled Backups

Automate backups on a recurring schedule.

Supported intervals:

- Every 12 hours
- Daily
- Weekly
- Monthly

Schedules can run at a chosen time according to the site's configured timezone.

Additional options include:

- Optional encryption
- Automatic cloud upload
- Optional removal of the server-side copy after upload
- Email notifications after every backup or only when a backup fails
- Optional JSON webhook notifications
- **Run scheduled backup now** for testing

#### Grandfather-Father-Son Retention

Slice Backup supports GFS-style retention.

You can retain the newest backup for each of the last:

- **N days**
- **N weeks**
- **N months**

Retention can apply to both local and cloud backups.

> Manual backups are never removed by the scheduled-retention rule.

Webhooks can be used with services such as:

- Slack
- Discord
- Zapier
- Other services capable of receiving JSON POST requests

---

## Migration & Restore

Slice Backup provides flexible restore options for different migration scenarios.

### Backup Components

Choose from:

- Full site
- Full site + WordPress core
- Database only
- Media only
- Custom combinations of site components

A live size estimate is provided before starting the operation.

### Large Browser Uploads

Backup bundles of any size can be uploaded through the browser in smaller pieces.

Uploads are:

- Chunked
- Resumable
- Designed to survive interrupted requests

### Serialization-Safe URL Replacement

During migration, Slice Backup performs URL replacement across text columns while preserving serialized data structures.

It:

- Does **not** call `unserialize()`.
- Handles JSON-escaped URLs.
- Handles both `http://` and `https://` variants.
- Processes text columns across the database.

### Database Table Prefix

Differences in WordPress database table prefixes are automatically converted during restoration.

### PHP Compatibility Protection

Slice Backup checks the destination site's PHP compatibility before restoring active plugins and themes.

Incompatible plugins and themes are listed in the restore report with the PHP version they need. By default nothing is changed; if one causes a fatal error, WordPress's own recovery mode pauses it.

If you tick "Deactivate incompatible restored plugins and switch away from an incompatible restored theme" on the restore screen (or pass `--isolate` to WP-CLI):

- Incompatible restored plugins are deactivated and their files are retained.
- An incompatible active theme is replaced with another theme that is already installed. Nothing is downloaded.
- Every change is reported.

### Multisite

WordPress Multisite installations can be restored as:

- An entire network
- A single site converted into a standalone WordPress installation

---

## WP-CLI

Slice Backup provides WP-CLI commands for automation and server-side workflows.

```bash
wp slice-backup export [--encrypt] [--upload] [--push=<key> --push-restore]

wp slice-backup import <file>

wp slice-backup pull <key>

wp slice-backup list

wp slice-backup delete

wp slice-backup cloud-test
```

---

## REST API

Slice Backup provides a REST API under:

```text
/wp-json/slice-backup/v1/
```

The API can be used for automation with WordPress **Application Passwords**.

---

## Security

Security is built into the backup, restore, storage, and transfer workflows.

### Access Control

- Only administrators can use Slice Backup.
- On WordPress Multisite installations, only **Super Administrators** can use the plugin.
- Every request is checked for the required capability.
- Nonces are verified for applicable requests.
- Background processing steps are authorized using a random per-job token.

### Backup File Protection

Backup bundles receive long, random filenames.

The temporary backup directory is blocked from direct web access on supported Apache and IIS configurations.

The **System** tab tests whether backup bundles can be downloaded directly from the web and provides the configuration rule required for environments such as Nginx.

### Archive Security

Archives are checked for **path traversal / Zip Slip** attacks before extraction.

The wp-config.php copy stored in a bundle is a short summary, not the file itself: it lists only a fixed set of non-secret settings (such as DB_NAME, DB_HOST, WP_DEBUG and the table prefix) whose value is a plain literal. Authentication keys and salts, the cookie hash, the database user name and password, and every other line are never copied, however wp-config.php declares them (define(), const, a variable assigned earlier, getenv() or any other expression).

`wp-config.php` contained inside a backup bundle is **never applied during restoration**.

### Where the plugin writes

Everything else Slice Backup writes goes to its own folder inside `wp_upload_dir()`, in `slice-backup-temp/` under a folder with a random 32-character name - bundles, each job's working files and the restore report - or to the database, and that folder denies direct web access. Bundles that are uploaded, downloaded from cloud storage or pulled from another site, and partial uploads, are stored under unguessable names of their own. A restore also needs two hidden folders beside `wp-content/plugins` and `wp-content/themes`, because the new folders are swapped in with a single rename and the folders they replace are kept there as the safety copy: one holds the restored files until the switch-over, the other holds the folders they replaced. Both have random names and the same deny-all rules as the backup folder, so neither the incoming code nor the replaced code is ever executable at a path that can be requested. The staging folder is removed as soon as the files are switched in, and the safety copy's folder when the safety copy is dropped: when you delete the safety copy, or automatically after 7 days (one WP-Cron event, removed when the plugin is deactivated or deleted; deleting the plugin also removes these folders).

Two exceptions, both required by what they do:

- **No restore guard.** Slice Backup does not write into the must-use plugins folder, never activates or deactivates plugins or themes by itself, and does not change automatic updates. (Version 1.1.2 and earlier added a temporary must-use plugin while a restore ran; that is gone, and a copy left behind by an older version is deleted.) A restore prepares the new database tables and the plugin and theme folders next to the live ones, checks the restored plugins and theme against this server, then switches everything over in one step. A restored plugin or theme that cannot run on this server is listed in the restore report, which also offers "Undo this restore"; it is deactivated or replaced only if you ticked the opt-in option on the restore screen. Slice Backup is never activated for you: if you deactivate it while a restore runs, the restore is stopped safely and it stays deactivated.
- **Two hidden folders beside `wp-content/plugins` and `wp-content/themes`**, because restored folders are swapped in with a single rename and the folders they replace are kept there as the safety copy. The safety copy's folder is given a random name and the same deny rules, and is removed when the safety copy is dropped.

### Webhook Security

Webhook requests are sent using WordPress's `wp_safe_remote_post()` function, which prevents requests to internal addresses.

---

## Installation

### Standard Installation

1. Download or clone the plugin.
2. Upload the `slice-backup` folder to:

   ```text
   /wp-content/plugins/
   ```

   Alternatively, install the ZIP file through **Plugins → Add New → Upload Plugin**.

3. Activate the plugin.
   - On Multisite, network-activate the plugin.
4. Open:

   **Tools → Slice Backup**

   On Multisite:

   **Network Admin → Slice Backup**

5. Optionally open **Settings** to:
   - Connect cloud storage
   - Configure an encryption passphrase
   - Set up scheduled backups
   - Configure notifications

### Moving a WordPress Site

To migrate a site:

1. Create a backup on the existing site.
2. Install WordPress on the destination server.
3. Install and activate Slice Backup on the destination.
4. Upload the backup bundle or select it from configured cloud storage.
5. Restore the backup.

---

## Frequently Asked Questions

### Do I need to pay for anything?

No. Slice Backup is free and includes all of its features.

Cloud storage is billed separately by the storage provider under **your own account**. The settings screen provides links to the relevant provider pricing pages.

### What happens if I lose the encryption passphrase?

An encrypted backup cannot be opened without its passphrase.

**Keep your encryption passphrase somewhere safe.**

Slice Backup cannot recover a lost encryption passphrase.

### Do scheduled backups run if nobody visits the site?

Scheduled backups use **WP-Cron**, which is normally triggered by site activity.

For low-traffic websites, configure a server cron job to call `wp-cron.php`, for example every 5 minutes.

The **System** tab warns when a scheduled backup is late.

### Where are backups stored?

Temporary backup files are stored in:

```text
wp-content/uploads/slice-backup-temp/<random 32-character folder>/
```

If cloud storage is configured, copies are also stored in your configured cloud bucket or storage account.

To keep them outside the website, create a folder that no website serves and PHP can write to, and add its full path to `wp-config.php`:

```php
define( 'SLICE_BACKUP_DIR', '/home/me/backups' );
```

Existing backups are moved there when the server can do it in one step; otherwise the **System** tab tells you which files to move.

### Will I be logged out after a restore?

Usually, yes.

A database restore replaces the site's users and authentication data, so existing sessions may become invalid.

After the restore completes, log in using an account from the restored site.

The restore process itself continues in the background.

### What happens to my backups when I delete the plugin?

When the plugin is uninstalled:

- Settings are removed.
- Scheduled tasks are removed.
- Temporary files are removed.
- Backup bundles are retained by default.
- Cloud backups are **never deleted automatically** during uninstall.

To automatically delete local backup bundles during uninstall, define:

```php
define( 'SLICE_BACKUP_DELETE_BUNDLES_ON_UNINSTALL', true );
```

in `wp-config.php`.

### Does the plugin send data anywhere?

Only to destinations that you explicitly configure.

Depending on your configuration, Slice Backup may send data to:

- Your own cloud storage account
- Your SFTP server
- Your Dropbox account
- Another WordPress site for which you have created a transfer key
- The email address you configure for notifications
- The webhook URL you configure

**Slice Backup does not send your backup data to the plugin authors.**

---

## Third-Party Libraries

Slice Backup includes the following third-party libraries:

- [phpseclib](https://github.com/phpseclib/phpseclib) **3.0.60** — MIT License  
  Used for SSH/SFTP functionality and located in `vendor/phpseclib`.

- [paragonie/constant_time_encoding](https://github.com/paragonie/constant_time_encoding) **2.8.2** — MIT License  
  Required by phpseclib and located in `vendor/constant_time_encoding`.

Both libraries are loaded only when SFTP functionality is used.

If another plugin has already loaded phpseclib 3, Slice Backup uses the existing loaded copy.

---

## External Services

Each external service below is contacted **only after you configure or explicitly use it**, with your own account, credentials, or a link you paste in. Slice Backup does not phone home or send data to its own authors.

### Cloud Storage (S3-compatible)

Used to store and retrieve your backup bundles in a bucket you own, so backups exist outside your server.

Only contacted when you configure cloud storage and run a backup, restore, "Test Connection", or retention-cleanup operation, or open the Backups or Restore tab, which lists the backups stored there. At that time, the bundle's bytes (upload/download) and the request metadata needed to address and sign the call (bucket name, object key, your access key, standard S3 request headers) are sent to the endpoint you configured; nothing is sent otherwise.

Supported providers, with their own terms and privacy policy:

- **Amazon S3** — [Terms](https://aws.amazon.com/agreement/), [Privacy](https://aws.amazon.com/privacy/)
- **Cloudflare R2** — [Terms](https://www.cloudflare.com/service-specific-terms-application-services/), [Privacy](https://www.cloudflare.com/privacypolicy/)
- **Google Cloud Storage** (via HMAC keys) — [Terms](https://cloud.google.com/terms), [Privacy](https://policies.google.com/privacy)
- **Wasabi** — [Terms](https://wasabi.com/legal), [Privacy](https://wasabi.com/legal/privacy-policy)
- **Backblaze B2** — [Terms](https://www.backblaze.com/company/terms.html), [Privacy](https://www.backblaze.com/company/privacy.html)
- **DigitalOcean Spaces** — [Terms](https://www.digitalocean.com/legal/terms-of-service-agreement), [Privacy](https://www.digitalocean.com/legal/privacy-policy)
- **MinIO, or another custom S3-compatible endpoint you point the plugin at** — this is infrastructure you (or your own host) operate or choose; review that provider's own terms and privacy policy.

### Dropbox (storage destination, and importing a shared link)

Used as a backup storage destination, and to fetch a bundle you paste a Dropbox share link to.

Only contacted when you connect a Dropbox account as a destination, run a backup/restore/"Test Connection" against it, or paste a Dropbox share link to import. Slice Backup communicates with `www.dropbox.com` (the authorisation page you open yourself), `api.dropboxapi.com` and `content.dropboxapi.com`, sending the bundle's bytes and an OAuth 2 access token for your own Dropbox app; storage operations are confined to that app's App folder.

- [Dropbox Terms](https://www.dropbox.com/terms)
- [Dropbox Privacy Policy](https://www.dropbox.com/privacy)

### Google Drive and OneDrive/SharePoint (importing a shared link)

Used only by the **"Import from a link"** feature, so a backup bundle can be pulled straight into the site instead of uploading it through the browser.

Only contacted when you paste a public "share" link and start the import. Slice Backup sends an HTTP GET request (with a Range header) to the provider's file-content URL for that specific link; it does not sign in to, browse, or access anything else in your Google or Microsoft account.

- **Google Drive** — [Terms](https://policies.google.com/terms), [Privacy Policy](https://policies.google.com/privacy)
- **OneDrive / SharePoint** — [Microsoft Services Agreement](https://www.microsoft.com/en-us/servicesagreement), [Microsoft Privacy Statement](https://www.microsoft.com/en-us/privacy/privacystatement)

### SFTP

Slice Backup communicates with the SFTP server that you configure, sending/receiving the bundle's bytes using the credentials or key you provide. This is typically your own server or one operated by your own host, so no single third-party terms/privacy link applies.

### Site-to-Site Transfer

Slice Backup communicates with another WordPress site only when you create or enter a valid transfer key, sending (or receiving) the backup bundle directly between the two sites you control.

### Webhooks

Only contacted when you configure a webhook URL. After each scheduled backup, Slice Backup sends a JSON summary to that URL via an HTTP POST: success or failure, your site's URL, the time, the bundle's file name and size, whether it was encrypted and uploaded, the job's identifier, and any error or warning text. Since the URL is one you supply (for example your own Slack, Discord, or Zapier endpoint), review that destination's own terms and privacy policy.

---

## Hooks & Filters

Slice Backup provides the following WordPress hooks.

### Filters

```text
slice_backup_required_capability
```

Controls the capability required to use the plugin.

```text
slice_backup_chunk_size
```

Controls the number of database rows read per query.

```text
slice_backup_export_exclude_paths
```

Controls absolute paths excluded from a component during export.

```text
slice_backup_peer_sslverify
```

Controls TLS certificate verification for site-to-site requests.

Default:

```text
true
```

### Actions

```text
slice_backup_before_export
slice_backup_after_export
slice_backup_before_restore
slice_backup_after_restore
```

---

## Changelog

Summary only; the full text is in `changelog.txt`.

### 2.4.1
- Fixed: sites sharing one `SLICE_BACKUP_DIR` folder no longer open each other's backups or jobs.
- Fixed: rows lost or repeated, or an endless backup, for tables with a binary primary key.
- Fixed: a WordPress core of another version is no longer restored from the browser (it could stop the site).
- Fixed: a hidden file in plugins or themes removed "Undo this restore".
- Fixed: a site whose address is set in `wp-config.php` could get the wrong address after a migration; plugin tables that still hold the old address are now named.
- Fixed: a run of more than ten updates deleted its recovery point with the database.
- Fixed: a `wp-config.php` written with capital letters was backed up whole; a stopped `url-check` left a decrypted copy.
- Fixed: the Home tab counted another site's or a files-only backup; clean-up could delete the only full backup.
- Fixed: unreadable files are reported; another site's tables in the same database are left alone.
- Fixed: failed file copies and oversized values stop a restore before the switch-over; interrupted Undo and address changes are safe to repeat; safety-copy deletion does not follow links.
- Changed: with `DISALLOW_FILE_MODS`, or without the right to install plugins, code parts restore only with WP-CLI. Job tokens are no longer stored where keys allow it.
- Faster backups and restores of large sites; only the chosen parts are unpacked, and files are moved rather than copied.
- Faster browser uploads on quick connections (pieces grow up to 32 MB, with fallback).
- The page scrolls to the progress when a job starts; icons in buttons are centred.
- Fixed many smaller problems in restores, address changes, time zones, cloud storage and redirects; redirects for moved pages now start switched off.

### 2.4.0
- Fixed: a damaged backup is now found while it is unpacked and stops the restore; before, it could be restored and reported as successful.
- Fixed: rows or values lost from tables with unusual keys or BIT, FLOAT, invisible or generated columns, from rows with large binary values, and special characters on latin1 sites. Rows are now counted, and a backup with missing rows is marked "Verified (partial)".
- Fixed: a recovery point is now really made before a WordPress core update.
- Fixed: foreign keys survive a restore and an undo; undo works when a table has been removed since; look-alike option names can no longer replace this site's settings.
- Fixed: automatic clean-up only deletes this site's own scheduled backups and never the last good copy; interrupted SFTP and Dropbox uploads are finished or repeated correctly; SFTP folders starting with "/" are used as typed.
- The Home tab reports honestly whether a copy is in the cloud and whether the web server exposes backups. New `SLICE_BACKUP_DIR` setting to keep backups outside the website.
- Many smaller fixes: crash safety of the switch-over, more forms of the old address, stricter restore checks, cloud limits, schedule across summer time, shared time limit for recovery points, deactivation and uninstall, redirects.
- Fixed: a repeated "Undo this restore" could delete plugin or theme folders, and site-to-site transfer failed with plain permalinks.
- Security fixes for restores: translation files and database statements from a backup are checked strictly, serialized data inside JSON survives an address change, scheduled backups stay queued after a restore, and phpseclib is updated to 3.0.60.
- Security hardening for the webhook address, SFTP confirmation, S3-compatible endpoints and encrypted backups.
- Fixed: backups no longer include the safety copy kept from an earlier restore.
- A more detailed restore report; advanced options start closed.
- New Home tab, step-by-step guides, a getting-started checklist and a Help tab.
- Clearer confirmations before a restore or overwrite, and a better layout on phones.
- Fixed: the redirect tester no longer reports a correct redirect with non-Latin letters as wrong.
- New Migration tab for export, import and site-to-site transfer.
- Scheduled backups show the next and last run in site time and your own time.
- PHP 8.2 or newer is now required. S3 listing and retries are time limited. Added a security contact.

### 2.3.0
- Security release: restoring a backup you did not make yourself is safer.

### 2.2.0
- Restore checks which folders the host allows before it starts, stops a damaged backup before it touches the site, and fixes S3-compatible uploads and downloads.

### 2.1.0 and 2.0.0
- Security audit fixes, including signed site-to-site answers and a stricter database and file restore.

### 1.2.0
- Basic and Advanced views, backup verification and health summary, recovery points before updates, address check and optional redirects, clearer interface with a Help tab.

### 1.1.4
- A WordPress core restore writes only core folders and core PHP files.

### 1.1.3
- Restores no longer deactivate plugins or switch themes on their own. Doing so is an option on the restore screen (and `--isolate` in WP-CLI) that is off by default; when it is off, incompatible plugins and themes are only listed in the restore report. When it is on, plugins are deactivated with `deactivate_plugins()` and only a theme that is already installed is switched to. Slice Backup no longer downloads a theme from WordPress.org.
- A restore's safety copy (the replaced plugin and theme folders and database tables) is now deleted automatically after 7 days, and leftover staging folders and the safety copy are removed on uninstall.
- The wp-config.php copy in a bundle is now an allow-list summary: only a fixed set of non-secret settings with plain literal values are copied. Keys, salts, the cookie hash and the database password can no longer reach a bundle, even when wp-config.php assigns them to variables first.
- Removed the temporary must-use restore guard. Slice Backup no longer writes into the must-use plugins folder, no longer disables automatic updates during a restore, and never re-activates itself: a deactivation during a restore is respected.
- Backups, partial uploads, job files and the active-job pointer now live in a folder with a random name inside wp-content/uploads/slice-backup-temp/; partial uploads, cloud downloads and the restore staging folder get unguessable names. Existing bundles are moved into the new folder automatically.
- Paths to must-use plugins and language files use WPMU_PLUGIN_DIR and WP_LANG_DIR directly.

### 1.1.2

- The folder a restore stages plugin and theme files in, inside `wp-content/plugins` and `wp-content/themes`, now carries the same deny-all rules as the safety copy, and is removed as soon as the files are switched in. Restored code waiting to be checked is no longer executable at a path that can be requested.
- Removed a `var_export()` call used to write a file path into the restore guard; the path is escaped directly instead.

### 1.1.1

- The `wp-config.php` copy kept in a bundle now has its authentication keys, salts, cookie hash and database password left out however they are declared — `define()` or `const`, and with any kind of value, including `getenv()` and other expressions.
- The redacted copy is written as a work file with a random name and a `.txt` extension, instead of a loose `.php` file.
- The restore guard no longer keeps its settings in the must-use plugins folder; they live with the restore job's other working files under `wp-content/uploads`. Only the must-use plugin itself, which can work nowhere else, is still written there.
- The restore guard stops choosing which plugins load at `plugins_loaded`, so activating or deactivating a plugin while a restore runs always reads and writes the site's real list. A restore can no longer switch other plugins off by saving a masked list back.
- The folder holding a restore's safety copy now gets a random name and deny-all rules, so replaced plugin and theme code is not left at a path that can be requested.
- The safety-copy record moved from a JSON file in the backup folder into the database.
- Bundles taken in from a browser upload, a share link, another site or WP-CLI are stored under an unguessable file name, like the ones this plugin creates itself.
- "Import from a link" now refuses a link that is not a public address and fetches with `wp_safe_remote_get()`, so neither a pasted link nor a redirect can make the site request a private or loopback address.
- Removed the placeholder translation template; translations are supplied by WordPress.org.
- readme: corrected the Wasabi and Microsoft policy links, documented every external service's hosts, the data sent, and the one case in which WordPress.org is contacted, and listed the bundled libraries and their licenses.

### 1.1.0

- Imports can now be fetched directly from a public Google Drive, OneDrive/SharePoint or Dropbox share link, without downloading the bundle locally first.
- Restores now stage the database and plugin/theme files and switch them in atomically, keeping a safety copy: a restore can be undone, or its safety copy discarded, from the Restore tab or `wp slice-backup rollback`.
- Conflicting plugins are deactivated and a conflicting theme falls back to an installed default theme (or downloads one) automatically, so a restore keeps going instead of leaving a broken site.
- A crashed step (out of memory, a host time limit) is now detected and retried in smaller pieces instead of repeating indefinitely; database export and search-replace batches are sized by memory rather than row count.
- Every restore now produces a detailed, downloadable report of what happened and any follow-up action needed.

### 1.0.0-beta

**First public beta release.**

Includes:

- Resumable backups and restores
- AES-256-GCM encryption
- S3-compatible cloud storage
- SFTP support
- Dropbox support
- Site-to-site push and pull
- Scheduled backups
- Grandfather-Father-Son retention
- Serialization-safe URL replacement
- PHP compatibility checks
- WP-CLI integration
- REST API
- Multisite migration support
- Security-focused backup and transfer workflows

---

## License

Slice Backup is licensed under the **GNU General Public License v2.0 or later**.

See the [GPLv2 license](https://www.gnu.org/licenses/gpl-2.0.html) for details.
