<?php
/** THREADS — crawling lewat Threads API resmi (graph.threads.net), memakai access token Threads (bukan token Instagram).
 *  1) Pencarian postingan publik per kata kunci / topic tag subjek project (GET /keyword_search, izin threads_keyword_search), dipakai tombol ▶ Run dan jadwal project.
 *  2) Balasan sebuah postingan (GET /{id}/conversation, izin threads_read_replies) lewat antrian komentar yang sama dengan platform lain. ID postingan dicatat saat pencarian
 *     (tabel th_posts); postingan yang ID-nya tidak diketahui, atau yang balasannya ditolak API, otomatis diserahkan ke crawler browser (Playwright) bila sesi login terpasang.
 *  3) Token berumur 60 hari: diperpanjang otomatis oleh `php cron.php tick` (sekali seminggu) dan tertulis kembali ke .env.
 *  Kuota pencarian Meta ± 500 kueri per 7 hari: dicatat (tabel th_calls) dan dibatasi THREADS_WEEKLY_QUERIES (bawaan 450). */
const TH_BASE = 'https://graph.threads.net/v1.0';

class ThException extends RuntimeException {
    public int $apiCode; public int $sub;
    public function __construct(string $msg, int $http = 0, int $apiCode = 0, int $sub = 0) { parent::__construct($msg, $http); $this->apiCode = $apiCode; $this->sub = $sub; }
    public function auth(): bool { return $this->apiCode === 190 || $this->getCode() === 401; }
    public function limit(): bool { return in_array($this->apiCode, [4, 17, 32, 613, 80002], true) || $this->getCode() === 429; }
    public function perm(): bool { return in_array($this->apiCode, [10, 200, 283], true) || $this->getCode() === 403; }
}
function th_token(): string { return env('THREADS_ACCESS_TOKEN'); }
/** API Threads dipakai Run hanya bila THREADS_USE_API=1 (default: crawling browser). Token saja tidak cukup. */
function th_api_on(): bool { return env('THREADS_USE_API', '0') === '1'; }
function th_ready(): bool { return th_token() !== '' && th_api_on(); }
/** Pengambil HTTP; diganti di tes lewat $GLOBALS['TH_HTTP'] (fn(string $url): array [status, body, error]). */
function th_fetch(string $url): array {
    if (isset($GLOBALS['TH_HTTP'])) return ($GLOBALS['TH_HTTP'])($url);
    return http('GET', $url, ['timeout' => 30, 'headers' => ['Accept: application/json']]);
}
function th_schema(): void {
    static $done = false; if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS th_posts(url_key TEXT PRIMARY KEY, media_id TEXT NOT NULL, seen_at TEXT NOT NULL);
                CREATE TABLE IF NOT EXISTS th_calls(id INTEGER PRIMARY KEY, at TEXT NOT NULL);
                CREATE INDEX IF NOT EXISTS th_calls_at ON th_calls(at);");
    $done = true;
}
function th_budget(): int { return max(20, min(100000, (int)(env('THREADS_WEEKLY_QUERIES', '450') ?: 450))); }
function th_queries_week(): int { th_schema(); return (int)one('SELECT COUNT(*) n FROM th_calls WHERE at>=?', [gmdate(FMT, time() - 7 * 86400)])['n']; }
function th_call(string $path, array $params = [], bool $countSearch = false): array {
    if (th_token() === '') throw new ThException('THREADS_ACCESS_TOKEN belum diisi', 0, 190);
    th_schema();
    $url = TH_BASE . '/' . ltrim($path, '/') . '?' . http_build_query($params + ['access_token' => th_token()]);
    for ($try = 0; ; $try++) {
        $r = th_fetch($url);
        if ($countSearch) x('INSERT INTO th_calls(at) VALUES(?)', [now_utc()]);
        if (ok_status($r)) { $j = json_decode((string)$r[1], true); return is_array($j) ? $j : []; }
        if (($r[0] === 0 || $r[0] >= 500) && $try < 1) { ai_sleep(1.5); continue; }
        $j = json_decode((string)$r[1], true); $e = is_array($j) ? ($j['error'] ?? []) : [];
        throw new ThException('Threads API HTTP ' . $r[0] . (isset($e['code']) ? ' (kode ' . $e['code'] . ')' : '') . ': ' . mb_substr((string)($e['message'] ?? ($r[2] ?: 'tidak ada jawaban')), 0, 200), (int)$r[0], (int)($e['code'] ?? 0), (int)($e['error_subcode'] ?? 0));
    }
}
/** Uji koneksi (tombol "Uji" di Pengaturan): [status, body, error] seperti http(). */
function th_ping(): array { return th_fetch(TH_BASE . '/me?' . http_build_query(['fields' => 'id,username', 'access_token' => th_token()])); }
/** Perpanjang token 60 hari (butuh token berumur ≥ 24 jam dan belum kedaluwarsa). Tertulis ke .env. true bila berhasil. */
function th_refresh_token(): bool {
    if (th_token() === '') return false;
    $last = one("SELECT value FROM settings WHERE key='th_refresh_try'"); if ($last && time() - (int)json_decode($last['value'], true) < 6 * 3600) return false; // jangan menembak API tiap 5 menit bila gagal (mis. token < 24 jam)
    x("INSERT INTO settings(key,value) VALUES('th_refresh_try',?) ON CONFLICT(key) DO UPDATE SET value=excluded.value", [json_encode(time())]);
    $r = th_fetch('https://graph.threads.net/refresh_access_token?' . http_build_query(['grant_type' => 'th_refresh_token', 'access_token' => th_token()]));
    if (!ok_status($r)) return false;
    $j = json_decode((string)$r[1], true); $t = is_array($j) ? (string)($j['access_token'] ?? '') : '';
    if ($t === '') return false;
    env_write(['THREADS_ACCESS_TOKEN' => $t]);
    x("INSERT INTO settings(key,value) VALUES('th_refreshed',?) ON CONFLICT(key) DO UPDATE SET value=excluded.value", [json_encode(time())]);
    return true;
}
/** Penanda "API Threads menolak karena izin belum disetujui": dipasang saat pencarian ditolak (kode 10/200/283), dihapus saat pencarian berhasil. Dipakai Run project agar Threads otomatis dikerjakan crawler browser. */
function th_perm_denied(?bool $set = null): bool {
    if ($set === true) x("INSERT INTO settings(key,value) VALUES('th_perm_denied',?) ON CONFLICT(key) DO UPDATE SET value=excluded.value", [json_encode(time())]);
    elseif ($set === false) x("DELETE FROM settings WHERE key='th_perm_denied'");
    return $set === null ? (bool)one("SELECT 1 AS v FROM settings WHERE key='th_perm_denied'") : $set;
}
function th_refresh_age_days(): ?int { $r = one("SELECT value FROM settings WHERE key='th_refreshed'"); $t = $r ? (int)json_decode($r['value'], true) : 0; return $t > 0 ? (int)floor((time() - $t) / 86400) : null; }

