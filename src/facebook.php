<?php
/** FACEBOOK (Graph API resmi) — postingan + komentar HALAMAN (Page) yang didaftarkan per project. Facebook tidak punya pencarian kata kunci lewat API, jadi yang dibaca hanya Halaman:
 *  daftar Halaman di projects/<slug>/project.json → "facebook": {"pages": ["kemenperin.ri", "https://www.facebook.com/namahalaman", "123456789"]}.
 *  1) Postingan Halaman (GET /{page}/posts) dalam periode Run; yang teksnya memuat kata kunci subjek project masuk sebagai platform Facebook (sama seperti kanal YouTube).
 *  2) Komentar sebuah postingan (GET /{post-id}/comments) lewat antrian komentar yang sama. ID postingan dicatat saat pencarian (tabel fb_posts); postingan yang ID-nya tidak dikenal
 *     (hasil browser/AI search) atau yang ditolak API otomatis diserahkan ke crawler browser (Playwright) bila sesi login terpasang.
 *  Izin: Halaman milik sendiri cukup dengan token yang punya pages_read_engagement; Halaman publik orang lain butuh fitur "Page Public Content Access" (App Review Meta).
 *  Token: FACEBOOK_ACCESS_TOKEN (cadangan: INSTAGRAM_ACCESS_TOKEN bila token itu dibuat lewat Facebook Login dengan izin Halaman). META_APP_SECRET (opsional) → appsecret_proof. */

