<?php
defined('ABSPATH') || exit;

class CLEM_Admin {

    private $screens = [];

    public function __construct() {
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_notices', [$this, 'show_notices']);
        add_action('admin_init', [$this, 'handle_actions']);

        add_action('wp_ajax_clem_save_entity', [$this, 'ajax_save_entity']);
        add_action('wp_ajax_clem_delete_entity', [$this, 'ajax_delete_entity']);
        add_action('wp_ajax_clem_fetch_registries', [$this, 'ajax_fetch_registries']);
        add_action('wp_ajax_clem_purge_cache', [$this, 'ajax_purge_cache']);
        add_action('wp_ajax_clem_rescan_step', [$this, 'ajax_rescan_step']);
        add_action('wp_ajax_clem_check_channel', [$this, 'ajax_check_channel']);
        add_action('wp_ajax_clem_register_site', [$this, 'ajax_register_site']);

        add_action('wp_ajax_clem_save_banned_site', [$this, 'ajax_save_banned_site']);
        add_action('wp_ajax_clem_delete_banned_site', [$this, 'ajax_delete_banned_site']);
        add_action('wp_ajax_clem_import_banned_sites', [$this, 'ajax_import_banned_sites']);
    }

    public function register_menu() {
        $hook = add_menu_page(
            __('Marking', 'chekazoid-legal-entity-marks'),
            __('Marking', 'chekazoid-legal-entity-marks'),
            'manage_options',
            'clem-dashboard',
            [$this, 'page_dashboard'],
            'dashicons-warning',
            80
        );

        $this->screens[$hook] = 'dashboard';

        add_submenu_page('clem-dashboard', __('Overview', 'chekazoid-legal-entity-marks'), __('Overview', 'chekazoid-legal-entity-marks'), 'manage_options', 'clem-dashboard', [$this, 'page_dashboard']);
        $hook = add_submenu_page('clem-dashboard', __('Registry', 'chekazoid-legal-entity-marks'), __('Registry', 'chekazoid-legal-entity-marks'), 'manage_options', 'clem-entities', [$this, 'page_entities']);
        $this->screens[$hook] = 'entities';
        $hook = add_submenu_page('clem-dashboard', __('Scanner', 'chekazoid-legal-entity-marks'), __('Scanner', 'chekazoid-legal-entity-marks'), 'manage_options', 'clem-scanner', [$this, 'page_scanner']);
        $this->screens[$hook] = 'scanner';
        $hook = add_submenu_page('clem-dashboard', __('Links', 'chekazoid-legal-entity-marks'), __('Links', 'chekazoid-legal-entity-marks'), 'manage_options', 'clem-banned-links', [$this, 'page_banned_links']);
        $this->screens[$hook] = 'banned-links';
        $hook = add_submenu_page('clem-dashboard', __('Mentions', 'chekazoid-legal-entity-marks'), __('Mentions', 'chekazoid-legal-entity-marks'), 'manage_options', 'clem-report', [$this, 'page_report']);
        $this->screens[$hook] = 'report';
        $hook = add_submenu_page('clem-dashboard', __('Media Brands', 'chekazoid-legal-entity-marks'), __('Media Brands', 'chekazoid-legal-entity-marks'), 'manage_options', 'clem-brands', [$this, 'page_brands']);
        $this->screens[$hook] = 'brands';
        $hook = add_submenu_page('clem-dashboard', __('Settings', 'chekazoid-legal-entity-marks'), __('Settings', 'chekazoid-legal-entity-marks'), 'manage_options', 'clem-settings', [$this, 'page_settings']);
        $this->screens[$hook] = 'settings';
    }

    public function enqueue_assets($hook) {
        $screen = $this->screens[$hook] ?? '';
        if ($screen === '') {
            return;
        }
        wp_enqueue_style('clem-admin', CLEM_URL . 'admin/css/admin.css', [], CLEM_VERSION);

        if (!in_array($screen, ['dashboard', 'entities', 'scanner', 'banned-links', 'settings'], true)) {
            return;
        }

        $handle = 'clem-admin-' . $screen;
        wp_enqueue_script($handle, CLEM_URL . 'admin/js/' . $screen . '.js', ['wp-i18n'], CLEM_VERSION, true);
        wp_set_script_translations($handle, 'chekazoid-legal-entity-marks', CLEM_DIR . 'languages');
        $config = [
            'ajaxUrl'   => admin_url('admin-ajax.php'),
            'nonce'     => wp_create_nonce('clem_scan_nonce'),
            'crudNonce' => wp_create_nonce('clem_crud_nonce'),
        ];
        if ($screen === 'settings') {
            $config['presets'] = CLEM_Plugin::get_presets();
        }
        wp_add_inline_script($handle, 'window.clemAdmin = ' . wp_json_encode(
            $config,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        ) . ';', 'before');
    }

