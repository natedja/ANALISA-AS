<?php
declare(strict_types=1);
require __DIR__ . '/../src/config.php';
foreach (['db','http','collectors','ai','pipeline','reports','demo','ing','projects','comments','topics','scheduler','social_crawl'] as $f) require __DIR__ . "/../src/$f.php";

/** Kirim JSON; dikompres gzip bila peramban mendukung (data project bisa ratusan KB). */
function json_send(string $j): void {
    header('Content-Type: application/json; charset=utf-8'); header('Vary: Accept-Encoding');
    if (strlen($j) > 1400 && function_exists('gzencode') && !ini_get('zlib.output_compression') && str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '')), 'gzip')) { $j = gzencode($j, 5); header('Content-Encoding: gzip'); }
    header('Content-Length: ' . strlen($j)); echo $j;
}
function out($d, int $code = 200): never { http_response_code($code); json_send((string)json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)); exit; }
function fail(string $m, int $code = 400): never { out(['detail' => $m], $code); }
/** Kirim respons sekarang, lanjutkan kerja berat di belakang layar (PHP-FPM). */
function respond_then($d): void {
    ignore_user_abort(true); set_time_limit(900);
    header('Connection: close'); json_send((string)json_encode($d, JSON_UNESCAPED_UNICODE));
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); else { while (ob_get_level()) ob_end_flush(); flush(); }
}
/** ?hours=12|24|72|168|336|720|0 (0 = semua). Mengembalikan batas waktu ISO. */
function since(int $default): string { $h = max(0, (int)($_GET['hours'] ?? $default)); return $h > 0 ? cutoff("-$h hour") : '0000'; }
/** Periode dari ?from=YYYY-MM-DD&to=YYYY-MM-DD (atau ?date= untuk satu hari), hari kalender WIB. null = tanpa periode (pakai ?hours=). */
function win_param(): ?array {
    $f = (string)($_GET['from'] ?? $_GET['date'] ?? ''); $t = (string)($_GET['to'] ?? $_GET['date'] ?? '');
    try { return make_window($f, $t); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 422); }
}
/* ---- Akun & peran ----
   admin = semua fitur + pengaturan + kelola pengguna.
   user  = memakai aplikasi (lihat, crawling, approval, laporan) dan HANYA boleh memilih sumber data yang diaktifkan.
   Login wajib memakai username. Administrator utama: username "admin" + ADMIN_PASSWORD di .env. */
const SRC_KEYS = ['src_rss','src_instagram','src_firecrawl','src_news','src_newsapi','src_trends','src_gpt','src_social','news_per_province','trends_per_province'];
function token(): string { return hash_hmac('sha256', 'analisaas-login', env('ADMIN_PASSWORD')); }
function sess_sig(array $u, int $exp): string { return hash_hmac('sha256', $u['id'] . '.' . $exp . '.' . substr((string)$u['password_hash'], -16), 'analisaas-session|' . env('ADMIN_PASSWORD')); }
function make_session(array $u): string { $exp = time() + 7 * 86400; return 'u.' . $u['id'] . '.' . $exp . '.' . sess_sig($u, $exp); }
function current_user(): ?array {
    static $c = false; if ($c !== false) return $c;
    $adm = ['id'=>0, 'username'=>'admin', 'name'=>'Administrator', 'role'=>'admin'];
    if (env('ADMIN_PASSWORD') === '') return $c = $adm;
    $ck = (string)($_COOKIE['ams'] ?? '');
    if (hash_equals(token(), $ck)) return $c = $adm;
    if (preg_match('~^u\.(\d+)\.(\d+)\.([0-9a-f]{64})$~', $ck, $mm) && (int)$mm[2] > time()) {
        $u = one('SELECT * FROM users WHERE id=? AND active=1', [$mm[1]]); // nonaktif / password diganti = sesi langsung tidak berlaku
        if ($u && hash_equals(sess_sig($u, (int)$mm[2]), $mm[3])) return $c = ['id'=>(int)$u['id'], 'username'=>$u['username'], 'name'=>$u['name'] ?: $u['username'], 'role'=>$u['role'], 'can_terms'=>(bool)($u['can_terms'] ?? 0), 'layout'=>$u['layout'] ?? null];
    }
    return $c = null;
}
function authed(): bool { return current_user() !== null; }
function is_admin(): bool { return (current_user()['role'] ?? '') === 'admin'; }
/** Administrator utama saja (username "admin" + ADMIN_PASSWORD). Tanpa ADMIN_PASSWORD aplikasi terbuka untuk siapa pun, jadi tidak ada yang dianggap administrator utama. */
function is_main_admin(): bool { return env('ADMIN_PASSWORD') !== '' && (current_user()['id'] ?? -1) === 0; }
/** Kelola kata kunci & hashtag project: administrator, atau user yang diberi izin. */
function can_manage_terms(): bool { return is_admin() || !empty(current_user()['can_terms']); }
/** Jawaban endpoint terms untuk yang bukan administrator: daftar dan riwayat "Link dihapus" (pulihkan/hapus link tetap khusus administrator) tidak dikirim. */
function terms_view(array $t): array { if (!is_admin()) { $t['excluded'] = []; $t['log'] = array_values(array_filter($t['log'], fn($r) => ($r['type'] ?? '') !== 'link')); } return $t; }
function user_layout_value($v): ?string { if ($v === null || $v === '') return null; if (!in_array($v, UI_LAYOUTS, true)) fail('Tampilan tidak dikenal', 422); return (string)$v; }
function vnc_enabled(): bool { return strtolower(env('TIKTOK_ENGINE', 'pydoll')) === 'pydoll'; }
/** Keadaan layar VNC TikTok untuk popup dashboard. Berisi kata sandi VNC: hanya untuk administrator utama. */
function tiktok_vnc_status(): array {
    $dir = env('TIKTOK_DATA_DIR') ?: DATA;
    $open = function (int $port): bool { if ($port <= 0) return false; $s = @fsockopen('127.0.0.1', $port, $en, $es, 0.4); if (!$s) return false; fclose($s); return true; };
    $svc = false; $fh = @fopen("$dir/tiktok_desktop.lock", 'r'); if ($fh) { $svc = !flock($fh, LOCK_SH | LOCK_NB); if (!$svc) flock($fh, LOCK_UN); fclose($fh); }
    $pf = env('TIKTOK_VNC_PASSFILE') ?: "$dir/tiktok_vnc.pass";
    return ['service' => $svc, 'vnc' => $open((int)env('TIKTOK_VNC_PORT', '5999')), 'novnc' => $open((int)env('TIKTOK_NOVNC_PORT', '6099')),
            'password' => is_readable($pf) ? trim((string)file_get_contents($pf)) : '', 'queue' => browser_queue_status()];
}

