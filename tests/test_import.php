<?php
require_once __DIR__ . '/wp-stubs.php';
/**
 * Разбор записей реестра: очистка названий, алиасы, домены из поля Минюста.
 * Запуск: php tests/test_import.php
 */
define('ABSPATH','/tmp/'); define('HOUR_IN_SECONDS', 3600);
function add_action(){} function add_filter(){}
function esc_html($s){return $s;} function esc_attr($s){return $s;}
require_once __DIR__ . '/../includes/class-lem-morphology.php';
require_once __DIR__ . '/../includes/class-lem-scanner.php';
require_once __DIR__ . '/../includes/class-lem-banned-sites.php';
require_once __DIR__ . '/../includes/class-lem-importer.php';

$fail = 0;
function eq($d, $got, $want) {
    global $fail;
    $g = is_array($got) ? implode(' | ', $got) : (string) $got;
    $w = is_array($want) ? implode(' | ', $want) : (string) $want;
    $ok = $g === $w;
    if (!$ok) $fail++;
    printf("%s  %-46s %s\n", $ok ? 'OK  ' : 'ФЕЙЛ', mb_substr($d, 0, 46),
        $ok ? $g : "получили «{$g}», ждали «{$w}»");
}

echo "=== хвост страны и организационно-правовой формы ===\n";
eq('Cultural Vistas (США)',      CLEM_Importer::strip_legal_suffix('Cultural Vistas (США)'), 'Cultural Vistas');
eq('Eurasianet, США',            CLEM_Importer::strip_legal_suffix('Eurasianet, США'), 'Eurasianet');
eq('Hidemy.network Ltd.',        CLEM_Importer::strip_legal_suffix('Hidemy.network Ltd.'), 'Hidemy.network');
eq('Dekoder gGmbH, ФРГ (два хвоста)', CLEM_Importer::strip_legal_suffix('Dekoder gGmbH, ФРГ'), 'Dekoder');
eq('Mnenie media z.s., Чешская Республика', CLEM_Importer::strip_legal_suffix('Mnenie media z.s., Чешская Республика'), 'Mnenie media');
eq('без хвоста не трогаем',      CLEM_Importer::strip_legal_suffix('Медиазона'), 'Медиазона');
eq('США внутри названия остаётся', CLEM_Importer::strip_legal_suffix('Радио США сегодня'), 'Радио США сегодня');

echo "\n=== обрывки описания вместо названия ===\n";
$junk = [
    'Организация исключена в связи с ликвидацией юридического лица',
    'эмблема Партии представляет собой стилизованное изображение',
    'В соответствии с Уставом организация действует на территории',
    'Решением Верховного Суда признана экстремистской',
];
foreach ($junk as $j) {
    eq(mb_substr($j, 0, 40), CLEM_Importer::is_junk_name($j) ? 'мусор' : 'название', 'мусор');
}
$real = ['Медиазона', 'Международное религиозное объединение «Свидетели Иеговы»', 'Артподготовка'];
foreach ($real as $r) {
    eq($r, CLEM_Importer::is_junk_name($r) ? 'мусор' : 'название', 'название');
}

echo "\n=== сохранённые служебные строки реестра ===\n";
$law = 'О свободе совести и о религиозных объединениях';
$legacy = [
    'id' => 314,
    'type' => 'extremist',
    'name' => 'Организация исключена в связи с ликвидацией и запретом деятельности по основаниям, '
        . 'предусмотренным статьей 14 Федерального закона от 26.09.1997 № 125-ФЗ «' . $law . '»',
    'aliases' => [$law],
];
$settings = ['match_word_forms' => true];
$article = 'Публикация запрещена статьей 3 Закона «' . $law . '».';
eq('название закона без ложного совпадения', CLEM_Scanner::match_entity($article, $legacy, $settings), null);
eq('звёздочка не подтверждает служебную строку',
    CLEM_Scanner::asterisk_hit($law . '*', $legacy, $settings), null);
$saved_match = $legacy + ['matched_as' => $law];
eq('сохранённое совпадение скрывается', CLEM_Scanner::is_current_mention($saved_match, $settings), false);

$organization = ['id' => 315, 'type' => 'extremist', 'name' => 'Международное религиозное объединение «Свидетели Иеговы»'];
eq('подлинное название находится рядом с названием закона',
    CLEM_Scanner::match_entity($article . ' В реестре есть ' . $organization['name'] . '.', $organization, $settings) !== null,
    true);

