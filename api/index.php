<?php
// GreatLinks API for ordinary PHP hosting. The interface lives on GitHub Pages and talks to this over HTTPS.
declare(strict_types=1);
define('GL', true);

require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/url.php';
require __DIR__ . '/lib/items.php';
require __DIR__ . '/lib/classify.php';
require __DIR__ . '/lib/enrich.php';
require __DIR__ . '/lib/capture.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/telegram.php';

mb_internal_encoding('UTF-8');
ini_set('display_errors', '0');

// ---------- config ----------
// Secrets and the database live outside the site folder: ../greatlinks-data/ (see README).
$dataDir = getenv('GREATLINKS_DATA') ?: dirname(__DIR__) . '/greatlinks-data';
$config = is_file("$dataDir/config.php") ? (require "$dataDir/config.php") : [];
if (!is_array($config)) $config = [];
$frontendUrl = rtrim((string) ($config['FRONTEND_URL'] ?? 'https://nksm-test.github.io/my-favorite-links'), '/');
$allowedOrigins = array_filter(array_map('trim', explode(',', (string) ($config['ALLOWED_ORIGINS'] ?? 'https://nksm-test.github.io'))));

// ---------- deferred work (разбор after the answer) ----------
$GLOBALS['gl_deferred'] = [];
$GLOBALS['gl_after'] = [];
function app_defer(int $id): void { $GLOBALS['gl_deferred'][$id] = true; }
function app_after(Closure $fn): void { $GLOBALS['gl_after'][] = $fn; }

// ---------- response helpers ----------
function send_headers(int $status, string $type): void
{
    global $allowedOrigins;
    http_response_code($status);
    header("content-type: $type");
    header('x-content-type-options: nosniff');
    header('referrer-policy: same-origin');
    header('cache-control: no-store');
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
        header("access-control-allow-origin: $origin");
        header('vary: origin');
        header('access-control-allow-methods: GET, POST, PATCH, DELETE, OPTIONS');
        header('access-control-allow-headers: content-type, authorization, x-gl-token');
        header('access-control-max-age: 86400');
    }
}

/** Sends the answer and closes the connection, so slow work can continue without the client waiting. */
function finish(int $status, string $type, string $body): never
{
    send_headers($status, $type);
    header('content-length: ' . strlen($body));
    header('connection: close');
    echo $body;
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
    else { while (ob_get_level() > 0) ob_end_flush(); flush(); }
    run_background();
    exit;
}

function json_out($data, int $status = 200): never
{
    finish($status, 'application/json; charset=utf-8', gl_json($data));
}

function html_out(string $html, int $status = 200): never
{
    finish($status, 'text/html; charset=utf-8', $html);
}

function run_background(): void
{
    global $store, $config;
    if (!isset($store)) return;
    ignore_user_abort(true);
    @set_time_limit(120);
    $started = microtime(true);
    foreach ($GLOBALS['gl_after'] as $fn) {
        try { $fn(); } catch (Throwable $e) { error_log('GreatLinks: ' . $e->getMessage()); }
    }
    $ids = array_keys($GLOBALS['gl_deferred']);
    // Also pick up anything left pending earlier (a failed run, an import), a few at a time.
    foreach ($store->pendingIds(5) as $id) if (!in_array($id, $ids, true)) $ids[] = $id;
    foreach ($ids as $id) {
        if (microtime(true) - $started > 60) break;
        $item = $store->get($id);
        if (!$item || $item['enrichState'] !== 'pending') continue;
        try { process_item($store, $id, $config); } catch (Throwable $e) { error_log('GreatLinks: ' . $e->getMessage()); }
    }
    purge_daily();
}

function purge_daily(): void
{
    global $db, $store;
    $today = gmdate('Y-m-d');
    if (get_setting($db, 'lastPurge') === $today) return;
    set_setting($db, 'lastPurge', $today);
    $store->purgeTrash(30);
}