$m = $_SERVER['REQUEST_METHOD']; $r = trim((string)($_GET['r'] ?? ''), '/');
$body = json_decode((string)file_get_contents('php://input'), true) ?: [];
$N = $GLOBALS['DATA']['NAMES'];
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';

if ($r === 'login' && $m === 'POST') {
    $un = strtolower(trim((string)($body['username'] ?? ''))); $pw = (string)($body['password'] ?? '');
    $ck = ['expires'=>time() + 7 * 86400, 'path'=>'/', 'secure'=>$secure, 'httponly'=>true, 'samesite'=>'Strict'];
    if ($un === '') { sleep(1); fail('Username wajib diisi', 401); }
    if ($un === 'admin') { // administrator utama: username "admin" + ADMIN_PASSWORD (.env)
        if (!hash_equals(env('ADMIN_PASSWORD'), $pw)) { sleep(1); fail('Password salah', 401); }
        setcookie('ams', token(), $ck); out(['ok'=>true, 'role'=>'admin']);
    }
    $u = one('SELECT * FROM users WHERE username=? AND active=1', [$un]);
    if (!$u || !password_verify($pw, (string)$u['password_hash'])) { sleep(1); fail('Username atau password salah', 401); }
    x('UPDATE users SET last_login=? WHERE id=?', [now_utc(), $u['id']]);
    setcookie('ams', make_session($u), $ck); out(['ok'=>true, 'role'=>$u['role']]);
}
if ($r === 'logout') { setcookie('ams', '', ['expires'=>1, 'path'=>'/']); out(['ok'=>true]); }
if (!authed()) fail('login', 401);
if ($r === 'vnc/auth' || $r === 'vnc/status') { // layar VNC TikTok: HANYA administrator utama, diperiksa di server. vnc/auth dipakai Nginx (auth_request) untuk setiap permintaan ke /tiktok-vnc/
    header('Cache-Control: no-store');
    if (!is_main_admin() || !vnc_enabled()) fail('Hanya administrator utama yang boleh membuka layar VNC', 403);
    if ($r === 'vnc/status') out(tiktok_vnc_status());
    $o = (string)($_SERVER['HTTP_X_ORIGINAL_ORIGIN'] ?? ''); // tolak sambungan WebSocket yang berasal dari situs lain (termasuk subdomain lain)
    if ($o !== '' && strcasecmp((string)parse_url($o, PHP_URL_HOST), preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? ''))) !== 0) fail('Asal permintaan tidak diizinkan', 403);
    http_response_code(204); exit;
}
$secretsOk = env('ADMIN_PASSWORD') === '' || is_main_admin(); // API key, token & uji koneksi: hanya administrator utama (tanpa ADMIN_PASSWORD = tidak ada login, semua boleh)
if (preg_match('~^(keys$|connections/)~', $r) && !$secretsOk) fail('Hanya administrator utama yang boleh melihat/mengubah API key dan token', 403);
if (preg_match('~^projects/[a-z0-9-]+/delete$~', $r) && !$secretsOk) fail('Hanya administrator utama yang boleh menghapus project', 403);
if (!is_admin()) { // peran user: hanya boleh memakai aplikasi + memilih sumber aktif. Semua selain itu ditolak SERVER (bukan hanya disembunyikan di layar).
    $deny = preg_match('~^(users(/|$)|keys$|ui$|demo(/|$)|connections/|schedule$)~', $r)
        || preg_match('~^projects/[a-z0-9-]+/(retag|exclude)$~', $r) // exclude = hapus/pulihkan link tidak relevan
        || (preg_match('~^projects/[a-z0-9-]+/terms$~', $r) && !can_manage_terms()) // kelola kata kunci & hashtag project: administrator atau user berizin
        || preg_match('~^projects/requests/\d+/(approve|reject)$~', $r)
        || ($r === 'settings' && $m === 'PUT' && array_diff(array_keys($body), SRC_KEYS));
    if ($deny) fail('Hanya administrator yang boleh melakukan ini', 403);
}

