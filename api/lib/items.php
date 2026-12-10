<?php
// Item store: the records, sections and their queries. Port of src/items.ts.
declare(strict_types=1);
defined('GL') || exit;

const PRIORITIES = [1, 2, 3];
const KINDS = ['link', 'news', 'video', 'post'];
const STATUSES = ['new', 'done'];
const SOURCES = ['telegram', 'instagram', 'youtube', 'x', 'vk', 'tiktok', 'reddit', 'habr', 'web'];
const PAGE_SIZE = 50;
const MAX_PAGE_SIZE = 200;

/** A refusal with a message for the owner and the HTTP status that fits it. */
class StoreError extends Exception
{
    public int $status;
    public function __construct(string $message, int $status = 400)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}

function to_item(array $r): array
{
    return [
        'id' => (int) $r['id'], 'url' => $r['url'], 'normalizedUrl' => $r['normalized_url'], 'textFingerprint' => $r['text_fingerprint'],
        'title' => $r['title'], 'description' => $r['description'], 'image' => $r['image'], 'siteName' => $r['site_name'],
        'text' => $r['text'], 'note' => $r['note'], 'tags' => json_decode($r['tags'], true) ?: [],
        'source' => $r['source'], 'via' => $r['via'], 'kind' => $r['kind'], 'category' => $r['category'], 'priority' => (int) $r['priority'],
        'priorityBy' => $r['priority_by'], 'categoryBy' => $r['category_by'], 'status' => $r['status'], 'enrichState' => $r['enrich_state'],
        'createdAt' => $r['created_at'], 'updatedAt' => $r['updated_at'], 'bumpedAt' => $r['bumped_at'],
        'doneAt' => $r['done_at'], 'deletedAt' => $r['deleted_at'],
    ];
}

function normalize_tags(array $tags): array
{
    $out = [];
    foreach ($tags as $raw) {
        $tag = mb_strtolower(preg_replace('/^#+/', '', trim((string) $raw)), 'UTF-8');
        if ($tag !== '' && !in_array($tag, $out, true)) $out[] = $tag;
    }
    return $out;
}

class ItemStore
{
    public function __construct(private PDO $db) {}

    public function get(int $id): ?array
    {
        $row = db_one($this->db, 'SELECT * FROM items WHERE id = ?', [$id]);
        return $row ? to_item($row) : null;
    }

    public function mustGet(int $id): array
    {
        $item = $this->get($id);
        if (!$item) throw new StoreError('Запись не найдена', 404);
        return $item;
    }

    public function categories(): array
    {
        return array_column(db_all($this->db, 'SELECT name FROM categories ORDER BY position, id'), 'name');
    }

    private function categoryExists(string $name): bool
    {
        return db_one($this->db, 'SELECT 1 AS x FROM categories WHERE name = ?', [$name]) !== null;
    }

