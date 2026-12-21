<?php
defined('ABSPATH') || exit;

class CLEM_Scanner {

    const SCAN_STATE_KEY = 'clem_scan_state';

    public function __construct() {
        add_action('transition_post_status', [$this, 'on_post_publish'], 20, 3);
        add_action('wp_after_insert_post', [$this, 'on_editor_save'], 20, 2);
        add_action('wp_ajax_clem_scan_init', [$this, 'ajax_scan_init']);
        add_action('wp_ajax_clem_scan_process', [$this, 'ajax_scan_process']);
        add_action('wp_ajax_clem_scan_cancel', [$this, 'ajax_scan_cancel']);
    }

    /* ------------------------------------------------------------------
     * Core matching
     * ------------------------------------------------------------------ */

    /**
     * Разделитель между словами названия: пробелы и кавычки.
     * В реестре «Радио Свобода», в статье «Радио „Свобода“» - это одно и то же.
     */
    const WORD_SEP = '[\s«»„“”"]+';

    /** Готовые регулярные выражения сущностей в пределах запроса. */
    private static $pattern_cache = [];

    /** Основы слов, без которых сущность в тексте появиться не может. */
    private static $stem_cache = [];

    /**
     * Длина основы. Четыре буквы переживают склонение («каида»/«каиды» -> «каид»)
     * и при этом достаточно различают слова.
     */
    const STEM_LEN = 4;