$manually_added = ['id' => 316, 'type' => 'extremist', 'name' => 'Флаг свободы', 'is_manual' => 1];
eq('название записи, добавленной вручную, находится',
    CLEM_Scanner::match_entity('Об организации «Флаг свободы».', $manually_added, $settings)['matched_as'] ?? '',
    $manually_added['name']);

echo "\n=== свои домены из поля со ссылками (field_6_s) ===\n";
eq('DOXA: сайт + соцсети',
    CLEM_Importer::extract_own_domains('https://doxa.team/; https://www.instagram.com/doxa_journal/; https://t.me/doxajournal'),
    ['doxa.team']);
eq('Вёрстка: www отбрасывается',
    CLEM_Importer::extract_own_domains('https://www.verstka.media/ https://t.me/verstka'),
    ['verstka.media']);
eq('только соцсети -> пусто',
    CLEM_Importer::extract_own_domains('https://t.me/some_channel; https://youtube.com/@some'),
    []);
eq('поддомен соцсети тоже отсекается',
    CLEM_Importer::extract_own_domains('https://music.apple.com/ru/podcast; https://example.org/'),
    ['example.org']);
eq('пустое поле',            CLEM_Importer::extract_own_domains(''), []);
eq('текст вместо ссылок',    CLEM_Importer::extract_own_domains('сведения отсутствуют'), []);
eq('два своих домена',
    CLEM_Importer::extract_own_domains('https://zona.media/; https://mediazona.ca/'),
    ['zona.media', 'mediazona.ca']);

echo "\n=== аккаунты организации на чужих площадках ===\n";
function acc($list) {
    return array_map(static function ($a) { return $a['domain'] . '/' . $a['account']; }, $list);
}
eq('телеграм и инстаграм DOXA',
    acc(CLEM_Importer::extract_social_accounts('https://doxa.team/; https://www.instagram.com/doxa_journal/; https://t.me/doxajournal')),
    ['instagram.com/doxa_journal', 't.me/doxajournal']);
eq('канал YouTube через /channel/',
    acc(CLEM_Importer::extract_social_accounts('https://www.youtube.com/channel/UCabc123def')),
    ['youtube.com/ucabc123def']);
eq('YouTube через @',
    acc(CLEM_Importer::extract_social_accounts('https://youtube.com/@doxajournal')),
    ['youtube.com/doxajournal']);
eq('ролик YouTube аккаунтом не считается',
    acc(CLEM_Importer::extract_social_accounts('https://www.youtube.com/watch?v=abc')), []);
eq('свой сайт в аккаунты не идёт',
    acc(CLEM_Importer::extract_social_accounts('https://doxa.team/articles/1')), []);
eq('t.me/s/name - служебный сегмент пропускаем',
    acc(CLEM_Importer::extract_social_accounts('https://t.me/s/verstka')), ['t.me/verstka']);

echo "\n=== разбор того, что вводит пользователь ===\n";
$sp = CLEM_Banned_Sites::split_target('t.me/doxajournal');
eq('t.me/doxajournal', $sp['domain'] . ' + ' . $sp['account'], 't.me + doxajournal');
$sp = CLEM_Banned_Sites::split_target('https://www.Example.ORG/some/page');
eq('обычный сайт: путь игнорируется', $sp['domain'] . ' + ' . $sp['account'], 'example.org + ');
$sp = CLEM_Banned_Sites::split_target('vk.com/doxa_journal');
eq('vk.com/doxa_journal', $sp['domain'] . ' + ' . $sp['account'], 'vk.com + doxa_journal');
$sp = CLEM_Banned_Sites::split_target('не ссылка вовсе');
eq('мусор вместо адреса', $sp['domain'] . ' + ' . $sp['account'], ' + ');

