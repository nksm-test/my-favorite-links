<?php
// Link helpers: parsing, normalizing for duplicate checks, площадка detection. Port of src/url.ts.
declare(strict_types=1);
defined('GL') || exit;

const TRACKING_PARAMS = [
    'fbclid', 'gclid', 'yclid', 'dclid', 'msclkid', 'igsh', 'igshid', 'si', 'ref', 'ref_src', 'ref_url',
    'mc_cid', 'mc_eid', '_hsenc', '_hsmi', 'utm',
];

const SOURCE_HOSTS = [
    'telegram' => ['t.me', 'telegram.me', 'telegram.org', 'telegram.dog'],
    'instagram' => ['instagram.com', 'instagr.am'],
    'youtube' => ['youtube.com', 'youtu.be', 'youtube-nocookie.com'],
    'x' => ['x.com', 'twitter.com', 't.co'],
    'vk' => ['vk.com', 'vk.ru', 'vkvideo.ru', 'vk.cc'],
    'tiktok' => ['tiktok.com'],
    'reddit' => ['reddit.com', 'redd.it'],
    'habr' => ['habr.com', 'habr.ru'],
];

/** Percent-encodes characters a WHATWG URL would encode (non-ASCII, spaces, quotes) in path/query/fragment. */
function url_encode_part(string $s): string
{
    return preg_replace_callback('/[^\x21-\x7E]|["<>`]/u', fn($m) => rawurlencode($m[0]), $s);
}

/** Parses an http(s) address the way the browser would; null if it is not one. */
function parse_http(string $raw): ?array
{
    $value = trim($raw);
    if ($value === '') return null;
    $candidate = $value;
    if (!preg_match('/^[a-z][a-z0-9+.-]*:/i', $value)) {
        if (!preg_match('/^(www\.)?[\p{L}\p{N}-]+(\.[\p{L}\p{N}-]+)+(:\d+)?([\/?#]\S*)?$/u', $value)) return null;
        $candidate = 'https://' . $value;
    }
    if (!preg_match('~^(https?)://([^/?#]*)([^?#]*)(\?[^#]*)?(#.*)?$~is', $candidate, $m)) return null;
    $scheme = strtolower($m[1]);
    $authority = $m[2];
    if (strpos($authority, '@') !== false) $authority = substr($authority, strrpos($authority, '@') + 1);
    $port = '';
    if (preg_match('/^(\[[^\]]*\]|[^:\[\]]*):(\d*)$/', $authority, $pm)) {
        $authority = $pm[1];
        $port = $pm[2];
    }
    $host = strtolower($authority);
    if ($host === '' || preg_match('/[\s\/\\\\]/', $host)) return null;
    if (preg_match('/[^\x00-\x7F]/', $host)) {
        if (function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false) return null;
            $host = $ascii;
        }
    }
    if (strpos($host, '.') === false && $host !== 'localhost') return null;
    if (($scheme === 'https' && $port === '443') || ($scheme === 'http' && $port === '80')) $port = '';
    $path = url_encode_part($m[3] ?? '');
    if ($path === '') $path = '/';
    $query = isset($m[4]) ? url_encode_part($m[4]) : '';
    $fragment = isset($m[5]) ? url_encode_part($m[5]) : '';
    $href = $scheme . '://' . $host . ($port !== '' ? ':' . $port : '') . $path . $query . $fragment;
    return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'path' => $path, 'query' => $query, 'href' => $href];
}

function bare_host(string $hostname): string
{
    return preg_replace('/^(www\.|m\.)/', '', strtolower($hostname));
}

