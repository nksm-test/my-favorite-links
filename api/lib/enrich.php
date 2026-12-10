<?php
// Loads a saved page and reads its title, description, picture and text. Port of src/enrich.ts.
declare(strict_types=1);
defined('GL') || exit;

const FETCH_TIMEOUT = 8;
const MAX_BODY_BYTES = 2 * 1024 * 1024;
const MAX_TEXT_CHARS = 4000;
const MAX_REDIRECTS = 5;
const BROWSER_UA = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

class EnrichError extends Exception {}

function clean_space(?string $value): ?string
{
    if ($value === null) return null;
    $collapsed = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    return $collapsed === '' ? null : $collapsed;
}

/** Resolves $value against $base; only http(s) results. */
function absolute_url(?string $value, string $base): ?string
{
    if (!$value) return null;
    $value = trim($value);
    if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $value)) {
        $u = parse_http($value);
        return $u ? $u['href'] : null;
    }
    $b = parse_http($base);
    if (!$b) return null;
    $origin = $b['scheme'] . '://' . $b['host'] . ($b['port'] !== '' ? ':' . $b['port'] : '');
    if (str_starts_with($value, '//')) $abs = $b['scheme'] . ':' . $value;
    elseif (str_starts_with($value, '/')) $abs = $origin . $value;
    elseif (str_starts_with($value, '?')) $abs = $origin . $b['path'] . $value;
    elseif (str_starts_with($value, '#')) $abs = $origin . $b['path'] . $b['query'] . $value;
    else {
        $dir = preg_replace('~[^/]*$~', '', $b['path']);
        $abs = $origin . $dir . $value;
    }
    // Resolve dot segments in the path.
    if (preg_match('~^(https?://[^/?#]*)([^?#]*)(.*)$~i', $abs, $m)) {
        $out = [];
        foreach (explode('/', $m[2]) as $i => $seg) {
            if ($seg === '..') { if (count($out) > 1) array_pop($out); }
            elseif ($seg !== '.') $out[] = $seg;
        }
        $abs = $m[1] . implode('/', $out) . $m[3];
    }
    $u = parse_http($abs);
    return $u ? $u['href'] : null;
}

function is_internal_address(string $ip): bool
{
    $bin = @inet_pton($ip);
    if ($bin === false) return true;
    if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
        $bin = substr($bin, 12); // IPv4-mapped IPv6
    }
    $nets = strlen($bin) === 4
        ? [['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16], ['172.16.0.0', 12],
           ['192.0.0.0', 24], ['192.168.0.0', 16], ['198.18.0.0', 15], ['224.0.0.0', 3]]
        : [['::', 96], ['64:ff9b::', 96], ['fc00::', 7], ['fe80::', 10], ['fec0::', 10], ['ff00::', 8]];
    foreach ($nets as [$net, $prefix]) {
        $n = inet_pton($net);
        $bytes = intdiv($prefix, 8);
        $bits = $prefix % 8;
        if (substr($bin, 0, $bytes) !== substr($n, 0, $bytes)) continue;
        if ($bits === 0) return true;
        $mask = (0xFF << (8 - $bits)) & 0xFF;
        if ((ord($bin[$bytes]) & $mask) === (ord($n[$bytes]) & $mask)) return true;
    }
    return false;
}

/** Every address of the host must be public; returns one to connect to. */
function public_address(string $host): string
{
    $host = strtolower(trim($host, '[]'));
    if ($host === 'localhost' || str_ends_with($host, '.localhost')) throw new EnrichError('Адрес ведёт во внутреннюю сеть — страницу не загружаю');
    if (filter_var($host, FILTER_VALIDATE_IP)) $addresses = [$host];
    else {
        $addresses = [];
        $v4 = @gethostbynamel($host);
        if ($v4) $addresses = $v4;
        $v6 = @dns_get_record($host, DNS_AAAA);
        if (is_array($v6)) foreach ($v6 as $r) if (!empty($r['ipv6'])) $addresses[] = $r['ipv6'];
        if (!$addresses) throw new EnrichError("Не удалось найти сайт $host");
    }
    foreach ($addresses as $a) {
        if (is_internal_address($a)) throw new EnrichError('Адрес ведёт во внутреннюю сеть — страницу не загружаю');
    }
    // Prefer IPv4: shared hosting often has no IPv6 route.
    foreach ($addresses as $a) if (strpos($a, ':') === false) return $a;
    return $addresses[0];
}