echo "\n=== сопоставление ссылки с запрещённым аккаунтом ===\n";
$accounts = [
    ['domain' => 't.me', 'account' => 'doxajournal'],
    ['domain' => 'youtube.com', 'account' => 'verstka'],
];
function m($url, $accounts) {
    $host = parse_url($url, PHP_URL_HOST);
    $r = CLEM_Banned_Sites::match_account($host, $url, $accounts);
    return $r === null ? 'нет' : $r;
}
eq('ссылка на запрещённый канал',      m('https://t.me/doxajournal', $accounts), 't.me/doxajournal');
eq('ссылка на пост в этом канале',     m('https://t.me/doxajournal/1478', $accounts), 't.me/doxajournal');
eq('чужой телеграм-канал не трогаем',  m('https://t.me/kremlin', $accounts), 'нет');
eq('телеграм вообще без аккаунта',     m('https://t.me/', $accounts), 'нет');
eq('YouTube через @ и www',            m('https://www.youtube.com/@verstka', $accounts), 'youtube.com/verstka');
eq('чужой ролик на YouTube',           m('https://www.youtube.com/watch?v=xyz', $accounts), 'нет');
eq('регистр в имени аккаунта',         m('https://t.me/DoxaJournal', $accounts), 't.me/doxajournal');

echo "\n=== алиасы из названия ===\n";
eq('содержимое кавычек',
    CLEM_Importer::generate_aliases('Новостной портал «DOXA»'), ['DOXA']);
eq('хвост страны даёт алиас',
    CLEM_Importer::generate_aliases('Eurasianet, США'), ['Eurasianet']);
eq('кириллический короткий -> в ёлочках',
    CLEM_Importer::generate_aliases('Проект «Центр «Досье»'), ['«Досье»']);
eq('физлицо: Фамилия Имя без кавычек',
    CLEM_Importer::generate_aliases('Иванов Иван Иванович', true), ['Иванов Иван']);
eq('физлицо с псевдонимом',
    CLEM_Importer::generate_aliases('Федоров Мирон Янович «Оксимирон»', true), ['Федоров Мирон', '«Оксимирон»']);

echo "\n=== местные отделения и аббревиатуры ===\n";
eq('местное отделение: алиасов нет',
    CLEM_Importer::generate_aliases('Местная религиозная организация Свидетелей Иеговы «Калининград»'), []);
eq('первичное отделение: алиасов нет',
    CLEM_Importer::generate_aliases('Первичная организация «Йошкар-Ола»'), []);
eq('обычная организация алиасы даёт',
    CLEM_Importer::generate_aliases('Новостной портал «DOXA»'), ['DOXA']);
eq('аббревиатура GIJN',
    CLEM_Importer::acronym('Global Investigative Journalism Network («Глобальная сеть»)'), 'GIJN');
eq('Reporters without Borders -> RWB',
    CLEM_Importer::acronym('Reporters without Borders'), 'RWB');
eq('короткие служебные слова пропускаются',
    CLEM_Importer::acronym('Committee to Protect Journalists'), 'CPJ');
eq('кириллица аббревиатуры не даёт',
    CLEM_Importer::acronym('Международный историко-просветительский центр'), '');
eq('двух букв мало',
    CLEM_Importer::acronym('Open Society'), '');

echo "\n=== что ищется только в кавычках ===\n";
foreach ([['Голос', true], ['Новое поколение', true], ['Аль-Каида', false],
          ['DOXA', false], ['Национал-большевистская партия', false],
          ['Медуза', true], ['Глобальная сеть журналистов-расследователей', false]] as $c) {
    eq('«' . $c[0] . '»', CLEM_Importer::is_risky_alias($c[0]) ? 'в кавычках' : 'как есть',
        $c[1] ? 'в кавычках' : 'как есть');
}

echo "\n=== копия реестра не возвращает исключённых ===\n";
// Понасенкова исключили 11.09.2026, в перечне из поставки (июль) он ещё действующий
eq('копия: исключённый остаётся исключённым',
    CLEM_Importer::resolve_exclusion('2026-09-11', null, false), '2026-09-11');
eq('копия может исключить',
    CLEM_Importer::resolve_exclusion(null, '2026-09-11', false), '2026-09-11');
eq('копия: действующий остаётся действующим',
    (string) CLEM_Importer::resolve_exclusion(null, null, false), '');
eq('копия не переписывает дату исключения',
    CLEM_Importer::resolve_exclusion('2026-09-11', '2026-01-01', false), '2026-09-11');
eq('свежий источник может вернуть запись',
    (string) CLEM_Importer::resolve_exclusion('2026-09-11', null, true), '');
eq('свежий источник исключает',
    CLEM_Importer::resolve_exclusion(null, '2026-09-11', true), '2026-09-11');

echo $fail ? "\nПРОВАЛЕНО: $fail\n" : "\nВСЕ ПРОВЕРКИ ПРОЙДЕНЫ\n";
exit($fail ? 1 : 0);
