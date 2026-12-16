<?php
defined('ABSPATH') || exit;

/** Consent-gated access to Observer registry downloads and optional support features. */
class CLEM_Channel {

    const SERVICE_INFO = 'https://github.com/chekazoid/legal-entity-marks/blob/main/docs/observer-service.md';
    const DEFAULT_URL = 'https://api.shliapuzhnikov.com/v1/';

    /**
     * Четыре основных типа плагина -> открытые выгрузки канала.
     * Физлица Росфинмониторинга загружаются отдельно через fetch_people_page:
     * только по выбору пользователя и с токеном.
     */
    const REGISTRY_MAP = [
        'inoagent'    => 'inoagent',
        'undesirable' => 'undesirable',
        'terrorist'   => 'terrorist',
        'extremist'   => 'extremist',
    ];

    /** Ответ канала может быть большим (иноагенты - четверть мегабайта). */
    const TIMEOUT = 45;

    /**
     * Идентификатор установки: случайный, к сайту не привязан.
     *
     * Нужен, чтобы отличить сто сайтов, обновляющих реестры раз в неделю,
     * от одного, делающего это сто раз. По нему нельзя узнать ни домен,
     * ни владельца, он сохраняется вместе с настройками плагина.
     */
    public function install_id() {
        $id = get_option('clem_install_id', '');
        if ($id === '') {
            $id = wp_generate_password(16, false, false);
            update_option('clem_install_id', $id, false);
        }
        return $id;
    }

    /** Считать установки разрешено? */
    public function stats_enabled() {
        $settings = clem_plugin()->get_settings();
        return !empty($settings['stats_enabled']);
    }

    /**
     * Заголовки счётчика. Уходят с теми запросами, которые и так идут в канал:
     * отдельного обращения ради статистики плагин не делает.
     */
    private function stats_headers() {
        if (!$this->stats_enabled()) {
            return [];
        }
        return [
            'X-LEM-Install' => $this->install_id(),
            'X-LEM-Version' => CLEM_VERSION,
        ];
    }

