<?php
// Захват: one path for every channel, with the duplicate check; разбор runs after the answer. Port of src/capture.ts.
declare(strict_types=1);
defined('GL') || exit;

const NOTHING_TO_SAVE = 'Нечего сохранять: нужна ссылка или текст';
const NOT_A_LINK = 'Это не похоже на ссылку';
const MAX_TITLE = 120;
const MAX_DESCRIPTION = 300;
const FIXED_KIND = ['youtube' => 'video', 'tiktok' => 'video', 'instagram' => 'post'];

class CaptureError extends Exception {}

function truncate_text(string $value, int $max): string
{
    return mb_strlen($value) > $max ? rtrim(mb_substr($value, 0, $max - 1)) . '…' : $value;
}

function tidy_text(string $text): string
{
    $lines = array_map(fn($l) => trim(preg_replace('/[ \t]+/', ' ', $l)), explode("\n", $text));
    return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
}

function title_from_text(string $text): string
{
    $first = trim($text);
    foreach (explode("\n", $text) as $line) {
        if (trim($line) !== '') { $first = trim($line); break; }
    }
    return truncate_text(preg_replace('/\s+/u', ' ', $first), MAX_TITLE);
}

function base_kind(string $source, string $url): string
{
    if (isset(FIXED_KIND[$source])) return FIXED_KIND[$source];
    $u = parse_http($url);
    $path = $u ? $u['path'] : '';
    if ($source === 'vk') return preg_match('~^/(video|clip)~', $path) ? 'video' : 'post';
    if ($source === 'x' || $source === 'reddit') return 'post';
    if ($source === 'telegram' && preg_match('~^/(s/)?\w+/\d+~', $path)) return 'post';
    return 'link';
}

function parse_saved_at(?string $value): ?string
{
    $raw = trim((string) $value);
    if ($raw === '') return null;
    if (preg_match('/^\d{9,11}$/', $raw)) $seconds = (float) $raw;
    else {
        $ts = strtotime($raw);
        if ($ts === false) throw new CaptureError('Дата сохранения не распознана: нужна дата ISO 8601 или Unix-время в секундах');
        $seconds = (float) $ts;
    }
    if ($seconds <= 0) throw new CaptureError('Дата сохранения не распознана: нужна дата ISO 8601 или Unix-время в секундах');
    if ($seconds > time() + 86400) throw new CaptureError('Дата сохранения в будущем');
    return gl_iso($seconds);
}

/** $input: url, text, title, via, sourceHint, telegramLink, origin */
function capture_prepare(array $input): array
{
    $rawUrl = trim((string) ($input['url'] ?? ''));
    $rawText = trim(preg_replace("/\r\n?/", "\n", (string) ($input['text'] ?? '')));
    $givenTitle = trim((string) ($input['title'] ?? ''));
    if ($rawUrl === '' && $rawText === '') throw new CaptureError(NOTHING_TO_SAVE);

    $url = null;
    $rest = $rawText;
    if ($rawUrl !== '') {
        $url = clean_url($rawUrl) ?? (extract_urls($rawUrl)[0] ?? null);
        if (!$url) throw new CaptureError(NOT_A_LINK);
    } else {
        $first = extract_urls($rawText)[0] ?? null;
        if ($first) {
            $url = $first;
            $pos = strpos($rawText, $first);
            $rest = substr_replace($rawText, ' ', $pos, strlen($first));
        } elseif (preg_match('~^[a-z][a-z0-9+.-]*://\S+$~i', $rawText) && !preg_match('~^https?://~i', $rawText)) {
            throw new CaptureError(NOT_A_LINK);
        }
    }
    $tags = extract_hashtags($rawText . ' ' . $givenTitle);
    $via = $input['via'];

    if ($url) {
        $url = clean_url($url) ?? $url;
        $note = tidy_text($rest);
        if ($note === $givenTitle || $note === $url) $note = '';
        $source = $input['sourceHint'] ?? detect_source($url, $via);
        return [
            'url' => $url, 'normalizedUrl' => normalize_url($url), 'fingerprint' => null,
            'title' => truncate_text($givenTitle !== '' ? $givenTitle : $url, 300), 'text' => '', 'note' => $note, 'tags' => $tags,
            'kind' => base_kind($source, $url), 'source' => $source,
        ];
    }
    $link = !empty($input['telegramLink']) ? clean_url($input['telegramLink']) : null;
    $source = $input['sourceHint'] ?? (!$link && !empty($input['origin']) ? $input['origin'] : detect_source($link, $via));
    return [
        'url' => $link, 'normalizedUrl' => $link ? normalize_url($link) : null, 'fingerprint' => text_fingerprint($rawText),
        'title' => $givenTitle !== '' ? truncate_text($givenTitle, MAX_TITLE) : title_from_text($rawText), 'text' => $rawText,
        'note' => '', 'tags' => $tags, 'kind' => 'news', 'source' => $source,
    ];
}