class FbException extends RuntimeException {
    public int $apiCode; public int $sub;
    public function __construct(string $msg, int $http = 0, int $apiCode = 0, int $sub = 0) { parent::__construct($msg, $http); $this->apiCode = $apiCode; $this->sub = $sub; }
    public function auth(): bool { return $this->apiCode === 190 || $this->getCode() === 401; }
    public function limit(): bool { return in_array($this->apiCode, [4, 17, 32, 341, 613, 80001, 80006], true) || $this->getCode() === 429; }
    public function perm(): bool { return in_array($this->apiCode, [10, 200, 283, 299], true) || $this->getCode() === 403; }
    public function gone(): bool { return $this->apiCode === 100 && in_array($this->sub, [33, 2108006], true) || $this->getCode() === 404; }
}
function fb_token(): string { $t = env('FACEBOOK_ACCESS_TOKEN'); return $t !== '' ? $t : env('INSTAGRAM_ACCESS_TOKEN'); }
/** API Halaman Facebook dipakai Run hanya bila FACEBOOK_USE_API=1 (default: crawling browser). */
function fb_api_on(): bool { return env('FACEBOOK_USE_API', '0') === '1'; }
function fb_ready(): bool { return fb_token() !== '' && fb_api_on(); }
/** Pengambil HTTP; diganti di tes lewat $GLOBALS['FB_HTTP'] (fn(string $url): array [status, body, error]). */
function fb_fetch(string $url): array {
    if (isset($GLOBALS['FB_HTTP'])) return ($GLOBALS['FB_HTTP'])($url);
    return http('GET', $url, ['timeout' => 40, 'headers' => ['Accept: application/json']]);
}
function fb_schema(): void {
    static $done = false; if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS fb_posts(url_key TEXT PRIMARY KEY, post_id TEXT NOT NULL, seen_at TEXT NOT NULL);");
    $done = true;
}
function fb_remember(string $url, string $id): void {
    $k = url_key(norm_url($url)); if ($k === '' || $id === '') return; fb_schema();
    x('INSERT INTO fb_posts(url_key,post_id,seen_at) VALUES(?,?,?) ON CONFLICT(url_key) DO UPDATE SET post_id=excluded.post_id, seen_at=excluded.seen_at', [$k, $id, now_utc()]);
}
function fb_post_id(string $url): ?string { fb_schema(); $r = one('SELECT post_id FROM fb_posts WHERE url_key=?', [url_key(norm_url($url))]); return $r ? (string)$r['post_id'] : null; }
/** Panggilan Graph API. $path relatif ("PAGE/posts") atau URL penuh (paging.next, sudah memuat token). */
function fb_call(string $path, array $params = []): array {
    if (fb_token() === '') throw new FbException('FACEBOOK_ACCESS_TOKEN belum diisi', 0, 190);
    $url = preg_match('~^https://~', $path) ? $path : ig_base() . '/' . ltrim($path, '/') . '?' . http_build_query($params + ['access_token' => fb_token()] + meta_proof_params(fb_token()));
    for ($try = 0; ; $try++) {
        $r = fb_fetch($url);
        if (ok_status($r)) { $j = json_decode((string)$r[1], true); return is_array($j) ? $j : []; }
        if (($r[0] === 0 || $r[0] >= 500) && $try < 1) { ai_sleep(1.5); continue; }
        $j = json_decode((string)$r[1], true); $e = is_array($j) ? ($j['error'] ?? []) : [];
        throw new FbException('Facebook API HTTP ' . $r[0] . (isset($e['code']) ? ' (kode ' . $e['code'] . ')' : '') . ': ' . mb_substr((string)($e['message'] ?? ($r[2] ?: 'tidak ada jawaban')), 0, 220), (int)$r[0], (int)($e['code'] ?? 0), (int)($e['error_subcode'] ?? 0));
    }
}
/** Uji koneksi (tombol "Uji"): [status, body, error] seperti http(). */
function fb_ping(): array {
    if (fb_token() === '') return [0, '', 'FACEBOOK_ACCESS_TOKEN belum diisi'];
    return fb_fetch(ig_base() . '/me?' . http_build_query(['fields' => 'id,name', 'access_token' => fb_token()] + meta_proof_params(fb_token())));
}
/** Halaman dari penulisan bebas: username, ID angka, atau alamat (facebook.com/nama, /profile.php?id=…, /pages/Nama/ID). Kosong bila tidak dikenali. */
function fb_page_ref(string $s): string {
    $s = trim($s); if ($s === '') return '';
    if (preg_match('~^https?://~i', $s) || preg_match('~^(?:www\.|m\.|web\.)?facebook\.com/~i', $s)) {
        $u = parse_url(preg_match('~^https?://~i', $s) ? $s : "https://$s"); if (!is_array($u)) return '';
        $h = strtolower($u['host'] ?? ''); if (!preg_match('~(^|\.)(facebook|fb)\.com$~', $h)) return '';
        parse_str((string)($u['query'] ?? ''), $q); if (!empty($q['id']) && ctype_digit((string)$q['id'])) return (string)$q['id'];
        $seg = array_values(array_filter(explode('/', (string)($u['path'] ?? '')), fn($x) => $x !== ''));
        if (($seg[0] ?? '') === 'pages') { foreach (array_reverse($seg) as $x) if (ctype_digit($x)) return $x; return ''; }
        $s = $seg[0] ?? ''; if ($s === '' || in_array(strtolower($s), ['share', 'watch', 'groups', 'events', 'hashtag', 'photo', 'photos', 'permalink.php', 'story.php', 'login', 'people', 'public'], true)) return '';
    }
    $s = ltrim($s, '@'); return preg_match('/^[A-Za-z0-9.\-_]{1,80}$/', $s) === 1 ? $s : '';
}
/** Satu halaman daftar postingan Halaman. Mengembalikan ['data'=>[...], 'next'=>URL|null]. */
function fb_posts_page(string $page, ?array $win, ?string $next = null): array {
    static $rich = true;
    if ($next !== null) { $j = fb_call($next); return ['data' => (array)($j['data'] ?? []), 'next' => $j['paging']['next'] ?? null]; }
    $base = 'id,message,created_time,permalink_url,from{id,name}';
    $p = ['limit' => 50] + ($win ? ['since' => $win['from'], 'until' => $win['to'] + 60] : []);
    try { $j = fb_call("$page/posts", $p + ['fields' => $base . ($rich ? ',reactions.summary(true).limit(0),comments.summary(true).limit(0)' : '')]); }
    catch (FbException $e) { // beberapa jenis token menolak kolom ringkasan: ulangi tanpa itu (angka suka/komentar tidak tampil)
        if ($rich && $e->apiCode === 100) { $rich = false; $j = fb_call("$page/posts", $p + ['fields' => $base]); } else throw $e;
    }
    return ['data' => (array)($j['data'] ?? []), 'next' => $j['paging']['next'] ?? null];
}
function fb_item(array $p, string $page): ?array {
    $text = trim(preg_replace('/\s+/u', ' ', (string)($p['message'] ?? ''))); $url = (string)($p['permalink_url'] ?? ''); $id = (string)($p['id'] ?? '');
    if ($text === '' || $url === '' || $id === '') return null;
    if (str_starts_with($url, '/')) $url = 'https://www.facebook.com' . $url;
    $ts = !empty($p['created_time']) ? strtotime((string)$p['created_time']) : false;
    $name = trim((string)($p['from']['name'] ?? '')); $media = $name !== '' ? $name : $page;
    $title = mb_strlen($text) > 140 ? rtrim(mb_substr($text, 0, 140)) . '…' : $text;
    if (mb_strlen($title) < 15) $title = "Postingan Facebook $media: $text";
    $lk = isset($p['reactions']['summary']['total_count']) ? (int)$p['reactions']['summary']['total_count'] : null;
    $cm = isset($p['comments']['summary']['total_count']) ? (int)$p['comments']['summary']['total_count'] : null;
    return ['url' => $url, 'hashtags' => post_hashtags_str($text), 'title' => $title, 'snippet' => mb_substr($text, 0, 400) . social_eng_suffix('Facebook', ['likes' => $lk, 'replies' => $cm]), 'media' => $media,
            'published_at' => iso_ts($ts ?: null), 'origin' => 'Facebook', 'province_hint' => null, 'hint_soft' => true, 'force_keep' => true, 'subjects' => [], 'fb_id' => $id, '_text' => $text];
}
/** Langkah antrian Run project: postingan Halaman Facebook terdaftar (project.json → facebook.pages) yang memuat kata kunci subjek. */
function col_facebook(array $s, callable $L, string $slug): array {
    $p = projects()[$slug] ?? null; if (!$p) return [];
    $pages = []; foreach ((array)($p['facebook']['pages'] ?? []) as $raw) { $ref = fb_page_ref((string)$raw); if ($ref !== '') $pages[mb_strtolower($ref)] = $ref; else $L('  Facebook: Halaman "' . mb_substr((string)$raw, 0, 60) . '" tidak dikenali (pakai username, ID angka, atau alamat facebook.com/nama)'); }
    $pages = array_slice(array_values($pages), 0, 20);
    if (!$pages) { $L('Facebook API: tidak ada Halaman (isi "facebook": {"pages": ["username"]} di projects/' . $slug . '/project.json)'); return []; }
    $win = crawl_win(); $maxPg = max(1, min(10, (int)(env('FACEBOOK_MAX_PAGES', '3') ?: 3)));
    $by = []; $bad = 0; $raw = 0; $out = 0; $drop = 0; $stopped = ''; $permHint = false;
    foreach ($pages as $pg) {
        $n = 0; $next = null; $got = 0;
        try {
            for ($i = 0; $i < $maxPg; $i++) {
                $r = fb_posts_page($pg, $win, $next); $raw += count($r['data']); $got += count($r['data']);
                foreach ($r['data'] as $post) {
                    $it = fb_item($post, $pg); if (!$it) continue;
                    $ts = $it['published_at'] ? strtotime($it['published_at']) : 0;
                    if ($win && (!$ts || $ts < $win['from'] || $ts > $win['to'] + 60)) { $out++; continue; }
                    $use = []; foreach ($p['subjects'] as $k => $sub) if (project_match($sub, $it['_text'])) $use[$slug . '|' . $k] = [$slug, $k];
                    if (!$use) { $drop++; continue; }
                    fb_remember($it['url'], $it['fb_id']); unset($it['fb_id'], $it['_text']);
                    $uk = url_key(norm_url($it['url'])); if ($uk === '') continue;
                    $by[$uk] = $it; $by[$uk]['subjects'] = array_values($use); $n++;
                }
                $next = $r['next']; if (!$next || !$r['data']) break;
            }
            $L("  Facebook $pg: $got postingan dibaca, $n cocok kata kunci");
        } catch (FbException $e) {
            if ($e->auth()) throw new RuntimeException('Facebook: token tidak valid/kedaluwarsa (kode 190). Buat token baru dan isi FACEBOOK_ACCESS_TOKEN');
            $bad++; $L("  Facebook $pg gagal: " . $e->getMessage());
            if ($e->perm() && stripos($e->getMessage(), 'Public Content Access') !== false) $permHint = true;
            if ($e->limit()) { $stopped = 'kena batas laju Meta'; break; }
        }
    }
    $L('Facebook API: ' . count($pages) . " Halaman, $raw postingan mentah → " . count($by) . ' postingan cocok kata kunci project' . ($drop ? ", $drop dibuang (tidak memuat kata kunci)" : '') . ($out ? ", $out di luar periode" : '') . ($stopped !== '' ? " · berhenti: $stopped" : ''));
    if ($permHint) $L('  Facebook: Halaman publik orang lain butuh fitur "Page Public Content Access" (App Review Meta). Halaman yang Anda kelola bisa dibaca tanpa itu.');
    if ($bad && $bad >= count($pages) && !$by) throw new RuntimeException('Facebook: semua Halaman gagal dibaca (cek token, izin pages_read_engagement / Page Public Content Access, dan penulisan nama Halaman)');
    return array_values($by);
}
/** Komentar satu postingan Halaman (maks. FACEBOOK_COMMENT_LIMIT, bawaan 300). Mengembalikan ['comments'=>[...], 'stats'=>[...]]. */
function fb_comments(string $postId, string $postUrl, int $limit = 0): array {
    $limit = $limit ?: max(20, min(3000, (int)(env('FACEBOOK_COMMENT_LIMIT', '300') ?: 300)));
    $res = ['comments' => [], 'stats' => []]; $seen = []; $next = null; $complete = true;
    for ($i = 0; $i < 40 && count($res['comments']) < $limit; $i++) {
        $j = $next ? fb_call($next) : fb_call("$postId/comments", ['fields' => 'id,message,from{name},created_time,permalink_url', 'filter' => 'stream', 'order' => 'reverse_chronological', 'limit' => 100, 'summary' => 'true']);
        if (isset($j['summary']['total_count']) && !isset($res['stats']['total'])) $res['stats']['total'] = (int)$j['summary']['total_count'];
        foreach ((array)($j['data'] ?? []) as $c) {
            $id = (string)($c['id'] ?? ''); $text = trim((string)($c['message'] ?? ''));
            if ($id === '' || $text === '' || isset($seen[$id])) continue; if (count($res['comments']) >= $limit) { $complete = false; break; }
            $seen[$id] = 1; $u = trim((string)($c['from']['name'] ?? ''));
            $pl = (string)($c['permalink_url'] ?? ''); if (str_starts_with($pl, '/')) $pl = 'https://www.facebook.com' . $pl;
            $res['comments'][] = ['comment_id' => $id, 'username' => $u !== '' ? $u : 'pengguna', 'text' => $text, 'permalink' => $pl !== '' ? $pl : $postUrl];
        }
        $next = $j['paging']['next'] ?? null; if (!$next || empty($j['data'])) break;
    }
    if (isset($res['stats']['total'])) { $res['stats']['comments'] = $res['stats']['total']; unset($res['stats']['total']); }
    elseif ($complete && count($res['comments']) < $limit) $res['stats']['comments'] = count($res['comments']);
    return $res;
}
/** Kerjakan job komentar Facebook lewat API. Mengembalikan job yang TIDAK bisa dikerjakan API (ID tidak dikenal, izin ditolak, token bermasalah) supaya diserahkan ke crawler browser. */
function fb_run_group(array $jobs): array {
    $rest = []; $dead = false;
    foreach ($jobs as $j) {
        $id = fb_ready() && !$dead ? fb_post_id((string)$j['url']) : null;
        if ($id === null) { $rest[] = $j; continue; }
        try {
            $r = fb_comments($id, (string)$j['url']);
            comments_finish_job($j, $r['comments'] ? ['status' => 'success', 'comments' => $r['comments'], 'stats' => $r['stats']] : ['status' => 'no_comments', 'error' => 'Belum ada komentar pada postingan ini', 'stats' => $r['stats']]);
        } catch (FbException $e) {
            if ($e->auth() || $e->limit()) $dead = true; // sisa job pun akan gagal: serahkan ke browser
            if ($e->gone()) comments_finish_job($j, ['status' => 'error', 'error' => 'Postingan tidak ditemukan / sudah dihapus']);
            else $rest[] = $j;
        } catch (Throwable $e) { $rest[] = $j; }
    }
    return $rest;
}
