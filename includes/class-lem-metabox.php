<?php
defined('ABSPATH') || exit;

/**
 * Блок «Маркировка» в редакторе статьи.
 *
 * Показывает, что нашёл сканер, и позволяет редактору снять ложное
 * срабатывание или, наоборот, промаркировать упоминание, которое отсекло
 * правило контекста. Доступен ролям «Редактор» и выше.
 */
class CLEM_Metabox {

    const NONCE_FIELD = 'clem_overrides_nonce';
    const NONCE_ACTION = 'clem_save_overrides';

    public function __construct() {
        add_action('add_meta_boxes', [$this, 'register']);
        add_action('save_post', [$this, 'save'], 10, 2);
        add_filter('redirect_post_location', [$this, 'review_redirect'], 10, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_review']);
        add_action('wp_ajax_clem_editor_review', [$this, 'ajax_review']);
    }

    /**
     * Право менять маркировку: «Редактор» и выше (edit_others_posts),
     * плюс обычная проверка прав на конкретную запись.
     */
    public static function user_can_manage($post_id = null) {
        if (!current_user_can('edit_others_posts')) {
            return false;
        }
        if ($post_id !== null && !current_user_can('edit_post', $post_id)) {
            return false;
        }
        return true;
    }

    public function register() {
        if (!self::user_can_manage()) {
            return;
        }
        foreach (clem_plugin()->get_settings()['post_types'] as $post_type) {
            add_meta_box(
                'clem-overrides',
                __('Marking', 'chekazoid-legal-entity-marks'),
                [$this, 'render'],
                $post_type,
                'side',
                'default'
            );
        }
    }

    private function review_enabled($post) {
        $settings = clem_plugin()->get_settings();
        return $post && !empty($settings['editor_review_warning'])
            && in_array($post->post_type, $settings['post_types'], true)
            && self::user_can_manage($post->ID);
    }

    /** Load only the registry entries actually found in this article. */
    private function current_matches(array $matches, $settings) {
        $active = [];
        foreach (clem_plugin()->entities->get_for_marking_ids(array_column($matches, 'id')) as $entity) {
            $active[(int) $entity['id']] = $entity;
        }
        $current = [];
        foreach ($matches as $match) {
            $id = (int) $match['id'];
            if (!isset($active[$id])) {
                continue;
            }
            $match = array_merge($match, $active[$id]);
            if (!in_array($match['type'], $settings['track_registries'], true)
                || !CLEM_Scanner::is_current_mention($match, $settings)
                || ($match['type'] === 'fedsfm_person' && empty($match['full_name_match']))) {
                continue;
            }
            $current[$id] = $match;
        }
        return $current;
    }

    public function pending_mentions($post_id) {
        $meta = json_decode((string) get_post_meta($post_id, CLEM_META_KEY, true), true);
        $settings = clem_plugin()->get_settings();
        $overrides = CLEM_Frontend::get_overrides($post_id);
        $names = [];
        foreach ($this->current_matches($meta['entities'] ?? [], $settings) as $id => $match) {
            if (in_array($id, $overrides['excluded'], true)
                || CLEM_Frontend::should_mark($match, $settings, $overrides)) {
                continue;
            }
            $names[] = $match['name'];
        }
        return $names;
    }

    public function review_redirect($location, $post_id) {
        if ($this->review_enabled(get_post($post_id)) && $this->pending_mentions($post_id)) {
            return add_query_arg('clem_review', '1', $location);
        }
        return $location;
    }

    public function enqueue_review($hook) {
        global $post;
        if (!in_array($hook, ['post.php', 'post-new.php'], true) || !$this->review_enabled($post)) {
            return;
        }
        $screen = get_current_screen();
        $block_editor = $screen && $screen->is_block_editor();
        $handle = 'clem-editor-review';
        wp_enqueue_script($handle, CLEM_URL . 'admin/js/editor-review.js', $block_editor ? ['wp-data'] : [], CLEM_VERSION, true);
        $config = [
            'blockEditor' => $block_editor,
            'postId' => (int) $post->ID,
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('clem_editor_review'),
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flag set by the post-save redirect.
            'initial' => isset($_GET['clem_review']) ? $this->pending_mentions($post->ID) : [],
            'message' => __('This article may contain mentions that require marking. Check the Marking panel:', 'chekazoid-legal-entity-marks'),
            'more' => __('More mentions are listed in the Marking panel.', 'chekazoid-legal-entity-marks'),
            'failure' => __('Could not check the marking warning. Open the Marking panel to review the saved article.', 'chekazoid-legal-entity-marks'),
        ];
        wp_add_inline_script($handle, 'window.clemEditorReview = ' . wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
    }

    public function ajax_review() {
        check_ajax_referer('clem_editor_review', 'nonce');
        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        $post = $post_id ? get_post($post_id) : null;
        if (!$this->review_enabled($post)) {
            wp_send_json_error(null, 403);
        }
        ob_start();
        $this->render($post);
        $html = ob_get_clean();
        wp_send_json_success(['names' => $this->pending_mentions($post_id), 'html' => $html]);
    }

    public function render($post) {
        $raw      = get_post_meta($post->ID, CLEM_META_KEY, true);
        $meta     = $raw ? json_decode($raw, true) : [];
        $entities = $meta['entities'] ?? [];

        wp_nonce_field(self::NONCE_ACTION, self::NONCE_FIELD, false);
        // Маркер того, что блок был на странице: иначе снятие всех галочек
        // неотличимо от сохранения из Gutenberg, где метабокса нет.
        echo '<input type="hidden" name="clem_overrides_present" value="1">';

        if (empty($entities)) {
            echo '<p>' . esc_html__('No mentions of listed entities found.', 'chekazoid-legal-entity-marks') . '</p>';
            if (empty($raw)) {
                echo '<p class="description">' . esc_html__('This article has not been scanned. It will be checked when you save it.', 'chekazoid-legal-entity-marks') . '</p>';
            }
            return;
        }

        $settings     = clem_plugin()->get_settings();
        $overrides    = CLEM_Frontend::get_overrides($post->ID);

        $labels = [
            'inoagent'    => __('foreign agent', 'chekazoid-legal-entity-marks'),
            'extremist'   => __('extremist organization', 'chekazoid-legal-entity-marks'),
            'terrorist'   => __('terrorist organization', 'chekazoid-legal-entity-marks'),
            'undesirable' => __('undesirable organization', 'chekazoid-legal-entity-marks'),
            'fedsfm_person' => __('Individuals (Rosfinmonitoring)', 'chekazoid-legal-entity-marks'),
        ];

        // Пустые переопределения: чтобы узнать, что дало бы чистое «Автоматически»
        $no_overrides = ['excluded' => [], 'forced' => []];
        $shown        = 0;

        foreach ($this->current_matches($entities, $settings) as $id => $match) {
            $state = 'auto';
            if (in_array($id, $overrides['excluded'], true)) {
                $state = 'exclude';
            } elseif (in_array($id, $overrides['forced'], true)) {
                $state = 'force';
            }

            $auto_marks = CLEM_Frontend::should_mark($match, $settings, $no_overrides);
            $auto_hint  = $auto_marks
                ? __('Automatic (currently marked)', 'chekazoid-legal-entity-marks')
                : __('Automatic (currently unmarked: ', 'chekazoid-legal-entity-marks') . self::skip_reason($match, $settings) . ')';

            $shown++;
            printf(
                '<p style="margin:0 0 4px"><strong>%s</strong> <span style="color:#777">(%s)</span></p>',
                esc_html($match['name']),
                esc_html($labels[$match['type']] ?? $match['type'])
            );
            printf('<select name="clem_override[%d]" style="width:100%%;margin-bottom:12px">', (int) $id);
            foreach ([
                'auto'    => $auto_hint,
                'force'   => __('Always Mark', 'chekazoid-legal-entity-marks'),
// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Editor override option named exclude; this is not a WP_Query argument.
                'exclude' => __('Never Mark', 'chekazoid-legal-entity-marks'),
            ] as $value => $label) {
                printf(
                    '<option value="%s"%s>%s</option>',
                    esc_attr($value),
                    selected($state, $value, false),
                    esc_html($label)
                );
            }
            echo '</select>';
        }

        if ($shown === 0) {
            echo '<p>' . esc_html__('No mentions of listed entities found.', 'chekazoid-legal-entity-marks') . '</p>';
            return;
        }

        echo '<p class="description">' . esc_html__('"Automatic" follows the plugin settings. A manual choice applies only to this article. "Always Mark" also works when monitoring is enabled and automatic marking is off.', 'chekazoid-legal-entity-marks') . '</p>';

        if (!empty($settings['inoagent_context_only'])) {
            echo '<p class="description">' . esc_html__('Foreign agents are marked only in quotes, links, and embedded posts because that rule is enabled in Settings.', 'chekazoid-legal-entity-marks') . '</p>';
        }
    }

    /**
     * Почему автоматические правила не помечают это упоминание.
     */
    private static function skip_reason($match, $settings) {
        if (!in_array($match['type'] ?? '', (array) $settings['mark_registries'], true)) {
            return __('automatic marking is off for this registry', 'chekazoid-legal-entity-marks');
        }
        if (($match['type'] ?? '') === 'inoagent'
            && !empty($settings['inoagent_context_only'])
            && array_key_exists('in_context', $match)
            && empty($match['in_context'])) {
            return __('no quote or link', 'chekazoid-legal-entity-marks');
        }
        return __('under the plugin settings', 'chekazoid-legal-entity-marks');
    }

    public function save($post_id, $post) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        if (empty($_POST['clem_overrides_present'])) {
            return; // сохранение не из редактора с нашим блоком
        }
        if (!isset($_POST[self::NONCE_FIELD])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST[self::NONCE_FIELD])), self::NONCE_ACTION)) {
            return;
        }
        if (!self::user_can_manage($post_id)) {
            return;
        }

        // Переключатель из трёх положений на каждую сущность:
        // auto (без переопределения) | force (всегда помечать) | exclude (не помечать)
        $excluded = [];
        $forced   = [];
        foreach (array_map('sanitize_text_field', (array) wp_unslash($_POST['clem_override'] ?? [])) as $id => $value) {
            $id = (int) $id;
            if ($id <= 0) {
                continue;
            }
            $value = sanitize_text_field($value);
            if ($value === 'exclude') {
                $excluded[] = $id;
            } elseif ($value === 'force') {
                $forced[] = $id;
            }
            // 'auto' не записываем: пустое переопределение и есть автомат
        }
        $excluded = array_values(array_unique($excluded));
        $forced   = array_values(array_diff(array_unique($forced), $excluded));

        if (empty($excluded) && empty($forced)) {
            delete_post_meta($post_id, CLEM_OVERRIDES_META_KEY);
        } else {
            update_post_meta(
                $post_id,
                CLEM_OVERRIDES_META_KEY,
                wp_slash(wp_json_encode([
                    'excluded' => array_values($excluded),
                    'forced'   => $forced,
                ], JSON_UNESCAPED_UNICODE))
            );
        }

        clem_plugin()->cache->purge_post($post_id);
    }
}