/** Saves the record; returns [item, duplicate]. The разбор is left to process_item() after the answer. */
function capture_item(ItemStore $store, array $input): array
{
    $p = capture_prepare($input);
    $savedAt = parse_saved_at($input['savedAt'] ?? null);
    $found = $store->findDuplicate($p['normalizedUrl'], $p['fingerprint']) ?? $store->findInTrash($p['normalizedUrl'], $p['fingerprint']);
    if ($found) {
        if ($found['deletedAt']) $store->restore([$found['id']]);
        $item = $store->bump($found['id'], $p['note'], $p['tags']);
        if ($item['enrichState'] !== 'ok') app_defer($item['id']);
        return [$item, true];
    }
    $item = $store->insert([
        'url' => $p['url'], 'normalizedUrl' => $p['normalizedUrl'], 'textFingerprint' => $p['fingerprint'],
        'title' => $p['title'], 'description' => '', 'image' => null, 'siteName' => null, 'text' => $p['text'], 'note' => $p['note'],
        'tags' => $p['tags'], 'source' => $p['source'], 'via' => $input['via'], 'kind' => $p['kind'], 'category' => OTHER_CATEGORY,
        'priority' => 2, 'priorityBy' => 'rules', 'categoryBy' => 'rules', 'status' => 'new', 'enrichState' => 'pending',
    ], $savedAt);
    app_defer($item['id']);
    return [$item, false];
}

/** Разбор: page metadata, then раздел and приоритет. */
function process_item(ItemStore $store, int $id, array $config): ?array
{
    $item = $store->get($id);
    if (!$item) return null;
    $enrichment = ['enrichState' => 'ok'];
    if ($item['url'] && $item['textFingerprint'] === null) {
        $host = host_of($item['url']);
        $userTitle = $item['title'] && $item['title'] !== $item['url'] ? $item['title'] : null;
        $kind = base_kind($item['source'], $item['url']);
        try {
            $meta = fetch_page_meta($item['url']);
        } catch (Throwable $e) {
            $meta = null;
        }
        $state = $meta ? 'ok' : 'failed';
        $title = $meta['title'] ?? null;
        if ($item['source'] === 'instagram') {
            if (!$title || preg_match('/^\s*((login|log in|вход)\s*[•·|—-]\s*)?instagram\s*$/iu', $title)) $title = null;
            $title = $title ?? $userTitle ?? instagram_title($item['url']);
            $state = 'ok';
        }
        $enrichment = [
            'title' => truncate_text($title ?? $userTitle ?? $item['url'], 300),
            'description' => truncate_text($meta['description'] ?? '', MAX_DESCRIPTION),
            'image' => $meta['image'] ?? null,
            'siteName' => $meta['siteName'] ?? ($item['source'] === 'instagram' ? 'Instagram' : $host),
            'text' => $meta['text'] ?? '',
            'kind' => FIXED_KIND[$item['source']] ?? ($meta['kindHint'] ?? $kind),
            'enrichState' => $state,
        ];
    }
    $classification = classify_item([
        'title' => $enrichment['title'] ?? $item['title'],
        'description' => $enrichment['description'] ?? $item['description'],
        'text' => $enrichment['text'] ?? $item['text'],
        'url' => $item['url'], 'source' => $item['source'], 'note' => $item['note'],
    ], $store->categories(), $config);
    $store->applyEnrichment($id, $enrichment);
    return $store->applyClassification($id, $classification);
}