function escape_html(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function result_page(string $heading, string $message, bool $openButton = false, bool $autoClose = false): string
{
    global $frontendUrl;
    $button = $openButton ? '<a class="button" href="' . escape_html($frontendUrl . '/') . '">Открыть GreatLinks</a>' : '';
    $close = $autoClose ? '<script>setTimeout(function(){window.close()},1500)</script>' : '';
    return '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . escape_html($heading) . ' — GreatLinks</title><style>body{font-family:system-ui,-apple-system,sans-serif;max-width:28rem;margin:3rem auto;padding:0 1rem;color:#1d1d1f;line-height:1.5}'
        . 'h1{font-size:1.4rem;margin:0 0 .5rem}p{margin:.25rem 0 1rem;color:#555;word-break:break-word}'
        . 'a.button{display:inline-block;padding:.6rem 1rem;border-radius:.5rem;background:#2b59c3;color:#fff;text-decoration:none}</style></head><body>'
        . '<h1>' . escape_html($heading) . '</h1><p>' . escape_html($message) . "</p>$button$close</body></html>";
}

// ---------- request ----------
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
if ($base !== '' && str_starts_with($path, $base)) $path = substr($path, strlen($base)) ?: '/';
$path = rawurldecode($path);

if ($method === 'OPTIONS') { send_headers(204, 'text/plain'); exit; }

$rawBody = '';
if (in_array($method, ['POST', 'PATCH', 'DELETE', 'PUT'], true)) {
    $rawBody = (string) file_get_contents('php://input', false, null, 0, 1024 * 1024 + 1);
    if (strlen($rawBody) > 1024 * 1024) json_out(['error' => 'Слишком большой запрос'], 413);
}

function header_value(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return (string) ($_SERVER[$key] ?? ($name === 'authorization' ? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '') : ''));
}

function read_json(): array
{
    global $rawBody;
    if (trim($rawBody) === '') return [];
    $parsed = json_decode($rawBody, true);
    if (!is_array($parsed)) {
        if (json_last_error() !== JSON_ERROR_NONE) throw new StoreError('Неверный JSON в запросе');
        return [];
    }
    return $parsed;
}

function read_capture_fields(): array
{
    global $rawBody;
    $type = header_value('content-type');
    $body = [];
    if (preg_match('/json/i', $type)) $body = read_json();
    elseif (preg_match('/form/i', $type)) { $body = $_POST ?: []; if (!$body) parse_str($rawBody, $body); }
    elseif (preg_match('/text\/plain/i', $type)) $body = ['text' => $rawBody];
    elseif (trim($rawBody) !== '') {
        $parsed = json_decode($rawBody, true);
        $body = is_array($parsed) ? $parsed : ['text' => $rawBody];
    }
    $out = [];
    foreach (['url', 'text', 'title', 'via', 'source', 'saved_at'] as $key) {
        $value = $body[$key] ?? ($_GET[$key] ?? null);
        if (is_string($value)) $out[$key] = $value;
    }
    return $out;
}

try {
    $db = db_open("$dataDir/greatlinks.db");
    $store = new ItemStore($db);
    $auth = new Auth($db, $config);
} catch (Throwable $e) {
    error_log('GreatLinks: ' . $e->getMessage());
    json_out(['error' => 'Сервер не может открыть базу'], 500);
}

$apiBase = rtrim((string) ($config['PUBLIC_URL'] ?? ''), '/');
if ($apiBase === '') {
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $apiBase = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $base;
}

function session_token(): string
{
    $t = header_value('x-gl-token');
    if ($t !== '') return $t;
    if (preg_match('/^Bearer\s+(.+)$/i', header_value('authorization'), $m)) return trim($m[1]);
    return '';
}

function signed_in(): bool
{
    global $auth;
    return $auth->verifySession(session_token());
}

function item_id(string $raw): int
{
    if (!ctype_digit($raw) || (int) $raw <= 0) throw new StoreError('Запись не найдена', 404);
    return (int) $raw;
}

function live_item(int $id): ?array
{
    global $store;
    $item = $store->get($id);
    return $item && !$item['deletedAt'] ? $item : null;
}

function parse_patch(array $b): array
{
    $patch = [];
    $bad = fn($f) => new StoreError("Неверное поле: $f");
    if (array_key_exists('title', $b)) { if (!is_string($b['title'])) throw $bad('title'); $patch['title'] = $b['title']; }
    if (array_key_exists('note', $b)) { if (!is_string($b['note'])) throw $bad('note'); $patch['note'] = $b['note']; }
    if (array_key_exists('tags', $b)) {
        if (!is_array($b['tags']) || array_filter($b['tags'], fn($t) => !is_string($t))) throw $bad('tags');
        $patch['tags'] = array_values($b['tags']);
    }
    if (array_key_exists('category', $b)) { if (!is_string($b['category'])) throw $bad('category'); $patch['category'] = $b['category']; }
    if (array_key_exists('priority', $b)) { if (!in_array($b['priority'], PRIORITIES, true)) throw $bad('priority'); $patch['priority'] = $b['priority']; }
    if (array_key_exists('status', $b)) { if (!in_array($b['status'], STATUSES, true)) throw $bad('status'); $patch['status'] = $b['status']; }
    if (array_key_exists('kind', $b)) { if (!in_array($b['kind'], KINDS, true)) throw $bad('kind'); $patch['kind'] = $b['kind']; }
    return $patch;
}

function list_query(): array
{
    $q = $_GET;
    $int = fn($v) => is_string($v) && ctype_digit($v) ? (int) $v : null;
    $one = fn(array $list, $v) => is_string($v) && in_array($v, $list, true) ? $v : null;
    $priority = $int($q['priority'] ?? null);
    return [
        'q' => trim((string) ($q['q'] ?? '')) ?: null,
        'category' => is_string($q['category'] ?? null) && $q['category'] !== '' ? $q['category'] : null,
        'priority' => in_array($priority, PRIORITIES, true) ? $priority : null,
        'source' => $one(SOURCES, $q['source'] ?? null),
        'kind' => $one(KINDS, $q['kind'] ?? null),
        'status' => $one(STATUSES, $q['status'] ?? null),
        'tag' => is_string($q['tag'] ?? null) && $q['tag'] !== '' ? $q['tag'] : null,
        'age' => $one(['week', 'month', 'older3m'], $q['age'] ?? null),
        'sort' => ($q['sort'] ?? '') === 'date' ? 'date' : 'priority',
        'trash' => in_array($q['trash'] ?? '', ['1', 'true'], true),
        'limit' => $int($q['limit'] ?? null),
        'offset' => $int($q['offset'] ?? null),
    ];
}

$route = "$method $path";
$open = ['POST /api/login', 'POST /api/logout', 'GET /api/me', 'POST /api/capture', 'GET /api/health'];

try {
    // ---------- Telegram webhook ----------
    if ($method === 'POST' && preg_match('~^/telegram/([a-f0-9]{40})$~', $path, $m)) {
        $token = trim((string) ($config['TELEGRAM_BOT_TOKEN'] ?? ''));
        $secret = $token !== '' ? tg_webhook_secret($token) : '';
        if ($secret === '' || !hash_equals($secret, $m[1]) || !hash_equals($secret, header_value('x-telegram-bot-api-secret-token'))) {
            json_out(['ok' => false], 403);
        }
        $update = json_decode($rawBody, true);
        $after = is_array($update) ? tg_handle_update($db, $store, $config, $update) : null;
        if ($after) app_after($after);
        json_out(['ok' => true]);
    }

    // ---------- bookmarklet ----------
    if ($route === 'GET /add') {
        if (!$auth->verifyCaptureToken($_GET['token'] ?? null)) {
            html_out(result_page('Не сохранено', 'Неверный токен — перетащи букмарклет заново со страницы «Каналы»'), 401);
        }
        try {
            [$item, $dup] = capture_item($store, ['url' => $_GET['url'] ?? '', 'title' => $_GET['title'] ?? '', 'via' => 'bookmarklet']);
            html_out(result_page($dup ? 'Уже было в избранном' : 'Сохранено', $item['title'], false, true));
        } catch (CaptureError $e) {
            html_out(result_page('Не сохранено', $e->getMessage()), 400);
        }
    }

    if ($route === 'GET /' || $route === 'GET /index.php') {
        html_out(result_page('GreatLinks API', 'Это сервер GreatLinks. Сам сайт открывается по другому адресу.', true));
    }

    if (!str_starts_with($path, '/api/')) json_out(['error' => 'Нет такого адреса'], 404);
    if (!in_array($route, $open, true) && !signed_in()) json_out(['error' => 'Нужно войти'], 401);

    // ---------- session ----------
    if ($route === 'POST /api/login') {
        $body = preg_match('/form/i', header_value('content-type')) ? $_POST : read_json();
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'local';
        $result = $auth->login($password, $ip);
        if ($result['ok']) json_out(['ok' => true, 'token' => $result['token']]);
        if ($result['reason'] === 'unconfigured') json_out(['error' => 'Вход закрыт: на сервере не задан пароль (APP_PASSWORD)'], 503);
        if ($result['reason'] === 'locked') json_out(['error' => 'Слишком много неверных попыток. Подожди 15 минут'], 429);
        json_out(['error' => 'Неверный пароль'], 401);
    }
    if ($route === 'POST /api/logout') json_out(['ok' => true]);
    if ($route === 'GET /api/health') {
        json_out(['ok' => true, 'php' => PHP_VERSION, 'sqlite' => $db->query('select sqlite_version()')->fetchColumn(),
            'passwordConfigured' => $auth->passwordConfigured(), 'telegram' => trim((string) ($config['TELEGRAM_BOT_TOKEN'] ?? '')) !== '',
            'jev' => trim((string) ($config['JEV_API_KEY'] ?? '')) !== '']);
    }
    if ($route === 'GET /api/me') json_out(['authenticated' => signed_in(), 'passwordConfigured' => $auth->passwordConfigured()]);

    // ---------- items ----------
    if ($route === 'GET /api/items') json_out($store->list(list_query()));
    if ($route === 'POST /api/items') {
        $body = read_json();
        try {
            [$item, $dup] = capture_item($store, [
                'url' => is_string($body['url'] ?? null) ? $body['url'] : null,
                'text' => is_string($body['text'] ?? null) ? $body['text'] : null,
                'title' => is_string($body['title'] ?? null) ? $body['title'] : null,
                'via' => ($body['via'] ?? '') === 'share' ? 'share' : 'web',
            ]);
        } catch (CaptureError $e) {
            json_out(['error' => $e->getMessage()], 400);
        }
        json_out(['item' => $item, 'duplicate' => $dup], 201);
    }
    if ($route === 'POST /api/items/bulk') {
        $body = read_json();
        $action = $body['action'] ?? null;
        if (!in_array($action, ['delete', 'restore', 'done', 'new'], true)) throw new StoreError('Неизвестное действие');
        $ids = $body['ids'] ?? null;
        if (!is_array($ids) || count($ids) > 5000 || array_filter($ids, fn($id) => !is_int($id))) throw new StoreError('Нужен список id');
        $count = 0;
        if ($action === 'delete') $count = $store->softDelete($ids);
        elseif ($action === 'restore') $count = $store->restore($ids);
        else foreach ($ids as $id) { if (live_item($id)) { $store->update($id, ['status' => $action]); $count++; } }
        json_out(['count' => $count]);
    }
    if (preg_match('~^/api/items/([^/]+)$~', $path, $m)) {
        $id = item_id($m[1]);
        if ($method === 'GET') {
            $item = $store->get($id);
            if (!$item) throw new StoreError('Запись не найдена', 404);
            json_out($item);
        }
        if ($method === 'PATCH') {
            if (!live_item($id)) throw new StoreError('Запись не найдена', 404);
            json_out($store->update($id, parse_patch(read_json())));
        }
    }
    if ($method === 'POST' && preg_match('~^/api/items/([^/]+)/reprocess$~', $path, $m)) {
        $id = item_id($m[1]);
        $store->applyEnrichment($id, ['enrichState' => 'pending']);
        app_defer($id);
        json_out(['item' => $store->get($id)], 202);
    }
    if ($route === 'DELETE /api/trash') json_out(['count' => $store->purgeTrash()]);
    if ($route === 'GET /api/cleanup') json_out($store->cleanupCandidates());
    if ($route === 'GET /api/facets') json_out($store->facets());

    // ---------- categories ----------
    if ($route === 'GET /api/categories') json_out($store->categories());
    if ($route === 'POST /api/categories') {
        $body = read_json();
        $store->addCategory(is_string($body['name'] ?? null) ? $body['name'] : '');
        json_out($store->categories(), 201);
    }
    if (preg_match('~^/api/categories/(.+)$~', $path, $m)) {
        if ($method === 'PATCH') {
            $body = read_json();
            $store->renameCategory($m[1], is_string($body['name'] ?? null) ? $body['name'] : '');
            json_out($store->categories());
        }
        if ($method === 'DELETE') {
            $store->deleteCategory($m[1]);
            json_out($store->categories());
        }
    }

    // ---------- channels ----------
    if ($route === 'GET /api/channels') {
        $token = $auth->captureToken();
        $add = "$apiBase/add?token=" . rawurlencode($token);
        $bookmarklet = "javascript:(function(){window.open('$add&url='+encodeURIComponent(location.href)+'&title='+encodeURIComponent(document.title),'greatlinks','width=420,height=260')})();";
        json_out([
            'captureToken' => $token, 'publicUrl' => $apiBase, 'captureUrl' => "$apiBase/api/capture",
            'bookmarklet' => $bookmarklet, 'telegram' => tg_info($db, $config, $apiBase),
        ]);
    }
    if ($route === 'POST /api/channels/rotate-token') json_out(['captureToken' => $auth->rotateCaptureToken()]);

    // ---------- capture by token ----------
    if ($route === 'POST /api/capture') {
        $token = preg_match('/^Bearer\s+(.+)$/i', header_value('authorization'), $m) ? trim($m[1]) : ($_GET['token'] ?? null);
        if (!$auth->verifyCaptureToken($token)) json_out(['ok' => false, 'error' => 'Неверный токен захвата — возьми новый на странице «Каналы»'], 401);
        $f = read_capture_fields();
        $via = ($f['via'] ?? '') === 'shortcut' ? 'shortcut' : 'api';
        $origin = strtolower(trim($f['source'] ?? ''));
        if ($origin !== '' && !in_array($origin, SOURCES, true)) {
            json_out(['ok' => false, 'error' => "Неизвестная площадка «{$origin}»: нужна одна из " . implode(', ', SOURCES)], 400);
        }
        try {
            [$item, $dup] = capture_item($store, [
                'url' => $f['url'] ?? null, 'text' => $f['text'] ?? null, 'title' => $f['title'] ?? null, 'via' => $via,
                'origin' => $origin !== '' ? $origin : null, 'savedAt' => $f['saved_at'] ?? null,
            ]);
        } catch (CaptureError $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()], 400);
        }
        json_out(['ok' => true, 'duplicate' => $dup, 'title' => $item['title']]);
    }

    json_out(['error' => 'Нет такого адреса'], 404);
} catch (StoreError $e) {
    json_out(['error' => $e->getMessage()], $e->status);
} catch (CaptureError $e) {
    json_out(['error' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('GreatLinks: ' . $method . ' ' . $path . ' ' . $e->getMessage() . ' @' . $e->getFile() . ':' . $e->getLine());
    json_out(['error' => 'Внутренняя ошибка сервера'], 500);
}