function th_remember(string $url, string $id): void {
    $k = url_key(norm_url($url)); if ($k === '' || $id === '') return; th_schema();
    x('INSERT INTO th_posts(url_key,media_id,seen_at) VALUES(?,?,?) ON CONFLICT(url_key) DO UPDATE SET media_id=excluded.media_id, seen_at=excluded.seen_at', [$k, $id, now_utc()]);
}
function th_media_id(string $url): ?string {
    th_schema(); $r = one('SELECT media_id FROM th_posts WHERE url_key=?', [url_key(norm_url($url))]); return $r ? (string)$r['media_id'] : null;
}
/** Satu halaman kueri pencarian; $tag = true → topic tag. Mengembalikan ['data'=>[...], 'next'=>cursor|null]. */
function th_search(string $term, bool $tag, ?string $after = null): array {
    static $rich = true;
    $base = 'id,text,media_type,permalink,timestamp,username,has_replies,is_quote_post,is_reply';
    $p = ['q' => $term, 'search_type' => 'RECENT', 'search_mode' => $tag ? 'TAG' : 'KEYWORD'] + ($after ? ['after' => $after] : []);
    try { $j = th_call('keyword_search', $p + ['fields' => $base . ($rich ? ',like_count,reply_count' : '')], true); }
    catch (ThException $e) { // beberapa versi API tidak menerima kolom suka/balasan di pencarian: ulangi tanpa kolom itu
        if ($rich && $e->apiCode === 100) { $rich = false; $j = th_call('keyword_search', $p + ['fields' => $base], true); } else throw $e;
    }
    return ['data' => (array)($j['data'] ?? []), 'next' => $j['paging']['cursors']['after'] ?? null];
}
function th_item(array $p, string $term): ?array {
    $text = trim(preg_replace('/\s+/u', ' ', (string)($p['text'] ?? ''))); $url = (string)($p['permalink'] ?? ''); $id = (string)($p['id'] ?? '');
    if ($text === '' || $url === '' || $id === '' || !empty($p['is_reply'])) return null;
    $ts = !empty($p['timestamp']) ? strtotime((string)$p['timestamp']) : false;
    $user = trim((string)($p['username'] ?? '')); $acct = $user !== '' ? '@' . ltrim($user, '@') : 'Threads';
    $title = mb_strlen($text) > 140 ? rtrim(mb_substr($text, 0, 140)) . '…' : $text;
    if (mb_strlen($title) < 15) $title = "Postingan Threads" . ($user !== '' ? " $acct" : '') . ": $text";
    $eng = social_eng_suffix('Threads', ['likes' => isset($p['like_count']) ? (int)$p['like_count'] : null, 'replies' => isset($p['reply_count']) ? (int)$p['reply_count'] : null]);
    return ['url' => $url, 'hashtags' => post_hashtags_str($text), 'title' => $title, 'snippet' => mb_substr($text, 0, 400) . $eng, 'media' => $acct, 'published_at' => iso_ts($ts ?: null),
            'origin' => 'Threads', 'province_hint' => null, 'hint_soft' => true, 'force_keep' => true, 'subjects' => [], 'th_id' => $id, 'th_term' => $term];
}
/** Langkah antrian Run project: pencarian Threads per kata kunci + topic tag subjek project. */
function col_threads(array $s, callable $L, string $slug): array {
    th_schema(); $p = projects()[$slug] ?? null; if (!$p) return [];
    $maxTerms = max(1, min(30, (int)(env('THREADS_MAX_TERMS', '6') ?: 6))); $pages = max(1, min(5, (int)(env('THREADS_SEARCH_PAGES', '2') ?: 2)));
    $jobs = []; // [term, tag?, subjek...]
    foreach ($p['subjects'] as $k => $sub) { $t = project_social_terms($sub);
        foreach (array_slice($t['keywords'], 0, $maxTerms) as $w) $jobs[mb_strtolower($w) . '|0'][] = [$k, $w, false];
        foreach (array_slice($t['tags'], 0, 2) as $w) $jobs[mb_strtolower($w) . '|1'][] = [$k, $w, true]; }
    if (!$jobs) { $L('  Threads API: tidak ada kata kunci/hashtag'); return []; }
    $jobs = array_slice($jobs, 0, $maxTerms * 2, true);
    $by = []; $raw = 0; $bad = 0; $stopped = '';
    foreach ($jobs as $subs) {
        [, $term, $tag] = $subs[0]; $after = null; $n = 0;
        for ($pg = 0; $pg < $pages; $pg++) {
            if (th_queries_week() >= th_budget()) { $stopped = 'batas kueri pekan ini (' . th_budget() . ') tercapai'; break 2; }
            try { $r = th_search($term, $tag, $after); }
            catch (ThException $e) {
                if ($e->auth()) throw new RuntimeException('Threads: token tidak valid/kedaluwarsa (kode 190). Buat token Threads baru dan isi THREADS_ACCESS_TOKEN');
                $bad++; $L("  Threads " . ($tag ? '#' : '') . "$term gagal: " . mb_substr($e->getMessage(), 0, 200)); if ($e->perm()) th_perm_denied(true); if ($e->limit() || $e->perm()) { $stopped = $e->limit() ? 'kena batas laju Meta' : 'izin threads_keyword_search belum disetujui (Run ini memakai browser untuk Threads)'; break 2; } continue 2;
            }
            th_perm_denied(false); $raw += count($r['data']);
            foreach ($r['data'] as $post) {
                $it = th_item($post, $term); if (!$it) continue;
                $use = [];
                foreach ($subs as [$k, , $isTag]) { $sub = $p['subjects'][$k]; $ex = project_rx($sub['exclude']);
                    $ok = $isTag ? ($ex === '' || preg_match($ex, $it['title'] . ' ' . $it['snippet']) !== 1) : project_match($sub, $it['title'] . ' ' . $it['snippet']);
                    if ($ok) $use[$slug . '|' . $k] = [$slug, $k]; }
                if (!$use) continue;
                th_remember($it['url'], $it['th_id']); unset($it['th_id'], $it['th_term']);
                $uk = url_key(norm_url($it['url'])); if ($uk === '') continue;
                if (!isset($by[$uk])) $by[$uk] = $it; $by[$uk]['subjects'] = $by[$uk]['subjects'] + $use; $n++;
            }
            $after = $r['next']; if (!$after || !$r['data']) break;
        }
        $L('  Threads ' . ($tag ? '#' : '') . "$term: $n dipakai");
    }
    foreach ($by as &$it) $it['subjects'] = array_values($it['subjects']); unset($it);
    $L('Threads API: ' . count($jobs) . " pencarian ($raw postingan mentah) → " . count($by) . ' postingan unik · kueri pekan ini ' . th_queries_week() . '/' . th_budget() . ($stopped !== '' ? " · berhenti: $stopped" : ''));
    if ($bad && $bad >= count($jobs) && !$by) throw new RuntimeException('Threads: semua pencarian gagal (cek token dan izin threads_keyword_search)');
    return array_values($by);
}
/** Balasan satu postingan (maks. THREADS_COMMENT_LIMIT, bawaan 300). Mengembalikan ['comments'=>[...], 'stats'=>[...]]. */
function th_replies(string $mediaId, string $postUrl, int $limit = 0): array {
    $limit = $limit ?: max(20, min(3000, (int)(env('THREADS_COMMENT_LIMIT', '300') ?: 300)));
    $res = ['comments' => [], 'stats' => []]; $seen = []; $after = null; $edge = 'conversation'; $complete = true;
    for ($i = 0; $i < 40 && count($res['comments']) < $limit; $i++) {
        try { $j = th_call("$mediaId/$edge", ['fields' => 'id,text,username,timestamp,permalink,like_count', 'reverse' => 'true'] + ($after ? ['after' => $after] : [])); }
        catch (ThException $e) {
            if ($e->apiCode === 100 && $edge === 'conversation') { $edge = 'replies'; $after = null; continue; } // pos tanpa kolom/edge conversation: pakai replies (tingkat pertama)
            throw $e;
        }
        foreach ((array)($j['data'] ?? []) as $c) {
            $id = (string)($c['id'] ?? ''); $text = trim((string)($c['text'] ?? ''));
            if ($id === '' || $text === '' || isset($seen[$id])) continue; if (count($res['comments']) >= $limit) { $complete = false; break; }
            $seen[$id] = 1; $u = trim((string)($c['username'] ?? ''));
            $res['comments'][] = ['comment_id' => $id, 'username' => $u !== '' ? $u : 'pengguna', 'text' => $text, 'permalink' => (string)($c['permalink'] ?? $postUrl)];
        }
        $after = $j['paging']['cursors']['after'] ?? null; if (!$after || empty($j['data'])) break;
    }
    if ($complete && count($res['comments']) < $limit) $res['stats']['comments'] = count($res['comments']);
    return $res;
}
/** Kerjakan job komentar Threads lewat API. Mengembalikan job yang TIDAK bisa dikerjakan API (ID tidak diketahui, izin ditolak, token bermasalah) supaya diserahkan ke crawler browser. */
function th_run_group(array $jobs): array {
    $rest = []; $dead = false;
    foreach ($jobs as $j) {
        $id = th_ready() && !$dead ? th_media_id((string)$j['url']) : null;
        if ($id === null) { $rest[] = $j; continue; }
        try {
            $r = th_replies($id, (string)$j['url']);
            comments_finish_job($j, $r['comments'] ? ['status' => 'success', 'comments' => $r['comments'], 'stats' => $r['stats']] : ['status' => 'no_comments', 'error' => 'Belum ada balasan pada postingan ini', 'stats' => $r['stats']]);
        } catch (ThException $e) {
            if ($e->auth() || $e->limit()) $dead = true; // sisa job pun akan gagal: serahkan ke browser
            if ($e->getCode() === 404 || ($e->apiCode === 100 && $e->sub === 33)) comments_finish_job($j, ['status' => 'error', 'error' => 'Postingan tidak ditemukan / sudah dihapus']);
            else $rest[] = $j;
        } catch (Throwable $e) { $rest[] = $j; }
    }
    return $rest;
}