    public function page_dashboard() {
        include CLEM_DIR . 'admin/views/dashboard.php';
    }

    public function page_entities() {
        include CLEM_DIR . 'admin/views/entities.php';
    }

    public function page_scanner() {
        include CLEM_DIR . 'admin/views/scanner.php';
    }

    public function page_banned_links() {
        include CLEM_DIR . 'admin/views/banned-links.php';
    }

    public function page_settings() {
        include CLEM_DIR . 'admin/views/settings.php';
    }

    public function page_report() {
        include CLEM_DIR . 'admin/views/report.php';
    }

    public function page_brands() {
        include CLEM_DIR . 'admin/views/brands.php';
    }

    /**
     * Выгрузка отчёта «Упоминания» в CSV.
     */
    private function handle_report_export() {
        if (sanitize_key(wp_unslash($_GET['clem_export'] ?? '')) !== 'csv' || !current_user_can('manage_options')) {
            return;
        }
        check_admin_referer('clem_export_csv');

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=clem-mentions-'
            . gmdate('Y-m-d') . '.csv');

        // Отборы те же, что на экране: иначе выгрузка молча отдаёт другое
        $fresh  = sanitize_text_field(wp_unslash($_GET['fresh'] ?? ''));
        $update = clem_plugin()->rescan->last_report();
        $since  = '';
        if ($fresh === 'update' && !empty($update['since'])) {
            $since = $update['since'];
        } elseif ($fresh === '30') {
            $since = gmdate('Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS);
        }

        clem_plugin()->report->export_csv([
            'registry'   => sanitize_text_field(wp_unslash($_GET['registry'] ?? '')),
            'mode'       => sanitize_text_field(wp_unslash($_GET['mode'] ?? 'all')),
            'search'     => sanitize_text_field(wp_unslash($_GET['s'] ?? '')),
            'since'      => $since,
            'links_only' => !empty($_GET['links_only']),
        ]);
        exit;
    }

