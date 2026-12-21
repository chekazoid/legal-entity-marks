<?php
defined('ABSPATH') || exit;

class CLEM_Plugin {

    private static $instance = null;

    public $database;
    public $entities;
    public $scanner;
    public $frontend;
    public $importer;
    public $cache;
    public $cron;
    public $admin;
    public $metabox;
    public $postlist;
    public $cli;
    public $banned_sites;
    public $link_scanner;
    public $rescan;
    public $channel;
    public $brands;
    public $report;
    public $people;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->load_dependencies();
        $this->init_components();
        $this->register_hooks();
    }

    private function load_dependencies() {
        $dir = CLEM_DIR . 'includes/';
        require_once $dir . 'class-lem-database.php';
        require_once $dir . 'class-lem-entities.php';
        require_once $dir . 'class-lem-morphology.php';
        require_once $dir . 'class-lem-scanner.php';
        require_once $dir . 'class-lem-frontend.php';
        require_once $dir . 'class-lem-registry-sync.php';
        require_once $dir . 'class-lem-importer.php';
        require_once $dir . 'class-lem-cache.php';
        require_once $dir . 'class-lem-cron.php';
        require_once $dir . 'class-lem-banned-sites.php';
        require_once $dir . 'class-lem-link-scanner.php';
        require_once $dir . 'class-lem-rescan.php';
        require_once $dir . 'class-lem-http.php';
        require_once $dir . 'class-lem-channel.php';
        require_once $dir . 'class-lem-people.php';
        require_once $dir . 'class-lem-brands.php';
        require_once $dir . 'class-lem-report.php';

        if (is_admin()) {
            require_once CLEM_DIR . 'admin/class-lem-admin.php';
            require_once $dir . 'class-lem-metabox.php';
            require_once $dir . 'class-lem-postlist.php';
        }
        if (defined('WP_CLI') && WP_CLI) {
            require_once $dir . 'class-lem-cli.php';
        }
    }

    private function init_components() {
        $this->database = new CLEM_Database();
        $this->entities = new CLEM_Entities();
        $this->scanner  = new CLEM_Scanner();
        $this->frontend = new CLEM_Frontend();
        $this->importer = new CLEM_Importer();
        $this->cache    = new CLEM_Cache();
        $this->cron         = new CLEM_Cron();
        $this->banned_sites = new CLEM_Banned_Sites();
        $this->link_scanner = new CLEM_Link_Scanner();
        $this->rescan       = new CLEM_Rescan();
        $this->channel      = new CLEM_Channel();
        $this->brands       = new CLEM_Brands();
        $this->report       = new CLEM_Report();
        $this->people       = new CLEM_People();

        if (is_admin()) {
            $this->admin    = new CLEM_Admin();
            $this->metabox  = new CLEM_Metabox();
            $this->postlist = new CLEM_Postlist();
        }
        if (defined('WP_CLI') && WP_CLI) {
            $this->cli = new CLEM_CLI();
        }
    }

    private function register_hooks() {
        register_deactivation_hook(CLEM_FILE, [$this, 'deactivate']);
        add_action('admin_init', [$this, 'maybe_run_upgrade_tasks']);
        add_action('admin_init', [$this, 'maybe_sync_bundled_data'], 11);
    }

    /**
     * Отметка о содержимом комплектных данных.
     * Меняется, когда в data/ появляется то, что надо докатить на уже
     * установленные сайты: новые брендовые правила, типы доменов и подобное.
     */
    const BUNDLED_DATA_VERSION = '1.13.0-aliases';

    /**
     * Докатка комплектных данных.
     *
     * Отдельно от maybe_run_upgrade_tasks: та привязана к номеру версии плагина
     * и не сработает, если под одним номером приедет пересобранный архив.
     * Здесь своя отметка, поэтому докатку можно повторить, подняв её.
     */
    public function maybe_sync_bundled_data() {
        if (get_option('clem_bundled_data_version') === self::BUNDLED_DATA_VERSION) {
            return;
        }
        if (!$this->database->table_exists()) {
            return;
        }

        // Типы у комплектных доменов: без них экстремистские и нежелательные
        // выглядят как добавленные вручную
        $this->importer->import_banned_sites();

        // Алиасы, накопленные прежними версиями: городá местных отделений
        // и хвосты стран давали ложные срабатывания
        $this->importer->prune_aliases();

        // Сначала довозим новые комплектные правила, потом применяем: иначе
        // свежие правила (DOXA, «Вёрстка») добавились бы уже ПОСЛЕ применения
        // и не попали бы в алиасы до следующего обновления реестров
        $this->brands->sync_bundled();

        global $wpdb;
        $table = $wpdb->prefix . CLEM_TABLE;
        /* phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from WordPress; values are parameterized, and SQL fragments are fixed/allowlisted or generated placeholders. Custom registry storage or selected-column report/batch reads require wpdb; core post/metadata writes use WP APIs. Read current import/scan/admin state; a persistent result could be stale after an editorial update. */
        if ((int) $wpdb->get_var("SELECT COUNT(*) FROM $table") > 0) {
        /* phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared */
            $this->importer->apply_brand_aliases();
        }

        update_option('clem_bundled_data_version', self::BUNDLED_DATA_VERSION, false);
    }

    public function activate() {
        $this->database->create_table();
        $this->database->create_banned_sites_table();

        // Import bundled data if table is empty
        global $wpdb;
        $table = $wpdb->prefix . CLEM_TABLE;
        /* phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from WordPress; values are parameterized, and SQL fragments are fixed/allowlisted or generated placeholders. Custom registry storage or selected-column report/batch reads require wpdb; core post/metadata writes use WP APIs. Read current import/scan/admin state; a persistent result could be stale after an editorial update. */
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $table") ;
        /* phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared */
        if ($count === 0) {
            $this->importer->import_all_bundled();
        }

        // Import bundled banned sites if table is empty
        $banned_table = $wpdb->prefix . 'clem_banned_sites';
        /* phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from WordPress; values are parameterized, and SQL fragments are fixed/allowlisted or generated placeholders. Custom registry storage or selected-column report/batch reads require wpdb; core post/metadata writes use WP APIs. Read current import/scan/admin state; a persistent result could be stale after an editorial update. */
        $banned_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $banned_table") ;
        /* phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared */
        if ($banned_count === 0) {
            $this->importer->import_banned_sites();
        }

        add_option('clem_installed_at', current_time('mysql'));
        update_option('clem_upgrade_version', CLEM_VERSION);
        $this->cron->schedule_events();
        $this->rescan->resume();
    }

    /**
     * Разовые задачи после обновления плагина (срабатывают один раз на версию).
     *
     * Обновление файлов на непустой базе не запускает import_all_bundled,
     * поэтому здесь:
     *  1) докатываем курируемые брендовые алиасы (иначе новые бренды вроде
     *     «Медуза» не попадут в реестр до ручной команды);
     *  2) запускаем планировщик и возобновляем незавершённое сканирование.
     *     Сетевое обновление планируется только с согласия администратора.
     */
    public function maybe_run_upgrade_tasks() {
        if (get_option('clem_upgrade_version') === CLEM_VERSION) {
            return;
        }

        add_option('clem_installed_at', current_time('mysql'));

        // Комплектные данные (брендовые правила, типы доменов) довозит
        // maybe_sync_bundled_data: у неё своя отметка, не зависящая от номера версии

        $this->cron->schedule_events();
        $this->rescan->resume();

        update_option('clem_upgrade_version', CLEM_VERSION);
        delete_option('clem_brand_version'); // имя из 1.6.2, больше не используется
    }

    public function deactivate() {
        $this->people->cancel();
        $this->cron->clear_events();
    }

    const REGISTRY_TYPES = ['inoagent', 'extremist', 'terrorist', 'undesirable', 'fedsfm_person'];

    const PEOPLE_MODES = ['off', 'track', 'mark'];

    const CONTEXT_TRIGGERS = ['blockquote', 'link', 'quotes', 'embed'];

    const SURNAME_MODES = ['off', 'confirmed', 'always'];

    /**
     * Готовые профили. Маркировка и отслеживание разделены: отслеживаемые
     * реестры попадают в отчёт «Упоминания», но меток на сайте не оставляют.
     */
    const PRESETS = [
        'media' => [
            'label' => 'СМИ',
            'hint'  => 'Маркируются все четыре реестра, как требует закон о СМИ.',
            'mark'  => ['inoagent', 'extremist', 'terrorist', 'undesirable'],
            'track' => [],
        ],
        'nonmedia' => [
            'label' => 'Не СМИ',
            'hint'  => 'Маркируются экстремистские и террористические. Нежелательные только отслеживаются: упоминания и ссылки видны в отчёте, но меток на сайте нет. Иноагенты не затрагиваются.',
            'mark'  => ['extremist', 'terrorist'],
            'track' => ['undesirable'],
        ],
        'manual' => [
            'label' => 'Вручную',
            'hint'  => 'Отмечайте галочками сами.',
            'mark'  => null,
            'track' => null,
        ],
    ];

    /** Translatable labels without function calls in class constants. */
    public static function get_presets() {
        $presets = self::PRESETS;
        $presets['media']['label'] = __('Media Outlet', 'chekazoid-legal-entity-marks');
        $presets['media']['hint'] = __('Enable marking for all four registries under the media rules.', 'chekazoid-legal-entity-marks');
        $presets['nonmedia']['label'] = __('Other Website', 'chekazoid-legal-entity-marks');
        $presets['nonmedia']['hint'] = __('Mark extremist and terrorist organizations. Monitor undesirable organizations so mentions and links appear in the report without marks on the site. Leave foreign agents disabled.', 'chekazoid-legal-entity-marks');
        $presets['manual']['label'] = __('Manual', 'chekazoid-legal-entity-marks');
        $presets['manual']['hint'] = __('Select which categories to mark or monitor.', 'chekazoid-legal-entity-marks');
        return $presets;
    }

    public function get_settings() {
        $defaults = [
            'post_types'            => ['post'],
            // Ссылка на сайт иноагента законом не запрещена, поэтому в чистку
            // по умолчанию идут только три реестра
            'link_registries'       => CLEM_Banned_Sites::REMOVABLE_TYPES,
            'channel_enabled'       => false,
            'channel_consent_url'   => '',
            'channel_url'           => CLEM_Channel::DEFAULT_URL,
            'channel_token'         => '',
            // Анонимный счётчик установок: идентификатор и версия плагина
            'stats_enabled'         => false,
            'stats_consent_at'      => '',
            // При удалении плагина данные по умолчанию остаются: обновление
            // через «удалить и поставить заново» иначе стирает всё нажитое
            'delete_data_on_uninstall' => false,
            'filter_priority'       => 9999,
            'accent_color'          => '#f88c00',
            'disclaimer_bg'         => '#fff9f0',
            'disclaimer_border'     => '#f88c00',
            'cron_interval'         => 'weekly',
            'auto_scan_on_publish'  => true,
            'editor_review_warning' => false,
            'preset'                => 'media',
            'mark_registries'       => self::PRESETS['media']['mark'],
            'fedsfm_people_mode'    => 'off',
            'track_registries'      => [],
            'inoagent_context_only' => false,
            'match_word_forms'      => true,
            'surname_mode'          => 'confirmed',
            'mark_excluded'         => false,
            'extra_fields_mode'     => 'off',   // off | selected | all
            'extra_fields'          => [],
            'context_triggers'      => [
                'blockquote' => true,
                'link'       => true,
                'quotes'     => true,
                'embed'      => true,
            ],
        ];
        $saved    = get_option('clem_settings', []);
        $settings = wp_parse_args($saved, $defaults);

        $settings['channel_url'] = CLEM_Channel::normalize_url($settings['channel_url']);
        $settings['channel_enabled'] = !empty($settings['channel_enabled'])
            && $settings['channel_url'] !== ''
            && $settings['channel_consent_url'] === $settings['channel_url'];
        $settings['stats_enabled'] = $settings['channel_enabled'] && !empty($settings['stats_enabled'])
            && !empty($settings['stats_consent_at']);

        // Совместимость: до 1.9.0 был один список registries, он управлял и
        // поиском, и маркировкой. Переносим его в «маркировать»
        if (isset($saved['registries']) && !isset($saved['mark_registries'])) {
            $settings['mark_registries'] = (array) $saved['registries'];
        }

        $settings['mark_registries'] = array_values(array_intersect(
            self::REGISTRY_TYPES,
            (array) ($settings['mark_registries'] ?: [])
        ));
        $settings['track_registries'] = array_values(array_intersect(
            self::REGISTRY_TYPES,
            (array) ($settings['track_registries'] ?: [])
        ));

        // Пресет расставляет галочки сам, «Вручную» оставляет как есть
        if (!isset(self::PRESETS[$settings['preset']])) {
            $settings['preset'] = 'manual';
        }
        $preset = self::PRESETS[$settings['preset']];
        if ($preset['mark'] !== null) {
            $settings['mark_registries']  = $preset['mark'];
            $settings['track_registries'] = $preset['track'];
        }

        // Физлица не входят в профили: решение всегда принимает пользователь отдельно.
        if (!in_array($settings['fedsfm_people_mode'], self::PEOPLE_MODES, true)) {
            $settings['fedsfm_people_mode'] = 'off';
        }
        $settings['mark_registries'] = array_values(array_diff($settings['mark_registries'], ['fedsfm_person']));
        $settings['track_registries'] = array_values(array_diff($settings['track_registries'], ['fedsfm_person']));
        if ($settings['fedsfm_people_mode'] === 'mark') {
            $settings['mark_registries'][] = 'fedsfm_person';
        }
        if ($settings['fedsfm_people_mode'] !== 'off') {
            $settings['track_registries'][] = 'fedsfm_person';
        }

        // Реестр, который маркируется, отслеживается по определению
        $settings['link_registries'] = array_values(array_intersect(
            ['inoagent', 'extremist', 'terrorist', 'undesirable'],
            (array) ($settings['link_registries'] ?: [])
        ));

        $settings['track_registries'] = array_values(array_unique(array_merge(
            $settings['track_registries'],
            $settings['mark_registries']
        )));

        // Старое имя оставляем для обратной совместимости стороннего кода
        $settings['registries'] = $settings['mark_registries'];
        $triggers = (array) ($settings['context_triggers'] ?: []);
        foreach (self::CONTEXT_TRIGGERS as $t) {
            $triggers[$t] = !empty($triggers[$t]);
        }
        $settings['context_triggers'] = $triggers;

        if (!in_array($settings['surname_mode'], self::SURNAME_MODES, true)) {
            $settings['surname_mode'] = 'confirmed';
        }

        if (!in_array($settings['extra_fields_mode'], ['off', 'selected', 'all'], true)) {
            $settings['extra_fields_mode'] = 'off';
        }
        $settings['extra_fields'] = array_values(array_filter(
            array_map('strval', (array) ($settings['extra_fields'] ?: []))
        ));

        return $settings;
    }

    public function update_settings($settings) {
        update_option('clem_settings', $settings);
    }
}