function fetch_page_meta(string $url): array
{
    $deadline = microtime(true) + FETCH_TIMEOUT;
    $current = parse_http($url);
    if (!$current) throw new EnrichError('Это не адрес страницы');
    for ($hop = 0; ; $hop++) {
        $ip = public_address($current['host']);
        $port = $current['port'] !== '' ? (int) $current['port'] : ($current['scheme'] === 'https' ? 443 : 80);
        $body = '';
        $headers = [];
        $ch = curl_init($current['href']);
        $left = max(1, (int) ceil($deadline - microtime(true)));
        curl_setopt_array($ch, [
            CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $current['host'], $port, strpos($ip, ':') !== false ? "[$ip]" : $ip)],
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => $left, CURLOPT_CONNECTTIMEOUT => min(5, $left),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => ['accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.8', 'accept-language: ru,en;q=0.8'],
            CURLOPT_USERAGENT => BROWSER_UA,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$headers) {
                $p = strpos($line, ':');
                if ($p !== false) $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$body) {
                $body .= $chunk;
                return strlen($body) >= MAX_BODY_BYTES ? 0 : strlen($chunk); // 0 stops the transfer
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);
        if ($ok === false && $errno !== CURLE_WRITE_ERROR) throw new EnrichError("Не удалось открыть страницу: $error");
        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            $location = $headers['location'] ?? '';
            if ($location === '') throw new EnrichError("Страница ответила $status без адреса переадресации");
            if ($hop >= MAX_REDIRECTS) throw new EnrichError('Слишком много переадресаций');
            $next = absolute_url($location, $current['href']);
            $current = $next ? parse_http($next) : null;
            if (!$current) throw new EnrichError('Неверный адрес переадресации');
            continue;
        }
        if ($status < 200 || $status >= 300) throw new EnrichError("Страница ответила $status");
        $type = $headers['content-type'] ?? '';
        if ($type !== '' && !preg_match('/html|xml/i', $type)) {
            return ['title' => null, 'description' => null, 'image' => null, 'siteName' => null, 'text' => '', 'kindHint' => null];
        }
        $body = substr($body, 0, MAX_BODY_BYTES);
        return parse_page_meta(to_utf8($body, $type), $current['href']);
    }
}

function to_utf8(string $bytes, string $contentType): string
{
    $charset = null;
    if (preg_match('/charset=["\']?([\w-]+)/i', $contentType, $m)) $charset = $m[1];
    elseif (preg_match('/<meta[^>]+charset=["\']?([\w-]+)/i', substr($bytes, 0, 4096), $m)) $charset = $m[1];
    $charset = strtolower($charset ?? 'utf-8');
    if ($charset === 'utf-8' || $charset === 'utf8') return mb_scrub($bytes, 'UTF-8');
    $converted = @mb_convert_encoding($bytes, 'UTF-8', $charset);
    return is_string($converted) ? $converted : mb_scrub($bytes, 'UTF-8');
}

function parse_page_meta(string $html, string $url): array
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_COMPACT);
    libxml_clear_errors();
    $meta = [];
    foreach ($doc->getElementsByTagName('meta') as $el) {
        $key = strtolower($el->getAttribute('property') ?: ($el->getAttribute('name') ?: $el->getAttribute('itemprop')));
        $value = clean_space($el->getAttribute('content'));
        if ($key !== '' && $value !== null && !isset($meta[$key])) $meta[$key] = $value;
    }
    $first = function (string ...$names) use ($meta) {
        foreach ($names as $n) if (isset($meta[$n])) return $meta[$n];
        return null;
    };
    $titleEl = $doc->getElementsByTagName('title')->item(0);
    $title = $first('og:title', 'twitter:title') ?? clean_space($titleEl ? $titleEl->textContent : null);
    $description = $first('og:description', 'twitter:description', 'description');
    $image = absolute_url($first('og:image:secure_url', 'og:image', 'og:image:url', 'twitter:image', 'twitter:image:src'), $url);
    $siteName = $first('og:site_name', 'application-name');
    $ogType = $first('og:type');
    $kindHint = $ogType && str_starts_with(strtolower($ogType), 'video') ? 'video' : null;

    foreach (['script', 'style', 'noscript', 'template', 'svg', 'iframe', 'nav', 'header', 'footer', 'aside', 'form', 'button'] as $tag) {
        $nodes = iterator_to_array($doc->getElementsByTagName($tag));
        foreach ($nodes as $node) $node->parentNode?->removeChild($node);
    }
    $body = $doc->getElementsByTagName('article')->item(0) ?? $doc->getElementsByTagName('main')->item(0)
        ?? $doc->getElementsByTagName('body')->item(0) ?? $doc->documentElement;
    $parts = [];
    if ($body) {
        $xpath = new DOMXPath($doc);
        foreach ($xpath->query('.//text()', $body) as $t) $parts[] = $t->nodeValue;
    }
    $text = mb_substr(clean_space(implode(' ', $parts)) ?? '', 0, MAX_TEXT_CHARS);
    return ['title' => $title, 'description' => $description, 'image' => $image, 'siteName' => $siteName, 'text' => $text, 'kindHint' => $kindHint];
}
