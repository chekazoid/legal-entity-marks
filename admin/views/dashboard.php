<?php defined('ABSPATH') || exit; ?>
<div class="wrap">
    <h1><?php echo esc_html__('Marking for Foreign Agents and Listed Organizations', 'chekazoid-legal-entity-marks'); ?></h1>

    <?php
    $clem_rescan_state  = clem_plugin()->rescan->status();
    $clem_update_report = clem_plugin()->rescan->last_report();
    $clem_report_url    = admin_url('admin.php?page=clem-report&fresh=update');
    ?>

    <?php if ($clem_rescan_state && empty($clem_rescan_state['done'])) :
        $clem_next_run = wp_next_scheduled(CLEM_Rescan::HOOK);
        // Судим по тому, выполняются ли задачи, а не по константе в конфиге:
        // на сервере с системным cron DISABLE_WP_CRON - это норма
        $clem_cron_off  = !CLEM_Cron::looks_alive();
        $clem_cron_last = CLEM_Cron::last_run();
    ?>
        <div class="notice notice-info inline" style="margin:0 0 16px">
            <p>
                <strong><?php echo esc_html__('Scanning the archive after a registry update.', 'chekazoid-legal-entity-marks'); ?></strong>
                <?php echo esc_html__('Reviewed', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_rescan_state['offset']; ?>
                <?php echo esc_html__('of', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_rescan_state['total']; ?>
                (<?php echo (int) $clem_rescan_state['percent']; ?>%).
                <?php if ($clem_cron_off) : ?>
                    <br><strong><?php echo esc_html__('The scheduler may be stalled', 'chekazoid-legal-entity-marks'); ?></strong><?php echo esc_html__(': no jobs have run in more than two hours. Start the scan below or configure system cron to run WordPress jobs.', 'chekazoid-legal-entity-marks'); ?>
                <?php elseif ($clem_next_run) : ?>
                    <?php echo esc_html__('Next batch:', 'chekazoid-legal-entity-marks'); ?> <?php echo esc_html(date_i18n('H:i:s', $clem_next_run + (int) (get_option('gmt_offset') * HOUR_IN_SECONDS))); ?><?php echo esc_html__('. The scan runs in the background. You can close this page.', 'chekazoid-legal-entity-marks'); ?>
                    <?php if ($clem_cron_last) : ?>
                        <?php echo esc_html__('The scheduler is running. Last job:', 'chekazoid-legal-entity-marks'); ?>
                        <?php echo esc_html(human_time_diff($clem_cron_last) . __(' ago', 'chekazoid-legal-entity-marks')); ?>.
                    <?php endif; ?>
                <?php else : ?>
                    <?php echo esc_html__('No scheduled job was found. Start the scan manually.', 'chekazoid-legal-entity-marks'); ?>
                <?php endif; ?>
                <?php
                // Попытки идут, а счётчик стоит: запуск не доживает до конца.
                // Чаще всего это нехватка памяти на большом материале
                $clem_attempts = (int) ($clem_rescan_state['attempts'] ?? 0);
                if ($clem_attempts >= 3 && (int) $clem_rescan_state['offset'] === 0) : ?>
                    <br><strong><?php echo esc_html__('Attempts:', 'chekazoid-legal-entity-marks'); ?> <?php echo esc_html($clem_attempts); ?><?php echo esc_html__(', with no progress.', 'chekazoid-legal-entity-marks'); ?></strong>
                    <?php echo esc_html__('The scan appears to stop at the first batch, usually due to insufficient memory. Try increasing', 'chekazoid-legal-entity-marks'); ?> <code>WP_MEMORY_LIMIT</code><?php echo esc_html__('. Marking continues to use the previous scan results in the meantime.', 'chekazoid-legal-entity-marks'); ?>
                <?php endif; ?>
            </p>
            <p>
                <button type="button" class="button button-primary" id="clem-btn-rescan">
                    <?php echo esc_html__('Scan Archive Now', 'chekazoid-legal-entity-marks'); ?>
                </button>
                <span id="clem-rescan-status" class="clem-inline-status"></span>
            </p>
            <div class="clem-progress-bar" id="clem-rescan-bar" style="display:none">
                <div class="clem-progress-fill" id="clem-rescan-fill" style="width:0%"></div>
            </div>
        </div>
    <?php elseif (!empty($clem_update_report['at'])
        && ($clem_update_report['trigger'] ?? '') !== 'registry-update') : ?>
        <div class="notice notice-success inline" style="margin:0 0 16px">
            <p>
                <strong><?php echo esc_html__('Archive scan completed', 'chekazoid-legal-entity-marks'); ?> <?php echo esc_html($clem_update_report['at']); ?>.</strong>
                <?php echo esc_html__('Posts reviewed:', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_update_report['posts_scanned']; ?><?php echo esc_html__(', with mentions in:', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_update_report['with_matches']; ?>.
                <?php if ((int) $clem_update_report['links'] > 0) : ?>
                    <?php echo esc_html__('Links to listed resources found in:', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_update_report['links']; ?>
                    <?php echo esc_html__('in', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_update_report['with_links']; ?> <?php echo esc_html__('posts.', 'chekazoid-legal-entity-marks'); ?>
                <?php endif; ?>
                <br><?php echo esc_html__('New mentions found after the next registry update will appear here.', 'chekazoid-legal-entity-marks'); ?>
            </p>
        </div>
    <?php elseif (!empty($clem_update_report['at'])) : ?>
        <div class="notice notice-<?php echo (int) $clem_update_report['mentioned'] > 0 ? 'warning' : 'success'; ?> inline"
             style="margin:0 0 16px">
            <p>
                <strong><?php echo esc_html__('Archive scan completed', 'chekazoid-legal-entity-marks'); ?> <?php echo esc_html($clem_update_report['at']); ?>.</strong>
                <?php echo esc_html__('New registry entries:', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_update_report['new_entities']; ?>.
                <?php if ((int) $clem_update_report['mentioned'] > 0) : ?>
                    <?php echo esc_html__('Mentioned on this site:', 'chekazoid-legal-entity-marks'); ?> <strong><?php echo (int) $clem_update_report['mentioned']; ?></strong>
                    <?php echo esc_html__('in', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_update_report['mentioned_in']; ?> <?php echo esc_html__('posts.', 'chekazoid-legal-entity-marks'); ?>
                    <a href="<?php echo esc_url($clem_report_url); ?>"><?php echo esc_html__('View', 'chekazoid-legal-entity-marks'); ?></a>
                <?php else : ?>
                    <?php echo esc_html__('None of the new entries appear in the site\'s articles.', 'chekazoid-legal-entity-marks'); ?>
                <?php endif; ?>
                <?php if (!empty($clem_update_report['names'])) : ?>
                    <br><span style="color:#666"><?php echo esc_html__('New entries:', 'chekazoid-legal-entity-marks'); ?>
                    <?php echo esc_html(implode(', ', array_slice($clem_update_report['names'], 0, 5))); ?><?php
                        echo count($clem_update_report['names']) > 5 ? esc_html__(' and others', 'chekazoid-legal-entity-marks') : ''; ?></span>
                <?php endif; ?>
                <?php if ((int) $clem_update_report['links'] > 0) : ?>
                    <br><?php echo esc_html__('Links to listed resources found in:', 'chekazoid-legal-entity-marks'); ?> <strong><?php echo (int) $clem_update_report['links']; ?></strong>
                    <?php echo esc_html__('in', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_update_report['with_links']; ?> <?php echo esc_html__('posts.', 'chekazoid-legal-entity-marks'); ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=clem-banned-links')); ?>"><?php echo esc_html__('View', 'chekazoid-legal-entity-marks'); ?></a>
                <?php endif; ?>
            </p>
        </div>
    <?php endif; ?>

    <div class="clem-dashboard-grid">
        <?php
        $clem_counts     = clem_plugin()->entities->count_by_type();
        $clem_last_fetch = get_option('clem_last_fetch_time', __('never', 'chekazoid-legal-entity-marks'));
        $clem_version    = get_option('clem_list_version', __('not set', 'chekazoid-legal-entity-marks'));
        $error      = get_option('clem_last_fetch_error', '');

        global $wpdb;
        /* phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom registry storage or selected-column report/batch reads require wpdb; core post/metadata writes use WP APIs. Read current import/scan/admin state; a persistent result could be stale after an editorial update. */
        $clem_marked_posts = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value != ''", CLEM_META_KEY
        )) ;
        /* phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching */

        $clem_banned_sites_count = clem_plugin()->banned_sites->count();
        /* phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom registry storage or selected-column report/batch reads require wpdb; core post/metadata writes use WP APIs. Read current import/scan/admin state; a persistent result could be stale after an editorial update. */
        $clem_banned_links_posts = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value != ''",
            CLEM_BANNED_LINKS_META_KEY
        )) ;
        /* phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching */
        // Из них те, где ссылки действительно полагается убирать
        $clem_removable_posts = count(CLEM_Link_Scanner::posts_with_removable());
        ?>

        <div class="clem-card">
            <h2><?php echo esc_html__('Registries', 'chekazoid-legal-entity-marks'); ?></h2>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php echo esc_html__('Type', 'chekazoid-legal-entity-marks'); ?></th>
                        <th><?php echo esc_html__('Active', 'chekazoid-legal-entity-marks'); ?></th>
                        <th><?php echo esc_html__('Delisted', 'chekazoid-legal-entity-marks'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php
                    $clem_types = [
                        'inoagent'    => __('Foreign Agents', 'chekazoid-legal-entity-marks'),
                        'extremist'   => __('Extremist Orgs.', 'chekazoid-legal-entity-marks'),
                        'terrorist'   => __('Terrorist Orgs.', 'chekazoid-legal-entity-marks'),
                        'undesirable' => __('Undesirable Orgs.', 'chekazoid-legal-entity-marks'),
                        'fedsfm_person' => __('Individuals (Rosfinmonitoring)', 'chekazoid-legal-entity-marks'),
                    ];
                    $clem_total_active = 0;
                    foreach ($clem_types as $clem_key => $clem_label) :
                        $clem_active  = $clem_counts[$clem_key] ?? 0;
                        $clem_removed = $clem_counts[$clem_key . '_removed'] ?? 0;
                        $clem_total_active += $clem_active;
                    ?>
                        <tr>
                            <td><strong><?php echo esc_html($clem_label); ?></strong></td>
                            <td><?php echo esc_html($clem_active); ?></td>
                            <td><?php echo esc_html($clem_removed); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <tr>
                        <td><strong><?php echo esc_html__('Total', 'chekazoid-legal-entity-marks'); ?></strong></td>
                        <td><strong><?php echo esc_html($clem_total_active); ?></strong></td>
                        <td></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="clem-card">
            <h2><?php echo esc_html__('Status', 'chekazoid-legal-entity-marks'); ?></h2>
            <ul class="clem-status-list">
                <li>
                    <span class="clem-label"><?php echo esc_html__('Articles with marks:', 'chekazoid-legal-entity-marks'); ?></span>
                    <strong><?php echo esc_html($clem_marked_posts); ?></strong>
                </li>
                <li>
                    <span class="clem-label"><?php echo esc_html__('Listed resources:', 'chekazoid-legal-entity-marks'); ?></span>
                    <strong><?php echo esc_html($clem_banned_sites_count); ?></strong>
                </li>
                <li>
                    <span class="clem-label"><?php echo esc_html__('Articles linking to listed resources:', 'chekazoid-legal-entity-marks'); ?></span>
                    <strong><?php echo esc_html($clem_banned_links_posts); ?></strong>
                    <?php if ($clem_removable_posts !== $clem_banned_links_posts) : ?>
                        <span style="color:#777"><?php echo esc_html__(', with links eligible for removal:', 'chekazoid-legal-entity-marks'); ?>
                        <?php echo (int) $clem_removable_posts; ?></span>
                    <?php endif; ?>
                </li>
                <li>
                    <span class="clem-label"><?php echo esc_html__('Registry version:', 'chekazoid-legal-entity-marks'); ?></span>
                    <code><?php echo esc_html($clem_version); ?></code>
                </li>
                <li>
                    <span class="clem-label"><?php echo esc_html__('Last updated:', 'chekazoid-legal-entity-marks'); ?></span>
                    <?php echo esc_html($clem_last_fetch); ?>
                </li>
                <?php
                $clem_health = (array) get_option('clem_channel_health', []);
                if (!empty($clem_health['checked_at'])) : ?>
                <li>
                    <span class="clem-label"><?php echo esc_html__('Registry service:', 'chekazoid-legal-entity-marks'); ?></span>
                    <?php if (!empty($clem_health['ok'])) : ?>
                        <?php echo esc_html__('available', 'chekazoid-legal-entity-marks'); ?><?php if (!empty($clem_health['last_snapshot'])) : ?><?php echo esc_html__(', snapshot from', 'chekazoid-legal-entity-marks'); ?> <?php echo esc_html(date_i18n('d.m.Y',
                            strtotime($clem_health['last_snapshot']))); ?><?php endif; ?>
                    <?php else : ?>
                        <span style="color:#b32d2e"><?php echo esc_html__('unavailable', 'chekazoid-legal-entity-marks'); ?></span>
                        <?php echo esc_html($clem_health['error']); ?>
                    <?php endif; ?>
                </li>
                <?php endif; ?>
                <?php if (CLEM_People::enabled($settings ?? clem_plugin()->get_settings())) :
                    $clem_people_state = (array) get_option(CLEM_People::STATE, []);
                    $clem_people_success = (array) get_option(CLEM_People::SUCCESS, []); ?>
                <li>
                    <span class="clem-label"><?php echo esc_html__('Rosfinmonitoring list of individuals:', 'chekazoid-legal-entity-marks'); ?></span>
                    <?php if (!empty($clem_people_state['error'])) : ?>
                        <span class="clem-error"><?php echo esc_html($clem_people_state['error']); ?></span>
                    <?php elseif (!empty($clem_people_state['running'])) : ?>
                        <?php echo esc_html__('loading in the background:', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_people_state['offset']; ?> <?php echo esc_html__('of', 'chekazoid-legal-entity-marks'); ?> <?php echo (int) $clem_people_state['total']; ?> <?php echo esc_html__('full names', 'chekazoid-legal-entity-marks'); ?>
                    <?php elseif (!empty($clem_people_success['synced_at'])) : ?>
                        <?php echo esc_html__('loaded', 'chekazoid-legal-entity-marks'); ?> <?php echo esc_html($clem_people_success['synced_at']); ?><?php echo esc_html__(', snapshot from', 'chekazoid-legal-entity-marks'); ?> <?php echo esc_html($clem_people_success['fetched_at']); ?>
                    <?php else : ?>
                        <?php echo esc_html__('not yet loaded', 'chekazoid-legal-entity-marks'); ?>
                    <?php endif; ?>
                </li>
                <?php endif; ?>
                <?php
                // Откуда пришли данные: важно, когда официальный реестр молчит
                $clem_sources = (array) get_option('clem_last_fetch_sources', []);
                $clem_src_names = [
                    'official' => __('official registry', 'chekazoid-legal-entity-marks'),
                    'mirror'   => __('registry mirror', 'chekazoid-legal-entity-marks'),
                    'channel'  => __('registry service', 'chekazoid-legal-entity-marks'),
                    'local'    => __('local data', 'chekazoid-legal-entity-marks'),
                    'bundled'  => __('bundled registry', 'chekazoid-legal-entity-marks'),
                    'retained' => __('last verified list', 'chekazoid-legal-entity-marks'),
                    'none'     => __('no data', 'chekazoid-legal-entity-marks'),
                ];
                $clem_non_official = array_filter($clem_sources, static function ($v) {
                    return $v !== 'official';
                });
                if (!empty($clem_sources)) : ?>
                <li>
                    <span class="clem-label"><?php echo esc_html__('Data source:', 'chekazoid-legal-entity-marks'); ?></span>
                    <?php if (empty($clem_non_official)) : ?>
                        <?php echo esc_html__('official registries', 'chekazoid-legal-entity-marks'); ?>
                    <?php else : ?>
                        <?php $clem_parts = [];
                        foreach ($clem_non_official as $type => $clem_src) {
                            $clem_parts[] = (CLEM_Importer::REGISTRY_LABELS[$type] ?? $type)
                                . ' - ' . ($clem_src_names[$clem_src] ?? $clem_src);
                        }
                        echo esc_html(implode('; ', $clem_parts)); ?>
                    <?php endif; ?>
                </li>
                <?php endif; ?>
                <?php
                $clem_diagnostics = (array) get_option('clem_last_fetch_diagnostics', []);
                if (!empty($clem_diagnostics)) : ?>
                <li>
                    <details>
                        <summary><?php echo esc_html__('Source Diagnostics', 'chekazoid-legal-entity-marks'); ?></summary>
                        <?php foreach ($clem_diagnostics as $type => $clem_reasons) : ?>
                        <p>
                            <strong><?php echo esc_html(CLEM_Importer::REGISTRY_LABELS[$type] ?? $type); ?>:</strong>
                            <?php echo esc_html(implode('; ', (array) $clem_reasons)); ?>
                        </p>
                        <?php endforeach; ?>
                    </details>
                </li>
                <?php endif; ?>
                <?php if ($error && clem_plugin()->channel->is_enabled()) : ?>
                <li class="clem-error">
                    <span class="clem-label"><?php echo esc_html__('The last update was incomplete:', 'chekazoid-legal-entity-marks'); ?></span>
                    <?php echo esc_html($error); ?>
                </li>
                <?php endif; ?>
            </ul>
        </div>

        <div class="clem-card">
            <h2><?php echo esc_html__('Quick Actions', 'chekazoid-legal-entity-marks'); ?></h2>
            <p>
                <button type="button" class="button button-primary" id="clem-btn-fetch"
                        <?php disabled(!clem_plugin()->channel->is_enabled()); ?>>
                    <?php echo esc_html__('Update Registries', 'chekazoid-legal-entity-marks'); ?>
                </button>
                <span id="clem-fetch-status" class="clem-inline-status"></span>
                <?php if (!clem_plugin()->channel->is_enabled()) : ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=clem-settings#clem-channel-url')); ?>">
                        <?php echo esc_html__('Enable Registry Service', 'chekazoid-legal-entity-marks'); ?>
                    </a>
                <?php endif; ?>
            </p>
            <p>
                <a href="<?php echo esc_url(admin_url('admin.php?page=clem-scanner')); ?>" class="button">
                    <?php echo esc_html__('Run Scanner', 'chekazoid-legal-entity-marks'); ?>
                </a>
            </p>
            <p>
                <a href="<?php echo esc_url(admin_url('admin.php?page=clem-banned-links')); ?>" class="button">
                    <?php echo esc_html__('Scan Links', 'chekazoid-legal-entity-marks'); ?>
                </a>
            </p>
            <p>
                <button type="button" class="button" id="clem-btn-purge">
                    <?php echo esc_html__('Clear Cache', 'chekazoid-legal-entity-marks'); ?>
                </button>
                <span id="clem-purge-status" class="clem-inline-status"></span>
            </p>
            <p>
                <button type="button" class="button" id="clem-btn-rescan-start">
                    <?php echo esc_html__('Scan Archive', 'chekazoid-legal-entity-marks'); ?>
                </button>
                <span id="clem-rescan-start-status" class="clem-inline-status"></span>
            </p>
        </div>
    </div>
</div>
