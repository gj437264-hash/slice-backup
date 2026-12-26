<?php
/**
 * Admin screen template.
 *
 * @package SliceBackup
 *
 * @var array<string, mixed> $view Data from Plugin::viewData().
 */

if (!defined('ABSPATH')) {
    exit;
}

$slice_backup_components = $view['components'];
$slice_backup_presets    = array(
    'full'         => array(
        'title' => __('Full site', 'slice-backup'),
        'desc'  => __('Database, media, plugins, themes, must-use plugins, translations and server config files. Best for moving a site.', 'slice-backup'),
        'icon'  => 'dashicons-admin-site-alt3',
    ),
    'turnkey_full' => array(
        'title' => __('Full site + WordPress', 'slice-backup'),
        'desc'  => __('Everything above plus WordPress core files.', 'slice-backup'),
        'icon'  => 'dashicons-wordpress-alt',
    ),
    'db_only'      => array(
        'title' => __('Database only', 'slice-backup'),
        'desc'  => __('Content and settings, no files. Quick safety backup.', 'slice-backup'),
        'icon'  => 'dashicons-database',
    ),
    'media_only'   => array(
        'title' => __('Media only', 'slice-backup'),
        'desc'  => __('Just the uploads folder.', 'slice-backup'),
        'icon'  => 'dashicons-format-gallery',
    ),
    'custom'       => array(
        'title' => __('Custom', 'slice-backup'),
        'desc'  => __('Pick exactly what to include.', 'slice-backup'),
        'icon'  => 'dashicons-admin-settings',
    ),
);
// Plain-language backup types shown in the Basic view. They only tick the same component boxes the Advanced view uses.
$slice_backup_basic_presets = array(
    'full'       => array(
        'title' => __('Everything', 'slice-backup'),
        'desc'  => __('Your pages, posts and settings, plus media, plugins and themes. The best choice if you are not sure.', 'slice-backup'),
        'icon'  => 'dashicons-admin-site-alt3',
    ),
    'db_only'    => array(
        'title' => __('Content and settings only', 'slice-backup'),
        'desc'  => __('Pages, posts and settings, without any files. Quick to make.', 'slice-backup'),
        'icon'  => 'dashicons-database',
    ),
    'files_only' => array(
        'title' => __('Files only', 'slice-backup'),
        'desc'  => __('Media, plugins and themes, without the database.', 'slice-backup'),
        'icon'  => 'dashicons-media-archive',
    ),
);
$slice_backup_tabs = array(
    'home'     => array(__('Home', 'slice-backup'), 'dashicons-admin-home'),
    'migrate'  => array(__('Migration', 'slice-backup'), 'dashicons-migrate'),
    'import'   => array(__('Restore', 'slice-backup'), 'dashicons-download'),
    'export'   => array(__('Back up', 'slice-backup'), 'dashicons-upload'),
    'backups'  => array(__('Saved backups', 'slice-backup'), 'dashicons-portfolio'),
    'settings' => array(__('Settings', 'slice-backup'), 'dashicons-admin-generic'),
    'system'   => array(__('System', 'slice-backup'), 'dashicons-heart'),
    'help'     => array(__('Help', 'slice-backup'), 'dashicons-editor-help'),
);
$slice_backup_status_labels = array(
    'ok'      => __('Passed', 'slice-backup'),
    'warn'    => __('Warning', 'slice-backup'),
    'fail'    => __('Failed', 'slice-backup'),
    'info'    => __('Info', 'slice-backup'),
    'pending' => __('Testing', 'slice-backup'),
);
$slice_backup_problems = array_filter(
    $view['checks'],
    static function ($row) {
        return $row['status'] === 'fail';
    }
);
?>
<div class="wrap slicebk" id="slicebk-app">
    <header class="slicebk-header">
        <div class="slicebk-header__title">
            <span class="slicebk-header__logo dashicons dashicons-migrate" aria-hidden="true"></span>
            <div>
                <h1><?php esc_html_e('Slice Backup', 'slice-backup'); ?></h1>
                <p class="slicebk-header__sub"><?php esc_html_e('Back up, move and restore this site as a single file.', 'slice-backup'); ?></p>
            </div>
        </div>
        <ul class="slicebk-header__meta">
            <li><span class="dashicons dashicons-admin-links" aria-hidden="true"></span><?php echo esc_html((string) wp_parse_url($view['siteUrl'], PHP_URL_HOST)); ?></li>
        </ul>
    </header>
    <hr class="wp-header-end">

    <nav class="slicebk-tabs" role="tablist" aria-label="<?php esc_attr_e('Slice Backup sections', 'slice-backup'); ?>">
        <?php foreach ($slice_backup_tabs as $slice_backup_id => $slice_backup_tab) : ?>
            <button type="button" class="slicebk-tab" role="tab" id="slicebk-tab-<?php echo esc_attr($slice_backup_id); ?>" aria-controls="slicebk-panel-<?php echo esc_attr($slice_backup_id); ?>" aria-selected="false" tabindex="-1" data-tab="<?php echo esc_attr($slice_backup_id); ?>">
                <span class="dashicons <?php echo esc_attr($slice_backup_tab[1]); ?>" aria-hidden="true"></span>
                <?php echo esc_html($slice_backup_tab[0]); ?>
            </button>
        <?php endforeach; ?>
    </nav>

    <!-- JOB PROGRESS (shared by backup, restore, upload and download) -->
    <div class="screen-reader-text" id="slicebk-sr-status" role="status" aria-live="polite"></div>
    <div class="slicebk-card slicebk-job" id="slicebk-job" hidden>
        <div class="slicebk-job__head">
            <span class="spinner is-active" aria-hidden="true"></span>
            <div class="slicebk-job__titles">
                <strong id="slicebk-job-title"></strong>
                <span class="slicebk-muted" id="slicebk-job-label"></span>
            </div>
            <span class="slicebk-job__percent" id="slicebk-job-percent">0%</span>
        </div>
        <div class="slicebk-progress__bar" role="progressbar" aria-labelledby="slicebk-job-title" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="slicebk-job-bar"><span></span></div>
        <div class="slicebk-job__foot">
            <span class="slicebk-muted" id="slicebk-job-detail"></span>
            <span class="slicebk-muted"><span id="slicebk-job-elapsed">0:00</span> · <?php esc_html_e('Runs in the background; you can leave this page.', 'slice-backup'); ?></span>
            <button type="button" class="button-link slicebk-link-danger" id="slicebk-job-cancel"><?php esc_html_e('Cancel', 'slice-backup'); ?></button>
        </div>
    </div>

    <!-- A failure or warnings from the last job. Stays until dismissed. -->
    <div class="slicebk-card slicebk-notice" id="slicebk-job-notice" tabindex="-1" hidden></div>

    <!-- GUIDED FLOW: numbered steps that lead through the screens below. Filled in by admin.js. -->
    <section class="slicebk-card slicebk-flow" id="slicebk-flow" aria-labelledby="slicebk-flow-title" hidden></section>
    <template id="slicebk-preflight">
        <ul class="slicebk-preflight">
            <?php
            $slice_backup_shown = 0;
            foreach ($view['checks'] as $slice_backup_row) :
                // Always the two a backup depends on; otherwise only what needs attention.
                if (!in_array($slice_backup_row['status'], array('fail', 'warn'), true) && !in_array($slice_backup_row['id'], array('zip', 'disk'), true)) {
                    continue;
                }
                ++$slice_backup_shown;
                ?>
                <li data-status="<?php echo esc_attr($slice_backup_row['status']); ?>">
                    <span class="slicebk-badge slicebk-badge--<?php echo esc_attr($slice_backup_row['status']); ?>"><?php echo esc_html($slice_backup_status_labels[$slice_backup_row['status']] ?? ''); ?></span>
                    <span><strong><?php echo esc_html($slice_backup_row['label']); ?>:</strong> <?php echo esc_html($slice_backup_row['value']); ?>
                        <?php if ($slice_backup_row['help'] !== '') : ?>
                            <small class="slicebk-block slicebk-muted"><?php echo esc_html($slice_backup_row['help']); ?></small>
                        <?php endif; ?>
                    </span>
                </li>
            <?php endforeach; ?>
            <?php if ($slice_backup_shown === 0) : ?>
                <li data-status="ok"><span class="slicebk-badge slicebk-badge--ok"><?php esc_html_e('Passed', 'slice-backup'); ?></span> <span><?php esc_html_e('No problems found in the server checks.', 'slice-backup'); ?></span></li>
            <?php endif; ?>
        </ul>
    </template>

    <!-- HOME -->
    <?php
    $slice_backup_home       = (array) $view['health'];
    $slice_backup_home_rows  = array();
    foreach ((array) $slice_backup_home['rows'] as $slice_backup_hrow) {
        $slice_backup_home_rows[$slice_backup_hrow['key']] = $slice_backup_hrow;
    }
    // Status is always an icon and a word as well as a colour.
    $slice_backup_home_look = array(
        'ok'   => array('dashicons-yes-alt', __('OK', 'slice-backup'), 'ok'),
        'warn' => array('dashicons-warning', __('Suggestion', 'slice-backup'), 'warn'),
        'bad'  => array('dashicons-dismiss', __('Problem', 'slice-backup'), 'fail'),
        'none' => array('dashicons-info-outline', __('Not protected yet', 'slice-backup'), 'warn'),
    );
    $slice_backup_home_state = isset($slice_backup_home_look[$slice_backup_home['state']]) ? (string) $slice_backup_home['state'] : 'none';
    $slice_backup_last_row   = $slice_backup_home_rows['last_backup'] ?? array('status' => 'bad', 'text' => __('No backup has been made yet.', 'slice-backup'));
    $slice_backup_last_look  = $slice_backup_home_look[$slice_backup_last_row['status']] ?? $slice_backup_home_look['warn'];
    $slice_backup_fail_row   = $slice_backup_home_rows['failures'] ?? null;
    ?>
    <section class="slicebk-panel" id="slicebk-panel-home" role="tabpanel" aria-labelledby="slicebk-tab-home" hidden>
        <div class="slicebk-card slicebk-health slicebk-health--<?php echo esc_attr($slice_backup_home_state); ?>" id="slicebk-home-health">
            <div class="slicebk-health__head">
                <span class="slicebk-health__icon dashicons <?php echo esc_attr($slice_backup_home_look[$slice_backup_home_state][0]); ?>" aria-hidden="true"></span>
                <div>
                    <h2 class="slicebk-health__title" id="slicebk-home-headline"><?php echo esc_html((string) $slice_backup_home['headline']); ?></h2>
                    <p class="slicebk-health__summary" id="slicebk-home-summary"><?php echo esc_html((string) $slice_backup_home['summary']); ?></p>
                </div>
                <button type="button" class="button slicebk-home-details" data-go-tab="system" data-go-section="slicebk-health"><?php esc_html_e('Details', 'slice-backup'); ?></button>
            </div>
        </div>

        <ul class="slicebk-actions">
            <li>
                <button type="button" class="slicebk-action" data-go-tab="migrate">
                    <span class="dashicons dashicons-migrate" aria-hidden="true"></span>
                    <strong><?php esc_html_e('Migrate / Export', 'slice-backup'); ?></strong>
                    <span><?php esc_html_e('Take this site to another host, or copy a site here directly.', 'slice-backup'); ?></span>
                </button>
            </li>
            <li>
                <button type="button" class="slicebk-action" data-go-tab="import">
                    <span class="dashicons dashicons-download" aria-hidden="true"></span>
                    <strong><?php esc_html_e('Import / Restore', 'slice-backup'); ?></strong>
                    <span><?php esc_html_e('Put a backup onto this site. You review everything first.', 'slice-backup'); ?></span>
                </button>
            </li>
            <li>
                <button type="button" class="slicebk-action" data-go-tab="export" data-go-focus="slicebk-export-start">
                    <span class="dashicons dashicons-backup" aria-hidden="true"></span>
                    <strong><?php esc_html_e('Back up now', 'slice-backup'); ?></strong>
                    <span><?php esc_html_e('Create one file with your database and files.', 'slice-backup'); ?></span>
                </button>
            </li>
        </ul>

        <?php
        // Ticks come from what the server already knows; only "dismissed" and "downloaded" are kept in the browser.
        $slice_backup_tasks = array(
            'checks'   => array(empty($slice_backup_problems), __('Server checks passed', 'slice-backup'), __('Open the checks', 'slice-backup'), 'system', ''),
            'backup'   => array($slice_backup_home['state'] !== 'none', __('Create your first backup', 'slice-backup'), __('Create a backup', 'slice-backup'), 'export', ''),
            'offsite'  => array(($slice_backup_home_rows['storage']['status'] ?? '') === 'ok', __('Keep a copy somewhere else: download one, or add cloud storage', 'slice-backup'), __('Set up cloud storage', 'slice-backup'), 'settings', 'slicebk-set-cloud'),
            'schedule' => array(!empty($view['settings']['schedule']['enabled']), __('Turn on scheduled backups', 'slice-backup'), __('Set up a schedule', 'slice-backup'), 'settings', 'slicebk-set-schedule'),
        );
        ?>
        <div class="slicebk-card slicebk-checklist" id="slicebk-checklist">
            <div class="slicebk-flow__head">
                <h2 class="slicebk-card__title"><?php esc_html_e('Getting started', 'slice-backup'); ?> <span class="slicebk-muted slicebk-small" id="slicebk-checklist-count"></span></h2>
                <button type="button" class="button-link" id="slicebk-checklist-dismiss"><?php esc_html_e('Dismiss', 'slice-backup'); ?></button>
            </div>
            <ul class="slicebk-tasks">
                <?php foreach ($slice_backup_tasks as $slice_backup_key => $slice_backup_task) : ?>
                    <li data-task="<?php echo esc_attr($slice_backup_key); ?>" class="<?php echo $slice_backup_task[0] ? 'is-done' : ''; ?>">
                        <span class="dashicons <?php echo $slice_backup_task[0] ? 'dashicons-yes-alt' : 'dashicons-marker'; ?>" aria-hidden="true"></span>
                        <span class="slicebk-tasks__text">
                            <span class="screen-reader-text slicebk-tasks__state"><?php echo esc_html($slice_backup_task[0] ? __('Done:', 'slice-backup') : __('To do:', 'slice-backup')); ?></span>
                            <?php echo esc_html($slice_backup_task[1]); ?>
                        </span>
                        <button type="button" class="button-link slicebk-tasks__go" data-go-tab="<?php echo esc_attr($slice_backup_task[3]); ?>"<?php echo $slice_backup_task[4] !== '' ? ' data-go-section="' . esc_attr($slice_backup_task[4]) . '"' : ''; ?><?php echo $slice_backup_task[0] ? ' hidden' : ''; ?>><?php echo esc_html($slice_backup_task[2]); ?></button>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <p><button type="button" class="button-link" id="slicebk-checklist-show" hidden><?php esc_html_e('Show the getting-started checklist', 'slice-backup'); ?></button></p>

        <h2 class="slicebk-home-heading"><?php esc_html_e('What do you want to do?', 'slice-backup'); ?></h2>
        <ul class="slicebk-usecases">
            <?php
            $slice_backup_cases = array(
                'move'     => array(__('Move to a new host', 'slice-backup'), __('Back up here, then restore on the new server.', 'slice-backup'), 'dashicons-migrate'),
                'staging'  => array(__('Copy to staging', 'slice-backup'), __('Send this site to a staging site you have already set up.', 'slice-backup'), 'dashicons-admin-page'),
                'subsite'  => array(__('Extract a multisite subsite', 'slice-backup'), __('Turn one site of the network into a standalone backup.', 'slice-backup'), 'dashicons-networking'),
                'schedule' => array(__('Schedule backups', 'slice-backup'), __('Back up automatically and choose what to keep.', 'slice-backup'), 'dashicons-clock'),
                'restore'  => array(__('Restore my site', 'slice-backup'), __('Put a backup back, step by step.', 'slice-backup'), 'dashicons-backup'),
            );
            if (!$view['isMultisite']) {
                unset($slice_backup_cases['subsite']);
            }
            foreach ($slice_backup_cases as $slice_backup_key => $slice_backup_case) :
                ?>
                <li>
                    <button type="button" class="slicebk-usecase" data-flow="<?php echo esc_attr($slice_backup_key); ?>">
                        <span class="dashicons <?php echo esc_attr($slice_backup_case[2]); ?>" aria-hidden="true"></span>
                        <span>
                            <strong><?php echo esc_html($slice_backup_case[0]); ?></strong>
                            <span class="slicebk-block slicebk-muted"><?php echo esc_html($slice_backup_case[1]); ?></span>
                        </span>
                    </button>
                </li>
            <?php endforeach; ?>
        </ul>

        <div class="slicebk-tiles">
            <div class="slicebk-card slicebk-tile">
                <h2 class="slicebk-tile__title"><?php esc_html_e('Last backup', 'slice-backup'); ?></h2>
                <div id="slicebk-home-last">
                    <span class="slicebk-badge slicebk-badge--<?php echo esc_attr($slice_backup_last_look[2]); ?>"><?php echo esc_html($slice_backup_last_look[1]); ?></span>
                    <p class="slicebk-tile__value"><?php echo esc_html((string) $slice_backup_last_row['text']); ?></p>
                </div>
                <?php if ($slice_backup_fail_row !== null && $slice_backup_fail_row['status'] === 'bad') : ?>
                    <p class="slicebk-error-text"><?php echo esc_html((string) $slice_backup_fail_row['text']); ?></p>
                <?php endif; ?>
            </div>
            <div class="slicebk-card slicebk-tile">
                <h2 class="slicebk-tile__title"><?php esc_html_e('Next scheduled run', 'slice-backup'); ?></h2>
                <?php if ($view['nextRun']) : ?>
                    <p class="slicebk-tile__value">
                        <span class="slicebk-block"><?php
                        /* translators: %s: date and time. */
                        echo esc_html(sprintf(__('Site time: %s', 'slice-backup'), \SliceBackup\Plugin::siteTime((int) $view['nextRun'])));
                        ?></span>
                        <span class="slicebk-block" data-local-ts="<?php echo esc_attr((string) (int) $view['nextRun']); ?>"></span>
                    </p>
                <?php else : ?>
                    <p class="slicebk-tile__value"><?php esc_html_e('Not scheduled', 'slice-backup'); ?></p>
                    <button type="button" class="button-link" data-go-tab="settings" data-go-section="slicebk-set-schedule"><?php esc_html_e('Set up a schedule', 'slice-backup'); ?></button>
                <?php endif; ?>
            </div>
            <div class="slicebk-card slicebk-tile">
                <h2 class="slicebk-tile__title"><?php esc_html_e('Stored on this server', 'slice-backup'); ?></h2>
                <p class="slicebk-tile__value" id="slicebk-home-storage" role="status"><?php esc_html_e('Calculating…', 'slice-backup'); ?></p>
                <button type="button" class="button-link" data-go-tab="backups"><?php esc_html_e('See saved backups', 'slice-backup'); ?></button>
            </div>
        </div>
    </section>

    <!-- BACK UP -->
    <section class="slicebk-panel" id="slicebk-panel-export" role="tabpanel" aria-labelledby="slicebk-tab-export" hidden>
        <p class="slicebk-panel__intro"><?php esc_html_e('Create a single file with this site\'s database and files. You can encrypt it, send a copy to your own storage, or send it straight to another site.', 'slice-backup'); ?></p>
        <form id="slicebk-export-form" class="slicebk-layout" novalidate>
            <div class="slicebk-layout__main">
                <?php if ($view['isMultisite']) : ?>
                    <div class="slicebk-card">
                        <h2 class="slicebk-card__title"><?php esc_html_e('Which part of the network?', 'slice-backup'); ?></h2>
                        <fieldset class="slicebk-fieldset">
                            <legend class="screen-reader-text"><?php esc_html_e('Which part of the network?', 'slice-backup'); ?></legend>
                            <div class="slicebk-segmented">
                                <label><input type="radio" name="multisite_mode" value="entire_network" checked> <span><?php esc_html_e('Entire network', 'slice-backup'); ?></span></label>
                                <label><input type="radio" name="multisite_mode" value="subsite"> <span><?php esc_html_e('One site', 'slice-backup'); ?></span></label>
                            </div>
                        </fieldset>
                        <div id="slicebk-subsite-options" class="slicebk-stack" hidden>
                            <label class="slicebk-field">
                                <span class="slicebk-field__label"><?php esc_html_e('Site', 'slice-backup'); ?></span>
                                <select name="subsite_id" id="slicebk-subsite">
                                    <?php foreach ($view['subsites'] as $slice_backup_site) : ?>
                                        <option value="<?php echo esc_attr((string) $slice_backup_site['id']); ?>"><?php echo esc_html(sprintf('%s — %s', $slice_backup_site['name'] !== '' ? $slice_backup_site['name'] : '#' . $slice_backup_site['id'], $slice_backup_site['url'])); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="slicebk-check">
                                <input type="checkbox" name="convert_subsite_standalone" value="1" checked>
                                <span>
                                    <strong><?php esc_html_e('Convert to a standalone site', 'slice-backup'); ?></strong>
                                    <small><?php esc_html_e('Rename its tables so the backup can be restored on a normal, single WordPress site.', 'slice-backup'); ?></small>
                                </span>
                            </label>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="slicebk-card">
                    <h2 class="slicebk-card__title"><span class="slicebk-step">1</span><?php esc_html_e('What do you want to back up?', 'slice-backup'); ?></h2>
                    <fieldset class="slicebk-fieldset">
                    <legend class="screen-reader-text"><?php esc_html_e('Backup type', 'slice-backup'); ?></legend>
                    <div class="slicebk-presets">
                        <?php foreach ($slice_backup_basic_presets as $slice_backup_key => $slice_backup_preset) : ?>
                            <label class="slicebk-preset">
                                <input type="radio" name="export_type" value="<?php echo esc_attr($slice_backup_key); ?>" <?php checked($slice_backup_key, 'full'); ?>>
                                <span class="slicebk-preset__body">
                                    <span class="dashicons <?php echo esc_attr($slice_backup_preset['icon']); ?>" aria-hidden="true"></span>
                                    <strong><?php echo esc_html($slice_backup_preset['title']); ?></strong>
                                    <small><?php echo esc_html($slice_backup_preset['desc']); ?></small>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    </fieldset>

                    <p class="slicebk-callout slicebk-callout--info slicebk-small" id="slicebk-export-basic-note" aria-live="polite" hidden></p>

                    <div class="slicebk-adv">
                        <button type="button" class="button-link slicebk-adv__toggle" data-adv="export" aria-expanded="false" aria-controls="slicebk-adv-export">
                            <span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
                            <?php esc_html_e('Advanced options', 'slice-backup'); ?>
                        </button>
                        <p class="slicebk-muted slicebk-small slicebk-adv__hint"><?php esc_html_e('Encryption, cloud storage, choosing exactly what is included, and more backup types.', 'slice-backup'); ?></p>
                        <div class="slicebk-adv__body" id="slicebk-adv-export" hidden>

                    <h3 class="slicebk-subtitle"><?php esc_html_e('More backup types', 'slice-backup'); ?></h3>
                    <fieldset class="slicebk-fieldset">
                    <legend class="screen-reader-text"><?php esc_html_e('More backup types', 'slice-backup'); ?></legend>
                    <div class="slicebk-presets">
                        <?php foreach ($slice_backup_presets as $slice_backup_key => $slice_backup_preset) : ?>
                            <?php if (isset($slice_backup_basic_presets[$slice_backup_key])) : ?>
                                <?php continue; ?>
                            <?php endif; ?>
                            <label class="slicebk-preset">
                                <input type="radio" name="export_type" value="<?php echo esc_attr($slice_backup_key); ?>">
                                <span class="slicebk-preset__body">
                                    <span class="dashicons <?php echo esc_attr($slice_backup_preset['icon']); ?>" aria-hidden="true"></span>
                                    <strong><?php echo esc_html($slice_backup_preset['title']); ?></strong>
                                    <small><?php echo esc_html($slice_backup_preset['desc']); ?></small>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    </fieldset>

                    <details class="slicebk-details" id="slicebk-export-contents">
                        <summary><?php esc_html_e('Choose exactly what is included', 'slice-backup'); ?> <span class="slicebk-muted" id="slicebk-contents-count"></span></summary>
                        <fieldset class="slicebk-fieldset">
                        <legend class="screen-reader-text"><?php esc_html_e('Parts to include', 'slice-backup'); ?></legend>
                        <div class="slicebk-components">
                            <?php foreach ($slice_backup_components as $slice_backup_key => $slice_backup_component) : ?>
                                <label class="slicebk-component">
                                    <input type="checkbox" name="include_<?php echo esc_attr($slice_backup_key); ?>" value="1" data-component="<?php echo esc_attr($slice_backup_key); ?>">
                                    <span class="dashicons <?php echo esc_attr($slice_backup_component['icon']); ?>" aria-hidden="true"></span>
                                    <span class="slicebk-component__text">
                                        <strong><?php echo esc_html($slice_backup_component['label']); ?></strong>
                                        <small><?php echo esc_html($slice_backup_component['description']); ?></small>
                                    </span>
                                    <span class="screen-reader-text"><?php esc_html_e('Estimated size:', 'slice-backup'); ?></span>
                                    <span class="slicebk-component__size" data-size-for="<?php echo esc_attr($slice_backup_key); ?>">…</span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        </fieldset>
                    </details>

                    <details class="slicebk-details">
                        <summary><?php esc_html_e('Make the backup smaller (optional)', 'slice-backup'); ?></summary>
                        <div class="slicebk-stack">
                            <label class="slicebk-check"><input type="checkbox" name="exclude_spam" value="1" checked> <span><strong><?php esc_html_e('Skip spam and trashed comments', 'slice-backup'); ?></strong></span></label>
                            <label class="slicebk-check"><input type="checkbox" name="exclude_revisions" value="1"> <span><strong><?php esc_html_e('Skip post revisions and trashed posts', 'slice-backup'); ?></strong></span></label>
                            <label class="slicebk-check"><input type="checkbox" name="exclude_transients" value="1" checked> <span><strong><?php esc_html_e('Skip temporary cached data', 'slice-backup'); ?></strong><small><?php esc_html_e('Safe: WordPress rebuilds this cache automatically.', 'slice-backup'); ?></small></span></label>
                        </div>
                    </details>

                    <div class="slicebk-adv__section">
                    <h3 class="slicebk-subtitle"><?php esc_html_e('Protect and store (optional)', 'slice-backup'); ?></h3>
                    <div class="slicebk-stack">
                        <label class="slicebk-check slicebk-check--boxed">
                            <input type="checkbox" name="encrypt" value="1" id="slicebk-export-encrypt" <?php checked(!empty($view['settings']['encryption']['by_default'])); ?> <?php disabled(!$view['cryptoReady']); ?>>
                            <span>
                                <strong><span class="dashicons dashicons-lock" aria-hidden="true"></span> <?php esc_html_e('Encrypt with AES-256', 'slice-backup'); ?></strong>
                                <small><?php echo $view['cryptoReady'] ? esc_html__('Without the passphrase nobody can open the backup.', 'slice-backup') : esc_html__('Unavailable: this server lacks the PHP OpenSSL extension.', 'slice-backup'); ?></small>
                            </span>
                        </label>
                        <div class="slicebk-indent" id="slicebk-export-passphrase-row" hidden>
                            <?php if (!empty($view['settings']['encryption']['has_passphrase'])) : ?>
                                <p class="slicebk-muted slicebk-small"><span class="dashicons dashicons-yes" aria-hidden="true"></span> <?php esc_html_e('Uses your saved passphrase. Enter a different one below to override it for this backup.', 'slice-backup'); ?></p>
                            <?php endif; ?>
                            <label class="slicebk-field">
                                <span class="slicebk-field__label"><?php esc_html_e('Passphrase', 'slice-backup'); ?></span>
                                <input type="password" name="passphrase" autocomplete="new-password" minlength="8" aria-describedby="slicebk-export-passphrase-help" placeholder="<?php echo esc_attr(!empty($view['settings']['encryption']['has_passphrase']) ? __('Saved passphrase', 'slice-backup') : __('At least 8 characters', 'slice-backup')); ?>">
                                <small class="slicebk-field__help" id="slicebk-export-passphrase-help"><?php echo !empty($view['settings']['encryption']['has_passphrase']) ? esc_html__('Leave empty to use your saved passphrase. A new one must be at least 8 characters.', 'slice-backup') : esc_html__('At least 8 characters. Write it down: without it the backup cannot be restored.', 'slice-backup'); ?></small>
                            </label>
                        </div>

                        <label class="slicebk-check slicebk-check--boxed">
                            <input type="checkbox" name="upload" value="1" id="slicebk-export-upload" <?php checked($view['cloudReady'] && !empty($view['settings']['cloud']['auto_upload'])); ?> <?php disabled(!$view['cloudReady']); ?>>
                            <span>
                                <strong><span class="dashicons dashicons-cloud-upload" aria-hidden="true"></span> <?php esc_html_e('Upload to cloud storage', 'slice-backup'); ?></strong>
                                <small>
                                    <?php
                                    if ($view['cloudReady']) {
                                        echo esc_html(sprintf(
                                            /* translators: %s: destination, e.g. "Wasabi · my-bucket". */
                                            __('Sends a copy to %s. Large backups are uploaded in parts and resume after interruptions.', 'slice-backup'),
                                            $view['cloudLabel']
                                        ));
                                    } else {
                                        esc_html_e('Not set up yet.', 'slice-backup');
                                        echo ' <a href="#settings" data-go-tab="settings">' . esc_html__('Set up cloud storage', 'slice-backup') . '</a>';
                                    }
                                    ?>
                                </small>
                            </span>
                        </label>
                        <label class="slicebk-check slicebk-indent" id="slicebk-export-delete-row" hidden>
                            <input type="checkbox" name="delete_local" value="1" <?php checked(!empty($view['settings']['cloud']['delete_local'])); ?>>
                            <span><strong><?php esc_html_e('Delete the server copy after a successful upload', 'slice-backup'); ?></strong><small><?php esc_html_e('Only the copy in your cloud storage will remain.', 'slice-backup'); ?></small></span>
                        </label>

                    </div>
                    </div><!-- .slicebk-adv__section -->
                        </div><!-- #slicebk-adv-export -->
                    </div><!-- .slicebk-adv -->
                </div>
            </div>

            <aside class="slicebk-layout__side">
                <div class="slicebk-card slicebk-summary">
                    <h2 class="slicebk-card__title"><span class="slicebk-step">2</span><?php esc_html_e('Review and start', 'slice-backup'); ?></h2>
                    <ul class="slicebk-summary__list" id="slicebk-export-summary"></ul>
                    <p class="slicebk-summary__size" aria-live="polite">
                        <span><?php esc_html_e('Estimated size (before compression)', 'slice-backup'); ?></span>
                        <strong id="slicebk-export-estimate">…</strong>
                    </p>
                    <p id="slicebk-space-note" hidden></p>
                    <div class="slicebk-callout slicebk-callout--warning" id="slicebk-config-warning" hidden>
                        <span class="dashicons dashicons-lock" aria-hidden="true"></span>
                        <p><?php esc_html_e('Includes a short summary of wp-config.php: a few non-secret settings only, never authentication keys, salts or database credentials. Keep this backup private anyway.', 'slice-backup'); ?></p>
                    </div>
                    <p class="slicebk-muted slicebk-small"><?php esc_html_e('What happens next: the backup is built on this server in small steps, and you can leave this page while it runs. When it is done it is listed under Saved backups, and you can download it unless you chose to keep only the cloud copy.', 'slice-backup'); ?></p>
                    <p class="slicebk-error-text" id="slicebk-export-empty" hidden><?php esc_html_e('Select at least one item.', 'slice-backup'); ?></p>
                    <button type="submit" class="button button-primary button-hero slicebk-block" id="slicebk-export-start">
                        <span class="dashicons dashicons-backup" aria-hidden="true"></span> <?php esc_html_e('Create backup', 'slice-backup'); ?>
                    </button>
                </div>

                <div class="slicebk-card slicebk-result" id="slicebk-export-result" hidden tabindex="-1">
                    <span class="slicebk-result__icon dashicons dashicons-yes-alt" aria-hidden="true"></span>
                    <h2 class="slicebk-card__title"><?php esc_html_e('Backup ready', 'slice-backup'); ?></h2>
                    <p class="slicebk-result__file" id="slicebk-export-result-name"></p>
                    <p class="slicebk-muted" id="slicebk-export-result-size"></p>
                    <p class="slicebk-chips slicebk-chips--center" id="slicebk-export-result-badges"></p>
                    <a class="button button-primary slicebk-block" id="slicebk-export-download" href="#"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e('Download', 'slice-backup'); ?></a>
                    <p class="slicebk-muted slicebk-small"><?php esc_html_e('To move the site: install WordPress and this plugin on the new server, then upload this file under Restore.', 'slice-backup'); ?></p>
                </div>
            </aside>
        </form>
    </section>

    <!-- RESTORE -->
    <section class="slicebk-panel" id="slicebk-panel-import" role="tabpanel" aria-labelledby="slicebk-tab-import" hidden>
        <p class="slicebk-panel__intro"><?php esc_html_e('Put a backup back onto this site, or copy another site here.', 'slice-backup'); ?></p>
        <div class="slicebk-layout slicebk-layout--narrow">
            <div class="slicebk-layout__main">
                <details class="slicebk-details slicebk-card slicebk-before" open>
                    <summary><?php esc_html_e('Before you start: what a restore does', 'slice-backup'); ?></summary>
                    <dl class="slicebk-before__list">
                        <dt><?php esc_html_e('What you need', 'slice-backup'); ?></dt>
                        <dd><?php esc_html_e('A backup file made by Slice Backup, and its passphrase if it is encrypted. This server needs free space for the backup and its unpacked contents, about twice its size.', 'slice-backup'); ?></dd>
                        <dt><?php esc_html_e('What happens', 'slice-backup'); ?></dt>
                        <dd><?php esc_html_e('This site\'s database, plugins and themes stay as they are until the final switch-over, and the ones replaced are kept for 7 days so you can undo the restore. Media, must-use plugins, translations, WordPress core and server config files are copied straight into place and are not covered by undo. WordPress core and server config files are restored only if you tick them.', 'slice-backup'); ?></dd>
                        <dt><?php esc_html_e('Afterwards', 'slice-backup'); ?></dt>
                        <dd><?php esc_html_e('If you restore the database, this site\'s users are replaced: you will be logged out, and you log in with an account from the backup.', 'slice-backup'); ?></dd>
                    </dl>
                </details>

                <div class="slicebk-card">
                    <h2 class="slicebk-card__title"><span class="slicebk-step">1</span><?php esc_html_e('Choose a backup', 'slice-backup'); ?></h2>
                    <div class="slicebk-segmented" id="slicebk-source-switch" role="group" aria-label="<?php esc_attr_e('Where the backup comes from', 'slice-backup'); ?>">
                        <button type="button" class="is-active" data-source="upload" aria-pressed="true"><?php esc_html_e('Upload a file', 'slice-backup'); ?></button>
                        <button type="button" data-source="saved" aria-pressed="false"><?php esc_html_e('Use a saved backup', 'slice-backup'); ?></button>
                        <button type="button" class="slicebk-adv-only" data-source="cloud" aria-pressed="false" hidden><?php esc_html_e('From cloud storage', 'slice-backup'); ?></button>
                        <button type="button" class="slicebk-adv-only" data-source="link" aria-pressed="false" hidden><?php esc_html_e('From a link', 'slice-backup'); ?></button>
                    </div>

                    <div class="slicebk-adv slicebk-adv--inline">
                        <button type="button" class="button-link slicebk-adv__toggle" data-adv="import" aria-expanded="false" aria-controls="slicebk-source-switch slicebk-restore-adv">
                            <span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
                            <?php esc_html_e('Advanced options', 'slice-backup'); ?>
                        </button>
                        <p class="slicebk-muted slicebk-small slicebk-adv__hint"><?php esc_html_e('Restore from cloud storage or a link, change the site addresses, or choose exactly which parts to restore.', 'slice-backup'); ?></p>
                    </div>

                    <div id="slicebk-source-link" hidden>
                        <p class="slicebk-muted"><?php esc_html_e('Paste a "share" link to a backup file in Google Drive, OneDrive, SharePoint, or Dropbox. Sharing must be set to "Anyone with the link".', 'slice-backup'); ?></p>
                        <label class="slicebk-field">
                            <span class="slicebk-field__label"><?php esc_html_e('Link to the backup file', 'slice-backup'); ?></span>
                            <input type="url" id="slicebk-link-url" class="regular-text" spellcheck="false" autocomplete="off" placeholder="https://drive.google.com/file/d/…">
                        </label>
                        <div class="slicebk-inline">
                            <button type="button" class="button button-primary" id="slicebk-link-start"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e('Fetch from this link', 'slice-backup'); ?></button>
                            <span class="slicebk-test-result" id="slicebk-link-result" role="status"></span>
                        </div>
                        <p class="slicebk-muted slicebk-small"><?php esc_html_e('The file is downloaded straight to this server. You then choose what to restore below.', 'slice-backup'); ?></p>
                    </div>

                    <div id="slicebk-source-upload">
                        <label class="slicebk-dropzone" id="slicebk-dropzone" for="slicebk-file">
                            <span class="dashicons dashicons-cloud-upload" aria-hidden="true"></span>
                            <strong><?php esc_html_e('Drop a backup file here or click to browse', 'slice-backup'); ?></strong>
                            <small><?php esc_html_e('.zip or .slicebk files made by Slice Backup, of any size; large files are uploaded in pieces.', 'slice-backup'); ?></small>
                            <input type="file" id="slicebk-file" accept=".zip,.slicebk,application/zip" class="screen-reader-text">
                        </label>
                        <div class="slicebk-progress" id="slicebk-upload-progress" hidden>
                            <div class="slicebk-progress__bar" role="progressbar" aria-label="<?php esc_attr_e('Upload progress', 'slice-backup'); ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span id="slicebk-upload-bar"></span></div>
                            <div class="slicebk-progress__row">
                                <p class="slicebk-progress__text" id="slicebk-upload-text"></p>
                                <button type="button" class="button-link slicebk-link-danger" id="slicebk-upload-cancel"><?php esc_html_e('Cancel', 'slice-backup'); ?></button>
                            </div>
                        </div>
                    </div>

                    <div id="slicebk-source-saved" hidden>
                        <label class="slicebk-field">
                            <span class="slicebk-field__label"><?php esc_html_e('Saved backup', 'slice-backup'); ?></span>
                            <select id="slicebk-saved-select">
                                <option value=""><?php esc_html_e('Select a backup…', 'slice-backup'); ?></option>
                            </select>
                        </label>
                        <p class="slicebk-muted" id="slicebk-saved-empty" hidden>
                            <?php esc_html_e('No saved backups on this server yet.', 'slice-backup'); ?>
                            <a href="#export" data-go-tab="export"><?php esc_html_e('Create a backup', 'slice-backup'); ?></a>
                        </p>
                    </div>

                    <div id="slicebk-source-cloud" hidden>
                        <?php if ($view['cloudReady']) : ?>
                            <label class="slicebk-field">
                                <span class="slicebk-field__label"><?php esc_html_e('Backup in cloud storage', 'slice-backup'); ?></span>
                                <select id="slicebk-cloud-select">
                                    <option value=""><?php esc_html_e('Loading…', 'slice-backup'); ?></option>
                                </select>
                            </label>
                            <button type="button" class="button" id="slicebk-cloud-fetch" disabled><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e('Download to this server', 'slice-backup'); ?></button>
                        <?php else : ?>
                            <p class="slicebk-muted"><?php esc_html_e('Cloud storage is not set up.', 'slice-backup'); ?> <a href="#settings" data-go-tab="settings"><?php esc_html_e('Set it up', 'slice-backup'); ?></a></p>
                        <?php endif; ?>
                    </div>

                    <div id="slicebk-unlock" class="slicebk-unlock" hidden>
                        <span class="dashicons dashicons-lock" aria-hidden="true"></span>
                        <div class="slicebk-unlock__body">
                            <strong><?php esc_html_e('This backup is encrypted', 'slice-backup'); ?></strong>
                            <p class="slicebk-muted slicebk-small" id="slicebk-unlock-error"><?php esc_html_e('Enter the passphrase that was used to create it.', 'slice-backup'); ?></p>
                            <div class="slicebk-inline">
                                <label class="screen-reader-text" for="slicebk-unlock-pass"><?php esc_html_e('Passphrase', 'slice-backup'); ?></label>
                                <input type="password" id="slicebk-unlock-pass" autocomplete="off" placeholder="<?php esc_attr_e('Passphrase', 'slice-backup'); ?>">
                                <button type="button" class="button button-primary" id="slicebk-unlock-btn"><?php esc_html_e('Unlock', 'slice-backup'); ?></button>
                            </div>
                        </div>
                    </div>

                    <div id="slicebk-bundle-details" class="slicebk-bundle-details" hidden></div>
                </div>

                <form id="slicebk-restore-form" novalidate hidden>
                    <div id="slicebk-restore-adv" class="slicebk-adv-only" hidden>
                    <div class="slicebk-card">
                        <h2 class="slicebk-card__title"><?php esc_html_e('Addresses', 'slice-backup'); ?></h2>
                        <p class="slicebk-muted"><?php esc_html_e('Links in the database that point to the old address are changed to the new one. Both are filled in from the backup and this site; change them only if they are wrong.', 'slice-backup'); ?></p>
                        <details class="slicebk-details slicebk-details--minor">
                            <summary><?php esc_html_e('Technical details', 'slice-backup'); ?></summary>
                            <p class="slicebk-muted slicebk-small"><?php esc_html_e('Serialized data keeps working, and JSON-escaped addresses and both the http:// and https:// versions of the old address are updated too.', 'slice-backup'); ?></p>
                        </details>
                        <div class="slicebk-url-row">
                            <label class="slicebk-field">
                                <span class="slicebk-field__label"><?php esc_html_e('Old address', 'slice-backup'); ?></span>
                                <input type="url" name="old_url" id="slicebk-old-url" class="regular-text" placeholder="https://old-site.example">
                            </label>
                            <span class="dashicons dashicons-arrow-right-alt slicebk-url-row__arrow" aria-hidden="true"></span>
                            <label class="slicebk-field">
                                <span class="slicebk-field__label"><?php esc_html_e('New address', 'slice-backup'); ?></span>
                                <input type="url" name="new_url" id="slicebk-new-url" class="regular-text" value="<?php echo esc_attr(untrailingslashit($view['siteUrl'])); ?>">
                            </label>
                        </div>
                        <?php if ($view['isMultisite']) : ?>
                            <div class="slicebk-url-row" id="slicebk-network-fields" hidden>
                                <label class="slicebk-field">
                                    <span class="slicebk-field__label"><?php esc_html_e('Old network domain', 'slice-backup'); ?></span>
                                    <input type="text" name="old_network_domain" id="slicebk-old-domain" class="regular-text">
                                </label>
                                <span class="dashicons dashicons-arrow-right-alt slicebk-url-row__arrow" aria-hidden="true"></span>
                                <label class="slicebk-field">
                                    <span class="slicebk-field__label"><?php esc_html_e('New network domain', 'slice-backup'); ?></span>
                                    <input type="text" name="new_network_domain" id="slicebk-new-domain" class="regular-text" value="<?php echo esc_attr(defined('DOMAIN_CURRENT_SITE') ? DOMAIN_CURRENT_SITE : ''); ?>">
                                </label>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="slicebk-card">
                        <h2 class="slicebk-card__title"><?php esc_html_e('What to restore', 'slice-backup'); ?></h2>
                        <fieldset class="slicebk-fieldset">
                        <legend class="screen-reader-text"><?php esc_html_e('Parts to restore', 'slice-backup'); ?></legend>
                        <div class="slicebk-components slicebk-components--compact">
                            <?php foreach ($slice_backup_components as $slice_backup_key => $slice_backup_component) : ?>
                                <label class="slicebk-component">
                                    <input type="checkbox" name="restore_<?php echo esc_attr($slice_backup_key); ?>" value="1" data-restore="<?php echo esc_attr($slice_backup_key); ?>">
                                    <span class="dashicons <?php echo esc_attr($slice_backup_component['icon']); ?>" aria-hidden="true"></span>
                                    <span class="slicebk-component__text">
                                        <strong><?php echo esc_html($slice_backup_component['label']); ?></strong>
                                        <small class="slicebk-component__missing"><?php esc_html_e('Not in this backup', 'slice-backup'); ?></small>
                                        <small class="slicebk-component__locked"></small>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        </fieldset>
                        <label class="slicebk-check slicebk-check--boxed">
                            <input type="checkbox" name="isolate_conflicts" value="1">
                            <span>
                                <strong><?php esc_html_e('Deactivate incompatible restored plugins and switch away from an incompatible restored theme', 'slice-backup'); ?></strong>
                                <small>
                                    <?php
                                    echo esc_html(
                                        sprintf(
                                            /* translators: %s: PHP version. */
                                            __('Off by default. If you tick this, restored plugins that cannot run on PHP %s are deactivated (their files are kept), and an active restored theme that cannot run is replaced by another theme that is already installed. Nothing is downloaded. If you leave it off, nothing is changed: incompatible plugins and themes are listed in the restore report, and WordPress recovery mode pauses any that cause a fatal error.', 'slice-backup'),
                                            PHP_VERSION
                                        )
                                    );
                                    ?>
                                </small>
                            </span>
                        </label>
                        <label class="slicebk-check slicebk-check--boxed">
                            <input type="checkbox" name="allow_damaged" value="1">
                            <span>
                                <strong><?php esc_html_e('Restore even if the backup looks damaged', 'slice-backup'); ?></strong>
                                <small><?php esc_html_e('Off by default. A backup that failed its check, no longer matches its checksum, or whose database cannot be imported completely is normally refused before anything on the live site is changed. If you tick this, the restore goes ahead anyway; the site may stop working, and "Undo this restore" needs a working site.', 'slice-backup'); ?></small>
                            </span>
                        </label>
                    </div>
                    </div><!-- #slicebk-restore-adv -->

                    <div class="slicebk-card slicebk-card--danger">
                        <h2 class="slicebk-card__title"><span class="slicebk-step">2</span><?php esc_html_e('Restore', 'slice-backup'); ?></h2>
                        <p class="slicebk-callout slicebk-callout--info slicebk-small" id="slicebk-restore-basic-note"></p>
                        <ul class="slicebk-list">
                            <li><?php esc_html_e('The database, plugins and themes can be undone for 7 days with "Undo this restore". Media, must-use plugins, translations, WordPress core and server config files are copied straight into place and cannot be undone, so back up this site first if you may need them.', 'slice-backup'); ?></li>
                            <li><?php esc_html_e('Restoring the database replaces all users. Afterwards, log in with an account from the backup.', 'slice-backup'); ?></li>
                        </ul>
                        <label class="slicebk-check">
                            <input type="checkbox" id="slicebk-restore-confirm">
                            <span><strong><?php
                            /* translators: %s: this site's host name. */
                            echo esc_html(sprintf(__('I understand this overwrites %s', 'slice-backup'), (string) wp_parse_url($view['siteUrl'], PHP_URL_HOST)));
                            ?></strong></span>
                        </label>
                        <button type="submit" class="button button-primary button-hero slicebk-button-danger" id="slicebk-restore-start" aria-describedby="slicebk-restore-start-help" disabled>
                            <span class="dashicons dashicons-update" aria-hidden="true"></span> <?php esc_html_e('Restore now', 'slice-backup'); ?>
                        </button>
                        <p class="slicebk-muted slicebk-small" id="slicebk-restore-start-help"><?php esc_html_e('Tick the box above and choose at least one part to restore to enable this button. You are asked to confirm once more before anything changes.', 'slice-backup'); ?></p>
                    </div>
                </form>

                <div id="slicebk-rollback-banner" class="slicebk-card slicebk-callout slicebk-callout--info" <?php echo empty($view['rollback']) ? 'hidden' : ''; ?>>
                    <span class="dashicons dashicons-backup" aria-hidden="true"></span>
                    <div class="slicebk-rollback-body">
                        <p id="slicebk-rollback-text">
                            <?php if (!empty($view['rollback'])) : ?>
                                <?php
                                printf(
                                    /* translators: 1: date, 2: number of tables, 3: number of folders. */
                                    esc_html__('A safety copy from the restore on %1$s is available (%2$d database tables, %3$d plugin/theme folders).', 'slice-backup'),
                                    esc_html($view['rollback']['when']),
                                    (int) $view['rollback']['tables'],
                                    (int) $view['rollback']['folders']
                                );
                                ?>
                            <?php endif; ?>
                        </p>
                        <p class="slicebk-muted slicebk-small"><?php esc_html_e('Safety copies are deleted automatically 7 days after the restore.', 'slice-backup'); ?></p>
                        <div class="slicebk-inline">
                            <button type="button" class="button button-primary" id="slicebk-rollback-undo"><?php esc_html_e('Undo this restore', 'slice-backup'); ?></button>
                            <button type="button" class="button" id="slicebk-rollback-discard"><?php esc_html_e('Delete safety copy', 'slice-backup'); ?></button>
                        </div>
                    </div>
                </div>

                <div id="slicebk-restore-result" hidden tabindex="-1"></div>

                <?php if ($view['hasReport']) : ?>
                    <details class="slicebk-details slicebk-card" id="slicebk-last-report">
                        <summary><?php esc_html_e('Report from the last restore (what was changed, and any warnings)', 'slice-backup'); ?></summary>
                        <div id="slicebk-last-report-body"><p class="slicebk-muted"><?php esc_html_e('Loading…', 'slice-backup'); ?></p></div>
                    </details>
                <?php endif; ?>

                <?php
                $slice_backup_uc = is_array($view['urlCheck']) ? $view['urlCheck'] : null;
                if ($slice_backup_uc !== null) :
                    $slice_backup_cn  = (array) $slice_backup_uc['counts'];
                    $slice_backup_cd  = array(
                        'scheme' => __('the protocol (http/https)', 'slice-backup'),
                        'host'   => __('the domain', 'slice-backup'),
                        'www'    => __('the www prefix', 'slice-backup'),
                        'port'   => __('the port', 'slice-backup'),
                        'path'   => __('the folder the site lives in', 'slice-backup'),
                    );
                    $slice_backup_cc  = array();
                    foreach ((array) $slice_backup_uc['change']['codes'] as $slice_backup_code) {
                        $slice_backup_cc[] = $slice_backup_cd[$slice_backup_code];
                    }
                    $slice_backup_sets = array(
                        'moved'      => __('Have a new address', 'slice-backup'),
                        'suggested'  => __('May match something else (review)', 'slice-backup'),
                        'unresolved' => __('Not found on this site', 'slice-backup'),
                    );
                    ?>
                    <details class="slicebk-details slicebk-card" id="slicebk-url-check" open>
                        <summary><?php esc_html_e('Address check: the backup\'s web addresses compared with this site', 'slice-backup'); ?></summary>
                        <p>
                            <?php
                            echo esc_html(
                                sprintf(
                                    /* translators: 1: addresses compared, 2: same, 3: new address, 4: review, 5: not found. */
                                    __('%1$s addresses from the backup were compared: %2$s unchanged, %3$s with a new address, %4$s to review, %5$s not found.', 'slice-backup'),
                                    number_format_i18n((int) $slice_backup_cn['total']),
                                    number_format_i18n((int) $slice_backup_cn['same']),
                                    number_format_i18n((int) $slice_backup_cn['moved']),
                                    number_format_i18n((int) $slice_backup_cn['suggested']),
                                    number_format_i18n((int) $slice_backup_cn['unresolved'])
                                )
                            );
                            ?>
                        </p>
                        <?php if (!empty($slice_backup_cc)) : ?>
                            <p class="slicebk-muted">
                                <?php
                                echo esc_html(
                                    sprintf(
                                        /* translators: 1: old address, 2: new address, 3: what changed. */
                                        __('The site moved from %1$s to %2$s (changed: %3$s).', 'slice-backup'),
                                        (string) $slice_backup_uc['change']['oldBase'],
                                        (string) $slice_backup_uc['change']['newBase'],
                                        implode(', ', $slice_backup_cc)
                                    )
                                );
                                ?>
                            </p>
                        <?php endif; ?>
                        <?php if (!empty($slice_backup_uc['truncated']) || !empty($slice_backup_uc['listCut'])) : ?>
                            <p class="slicebk-muted"><?php esc_html_e('The list was cut because the site has a very large number of addresses, so some may not have been checked or listed.', 'slice-backup'); ?></p>
                        <?php endif; ?>
                        <p>
                            <a class="button" href="<?php echo esc_url(add_query_arg(array('action' => 'slice_backup_urlcheck_csv', 'nonce' => wp_create_nonce('slice_backup_download')), admin_url('admin-ajax.php'))); ?>"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e('Download the full list (CSV)', 'slice-backup'); ?></a>
                        </p>
                        <?php foreach ($slice_backup_sets as $slice_backup_class => $slice_backup_title) : ?>
                            <?php $slice_backup_list = \SliceBackup\UrlCheck::rows((string) $slice_backup_uc['bundle'], $slice_backup_class, 50); ?>
                            <?php if (!empty($slice_backup_list)) : ?>
                                <h3 class="slicebk-subtitle"><?php echo esc_html($slice_backup_title . ' (' . number_format_i18n((int) $slice_backup_cn[$slice_backup_class]) . ')'); ?></h3>
                                <table class="widefat striped slicebk-table">
                                    <thead><tr>
                                        <th><?php esc_html_e('Type', 'slice-backup'); ?></th>
                                        <th><?php esc_html_e('Old address', 'slice-backup'); ?></th>
                                        <th><?php esc_html_e('Address now', 'slice-backup'); ?></th>
                                    </tr></thead>
                                    <tbody>
                                        <?php foreach ($slice_backup_list as $slice_backup_row) : ?>
                                            <tr>
                                                <td><?php echo esc_html($slice_backup_row['t']); ?></td>
                                                <td><code><?php echo esc_html($slice_backup_row['p']); ?></code></td>
                                                <td><?php echo $slice_backup_row['n'] !== '' ? '<code>' . esc_html($slice_backup_row['n']) . '</code>' : esc_html($slice_backup_row['r']); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <?php if (count($slice_backup_list) < (int) $slice_backup_cn[$slice_backup_class]) : ?>
                                    <p class="slicebk-muted"><?php esc_html_e('Only the first 50 are shown here. The CSV has the full list.', 'slice-backup'); ?></p>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </details>
                <?php endif; ?>

                <details class="slicebk-details slicebk-card" id="slicebk-redirects">
                    <summary><?php esc_html_e('Redirects after moving a site (optional)', 'slice-backup'); ?></summary>
                    <p class="slicebk-muted"><?php esc_html_e('Sends visitors who use an old address to the same page on this site, with a permanent (301) redirect. It only works for requests that reach this site: an old domain that is pointed at this server, an old folder, or pages whose address changed. If the old domain stays on the old server, set the redirect up there.', 'slice-backup'); ?></p>
                    <div id="slicebk-redirects-body"></div>
                </details>
            </div>
        </div>
    </section>

    <!-- BACKUPS -->
    <section class="slicebk-panel" id="slicebk-panel-backups" role="tabpanel" aria-labelledby="slicebk-tab-backups" hidden>
        <p class="slicebk-panel__intro"><?php esc_html_e('Backups kept on this server and in your cloud storage. Download, restore, copy to cloud storage or delete them here.', 'slice-backup'); ?></p>
        <div class="slicebk-card">
            <div class="slicebk-toolbar">
                <div>
                    <h2 class="slicebk-card__title"><?php esc_html_e('Saved backups', 'slice-backup'); ?></h2>
                    <p class="slicebk-muted" id="slicebk-backups-meta"></p>
                </div>
                <div class="slicebk-toolbar__actions">
                    <label class="screen-reader-text" for="slicebk-backups-search"><?php esc_html_e('Search backups', 'slice-backup'); ?></label>
                    <input type="search" id="slicebk-backups-search" placeholder="<?php esc_attr_e('Search…', 'slice-backup'); ?>">
                    <button type="button" class="button" id="slicebk-backups-refresh"><span class="dashicons dashicons-update" aria-hidden="true"></span> <?php esc_html_e('Refresh', 'slice-backup'); ?></button>
                </div>
            </div>

            <div id="slicebk-backups-loading" class="slicebk-loading"><span class="spinner is-active"></span> <?php esc_html_e('Loading backups…', 'slice-backup'); ?></div>

            <div class="slicebk-table-wrap">
                <table class="slicebk-table" id="slicebk-backups-table" hidden>
                    <thead>
                        <tr>
                            <th scope="col"><?php esc_html_e('Backup', 'slice-backup'); ?></th>
                            <th scope="col"><?php esc_html_e('Contents', 'slice-backup'); ?></th>
                            <th scope="col" class="slicebk-num"><?php esc_html_e('Size', 'slice-backup'); ?></th>
                            <th scope="col"><?php esc_html_e('Created', 'slice-backup'); ?></th>
                            <th scope="col"><?php esc_html_e('Stored on', 'slice-backup'); ?></th>
                            <th scope="col" class="slicebk-actions-col"><span class="screen-reader-text"><?php esc_html_e('Actions', 'slice-backup'); ?></span></th>
                        </tr>
                    </thead>
                    <tbody id="slicebk-backups-body"></tbody>
                </table>
            </div>

            <div class="slicebk-empty" id="slicebk-backups-empty" hidden>
                <span class="dashicons dashicons-portfolio" aria-hidden="true"></span>
                <h3 id="slicebk-backups-empty-title"><?php esc_html_e('No backups yet', 'slice-backup'); ?></h3>
                <p class="slicebk-muted"><?php esc_html_e('Backups you create or upload appear here. Start with a backup of this site, or upload one made on another site.', 'slice-backup'); ?></p>
                <button type="button" class="button button-primary" data-go-tab="export"><?php esc_html_e('Create a backup', 'slice-backup'); ?></button>
                <button type="button" class="button" data-go-tab="import" data-go-source="upload"><?php esc_html_e('Upload a backup file', 'slice-backup'); ?></button>
            </div>
        </div>
    </section>

    <!-- MIGRATION -->
    <section class="slicebk-panel" id="slicebk-panel-migrate" role="tabpanel" aria-labelledby="slicebk-tab-migrate" hidden>
        <?php
        $slice_backup_s        = $view['settings'];
        $slice_backup_datetime = (string) get_option('date_format') . ' ' . (string) get_option('time_format');
        ?>
        <p class="slicebk-panel__intro"><?php esc_html_e('Move a site: with a backup file, or directly from one site to another.', 'slice-backup'); ?></p>
        <div class="slicebk-layout slicebk-layout--narrow">
        <div class="slicebk-layout__main">

        <div class="slicebk-card">
            <h2 class="slicebk-card__title"><span class="dashicons dashicons-media-archive" aria-hidden="true"></span><?php esc_html_e('Move with a backup file', 'slice-backup'); ?></h2>
            <p class="slicebk-muted"><?php esc_html_e('Works everywhere. Create and download a backup on the old site, then upload it on the new one. You review everything before anything changes.', 'slice-backup'); ?></p>
            <p class="slicebk-buttons">
                <button type="button" class="button button-primary" data-go-tab="export" data-go-focus="slicebk-export-start"><?php esc_html_e('Export this site', 'slice-backup'); ?></button>
                <button type="button" class="button" data-go-tab="import" data-go-source="upload"><?php esc_html_e('Import a backup file', 'slice-backup'); ?></button>
                <button type="button" class="button" data-go-tab="import" data-go-source="link"><?php esc_html_e('Import from a link', 'slice-backup'); ?></button>
            </p>
        </div>

        <h2 class="slicebk-home-heading"><?php esc_html_e('Or move directly between two sites', 'slice-backup'); ?></h2>
        <p class="slicebk-muted"><?php esc_html_e('Both sites need this plugin. Create a transfer key on one, then paste it on the other: to send this site, the key comes from the other site; to let the other site send or fetch, create the key here.', 'slice-backup'); ?></p>

        <div class="slicebk-card slicebk-settings" id="slicebk-set-peer">
            <h2 class="slicebk-card__title"><span class="dashicons dashicons-admin-network" aria-hidden="true"></span><?php esc_html_e('This site\'s transfer key', 'slice-backup'); ?></h2>
            <p class="slicebk-muted"><?php esc_html_e('Needed only when the other site connects to this one, to send its backup here or to fetch one from here.', 'slice-backup'); ?></p>

            <p id="slicebk-peer-status">
                <?php if (!empty($slice_backup_s['peer']['has_key'])) : ?>
                    <span class="slicebk-badge slicebk-badge--warn"><?php esc_html_e('Active', 'slice-backup'); ?></span>
                    <?php
                    echo esc_html(sprintf(
                        /* translators: %s: date and time. */
                        __('A transfer key is active until %s.', 'slice-backup'),
                        wp_date($slice_backup_datetime, (int) $slice_backup_s['peer']['expires'])
                    ));
                    ?>
                <?php else : ?>
                    <span class="slicebk-badge slicebk-badge--info"><?php esc_html_e('Off', 'slice-backup'); ?></span>
                    <?php esc_html_e('No transfer key. Other sites cannot connect.', 'slice-backup'); ?>
                <?php endif; ?>
            </p>

            <div class="slicebk-callout slicebk-callout--warning"><span class="dashicons dashicons-warning" aria-hidden="true"></span><p><?php esc_html_e('Anyone with the key can overwrite this site or copy it. Share it only with yourself, and revoke it when the transfer is done.', 'slice-backup'); ?></p></div>

            <div class="slicebk-inline">
                <label class="screen-reader-text" for="slicebk-peer-hours"><?php esc_html_e('Key valid for', 'slice-backup'); ?></label>
                <select id="slicebk-peer-hours">
                    <option value="1" selected><?php esc_html_e('Valid for 1 hour', 'slice-backup'); ?></option>
                    <option value="24"><?php esc_html_e('Valid for 24 hours', 'slice-backup'); ?></option>
                    <option value="72"><?php esc_html_e('Valid for 3 days', 'slice-backup'); ?></option>
                    <option value="168"><?php esc_html_e('Valid for 7 days', 'slice-backup'); ?></option>
                </select>
                <button type="button" class="button button-primary" id="slicebk-peer-generate"><?php esc_html_e('Create transfer key', 'slice-backup'); ?></button>
                <button type="button" class="button slicebk-button-ghost-danger" id="slicebk-peer-revoke" <?php disabled(empty($slice_backup_s['peer']['has_key'])); ?>><?php esc_html_e('Revoke key', 'slice-backup'); ?></button>
            </div>
            <div class="slicebk-field slicebk-peer-key" id="slicebk-peer-key-row" hidden>
                <span class="slicebk-field__label"><?php esc_html_e('Transfer key (shown once — copy it now)', 'slice-backup'); ?></span>
                <textarea id="slicebk-peer-key" rows="3" class="slicebk-key-input" readonly></textarea>
                <p><button type="button" class="button" id="slicebk-peer-copy"><span class="dashicons dashicons-clipboard" aria-hidden="true"></span> <?php esc_html_e('Copy key', 'slice-backup'); ?></button></p>
            </div>
        </div>

        <div class="slicebk-card" id="slicebk-migrate-send">
            <h2 class="slicebk-card__title"><span class="dashicons dashicons-randomize" aria-hidden="true"></span><?php esc_html_e('Send this site to another site', 'slice-backup'); ?></h2>
            <p class="slicebk-muted"><?php esc_html_e('Moves the site without downloading anything. On the other site, install this plugin and create a transfer key on its Migration tab.', 'slice-backup'); ?></p>
            <div class="slicebk-stack">
                <label class="slicebk-field">
                    <span class="slicebk-field__label"><?php esc_html_e('Transfer key of the other site', 'slice-backup'); ?></span>
                    <textarea id="slicebk-push-key" rows="3" class="slicebk-key-input" spellcheck="false" autocomplete="off" placeholder="slicebk1.…"></textarea>
                </label>
                <div class="slicebk-inline">
                    <button type="button" class="button" id="slicebk-push-check"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php esc_html_e('Check key', 'slice-backup'); ?></button>
                    <span class="slicebk-test-result" id="slicebk-push-check-result" role="status"></span>
                </div>
                <label class="slicebk-check">
                    <input type="checkbox" id="slicebk-push-restore" checked>
                    <span>
                        <strong><?php esc_html_e('Restore it on the other site when it arrives', 'slice-backup'); ?></strong>
                        <small><?php esc_html_e('Overwrites the other site with this one and updates its addresses. Server config files and WordPress core are never applied automatically.', 'slice-backup'); ?></small>
                    </span>
                </label>
                <p class="slicebk-callout slicebk-callout--info slicebk-small" id="slicebk-push-summary" aria-live="polite"></p>
                <div class="slicebk-inline">
                    <button type="button" class="button button-primary" id="slicebk-push-start"><span class="dashicons dashicons-randomize" aria-hidden="true"></span> <?php esc_html_e('Send to the other site', 'slice-backup'); ?></button>
                    <button type="button" class="button-link" data-go-tab="export"><?php esc_html_e('Change what is sent on the Back up tab', 'slice-backup'); ?></button>
                </div>
            </div>
        </div>

        <div class="slicebk-card">
            <h2 class="slicebk-card__title"><span class="dashicons dashicons-download" aria-hidden="true"></span><?php esc_html_e('Fetch another site to this one', 'slice-backup'); ?></h2>
                        <p class="slicebk-muted"><?php esc_html_e('Copies another WordPress site to this one. On the other site, install this plugin, create a transfer key on its Migration tab, and paste it here.', 'slice-backup'); ?></p>
                        <label class="slicebk-field">
                            <span class="slicebk-field__label"><?php esc_html_e('Transfer key of the other site', 'slice-backup'); ?></span>
                            <textarea id="slicebk-pull-key" rows="3" class="slicebk-key-input" spellcheck="false" autocomplete="off" placeholder="slicebk1.…"></textarea>
                        </label>
                        <label class="slicebk-field">
                            <span class="slicebk-field__label"><?php esc_html_e('What to copy', 'slice-backup'); ?></span>
                            <select id="slicebk-pull-preset">
                                <?php foreach ($slice_backup_presets as $slice_backup_key => $slice_backup_preset) : ?>
                                    <?php if (!in_array($slice_backup_key, array('custom', 'turnkey_full'), true)) : ?>
                                        <option value="<?php echo esc_attr($slice_backup_key); ?>"><?php echo esc_html($slice_backup_preset['title']); ?></option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <div class="slicebk-inline">
                            <button type="button" class="button button-primary" id="slicebk-pull-start"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e('Fetch from the other site', 'slice-backup'); ?></button>
                            <span class="slicebk-test-result" id="slicebk-pull-result" role="status"></span>
                        </div>
                        <p class="slicebk-muted slicebk-small"><?php esc_html_e('The backup is created on the other site and downloaded here. You then choose what to restore on the Restore tab.', 'slice-backup'); ?></p>
        </div>

        </div>
        </div>
    </section>

    <!-- SETTINGS -->
    <section class="slicebk-panel" id="slicebk-panel-settings" role="tabpanel" aria-labelledby="slicebk-tab-settings" hidden>
        <?php
        $slice_backup_s        = $view['settings'];
        $slice_backup_cloud    = $slice_backup_s['cloud'];
        $slice_backup_sched    = $slice_backup_s['schedule'];
        $slice_backup_datetime = (string) get_option('date_format') . ' ' . (string) get_option('time_format');
        ?>
        <p class="slicebk-panel__intro"><?php esc_html_e('Cloud storage, scheduled backups, encryption and general options. Each section has its own Save button.', 'slice-backup'); ?></p>
        <div class="slicebk-settings-layout">
        <nav class="slicebk-settings-nav" aria-label="<?php esc_attr_e('Settings sections', 'slice-backup'); ?>">
            <a href="#slicebk-set-cloud"><span class="dashicons dashicons-cloud" aria-hidden="true"></span><?php esc_html_e('Cloud storage', 'slice-backup'); ?></a>
            <a href="#slicebk-set-schedule"><span class="dashicons dashicons-clock" aria-hidden="true"></span><?php esc_html_e('Scheduled backups', 'slice-backup'); ?></a>
            <a href="#slicebk-set-preupdate"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e('Before updates', 'slice-backup'); ?></a>
            <a href="#slicebk-set-encryption"><span class="dashicons dashicons-lock" aria-hidden="true"></span><?php esc_html_e('Encryption', 'slice-backup'); ?></a>
            <a href="#slicebk-set-general"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><?php esc_html_e('General', 'slice-backup'); ?></a>
        </nav>
        <div class="slicebk-settings-forms">

        <!-- Cloud storage -->
        <form class="slicebk-card slicebk-settings" id="slicebk-set-cloud" data-section="cloud" novalidate>
            <h2 class="slicebk-card__title"><span class="dashicons dashicons-cloud" aria-hidden="true"></span><?php esc_html_e('Cloud storage', 'slice-backup'); ?></h2>
            <p class="slicebk-muted"><?php esc_html_e('Use your own storage account. Backups go straight from this server to your storage; nothing passes through us, and there is no extra charge.', 'slice-backup'); ?></p>

            <label class="slicebk-field">
                <span class="slicebk-field__label"><?php esc_html_e('Provider', 'slice-backup'); ?></span>
                <select name="provider" id="slicebk-cloud-provider">
                    <option value=""><?php esc_html_e('— Not used —', 'slice-backup'); ?></option>
                    <?php foreach ($view['providers'] as $slice_backup_pid => $slice_backup_provider) : ?>
                        <option value="<?php echo esc_attr($slice_backup_pid); ?>" <?php selected($slice_backup_cloud['provider'], $slice_backup_pid); ?>><?php echo esc_html($slice_backup_provider['label']); ?></option>
                    <?php endforeach; ?>
                </select>
            </label>

            <div id="slicebk-cloud-fields" <?php echo $slice_backup_cloud['provider'] === '' ? 'hidden' : ''; ?>>
                <p class="slicebk-provider-links" id="slicebk-provider-links"></p>

                <!-- S3-compatible -->
                <div data-cloud-kind="s3">
                    <div class="slicebk-grid-2">
                        <label class="slicebk-field" data-cloud-field="account">
                            <span class="slicebk-field__label"><?php esc_html_e('Cloudflare account ID', 'slice-backup'); ?></span>
                            <input type="text" name="account_id" value="<?php echo esc_attr($slice_backup_cloud['account_id']); ?>" autocomplete="off">
                        </label>
                        <label class="slicebk-field" data-cloud-field="endpoint">
                            <span class="slicebk-field__label"><?php esc_html_e('Endpoint URL', 'slice-backup'); ?></span>
                            <input type="url" name="endpoint" value="<?php echo esc_attr($slice_backup_cloud['endpoint']); ?>" placeholder="https://minio.example.com:9000">
                        </label>
                        <label class="slicebk-check" data-cloud-field="endpoint">
                            <input type="checkbox" name="endpoint_private_ok" value="1" <?php checked(!empty($slice_backup_cloud['endpoint_private_ok'])); ?>>
                            <span>
                                <strong><?php esc_html_e('My storage server is on my own network, or uses plain http', 'slice-backup'); ?></strong>
                                <small><?php esc_html_e('Leave this off for a server on the internet whose address starts with https. Turn it on for an address on a private network, on this server, or without https: the backup then travels over that connection as it is. Cloud metadata addresses are never allowed.', 'slice-backup'); ?></small>
                            </span>
                        </label>
                        <label class="slicebk-field" data-cloud-field="region">
                            <span class="slicebk-field__label"><?php esc_html_e('Region', 'slice-backup'); ?></span>
                            <input type="text" name="region" id="slicebk-cloud-region" value="<?php echo esc_attr($slice_backup_cloud['region']); ?>">
                        </label>
                        <label class="slicebk-field">
                            <span class="slicebk-field__label"><?php esc_html_e('Bucket', 'slice-backup'); ?></span>
                            <input type="text" name="bucket" value="<?php echo esc_attr($slice_backup_cloud['bucket']); ?>" autocomplete="off">
                        </label>
                        <label class="slicebk-field">
                            <span class="slicebk-field__label"><?php esc_html_e('Access key ID', 'slice-backup'); ?></span>
                            <input type="text" name="access_key" value="<?php echo esc_attr($slice_backup_cloud['access_key']); ?>" autocomplete="off" spellcheck="false">
                        </label>
                        <label class="slicebk-field">
                            <span class="slicebk-field__label"><?php esc_html_e('Secret access key', 'slice-backup'); ?></span>
                            <input type="password" name="secret_key" autocomplete="new-password" aria-describedby="slicebk-secret-help" placeholder="<?php echo esc_attr(!empty($slice_backup_cloud['has_secret']) ? __('Saved — leave empty to keep', 'slice-backup') : ''); ?>">
                            <?php if (!empty($slice_backup_cloud['has_secret'])) : ?>
                                <small class="slicebk-field__help" id="slicebk-secret-help"><?php esc_html_e('A secret key is saved. Leave this empty to keep it.', 'slice-backup'); ?></small>
                            <?php endif; ?>
                        </label>
                        <label class="slicebk-check" data-cloud-field="pathStyle">
                            <input type="checkbox" name="path_style" value="1" <?php checked(!empty($slice_backup_cloud['path_style'])); ?>>
                            <span><strong><?php esc_html_e('Use path-style addresses', 'slice-backup'); ?></strong><small><?php esc_html_e('Needed by most self-hosted servers such as MinIO.', 'slice-backup'); ?></small></span>
                        </label>
                    </div>
                    <p class="slicebk-muted slicebk-small"><?php esc_html_e('The secret key is stored encrypted with your site\'s security keys. Give the key access to this bucket only, with permission to list, read, write and delete.', 'slice-backup'); ?></p>
                </div>

                <!-- SFTP -->
                <div data-cloud-kind="sftp">
                    <div class="slicebk-grid-3">
                        <label class="slicebk-field">
                            <span class="slicebk-field__label"><?php esc_html_e('Host', 'slice-backup'); ?></span>
                            <input type="text" name="sftp_host" value="<?php echo esc_attr($slice_backup_cloud['sftp_host']); ?>" placeholder="backup.example.com" autocomplete="off" spellcheck="false">
                        </label>
                        <label class="slicebk-field">
                            <span class="slicebk-field__label"><?php esc_html_e('Port', 'slice-backup'); ?></span>
                            <input type="number" name="sftp_port" min="1" max="65535" value="<?php echo esc_attr((string) $slice_backup_cloud['sftp_port']); ?>">
                        </label>
                        <label class="slicebk-field">
                            <span class="slicebk-field__label"><?php esc_html_e('Username', 'slice-backup'); ?></span>
                            <input type="text" name="sftp_user" value="<?php echo esc_attr($slice_backup_cloud['sftp_user']); ?>" autocomplete="off" spellcheck="false">
                        </label>
                    </div>
                    <fieldset class="slicebk-fieldset">
                        <legend class="slicebk-field__label"><?php esc_html_e('Sign in with', 'slice-backup'); ?></legend>
                        <div class="slicebk-segmented">
                            <label><input type="radio" name="sftp_auth" value="password" <?php checked($slice_backup_cloud['sftp_auth'], 'password'); ?>> <span><?php esc_html_e('Password', 'slice-backup'); ?></span></label>
                            <label><input type="radio" name="sftp_auth" value="key" <?php checked($slice_backup_cloud['sftp_auth'], 'key'); ?>> <span><?php esc_html_e('Private key', 'slice-backup'); ?></span></label>
                        </div>
                    </fieldset>
                    <label class="slicebk-field" data-sftp-auth="password">
                        <span class="slicebk-field__label"><?php esc_html_e('Password', 'slice-backup'); ?></span>
                        <input type="password" name="sftp_password" autocomplete="new-password" aria-describedby="slicebk-sftp-password-help" placeholder="<?php echo esc_attr(!empty($slice_backup_cloud['has_sftp_password']) ? __('Saved — leave empty to keep', 'slice-backup') : ''); ?>">
                        <?php if (!empty($slice_backup_cloud['has_sftp_password'])) : ?>
                            <small class="slicebk-field__help" id="slicebk-sftp-password-help"><?php esc_html_e('A password is saved. Leave this empty to keep it.', 'slice-backup'); ?></small>
                        <?php endif; ?>
                    </label>
                    <div data-sftp-auth="key">
                        <label class="slicebk-field">
                            <span class="slicebk-field__label"><?php esc_html_e('Private key (OpenSSH or PEM)', 'slice-backup'); ?></span>
                            <textarea name="sftp_key" rows="4" class="slicebk-key-input" spellcheck="false" autocomplete="off" aria-describedby="slicebk-sftp-key-help" placeholder="<?php echo esc_attr(!empty($slice_backup_cloud['has_sftp_key']) ? __('Saved — leave empty to keep', 'slice-backup') : '-----BEGIN OPENSSH PRIVATE KEY-----'); ?>"></textarea>
                            <?php if (!empty($slice_backup_cloud['has_sftp_key'])) : ?>
                                <small class="slicebk-field__help" id="slicebk-sftp-key-help"><?php esc_html_e('A private key is saved. Leave this empty to keep it.', 'slice-backup'); ?></small>
                            <?php endif; ?>
                        </label>
                        <label class="slicebk-field">
                            <span class="slicebk-field__label"><?php esc_html_e('Key passphrase (if any)', 'slice-backup'); ?></span>
                            <input type="password" name="sftp_key_pass" autocomplete="new-password">
                        </label>
                    </div>
                    <input type="hidden" name="sftp_fingerprint" id="slicebk-sftp-fingerprint" value="">
                    <p class="slicebk-muted slicebk-small">
                        <?php if ($slice_backup_cloud['sftp_fingerprint'] !== '') : ?>
                            <span class="dashicons dashicons-shield" aria-hidden="true"></span>
                            <?php
                            echo esc_html(sprintf(
                                /* translators: %s: SSH host key fingerprint. */
                                __('Trusted server fingerprint: %s. Connections to a server with a different key are refused.', 'slice-backup'),
                                $slice_backup_cloud['sftp_fingerprint']
                            ));
                            ?>
                            <label class="slicebk-inline-check"><input type="checkbox" name="sftp_forget_key" value="1"> <?php esc_html_e('Forget host key', 'slice-backup'); ?></label>
                        <?php else : ?>
                            <?php esc_html_e('Click Test connection, check the fingerprint it shows and save the settings: the key is then remembered, no password is sent to a server before that, and connections to a server with a different key are refused.', 'slice-backup'); ?>
                        <?php endif; ?>
                    </p>
                </div>

                <!-- Dropbox -->
                <div data-cloud-kind="dropbox">
                    <ol class="slicebk-steps-list">
                        <li><?php echo wp_kses(__('Create an app at <a href="https://www.dropbox.com/developers/apps/create" target="_blank" rel="noopener noreferrer">dropbox.com/developers</a>: choose <strong>Scoped access</strong> and <strong>App folder</strong>.', 'slice-backup'), array('a' => array('href' => array(), 'target' => array(), 'rel' => array()), 'strong' => array())); ?></li>
                        <li><?php echo wp_kses(__('On the app\'s <strong>Permissions</strong> tab, tick <code>files.content.write</code> and <code>files.content.read</code>, then click Submit.', 'slice-backup'), array('strong' => array(), 'code' => array())); ?></li>
                        <li><?php echo wp_kses(__('Copy the <strong>App key</strong> from the Settings tab and paste it below.', 'slice-backup'), array('strong' => array())); ?></li>
                    </ol>
                    <label class="slicebk-field">
                        <span class="slicebk-field__label"><?php esc_html_e('App key', 'slice-backup'); ?></span>
                        <input type="text" name="dropbox_app_key" id="slicebk-dropbox-key" value="<?php echo esc_attr($slice_backup_cloud['dropbox_app_key']); ?>" autocomplete="off" spellcheck="false">
                    </label>
                    <div class="slicebk-dropbox-status">
                        <?php if (!empty($slice_backup_cloud['dropbox_connected'])) : ?>
                            <span class="slicebk-badge slicebk-badge--ok"><?php esc_html_e('Connected', 'slice-backup'); ?></span>
                            <span><?php echo esc_html($slice_backup_cloud['dropbox_account']); ?></span>
                        <?php else : ?>
                            <span class="slicebk-badge slicebk-badge--info"><?php esc_html_e('Not connected', 'slice-backup'); ?></span>
                        <?php endif; ?>
                        <button type="button" class="button" id="slicebk-dropbox-connect"><span class="dashicons dashicons-admin-links" aria-hidden="true"></span> <?php echo !empty($slice_backup_cloud['dropbox_connected']) ? esc_html__('Reconnect Dropbox', 'slice-backup') : esc_html__('Connect Dropbox', 'slice-backup'); ?></button>
                    </div>
                    <div class="slicebk-unlock" id="slicebk-dropbox-code-row" hidden>
                        <span class="dashicons dashicons-admin-network" aria-hidden="true"></span>
                        <div class="slicebk-unlock__body">
                            <strong><?php esc_html_e('Approve the app in the Dropbox tab that opened, then paste the code Dropbox shows you.', 'slice-backup'); ?></strong>
                            <div class="slicebk-inline">
                                <label class="screen-reader-text" for="slicebk-dropbox-code"><?php esc_html_e('Dropbox code', 'slice-backup'); ?></label>
                                <input type="text" id="slicebk-dropbox-code" autocomplete="off" spellcheck="false" placeholder="<?php esc_attr_e('Access code', 'slice-backup'); ?>">
                                <button type="button" class="button button-primary" id="slicebk-dropbox-finish"><?php esc_html_e('Finish connecting', 'slice-backup'); ?></button>
                            </div>
                        </div>
                    </div>
                    <p class="slicebk-muted slicebk-small"><?php esc_html_e('Backups are stored in Apps/<your app name>/ in your Dropbox. Only an encrypted refresh token is saved; no app secret is needed.', 'slice-backup'); ?></p>
                </div>

                <label class="slicebk-field">
                    <span class="slicebk-field__label" id="slicebk-cloud-path-label"><?php esc_html_e('Folder', 'slice-backup'); ?></span>
                    <input type="text" name="path" value="<?php echo esc_attr($slice_backup_cloud['path']); ?>">
                    <small class="slicebk-field__help" data-cloud-kind="sftp" hidden><?php esc_html_e('Starting with / it is a full path on the server, for example /home/me/backups. Without it, the folder is inside the folder you land in after login. Choose one that no website serves.', 'slice-backup'); ?></small>
                </label>

                <div class="slicebk-stack">
                    <label class="slicebk-check"><input type="checkbox" name="auto_upload" value="1" <?php checked(!empty($slice_backup_cloud['auto_upload'])); ?>> <span><strong><?php esc_html_e('Upload manual backups by default', 'slice-backup'); ?></strong></span></label>
                    <label class="slicebk-check"><input type="checkbox" name="delete_local" value="1" <?php checked(!empty($slice_backup_cloud['delete_local'])); ?>> <span><strong><?php esc_html_e('Delete the server copy after uploading, by default', 'slice-backup'); ?></strong></span></label>
                </div>
            </div>

            <div class="slicebk-form-actions">
                <button type="submit" class="button button-primary"><?php esc_html_e('Save cloud settings', 'slice-backup'); ?></button>
                <button type="button" class="button" id="slicebk-cloud-test"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span> <?php esc_html_e('Test connection', 'slice-backup'); ?></button>
                <span class="slicebk-test-result" id="slicebk-cloud-test-result" role="status"></span>
            </div>
        </form>

        <!-- Schedule -->
        <form class="slicebk-card slicebk-settings" id="slicebk-set-schedule" data-section="schedule" novalidate>
            <h2 class="slicebk-card__title"><span class="dashicons dashicons-clock" aria-hidden="true"></span><?php esc_html_e('Scheduled backups', 'slice-backup'); ?></h2>

            <div class="slicebk-schedule-status">
                <div>
                    <span class="slicebk-muted slicebk-small"><?php esc_html_e('Next backup', 'slice-backup'); ?></span>
                    <strong id="slicebk-next-run">
                        <?php if ($view['nextRun']) : ?>
                            <span class="slicebk-block"><?php
                            /* translators: %s: date and time. */
                            echo esc_html(sprintf(__('Site time: %s', 'slice-backup'), \SliceBackup\Plugin::siteTime((int) $view['nextRun'])));
                            ?></span>
                            <span class="slicebk-block" data-local-ts="<?php echo esc_attr((string) (int) $view['nextRun']); ?>"></span>
                        <?php else : ?>
                            <?php esc_html_e('Not scheduled', 'slice-backup'); ?>
                        <?php endif; ?>
                    </strong>
                </div>
                <div>
                    <span class="slicebk-muted slicebk-small"><?php esc_html_e('Last scheduled backup', 'slice-backup'); ?></span>
                    <strong>
                        <?php
                        $slice_backup_last = is_array($view['lastRun']) ? $view['lastRun'] : null;
                        if ($slice_backup_last === null) {
                            esc_html_e('None yet', 'slice-backup');
                        } else {
                            echo '<span class="slicebk-badge slicebk-badge--' . esc_attr($slice_backup_last['status'] === 'done' ? 'ok' : 'fail') . '">' . esc_html($slice_backup_last['status'] === 'done' ? __('OK', 'slice-backup') : __('Failed', 'slice-backup')) . '</span> ';
                            /* translators: %s: date and time. */
                            echo '<span class="slicebk-block">' . esc_html(sprintf(__('Site time: %s', 'slice-backup'), \SliceBackup\Plugin::siteTime((int) $slice_backup_last['time']))) . '</span>';
                            echo '<span class="slicebk-block" data-local-ts="' . esc_attr((string) (int) $slice_backup_last['time']) . '"></span>';
                            if ($slice_backup_last['status'] !== 'done' && !empty($slice_backup_last['error'])) {
                                echo '<small class="slicebk-block slicebk-error-text">' . esc_html($slice_backup_last['error']) . '</small>';
                            }
                        }
                        ?>
                    </strong>
                </div>
            </div>

            <label class="slicebk-check slicebk-check--boxed">
                <input type="checkbox" name="enabled" value="1" <?php checked(!empty($slice_backup_sched['enabled'])); ?>>
                <span><strong><?php esc_html_e('Back up automatically', 'slice-backup'); ?></strong><small><?php esc_html_e('Runs through WP-Cron in the background. Check the System tab to make sure WP-Cron is running.', 'slice-backup'); ?></small></span>
            </label>

            <div class="slicebk-grid-3">
                <label class="slicebk-field">
                    <span class="slicebk-field__label"><?php esc_html_e('How often', 'slice-backup'); ?></span>
                    <select name="frequency" id="slicebk-sched-frequency">
                        <?php foreach ($view['frequencies'] as $slice_backup_key => $slice_backup_label) : ?>
                            <option value="<?php echo esc_attr($slice_backup_key); ?>" <?php selected($slice_backup_sched['frequency'], $slice_backup_key); ?>><?php echo esc_html($slice_backup_label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label class="slicebk-field" id="slicebk-sched-weekday-field">
                    <span class="slicebk-field__label"><?php esc_html_e('Day', 'slice-backup'); ?></span>
                    <select name="weekday">
                        <?php
                        global $wp_locale;
                        for ($slice_backup_d = 0; $slice_backup_d < 7; $slice_backup_d++) :
                            ?>
                            <option value="<?php echo esc_attr((string) $slice_backup_d); ?>" <?php selected((int) $slice_backup_sched['weekday'], $slice_backup_d); ?>><?php echo esc_html($wp_locale->get_weekday($slice_backup_d)); ?></option>
                        <?php endfor; ?>
                    </select>
                </label>
                <label class="slicebk-field">
                    <span class="slicebk-field__label"><?php esc_html_e('Time (site time zone)', 'slice-backup'); ?></span>
                    <input type="time" name="time" value="<?php echo esc_attr($slice_backup_sched['time']); ?>">
                </label>
                <label class="slicebk-field">
                    <span class="slicebk-field__label"><?php esc_html_e('What to back up', 'slice-backup'); ?></span>
                    <select name="preset">
                        <?php foreach ($slice_backup_presets as $slice_backup_key => $slice_backup_preset) : ?>
                            <?php if ($slice_backup_key !== 'custom') : ?>
                                <option value="<?php echo esc_attr($slice_backup_key); ?>" <?php selected($slice_backup_sched['preset'], $slice_backup_key); ?>><?php echo esc_html($slice_backup_preset['title']); ?></option>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>

            <div class="slicebk-stack">
                <label class="slicebk-check"><input type="checkbox" name="encrypt" value="1" <?php checked(!empty($slice_backup_sched['encrypt'])); ?> <?php disabled(!$view['cryptoReady']); ?>> <span><strong><?php esc_html_e('Encrypt with the saved passphrase', 'slice-backup'); ?></strong></span></label>
                <label class="slicebk-check"><input type="checkbox" name="upload" value="1" <?php checked(!empty($slice_backup_sched['upload'])); ?>> <span><strong><?php esc_html_e('Upload to cloud storage', 'slice-backup'); ?></strong></span></label>
                <label class="slicebk-check slicebk-indent"><input type="checkbox" name="delete_local" value="1" <?php checked(!empty($slice_backup_sched['delete_local'])); ?>> <span><strong><?php esc_html_e('Then delete the server copy', 'slice-backup'); ?></strong></span></label>
            </div>

            <h3 class="slicebk-subtitle"><?php esc_html_e('How many scheduled backups to keep', 'slice-backup'); ?></h3>
            <div class="slicebk-grid-3">
                <label class="slicebk-field"><span class="slicebk-field__label"><?php esc_html_e('Daily backups', 'slice-backup'); ?></span><input type="number" name="keep_daily" min="1" max="365" value="<?php echo esc_attr((string) $slice_backup_sched['keep_daily']); ?>"></label>
                <label class="slicebk-field"><span class="slicebk-field__label"><?php esc_html_e('Weekly backups', 'slice-backup'); ?></span><input type="number" name="keep_weekly" min="0" max="104" value="<?php echo esc_attr((string) $slice_backup_sched['keep_weekly']); ?>"></label>
                <label class="slicebk-field"><span class="slicebk-field__label"><?php esc_html_e('Monthly backups', 'slice-backup'); ?></span><input type="number" name="keep_monthly" min="0" max="120" value="<?php echo esc_attr((string) $slice_backup_sched['keep_monthly']); ?>"></label>
            </div>
            <p class="slicebk-muted slicebk-small"><?php esc_html_e('The newest backup of each of the last N days, weeks and months is kept; older scheduled backups are deleted on the server and in cloud storage. Manual backups are never touched by this rule. (This is sometimes called grandfather-father-son rotation.)', 'slice-backup'); ?></p>

            <h3 class="slicebk-subtitle"><?php esc_html_e('Notifications', 'slice-backup'); ?></h3>
            <div class="slicebk-grid-3">
                <label class="slicebk-field">
                    <span class="slicebk-field__label"><?php esc_html_e('Email me', 'slice-backup'); ?></span>
                    <select name="notify_on">
                        <option value="failure" <?php selected($slice_backup_sched['notify_on'], 'failure'); ?>><?php esc_html_e('When a backup fails', 'slice-backup'); ?></option>
                        <option value="always" <?php selected($slice_backup_sched['notify_on'], 'always'); ?>><?php esc_html_e('After every backup', 'slice-backup'); ?></option>
                        <option value="never" <?php selected($slice_backup_sched['notify_on'], 'never'); ?>><?php esc_html_e('Never', 'slice-backup'); ?></option>
                    </select>
                </label>
                <label class="slicebk-field">
                    <span class="slicebk-field__label"><?php esc_html_e('Email address', 'slice-backup'); ?></span>
                    <input type="email" name="notify_email" value="<?php echo esc_attr($slice_backup_sched['notify_email']); ?>">
                </label>
                <label class="slicebk-field">
                    <span class="slicebk-field__label"><?php esc_html_e('Webhook URL (optional)', 'slice-backup'); ?></span>
                    <?php
                    /* translators: %s: host name of the saved webhook address. */
                    $slice_backup_webhook_hint = !empty($slice_backup_sched['webhook_set']) ? sprintf(__('Saved: %s (type a new address to replace it)', 'slice-backup'), (string) $slice_backup_sched['webhook_host']) : 'https://hooks.slack.com/…';
                    ?>
                    <input type="url" name="webhook" value="" autocomplete="off" placeholder="<?php echo esc_attr($slice_backup_webhook_hint); ?>">
                </label>
                <label class="slicebk-check" data-webhook-clear<?php echo empty($slice_backup_sched['webhook_set']) ? ' hidden' : ''; ?>>
                    <input type="checkbox" name="clear_webhook" value="1">
                    <span><?php esc_html_e('Remove the saved webhook address', 'slice-backup'); ?></span>
                </label>
            </div>
            <p class="slicebk-muted slicebk-small"><?php esc_html_e('Optional: a web address that is sent a short message after every scheduled backup, whether it succeeded or failed. The Email me setting does not apply to it. Works with Slack, Discord, Zapier and similar services.', 'slice-backup'); ?></p>
            <details class="slicebk-details slicebk-details--minor">
                <summary><?php esc_html_e('Technical details', 'slice-backup'); ?></summary>
                <p class="slicebk-muted slicebk-small"><?php esc_html_e('The webhook receives a JSON POST with event (backup.succeeded or backup.failed), site, message and details.', 'slice-backup'); ?></p>
            </details>

            <div class="slicebk-form-actions">
                <button type="submit" class="button button-primary"><?php esc_html_e('Save schedule', 'slice-backup'); ?></button>
                <button type="button" class="button" id="slicebk-schedule-now" <?php disabled(empty($slice_backup_sched['enabled'])); ?>><span class="dashicons dashicons-controls-play" aria-hidden="true"></span> <?php esc_html_e('Run scheduled backup now', 'slice-backup'); ?></button>
            </div>
        </form>

        <!-- Before updates -->
        <?php
        $slice_backup_pre  = (array) $view['settings']['pre_update'];
        $slice_backup_last = is_array($view['preUpdate']) ? $view['preUpdate'] : null;
        ?>
        <form class="slicebk-card slicebk-settings" id="slicebk-set-preupdate" data-section="pre_update" novalidate>
            <h2 class="slicebk-card__title"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e('Before updates', 'slice-backup'); ?></h2>
            <p class="slicebk-muted"><?php esc_html_e('Save a small recovery point just before WordPress installs a plugin, theme or core update, including automatic updates. A recovery point holds the database and only the plugin or theme being replaced, so you can roll that one item back from the Restore tab.', 'slice-backup'); ?></p>

            <div class="slicebk-field">
                <label class="slicebk-check"><input type="checkbox" name="enabled" value="1"<?php checked(!empty($slice_backup_pre['enabled'])); ?>> <span><strong><?php esc_html_e('Save a recovery point before updates', 'slice-backup'); ?></strong></span></label>
                <small class="slicebk-field__help"><?php esc_html_e('This runs inside the update request, so it is kept small: it is skipped for a plugin or theme folder over 100 MB, and the database is left out when it is over 150 MB (the files are still saved). It takes at most about 25 seconds for all updates you start together (up to two minutes each for automatic updates) and never stops an update. It is not a replacement for full or scheduled backups. Core updates save the database only.', 'slice-backup'); ?></small>
            </div>

            <label class="slicebk-field">
                <span class="slicebk-field__label"><?php esc_html_e('Keep the newest recovery points', 'slice-backup'); ?></span>
                <span class="slicebk-input-suffix">
                    <input type="number" name="keep" min="1" max="50" step="1" value="<?php echo esc_attr((string) $slice_backup_pre['keep']); ?>">
                    <span><?php esc_html_e('recovery points', 'slice-backup'); ?></span>
                </span>
                <small class="slicebk-field__help"><?php esc_html_e('Older recovery points are deleted, except the newest one with the database and those of an update run that has just finished. Other backups are never touched by this.', 'slice-backup'); ?></small>
            </label>

            <?php if ($slice_backup_last !== null) : ?>
                <p class="slicebk-muted">
                    <?php
                    echo esc_html(
                        sprintf(
                            /* translators: 1: status (done, skipped or failed), 2: what was updated, 3: time span, 4: reason. */
                            __('Latest: %1$s for %2$s, %3$s ago. %4$s', 'slice-backup'),
                            array(
                                'done'    => __('done', 'slice-backup'),
                                'skipped' => __('skipped', 'slice-backup'),
                                'failed'  => __('failed', 'slice-backup'),
                            )[(string) $slice_backup_last['status']] ?? (string) $slice_backup_last['status'],
                            (string) $slice_backup_last['target'],
                            human_time_diff((int) $slice_backup_last['time'], time()),
                            (string) $slice_backup_last['reason']
                        )
                    );
                    ?>
                </p>
            <?php endif; ?>

            <div class="slicebk-form-actions">
                <button type="submit" class="button button-primary"><?php esc_html_e('Save settings', 'slice-backup'); ?></button>
            </div>
        </form>

        <!-- Encryption -->
        <form class="slicebk-card slicebk-settings" id="slicebk-set-encryption" data-section="encryption" novalidate>
            <h2 class="slicebk-card__title"><span class="dashicons dashicons-lock" aria-hidden="true"></span><?php esc_html_e('Encryption', 'slice-backup'); ?></h2>
            <?php if (!$view['cryptoReady']) : ?>
                <div class="notice notice-error inline"><p><?php esc_html_e('This server lacks the PHP OpenSSL extension, so encryption is unavailable.', 'slice-backup'); ?></p></div>
            <?php endif; ?>
            <p class="slicebk-muted"><?php esc_html_e('Encrypted backups can only be opened with your passphrase, and any change to an encrypted backup is detected when restoring. A saved passphrase is used for scheduled backups and as the default for manual ones.', 'slice-backup'); ?></p>
            <details class="slicebk-details slicebk-details--minor">
                <summary><?php esc_html_e('Technical details', 'slice-backup'); ?></summary>
                <p class="slicebk-muted slicebk-small"><?php esc_html_e('Backups are encrypted with AES-256-GCM; the key is derived from your passphrase with PBKDF2-SHA256 (310,000 rounds).', 'slice-backup'); ?></p>
            </details>

            <p>
                <?php if (!empty($slice_backup_s['encryption']['from_constant'])) : ?>
                    <span class="slicebk-badge slicebk-badge--ok"><?php esc_html_e('Set', 'slice-backup'); ?></span> <?php esc_html_e('Passphrase comes from the SLICE_BACKUP_ENCRYPTION_PASSPHRASE constant in wp-config.php.', 'slice-backup'); ?>
                <?php elseif (!empty($slice_backup_s['encryption']['has_passphrase'])) : ?>
                    <span class="slicebk-badge slicebk-badge--ok"><?php esc_html_e('Set', 'slice-backup'); ?></span> <?php esc_html_e('A passphrase is saved (stored encrypted with your site\'s security keys).', 'slice-backup'); ?>
                <?php else : ?>
                    <span class="slicebk-badge slicebk-badge--info"><?php esc_html_e('Not set', 'slice-backup'); ?></span> <?php esc_html_e('Save a passphrase to encrypt scheduled backups.', 'slice-backup'); ?>
                <?php endif; ?>
            </p>

            <div class="slicebk-grid-2">
                <label class="slicebk-field">
                    <span class="slicebk-field__label"><?php echo !empty($slice_backup_s['encryption']['has_passphrase']) ? esc_html__('New passphrase', 'slice-backup') : esc_html__('Passphrase', 'slice-backup'); ?></span>
                    <input type="password" name="passphrase" minlength="8" autocomplete="new-password" aria-describedby="slicebk-passphrase-help">
                    <small class="slicebk-field__help" id="slicebk-passphrase-help"><?php echo !empty($slice_backup_s['encryption']['has_passphrase']) ? esc_html__('At least 8 characters. Leave empty to keep the saved passphrase.', 'slice-backup') : esc_html__('At least 8 characters.', 'slice-backup'); ?></small>
                </label>
                <label class="slicebk-field">
                    <span class="slicebk-field__label"><?php esc_html_e('Repeat passphrase', 'slice-backup'); ?></span>
                    <input type="password" name="passphrase_confirm" minlength="8" autocomplete="new-password">
                </label>
            </div>
            <div class="slicebk-callout slicebk-callout--warning"><span class="dashicons dashicons-warning" aria-hidden="true"></span><p><?php esc_html_e('Write the passphrase down somewhere safe. If it is lost, encrypted backups cannot be restored by anyone.', 'slice-backup'); ?></p></div>
            <div class="slicebk-stack">
                <label class="slicebk-check"><input type="checkbox" name="by_default" value="1" <?php checked(!empty($slice_backup_s['encryption']['by_default'])); ?>> <span><strong><?php esc_html_e('Encrypt manual backups by default', 'slice-backup'); ?></strong></span></label>
                <?php if (!empty($slice_backup_s['encryption']['has_passphrase']) && empty($slice_backup_s['encryption']['from_constant'])) : ?>
                    <label class="slicebk-check"><input type="checkbox" name="clear_passphrase" value="1"> <span><strong><?php esc_html_e('Remove the saved passphrase', 'slice-backup'); ?></strong><small><?php esc_html_e('Backups already encrypted with it still need it to restore; keep it somewhere safe.', 'slice-backup'); ?></small></span></label>
                <?php endif; ?>
            </div>
            <div class="slicebk-form-actions">
                <button type="submit" class="button button-primary"><?php esc_html_e('Save encryption settings', 'slice-backup'); ?></button>
            </div>
        </form>

        <!-- General -->
        <form class="slicebk-card slicebk-settings" id="slicebk-set-general" data-section="general" novalidate>
            <h2 class="slicebk-card__title"><span class="dashicons dashicons-admin-generic" aria-hidden="true"></span><?php esc_html_e('General', 'slice-backup'); ?></h2>

            <label class="slicebk-field">
                <span class="slicebk-field__label"><?php esc_html_e('Keep the newest manual backups', 'slice-backup'); ?></span>
                <span class="slicebk-input-suffix">
                    <input type="number" name="retention_count" min="0" max="100" step="1" value="<?php echo esc_attr((string) $view['settings']['retention_count']); ?>">
                    <span><?php esc_html_e('backups of this site', 'slice-backup'); ?></span>
                </span>
                <small class="slicebk-field__help"><?php esc_html_e('Applies to manual backups created on this site; older ones are deleted after each new backup. Backups without the database are counted on their own, and the newest complete backup is always kept. Scheduled backups follow the schedule\'s rotation, and backups uploaded from other sites are never deleted. 0 keeps everything.', 'slice-backup'); ?></small>
            </label>

            <div class="slicebk-field">
                <label class="slicebk-check"><input type="checkbox" name="verify_backups" value="1"<?php checked(!empty($view['settings']['verify_backups'])); ?>> <span><strong><?php esc_html_e('Verify backups after they are created', 'slice-backup'); ?></strong></span></label>
                <small class="slicebk-field__help"><?php esc_html_e('Reads each finished backup back and checks that it is complete: the archive structure, every file against its checksum, the end of the database file, encrypted data, and the size of the cloud copy. This adds one extra read of the backup. It shows that the file is intact; it does not test a restore on this server.', 'slice-backup'); ?></small>
            </div>

            <label class="slicebk-field">
                <span class="slicebk-field__label"><?php esc_html_e('Database rows read at a time', 'slice-backup'); ?></span>
                <input type="number" name="chunk_size" min="500" max="10000" step="100" value="<?php echo esc_attr((string) $view['settings']['chunk_size']); ?>">
                <small class="slicebk-field__help"><?php esc_html_e('Change this only if backups fail. Lower it if backups fail with memory errors on tables with very large rows. Default: 2500.', 'slice-backup'); ?></small>
            </label>

            <div class="slicebk-field">
                <span class="slicebk-field__label"><?php esc_html_e('Backup folder', 'slice-backup'); ?></span>
                <code class="slicebk-code"><?php echo esc_html($view['storageDir'] !== '' ? $view['storageDir'] : $view['storageError']); ?></code>
                <small class="slicebk-field__help"><?php esc_html_e('Backups may contain passwords and personal data. Download them and store them somewhere safe; delete copies you no longer need.', 'slice-backup'); ?></small>
            </div>

            <label class="slicebk-field">
                <span class="slicebk-field__label"><?php esc_html_e('Seconds per work step', 'slice-backup'); ?></span>
                <input type="number" name="step_seconds" min="5" max="120" step="1" value="<?php echo esc_attr((string) $view['settings']['step_seconds']); ?>">
                <small class="slicebk-field__help"><?php esc_html_e('Change this only if backups or restores fail. They work in steps of this length and continue automatically; keep it below your host\'s request time limit. Default: 20.', 'slice-backup'); ?></small>
            </label>

            <div class="slicebk-field">
                <span class="slicebk-field__label"><?php esc_html_e('Command line', 'slice-backup'); ?></span>
                <code class="slicebk-code">wp slice-backup export [--encrypt] [--upload] · wp slice-backup import &lt;file&gt; · wp slice-backup list · wp slice-backup cloud-test</code>
            </div>

            <div class="slicebk-form-actions">
                <button type="submit" class="button button-primary"><?php esc_html_e('Save general settings', 'slice-backup'); ?></button>
            </div>
        </form>
        </div>
        </div>
    </section>

    <!-- SYSTEM -->
    <section class="slicebk-panel" id="slicebk-panel-system" role="tabpanel" aria-labelledby="slicebk-tab-system" hidden>
        <p class="slicebk-panel__intro"><?php esc_html_e('Checks whether this server can create and restore backups, and what to do if something needs fixing.', 'slice-backup'); ?></p>
        <p class="slicebk-muted slicebk-small"><?php echo esc_html('Slice Backup ' . SLICE_BACKUP_VERSION . ' · PHP ' . PHP_VERSION); ?></p>
    <?php if (!empty($slice_backup_problems)) : ?>
        <div class="notice notice-error inline">
            <p><strong><?php esc_html_e('This server needs attention before backups will work.', 'slice-backup'); ?></strong> <?php esc_html_e('The checks marked Failed below say what to fix.', 'slice-backup'); ?></p>
        </div>
    <?php endif; ?>

    <?php
    $slice_backup_health  = (array) $view['health'];
    $slice_backup_icons   = array('ok' => 'dashicons-yes-alt', 'warn' => 'dashicons-warning', 'bad' => 'dashicons-dismiss', 'none' => 'dashicons-info-outline');
    $slice_backup_status  = array('ok' => __('OK', 'slice-backup'), 'warn' => __('Suggestion', 'slice-backup'), 'bad' => __('Problem', 'slice-backup'));
    $slice_backup_hstate  = isset($slice_backup_icons[$slice_backup_health['state']]) ? (string) $slice_backup_health['state'] : 'none';
    ?>
    <section class="slicebk-card slicebk-health slicebk-health--<?php echo esc_attr($slice_backup_hstate); ?>" id="slicebk-health" aria-labelledby="slicebk-health-title">
        <div class="slicebk-health__head">
            <span class="slicebk-health__icon dashicons <?php echo esc_attr($slice_backup_icons[$slice_backup_hstate]); ?>" aria-hidden="true"></span>
            <div>
                <h2 class="slicebk-health__title" id="slicebk-health-title"><?php echo esc_html((string) $slice_backup_health['headline']); ?></h2>
                <p class="slicebk-health__summary"><?php echo esc_html((string) $slice_backup_health['summary']); ?></p>
            </div>
        </div>
        <p class="slicebk-muted slicebk-health__host"><?php esc_html_e('Your host may also back up this site. Slice Backup keeps its own copies, which are yours to download, store in your own cloud storage and restore without your host. If your host already backs up the site, treat the suggestions below as optional.', 'slice-backup'); ?></p>
        <?php if ($slice_backup_hstate !== 'none') : ?>
            <details class="slicebk-health__details"<?php echo $slice_backup_hstate === 'ok' ? '' : ' open'; ?>>
                <summary><?php esc_html_e('Protection details', 'slice-backup'); ?></summary>
                <ul class="slicebk-health__rows">
                    <?php foreach ((array) $slice_backup_health['rows'] as $slice_backup_hrow) : ?>
                        <?php $slice_backup_rs = isset($slice_backup_icons[$slice_backup_hrow['status']]) ? (string) $slice_backup_hrow['status'] : 'ok'; ?>
                        <li class="slicebk-health__row slicebk-health__row--<?php echo esc_attr($slice_backup_rs); ?>">
                            <span class="dashicons <?php echo esc_attr($slice_backup_icons[$slice_backup_rs]); ?>" aria-hidden="true"></span>
                            <span class="slicebk-health__label"><?php echo esc_html((string) $slice_backup_hrow['label']); ?></span>
                            <span class="slicebk-health__text"><span class="screen-reader-text"><?php echo esc_html($slice_backup_status[$slice_backup_rs] . ': '); ?></span><?php echo esc_html((string) $slice_backup_hrow['text']); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif; ?>
    </section>

        <div class="slicebk-card">
            <div class="slicebk-toolbar">
                <div>
                    <h2 class="slicebk-card__title"><?php esc_html_e('System check', 'slice-backup'); ?></h2>
                    <p class="slicebk-muted"><?php esc_html_e('Live values from this server. Anything that needs fixing is listed first.', 'slice-backup'); ?></p>
                </div>
                <div class="slicebk-toolbar__actions">
                    <button type="button" class="button" id="slicebk-copy-report"><span class="dashicons dashicons-clipboard" aria-hidden="true"></span> <?php esc_html_e('Copy report', 'slice-backup'); ?></button>
                </div>
            </div>
            <?php
            // Display only: count and order the rows the system check already returned.
            $slice_backup_counts = array(
                'fail' => 0,
                'warn' => 0,
                'ok'   => 0,
            );
            foreach ($view['checks'] as $slice_backup_row) {
                if (isset($slice_backup_counts[$slice_backup_row['status']])) {
                    ++$slice_backup_counts[$slice_backup_row['status']];
                }
            }
            ?>
            <p class="slicebk-check-summary">
                <span class="slicebk-badge slicebk-badge--fail">
                    <?php
                    /* translators: %d: number of failed checks. */
                    echo esc_html(sprintf(__('Failed: %d', 'slice-backup'), $slice_backup_counts['fail']));
                    ?>
                </span>
                <span class="slicebk-badge slicebk-badge--warn">
                    <?php
                    /* translators: %d: number of checks with a warning. */
                    echo esc_html(sprintf(__('Warnings: %d', 'slice-backup'), $slice_backup_counts['warn']));
                    ?>
                </span>
                <span class="slicebk-badge slicebk-badge--ok">
                    <?php
                    /* translators: %d: number of passed checks. */
                    echo esc_html(sprintf(__('Passed: %d', 'slice-backup'), $slice_backup_counts['ok']));
                    ?>
                </span>
                <span class="slicebk-muted slicebk-small"><?php esc_html_e('The web-access test runs after the page loads and is not counted here.', 'slice-backup'); ?></span>
            </p>
            <p class="slicebk-muted slicebk-small"><?php esc_html_e('Failed: backups or restores may not work until this is fixed. Warning: works, but worth fixing. Info: for reference.', 'slice-backup'); ?></p>
            <ul class="slicebk-checks" id="slicebk-checks">
                <?php
                $slice_backup_rows = array();
                foreach (array('fail', 'warn', 'ok', 'info') as $slice_backup_status) {
                    foreach ($view['checks'] as $slice_backup_row) {
                        if ($slice_backup_row['status'] === $slice_backup_status) {
                            $slice_backup_rows[] = $slice_backup_row;
                        }
                    }
                }
                foreach ($view['checks'] as $slice_backup_row) {
                    if (!in_array($slice_backup_row['status'], array('fail', 'warn', 'ok', 'info'), true)) {
                        $slice_backup_rows[] = $slice_backup_row;
                    }
                }
                $slice_backup_rows[] = array(
                    'id'     => 'probe',
                    'label'  => __('Backups hidden from the web', 'slice-backup'),
                    'value'  => __('Testing…', 'slice-backup'),
                    'status' => 'pending',
                    'help'   => '',
                );
                foreach ($slice_backup_rows as $slice_backup_row) :
                    ?>
                    <li class="slicebk-check-row is-<?php echo esc_attr($slice_backup_row['status']); ?>" data-check="<?php echo esc_attr($slice_backup_row['id']); ?>">
                        <span class="slicebk-badge slicebk-badge--<?php echo esc_attr($slice_backup_row['status']); ?>"><?php echo esc_html($slice_backup_status_labels[$slice_backup_row['status']] ?? '…'); ?></span>
                        <span class="slicebk-check-row__label"><?php echo esc_html($slice_backup_row['label']); ?></span>
                        <span class="slicebk-check-row__value"><?php echo esc_html($slice_backup_row['value']); ?></span>
                        <?php if ($slice_backup_row['help'] !== '' && in_array($slice_backup_row['status'], array('fail', 'warn'), true)) : ?>
                            <span class="slicebk-check-row__help">
                                <?php
                                /* translators: %s: advice from the system check. */
                                echo esc_html(sprintf(__('What to do: %s', 'slice-backup'), $slice_backup_row['help']));
                                ?>
                            </span>
                        <?php elseif ($slice_backup_row['help'] !== '') : ?>
                            <span class="slicebk-check-row__help"><?php echo esc_html($slice_backup_row['help']); ?></span>
                        <?php else : ?>
                            <span class="slicebk-check-row__help" hidden></span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <!-- HELP: best practices, then the same topics as the WordPress Help button. -->
    <section class="slicebk-panel" id="slicebk-panel-help" role="tabpanel" aria-labelledby="slicebk-tab-help" hidden>
        <div class="slicebk-layout slicebk-layout--narrow">
            <div class="slicebk-layout__main">
                <div class="slicebk-card">
                    <h2 class="slicebk-card__title"><?php esc_html_e('Best practices', 'slice-backup'); ?></h2>
                    <ul class="slicebk-list">
                        <li><?php esc_html_e('Keep at least one copy away from this server: download it, or add your own cloud storage.', 'slice-backup'); ?></li>
                        <li><?php esc_html_e('Encrypt backups that leave the server, and write the passphrase down. Nobody can recover it for you.', 'slice-backup'); ?></li>
                        <li><?php esc_html_e('Turn on a schedule, and look at Home now and then for failed or overdue backups.', 'slice-backup'); ?></li>
                        <li><?php esc_html_e('Before a big change, back up the database, or turn on recovery points before updates under Settings.', 'slice-backup'); ?></li>
                        <li><?php esc_html_e('Try a restore on a staging site. A verified backup is intact, but only a restore shows that it works on a server.', 'slice-backup'); ?></li>
                        <li><?php esc_html_e('Before restoring, make a full backup of this site: media and other copied files cannot be undone.', 'slice-backup'); ?></li>
                        <li><?php esc_html_e('Revoke a transfer key as soon as the transfer is done.', 'slice-backup'); ?></li>
                    </ul>
                </div>
                <div class="slicebk-card">
                    <h2 class="slicebk-card__title"><?php esc_html_e('Help topics', 'slice-backup'); ?></h2>
                    <?php foreach ((array) require SLICE_BACKUP_PATH . 'views/help-tabs.php' as $slice_backup_topic) : ?>
                        <details class="slicebk-details">
                            <summary><?php echo esc_html((string) $slice_backup_topic['title']); ?></summary>
                            <?php foreach ((array) $slice_backup_topic['paragraphs'] as $slice_backup_paragraph) : ?>
                                <p><?php echo esc_html((string) $slice_backup_paragraph); ?></p>
                            <?php endforeach; ?>
                        </details>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </section>

    <div class="slicebk-toasts" id="slicebk-toasts" aria-live="polite" aria-atomic="false"></div>

    <dialog class="slicebk-dialog" id="slicebk-dialog" aria-labelledby="slicebk-dialog-title">
        <form method="dialog">
            <h2 id="slicebk-dialog-title"></h2>
            <p id="slicebk-dialog-message"></p>
            <div class="slicebk-dialog__actions">
                <button type="submit" class="button" value="cancel"><?php esc_html_e('Cancel', 'slice-backup'); ?></button>
                <button type="submit" class="button button-primary" value="confirm" id="slicebk-dialog-confirm"></button>
            </div>
        </form>
    </dialog>
</div>
