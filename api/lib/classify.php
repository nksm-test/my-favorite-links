<?php
// Раздел, приоритет и «новость или нет»: Jev when a key is set, rules otherwise. Port of src/classify.ts.
declare(strict_types=1);
defined('GL') || exit;

const NEWS_HOSTS = [
    'ria.ru', 'tass.ru', 'tass.com', 'rbc.ru', 'interfax.ru', 'kommersant.ru', 'meduza.io', 'lenta.ru', 'gazeta.ru',
    'iz.ru', 'vedomosti.ru', 'fontanka.ru', 'rg.ru', 'novayagazeta.ru', 'novayagazeta.eu', 'bbc.com', 'bbc.co.uk',
    'reuters.com', 'apnews.com', 'cnn.com', 'nytimes.com', 'theguardian.com', 'bloomberg.com', 'dw.com',
    'euronews.com', 'aljazeera.com', 'theverge.com', 'techcrunch.com', 'news.ycombinator.com', 'mash.ru',
    'svoboda.org', 'currenttime.tv', 'forbes.ru', 'thebell.io', 'rtvi.com', 'cnbc.com', 'washingtonpost.com',
];
const NEWS_WORDS = '/(?<![\p{L}\p{N}])(срочн\p{L}*|сегодня|заявил\p{L}*|новост\p{L}*|breaking|news)(?![\p{L}\p{N}])/iu';
const CATEGORY_RULES = [
    ['Рецепты и быт', '/(?<![\p{L}])(рецепт|кухн|блюд|готовим|выпечк|ужин|завтрак|салат|суп|recipe|cooking|уборк|ремонт квартир|дача|огород)/iu'],
    ['Обучение', '/(?<![\p{L}])(курс|урок|обучени|учеб|лекци|туториал|tutorial|course|learn|гайд|guide|how to|как научиться|вебинар)/iu'],
    ['Путешествия', '/(?<![\p{L}])(путешеств|отел|авиабилет|перелёт|перелет|туризм|турист|виза|маршрут|travel|trip|booking\.com|airbnb)/iu'],
    ['Покупки', '/(?<![\p{L}])(купить|скидк|распродаж|магазин|заказ|промокод|цена|shop|sale|ozon|wildberries|aliexpress|amazon|market\.yandex)/iu'],
    ['Работа и бизнес', '/(?<![\p{L}])(работ|ваканси|бизнес|стартап|карьер|резюме|собеседован|менеджмент|маркетинг|продаж|инвест|startup|business|career|hiring)/iu'],
    ['Технологии', '/(?<![\p{L}])(технолог|программ|разработ|нейросет|искусственн\p{L}* интеллект|ai|ии|gpt|llm|javascript|typescript|python|github|айти|it|гаджет|смартфон|iphone|android|linux|софт|software|developer)(?![\p{L}])/iu'],
    ['Развлечения', '/(?<![\p{L}])(фильм|сериал|кино|игр[аыу]|музык|песн|концерт|мем|юмор|приколы|аниме|movie|music|game|netflix)/iu'],
    ['Чтение и статьи', '/(?<![\p{L}])(стать[яи]|лонгрид|книг|эссе|article|blog|блог|читать|essay)/iu'],
];
const SOURCE_CATEGORY = ['youtube' => 'Видео', 'tiktok' => 'Видео', 'habr' => 'Технологии'];
const IMPORTANT_MARK = '/(?<![\p{L}\p{N}_])#?(срочно|важно)(?![\p{L}\p{N}_])|!!/iu';
const SOMEDAY_MARK = '/(?<![\p{L}\p{N}_])(#потом|когда-нибудь)(?![\p{L}\p{N}_])/iu';
const SOMEDAY_CATEGORY = 'Развлечения';
const READING_HOSTS = ['medium.com', 'substack.com', 'habr.com', 'vc.ru', 'dzen.ru', 'teletype.in', 'telegra.ph'];

const CATEGORY_HINTS = [
    'Новости' => 'Новость: сообщение о недавнем событии, политике, экономике, происшествии',
    'Чтение и статьи' => 'Статья, лонгрид, эссе, блог или книга для чтения',
    'Видео' => 'Видео, ролик, клип, стрим',
    'Обучение' => 'Курс, урок, инструкция, гайд — чтобы чему-то научиться',
    'Работа и бизнес' => 'Работа, карьера, вакансии, бизнес, маркетинг, финансы',
    'Технологии' => 'Технологии, программирование, ИИ, гаджеты, софт',
    'Покупки' => 'Товар, магазин, скидка — что-то купить',
    'Рецепты и быт' => 'Рецепт, кулинария, дом, ремонт, быт',
    'Путешествия' => 'Путешествия, места, отели, билеты, маршруты',
    'Развлечения' => 'Фильмы, сериалы, музыка, игры, юмор',
    'Другое' => 'Ничего из перечисленного не подходит',
];
const PRIORITY_LEVELS = [
    'Когда-нибудь: можно посмотреть когда-нибудь или забыть — развлечение, любопытный факт, ничего не теряется',
    'Обычное: полезно, стоит посмотреть в ближайшие дни',
    'Важно: нужно не упустить — касается работы, денег, здоровья, сроков или решения, которое надо принять',
];
const NONE_CHOICE = 'ни одно';
const JEV_TIMEOUT = 10;

function pick_category(array $categories, string $wanted): ?string
{
    $lower = mb_strtolower($wanted, 'UTF-8');
    foreach ($categories as $c) {
        if (mb_strtolower($c, 'UTF-8') === $lower) return $c;
    }
    return null;
}