try {
    if ($r === 'meta') {
        $c = connections();
        out(['me'=>current_user() + ['main'=>is_main_admin()],'ui'=>['layout'=>(current_user()['layout'] ?? null) ?: ui_layout_default(), 'default'=>ui_layout_default()],'secrets'=>$secretsOk,'vnc'=>is_main_admin() && vnc_enabled(),'provinces'=>$N,'connections'=>$c,'live'=>(bool)array_filter($c, fn($x) => $x['ok'] && in_array($x['id'], ['openai','gemini','news','newsapi','serpapi'], true)),'ai'=>ai_has_key(),'ai_label'=>ai_label(),'summary_ai'=>summary_ai_info(),'running'=>is_running(),'summary_missing'=>summary_missing_count(),'summary_fallback'=>(int)one("SELECT COUNT(*) n FROM issues WHERE demo=0 AND summary_status='fallback'")['n'],
             'demo'=>(bool)one('SELECT id FROM issues WHERE demo=1 LIMIT 1'),'settings'=>settings(),'pending'=>one("SELECT COUNT(*) n FROM sources WHERE status='pending' AND origin NOT IN (" . in_marks(SOCIAL) . ')', SOCIAL)['n'],'pending_social'=>one("SELECT COUNT(*) n FROM sources WHERE status='pending' AND origin IN (" . in_marks(SOCIAL) . ')', SOCIAL)['n'],'last_run'=>one('SELECT * FROM runs ORDER BY id DESC LIMIT 1')]);
    }
    if ($r === 'map') {
        $counts = []; $win = win_param();
        // isu lintas provinsi dihitung di tiap provinsi asal tautannya
        foreach (q('SELECT ps.province, COUNT(DISTINCT i.id) n, MAX(i.score) top FROM issues i JOIN issue_sources px ON px.issue_id=i.id JOIN sources ps ON ps.id=px.source_id WHERE ' . EVENT_AT . '>=?' . ($win ? ' AND ' . EVENT_AT . '<=?' : '') . ' GROUP BY ps.province', $win ? [$win['from_iso'], $win['to_iso']] : [since(168)]) as $x) $counts[$x['province']] = ['issues'=>$x['n'],'top'=>$x['top']];
        $pend = []; foreach (q("SELECT province, COUNT(*) n FROM sources WHERE status='pending' GROUP BY province") as $x) $pend[$x['province']] = $x['n'];
        foreach ($counts as $k => &$v) $v['pending'] = $pend[$k] ?? 0; unset($v);
        out(['counts'=>(object)$counts, 'pending'=>(object)$pend]);
    }
    if ($r === 'stats') {
        $iss = q("SELECT i.category, COALESCE(i.sentiment,'netral') sentiment FROM issues i WHERE " . EVENT_AT . '>=?', [cutoff('-1 day')]); $cats = []; $sent = ['positif'=>0, 'netral'=>0, 'negatif'=>0];
        foreach ($iss as $i) { $cats[$i['category']] = ($cats[$i['category']] ?? 0) + 1; $sent[$i['sentiment']] = ($sent[$i['sentiment']] ?? 0) + 1; } arsort($cats);
        $sm = in_marks(SOCIAL); $t24 = 'COALESCE(published_at,fetched_at)>=?';
        $soc = one("SELECT COUNT(*) n, SUM(status='pending') p FROM sources WHERE origin IN ($sm) AND $t24", [...SOCIAL, cutoff('-1 day')]);
        out(['pending'=>one("SELECT COUNT(*) n FROM sources WHERE status='pending' AND origin NOT IN ($sm)", SOCIAL)['n'],'verified_today'=>count($iss),'sentiment'=>$sent,
             'covered'=>one("SELECT COUNT(DISTINCT province) n FROM sources WHERE province!='Nasional' AND $t24", [cutoff('-1 day')])['n'],'social_captured'=>(int)$soc['n'],'social_pending'=>(int)$soc['p'],
             'categories'=>array_map(null, array_keys(array_slice($cats, 0, 6, true)), array_values(array_slice($cats, 0, 6, true)))]);
    }
    if ($r === 'sources' && $m === 'GET') {
        $w = ['1=1']; $a = [];
        foreach (['status','province','origin','session'] as $c) if (($_GET[$c] ?? '') !== '') { $w[] = "$c=?"; $a[] = $_GET[$c]; }
        $ch = $_GET['channel'] ?? '';
        if ($ch === 'social' || $ch === 'online') { $w[] = 'origin ' . ($ch === 'online' ? 'NOT ' : '') . 'IN (' . in_marks(SOCIAL) . ')'; array_push($a, ...SOCIAL); }
        if ($win = win_param()) { $w[] = 'COALESCE(published_at,fetched_at)>=? AND COALESCE(published_at,fetched_at)<=?'; array_push($a, $win['from_iso'], $win['to_iso']); }
        elseif ((int)($_GET['hours'] ?? 0) > 0) { $w[] = 'COALESCE(published_at,fetched_at)>=?'; $a[] = since(0); }
        if (($_GET['q'] ?? '') !== '') { $w[] = '(title LIKE ? OR media LIKE ?)'; $a[] = '%' . $_GET['q'] . '%'; $a[] = '%' . $_GET['q'] . '%'; }
        out(q('SELECT * FROM sources WHERE ' . implode(' AND ', $w) . ' ORDER BY score DESC, id DESC LIMIT ' . min(500, (int)($_GET['limit'] ?? 300)), $a));
    }
    if (preg_match('~^sources/(\d+)$~', $r, $mm) && $m === 'PATCH') {
        if (isset($body['province']) && in_array($body['province'], array_merge($N, ['Nasional']), true)) x('UPDATE sources SET province=? WHERE id=?', [$body['province'], $mm[1]]);
        if (isset($body['category']) && in_array($body['category'], CATS, true)) x('UPDATE sources SET category=? WHERE id=?', [$body['category'], $mm[1]]);
        if (isset($body['sentiment']) && in_array($body['sentiment'], ['positif', 'netral', 'negatif'], true)) { // koreksi manual dari dashboard project; sentimen isu terkait dihitung ulang
            x('UPDATE sources SET sentiment=? WHERE id=?', [$body['sentiment'], $mm[1]]);
            foreach (q('SELECT issue_id FROM issue_sources WHERE source_id=?', [$mm[1]]) as $ri) refresh_issue((int)$ri['issue_id'], null, false);
        }
        out(['ok'=>true]);
    }
    if ($r === 'sources/reject' && $m === 'POST') { // pending atau sudah disetujui -> ditolak (yang sudah disetujui dilepas dari isunya)
        $ids = array_values(array_unique(array_map('intval', $body['ids'] ?? []))); $done = []; $skip = 0;
        foreach (array_chunk($ids, 400) as $ch) foreach (q('SELECT id, status FROM sources WHERE id IN (' . in_marks($ch) . ')', $ch) as $x) { if ($x['status'] === 'rejected') $skip++; else $done[] = (int)$x['id']; }
        if ($done) { sources_detach($done); foreach (array_chunk($done, 400) as $ch) x("UPDATE sources SET status='rejected' WHERE id IN (" . in_marks($ch) . ')', $ch); }
        out(['rejected'=>count($done), 'skipped'=>$skip]);
    }
    if ($r === 'sources/delete' && $m === 'POST') { // hapus permanen (administrator)
        if (!is_admin()) fail('Hanya administrator yang boleh menghapus sumber', 403);
        out(['deleted'=>sources_delete((array)($body['ids'] ?? []))]);
    }
    if ($r === 'sources/approve' && $m === 'POST') {
        $ids = array_values(array_unique(array_map('intval', $body['ids'] ?? []))); $rows = []; // pending atau yang sebelumnya ditolak; yang sudah disetujui dilewati
        foreach (array_chunk($ids, 400) as $ch) $rows = array_merge($rows, q("SELECT * FROM sources WHERE status IN ('pending','rejected') AND id IN (" . in_marks($ch) . ')', $ch));
        if (!$rows) fail('Semua sumber terpilih sudah disetujui');
        $skipApproved = count($ids) - count($rows);
        $made = approve_sources($rows, (current_user()['id'] ?? 0) === 0 ? 'Admin' : current_user()['name'], !empty($body['merge']), (string)($body['title'] ?? ''));
        respond_then(['issues'=>$made, 'approved'=>count($rows), 'skipped'=>$skipApproved]);
        foreach ($made as $iid) summarize_issue($iid); // isu baru dibuatkan ringkasan; isu yang sudah punya (atau kembar dengan yang punya) tinggal dipakai
        backfill_summaries(60, 600); // sekalian lengkapi isu lama yang ringkasannya kosong / error
        exit;
    }
    if ($r === 'issues' && $m === 'GET') {
        $win = win_param(); $w = [EVENT_AT . '>=?']; $a = [$win ? $win['from_iso'] : since(168)]; if ($win) { $w[] = EVENT_AT . '<=?'; $a[] = $win['to_iso']; } $prov = (string)($_GET['province'] ?? ''); $pa = [];
        if ($prov !== '') { $w[] = 'EXISTS (SELECT 1 FROM issue_sources px JOIN sources ps ON ps.id=px.source_id WHERE px.issue_id=i.id AND ps.province=?)'; $a[] = $prov; $pa[] = $prov; } // isu lintas provinsi muncul di tiap provinsi, hanya dengan tautan provinsi itu
        if (($_GET['category'] ?? '') !== '') { $w[] = 'i.category=?'; $a[] = $_GET['category']; }
        if (in_array($_GET['sentiment'] ?? '', ['positif', 'netral', 'negatif'], true)) { $w[] = "COALESCE(i.sentiment,'netral')=?"; $a[] = $_GET['sentiment']; }
        if (($_GET['q'] ?? '') !== '') { $w[] = 'i.title LIKE ?'; $a[] = '%' . $_GET['q'] . '%'; }
        out(q("SELECT i.*, COALESCE(i.sentiment,'netral') sentiment, (SELECT COUNT(*) FROM issue_sources s JOIN sources ss ON ss.id=s.source_id WHERE s.issue_id=i.id" . ($prov !== '' ? ' AND ss.province=?' : '') . ") n_sources,
            (SELECT GROUP_CONCAT(DISTINCT ss2.province) FROM issue_sources s2 JOIN sources ss2 ON ss2.id=s2.source_id WHERE s2.issue_id=i.id) provs FROM issues i WHERE " . implode(' AND ', $w) . ' ORDER BY i.score DESC LIMIT ' . min(500, (int)($_GET['limit'] ?? 200)), [...$pa, ...$a]));
    }
    if (preg_match('~^issues/(\d+)$~', $r, $mm)) {
        $id = (int)$mm[1];
        if ($m === 'GET') { $i = one('SELECT * FROM issues WHERE id=?', [$id]) ?? fail('Tidak ditemukan', 404); $pf = (string)($_GET['province'] ?? '');
            $all = q('SELECT s.* FROM sources s JOIN issue_sources x ON x.source_id=s.id WHERE x.issue_id=? ORDER BY s.score DESC', [$id]);
            $i['provs'] = array_values(array_unique(array_column($all, 'province'))); $i['n_all'] = count($all); $i['sentiment'] = $i['sentiment'] ?: 'netral';
            $i['sources'] = $pf === '' ? $all : array_values(array_filter($all, fn($s) => $s['province'] === $pf)); out($i); }
        if ($m === 'DELETE') { x("UPDATE sources SET status='pending' WHERE id IN (SELECT source_id FROM issue_sources WHERE issue_id=?)", [$id]); x('DELETE FROM issue_sources WHERE issue_id=?', [$id]); x('DELETE FROM issues WHERE id=?', [$id]); out(['ok'=>true]); }
    }
    if (preg_match('~^issues/(\d+)/summarize$~', $r, $mm) && $m === 'POST') {
        $iss = one('SELECT id FROM issues WHERE id=?', [$mm[1]]) ?? fail('Isu tidak ditemukan', 404);
        x("UPDATE issues SET summary_status='pending', summary_err=NULL WHERE id=?", [$iss['id']]); // status diset SEKARANG, sebelum respons, supaya layar langsung menampilkan "sedang dibuat" dan polling berjalan
        respond_then(['ok'=>true, 'status'=>'pending']); summarize_issue((int)$iss['id'], true); exit;
    }
    if (preg_match('~^issues/(\d+)/send-ing$~', $r, $mm) && $m === 'POST') { // tombol "Send proses": kirim ringkasan isu ke ING Studio Ai
        try { out(send_to_ing((int)$mm[1])); } catch (RuntimeException $e) { fail($e->getMessage(), 422); }
    }
    if ($r === 'summaries/backfill' && $m === 'POST') { // lengkapi semua ringkasan yang kosong / error (isu kembar cukup disalin); $body['fallback'] ikut mengulang ringkasan sementara
        $fb = !empty($body['fallback']); $n = summary_missing_count($fb);
        if ($n === 0) out(['queued'=>0, 'busy'=>false]);
        if (is_file(DATA . '/summary.lock') && ($lk = @fopen(DATA . '/summary.lock', 'c')) && !flock($lk, LOCK_EX | LOCK_NB)) out(['queued'=>0, 'busy'=>true]);
        if (!empty($lk)) { flock($lk, LOCK_UN); fclose($lk); }
        respond_then(['queued'=>$n, 'busy'=>false]); backfill_summaries(500, 800, $fb); exit;
    }
    if ($r === 'run' && $m === 'POST') {
        if (is_running()) fail('Crawling sedang berjalan', 409);
        // channel: all (Overview; sosialnya memakai daftar default wilayah) | online (Sumber Data > Media Online) | social (Sumber Data > Media Sosial; query WAJIB). from/to = periode (hari WIB); query = hashtag/kata kunci (hanya social).
        $ch = in_array($body['channel'] ?? 'all', ['all', 'online', 'social'], true) ? $body['channel'] : 'all';
        try { $win = make_window($body['from'] ?? null, $body['to'] ?? null); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 422); }
        $terms = null; $qs = trim((string)($body['query'] ?? ''));
        if ($ch === 'social' && $qs === '') fail('Isi hashtag (#contoh) atau kata kunci terlebih dahulu: pencarian media sosial wajib memakai hashtag/kata kunci manual', 422);
        if ($qs !== '') {
            if ($ch !== 'social') fail('Pencarian hashtag/kata kunci hanya untuk media sosial', 422);
            $terms = parse_terms($qs); if (!$terms['tags'] && !$terms['keywords']) fail('Isi hashtag (#contoh) atau kata kunci minimal 2 huruf', 422);
        }
        respond_then(['started'=>true, 'channel'=>$ch, 'from'=>$win['from_d'] ?? null, 'to'=>$win['to_d'] ?? null, 'query'=>$terms ? terms_label($terms) : null]);
        run_pipeline($body['session'] ?? null, 'manual', !empty($body['force']), ['channel'=>$ch, 'win'=>$win, 'terms'=>$terms, 'default_social'=>$ch === 'all']); exit;
    }
    if ($r === 'projects' && $m === 'GET') out(array_values(array_map(fn($p) => ['slug' => $p['slug'], 'name' => $p['name'], 'subjects' => array_map(fn($s) => $s['label'], $p['subjects']), 'map' => (object)array_map(fn($s) => $s['label'], $p['subjects'])], projects())));
    if ($r === 'projects' && $m === 'POST') { // user mengajukan project; admin langsung disetujui, user menunggu persetujuan admin
        try { $by = current_user()['username']; $id = project_request_add((string)($body['name'] ?? ''), $body['keywords'] ?? '', $by); if (is_admin()) project_request_decide($id, true, $by); out(['id' => $id, 'approved' => is_admin()]); }
        catch (InvalidArgumentException | RuntimeException $e) { fail($e->getMessage(), 422); }
    }
    if ($r === 'projects/requests' && $m === 'GET') out(is_admin() ? q('SELECT * FROM project_requests ORDER BY id DESC LIMIT 100') : q('SELECT * FROM project_requests WHERE requested_by=? ORDER BY id DESC LIMIT 100', [current_user()['username']]));
    if (preg_match('~^projects/requests/(\d+)/(approve|reject)$~', $r, $mm) && $m === 'POST') {
        try { project_request_decide((int)$mm[1], $mm[2] === 'approve', current_user()['username']); out(['ok' => true]); } catch (RuntimeException $e) { fail($e->getMessage(), 422); }
    }
    if (preg_match('~^projects/([a-z0-9-]+)(?:/(retag|run|terms|exclude|comments|topic|delete))?$~', $r, $mm)) {
        if (!isset(projects()[$mm[1]])) fail('Project tidak ditemukan', 404);
        if (($mm[2] ?? '') === 'delete') { // hapus project (khusus administrator utama): {mode: 'keep'|'delete', confirm: slug}
            if ($m !== 'POST') fail('Metode tidak didukung', 405);
            if ((string)($body['confirm'] ?? '') !== $mm[1]) fail('Ketik nama project (slug) persis untuk konfirmasi', 422);
            try { out(project_remove($mm[1], (string)($body['mode'] ?? ''), (string)(current_user()['username'] ?? ''))); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 422); } catch (RuntimeException $e) { fail($e->getMessage(), 500); }
        }
        if (($mm[2] ?? '') === 'comments') { // komentar Instagram project: GET = komentar + status antrian; POST {ids:[id sumber]} = crawl komentar postingan terpilih; POST {resume:true} = lanjutkan antrian
            if ($m === 'GET') out(project_comments($mm[1], (int)($_GET['hours'] ?? 720)));
            if ($m !== 'POST') fail('Metode tidak didukung', 405);
            if (isset($body['sentiment_of'])) { // koreksi manual sentimen komentar: {sentiment_of: id komentar, value: positif|netral|negatif|null (null = otomatis)}
                try { comments_set_sentiment($mm[1], (int)$body['sentiment_of'], isset($body['value']) ? (string)$body['value'] : null); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 422); }
                out(['ok' => true]);
            }
            if (!empty($body['classify'])) { comments_schema(); respond_then(['started' => ai_has_key()]); comments_ai_classify(90, $mm[1]); exit; } // klasifikasi sentimen komentar oleh AI di belakang layar
            $res = ['queued' => 0, 'skipped' => 0, 'invalid' => 0];
            if (empty($body['resume'])) { try { $res = comments_enqueue($mm[1], (array)($body['ids'] ?? []), (string)current_user()['username']); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 422); } }
            else comments_schema();
            respond_then($res + ['started' => comments_can_spawn(), 'note' => comments_can_spawn() ? '' : 'Antrian dikerjakan cron (php cron.php comments)']);
            comments_work(); exit; // di belakang layar; bila pekerja lain sedang berjalan, postingan baru ikut dikerjakan pekerja itu
        }
        if (($mm[2] ?? '') === 'topic') { // rangkuman isu (Top Isu): POST {topic, ids:[id sumber pada isu itu], force?} = apa yang terjadi, dampak, rekomendasi mitigasi (AI, di-cache per kumpulan sumber)
            if ($m !== 'POST') fail('Metode tidak didukung', 405);
            set_time_limit(180);
            try { out(['ok' => true] + project_topic_summary($mm[1], (string)($body['topic'] ?? ''), (array)($body['ids'] ?? []), !empty($body['force']))); }
            catch (InvalidArgumentException $e) { fail($e->getMessage(), 422); }
        }
        if (($mm[2] ?? '') === 'exclude') { // hapus link tidak relevan dari project (khusus administrator): POST {id} = hapus, POST {id, restore:true} = pulihkan
            if (!is_admin()) fail('Hanya administrator yang boleh melakukan ini', 403);
            if ($m !== 'POST') fail('Metode tidak didukung', 405);
            try { if (isset($body['ids']) && is_array($body['ids']) && empty($body['restore'])) out(project_links_exclude($mm[1], $body['ids'], (string)current_user()['username'])); // hapus banyak sekaligus
                  out(project_link_exclude($mm[1], (int)($body['id'] ?? 0), (string)current_user()['username'], !empty($body['restore']))); }
            catch (InvalidArgumentException $e) { fail($e->getMessage(), 422); }
        }
        if (($mm[2] ?? '') === 'terms') { // kelola kata kunci & hashtag project (khusus administrator): GET = daftar + log perubahan, POST {action:add|remove, subject, type:keyword|hashtag, value}
            if (!can_manage_terms()) fail('Anda belum diberi izin mengubah kata kunci dan hashtag', 403);
            if ($m === 'GET') out(terms_view(project_terms($mm[1])));
            if ($m !== 'POST') fail('Metode tidak didukung', 405);
            if (is_running()) fail('Crawling sedang berjalan. Ubah kata kunci/hashtag setelah crawling selesai.', 409);
            try { out(terms_view(project_term_change($mm[1], (string)($body['subject'] ?? ''), (string)($body['action'] ?? ''), (string)($body['type'] ?? ''), (string)($body['value'] ?? ''), (string)current_user()['username']))); }
            catch (InvalidArgumentException $e) { fail($e->getMessage(), 422); }
            catch (RuntimeException $e) { fail($e->getMessage(), 500); }
        }
        if (($mm[2] ?? '') === 'run' && $m === 'POST') { // tombol "Run" di dashboard project: crawling kata kunci + hashtag terbaru project ini (media online + sosial), hasil langsung terverifikasi
            if (is_running()) fail('Crawling sedang berjalan', 409);
            try { $win = make_window($body['from'] ?? null, $body['to'] ?? null); } catch (InvalidArgumentException $e) { fail($e->getMessage(), 422); } // from/to = rentang waktu dashboard (hari WIB); kosong = berita terbaru
            respond_then(['started'=>true, 'project'=>$mm[1], 'from'=>$win['from_d'] ?? null, 'to'=>$win['to_d'] ?? null]);
            run_pipeline(null, 'manual', true, ['project'=>$mm[1], 'win'=>$win]);
            backfill_summaries(40, 300); // ringkasan isu baru (dibatasi waktu; sisanya lewat "Lengkapi ringkasan" / cron report)
            exit;
        }
        if (($mm[2] ?? '') === 'retag' && $m === 'POST') out(['tagged' => project_tag_new(true)]);
        if ($m === 'GET') out(project_data($mm[1], (int)($_GET['hours'] ?? 720)));
    }
    if ($r === 'ui' && $m === 'PUT') { // tampilan bawaan: hanya administrator utama
        if (!is_main_admin()) fail('Hanya administrator utama yang boleh mengatur tampilan', 403);
        $v = user_layout_value($body['layout'] ?? null) ?? fail('Pilih tampilan', 422); ui_layout_save($v); out(['layout' => $v]);
    }
    if ($r === 'users' && $m === 'GET') out(q('SELECT id,username,name,role,active,created_at,last_login,layout,can_terms FROM users ORDER BY id'));
    if ($r === 'users' && $m === 'POST') {
        $un = strtolower(trim((string)($body['username'] ?? ''))); $pw = (string)($body['password'] ?? ''); $role = (string)($body['role'] ?? 'user'); $nm = trim((string)($body['name'] ?? ''));
        if (!preg_match('~^[a-z0-9._-]{3,32}$~', $un)) fail('Username 3–32 karakter: huruf kecil, angka, titik, strip, atau garis bawah', 422);
        if ($un === 'admin') fail('Username "admin" dipakai administrator utama', 422);
        if (!in_array($role, ['admin', 'user'], true)) fail('Peran harus admin atau user', 422);
        if (strlen($pw) < 8) fail('Password minimal 8 karakter', 422);
        if (one('SELECT id FROM users WHERE username=?', [$un])) fail('Username sudah dipakai', 409);
        $lay = user_layout_value($body['layout'] ?? null);
        if ($lay !== null && !is_main_admin()) fail('Hanya administrator utama yang boleh mengatur tampilan', 403);
        out(['id'=>x('INSERT INTO users(username,name,role,password_hash,active,created_at,layout,can_terms) VALUES(?,?,?,?,1,?,?,?)', [$un, mb_substr($nm !== '' ? $nm : $un, 0, 60), $role, password_hash($pw, PASSWORD_DEFAULT), now_utc(), $lay, !empty($body['can_terms']) ? 1 : 0])]);
    }
    if (preg_match('~^users/(\d+)$~', $r, $mm)) {
        $uid = (int)$mm[1]; $tu = one('SELECT * FROM users WHERE id=?', [$uid]) ?? fail('Pengguna tidak ditemukan', 404); $self = $uid === (int)current_user()['id'];
        if ($m === 'DELETE') { if ($self) fail('Tidak bisa menghapus akun sendiri', 422); x('DELETE FROM users WHERE id=?', [$uid]); out(['ok'=>true]); }
        if ($m === 'PATCH') {
            if (array_key_exists('layout', $body)) { if (!is_main_admin()) fail('Hanya administrator utama yang boleh mengatur tampilan', 403); x('UPDATE users SET layout=? WHERE id=?', [user_layout_value($body['layout']), $uid]); unset($body['layout']); }
            if (array_key_exists('can_terms', $body)) x('UPDATE users SET can_terms=? WHERE id=?', [$body['can_terms'] ? 1 : 0, $uid]);
            if (isset($body['role'])) { if (!in_array($body['role'], ['admin', 'user'], true)) fail('Peran harus admin atau user', 422); if ($self && $body['role'] !== 'admin') fail('Tidak bisa menurunkan peran akun sendiri', 422); x('UPDATE users SET role=? WHERE id=?', [$body['role'], $uid]); }
            if (isset($body['active'])) { if ($self && !$body['active']) fail('Tidak bisa menonaktifkan akun sendiri', 422); x('UPDATE users SET active=? WHERE id=?', [$body['active'] ? 1 : 0, $uid]); }
            if (isset($body['name'])) x('UPDATE users SET name=? WHERE id=?', [mb_substr(trim((string)$body['name']), 0, 60) ?: $tu['username'], $uid]);
            if (isset($body['password']) && $body['password'] !== '') { if (strlen((string)$body['password']) < 8) fail('Password minimal 8 karakter', 422); x('UPDATE users SET password_hash=? WHERE id=?', [password_hash((string)$body['password'], PASSWORD_DEFAULT), $uid]); }
            out(['ok'=>true]);
        }
    }
    if ($r === 'runs') out(q('SELECT * FROM runs ORDER BY id DESC LIMIT 10'));
    if ($r === 'schedule' && $m === 'GET') out(sched_status());
    if ($r === 'settings' && $m === 'PUT') {
        foreach (['project_schedule', 'comment_schedule'] as $k) if (array_key_exists($k, $body)) $body[$k] = sched_clean($k, $body[$k]);
        out(save_settings($body));
    }
    if ($r === 'keys' && $m === 'GET') out(['keys'=>env_status(), 'protected'=>env('ADMIN_PASSWORD') !== '']);
    if ($r === 'keys' && $m === 'PUT') {
        $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
        if (env('ADMIN_PASSWORD') === '' && !$local) fail('Isi ADMIN_PASSWORD di file .env dulu sebelum mengubah API key lewat web (supaya orang lain tidak bisa mengubahnya).', 403);
        $kv = [];
        foreach ((array)($body['values'] ?? []) as $k => $v) if (isset(ENV_MANAGED[$k]) && trim((string)$v) !== '') $kv[$k] = trim((string)$v);
        foreach ((array)($body['clear'] ?? []) as $k) if (isset(ENV_MANAGED[$k])) $kv[$k] = '';
        if (isset($kv['AI_PROVIDER']) && !in_array($kv['AI_PROVIDER'], ['auto', 'openai', 'gemini', ''], true)) fail('AI_PROVIDER harus auto, openai atau gemini');
        if (!empty($kv['REPORT_WEBHOOK_URL']) && !preg_match('~^https?://~', $kv['REPORT_WEBHOOK_URL'])) fail('Webhook harus berupa URL http(s)');
        if (!$kv) fail('Tidak ada perubahan');
        try { env_write($kv); } catch (RuntimeException $e) { fail($e->getMessage(), 500); }
        ai_refresh(); // key berubah: daftar model & catatan model bermasalah diambil ulang
        out(['saved'=>array_keys($kv)]);
    }
    if (preg_match('~^connections/(\w+)/test$~', $r, $mm) && $m === 'POST') {
        $cid = $mm[1];
        $t = match ($cid) {
            'openai' => http('GET', openai_base() . '/models', ['headers'=>['Authorization: Bearer ' . env('OPENAI_API_KEY')]]),
            'gemini' => http('GET', gemini_base() . '/models?pageSize=1', ['headers'=>['x-goog-api-key: ' . env('GEMINI_API_KEY')]]),
            'news' => http('GET', 'https://gnews.io/api/v4/top-headlines?' . http_build_query(['lang'=>'id','country'=>'id','max'=>1,'apikey'=>env('GNEWS_API_KEY')])),
            'newsapi' => http('GET', 'https://newsapi.org/v2/top-headlines?country=id&pageSize=1', ['headers'=>['X-Api-Key: ' . env('NEWSAPI_KEY')]]),
            'serpapi' => http('GET', 'https://serpapi.com/account?' . http_build_query(['api_key'=>env('SERPAPI_KEY')])),
            'firecrawl' => http('POST', 'https://api.firecrawl.dev/v1/scrape', ['headers'=>['Authorization: Bearer ' . env('FIRECRAWL_API_KEY')], 'json'=>['url'=>'https://example.com','formats'=>['markdown']], 'timeout'=>40]),
            'telegram' => http('GET', 'https://api.telegram.org/bot' . env('TELEGRAM_BOT_TOKEN') . '/getMe'),
            'ingstudio' => ing_ping(),
            'instagram' => ig_ping(),
            'youtube' => yt_ping(),
            'threads' => th_ping(),
            'facebook' => fb_ping(),
            'rss' => null, default => [200, '', ''],
        };
        if ($cid === 'rss') { $f = check_feeds(); $n = count(array_filter($f, fn($x) => $x['ok'])); out(['ok'=>$n > 0, 'detail'=>"$n/" . count($f) . ' feed aktif', 'feeds'=>$f]); }
        $jb = json_decode((string)($t[1] ?? ''), true); $who = is_array($jb) ? (string)($jb['username'] ?? $jb['name'] ?? '') : ''; $em = is_array($jb) && is_array($jb['error'] ?? null) ? (string)($jb['error']['message'] ?? '') : '';
        out(['ok'=>ok_status($t), 'detail'=>$t[0] ? 'HTTP ' . $t[0] . ($who !== '' && ok_status($t) ? ' · akun @' . ltrim($who, '@') : '') . ($em !== '' && !ok_status($t) ? ' · ' . mb_substr($em, 0, 160) : '') : ('Gagal: ' . $t[2])]);
    }
    if ($r === 'reports' && $m === 'GET') out(q('SELECT id,session,tanggal,mode,n_issues,created_at FROM reports ORDER BY id DESC LIMIT 60'));
    if ($r === 'reports/generate' && $m === 'POST') out(['id'=>generate_report($body['session'] ?? current_session(), $body['mode'] ?? null, !empty($body['send']))]);
    if (preg_match('~^reports/(\d+)(/download)?$~', $r, $mm)) {
        $rep = one('SELECT * FROM reports WHERE id=?', [$mm[1]]) ?? fail('Tidak ditemukan', 404);
        if (empty($mm[2])) out($rep);
        $name = 'laporan-analisaas-' . str_replace(' ', '-', $rep['tanggal']) . '-' . $rep['session']; $fmt = $_GET['fmt'] ?? 'html';
        if ($fmt === 'docx') { header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document'); header("Content-Disposition: attachment; filename=\"$name.docx\""); echo to_docx($rep['konten']); exit; }
        if ($fmt === 'md') { header('Content-Type: text/markdown; charset=utf-8'); header("Content-Disposition: attachment; filename=\"$name.md\""); echo $rep['konten']; exit; }
        header('Content-Type: text/html; charset=utf-8'); echo print_page($rep['konten']); exit;
    }
    if ($r === 'demo/seed' && $m === 'POST') out(['added'=>demo_seed()]);
    if ($r === 'demo' && $m === 'DELETE') { demo_clear(); out(['ok'=>true]); }
    fail('Endpoint tidak dikenal: ' . $r, 404);
} catch (Throwable $e) { fail('Kesalahan server: ' . $e->getMessage(), 500); }