    /**
     * Сохранение брендовых правил со страницы «Бренды СМИ».
     */
    private function handle_brand_actions() {
        if (!isset($_POST['clem_brands_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['clem_brands_nonce'])), 'clem_save_brands')
            || !current_user_can('manage_options')) {
            return;
        }

        $rules = [];
        foreach ((array) map_deep(wp_unslash($_POST['clem_brand'] ?? []), 'sanitize_text_field') as $row) {
            if (!is_array($row)) {
                continue;
            }
            $match = $row['match'] ?? '';
            if ($match === '' || !empty($row['delete'])) {
                continue;
            }
            $split = static function ($raw) {
                return array_filter(array_map('trim', explode(',', sanitize_text_field($raw))));
            };
            $rules[] = [
                'match'   => $match,
                'aliases' => $split($row['aliases'] ?? ''),
                'quoted'  => $split($row['quoted'] ?? ''),
                'note'    => ($row['note'] ?? ''),
                'status'  => ($row['status'] ?? ''),
                'enabled' => !empty($row['enabled']),
            ];
        }

        clem_plugin()->brands->save_rules($rules);

        // Правила меняют алиасы сущностей, поэтому сразу применяем
        $result = clem_plugin()->importer->apply_brand_aliases();

        add_settings_error('clem_brands', 'saved',
            __('Rules saved. Aliases applied: ', 'chekazoid-legal-entity-marks') . (int) $result['applied']
            . __('. Rescan your articles to apply the changes.', 'chekazoid-legal-entity-marks'), 'success');

        if (!empty($result['unmatched'])) {
            add_settings_error('clem_brands', 'unmatched',
                __('No registry entries were found. Check the text in "Search in Name": ', 'chekazoid-legal-entity-marks')
                . implode('; ', array_map('esc_html', $result['unmatched'])), 'warning');
        }
    }

    public function show_notices() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $error = get_option('clem_last_fetch_error', '');
        if (clem_plugin()->channel->is_enabled() && !empty($error)) {
            $last = get_option('clem_last_fetch_time', '');
            echo '<div class="notice notice-warning"><p><strong>' . esc_html__('Marking:', 'chekazoid-legal-entity-marks') . '</strong> '
                . esc_html__('Some registries could not be updated. ', 'chekazoid-legal-entity-marks') . esc_html($error)
                . ($last ? ' (' . esc_html($last) . ')' : '')
                . '</p></div>';
        }

        global $wpdb;
        $table = $wpdb->prefix . CLEM_TABLE;
        if (clem_plugin()->database->table_exists()) {
            /* phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from WordPress; values are parameterized, and SQL fragments are fixed/allowlisted or generated placeholders. Custom registry storage or selected-column report/batch reads require wpdb; core post/metadata writes use WP APIs. Read current import/scan/admin state; a persistent result could be stale after an editorial update. */
            $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table WHERE is_active = 1") ;
            /* phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared */
            if ($count === 0) {
                echo '<div class="notice notice-error"><p><strong>' . esc_html__('Marking:', 'chekazoid-legal-entity-marks') . '</strong> '
                    . esc_html__('The entity registry is empty. Go to Marking > Overview to import data.', 'chekazoid-legal-entity-marks')
                    . '</p></div>';
            }
        }

        $this->show_update_notice();
        $this->show_stale_notice();
    }

    /**
     * Что принесло последнее обновление реестров.
     *
     * Организация, о которой вчера писали свободно, сегодня может оказаться
     * в реестре, а публикация со ссылкой на неё никуда не делась. Поэтому итог
     * проверки архива показываем на всех страницах, пока его не закроют.
     */
    private function show_update_notice() {
        $report = clem_plugin()->rescan->last_report();
        if (empty($report['at']) || (int) $report['mentioned'] < 1) {
            return;
        }
        if (get_option('clem_update_notice_seen') === $report['at']) {
            return;
        }

        $report_url = admin_url('admin.php?page=clem-report&fresh=update');
        $hide_url   = wp_nonce_url(
            add_query_arg('clem_hide_update', '1', admin_url('admin.php?page=clem-dashboard')),
            'clem_hide_update'
        );

        echo '<div class="notice notice-warning"><p><strong>' . esc_html__('Marking:', 'chekazoid-legal-entity-marks') . '</strong> ';
        printf(
            /* translators: 1: newly mentioned registry entries, 2: number of articles. */
            esc_html__('The registry update found %1$d newly listed organizations in %2$d posts.', 'chekazoid-legal-entity-marks'),
            (int) $report['mentioned'], (int) $report['mentioned_in']
        );
        echo ' <a href="' . esc_url($report_url) . '">' . esc_html__('View List', 'chekazoid-legal-entity-marks') . '</a> · '
            . '<a href="' . esc_url($hide_url) . '">' . esc_html__('Dismiss', 'chekazoid-legal-entity-marks') . '</a></p></div>';
    }

    /**
     * Реестры давно (или ни разу) не обновлялись из источников.
     *
     * Обычная причина - не работает WP-Cron, и тогда данные тихо устаревают:
     * встроенный снимок остаётся с даты сборки плагина, а новых иноагентов
     * в нём нет. Молчаливую деградацию и делаем заметной.
     */
    private function show_stale_notice() {
        if (!clem_plugin()->channel->is_enabled()) {
            return;
        }
        $stale_days = (int) apply_filters('clem_stale_days', 30);
        $last       = get_option('clem_last_fetch_time', '');
        $now        = current_time('timestamp');
        $dashboard  = admin_url('admin.php?page=clem-dashboard');
        $message    = '';

        if (empty($last)) {
            // На свежей установке фетч ставится в очередь и проходит за минуты,
            // поэтому не паникуем сразу после установки
            $installed = get_option('clem_installed_at', '');
            $since     = $installed ? strtotime($installed) : 0;
            if ($since && ($now - $since) > 2 * DAY_IN_SECONDS) {
                $message = __('The registries have never been updated from their sources. The plugin was installed ', 'chekazoid-legal-entity-marks')
                    . human_time_diff($since, $now)
                    . __(' ago. WP-Cron may be unavailable, so the registries may still contain data from the plugin release.', 'chekazoid-legal-entity-marks');
            }
        } else {
            $ts = strtotime($last);
            if ($ts && ($now - $ts) > $stale_days * DAY_IN_SECONDS) {
                $message = __('The registries were last updated ', 'chekazoid-legal-entity-marks') . human_time_diff($ts, $now)
                    . __('. This usually means WP-Cron is unavailable.', 'chekazoid-legal-entity-marks');
            }
        }

        if ($message === '') {
            return;
        }

        echo '<div class="notice notice-warning"><p><strong>' . esc_html__('Marking:', 'chekazoid-legal-entity-marks') . '</strong> '
            . esc_html($message) . ' <a href="' . esc_url($dashboard) . '">' . esc_html__('Update Now', 'chekazoid-legal-entity-marks')
            . '</a> ' . esc_html__('or run', 'chekazoid-legal-entity-marks') . ' <code>wp clem fetch --source=all</code>.</p></div>';
    }

    public function handle_actions() {
        $this->handle_brand_actions();
        $this->handle_report_export();

        if (isset($_GET['clem_hide_update']) && current_user_can('manage_options')) {
            check_admin_referer('clem_hide_update');
            $report = clem_plugin()->rescan->last_report();
            update_option('clem_update_notice_seen', $report['at'] ?? '', false);
        }

        if (!isset($_POST['clem_settings_nonce'])) {
            return;
        }
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['clem_settings_nonce'])), 'clem_save_settings')) {
            return;
        }
        if (!current_user_can('manage_options')) {
            return;
        }

        $settings = clem_plugin()->get_settings();

        if (isset($_POST['clem_post_types'])) {
            $settings['post_types'] = array_map('sanitize_text_field', (array) wp_unslash($_POST['clem_post_types']));
        }
        if (isset($_POST['clem_filter_priority'])) {
            $settings['filter_priority'] = (int) sanitize_text_field(wp_unslash($_POST['clem_filter_priority']));
        }
        if (isset($_POST['clem_accent_color'])) {
            $settings['accent_color'] = sanitize_hex_color(wp_unslash($_POST['clem_accent_color'])) ?: '#f88c00';
        }
        if (isset($_POST['clem_disclaimer_bg'])) {
            $settings['disclaimer_bg'] = sanitize_hex_color(wp_unslash($_POST['clem_disclaimer_bg'])) ?: '#fff9f0';
        }
        if (isset($_POST['clem_disclaimer_border'])) {
            $settings['disclaimer_border'] = sanitize_hex_color(wp_unslash($_POST['clem_disclaimer_border'])) ?: '#f88c00';
        }
        if (isset($_POST['clem_cron_interval'])) {
            $settings['cron_interval'] = sanitize_text_field(wp_unslash($_POST['clem_cron_interval']));
        }
        $settings['auto_scan_on_publish'] = !empty($_POST['clem_auto_scan']);
        $settings['editor_review_warning'] = !empty($_POST['clem_editor_review_warning']);

        // Профиль сайта и реестры
        $preset = sanitize_text_field(wp_unslash($_POST['clem_preset'] ?? 'manual'));
        $preset = isset(CLEM_Plugin::PRESETS[$preset]) ? $preset : 'manual';
        $settings['preset'] = $preset;

        if (CLEM_Plugin::PRESETS[$preset]['mark'] !== null) {
            // Галочки профиля приходят отключёнными и браузером не отправляются,
            // поэтому берём их из самого профиля, а не из формы
            $settings['mark_registries']  = CLEM_Plugin::PRESETS[$preset]['mark'];
            $settings['track_registries'] = CLEM_Plugin::PRESETS[$preset]['track'];
        } elseif (isset($_POST['clem_registries_present'])) {
            $settings['mark_registries'] = array_values(array_intersect(
                CLEM_Plugin::REGISTRY_TYPES,
                array_map('sanitize_text_field', (array) wp_unslash($_POST['clem_mark_registries'] ?? []))
            ));
            $settings['track_registries'] = array_values(array_intersect(
                CLEM_Plugin::REGISTRY_TYPES,
                array_map('sanitize_text_field', (array) wp_unslash($_POST['clem_track_registries'] ?? []))
            ));
        }
        // Переключение на «Вручную» без работающего скрипта оставляет то, что было:
        // иначе форма молча снимала бы всю маркировку с сайта

        $settings['link_registries'] = array_values(array_intersect(
            CLEM_Plugin::REGISTRY_TYPES,
            array_map('sanitize_text_field', (array) wp_unslash($_POST['clem_link_registries'] ?? []))
        ));

        $old_people_config = [$settings['fedsfm_people_mode'], $settings['channel_enabled'],
            $settings['channel_url'], $settings['channel_token']];
        $people_mode = sanitize_text_field(wp_unslash($_POST['clem_fedsfm_people_mode'] ?? 'off'));
        $settings['fedsfm_people_mode'] = in_array($people_mode, CLEM_Plugin::PEOPLE_MODES, true)
            ? $people_mode : 'off';

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalize_url() validates the HTTPS address and rejects malformed input before any use.
        $url = CLEM_Channel::normalize_url(wp_unslash($_POST['clem_channel_url'] ?? ''));
        $url_changed = $settings['channel_url'] !== $url;
        $settings['channel_enabled'] = $url !== '' && !$url_changed && !empty($_POST['clem_channel_enabled']);
        if ($url !== '') {
            $settings['channel_url'] = $url;
        }
        $settings['channel_consent_url'] = $settings['channel_enabled'] ? $url : '';
        $settings['stats_enabled'] = $settings['channel_enabled'] && !empty($_POST['clem_stats_enabled']);
        $settings['stats_consent_at'] = $settings['stats_enabled']
            ? ($settings['stats_consent_at'] ?: current_time('mysql', true)) : '';
        $settings['delete_data_on_uninstall'] = !empty($_POST['clem_delete_data']);

        $token_input = sanitize_text_field(wp_unslash($_POST['clem_channel_token'] ?? ''));
        if (($url !== '' && $url_changed) || !empty($_POST['clem_channel_token_clear'])) {
            $settings['channel_token'] = '';
        }
        if ($url !== '' && $token_input !== '' && empty($_POST['clem_channel_token_clear'])) {
            $settings['channel_token'] = sanitize_text_field($token_input);
        }

        unset($settings['registries']); // пересоберётся из mark_registries

        // Морфология: словоформы и правило для одиночной фамилии
        $old_forms   = $settings['match_word_forms'];
        $old_surname = $settings['surname_mode'];
        $settings['match_word_forms'] = !empty($_POST['clem_match_word_forms']);
        $mode = sanitize_text_field(wp_unslash($_POST['clem_surname_mode'] ?? 'confirmed'));
        $settings['surname_mode'] = in_array($mode, CLEM_Plugin::SURNAME_MODES, true)
            ? $mode
            : 'confirmed';
        $morphology_changed = ($old_forms !== $settings['match_word_forms'])
            || ($old_surname !== $settings['surname_mode']);

        // Дополнительные поля записи
        $old_extra = [$settings['extra_fields_mode'], $settings['extra_fields']];
        $mode_extra = sanitize_text_field(wp_unslash($_POST['clem_extra_fields_mode'] ?? 'off'));
        $settings['extra_fields_mode'] = in_array($mode_extra, ['off', 'selected', 'all'], true)
            ? $mode_extra : 'off';
        $settings['extra_fields'] = array_map('sanitize_text_field',
            (array) wp_unslash($_POST['clem_extra_fields'] ?? []));
        if ($old_extra !== [$settings['extra_fields_mode'], $settings['extra_fields']]) {
            $morphology_changed = true; // нужен перескан: изменился объём текста
        }

        // Маркировка исключённых из реестра
        $old_excluded = $settings['mark_excluded'];
        $settings['mark_excluded'] = !empty($_POST['clem_mark_excluded']);
        if ($old_excluded !== $settings['mark_excluded']) {
            $morphology_changed = true; // требует пересканирования
        }

        // Контекстный режим для иноагентов
        $settings['inoagent_context_only'] = !empty($_POST['clem_inoagent_context_only']);
        $posted_triggers = array_map('sanitize_text_field', (array) wp_unslash($_POST['clem_context_triggers'] ?? []));
        $old_triggers    = $settings['context_triggers'];
        $new_triggers    = [];
        foreach (CLEM_Plugin::CONTEXT_TRIGGERS as $trigger) {
            $new_triggers[$trigger] = in_array($trigger, $posted_triggers, true);
        }
        $settings['context_triggers'] = $new_triggers;

        clem_plugin()->update_settings($settings);

        clem_plugin()->cron->clear_events();
        clem_plugin()->cron->schedule_events();
        clem_plugin()->rescan->resume();
        if ($url_changed) {
            delete_option('clem_channel_health');
            delete_option('clem_last_fetch_error');
            delete_option('clem_last_fetch_diagnostics');
        }
        clem_plugin()->entities->flush_cache();
        $people_config = [$settings['fedsfm_people_mode'], $settings['channel_enabled'],
            $settings['channel_url'], $settings['channel_token']];
        if ($settings['fedsfm_people_mode'] === 'off') {
            clem_plugin()->people->cancel();
        } else {
            $people_state = (array) get_option(CLEM_People::STATE, []);
            $restart_people = $old_people_config[0] === 'off'
                || array_slice($people_config, 1) !== array_slice($old_people_config, 1);
            if ($restart_people || !empty($people_state['running']) || !empty($people_state['error'])
                || !get_option(CLEM_People::SUCCESS)) {
                clem_plugin()->people->queue($restart_people);
            }
        }

        // Кеш страниц держит старую разметку дисклеймеров
        clem_plugin()->cache->purge_all_marked();

        add_settings_error('clem_settings', 'saved', __('Settings saved.', 'chekazoid-legal-entity-marks'), 'success');

        if ($morphology_changed
            || ($new_triggers !== $old_triggers && $settings['inoagent_context_only'])) {
            add_settings_error(
                'clem_settings',
                'rescan',
                __('Matching rules changed. Rescan your articles on the Scanner page, ', 'chekazoid-legal-entity-marks')
                . __('since previously scanned articles still have their old results.', 'chekazoid-legal-entity-marks'),
                'warning'
            );
        }

        $fresh = clem_plugin()->get_settings();
        if (empty($fresh['mark_registries']) && empty($fresh['track_registries'])) {
            add_settings_error(
                'clem_settings',
                'no_registries',
                __('Select a registry to start marking or monitoring mentions.', 'chekazoid-legal-entity-marks'),
                'warning'
            );
        } elseif (empty($fresh['mark_registries'])) {
            add_settings_error(
                'clem_settings',
                'track_only',
                __('Marking is disabled. You can still find results on the Mentions page.', 'chekazoid-legal-entity-marks'),
                'info'
            );
        }
    }

    public function ajax_save_entity() {
        check_ajax_referer('clem_crud_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Access denied', 'chekazoid-legal-entity-marks'));
        }

        $id   = absint(wp_unslash($_POST['id'] ?? 0));
        $data = [
            'type'        => sanitize_text_field(wp_unslash($_POST['type'] ?? 'inoagent')),
            'name'        => sanitize_text_field(wp_unslash($_POST['name'] ?? '')),
            'aliases'     => array_filter(array_map('trim', explode("\n", sanitize_textarea_field(wp_unslash($_POST['aliases'] ?? ''))))),
            'is_person'   => absint(wp_unslash($_POST['is_person'] ?? 0)),
            'status_text' => sanitize_text_field(wp_unslash($_POST['status_text'] ?? '')),
            'is_active'   => absint(wp_unslash($_POST['is_active'] ?? 1)),
        ];

        if (empty($data['name'])) {
            wp_send_json_error(__('Enter a name', 'chekazoid-legal-entity-marks'));
        }
        if (!in_array($data['type'], CLEM_Plugin::REGISTRY_TYPES, true)) {
            wp_send_json_error(__('Invalid registry type.', 'chekazoid-legal-entity-marks'));
        }
        if ($data['type'] === 'fedsfm_person') {
            $data['is_person'] = 1;
        }

        if ($id > 0) {
            clem_plugin()->entities->update($id, $data);
            wp_send_json_success(['id' => $id, 'action' => 'updated']);
        } else {
            $new_id = clem_plugin()->entities->insert($data);
            if ($new_id) {
                wp_send_json_success(['id' => $new_id, 'action' => 'created']);
            } else {
                wp_send_json_error(__('Could not create the entry', 'chekazoid-legal-entity-marks'));
            }
        }
    }

    public function ajax_delete_entity() {
        check_ajax_referer('clem_crud_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Access denied', 'chekazoid-legal-entity-marks'));
        }

        $id = absint(wp_unslash($_POST['id'] ?? 0));
        if ($id > 0) {
            clem_plugin()->entities->delete($id);
            wp_send_json_success(['id' => $id]);
        } else {
            wp_send_json_error(__('Invalid ID', 'chekazoid-legal-entity-marks'));
        }
    }

    public function ajax_fetch_registries() {
        check_ajax_referer('clem_crud_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Access denied', 'chekazoid-legal-entity-marks'));
        }

        if (!clem_plugin()->channel->is_enabled()) {
            wp_send_json_error(['message' => CLEM_Channel::disabled_message()]);
        }

        $errors  = clem_plugin()->importer->fetch_all();
        $domains = (int) clem_plugin()->importer->last_fetch_domains;
        $extra   = $domains > 0
            ? __('. Domains added from registry entries: ', 'chekazoid-legal-entity-marks') . $domains
            : '';

        if (clem_plugin()->importer->last_fetch_updated) {
            $extra .= __('. The archive scan is running in the background', 'chekazoid-legal-entity-marks');
        }
        $success_message = __('All registries updated', 'chekazoid-legal-entity-marks');
        if (CLEM_People::enabled(clem_plugin()->get_settings())) {
            $success_message = __('Main registries updated', 'chekazoid-legal-entity-marks');
            $people_state = (array) get_option(CLEM_People::STATE, []);
            $extra .= !empty($people_state['error'])
                ? __('. The Rosfinmonitoring list of individuals could not be updated: ', 'chekazoid-legal-entity-marks') . $people_state['error']
                : __('. The Rosfinmonitoring list of individuals updates separately in the background', 'chekazoid-legal-entity-marks');
        }

        if (empty($errors)) {
            wp_send_json_success(['message' => $success_message . $extra]);
        } else {
            wp_send_json_success(['message' => __('Completed with errors', 'chekazoid-legal-entity-marks') . $extra, 'errors' => $errors]);
        }
    }

    /**
     * Шаг проверки архива по требованию.
     *
     * Очередь рассчитана на WP-Cron, но он срабатывает только при заходах
     * на сайт, а на части хостингов отключён вовсе. Кнопка в админке даёт
     * прогнать архив вручную, не дожидаясь крона.
     */
    public function ajax_rescan_step() {
        check_ajax_referer('clem_crud_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Access denied', 'chekazoid-legal-entity-marks'));
        }

        if (!empty($_POST['start'])) {
            clem_plugin()->rescan->enqueue('manual', current_time('mysql'));
        }

        clem_plugin()->rescan->run();
        $state = clem_plugin()->rescan->status();

        wp_send_json_success([
            'offset'  => (int) ($state['offset'] ?? 0),
            'total'   => (int) ($state['total'] ?? 0),
            'percent' => (int) ($state['percent'] ?? 100),
            'done'    => !empty($state['done']),
        ]);
    }

    /**
     * Проверка канала реестров из админки.
     * Токен в ответ не попадает: наружу идут только состояние и дата среза.
     */
    public function ajax_check_channel() {
        check_ajax_referer('clem_crud_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Access denied', 'chekazoid-legal-entity-marks'));
        }

        if (!clem_plugin()->channel->is_enabled()) {
            wp_send_json_error(CLEM_Channel::disabled_message());
        }
        $health = clem_plugin()->channel->check_health();
        $lines  = [];

        if ($health['ok']) {
            $snapshot = $health['last_snapshot'] !== ''
                ? date_i18n('d.m.Y H:i', strtotime($health['last_snapshot']))
                : __('No date specified', 'chekazoid-legal-entity-marks');
            $lines[] = __('Service available. Latest snapshot: ', 'chekazoid-legal-entity-marks') . $snapshot;
        } else {
            $lines[] = __('Service unavailable: ', 'chekazoid-legal-entity-marks') . $health['error'];
        }

        // Пробуем самый маленький реестр: выгрузки открыты, токен для них не нужен
        $probe = clem_plugin()->channel->fetch('terrorist');
        $lines[] = isset($probe['error'])
            ? __('Export failed: ', 'chekazoid-legal-entity-marks') . $probe['error']
            : __('Test export: ', 'chekazoid-legal-entity-marks') . (int) $probe['count'] . __(' entries', 'chekazoid-legal-entity-marks');

        if (!clem_plugin()->channel->has_token()) {
            $lines[] = __('These registries do not require a token', 'chekazoid-legal-entity-marks');
        }

        wp_send_json_success(['message' => implode('. ', $lines)]);
    }

    /**
     * Регистрация сайта у автора. Только по нажатию кнопки и только тем
     * составом, который человек увидел на странице настроек.
     */
    public function ajax_register_site() {
        check_ajax_referer('clem_crud_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Access denied', 'chekazoid-legal-entity-marks'));
        }

        $email  = sanitize_email(wp_unslash($_POST['email'] ?? ''));
        $result = clem_plugin()->channel->register_site($email);

        if (empty($result['ok'])) {
            wp_send_json_error($result['message']);
        }
        wp_send_json_success(['message' => $result['message']]);
    }

    public function ajax_purge_cache() {
        check_ajax_referer('clem_crud_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Access denied', 'chekazoid-legal-entity-marks'));
        }

        clem_plugin()->entities->flush_cache();
        $purged = clem_plugin()->cache->purge_all_marked();
        wp_send_json_success(['purged' => $purged]);
    }

    public function ajax_save_banned_site() {
        check_ajax_referer('clem_crud_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Access denied', 'chekazoid-legal-entity-marks'));
        }

        $id   = absint(wp_unslash($_POST['id'] ?? 0));
        $data = [
            'domain'    => sanitize_text_field(wp_unslash($_POST['domain'] ?? '')),
            'label'     => sanitize_text_field(wp_unslash($_POST['label'] ?? '')),
            'registry'  => sanitize_text_field(wp_unslash($_POST['registry'] ?? '')),
            'entity_id' => absint(wp_unslash($_POST['entity_id'] ?? 0)) ?: null,
        ];

        if (empty($data['domain'])) {
            wp_send_json_error(__('Enter a domain', 'chekazoid-legal-entity-marks'));
        }

        $target = CLEM_Banned_Sites::split_target($data['domain']);
        if ($target['account'] === '' && CLEM_Banned_Sites::requires_account($target['domain'])) {
            wp_send_json_error(__('Enter a link to a specific account on the platform.', 'chekazoid-legal-entity-marks'));
        }

        if ($id > 0) {
            if (clem_plugin()->banned_sites->update($id, $data) === false) {
                wp_send_json_error(__('Could not save the entry', 'chekazoid-legal-entity-marks'));
            }
            wp_send_json_success(['id' => $id, 'action' => 'updated']);
        } else {
            $new_id = clem_plugin()->banned_sites->insert($data);
            if ($new_id) {
                wp_send_json_success(['id' => $new_id, 'action' => 'created']);
            } else {
                wp_send_json_error(__('Could not create the entry. The domain may already exist.', 'chekazoid-legal-entity-marks'));
            }
        }
    }

    public function ajax_delete_banned_site() {
        check_ajax_referer('clem_crud_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Access denied', 'chekazoid-legal-entity-marks'));
        }

        $id = absint(wp_unslash($_POST['id'] ?? 0));
        if ($id > 0) {
            clem_plugin()->banned_sites->delete($id);
            wp_send_json_success(['id' => $id]);
        } else {
            wp_send_json_error(__('Invalid ID', 'chekazoid-legal-entity-marks'));
        }
    }

    public function ajax_import_banned_sites() {
        check_ajax_referer('clem_crud_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(__('Access denied', 'chekazoid-legal-entity-marks'));
        }

        $raw   = sanitize_textarea_field(wp_unslash($_POST['domains'] ?? ''));
        $lines = array_filter(array_map('trim', explode("\n", $raw)));
        $added   = 0;
        $skipped = 0;

        foreach ($lines as $line) {
            $parts  = array_map('trim', explode('|', $line, 2));
            $domain = CLEM_Banned_Sites::normalize_domain($parts[0]);
            $label  = $parts[1] ?? '';
            if (empty($domain)) {
                $skipped++;
                continue;
            }

            $result = clem_plugin()->banned_sites->insert([
                'domain' => $domain,
                'label'  => $label,
            ]);
            if ($result) {
                $added++;
            } else {
                $skipped++;
            }
        }

        wp_send_json_success([
            'added'   => $added,
            'skipped' => $skipped,
            'message' => sprintf(
                /* translators: 1: Number of domains added, 2: Number skipped. */
                __('Added: %1$d, skipped: %2$d', 'chekazoid-legal-entity-marks'),
                $added,
                $skipped
            ),
        ]);
    }
}
