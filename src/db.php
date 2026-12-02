<?php
const FMT = 'Y-m-d\TH:i:s\Z';
function now_utc(): string { return gmdate(FMT); }
/** Waktu isu untuk filter jam/hari: terbitan terbaru dari sumbernya; bila tak ada, waktu isu dibuat. Pakai alias tabel `i`. */
const EVENT_AT = '(COALESCE((SELECT MAX(s.published_at) FROM issue_sources x JOIN sources s ON s.id=x.source_id WHERE x.issue_id=i.id), i.created_at))';
function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $pdo = new PDO('sqlite:' . DATA . '/analisaas.db');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA busy_timeout=8000; PRAGMA journal_mode=WAL;');
    $pdo->exec("
CREATE TABLE IF NOT EXISTS sources(id INTEGER PRIMARY KEY, url TEXT UNIQUE, title TEXT, snippet TEXT, media TEXT,
  published_at TEXT, origin TEXT, province TEXT DEFAULT 'Nasional', category TEXT DEFAULT 'Lainnya', sentiment TEXT,
  cluster TEXT, score INTEGER DEFAULT 0, status TEXT DEFAULT 'pending', session TEXT, fetched_at TEXT, demo INTEGER DEFAULT 0);
CREATE TABLE IF NOT EXISTS issues(id INTEGER PRIMARY KEY, title TEXT, province TEXT, category TEXT, score INTEGER,
  summary TEXT, summary_status TEXT DEFAULT 'pending', status TEXT DEFAULT 'approved', approved_by TEXT, approved_at TEXT,
  created_at TEXT, demo INTEGER DEFAULT 0);
CREATE TABLE IF NOT EXISTS issue_sources(issue_id INTEGER, source_id INTEGER, PRIMARY KEY(issue_id, source_id));
CREATE TABLE IF NOT EXISTS reports(id INTEGER PRIMARY KEY, session TEXT, tanggal TEXT, mode TEXT, konten TEXT, n_issues INTEGER, created_at TEXT);
CREATE TABLE IF NOT EXISTS settings(key TEXT PRIMARY KEY, value TEXT);
CREATE TABLE IF NOT EXISTS runs(id INTEGER PRIMARY KEY, session TEXT, trigger TEXT, started_at TEXT, finished_at TEXT, status TEXT, log TEXT);
CREATE TABLE IF NOT EXISTS crawl_state(step TEXT PRIMARY KEY, last_ok TEXT, last_n INTEGER);
-- cek silang antar sumber: kunci tautan (u:) dan situs+judul (t:) semua item yang pernah diproses; stored=1 bila masuk tabel sources, 0 bila dibuang karena skor rendah
CREATE TABLE IF NOT EXISTS seen(k TEXT PRIMARY KEY, kind TEXT, stored INTEGER DEFAULT 0, origin TEXT, seen_at TEXT);
CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY, username TEXT UNIQUE NOT NULL, name TEXT, role TEXT NOT NULL DEFAULT 'user', password_hash TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1, created_at TEXT, last_login TEXT);
CREATE TABLE IF NOT EXISTS project_requests(id INTEGER PRIMARY KEY, slug TEXT NOT NULL, name TEXT NOT NULL, keywords TEXT NOT NULL, requested_by TEXT, status TEXT NOT NULL DEFAULT 'pending', created_at TEXT, decided_by TEXT, decided_at TEXT);
CREATE INDEX IF NOT EXISTS ix_src_status ON sources(status, session);");
    if (!array_filter($pdo->query('PRAGMA table_info(issues)')->fetchAll(), fn($c) => $c['name'] === 'sentiment')) { // migrasi: sentimen isu = sentimen terbanyak dari tautannya
        $pdo->exec('ALTER TABLE issues ADD COLUMN sentiment TEXT');
        foreach ($pdo->query('SELECT id FROM issues')->fetchAll(PDO::FETCH_COLUMN) as $iid) refresh_issue((int)$iid, $pdo, false);
    }
    if (!array_filter($pdo->query('PRAGMA table_info(issues)')->fetchAll(), fn($c) => $c['name'] === 'summary_by')) $pdo->exec('ALTER TABLE issues ADD COLUMN summary_by TEXT'); // migrasi: provider AI yang membuat ringkasan
    if (!array_filter($pdo->query('PRAGMA table_info(sources)')->fetchAll(), fn($c) => $c['name'] === 'hashtags')) // migrasi: hashtag dari teks lengkap postingan (judul/cuplikan dipotong); NULL = belum ada
        $pdo->exec('ALTER TABLE sources ADD COLUMN hashtags TEXT');
    $uc = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name'); // migrasi: tampilan per pengguna (NULL = ikut bawaan) dan izin kelola kata kunci & hashtag
    if (!in_array('layout', $uc, true)) $pdo->exec('ALTER TABLE users ADD COLUMN layout TEXT');
    if (!in_array('can_terms', $uc, true)) $pdo->exec('ALTER TABLE users ADD COLUMN can_terms INTEGER NOT NULL DEFAULT 0');
    foreach (['summary_at', 'summary_err'] as $col) // migrasi: waktu & pesan error pembuatan ringkasan (untuk deteksi 'working' macet dan tampilan error)
        if (!array_filter($pdo->query('PRAGMA table_info(issues)')->fetchAll(), fn($c) => $c['name'] === $col)) $pdo->exec("ALTER TABLE issues ADD COLUMN $col TEXT");
    if (!$pdo->query("SELECT 1 FROM settings WHERE key='purged_trends_links'")->fetch()) purge_bad_links($pdo); // sekali: hapus semua data bertautan Google Trends
    if (!$pdo->query("SELECT 1 FROM settings WHERE key='seen_backfill'")->fetch()) seen_backfill($pdo); // sekali: kunci dedupe dari sumber yang sudah ada
    return $pdo;
}
/** Hapus sumber yang tautannya bukan konten (Google Trends dsb.), tautan isunya, dan isu yang jadi kosong. Sisa isu dihitung ulang. */
function purge_bad_links(PDO $pdo): int {
    $ids = $pdo->query('SELECT id FROM sources WHERE ' . BAD_LINK_SQL)->fetchAll(PDO::FETCH_COLUMN); $n = count($ids);
    if ($ids) {
        $aff = []; foreach (array_chunk($ids, 400) as $ch) { $m = implode(',', array_fill(0, count($ch), '?'));
            $st = $pdo->prepare("SELECT DISTINCT issue_id FROM issue_sources WHERE source_id IN ($m)"); $st->execute($ch); $aff = array_merge($aff, $st->fetchAll(PDO::FETCH_COLUMN));
            $pdo->prepare("DELETE FROM issue_sources WHERE source_id IN ($m)")->execute($ch); $pdo->prepare("DELETE FROM sources WHERE id IN ($m)")->execute($ch); }
        foreach (array_unique($aff) as $iid) {
            if ((int)$pdo->query("SELECT COUNT(*) FROM issue_sources WHERE issue_id=$iid")->fetchColumn() === 0) $pdo->exec("DELETE FROM issues WHERE id=$iid");
            elseif (function_exists('refresh_issue')) refresh_issue((int)$iid, $pdo);
        }
    }
    $pdo->exec("INSERT OR REPLACE INTO settings(key,value) VALUES('purged_trends_links', '" . $n . "')");
    return $n;
}
/** Isi tabel seen dari semua baris sources yang sudah ada, supaya crawling berikutnya (sumber mana pun) tidak memasukkan tautan yang sama lagi. */
function seen_backfill(PDO $pdo): void {
    $ins = $pdo->prepare('INSERT INTO seen(k,kind,stored,origin,seen_at) VALUES(?,?,1,?,?) ON CONFLICT(k) DO UPDATE SET stored=1');
    $pdo->beginTransaction();
    foreach ($pdo->query('SELECT url,title,media,origin,fetched_at FROM sources')->fetchAll() as $r)
        foreach (item_keys((string)$r['url'], (string)$r['title'], (string)$r['media']) as $k) $ins->execute([$k, $k[0], $r['origin'], $r['fetched_at'] ?: gmdate(FMT)]);
    $pdo->exec("INSERT OR REPLACE INTO settings(key,value) VALUES('seen_backfill','1')");
    $pdo->commit();
}
function mode_of(array $vals, string $default = ''): string { $vals = array_filter($vals, fn($v) => $v !== null && $v !== ''); if (!$vals) return $default; $c = array_count_values($vals); arsort($c); return (string)array_key_first($c); }
/** Hitung ulang sentimen (terbanyak) dan provinsi utama (terbanyak) isu dari tautannya. */
function refresh_issue(int $iid, ?PDO $pdo = null, bool $prov = true): void {
    $pdo = $pdo ?? db();
    $st = $pdo->prepare('SELECT s.sentiment, s.province FROM sources s JOIN issue_sources x ON x.source_id=s.id WHERE x.issue_id=? ORDER BY s.score DESC'); $st->execute([$iid]); $rows = $st->fetchAll();
    $pdo->prepare('UPDATE issues SET sentiment=? WHERE id=?')->execute([mode_of(array_column($rows, 'sentiment'), 'netral'), $iid]);
    if ($prov && $rows) $pdo->prepare('UPDATE issues SET province=? WHERE id=?')->execute([mode_of(array_column($rows, 'province'), 'Nasional'), $iid]);
}
function q(string $sql, array $a = []): array { $s = db()->prepare($sql); $s->execute($a); return $s->fetchAll(); }
function one(string $sql, array $a = []): ?array { $r = q($sql, $a); return $r[0] ?? null; }
function x(string $sql, array $a = []): int { $s = db()->prepare($sql); $s->execute($a); return (int)db()->lastInsertId(); }
function in_marks(array $ids): string { return implode(',', array_fill(0, count($ids), '?')); }