function normalize_url(string $raw): ?string
{
    $u = parse_http($raw);
    if (!$u) return null;
    $host = bare_host($u['host']);
    $kept = [];
    if ($u['query'] !== '') {
        foreach (explode('&', substr($u['query'], 1)) as $pair) {
            if ($pair === '') continue;
            $eq = strpos($pair, '=');
            $key = urldecode(str_replace('+', ' ', $eq === false ? $pair : substr($pair, 0, $eq)));
            $value = $eq === false ? '' : urldecode(str_replace('+', ' ', substr($pair, $eq + 1)));
            $k = strtolower($key);
            if (strncmp($k, 'utm_', 4) === 0 || in_array($k, TRACKING_PARAMS, true)) continue;
            // URLSearchParams.toString(): application/x-www-form-urlencoded
            $kept[] = form_encode($key) . '=' . form_encode($value);
        }
    }
    $path = rtrim($u['path'], '/');
    $query = implode('&', $kept);
    return $u['scheme'] . '://' . $host . ($u['port'] !== '' ? ':' . $u['port'] : '') . $path . ($query !== '' ? '?' . $query : '');
}

function form_encode(string $s): string
{
    // Same safe set as URLSearchParams: * - . _ and alphanumerics; space becomes +.
    return str_replace(['%2A', '%20', '~'], ['*', '+', '%7E'], rawurlencode($s));
}

function trim_candidate(string $candidate): string
{
    $value = $candidate;
    for (;;) {
        $stripped = preg_replace('/[.,;:!?…\'"»”’\]}>]+$/u', '', $value);
        if (substr($stripped, -1) === ')') {
            if (substr_count($stripped, ')') > substr_count($stripped, '(')) {
                $value = substr($stripped, 0, -1);
                continue;
            }
        }
        if ($stripped === $value) return $value;
        $value = $stripped;
    }
}

function clean_url(string $raw): ?string
{
    $u = parse_http(trim_candidate(trim($raw)));
    return $u ? $u['href'] : null;
}

function extract_urls(string $text): array
{
    $found = [];
    $seen = [];
    preg_match_all('~(?:https?://|(?<![\p{L}\p{N}@./-])www\.)[^\s<>"«»]+~iu', $text, $m);
    foreach ($m[0] as $match) {
        $candidate = trim_candidate($match);
        $normalized = normalize_url($candidate);
        if (!$normalized || isset($seen[$normalized])) continue;
        $seen[$normalized] = true;
        $found[] = $candidate;
    }
    return $found;
}

function extract_hashtags(string $text): array
{
    $tags = [];
    preg_match_all('~(?<![\p{L}\p{N}_&/#])#([\p{L}\p{N}_]+)~u', $text, $m);
    foreach ($m[1] as $raw) {
        $tag = mb_strtolower($raw, 'UTF-8');
        if (!in_array($tag, $tags, true)) $tags[] = $tag;
    }
    return $tags;
}

function host_of(?string $url): ?string
{
    if (!$url) return null;
    $u = parse_http($url);
    return $u ? bare_host($u['host']) : null;
}

function host_matches(?string $host, array $hosts): bool
{
    if (!$host) return false;
    foreach ($hosts as $h) {
        if ($host === $h || str_ends_with($host, '.' . $h)) return true;
    }
    return false;
}

function detect_source(?string $url, string $via): string
{
    $host = host_of($url);
    if ($host) {
        foreach (SOURCE_HOSTS as $source => $hosts) {
            if (host_matches($host, $hosts)) return $source;
        }
        return 'web';
    }
    return $via === 'telegram' ? 'telegram' : 'web';
}

function text_fingerprint(string $text): string
{
    if (class_exists('Normalizer')) $text = Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
    $folded = preg_replace('/[\s\x{200B}-\x{200D}\x{FEFF}]+/u', '', mb_strtolower($text, 'UTF-8'));
    return hash('sha256', $folded);
}

function instagram_title(string $url): string
{
    $u = parse_http($url);
    $parts = $u ? array_values(array_filter(explode('/', $u['path']), 'strlen')) : [];
    $first = $parts[0] ?? null;
    $second = $parts[1] ?? null;
    $types = ['reel' => 'рилс', 'reels' => 'рилс', 'p' => 'пост', 'tv' => 'видео'];
    if (!$first) return 'Instagram';
    if ($first === 'stories' && $second) return "Instagram: история @$second";
    if ($second && isset($types[$second])) return "Instagram: {$types[$second]} @$first";
    if (isset($types[$first])) return "Instagram: {$types[$first]}";
    if (preg_match('/^[\w.]+$/', $first)) return "Instagram: @$first";
    return 'Instagram';
}
