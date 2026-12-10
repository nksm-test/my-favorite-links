<?php
// Telegram-бот через webhook (на хостинге нет постоянного процесса для long polling). Port of src/telegram.ts.
declare(strict_types=1);
defined('GL') || exit;

const PRIORITY_LABELS = [3 => 'Важно', 2 => 'Обычное', 1 => 'Когда-нибудь'];
const PAIR_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const PAIR_ATTEMPTS = 5;
const PAIR_WINDOW = 15 * 60;
const TEXT_WELCOME = 'Готово, бот привязан к вам. Теперь присылайте что угодно: ссылку, текст, пересланный пост, фото или видео с подписью — всё попадёт в избранное. Команды не нужны.';
const TEXT_DENIED = 'Это личный бот, сохранять в него может только владелец.';
const TEXT_BAD_CODE = 'Код не подошёл. Возьмите свежий код на странице «Каналы» в GreatLinks.';
const TEXT_NEED_CODE = 'Чтобы привязать бота, пришлите /start и код со страницы «Каналы» в GreatLinks, например: /start ABCD2345';
const TEXT_HELP = 'Присылайте любое сообщение: ссылку, текст, пересланный пост, фото или видео с подписью. Я сохраню его в избранное и скажу, в какой раздел оно попало.';
const TEXT_DUPLICATE = 'Уже было в избранном';
const TEXT_PENDING = 'Сохранено, разбираю…';
const TEXT_NOTHING = 'Здесь нечего сохранять: пришлите ссылку или текст.';
const TEXT_FAILED = 'Не получилось сохранить, попробуйте ещё раз позже.';

function tg_api(string $token, string $method, array $body, int $timeout = 15): ?array
{
    $ch = curl_init("https://api.telegram.org/bot$token/$method");
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['content-type: application/json'], CURLOPT_POSTFIELDS => gl_json($body),
    ]);
    $raw = curl_exec($ch);
    curl_close($ch);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) && !empty($data['ok']) ? ['result' => $data['result'] ?? null] : null;
}

/** Secret part of the webhook address and the header Telegram sends back. */
function tg_webhook_secret(string $token): string
{
    return substr(hash('sha256', 'greatlinks-webhook:' . $token), 0, 40);
}

function tg_pair_code(PDO $db, bool $fresh = false): string
{
    $code = $fresh ? null : get_setting($db, 'telegramPairCode');
    if ($code) return $code;
    $code = '';
    foreach (str_split(random_bytes(8)) as $b) $code .= PAIR_ALPHABET[ord($b) % strlen(PAIR_ALPHABET)];
    set_setting($db, 'telegramPairCode', $code);
    return $code;
}

/** State for the «Каналы» page; also makes sure Telegram knows the webhook address. */
function tg_info(PDO $db, array $config, string $apiBase): array
{
    $token = trim((string) ($config['TELEGRAM_BOT_TOKEN'] ?? ''));
    if ($token === '') return ['enabled' => false, 'botUsername' => null, 'ownerLinked' => false, 'pairCode' => ''];
    $hook = $apiBase . '/telegram/' . tg_webhook_secret($token);
    if (get_setting($db, 'telegramWebhook') !== $hook) {
        $ok = tg_api($token, 'setWebhook', ['url' => $hook, 'secret_token' => tg_webhook_secret($token), 'allowed_updates' => ['message']]);
        if ($ok) set_setting($db, 'telegramWebhook', $hook);
    }
    $username = get_setting($db, 'telegramBotUsername');
    if (!$username) {
        $me = tg_api($token, 'getMe', []);
        $username = $me['result']['username'] ?? null;
        if ($username) set_setting($db, 'telegramBotUsername', $username);
    }
    return ['enabled' => true, 'botUsername' => $username, 'ownerLinked' => get_setting($db, 'telegramOwnerId') !== null, 'pairCode' => tg_pair_code($db)];
}