    private function setFields(int $id, array $fields): void
    {
        if (!$fields) return;
        $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($fields)));
        db_run($this->db, "UPDATE items SET $sets WHERE id = ?", [...array_values($fields), $id]);
    }

    private function findMatch(?string $normalizedUrl, ?string $fingerprint, bool $trash): ?array
    {
        $deleted = $trash ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL';
        if ($normalizedUrl) {
            $row = db_one($this->db, "SELECT * FROM items WHERE normalized_url = ? AND $deleted ORDER BY id DESC LIMIT 1", [$normalizedUrl]);
            if ($row) return to_item($row);
        }
        if ($fingerprint) {
            $row = db_one($this->db, "SELECT * FROM items WHERE text_fingerprint = ? AND $deleted ORDER BY id DESC LIMIT 1", [$fingerprint]);
            if ($row) return to_item($row);
        }
        return null;
    }

    public function findDuplicate(?string $u, ?string $f): ?array { return $this->findMatch($u, $f, false); }
    public function findInTrash(?string $u, ?string $f): ?array { return $this->findMatch($u, $f, true); }

    private static function cleanIds(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, 'is_int')));
    }

    public function insert(array $d, ?string $savedAt = null): array
    {
        $now = gl_now();
        $saved = $savedAt ?? $now;
        $category = $this->categoryExists($d['category']) ? $d['category'] : OTHER_CATEGORY;
        db_run($this->db, 'INSERT INTO items (url, normalized_url, text_fingerprint, title, description, image, site_name, text, note, tags,
            source, via, kind, category, priority, priority_by, category_by, status, enrich_state,
            created_at, updated_at, bumped_at, done_at, deleted_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)', [
            $d['url'], $d['normalizedUrl'], $d['textFingerprint'], $d['title'], $d['description'], $d['image'], $d['siteName'],
            $d['text'], $d['note'], gl_json(normalize_tags($d['tags'])), $d['source'], $d['via'], $d['kind'], $category,
            $d['priority'], $d['priorityBy'], $d['categoryBy'], $d['status'], $d['enrichState'],
            $saved, $now, $saved, $d['status'] === 'done' ? $now : null,
        ]);
        return $this->mustGet((int) $this->db->lastInsertId());
    }

    public function bump(int $id, string $extraNote, array $extraTags): array
    {
        $item = $this->mustGet($id);
        $addition = trim($extraNote);
        $note = $item['note'];
        if ($addition !== '' && strpos($note, $addition) === false) $note = $note !== '' ? "$note\n\n$addition" : $addition;
        $now = gl_now();
        $this->setFields($id, [
            'note' => $note, 'tags' => gl_json(normalize_tags([...$item['tags'], ...$extraTags])),
            'status' => 'new', 'done_at' => null, 'bumped_at' => $now, 'updated_at' => $now,
        ]);
        return $this->mustGet($id);
    }

    public function applyEnrichment(int $id, array $e): array
    {
        $this->mustGet($id);
        $fields = ['enrich_state' => $e['enrichState'], 'updated_at' => gl_now()];
        $map = ['title' => 'title', 'description' => 'description', 'image' => 'image', 'siteName' => 'site_name', 'text' => 'text', 'kind' => 'kind'];
        foreach ($map as $key => $column) {
            if (array_key_exists($key, $e)) $fields[$column] = $e[$key];
        }
        $this->setFields($id, $fields);
        return $this->mustGet($id);
    }

    public function applyClassification(int $id, array $c): array
    {
        $item = $this->mustGet($id);
        $fields = ['updated_at' => gl_now()];
        if ($item['categoryBy'] !== 'user') {
            $fields['category'] = $this->categoryExists($c['category']) ? $c['category'] : OTHER_CATEGORY;
            $fields['category_by'] = $c['by'];
        }
        if ($item['priorityBy'] !== 'user' && in_array($c['priority'], PRIORITIES, true)) {
            $fields['priority'] = $c['priority'];
            $fields['priority_by'] = $c['by'];
        }
        if ($c['isNews'] && $item['kind'] === 'link') $fields['kind'] = 'news';
        $this->setFields($id, $fields);
        return $this->mustGet($id);
    }

    public function update(int $id, array $patch): array
    {
        $item = $this->mustGet($id);
        $fields = [];
        if (array_key_exists('title', $patch)) {
            $title = trim($patch['title']);
            if ($title === '') throw new StoreError('Заголовок не может быть пустым');
            $fields['title'] = $title;
        }
        if (array_key_exists('note', $patch)) $fields['note'] = $patch['note'];
        if (array_key_exists('tags', $patch)) $fields['tags'] = gl_json(normalize_tags($patch['tags']));
        if (array_key_exists('category', $patch)) {
            if (!$this->categoryExists($patch['category'])) throw new StoreError('Нет такого раздела');
            $fields['category'] = $patch['category'];
            $fields['category_by'] = 'user';
        }
        if (array_key_exists('priority', $patch)) {
            if (!in_array($patch['priority'], PRIORITIES, true)) throw new StoreError('Приоритет — 1, 2 или 3');
            $fields['priority'] = $patch['priority'];
            $fields['priority_by'] = 'user';
        }
        if (array_key_exists('status', $patch)) {
            if (!in_array($patch['status'], STATUSES, true)) throw new StoreError('Статус — new или done');
            if ($patch['status'] !== $item['status']) {
                $fields['status'] = $patch['status'];
                $fields['done_at'] = $patch['status'] === 'done' ? gl_now() : null;
            }
        }
        if (array_key_exists('kind', $patch)) {
            if (!in_array($patch['kind'], KINDS, true)) throw new StoreError('Неизвестный вид записи');
            $fields['kind'] = $patch['kind'];
        }
        if ($fields) {
            $fields['updated_at'] = gl_now();
            $this->setFields($id, $fields);
        }
        return $this->mustGet($id);
    }

    public function list(array $q): array
    {
        $where = [!empty($q['trash']) ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL'];
        $params = [];
        $search = "gl_fold(coalesce(title, '') || ' ' || description || ' ' || note || ' ' || text || ' ' || coalesce(url, '') || ' ' || tags)";
        foreach (preg_split('/\s+/u', gl_fold($q['q'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $where[] = "instr($search, ?) > 0";
            $params[] = $word;
        }
        foreach (['category', 'priority', 'source', 'kind', 'status'] as $key) {
            if (!empty($q[$key])) { $where[] = "$key = ?"; $params[] = $q[$key]; }
        }
        if (!empty($q['tag'])) {
            // Tags are stored as a JSON array of strings: look for the quoted tag.
            $where[] = 'instr(tags, ?) > 0';
            $params[] = gl_json(normalize_tags([$q['tag']])[0] ?? '');
        }
        $age = $q['age'] ?? null;
        if ($age === 'week') { $where[] = 'bumped_at >= ?'; $params[] = gl_days_ago(7); }
        if ($age === 'month') { $where[] = 'bumped_at >= ?'; $params[] = gl_days_ago(30); }
        if ($age === 'older3m') { $where[] = 'bumped_at < ?'; $params[] = gl_days_ago(90); }

        $order = ($q['sort'] ?? '') === 'date' ? 'bumped_at DESC, id DESC' : 'priority DESC, bumped_at DESC, id DESC';
        $limit = min(max((int) ($q['limit'] ?? PAGE_SIZE), 1), MAX_PAGE_SIZE);
        $offset = max((int) ($q['offset'] ?? 0), 0);
        $clause = implode(' AND ', $where);
        $total = (int) db_one($this->db, "SELECT count(*) AS n FROM items WHERE $clause", $params)['n'];
        $rows = db_all($this->db, "SELECT * FROM items WHERE $clause ORDER BY $order LIMIT $limit OFFSET $offset", $params);
        return ['items' => array_map('to_item', $rows), 'total' => $total];
    }

    public function softDelete(array $ids): int
    {
        $clean = self::cleanIds($ids);
        if (!$clean) return 0;
        $marks = implode(', ', array_fill(0, count($clean), '?'));
        $now = gl_now();
        return db_run($this->db, "UPDATE items SET deleted_at = ?, updated_at = ? WHERE deleted_at IS NULL AND id IN ($marks)", [$now, $now, ...$clean]);
    }

    public function restore(array $ids): int
    {
        $clean = self::cleanIds($ids);
        if (!$clean) return 0;
        $marks = implode(', ', array_fill(0, count($clean), '?'));
        return db_run($this->db, "UPDATE items SET deleted_at = NULL, updated_at = ? WHERE deleted_at IS NOT NULL AND id IN ($marks)", [gl_now(), ...$clean]);
    }

    public function purgeTrash(?int $olderThanDays = null): int
    {
        if ($olderThanDays === null) return db_run($this->db, 'DELETE FROM items WHERE deleted_at IS NOT NULL');
        return db_run($this->db, 'DELETE FROM items WHERE deleted_at IS NOT NULL AND deleted_at < ?', [gl_days_ago($olderThanDays)]);
    }

    public function cleanupCandidates(): array
    {
        $t = microtime(true);
        $d30 = gl_days_ago(30); $d60 = gl_days_ago(60); $d90 = gl_days_ago(90);
        $rows = db_all($this->db, "SELECT * FROM items
            WHERE deleted_at IS NULL AND priority != 3
              AND ((status = 'done' AND bumped_at < ?) OR (kind = 'news' AND bumped_at < ?) OR (priority = 1 AND bumped_at < ?))
            ORDER BY bumped_at ASC, id ASC", [$d90, $d30, $d60]);
        $out = [];
        foreach ($rows as $row) {
            $item = to_item($row);
            $days = (int) floor(($t - strtotime($item['bumpedAt'])) / 86400);
            if ($item['status'] === 'done' && $item['bumpedAt'] < $d90) $reason = "Просмотрено, сохранено $days дн. назад";
            elseif ($item['kind'] === 'news' && $item['bumpedAt'] < $d30) $reason = "Новость старше 30 дней ($days дн.)";
            else $reason = "«Когда-нибудь» дольше 60 дней ($days дн.)";
            $out[] = ['item' => $item, 'reason' => $reason];
        }
        return $out;
    }

    public function pendingIds(int $limit): array
    {
        return array_map('intval', array_column(db_all($this->db, "SELECT id FROM items WHERE enrich_state = 'pending' AND deleted_at IS NULL ORDER BY id LIMIT $limit"), 'id'));
    }

    public function facets(): array
    {
        $counts = [];
        foreach (db_all($this->db, 'SELECT category AS name, count(*) AS count FROM items WHERE deleted_at IS NULL GROUP BY category') as $r) $counts[$r['name']] = (int) $r['count'];
        $categories = array_map(fn($name) => ['name' => $name, 'count' => $counts[$name] ?? 0], $this->categories());
        $tagCounts = [];
        foreach (db_all($this->db, "SELECT tags FROM items WHERE deleted_at IS NULL AND tags != '[]'") as $r) {
            foreach (json_decode($r['tags'], true) ?: [] as $tag) $tagCounts[$tag] = ($tagCounts[$tag] ?? 0) + 1;
        }
        $tags = [];
        foreach ($tagCounts as $name => $count) $tags[] = ['name' => (string) $name, 'count' => $count];
        usort($tags, fn($a, $b) => $b['count'] <=> $a['count'] ?: strcmp($a['name'], $b['name']));
        $sources = array_map(fn($r) => ['name' => $r['name'], 'count' => (int) $r['count']],
            db_all($this->db, 'SELECT source AS name, count(*) AS count FROM items WHERE deleted_at IS NULL GROUP BY source ORDER BY count DESC, source'));
        return ['categories' => $categories, 'tags' => $tags, 'sources' => $sources];
    }

    private static function checkName(string $clean): void
    {
        if ($clean === '') throw new StoreError('Название раздела не может быть пустым');
        if (mb_strlen($clean) > 60) throw new StoreError('Название раздела длиннее 60 символов');
    }

    public function addCategory(string $name): void
    {
        $clean = trim($name);
        self::checkName($clean);
        if ($this->categoryExists($clean)) throw new StoreError('Такой раздел уже есть');
        $p = (int) db_one($this->db, 'SELECT coalesce(max(position), -1) AS p FROM categories')['p'];
        db_run($this->db, 'INSERT INTO categories (name, position) VALUES (?, ?)', [$clean, $p + 1]);
    }

    public function renameCategory(string $from, string $to): void
    {
        $clean = trim($to);
        if (!$this->categoryExists($from)) throw new StoreError('Нет такого раздела', 404);
        if ($from === OTHER_CATEGORY) throw new StoreError('Раздел «Другое» нельзя переименовать');
        self::checkName($clean);
        if ($clean === $from) return;
        if ($this->categoryExists($clean)) throw new StoreError('Такой раздел уже есть');
        $this->db->beginTransaction();
        try {
            db_run($this->db, 'UPDATE categories SET name = ? WHERE name = ?', [$clean, $from]);
            db_run($this->db, 'UPDATE items SET category = ? WHERE category = ?', [$clean, $from]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function deleteCategory(string $name): void
    {
        if ($name === OTHER_CATEGORY) throw new StoreError('Раздел «Другое» не удаляется');
        if (!$this->categoryExists($name)) throw new StoreError('Нет такого раздела', 404);
        $this->db->beginTransaction();
        try {
            db_run($this->db, "UPDATE items SET category = ?, category_by = CASE WHEN category_by = 'user' THEN 'rules' ELSE category_by END WHERE category = ?", [OTHER_CATEGORY, $name]);
            db_run($this->db, 'DELETE FROM categories WHERE name = ?', [$name]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