    /**
     * Основы всех слов текста: по ним отсеиваются сущности, которых тут быть
     * не может. Один разбор текста дешевле двух тысяч регулярных выражений.
     */
    public static function text_stems($text) {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $out[mb_substr($w, 0, self::STEM_LEN)] = true;
        }
        return $out;
    }

    /**
     * Основы, из которых состоит сущность.
     *
     * Для каждого варианта написания (название, каждый алиас, фамилия и имя)
     * берём самое длинное слово: если сущность нашлась, это слово в тексте
     * точно есть - пусть и в другом падеже, начало слова падеж не меняет.
     * Пустой ответ означает «отсеивать нельзя, проверяй как обычно».
     */
    public static function entity_stems($entity, $settings = null) {
        $key = ($entity['id'] ?? '') . '|' . ($entity['type'] ?? '') . '|' . $entity['name'];
        if (isset(self::$stem_cache[$key])) {
            return self::$stem_cache[$key];
        }

        if (($entity['type'] ?? '') === 'fedsfm_person') {
            $words = preg_split('/\s+/u', trim($entity['name']), -1, PREG_SPLIT_NO_EMPTY);
            $forms = CLEM_Morphology::surname_forms($words[0] ?? '', CLEM_Morphology::detect_gender($entity['name']));
            $stems = [];
            foreach ($forms as $form) {
                $prefix = mb_substr(mb_strtolower($form), 0, self::STEM_LEN);
                $variants = [''];
                foreach (preg_split('//u', $prefix, -1, PREG_SPLIT_NO_EMPTY) as $letter) {
                    $next = [];
                    foreach ($variants as $value) {
                        foreach (in_array($letter, ['е', 'ё'], true) ? ['е', 'ё'] : [$letter] as $char) {
                            $next[] = $value . $char;
                        }
                    }
                    $variants = $next;
                }
                foreach ($variants as $value) {
                    $stems[$value] = true;
                }
            }
            self::$stem_cache[$key] = $stems;
            return $stems;
        }

        $terms = array_merge(self::search_terms($entity), array_values(self::curated_aliases($entity['name'])['quoted']));
        foreach (self::search_aliases($entity) as $a) {
            $inner = self::quoted_brand_inner($a);
            if ($inner !== null) {
                $terms[] = $inner;
            }
        }
        if (!empty($entity['is_person'])) {
            $parts = CLEM_Morphology::split_name($entity['name']);
            foreach ([$parts['surname'] ?? '', $parts['first'] ?? ''] as $part) {
                if ($part !== '') {
                    $terms[] = $part;
                }
            }
        }

        $stems = [];
        foreach ($terms as $term) {
            $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $term), -1, PREG_SPLIT_NO_EMPTY);
            if (empty($words)) {
                continue;
            }
            // Самое длинное слово варианта: оно обязано быть в тексте
            usort($words, static function ($a, $b) {
                return mb_strlen($b) - mb_strlen($a);
            });
            $stems[mb_substr($words[0], 0, self::STEM_LEN)] = true;
        }

        self::$stem_cache[$key] = $stems;
        return $stems;
    }

    public static function word_match($text, $term) {
        $quoted  = preg_quote($term, '/');
        $pattern = '/(?<!\pL)' . $quoted . '(?!\pL)/ui';
        if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
            return mb_strlen(substr($text, 0, $m[0][1]));
        }
        return false;
    }

    /**
     * Многословное название с изменяемыми окончаниями.
     *
     * «Мужское государство» в тексте встречается как «Мужского государства»,
     * и точное совпадение его не находит. Склонять по правилам мы умеем только
     * однословные названия на -а/-я, поэтому у каждого слова берём основу
     * и допускаем хвост до трёх букв.
     *
     * Только для названий из двух слов и больше: у одиночных так недолго
     * поймать чужое слово («Сова» превратилась бы в «Совет»).
     *
     * @return string|null null, если приём тут не годится
     */
    private static function stem_alternation($term) {
        $words = preg_split('/\s+/u', trim((string) $term), -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) < 2) {
            return null;
        }
        // Прописная буква обязательна: «Мужского государства» это название,
        // «в мужском государстве» - обычная речь. Вольность в окончании
        // без этого условия ловила бы вторую
        return '(?=(?-i:\\p{Lu}))(?:' . implode(self::WORD_SEP, array_map(
            [CLEM_Morphology::class, 'word_stem_pattern'], $words
        )) . ')';
    }

    /** Альтернатива из словоформ, длинные варианты первыми. */
    private static function alternation(array $forms) {
        $forms = array_values(array_unique(array_filter($forms)));
        usort($forms, function ($a, $b) {
            return mb_strlen($b) - mb_strlen($a);
        });
        return '(?:' . implode('|', array_map(function ($f) {
            return preg_quote($f, '/');
        }, $forms)) . ')';
    }

    /**
     * Одно регулярное выражение на сущность: точные названия и алиасы, а для
     * людей ещё и словоформы фамилии и имени в обоих порядках слов.
     *
     * Возвращает null, если искать нечего.
     */
    public static function build_pattern($entity, $settings = null, $variant = 'strict') {
        $body = self::build_pattern_body($entity, $settings, $variant);
        if ($body === null) {
            return null;
        }
        if (($entity['type'] ?? '') === 'fedsfm_person') {
            return "/(?<![\pL'’\-])(?:" . $body . ")(?![\pL'’\-])/ui";
        }
        return '/(?<!\pL)(?:' . $body . ')(?!\pL)/ui';
    }

    /**
     * Тело выражения без делимитеров и граничных проверок.
     *
     * $variant = 'strict' - точные названия, алиасы и пары «Имя Фамилия»;
     * $variant = 'bare'   - только одиночная фамилия во всех падежах.
     */
    /** Для нового перечня требуются все части ФИО, без алиасов и одиночных фамилий. */
    private static function people_pattern_body($entity, $settings, $variant) {
        if ($variant === 'bare') {
            return null;
        }
        $words = preg_split('/\s+/u', trim((string) $entity['name']), -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) < 2) {
            return null;
        }
        foreach ($words as $word) {
            if (!preg_match("/^[\p{L}][\p{L}'’\-]+$/u", $word)) {
                return null; // инициалы и сокращённые имена не подтверждают человека
            }
        }
        if (empty($settings['match_word_forms']) || count($words) > 3) {
            $body = implode(self::WORD_SEP, array_map(static function ($word) {
                return preg_quote($word, '/');
            }, $words));
        } else {
            $gender = CLEM_Morphology::detect_gender($entity['name']);
            $surname = self::alternation(CLEM_Morphology::surname_forms($words[0], $gender));
            $given = self::alternation(CLEM_Morphology::first_name_forms($words[1], $gender));
            if (isset($words[2])) {
                $given .= self::WORD_SEP . self::alternation(
                    CLEM_Morphology::first_name_forms($words[2], $gender)
                );
            }
            $body = $surname . self::WORD_SEP . $given . '|' . $given . self::WORD_SEP . $surname;
        }
        return preg_replace('/[её]/ui', '[её]', $body);
    }

    public static function build_pattern_body($entity, $settings = null, $variant = 'strict') {
        if ($settings === null) {
            $settings = clem_plugin()->get_settings();
        }
        $key = ($entity['id'] ?? '') . '|' . ($entity['type'] ?? '') . '|' . $entity['name']
            . '|' . $variant . '|' . (int) !empty($settings['match_word_forms'])
            . '|' . ($settings['surname_mode'] ?? 'confirmed') . '|' . (int) !empty($entity['is_manual']);
        if (array_key_exists($key, self::$pattern_cache)) {
            return self::$pattern_cache[$key];
        }

        // Import already rejects these rows. Older installations may still have them.
        if (empty($entity['is_person']) && empty($entity['is_manual']) && self::is_junk_name($entity['name'])) {
            self::$pattern_cache[$key] = null;
            return null;
        }

        if (($entity['type'] ?? '') === 'fedsfm_person') {
            $body = self::people_pattern_body($entity, $settings, $variant);
            self::$pattern_cache[$key] = $body;
            return $body;
        }

        $frags     = [];
        $is_person = !empty($entity['is_person']) && !empty($settings['match_word_forms']);
        $parts     = $is_person ? CLEM_Morphology::split_name($entity['name']) : null;

        $sur_alt = $first_alt = null;
        $bare_ok = false;
        if ($parts && $parts['surname'] !== '') {
            $gender    = CLEM_Morphology::detect_gender($entity['name']);
            $sur_alt   = self::alternation(CLEM_Morphology::surname_forms($parts['surname'], $gender));
            $first_alt = $parts['first'] !== ''
                ? self::alternation(CLEM_Morphology::first_name_forms($parts['first'], $gender))
                : null;
            $bare_ok = CLEM_Morphology::surname_is_searchable($parts['surname'])
                && !in_array(mb_strtolower($parts['surname']), self::TERM_BLACKLIST, true);
        }

        if ($variant === 'bare') {
            $body = ($sur_alt !== null && $bare_ok) ? $sur_alt : null;
            self::$pattern_cache[$key] = $body;
            return $body;
        }

        // Оба порядка слов: «Лев Пономарев» и «Пономарев Лев»
        if ($sur_alt !== null && $first_alt !== null) {
            $frags[] = $first_alt . '\s+' . $sur_alt;
            $frags[] = $sur_alt . '\s+' . $first_alt;
        }

        // 'all': одинокая фамилия (для звёздочного подтверждения, см. asterisk_hit).
        // Если поиск одиночных фамилий выключен вовсе, звёздочка их не воскрешает:
        // у редакций старые статьи размечены вручную, и плагин ставил бы вторую
        // метку рядом с редакционной вопреки настройке
        if ($variant === 'all' && $sur_alt !== null && $bare_ok
            && ($settings['surname_mode'] ?? 'confirmed') !== 'off') {
            $frags[] = $sur_alt;
        }

        // Алиасы, обёрнутые в кавычки («Дождь»), в обычном режиме матчатся
        // ТОЛЬКО в кавычках: издание «Дождь» помечаем, «шёл дождь» нет.
        $full_name = trim((string) ($entity['name'] ?? ''));
        $curated = self::curated_aliases($full_name);
        $quoted_terms = $curated['quoted'];
        $plain_entity = $entity;
        $plain_entity['aliases'] = [];
        foreach (self::search_aliases($entity) as $alias) {
            $inner = self::quoted_brand_inner($alias);
            if ($inner !== null) {
                $quoted_terms[mb_strtolower($inner)] = $inner;
            } else {
                $plain_entity['aliases'][] = $alias;
            }
        }

        // A stale bare alias must not override the quoted copy of the same name.
        // An explicit unquoted brand rule still applies to its own entry.
        foreach (self::search_terms($plain_entity) as $term) {
            $term_key = mb_strtolower($term);
            if (empty($entity['is_person']) && $term !== $full_name && !isset($curated['plain'][$term_key])
                && (isset($quoted_terms[$term_key]) || self::is_generic_phrase($term)
                    || in_array($term_key, self::AMBIGUOUS_ALIASES, true))) {
                $quoted_terms[$term_key] = $term;
                continue;
            }
            // Однословные названия склоняем: в статьях пишут «по данным Медузы»,
            // «материал Вёрстки». Многословные оставляем как есть, чтобы не
            // плодить формы у длинных официальных наименований
            $forms = (mb_strpos(trim($term), ' ') === false)
                ? CLEM_Morphology::brand_forms($term)
                : [$term];

            if (count($forms) > 1) {
                $frags[] = self::alternation($forms);
                continue;
            }

            // Многословное название: «Мужского государства» вместо
            // «Мужское государство». Точное совпадение падежи не ловит
            $stems = self::stem_alternation($term);
            if ($stems !== null) {
                $frags[] = $stems;
                continue;
            }

            // preg_quote пробел не экранирует, поэтому заменяем именно пробел
            $frags[] = str_replace(' ', self::WORD_SEP, preg_quote($term, '/'));
        }

        // Брендовые алиасы: в 'strict' требуют кавычек, в 'all' матчатся и без
        // (звёздочка редактора заменяет кавычки как подтверждение).
        // Внутри кавычек допускаем падежи: в статьях пишут «материал «Вёрстки»».
        foreach ($quoted_terms as $q) {
            // Безнадёжные слова кавычки не спасают: «голос» бренда, «база»
            // данных, «фонд» оплаты труда. Такие термины не ищем вовсе,
            // а вернуть их можно через «Бренды СМИ» - там выбор осознанный
            $bare = mb_strtolower(preg_replace('/^[«"„“]+|[»"”“]+$/u', '', trim($q)));
            if (!isset($curated['quoted'][$bare]) && !isset($curated['plain'][$bare])
                && in_array($bare, self::TERM_BLACKLIST, true)) {
                continue;
            }

            $forms = CLEM_Morphology::brand_forms($q);
            // Точные формы есть только у однословных названий на -а/-я.
            // Для остальных («Мужское государство») берём основы слов:
            // иначе название находится только в именительном падеже
            $alt = count($forms) > 1
                ? self::alternation($forms)
                : (self::stem_alternation($q) ?? self::alternation($forms));
            if ($variant === 'all') {
                $frags[] = $alt;
                continue;
            }
            // Прописная буква обязательна: в кавычках бывает и обычная речь,
            // а название пишут с большой. (?-i:...) отключает нечувствительность
            // к регистру только для этой проверки
            $frags[] = '[«"„“]\s*(?=(?-i:\p{Lu}))' . $alt . '\s*[»"”“]';
        }

        $body = empty($frags) ? null : implode('|', $frags);

        self::$pattern_cache[$key] = $body;
        return $body;
    }

    /**
     * Совпадение, подтверждённое ручной звёздочкой редактора: «Монгайт**».
     *
     * Редакции по традиции ставят * / ** / *** сразу после имени или названия
     * как пометку иноагента. Это сильный человеческий сигнал, поэтому такой
     * термин матчим в обход анти-однофамилец и требования кавычек.
     *
     * @return array{matched_as:string, position:int}|null
     */
    public static function asterisk_hit($text, $entity, $settings = null) {
        $settings = $settings ?? clem_plugin()->get_settings();
        if (($entity['type'] ?? '') === 'fedsfm_person'
            && !in_array($settings['fedsfm_people_mode'] ?? 'off', ['track', 'mark'], true)) {
            return null;
        }
        $body = self::build_pattern_body($entity, $settings, 'all');
        if ($body === null) {
            return null;
        }
        $re = '/(?<!\pL)(' . $body . ')(?!\pL)\s*\*{1,3}/ui';
        if (!preg_match($re, $text, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        return [
            'matched_as' => $m[1][0],
            'position'   => mb_strlen(substr($text, 0, $m[1][1])),
        ];
    }

    public static function flush_pattern_cache() {
        self::$pattern_cache = [];
        self::$stem_cache    = [];
        self::$brand_rules   = null;
    }

    /**
     * Если алиас целиком обёрнут в кавычки («Дождь», "Проект") и короткий,
     * возвращает внутренний текст (это брендовый алиас «только в кавычках»),
     * иначе null. Автогенерируемые алиасы всегда без внешних кавычек, поэтому
     * обёртка однозначно помечает брендовый маркер.
     */
    private static function quoted_brand_inner($alias) {
        $a = trim((string) $alias);
        if (preg_match('/^[«"„“](.{2,40})[»"”“]$/u', $a, $m)) {
            return trim($m[1]);
        }
        return null;
    }

    /**
     * Ищет сущность в тексте. Возвращает найденную словоформу и позицию.
     *
     * Одиночная фамилия ищется по правилу из настройки surname_mode:
     *   off       - не искать, нужно полное «Имя Фамилия»;
     *   confirmed - искать, только если полное имя встречается в тексте
     *               (обычная журналистская подача: первое упоминание полное,
     *               дальше одна фамилия). Отсекает однофамильцев;
     *   always    - искать всегда.
     *
     * @return array{matched_as:string, position:int}|null
     */
    public static function match_entity($text, $entity, $settings = null, $allow_bare = null) {
        if ($settings === null) {
            $settings = clem_plugin()->get_settings();
        }

        if (($entity['type'] ?? '') === 'fedsfm_person') {
            if (!in_array($settings['fedsfm_people_mode'] ?? 'off', ['track', 'mark'], true)) {
                return null;
            }
            return self::first_hit($text, self::build_pattern($entity, $settings, 'strict'));
        }

        $best = self::first_hit($text, self::build_pattern($entity, $settings, 'strict'));

        if ($allow_bare === null) {
            $mode       = $settings['surname_mode'] ?? 'confirmed';
            $allow_bare = ($mode === 'always') || ($mode === 'confirmed' && $best !== null);
        }

        if ($allow_bare) {
            $bare = self::first_hit($text, self::build_pattern($entity, $settings, 'bare'));
            if ($bare !== null && ($best === null || $bare['position'] < $best['position'])) {
                $best = $bare;
            }
        }

        return $best;
    }

    private static function first_hit($text, $pattern) {
        if ($pattern === null || !preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        return [
            'matched_as' => $m[0][0],
            'position'   => mb_strlen(substr($text, 0, $m[0][1])),
        ];
    }

    /**
     * Words too generic to be used as standalone search terms.
     * These cause massive false positives when extracted from entity names.
     */
    const TERM_BLACKLIST = [
        'вместе', 'движение', 'фирма', 'братство', 'независимость',
        'мемориал', 'эхо', 'сирена', 'правда', 'победа', 'свобода',
        'родина', 'союз', 'центр', 'община', 'партия', 'фонд',
        'армия', 'мост', 'единство', 'весна', 'прогресс', 'возрождение',
        'справедливость', 'держава', 'путь', 'воля', 'честь',
        'поколение', 'агора', 'зимин',
        'голос', 'агентство', 'белый', 'атака', 'акцент', 'арктика',
        'башня', 'таганрог', 'база', 'поколения', 'мнение',
        // Countries
        'швейцария', 'финляндия', 'норвегия', 'германия', 'франция',
        'великобритания', 'нидерланды', 'турция', 'канада', 'литва',
        'латвия', 'эстония', 'польша', 'болгария', 'чехия', 'украина',
        'грузия', 'сша', 'япония', 'израиль', 'испания', 'италия',
        'азербайджан', 'молдова', 'казахстан',
        // Regions
        'донбасс', 'крым', 'кавказ', 'сибирь',
    ];

    // These short aliases also name ordinary things or phrases in an article.
    private const AMBIGUOUS_ALIASES = [
        'после', 'республика', 'квартира', 'проект', 'сфера', 'реанимация',
        'выход', 'сеть', 'бумага', 'весьма', 'гроза', 'бюро', 'действие', 'черта',
        'холод', 'полигон', 'довод', 'объектив', 'сова', 'маяк', 'смола', 'реверс',
    ];

    /**
     * Слова, из которых состоят обычные фразы. Если алиас собран ТОЛЬКО из
     * них («Служба поддержки», «Латвийская Республика»), искать его без кавычек
     * нельзя: в реестре это часть названия, а в тексте статьи обычный оборот.
     */
    const GENERIC_WORDS = [
        'служба', 'службы', 'службу', 'поддержка', 'поддержки', 'поддержку',
        'помощь', 'помощи', 'фонд', 'фонда', 'центр', 'центра', 'союз',
        'организация', 'организации', 'общество', 'общества', 'группа', 'группы',
        'институт', 'комитет', 'совет', 'ассоциация', 'объединение', 'инициатива',
        'платформа', 'форум', 'клуб', 'школа', 'университет', 'академия',
        'лаборатория', 'мастерская', 'редакция', 'издание', 'издания', 'газета',
        'журнал', 'портал', 'канал', 'сайт', 'новости', 'информация',
        'информационный', 'информационное', 'право', 'права', 'прав', 'правам',
        'человека', 'людей', 'защита', 'защиты', 'защите', 'защиту',
        'республика', 'республики', 'федерация', 'федерации',
        'латвийская', 'литовская', 'эстонская', 'немецкая', 'российская',
        'российский', 'украинская', 'американская', 'чешская', 'польская',
        'международная', 'международный', 'международное',
        'общественная', 'общественное', 'общественный',
        'независимая', 'независимый', 'независимое',
        'некоммерческая', 'некоммерческое', 'благотворительный',
        'региональная', 'региональный', 'местная', 'местный',
        'молодежная', 'молодёжная', 'женская', 'женщин', 'молодежь', 'молодёжь',
        'новое', 'новый', 'новая', 'новые', 'поколение', 'поколения',
        'движение', 'движения', 'христианское', 'христианская', 'религиозная',
        'церковь', 'община', 'миссия', 'проект', 'проекта', 'программа',
        'открытая', 'открытый', 'открытое', 'свободная', 'свободный', 'свободное',
        'гражданская', 'гражданский', 'гражданское', 'народная', 'народный',
    ];

    /** Служебные слова, которые сами по себе ничего не решают. */
    const STOP_WORDS = ['и', 'в', 'на', 'по', 'для', 'о', 'об', 'с', 'за', 'из', 'от', 'the', 'of'];

    /**
     * Фраза целиком собрана из общеупотребительных слов?
     * Такие алиасы ищем только в кавычках.
     */
    public static function is_generic_phrase($term) {
        // trim() с многобайтовым списком символов режет байты и портит буквы
        // («центр» -> «цент»), поэтому чистим края регуляркой
        $strip = static function ($w) {
            return preg_replace('/^[«»"„“”\'().,;:]+|[«»"„“”\'().,;:]+$/u', '', $w);
        };
        $words = preg_split('/[\s\-–—]+/u', mb_strtolower(trim((string) $term)), -1, PREG_SPLIT_NO_EMPTY);
        $words = array_values(array_filter(array_map($strip, $words), static function ($w) {
            return $w !== '' && !in_array($w, self::STOP_WORDS, true);
        }));
        // Одиночные слова отсекает TERM_BLACKLIST. Длинные фразы из четырёх и
        // более слов случайными в тексте не бывают: «Международная федерация за
        // права человека» это уже конкретное название, а не оборот речи.
        if (count($words) < 2 || count($words) > 3) {
            return false;
        }
        foreach ($words as $w) {
            if (!in_array($w, self::GENERIC_WORDS, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Алиас, который без кавычек ловил бы обычную речь.
     *
     * Короткое кириллическое название из одного-трёх слов («ВОТ ТАК»,
     * «Служба поддержки», «Досье», «Калининград») в тексте статьи неотличимо
     * от обычного слова. Латиница и цифры (DOXA, SOTA, 7х7) различимы сами
     * по себе, длинные названия из четырёх и более слов - тоже.
     *
     * Составные имена через дефис («Аль-Каида», «Хизб ут-Тахрир») и редкие
     * длинные слова считаем различимыми. Названия городов под это правило тоже
     * подходят, поэтому их убираем в другом месте - у записей местных отделений
     * алиасы не создаются вовсе, см. is_local_branch().
     */
    public static function is_risky_term($alias) {
        $alias = trim((string) preg_replace('/^[«"„“]+|[»"”“]+$/u', '', trim($alias)));
        if ($alias === '') {
            return false;
        }
        if (preg_match('/[A-Za-z0-9]/', $alias)) {
            return false; // латиница или цифры: ни с чем не спутать
        }
        // Дефис между заглавными частями: так пишут имена, а не обиходные слова
        if (preg_match('/\p{Lu}[\p{L}]*-\p{Lu}/u', $alias)) {
            return false;
        }
        $words = preg_split('/\s+/u', $alias, -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) > 3) {
            return false; // длинное название само по себе конкретно
        }
        foreach ($words as $w) {
            if (mb_strlen($w) > 12) {
                return false; // редкое длинное слово различимо
            }
        }
        return true;
    }

    private static $brand_rules = null;

    private static function curated_aliases($name) {
        if (self::$brand_rules === null) {
            self::$brand_rules = function_exists('clem_plugin') && isset(clem_plugin()->brands)
                ? clem_plugin()->brands->get_rules()
                : [];
        }

        $aliases = ['plain' => [], 'quoted' => []];
        if (self::is_local_branch($name) || self::is_fan_club($name)) {
            return $aliases;
        }
        foreach (self::$brand_rules as $rule) {
            if (empty($rule['enabled']) || mb_stripos($name, $rule['match']) === false) {
                continue;
            }
            foreach ($rule['aliases'] as $alias) {
                $aliases['plain'][mb_strtolower($alias)] = $alias;
            }
            foreach ($rule['quoted'] as $alias) {
                $aliases['quoted'][mb_strtolower($alias)] = $alias;
            }
        }
        return $aliases;
    }

    public static function is_local_branch($name) {
        return (bool) preg_match(
            '/^(Местн(ая|ое)|Первичн(ая|ое)|Религиозная группа|Региональн(ая|ое)\s+религиозн)/ui',
            trim((string) $name)
        );
    }

    private static function is_fan_club($name) {
        return (bool) preg_match('/(?<!\pL)клуб\s+болельщиков(?!\pL)/ui', $name);
    }

    /** A locality or supported team's name does not identify the organisation. */
    public static function organization_aliases($name, array $aliases) {
        if (self::is_local_branch($name)) {
            return [];
        }
        if (!self::is_fan_club($name)) {
            return $aliases;
        }
        return array_values(array_filter($aliases, static function ($alias) {
            // Require the club's own name. Nested quotes in an automatic
            // export can leave an unfinished fragment even if it names a club.
            return self::is_fan_club($alias) && preg_match_all('/[\pL\pN]+/u', $alias) >= 4
                && substr_count($alias, '«') === substr_count($alias, '»')
                && substr_count($alias, '"') % 2 === 0;
        }));
    }

    /**
     * Название - это не организация, а обрывок описания со страницы Минюста.
     *
     * Парсер берёт абзацы подряд, поэтому в реестр экстремистских попадают
     * куски вроде «эмблема Партии представляет собой...» или сноска
     * «Организация исключена в связи с ликвидацией...».
     */
    public static function is_junk_name($name) {
        $n = trim((string) $name);
        if ($n === '') {
            return true;
        }
        $starts = '/^(Организация исключена|Организация ликвидирована|Решение[мс]?\s|Признан[оаы]?\s|Указанн|Согласно\s|В соответствии\s|в соответствии\s|Деятельность организации призна|[Ээ]мблема|[Фф]лаг\s|Символика|а также\s|при этом\s|кроме того)/u';
        if (preg_match($starts, $n)) {
            return true;
        }
        if (preg_match('/(представляет собой|имеет свои символы|по основаниям, предусмотренным)/u', $n)) {
            return true;
        }
        return false;
    }

    private static function search_aliases($entity) {
        $aliases = (array) ($entity['aliases'] ?? []);
        return empty($entity['is_person']) ? self::organization_aliases($entity['name'], $aliases) : $aliases;
    }

    /** Recheck saved organisation matches against the current alias rules. */
    public static function is_current_mention($match, $settings) {
        if (!empty($match['is_person'])) {
            return true;
        }

        $variant = empty($match['editor_asterisk']) ? 'strict' : 'all';
        $body = self::build_pattern_body($match, $settings, $variant);
        return $body !== null && preg_match('/\A(?:' . $body . ')\z/ui', $match['matched_as'] ?? '') === 1;
    }

    public static function search_terms($entity) {
        $name = $entity['name'];
        $terms = array_merge([$name], self::search_aliases($entity));
        if (empty($entity['is_person']) && (self::is_local_branch($name) || self::is_fan_club($name))) {
            // Registration numbers are part of the source row, not of its name.
            $terms[] = rtrim(preg_replace('/\s*\(ОГРН\s*[:№]?\s*\d+\)\s*$/ui', '', $name));
        }

        $cleaned = [];
        foreach ($terms as $term) {
            $t = trim($term);
            if (mb_strlen($t) < 3) {
                continue;
            }
            // Skip blacklisted single-word terms
            if (in_array(mb_strtolower($t), self::TERM_BLACKLIST, true)) {
                continue;
            }
            $cleaned[] = $t;
            $stripped = preg_replace('/^[«"\']+|[»"\']+$/u', '', $t);
            if ($stripped !== $t && mb_strlen($stripped) >= 3) {
                if (!in_array(mb_strtolower($stripped), self::TERM_BLACKLIST, true)) {
                    $cleaned[] = $stripped;
                }
            }
        }
        return array_unique($cleaned);
    }

    /* ------------------------------------------------------------------
     * Контекст: цитаты, ссылки, прямая речь, встроенные посты
     * ------------------------------------------------------------------ */

    /**
     * Блочные элементы, внутри которых упоминание считается «в контексте»
     * целиком, вместе с подводкой и подписью в соседних блоках.
     */
    private static function context_element_patterns($triggers) {
        $patterns = [];
        if (!empty($triggers['blockquote'])) {
            $patterns[] = '<blockquote\b[^>]*>.*?<\/blockquote>';
            $patterns[] = '<q\b[^>]*>.*?<\/q>';
        }
        if (!empty($triggers['embed'])) {
            $patterns[] = '<figure\b[^>]*class=["\'][^"\']*wp-block-embed[^"\']*["\'][^>]*>.*?<\/figure>';
            $patterns[] = '<!--\s*wp:(?:core-)?embed\b.*?<!--\s*\/wp:(?:core-)?embed\s*-->';
            $patterns[] = '<iframe\b[^>]*>.*?<\/iframe>';
        }
        return $patterns;
    }

    /**
     * Делит HTML на блоки по границам абзацев, пунктов списка и заголовков.
     */
    private static function split_blocks($html) {
        // Пустая строка тоже граница абзаца: классический редактор хранит текст
        // без тегов <p>, их расставляет wpautop уже при выводе. Без этого вся
        // статья была одним блоком, и ссылка в конце делала «контекстом» весь текст.
        $parts = preg_split(
            '/<\/(?:p|li|div|h[1-6]|td|th|section|article|figcaption|cite|dd|dt)>|<br\s*\/?>|\R\s*\R/i',
            $html
        );
        $out = [];
        foreach ($parts as $p) {
            $p = trim($p);
            // Служебные куски без видимого текста (комментарии блоков и т.п.) пропускаем,
            // иначе они сбивают счёт соседей у цитат
            if ($p === '' || trim(wp_strip_all_tags($p)) === '') {
                continue;
            }
            $out[] = $p;
        }
        return $out;
    }

    /**
     * Собирает текст «контекстных» участков статьи: содержимое цитат и
     * встроенных постов вместе с соседними блоками (там обычно стоит подводка
     * «как заявил Иванов» и подпись), абзацы с гиперссылками, абзацы с прямой
     * речью в кавычках, а также адреса самих ссылок.
     *
     * Упоминание считается сделанным в контексте, если имя нашлось в этом тексте.
     */
    public static function extract_context_text($html, $triggers) {
        $blocks    = [];
        $elem_pats = self::context_element_patterns($triggers);

        if (!empty($elem_pats)) {
            $split = preg_split(
                '/(' . implode('|', $elem_pats) . ')/is',
                $html, -1, PREG_SPLIT_DELIM_CAPTURE
            );
            foreach ($split as $i => $part) {
                if ($i % 2 === 1) {
                    $blocks[] = ['html' => $part, 'anchor' => true];
                    continue;
                }
                foreach (self::split_blocks($part) as $b) {
                    $blocks[] = ['html' => $b, 'anchor' => false];
                }
            }
        } else {
            foreach (self::split_blocks($html) as $b) {
                $blocks[] = ['html' => $b, 'anchor' => false];
            }
        }

        $qualify = [];
        foreach ($blocks as $i => $b) {
            $ok = $b['anchor'];
            if (!$ok && !empty($triggers['link']) && preg_match('/<a\s[^>]*href=/i', $b['html'])) {
                $ok = true;
            }
            // Прямая речь, а НЕ закавыченный термин. «иностранным агентом»,
            // «нежелательной» - это термины в кавычках, из-за них абзац раньше
            // ошибочно считался цитатой и любой иноагент в нём получал метку.
            // Требуем фрагмент, похожий на фразу: длинный и из нескольких слов.
            if (!$ok && !empty($triggers['quotes'])
                && preg_match_all('/[«"„“]\s*([^«»"„“]{25,})\s*[»"”“]/u', wp_strip_all_tags($b['html']), $qm)) {
                foreach ($qm[1] as $quoted) {
                    if (preg_match_all('/\pL+/u', $quoted) >= 4) {
                        $ok = true;
                        break;
                    }
                }
            }
            $qualify[$i] = $ok;
        }

        // Соседи цитат и врезок: подводка перед и подпись после
        foreach ($blocks as $i => $b) {
            if (!empty($b['anchor'])) {
                if (isset($blocks[$i - 1])) {
                    $qualify[$i - 1] = true;
                }
                if (isset($blocks[$i + 1])) {
                    $qualify[$i + 1] = true;
                }
            }
        }

        $chunks = [];
        foreach ($blocks as $i => $b) {
            if (!empty($qualify[$i])) {
                $chunks[] = $b['html'];
            }
        }
        $text = wp_strip_all_tags(implode("\n\n", $chunks));

        // Адреса ссылок: название может стоять в самом URL (bellingcat.com)
        if (!empty($triggers['link'])
            && preg_match_all('/<a\s[^>]*href=["\']([^"\']+)["\']/i', $html, $m)) {
            $text .= "\n" . implode("\n", $m[1]);
        }

        return $text;
    }

    public function scan_text($text, $entities = null) {
        $settings = clem_plugin()->get_settings();
        if ($entities === null) {
            $entities = clem_plugin()->entities->get_for_marking(!empty($settings['mark_excluded']));
        }
        $plain    = wp_strip_all_tags($text);
        $context  = null;
        $found    = [];

        $mode     = $settings['surname_mode'] ?? 'confirmed';
        $has_star = mb_strpos($plain, '*') !== false;

        // Отсев по основам слов: две тысячи регулярных выражений на каждый
        // материал - самая дорогая часть прохода по архиву, а большинство
        // сущностей в тексте не встречается ни в каком виде
        // Отключается фильтром на случай, если отсев когда-нибудь ошибётся
        $prefilter  = (bool) apply_filters('clem_scan_prefilter', true);
        $text_stems = $prefilter ? self::text_stems($plain) : [];

        foreach ($entities as $entity) {
            if (($entity['type'] ?? '') === 'fedsfm_person'
                && (!in_array($settings['fedsfm_people_mode'] ?? 'off', ['track', 'mark'], true)
                    || (isset($entity['is_active']) && !$entity['is_active']))) {
                continue;
            }
            if ($prefilter) {
                $stems = self::entity_stems($entity, $settings);
                if (!empty($stems) && !array_intersect_key($stems, $text_stems)) {
                    continue;
                }
            }
            // Полное имя ищем по всей статье: этим подтверждается, что
            // дальнейшие упоминания одной фамилии относятся к тому же человеку
            $strict     = self::first_hit($plain, self::build_pattern($entity, $settings, 'strict'));
            $allow_bare = ($mode === 'always') || ($mode === 'confirmed' && $strict !== null);

            $hit = self::match_entity($plain, $entity, $settings, $allow_bare);
            // Ручная звёздочка редактора («Монгайт**») подтверждает сущность
            // даже там, где обычные правила её пропустили бы
            $editor_asterisk = $hit === null && $has_star;
            if ($editor_asterisk) {
                $hit = self::asterisk_hit($plain, $entity, $settings);
            }
            if ($hit === null) {
                continue;
            }

            $match = [
                'id'         => (int) $entity['id'],
                'name'       => $entity['name'],
                'type'       => $entity['type'],
                'matched_as' => $hit['matched_as'],
                'position'   => $hit['position'],
            ];

            if ($editor_asterisk) {
                $match['editor_asterisk'] = true;
            }
            if ($entity['type'] === 'fedsfm_person') {
                $match['full_name_match'] = true;
            }

            // Признак «упомянут в цитате или ссылке» считаем всегда, независимо
            // от настройки: тогда её переключение работает без пересканирования.
            // Право искать одну фамилию берём от всей статьи, а не от вырезки:
            // подводка «По словам Пономарева:» стоит рядом с цитатой, а полное
            // имя может быть абзацем выше.
            if ($entity['type'] === 'inoagent') {
                if ($context === null) {
                    $context = self::extract_context_text($text, $settings['context_triggers']);
                }
                $match['in_context'] =
                    self::match_entity($context, $entity, $settings, $allow_bare) !== null;
            }

            $found[] = $match;
        }

        usort($found, fn($a, $b) => $a['position'] - $b['position']);

        // Дедуп внутри одного реестра: дубли-регистрации одного издания
        // схлопываем. Разные реестры сохраняем: организация может быть
        // одновременно иноагентом и нежелательной (DOXA), и это разные статусы
        // с разными датами. Группировка в одну сноску - забота вывода.
        $seen   = [];
        $unique = [];
        foreach ($found as $f) {
            $key = $f['position'] . '|' . mb_strtolower($f['matched_as']) . '|' . $f['type'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[]   = $f;
        }
        return $unique;
    }

    /**
     * Текст записи целиком: заголовок, тело и дополнительные поля.
     *
     * Темы часто выводят подзаголовок или лид отдельным блоком мимо
     * the_content - такие упоминания сканер не видел вовсе. Поля выбираются
     * в настройках; для текста, которого нет в базе, есть фильтр.
     */
    public function collect_text($post, $settings = null) {
        if ($settings === null) {
            $settings = clem_plugin()->get_settings();
        }
        $parts = [$post->post_title, $post->post_content];

        $mode = $settings['extra_fields_mode'] ?? 'off';
        if ($mode !== 'off') {
            $keys = ($mode === 'all')
                ? array_keys(get_post_meta($post->ID))
                : (array) ($settings['extra_fields'] ?? []);

            foreach ($keys as $key) {
                if (strpos($key, '_') === 0) {
                    continue; // служебные поля WordPress и плагинов
                }
                foreach ((array) get_post_meta($post->ID, $key, false) as $value) {
                    if (is_string($value) && trim($value) !== '') {
                        $parts[] = $value;
                    }
                }
            }
        }

        $text = implode("\n\n", array_filter($parts));

        /**
         * Дополнительный текст записи, которого нет в базе: тема собирает
         * заголовочный комплекс на лету.
         *
         * @param string  $extra
         * @param WP_Post $post
         */
        $extra = apply_filters('clem_scan_extra_text', '', $post);
        if (is_string($extra) && trim($extra) !== '') {
            $text .= "\n\n" . $extra;
        }

        return $text;
    }

    /**
     * Произвольные поля, в которых на этом сайте лежит текст.
     *
     * Нужно для настроек: администратор не обязан знать ключи полей своей
     * темы, поэтому показываем их сами с примером содержимого.
     *
     * @return array ключ => пример значения
     */
    public static function discover_meta_keys($limit = 40) {
        global $wpdb;
        $types = clem_plugin()->get_settings()['post_types'];
        if (empty($types)) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($types), '%s'));

        /* phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from WordPress; values are parameterized, and SQL fragments are fixed/allowlisted or generated placeholders. Custom registry storage or selected-column report/batch reads require wpdb; core post/metadata writes use WP APIs. Read current import/scan/admin state; a persistent result could be stale after an editorial update. */
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT pm.meta_key, pm.meta_value
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE p.post_type IN ($placeholders)
               AND p.post_status = 'publish'
               AND pm.meta_key NOT LIKE %s
               AND pm.meta_value != ''
             LIMIT 3000",
            ...array_merge($types, [$wpdb->esc_like('_') . '%'])
        )) ;
        /* phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared */

        $out = [];
        foreach ($rows as $r) {
            if (isset($out[$r->meta_key]) || !is_string($r->meta_value)) {
                continue;
            }
            $value = trim(wp_strip_all_tags($r->meta_value));
            // Только осмысленный текст: числа, id и сериализованное пропускаем
            if ($value === '' || is_numeric($value) || mb_strlen($value) < 12) {
                continue;
            }
            if (preg_match('/^[a:{]|^\{"/', $value)) {
                continue;
            }
            if (!preg_match('/\pL{3,}\s+\pL{3,}/u', $value)) {
                continue;
            }
            $out[$r->meta_key] = mb_substr($value, 0, 90);
            if (count($out) >= $limit) {
                break;
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Записывает находки, сохраняя отметку «когда впервые нашли».
     *
     * Без неё пересканирование делает все находки одинаково свежими, и вопрос
     * «что принесло последнее обновление реестра» остаётся без ответа. Ключ -
     * организация, а не позиция в тексте: правка статьи двигает смещения,
     * но упоминание при этом остаётся тем же самым.
     *
     * @return int сколько организаций найдено в этом материале впервые
     */
    public static function write_matches($post_id, array $found, $now = null) {
        $now = $now ?: current_time('mysql');

        $old  = json_decode((string) get_post_meta($post_id, CLEM_META_KEY, true), true);
        $seen = [];
        foreach ((array) ($old['entities'] ?? []) as $m) {
            $key = ($m['id'] ?? 0) . '|' . ($m['type'] ?? '');
            if (!empty($m['first_seen'])) {
                $seen[$key] = $m['first_seen'];
            }
        }

        $fresh = 0;
        foreach ($found as &$match) {
            $key = ($match['id'] ?? 0) . '|' . ($match['type'] ?? '');
            if (isset($seen[$key])) {
                $match['first_seen'] = $seen[$key];
            } else {
                $match['first_seen'] = $now;
                $fresh++;
            }
        }
        unset($match);

        if (empty($found)) {
            delete_post_meta($post_id, CLEM_META_KEY);
            return 0;
        }

        // wp_slash: update_post_meta снимает слэши и ломает экранирование в JSON
        update_post_meta($post_id, CLEM_META_KEY, wp_slash(wp_json_encode([
            'entities'     => $found,
            'scanned_at'   => $now,
            'list_version' => get_option('clem_list_version', ''),
        ], JSON_UNESCAPED_UNICODE)));

        return $fresh;
    }

    public function scan_post($post_id) {
        $post = get_post($post_id);
        if (!$post) {
            return [];
        }

        $settings   = clem_plugin()->get_settings();
        $post_types = $settings['post_types'] ?: [''];
        if (!in_array($post->post_type, $post_types, true)) {
            return [];
        }

        $found = $this->scan_text($this->collect_text($post, $settings));
        self::write_matches($post_id, $found);

        return $found;
    }

    /* ------------------------------------------------------------------
     * Auto-scan on publish
     * ------------------------------------------------------------------ */

    public function on_post_publish($new_status, $old_status, $post) {
        $settings = clem_plugin()->get_settings();
        if (!$settings['auto_scan_on_publish']) {
            return;
        }
        if ($new_status !== 'publish') {
            return;
        }
        if (!in_array($post->post_type, $settings['post_types'], true)) {
            return;
        }
        $this->scan_post($post->ID);
    }

    /** Scan drafts and other explicit editorial saves when review warnings are enabled. */
    public function on_editor_save($post_id, $post) {
        $settings = clem_plugin()->get_settings();
        if (empty($settings['editor_review_warning'])
            || !in_array($post->post_type, $settings['post_types'], true)
            || !in_array($post->post_status, ['draft', 'pending', 'future', 'private', 'publish'], true)
            || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
            || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)
            || !current_user_can('edit_others_posts') || !current_user_can('edit_post', $post_id)) {
            return;
        }
        if ($post->post_status === 'publish' && $settings['auto_scan_on_publish']) {
            return; // the regular publication hook has already scanned the post
        }
        $this->scan_post($post_id);
    }

    /* ------------------------------------------------------------------
     * AJAX batch scan
     * ------------------------------------------------------------------ */

    /**
     * Бюджет времени на один AJAX-запрос, безопасно ниже max_execution_time.
     *
     * Сканирование 1.5 тяжелее прежнего (словоформы), и фиксированные 50 статей
     * на медленном хостинге упирались в лимит выполнения PHP: запрос падал с
     * фатальной ошибкой, а браузер получал HTML вместо JSON. Поэтому за запрос
     * обрабатываем не фиксированное число статей, а сколько успеем за этот бюджет.
     */
    public static function time_budget() {
        $max = (int) ini_get('max_execution_time');
        // Системный cron через WP-CLI: обрывать нечему, и растягивать проход
        // архива на часы незачем. Веб-запрос при этом остаётся коротким
        if (defined('WP_CLI') && WP_CLI && $max <= 0) {
            $budget = 120.0;
        } elseif ($max <= 0) {
            $budget = 15.0; // лимита нет, но контекст веб-запроса
        } else {
            // Половина лимита, но не больше 15 c и всегда с запасом ниже лимита
            $budget = min(15.0, $max * 0.5);
            $budget = max(2.0, min($budget, $max - 3.0));
        }
        return (float) apply_filters('clem_scan_time_budget', $budget, $max);
    }

    public function ajax_scan_init() {
        check_ajax_referer('clem_scan_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        global $wpdb;
        $settings   = clem_plugin()->get_settings();
        $post_types = $settings['post_types'] ?: [''];
        $placeholders = implode(',', array_fill(0, count($post_types), '%s'));

        $mode = sanitize_text_field(wp_unslash($_POST['mode'] ?? 'all'));

        $where = "post_type IN ($placeholders) AND post_status = 'publish'";
        $params = $post_types;

        if ($mode === 'recent') {
            $where   .= ' AND post_date >= DATE_SUB(NOW(), INTERVAL 7 DAY)';
        }

        /* phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table names come from WordPress; values are parameterized, and SQL fragments are fixed/allowlisted or generated placeholders. Custom registry storage or selected-column report/batch reads require wpdb; core post/metadata writes use WP APIs. Read current import/scan/admin state; a persistent result could be stale after an editorial update. */
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE $where",
            ...$params
        )) ;
        /* phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare */

        $state = [
            'status'              => 'running',
            'mode'                => $mode,
            'total'               => $total,
            'offset'              => 0,
            'posts_with_matches'  => 0,
            'total_mentions'      => 0,
            'started_at'          => current_time('mysql'),
        ];
        set_transient(self::SCAN_STATE_KEY, $state, HOUR_IN_SECONDS);

        wp_send_json_success($state);
    }

    public function ajax_scan_process() {
        check_ajax_referer('clem_scan_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        $state = get_transient(self::SCAN_STATE_KEY);
        if (!$state || $state['status'] !== 'running') {
            wp_send_json_error('No active scan');
        }

        global $wpdb;
        $settings     = clem_plugin()->get_settings();
        $post_types   = $settings['post_types'] ?: [''];
        $placeholders = implode(',', array_fill(0, count($post_types), '%s'));

        // Выборка из БД ограничена сверху; сколько реально обработаем,
        // решает бюджет времени ниже
        $batch_size = 25;
        $offset     = (int) $state['offset'];

        $where  = "post_type IN ($placeholders) AND post_status = 'publish'";
        $params = $post_types;

        if ($state['mode'] === 'recent') {
            $where .= ' AND post_date >= DATE_SUB(NOW(), INTERVAL 7 DAY)';
        }

        $params[] = $batch_size;
        $params[] = $offset;

        /* phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table names come from WordPress; values are parameterized, and SQL fragments are fixed/allowlisted or generated placeholders. Custom registry storage or selected-column report/batch reads require wpdb; core post/metadata writes use WP APIs. Read current import/scan/admin state; a persistent result could be stale after an editorial update. */
        $posts = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_title, post_content FROM {$wpdb->posts} WHERE $where ORDER BY ID ASC LIMIT %d OFFSET %d",
            ...$params
        )) ;
        /* phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber */

        $entities = clem_plugin()->entities->get_for_marking(!empty($settings['mark_excluded']));
        $now      = current_time('mysql');

        $budget    = self::time_budget();
        $start     = microtime(true);
        $processed = 0;

        wp_suspend_cache_addition(true);

        try {
            foreach ($posts as $post) {
                $found = $this->scan_text($this->collect_text($post, $settings), $entities);
                // Через write_matches, иначе теряется отметка «когда впервые нашли»
                self::write_matches($post->ID, $found, $now);
                if (!empty($found)) {
                    $state['posts_with_matches']++;
                    $state['total_mentions'] += count($found);
                }

                $processed++;
                // Отдаём управление, не дожидаясь лимита выполнения PHP.
                // Хотя бы одну статью за запрос обрабатываем всегда, прогресс идёт.
                if (microtime(true) - $start > $budget) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            wp_suspend_cache_addition(false);
            $state['offset'] = $offset + $processed;
            set_transient(self::SCAN_STATE_KEY, $state, HOUR_IN_SECONDS);
            wp_send_json_error(__('An error occurred while scanning: ', 'chekazoid-legal-entity-marks') . $e->getMessage());
        }

        wp_suspend_cache_addition(false);
        wp_cache_flush_runtime();

        $state['offset'] = $offset + $processed;

        // complete только когда дошли до конца, а не когда прервались по бюджету
        if ($state['offset'] >= $state['total'] || empty($posts)) {
            $state['status']      = 'complete';
            $state['finished_at'] = current_time('mysql');
        }

        set_transient(self::SCAN_STATE_KEY, $state, HOUR_IN_SECONDS);
        wp_send_json_success($state);
    }

    public function ajax_scan_cancel() {
        check_ajax_referer('clem_scan_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
        }

        $state = get_transient(self::SCAN_STATE_KEY);
        if ($state) {
            $state['status'] = 'cancelled';
            set_transient(self::SCAN_STATE_KEY, $state, HOUR_IN_SECONDS);
        }

        wp_send_json_success(['status' => 'cancelled']);
    }

    /* ------------------------------------------------------------------
     * Batch scan for WP-CLI / Cron
     * ------------------------------------------------------------------ */

    public function batch_scan($args = []) {
        global $wpdb;

        $settings     = clem_plugin()->get_settings();
        $post_types   = $settings['post_types'] ?: [''];
        $placeholders = implode(',', array_fill(0, count($post_types), '%s'));

        $batch_size = (int) ($args['batch'] ?? 500);
        $dry_run    = !empty($args['dry_run']);
        $log        = $args['log'] ?? function ($msg) {};

        $where  = "p.post_type IN ($placeholders) AND p.post_status = 'publish'";
        $params = $post_types;

        if (!empty($args['post_id'])) {
            $found = $this->scan_post((int) $args['post_id']);
            return ['posts_with_matches' => empty($found) ? 0 : 1, 'total_mentions' => count($found)];
        }

        if (!empty($args['recent'])) {
            $where .= ' AND p.post_date >= DATE_SUB(NOW(), INTERVAL ' . (int) $args['recent'] . ' DAY)';
        }

        /* phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table names come from WordPress; values are parameterized, and SQL fragments are fixed/allowlisted or generated placeholders. Custom registry storage or selected-column report/batch reads require wpdb; core post/metadata writes use WP APIs. Read current import/scan/admin state; a persistent result could be stale after an editorial update. */
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE $where",
            ...$params
        )) ;
        /* phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare */
        $log("Posts to scan: $total (batch size: $batch_size)");

        if ($total === 0) {
            return ['posts_with_matches' => 0, 'total_mentions' => 0];
        }

        $entities = clem_plugin()->entities->get_for_marking(!empty($settings['mark_excluded']));
        $now      = current_time('mysql');
        $offset   = 0;
        $posts_with_matches = 0;
        $total_mentions     = 0;

        wp_suspend_cache_addition(true);

        while ($offset < $total) {
            $batch_params = array_merge($params, [$batch_size, $offset]);
            /* phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Table names come from WordPress; values are parameterized, and SQL fragments are fixed/allowlisted or generated placeholders. Custom registry storage or selected-column report/batch reads require wpdb; core post/metadata writes use WP APIs. Read current import/scan/admin state; a persistent result could be stale after an editorial update. */
            $posts = $wpdb->get_results($wpdb->prepare(
                "SELECT p.ID, p.post_title, p.post_content FROM {$wpdb->posts} p WHERE $where ORDER BY p.ID ASC LIMIT %d OFFSET %d",
                ...$batch_params
            )) ;
            /* phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber */
            if (empty($posts)) {
                break;
            }

            foreach ($posts as $post) {
                $found = $this->scan_text($this->collect_text($post, $settings), $entities);
                if (!empty($found)) {
                    if (!$dry_run) {
                        self::write_matches($post->ID, $found, $now);
                    }
                    $posts_with_matches++;
                    $total_mentions += count($found);
                } else {
                    if (!$dry_run) {
                        delete_post_meta($post->ID, CLEM_META_KEY);
                    }
                }
            }

            $offset += $batch_size;
            wp_cache_flush_runtime();
            $log("Processed $offset / $total ...");
        }

        wp_suspend_cache_addition(false);

        return [
            'posts_with_matches' => $posts_with_matches,
            'total_mentions'     => $total_mentions,
            'total_posts'        => $total,
        ];
    }
}