function tg_message_input(array $msg): ?array
{
    $hasText = isset($msg['text']) && is_string($msg['text']);
    $text = trim((string) ($hasText ? $msg['text'] : ($msg['caption'] ?? '')));
    if ($text === '') return null;
    $input = ['text' => $text, 'via' => 'telegram'];
    $entities = ($hasText ? ($msg['entities'] ?? []) : ($msg['caption_entities'] ?? [])) ?: [];
    foreach ($entities as $e) {
        if (($e['type'] ?? '') === 'text_link' && !empty($e['url'])) {
            if (!preg_match('~https?://~i', $text)) $input['url'] = $e['url'];
            break;
        }
    }
    $origin = $msg['forward_origin'] ?? null;
    $isChannel = ($origin['type'] ?? '') === 'channel';
    $chat = $isChannel ? ($origin['chat'] ?? null) : ($msg['forward_from_chat'] ?? null);
    $id = $isChannel ? ($origin['message_id'] ?? null) : ($msg['forward_from_message_id'] ?? null);
    if (!empty($chat['username']) && $id) $input['telegramLink'] = "https://t.me/{$chat['username']}/$id";
    return $input;
}

/**
 * Handles one update. Returns a closure to run after the HTTP answer (saving is done before, so a
 * retry from Telegram finds the duplicate), or null.
 */
function tg_handle_update(PDO $db, ItemStore $store, array $config, array $update): ?Closure
{
    $token = trim((string) ($config['TELEGRAM_BOT_TOKEN'] ?? ''));
    $msg = $update['message'] ?? null;
    if (!$msg || empty($msg['from']) || (isset($msg['chat']['type']) && $msg['chat']['type'] !== 'private')) return null;
    $chatId = $msg['chat']['id'];
    $send = fn(string $text) => fn() => tg_api($token, 'sendMessage', ['chat_id' => $chatId, 'text' => $text]);
    $fromId = (string) $msg['from']['id'];
    $text = trim((string) ($msg['text'] ?? ''));
    $isStart = preg_match('/^\/start(?:@\w+)?(?:\s+(\S+))?\s*$/i', $text, $start);
    $owner = get_setting($db, 'telegramOwnerId');

    if ($isStart && !empty($start[1])) {
        $failures = array_filter(json_decode(get_setting($db, 'telegramPairFailures') ?? '[]', true) ?: [], fn($t) => time() - $t < PAIR_WINDOW);
        if (count($failures) >= PAIR_ATTEMPTS) return $send(TEXT_BAD_CODE);
        if (!hash_equals(tg_pair_code($db), strtoupper(trim($start[1])))) {
            $failures[] = time();
            set_setting($db, 'telegramPairFailures', gl_json(array_values($failures)));
            return $send(TEXT_BAD_CODE);
        }
        set_setting($db, 'telegramOwnerId', $fromId);
        tg_pair_code($db, true); // the code works once
        return $send(TEXT_WELCOME);
    }
    if ($fromId !== $owner) return $send($isStart && $owner === null ? TEXT_NEED_CODE : TEXT_DENIED);
    if ($isStart || preg_match('/^\/help(?:@\w+)?\s*$/i', $text)) return $send(TEXT_HELP);

    $input = tg_message_input($msg);
    if (!$input) return $send(TEXT_NOTHING);
    try {
        [$item, $duplicate] = capture_item($store, $input);
    } catch (CaptureError $e) {
        return $send($e->getMessage());
    } catch (Throwable $e) {
        return $send(TEXT_FAILED);
    }
    if ($duplicate) return $send(TEXT_DUPLICATE);
    return function () use ($store, $config, $item, $send) {
        $done = null;
        try {
            $done = process_item($store, $item['id'], $config);
        } catch (Throwable $e) {
        }
        $answer = $done ? 'Сохранено: ' . $done['category'] . ' · ' . PRIORITY_LABELS[$done['priority']] : TEXT_PENDING;
        $send($answer)();
    };
}