const DEFAULTS = [
    'threshold'=>35,'crawl_times'=>['09:15','14:15'],'report_times'=>['09:30','14:30'],'auto_schedule'=>false,
    'report_mode'=>'B','max_age_hours'=>36,'src_news'=>true,'src_newsapi'=>true,'src_rss'=>true,'src_trends'=>true,'src_gpt'=>false,'src_social'=>false,'src_project'=>true,'src_instagram'=>true,'src_firecrawl'=>true,'quota_cooldown_min'=>120,
    'news_per_province'=>false,'trends_per_province'=>false,'notify_telegram'=>false,'notify_webhook'=>false,
    'project_schedule'=>['on'=>false,'times'=>['08:00','16:00'],'days'=>1,'projects'=>[]], // jadwal Run project otomatis (cron tick)
    'comment_schedule'=>['on'=>false,'times'=>['10:00'],'days'=>3,'projects'=>[],'max_posts'=>20,'recrawl_hours'=>24,'platforms'=>['Instagram','Threads','Facebook','TikTok','X','YouTube']], // jadwal crawl komentar dari hasil crawling media sosial
    'ai_sum_openai'=>true,'ai_sum_gemini'=>true, // tombol aktivasi provider AI untuk ringkasan isu (efektif bila API key-nya juga terisi)
];
const UI_LAYOUTS = ['glass', 'zem']; // glass = Liquid Glass (menu atas), zem = Sidebar Neon (menu samping)
/** Tampilan bawaan untuk semua akun yang tidak diberi tampilan khusus. Hanya diubah lewat PUT ui (administrator utama). */
function ui_layout_default(): string { $v = json_decode((string)(one("SELECT value FROM settings WHERE key='ui_layout'")['value'] ?? ''), true); return in_array($v, UI_LAYOUTS, true) ? $v : 'glass'; }
function ui_layout_save(string $v): void { x("INSERT INTO settings(key,value) VALUES('ui_layout',?) ON CONFLICT(key) DO UPDATE SET value=excluded.value", [json_encode($v)]); }
function settings(): array {
    $s = DEFAULTS;
    foreach (q('SELECT key,value FROM settings') as $r) { $v = json_decode($r['value'], true); if (array_key_exists($r['key'], DEFAULTS)) $s[$r['key']] = $v; }
    return $s;
}
function save_settings(array $d): array {
    foreach ($d as $k => $v) if (array_key_exists($k, DEFAULTS))
        x('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', [$k, json_encode($v)]);
    return settings();
}