    public static function normalize_url($value) {
        $url = trim((string) $value);
        if ($url === '' || $url === self::DEFAULT_URL) {
            return self::DEFAULT_URL;
        }
        $parts = wp_parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || sanitize_url($url, ['https']) !== $url) {
            return '';
        }
        return trailingslashit($url);
    }

    public static function disabled_message() {
        return __('To update the registries, allow service requests in Settings and save your changes.', 'chekazoid-legal-entity-marks');
    }

    public function base_url() {
        return clem_plugin()->get_settings()['channel_url'];
    }

    public function config_token() {
        foreach (['CLEM_CHANNEL_TOKEN', 'LEM_CHANNEL_TOKEN'] as $name) {
            if (defined($name) && constant($name) !== '') {
                return (string) constant($name);
            }
        }
        return '';
    }

    public function token() {
        $token = $this->config_token();
        if ($token !== '') {
            return $token;
        }
        return trim((string) clem_plugin()->get_settings()['channel_token']);
    }

    public function has_token() {
        return $this->token() !== '';
    }

    /**
     * Канал включён. Токен для этого не нужен: выгрузки открыты,
     * он требуется отдельной добровольной выгрузке физических лиц Росфинмониторинга.
     */
    public function is_enabled() {
        $settings = clem_plugin()->get_settings();
        return !empty($settings['channel_enabled']);
    }

    /** Канал умеет отдавать этот реестр? */
    public static function supports($type) {
        return isset(self::REGISTRY_MAP[$type]);
    }

    /**
     * Данные реестра из канала.
     *
     * @return array{entries: array, count: int}|array{error: string}
     */
    public function fetch($type) {
        if (!$this->is_enabled()) {
            return ['error' => self::disabled_message()];
        }
        if (!self::supports($type)) {
            return ['error' => __('the service does not maintain this registry', 'chekazoid-legal-entity-marks')];
        }

        $args = [
            'timeout'    => self::TIMEOUT,
            'user-agent' => 'LegalEntityMarks/' . CLEM_VERSION,
            'headers'    => $this->stats_headers(),
        ];

        $url      = $this->base_url() . self::REGISTRY_MAP[$type] . '/export/lem?format=snapshot';
        $response = CLEM_Http::get($url, $args);

        // Ограничение частоты на стороне канала: обновление берёт четыре реестра
        // подряд, и на общем адресе (офис, хостинг) счётчик может быть уже занят.
        // Одна повторная попытка дешевле, чем неделя на встроенном перечне
        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 429) {
            sleep(3);
            $response = CLEM_Http::get($url, $args);
        }

        if (is_wp_error($response)) {
            return ['error' => __('could not connect: ', 'chekazoid-legal-entity-marks') . $response->get_error_message()];
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            return ['error' => self::explain_code($code, wp_remote_retrieve_body($response))];
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data) || empty($data)) {
            return ['error' => __('the service returned an unexpected response', 'chekazoid-legal-entity-marks')];
        }

        if (($data['registry'] ?? '') !== $type || ($data['complete'] ?? false) !== true
            || !is_array($data['entries'] ?? null) || !is_int($data['count'] ?? null)
            || $data['count'] !== count($data['entries']) || !$data['entries']
            || !is_string($data['version'] ?? null) || $data['version'] === ''
            || !is_string($data['fetched_at'] ?? null) || !strtotime($data['fetched_at'])) {
            return ['error' => __('the service did not confirm the list version or completeness', 'chekazoid-legal-entity-marks')];
        }
        return ['entries' => $data['entries'], 'count' => $data['count'], 'meta' => [
            'source' => 'channel', 'complete' => true, 'count' => $data['count'],
            'version' => $data['version'], 'fetched_at' => $data['fetched_at'],
            'source_modified' => $data['source_modified'] ?? '',
        ]];
    }

    /** Физлица загружаются отдельно: только по выбору пользователя и с токеном. */
    public function fetch_people_page($offset, $version = '') {
        if (!$this->is_enabled() || !$this->has_token()) {
            return ['error' => __('The list of individuals requires an enabled service and a token.', 'chekazoid-legal-entity-marks')];
        }
        $url = add_query_arg(['limit' => 500, 'offset' => (int) $offset, 'version' => $version],
            $this->base_url() . 'fedsfm/people');
        $response = CLEM_Http::get($url, [
            'timeout' => self::TIMEOUT,
            'user-agent' => 'LegalEntityMarks/' . CLEM_VERSION,
            'headers' => array_merge($this->stats_headers(), ['Authorization' => 'Bearer ' . $this->token()]),
        ]);
        if (is_wp_error($response)) {
            return ['error' => __('The service for the list of individuals is unavailable: ', 'chekazoid-legal-entity-marks') . $response->get_error_message(), 'retry' => true];
        }
        $code = wp_remote_retrieve_response_code($response);
        if ($code !== 200) {
            return ['error' => self::explain_code($code, wp_remote_retrieve_body($response)),
                    'restart' => $code === 409, 'retry' => $code === 429 || $code >= 500];
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data) || !is_array($data['entries'] ?? null)
            || !is_int($data['offset'] ?? null) || !is_int($data['total'] ?? null)
            || !is_string($data['version'] ?? null) || $data['version'] === ''
            || !is_string($data['fetched_at'] ?? null)) {
            return ['error' => __('The service returned the list of individuals in an unsupported format.', 'chekazoid-legal-entity-marks')];
        }
        return $data;
    }

    /**
     * Понятная причина отказа: администратору важно различать «не настроено»
     * и «доступ отозван» - лечится это по-разному.
     */
    private static function explain_code($code, $body) {
        $detail = '';
        $json   = json_decode((string) $body, true);
        if (is_array($json) && !empty($json['detail'])) {
            $detail = ' (' . mb_substr((string) $json['detail'], 0, 120) . ')';
        }

        switch ((int) $code) {
            case 401:
                return __('this registry requires a token. Enter one in Settings', 'chekazoid-legal-entity-marks') . $detail;
            case 403:
                return __('the token is invalid or has been revoked. Enter a new token', 'chekazoid-legal-entity-marks') . $detail;
            case 404:
                return __('this registry is not available from the service', 'chekazoid-legal-entity-marks') . $detail;
            case 429:
                return __('too many requests to the service. Try again later', 'chekazoid-legal-entity-marks') . $detail;
            default:
                return sprintf(
                    /* translators: %d: HTTP response code. */
                    __('The service returned HTTP %d', 'chekazoid-legal-entity-marks'),
                    $code
                ) . $detail;
        }
    }

    /**
     * Что уйдёт при регистрации сайта. Ровно этот состав показан в настройках:
     * человек видит список до нажатия, а не после.
     */
    public function registration_payload($email = '') {
        return [
            'install_id'  => $this->install_id(),
            'site'        => home_url('/'),
            'name'        => get_bloginfo('name'),
            'plugin'      => CLEM_VERSION,
            'wordpress'   => get_bloginfo('version'),
            'php'         => PHP_VERSION,
            'email'       => sanitize_email($email),
        ];
    }

    /**
     * Регистрация сайта у автора плагина.
     *
     * Отправляется только по явному нажатию кнопки. Сам по себе плагин домен
     * никуда не сообщает: список сайтов, которые маркируют иноагентов, - вещь,
     * которую отдают осознанно или не отдают вовсе.
     *
     * @return array{ok: bool, message: string}
     */
    public function register_site($email = '') {
        if (!$this->is_enabled()) {
            return ['ok' => false, 'message' => self::disabled_message()];
        }
        $response = CLEM_Http::post($this->base_url() . 'register', [
            'timeout'    => 30,
            'user-agent' => 'LegalEntityMarks/' . CLEM_VERSION,
            'headers'    => ['Content-Type' => 'application/json'],
            'body'       => wp_json_encode($this->registration_payload($email)),
        ]);

        if (is_wp_error($response)) {
            return ['ok' => false, 'message' => __('could not connect: ', 'chekazoid-legal-entity-marks') . $response->get_error_message()];
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code === 404) {
            return ['ok' => false, 'message' => __('the server is not accepting registrations. Try again later', 'chekazoid-legal-entity-marks')];
        }
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'message' => self::explain_code($code, wp_remote_retrieve_body($response))];
        }

        update_option('clem_registered_at', current_time('mysql'), false);
        return ['ok' => true, 'message' => __('site registered', 'chekazoid-legal-entity-marks')];
    }

    /**
     * Живость канала. Токена не требует, поэтому годится для проверки
     * настроек и для показа даты последнего среза в админке.
     *
     * @return array{ok: bool, last_snapshot: string, error: string}
     */
    public function check_health() {
        $result = $this->health();
        if ($this->is_enabled()) {
            $result['checked_at'] = current_time('mysql');
            update_option('clem_channel_health', $result, false);
        }
        return $result;
    }

    public function health() {
        if (!$this->is_enabled()) {
            return ['ok' => false, 'last_snapshot' => '', 'error' => self::disabled_message()];
        }
        $response = CLEM_Http::get($this->base_url() . 'health', [
            'timeout'    => 20,
            'user-agent' => 'LegalEntityMarks/' . CLEM_VERSION,
            'headers'    => $this->stats_headers(),
        ]);

        if (is_wp_error($response)) {
            return ['ok' => false, 'last_snapshot' => '', 'error' => $response->get_error_message()];
        }
        $code = wp_remote_retrieve_response_code($response);
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if ($code !== 200 || !is_array($data)) {
            return ['ok' => false, 'last_snapshot' => '', 'error' => "HTTP $code"];
        }

        return [
            'ok'            => !empty($data['ok']),
            'last_snapshot' => (string) ($data['last_snapshot'] ?? ''),
            'error'         => '',
        ];
    }
}
