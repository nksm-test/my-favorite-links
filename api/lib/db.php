<?php
// SQLite database: the same schema and file as the original Node version (data/greatlinks.db).
declare(strict_types=1);
defined('GL') || exit;

const OTHER_CATEGORY = 'Другое';
const STARTER_CATEGORIES = [
    'Новости', 'Чтение и статьи', 'Видео', 'Обучение', 'Работа и бизнес', 'Технологии',
    'Покупки', 'Рецепты и быт', 'Путешествия', 'Развлечения', OTHER_CATEGORY,
];

function gl_fold($value)
{
    return is_string($value) ? str_replace('ё', 'е', mb_strtolower($value, 'UTF-8')) : $value;
}

function gl_now(): string
{
    return gl_iso(microtime(true));
}

/** The same format as JavaScript's Date.toISOString(): 2026-12-05T22:27:51.000Z */
function gl_iso(float $seconds): string
{
    $ms = (int) floor(($seconds - floor($seconds)) * 1000);
    return gmdate('Y-m-d\TH:i:s', (int) floor($seconds)) . sprintf('.%03dZ', $ms);
}

function gl_days_ago(int $days): string
{
    return gl_iso(microtime(true) - $days * 86400);
}

function gl_json($value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function db_open(string $file): PDO
{
    $dir = dirname($file);
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $dsn = 'sqlite:' . $file;
    $db = class_exists('Pdo\\Sqlite') ? new \Pdo\Sqlite($dsn) : new PDO($dsn);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->setAttribute(PDO::ATTR_TIMEOUT, 5);
    // Shared hosting: a rollback journal is safer than WAL on network storage.
    $db->exec('PRAGMA journal_mode = DELETE');
    if (method_exists($db, 'createFunction')) $db->createFunction('gl_fold', 'gl_fold', 1);
    else $db->sqliteCreateFunction('gl_fold', 'gl_fold', 1);

    $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
    if ($version < 1) {
        $db->beginTransaction();
        $db->exec(<<<SQL
            CREATE TABLE items (
              id INTEGER PRIMARY KEY AUTOINCREMENT, url TEXT, normalized_url TEXT, text_fingerprint TEXT,
              title TEXT NOT NULL DEFAULT '', description TEXT NOT NULL DEFAULT '', image TEXT, site_name TEXT,
              text TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '', tags TEXT NOT NULL DEFAULT '[]',
              source TEXT NOT NULL, via TEXT NOT NULL, kind TEXT NOT NULL, category TEXT NOT NULL,
              priority INTEGER NOT NULL, priority_by TEXT NOT NULL, category_by TEXT NOT NULL, status TEXT NOT NULL,
              enrich_state TEXT NOT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, bumped_at TEXT NOT NULL,
              done_at TEXT, deleted_at TEXT
            );
            CREATE INDEX items_bumped ON items (bumped_at);
            CREATE INDEX items_priority ON items (priority, bumped_at);
            CREATE INDEX items_category ON items (category);
            CREATE INDEX items_created ON items (created_at);
            CREATE INDEX items_normalized_url ON items (normalized_url);
            CREATE INDEX items_fingerprint ON items (text_fingerprint);
            CREATE INDEX items_deleted ON items (deleted_at);
            CREATE INDEX items_enrich ON items (enrich_state);
            CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL UNIQUE, position INTEGER NOT NULL);
            CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT NOT NULL);
            CREATE TABLE login_attempts (id INTEGER PRIMARY KEY AUTOINCREMENT, ip TEXT NOT NULL, at TEXT NOT NULL);
            CREATE INDEX login_attempts_ip ON login_attempts (ip, at);
            SQL);
        $insert = $db->prepare('INSERT INTO categories (name, position) VALUES (?, ?)');
        foreach (STARTER_CATEGORIES as $i => $name) $insert->execute([$name, $i]);
        $db->exec('PRAGMA user_version = 1');
        $db->commit();
    }
    return $db;
}

function db_one(PDO $db, string $sql, array $params = []): ?array
{
    $st = $db->prepare($sql);
    $st->execute($params);
    $row = $st->fetch();
    return $row === false ? null : $row;
}

function db_all(PDO $db, string $sql, array $params = []): array
{
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->fetchAll();
}

function db_run(PDO $db, string $sql, array $params = []): int
{
    $st = $db->prepare($sql);
    $st->execute($params);
    return $st->rowCount();
}

function get_setting(PDO $db, string $key): ?string
{
    $row = db_one($db, 'SELECT value FROM settings WHERE key = ?', [$key]);
    return $row ? (string) $row['value'] : null;
}

function set_setting(PDO $db, string $key, string $value): void
{
    db_run($db, 'INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT (key) DO UPDATE SET value = excluded.value', [$key, $value]);
}

function del_setting(PDO $db, string $key): void
{
    db_run($db, 'DELETE FROM settings WHERE key = ?', [$key]);
}