function fallback_category(array $categories): string
{
    return pick_category($categories, OTHER_CATEGORY) ?? OTHER_CATEGORY;
}

/** $input: title, description, text, url, source, note */
function classify_rules(array $input, array $categories): array
{
    $host = host_of($input['url']);
    $ownText = $input['url'] ? '' : mb_substr($input['text'], 0, 1500);
    $words = implode(' ', [$input['title'], $input['description'], $input['note'], $ownText, $input['url'] ?? '']);
    $tgChannelPost = $input['source'] === 'telegram' && $input['url'] && preg_match('~^https?://(www\.)?t(elegram)?\.me/(s/)?\w+/\d+~i', $input['url']);
    $isNews = host_matches($host, NEWS_HOSTS) || preg_match('/(^|\.)news\./', $host ?? '') || $tgChannelPost || preg_match(NEWS_WORDS, $words);
    $isNews = (bool) $isNews;

    $category = null;
    if (isset(SOURCE_CATEGORY[$input['source']])) $category = pick_category($categories, SOURCE_CATEGORY[$input['source']]);
    if (!$category && $isNews) $category = pick_category($categories, 'Новости');
    if (!$category) {
        foreach (CATEGORY_RULES as [$name, $pattern]) {
            if (preg_match($pattern, $words)) {
                $category = pick_category($categories, $name);
                if ($category) break;
            }
        }
    }
    if (!$category && host_matches($host, READING_HOSTS)) $category = pick_category($categories, 'Чтение и статьи');
    $chosen = $category ?? fallback_category($categories);

    $marks = $input['note'] . ' ' . $input['title'];
    if (preg_match(IMPORTANT_MARK, $marks)) $priority = 3;
    elseif (preg_match(SOMEDAY_MARK, $marks)) $priority = 1;
    elseif ($isNews) $priority = 3;
    elseif (mb_strtolower($chosen, 'UTF-8') === mb_strtolower(SOMEDAY_CATEGORY, 'UTF-8')) $priority = 1;
    else $priority = 2;
    return ['category' => $chosen, 'priority' => $priority, 'isNews' => $isNews, 'by' => 'rules'];
}

function classify_jev(array $input, array $categories, string $apiKey, string $baseUrl): ?array
{
    $base = rtrim($baseUrl !== '' ? $baseUrl : (str_starts_with($apiKey, 'sk-or-') ? 'https://openrouter.ai/api' : 'https://api.typesafe.ai'), '/');
    $criteria = [];
    foreach ($categories as $name) $criteria[$name] = CATEGORY_HINTS[$name] ?? "Запись относится к разделу «{$name}»";
    $criteria[NONE_CHOICE] = 'Ни один раздел не подходит';
    $body = [
        'model' => 'jev-latest',
        'state' => [
            'title' => $input['title'], 'description' => $input['description'], 'text' => mb_substr($input['text'], 0, 2000),
            'url' => $input['url'] ?? '', 'source' => $input['source'], 'note' => $input['note'],
        ],
        'questions' => [
            'category' => ['type' => 'choice', 'instructions' => 'В какой раздел избранного положить эту запись? Смотри на `title`, `description`, `text`, `url` и `note`.', 'criteria' => $criteria],
            'priority' => ['type' => 'score', 'instructions' => 'Насколько важно владельцу вернуться к этой записи? Смотри на `title`, `description`, `text` и особенно на `note` — пометку владельца.', 'criteria' => PRIORITY_LEVELS],
            'is_news' => ['type' => 'noul', 'instructions' => 'Это новость — сообщение о конкретном недавнем событии (`title`, `description`, `text`)?'],
        ],
    ];
    $ch = curl_init("$base/v1/systemone");
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => JEV_TIMEOUT, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => ["authorization: Bearer $apiKey", 'content-type: application/json'],
        CURLOPT_POSTFIELDS => gl_json($body),
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($raw === false || $status < 200 || $status >= 300) return null;
    $answers = json_decode($raw, true)['answers'] ?? null;
    if (!is_array($answers)) return null;
    $cat = $answers['category'] ?? null;
    $pri = $answers['priority'] ?? null;
    $news = $answers['is_news'] ?? null;
    if (!is_array($cat) || !is_string($cat['choice'] ?? null)) return null;
    if (!is_array($pri) || !is_numeric($pri['score'] ?? null)) return null;
    if (!is_array($news) || !is_numeric($news['noul'] ?? null)) return null;
    $confidence = is_numeric($cat['confidence'] ?? null) ? (float) $cat['confidence'] : 0.0;
    $chosen = in_array($cat['choice'], $categories, true) ? $cat['choice'] : null;
    $category = $chosen !== null && $confidence >= 0.5 ? $chosen : fallback_category($categories);
    $level = max(0, min(count(PRIORITY_LEVELS) - 1, (int) round((float) $pri['score'])));
    return ['category' => $category, 'priority' => $level + 1, 'isNews' => (float) $news['noul'] >= 0.5, 'by' => 'jev'];
}

function classify_item(array $input, array $categories, array $config): array
{
    $key = trim((string) ($config['JEV_API_KEY'] ?? ''));
    if ($key !== '') {
        try {
            $result = classify_jev($input, $categories, $key, trim((string) ($config['TYPESAFE_BASE_URL'] ?? '')));
            if ($result) return $result;
        } catch (Throwable $e) {
            // fall through to the rules
        }
    }
    try {
        return classify_rules($input, $categories);
    } catch (Throwable $e) {
        return ['category' => OTHER_CATEGORY, 'priority' => 2, 'isNews' => false, 'by' => 'rules'];
    }
}
