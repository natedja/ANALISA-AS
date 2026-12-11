<?php
/** KOMENTAR INSTAGRAM, THREADS, FACEBOOK, TIKTOK & X PER PROJECT — pengguna memilih postingan Instagram, Threads, Facebook, atau TikTok di dashboard project, komentarnya di-crawl di belakang layar,
 *  lalu tampil sebagai wordcloud + daftar komentar.
 *  Alur: comments_enqueue() menaruh postingan di antrian (tabel comment_jobs) → comments_work() menjalankan tools/instagram_comments.py
 *  (Playwright + Chromium headless, adaptasi notebook "Crawler_Comments") dan menyimpan hasil per postingan ke source_comments.
 *  Pekerja dijalankan langsung setelah permintaan web (bila proc_open tersedia) dan/atau lewat cron: php cron.php comments.
 *  Komentar melekat pada sumber (postingan), jadi otomatis terlihat di semua project yang memuat postingan itu. */
require_once __DIR__ . '/youtube.php'; // YouTube: komentar lewat Data API v3 (tanpa browser)
require_once __DIR__ . '/threads.php'; // Threads: pencarian + balasan lewat Threads API (cadangan: browser)
require_once __DIR__ . '/facebook.php'; // Facebook: postingan Halaman + komentar lewat Graph API (cadangan: browser)
const COMMENTS_MAX_PER_REQUEST = 500; // maks. postingan per sekali kirim (dashboard mengirim berkelompok)
const COMMENTS_MAX_QUEUE = 3000;      // maks. postingan menunggu di antrian (semua project)
const COMMENTS_BATCH = 10;            // postingan per satu kali menjalankan browser
const COMMENTS_MAX_ATTEMPTS = 2;      // percobaan per postingan bila pekerja mati di tengah jalan

function comments_schema(): void {
    static $done = false; if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS source_comments(id INTEGER PRIMARY KEY, source_id INTEGER NOT NULL, comment_id TEXT NOT NULL, username TEXT, text TEXT NOT NULL, permalink TEXT, fetched_at TEXT, UNIQUE(source_id, comment_id));
                CREATE TABLE IF NOT EXISTS comment_jobs(id INTEGER PRIMARY KEY, project TEXT NOT NULL, source_id INTEGER NOT NULL, url TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued', n INTEGER DEFAULT 0, added INTEGER DEFAULT 0,
                    attempts INTEGER DEFAULT 0, error TEXT, requested_by TEXT, created_at TEXT, started_at TEXT, finished_at TEXT);
                CREATE INDEX IF NOT EXISTS ix_cj_status ON comment_jobs(status, id);
                CREATE INDEX IF NOT EXISTS ix_cj_proj ON comment_jobs(project, source_id);");
    $cols = array_column(db()->query('PRAGMA table_info(source_comments)')->fetchAll(), 'name');
    if (!in_array('sentiment', $cols, true)) db()->exec('ALTER TABLE source_comments ADD COLUMN sentiment TEXT'); // koreksi manual: positif|netral|negatif; NULL = perkiraan otomatis di dashboard
    if (!in_array('ai_sentiment', $cols, true)) db()->exec('ALTER TABLE source_comments ADD COLUMN ai_sentiment TEXT'); // klasifikasi AI: positif|netral|negatif; NULL = belum dinilai
    $done = true;
}
/** Platform sebuah tautan postingan yang bisa di-crawl komentarnya: 'Instagram' (https, instagram.com, /p/ /reel/ /tv/), 'Threads' (https, threads.net|threads.com, /@akun/post/ID), 'Facebook' (https, facebook.com, tautan postingan/foto/reel/video), 'TikTok' (https, tiktok.com, /@akun/video|photo/ID), 'X' (https, x.com|twitter.com, /akun/status/ID), selain itu null. */
function comments_platform(string $url): ?string {
    $u = parse_url($url); if (!is_array($u) || ($u['scheme'] ?? '') !== 'https' || isset($u['user']) || isset($u['port'])) return null;
    $h = strtolower($u['host'] ?? ''); $path = (string)($u['path'] ?? '');
    if (in_array($h, ['instagram.com', 'www.instagram.com'], true) && preg_match('~^/(?:[A-Za-z0-9._]+/)?(?:p|reel|reels|tv)/[A-Za-z0-9_-]+/?$~', $path) === 1) return 'Instagram';
    if (in_array($h, ['threads.net', 'www.threads.net', 'threads.com', 'www.threads.com'], true) && preg_match('~^/@[A-Za-z0-9._]+/post/[A-Za-z0-9_-]+/?$~', $path) === 1) return 'Threads';
    if (in_array($h, ['facebook.com', 'www.facebook.com', 'web.facebook.com', 'm.facebook.com'], true)) {
        parse_str((string)($u['query'] ?? ''), $qs);
        $own = preg_match('~^/(?:reel/\d+|share/[pvr]/[A-Za-z0-9_-]+|watch/?|[A-Za-z0-9.\-_]+/(?:posts|videos)/[A-Za-z0-9_-]+|groups/[A-Za-z0-9.\-_]+/(?:posts|permalink)/\d+)/?$~', $path) === 1;
        $q = (preg_match('~^/(?:photo/?|photo\.php)$~', $path) === 1 && !empty($qs['fbid'])) || (preg_match('~^/(?:permalink|story)\.php$~', $path) === 1 && !empty($qs['story_fbid'])) || ($path === '/watch/' && !empty($qs['v']));
        if ($own || $q) return 'Facebook';
    }
    if (in_array($h, ['tiktok.com', 'www.tiktok.com', 'm.tiktok.com'], true) && preg_match('~^/@[A-Za-z0-9._]+/(?:video|photo)/\d{8,25}/?$~', $path) === 1) return 'TikTok';
    if (yt_video_id($url) !== null && $h !== '' && preg_match('~(^|\.)(youtube\.com|youtu\.be)$~', $h) === 1) return 'YouTube';
    if (in_array($h, ['x.com', 'www.x.com', 'twitter.com', 'www.twitter.com', 'mobile.twitter.com'], true) && preg_match('~^/[A-Za-z0-9_]{1,15}/status/\d{5,25}/?$~', $path) === 1) return 'X';
    return null;
}
function comments_valid_url(string $url): bool { return comments_platform($url) !== null; }
/** Masukkan postingan terpilih ke antrian. Hanya postingan Instagram milik project itu (bukan yang ditolak / dihapus dari project). Postingan yang masih antri/berjalan dilewati. */
function comments_enqueue(string $slug, array $ids, string $by): array {
    if (!isset(projects()[$slug])) throw new InvalidArgumentException('Project tidak ditemukan');
    comments_schema(); project_schema(); project_excluded_schema();
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
    if (!$ids) throw new InvalidArgumentException('Pilih minimal satu postingan Instagram, Threads, Facebook, TikTok, X, atau YouTube');
    if (count($ids) > COMMENTS_MAX_PER_REQUEST) throw new InvalidArgumentException('Maksimal ' . COMMENTS_MAX_PER_REQUEST . ' postingan per sekali crawl komentar');
    $waiting = (int)one("SELECT COUNT(*) n FROM comment_jobs WHERE status IN ('queued','running')")['n'];
    $rows = q('SELECT s.id, s.url FROM sources s WHERE s.id IN (' . in_marks($ids) . ") AND s.origin IN ('Instagram','Threads','Facebook','TikTok','X','YouTube') AND s.status!='rejected'
               AND EXISTS (SELECT 1 FROM source_subjects ss WHERE ss.source_id=s.id AND ss.project=?)
               AND NOT EXISTS (SELECT 1 FROM project_excluded e WHERE e.project=? AND e.source_id=s.id)", [...$ids, $slug, $slug]);
    $queued = 0; $skipped = 0; $invalid = count($ids) - count($rows);
    foreach ($rows as $r) {
        if (!comments_valid_url((string)$r['url'])) { $invalid++; continue; }
        if (one("SELECT 1 x FROM comment_jobs WHERE source_id=? AND status IN ('queued','running')", [$r['id']])) { $skipped++; continue; }
        if ($waiting + $queued >= COMMENTS_MAX_QUEUE) throw new InvalidArgumentException('Antrian komentar penuh (' . COMMENTS_MAX_QUEUE . ' postingan). Tunggu sampai sebagian selesai.');
        x('INSERT INTO comment_jobs(project,source_id,url,status,requested_by,created_at) VALUES(?,?,?,?,?,?)', [$slug, $r['id'], $r['url'], 'queued', $by, now_utc()]); $queued++;
    }
    if (!$queued && !$skipped) throw new InvalidArgumentException('Tidak ada postingan Instagram/Threads/Facebook/TikTok/X/YouTube yang valid pada pilihan ini');
    return ['queued' => $queued, 'skipped' => $skipped, 'invalid' => $invalid];
}
/** true bila PHP boleh menjalankan proses lain (proc_open tidak dimatikan lewat disable_functions). Bila false, antrian dikerjakan cron. */
function comments_can_spawn(): bool {
    return function_exists('proc_open') && !in_array('proc_open', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true);
}
/** Perintah scraper. COMMENTS_PYTHON (.env) = interpreter Python (default python3; isi path venv bila perlu). */
function comments_cmd(array $extra = []): array {
    return array_merge([env('COMMENTS_PYTHON', 'python3'), ROOT . '/tools/instagram_comments.py'], $extra);
}
/** Perintah crawler komentar Threads, Facebook, TikTok & X (tools/social_crawl.py --comments; memakai sesi login data/social_session/threads.json atau facebook.json sesuai alamat postingan, tiktok.json, atau x.json). */
function comments_cmd_threads(array $extra = []): array {
    return array_merge([env('COMMENTS_PYTHON', 'python3'), ROOT . '/tools/social_crawl.py', '--comments', '--session-dir', DATA . '/social_session'], $extra);
}
function comments_proc_env(): array {
    $e = getenv(); if (!is_array($e)) $e = [];
    if (empty($e['HOME']) && function_exists('posix_getpwuid')) { $pw = @posix_getpwuid(posix_geteuid()); if (!empty($pw['dir'])) $e['HOME'] = $pw['dir']; } // PHP-FPM sering tanpa HOME; Playwright mencari browser di ~/.cache/ms-playwright
    if (env('COMMENTS_BROWSERS_PATH') !== '') $e['PLAYWRIGHT_BROWSERS_PATH'] = env('COMMENTS_BROWSERS_PATH');
    if (env('COMMENTS_CHROME_PATH') !== '') $e['COMMENTS_CHROME_PATH'] = env('COMMENTS_CHROME_PATH');
    $e['PYTHONIOENCODING'] = 'utf-8'; $e['PYTHONUNBUFFERED'] = '1';
    $e['ANALISAAS_DATA_DIR'] = DATA;
    foreach (['SOCIAL_SCROLLS', 'SOCIAL_SCROLL_WAIT_MS', 'SOCIAL_SCROLL_PX', 'SOCIAL_COMMENT_SCROLLS'] as $k) if (env($k) !== '') $e[$k] = env($k); // kecepatan/durasi scroll crawler browser
    foreach (['BROWSER_QUEUE', 'BROWSER_QUEUE_WAIT'] as $k) if (env($k) !== '') $e[$k] = env($k);
    return $e;
}
/** Keadaan antrian browser (tiket yang ditulis tools/browser_queue.py): ['active' => label yang sedang memakai browser|null, 'waiting' => [label, ...]]. */
function browser_queue_status(): array {
    $o = ['active' => null, 'waiting' => []];
    $files = glob(DATA . '/browser_queue/*.json') ?: []; sort($files);
    foreach ($files as $f) {
        $fh = @fopen($f, 'r'); if (!$fh) continue;
        if (flock($fh, LOCK_SH | LOCK_NB)) { flock($fh, LOCK_UN); fclose($fh); continue; } // tidak dikunci = prosesnya sudah mati
        $j = json_decode((string)stream_get_contents($fh), true); fclose($fh);
        $label = (string)($j['label'] ?? 'crawler');
        if (($j['state'] ?? '') === 'active' && $o['active'] === null) $o['active'] = $label; else $o['waiting'][] = $label;
    }
    return $o;
}
/** Kunci pekerja (hanya satu pekerja komentar pada satu waktu). Mengembalikan handle file terkunci atau null bila pekerja lain sedang berjalan. */
function comments_lock() {
    $fh = @fopen(DATA . '/comments.lock', 'c'); if (!$fh) return null;
    if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return null; }
    return $fh;
}
function comments_worker_alive(): bool { $fh = comments_lock(); if ($fh) { flock($fh, LOCK_UN); fclose($fh); return false; } return true; }
/** Simpan komentar satu postingan (komentar yang sudah ada diperbarui teksnya, tidak digandakan). Mengembalikan jumlah komentar BARU. */
function comments_store(int $sourceId, array $comments): int {
    $ins = db()->prepare('INSERT INTO source_comments(source_id,comment_id,username,text,permalink,fetched_at) VALUES(?,?,?,?,?,?) ON CONFLICT(source_id,comment_id) DO UPDATE SET text=excluded.text, username=excluded.username');
    $before = (int)one('SELECT COUNT(*) n FROM source_comments WHERE source_id=?', [$sourceId])['n'];
    db()->beginTransaction();
    try {
        foreach ($comments as $c) {
            if (!is_array($c)) continue;
            $cid = mb_substr(trim((string)($c['comment_id'] ?? '')), 0, 64); $text = trim((string)($c['text'] ?? ''));
            if ($cid === '' || $text === '') continue;
            $nick = mb_substr(trim((string)($c['nickname'] ?? '')), 0, 64); $user = mb_substr(trim((string)($c['username'] ?? '')), 0, 64);
            if ($nick !== '' && $nick !== $user) // komentar TikTok yang dulu tersimpan dengan nama tampilan: diperbarui di tempat (koreksi sentimen tetap), tidak digandakan
                x('UPDATE source_comments SET comment_id=?, username=? WHERE source_id=? AND username=? AND text=? AND comment_id!=? AND NOT EXISTS (SELECT 1 FROM source_comments WHERE source_id=? AND comment_id=?)', [$cid, $user, $sourceId, $nick, mb_substr($text, 0, 2000), $cid, $sourceId, $cid]);
            $ins->execute([$sourceId, $cid, mb_substr(trim((string)($c['username'] ?? '')), 0, 64), mb_substr($text, 0, 2000), mb_substr((string)($c['permalink'] ?? ''), 0, 300), now_utc()]);
        }
        db()->commit();
    } catch (Throwable $e) { db()->rollBack(); throw $e; }
    return (int)one('SELECT COUNT(*) n FROM source_comments WHERE source_id=?', [$sourceId])['n'] - $before;
}
const COMMENTS_STATUS_MSG = ['panel_not_found' => 'Panel komentar tidak ditemukan (postingan tanpa komentar, platform meminta login, atau tampilan berubah)'];
/** Catat hasil satu postingan dari scraper ke job-nya. */
/** Jumlah suka & komentar yang dibaca dari halaman TikTok / X saat crawl komentar (kartu pencarian TikTok tidak menampilkannya; tweet X dari AI web search tidak punya angka): ditulis di akhir cuplikan
 *  "(suka N, komentar M)" — untuk X "(suka N, balasan M)" — supaya tampil di daftar isu (dibaca project_engagement()). Hanya untuk sumber TikTok dan X; angka lama diganti. */
function comments_apply_stats(int $sid, array $stats): void {
    $src = one('SELECT origin, snippet FROM sources WHERE id=?', [$sid]); if (!$src || !in_array($src['origin'], ['TikTok', 'X', 'YouTube'], true)) return;
    $w = $src['origin'] === 'X' ? 'balasan' : 'komentar';
    $lk = isset($stats['likes']) && is_int($stats['likes']) && $stats['likes'] >= 0 ? $stats['likes'] : null;
    $cm = isset($stats['comments']) && is_int($stats['comments']) && $stats['comments'] >= 0 ? $stats['comments'] : null;
    if ($lk === null && $cm === null) return;
    $suffix = ' (' . ($lk !== null ? "suka $lk" . ($cm !== null ? ', ' : '') : '') . ($cm !== null ? "$w $cm" : '') . ')';
    $base = preg_replace('/\s*\((?:suka \d+(?:, (?:komentar|balasan) \d+)?|(?:komentar|balasan) \d+)\)\s*$/u', '', (string)$src['snippet']);
    x('UPDATE sources SET snippet=? WHERE id=?', [mb_substr($base, 0, 400) . $suffix, $sid]);
}
function comments_finish_job(array $job, array $res): void {
    $st = (string)($res['status'] ?? 'error'); $cm = is_array($res['comments'] ?? null) ? $res['comments'] : [];
    if ($st === 'success') {
        if (is_array($res['stats'] ?? null)) comments_apply_stats((int)$job['source_id'], $res['stats']);
        $added = comments_store((int)$job['source_id'], $cm);
        x("UPDATE comment_jobs SET status=?, n=?, added=?, error=NULL, finished_at=? WHERE id=?", [$cm ? 'done' : 'empty', count($cm), $added, now_utc(), $job['id']]);
    } elseif ($st === 'no_comments') { // komentar dinonaktifkan pemilik (YouTube): statistik tetap diperbarui
        if (is_array($res['stats'] ?? null)) comments_apply_stats((int)$job['source_id'], $res['stats']);
        x("UPDATE comment_jobs SET status='empty', n=0, added=0, error=?, finished_at=? WHERE id=?", [mb_substr((string)($res['error'] ?? 'Tanpa komentar'), 0, 300), now_utc(), $job['id']]);
    } elseif ($st === 'panel_not_found') {
        x("UPDATE comment_jobs SET status='empty', n=0, added=0, error=?, finished_at=? WHERE id=?", [COMMENTS_STATUS_MSG['panel_not_found'], now_utc(), $job['id']]);
    } elseif ($st === 'deferred') { // belum dikerjakan (memberi giliran ke crawler lain / antrian browser penuh): kembali ke antrian, tidak dihitung sebagai percobaan
        x("UPDATE comment_jobs SET status='queued', started_at=NULL, attempts=MAX(attempts-1,0), error=NULL WHERE id=?", [$job['id']]);
    } else {
        x("UPDATE comment_jobs SET status='error', error=?, finished_at=? WHERE id=?", [mb_substr((string)($res['error'] ?? '') ?: 'Gagal membuka postingan', 0, 300), now_utc(), $job['id']]);
    }
}
/** Jalankan scraper untuk satu batch job; hasil disimpan per postingan begitu barisnya keluar. Mengembalikan pesan error proses (kosong bila lancar). */
function comments_run_batch(array $jobs, bool &$queueFull = false): string {
    $by = ['Instagram' => [], 'Threads' => [], 'Facebook' => [], 'TikTok' => [], 'X' => [], 'YouTube' => []];
    foreach ($jobs as $j) $by[comments_platform((string)$j['url']) ?? 'Instagram'][] = $j;   // tautan yang tidak dikenal tetap dikirim ke crawler Instagram, yang akan menolaknya dengan pesan jelas
    $errs = [];
    foreach ($by as $pf => $g) if ($g) {
        if ($pf === 'YouTube') { yt_run_group($g); continue; } // API resmi: tanpa browser, tidak ikut antrian browser
        if ($pf === 'Threads' && function_exists('th_run_group')) { $g = th_run_group($g); if (!$g) continue; } // API resmi dulu; sisanya (ID tidak diketahui / ditolak) lewat browser
        if ($pf === 'Facebook' && function_exists('fb_run_group')) { $g = fb_run_group($g); if (!$g) continue; } // API resmi dulu (postingan Halaman terdaftar); sisanya lewat browser
        if ($queueFull) { foreach ($g as $j) comments_finish_job($j, ['status' => 'deferred']); continue; }
        $e = comments_run_group($g, $pf === 'Instagram' ? comments_cmd() : comments_cmd_threads(), $queueFull); if ($e !== '') $errs[] = $e; }
    return implode(' | ', $errs);
}
/** Satu proses crawler untuk sekelompok job satu platform. */
function comments_run_group(array $jobs, array $cmd, bool &$queueFull = false): string {
    $errFile = tempnam(sys_get_temp_dir(), 'amscm');
    $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, ROOT, comments_proc_env());
    if (!is_resource($proc)) {
        @unlink($errFile); $msg = 'Tidak bisa menjalankan ' . env('COMMENTS_PYTHON', 'python3') . ' (periksa COMMENTS_PYTHON di .env)';
        foreach ($jobs as $j) x("UPDATE comment_jobs SET status='error', error=?, finished_at=? WHERE id=?", [$msg, now_utc(), $j['id']]); // batch ini sudah berstatus running: jangan dibiarkan menggantung
        return $msg;
    }
    fwrite($pipes[0], json_encode(array_map(fn($j) => ['id' => (int)$j['id'], 'url' => $j['url']], $jobs), JSON_UNESCAPED_SLASHES)); fclose($pipes[0]);
    $byId = []; foreach ($jobs as $j) $byId[(int)$j['id']] = $j;
    while (($line = fgets($pipes[1])) !== false) {
        $res = json_decode(trim($line), true); $id = (int)($res['id'] ?? 0);
        if (!is_array($res) || !isset($byId[$id])) continue;
        if (($res['status'] ?? '') === 'deferred' && ($res['reason'] ?? '') === 'queue') $queueFull = true;
        comments_finish_job($byId[$id], $res); unset($byId[$id]);
    }
    fclose($pipes[1]); $code = proc_close($proc);
    $err = trim((string)@file_get_contents($errFile)); @unlink($errFile);
    if (!$byId) return '';
    // postingan yang tidak mendapat hasil: proses berhenti lebih dulu (Playwright/Chromium belum terpasang, kehabisan memori, dsb.)
    $lines = array_values(array_filter(array_map('trim', explode("\n", $err)), fn($l) => $l !== ''));
    $msg = 'Crawler komentar berhenti (kode ' . $code . ')' . ($lines ? ': ' . mb_substr((string)end($lines), 0, 220) : '');
    foreach ($byId as $j) x("UPDATE comment_jobs SET status='error', error=?, finished_at=? WHERE id=?", [$msg, now_utc(), $j['id']]);
    return $msg;
}
/** PEKERJA ANTRIAN. Mengerjakan job 'queued' sampai habis atau $maxSeconds terlampaui. Aman dipanggil bersamaan (kunci file): pemanggil kedua langsung kembali dengan busy=true. */
function comments_work(int $maxSeconds = 840): array {
    comments_schema();
    $out = ['busy' => false, 'spawn' => comments_can_spawn(), 'processed' => 0, 'error' => ''];
    if (!$out['spawn']) { $out['error'] = 'proc_open dimatikan di PHP ini; antrian dikerjakan lewat cron (php cron.php comments)'; return $out; }
    $lock = comments_lock(); if (!$lock) { $out['busy'] = true; return $out; }
    try {
        // Kunci didapat = tidak ada pekerja lain, jadi job 'running' adalah sisa pekerja yang mati: ulangi sekali, lalu tandai gagal.
        x("UPDATE comment_jobs SET status='error', error='Pekerja berhenti sebelum postingan ini selesai', finished_at=? WHERE status='running' AND attempts>=?", [now_utc(), COMMENTS_MAX_ATTEMPTS]);
        x("UPDATE comment_jobs SET status='queued' WHERE status='running'");
        $t0 = time();
        while (time() - $t0 < $maxSeconds) {
            $jobs = q("SELECT * FROM comment_jobs WHERE status='queued' ORDER BY id LIMIT " . COMMENTS_BATCH);
            if (!$jobs) break;
            x("UPDATE comment_jobs SET status='running', attempts=attempts+1, started_at=? WHERE id IN (" . in_marks($jobs) . ')', [now_utc(), ...array_column($jobs, 'id')]);
            $queueFull = false;
            $err = comments_run_batch($jobs, $queueFull);
            $out['processed'] += count($jobs) - (int)one("SELECT COUNT(*) n FROM comment_jobs WHERE status='queued' AND id IN (" . in_marks($jobs) . ')', array_column($jobs, 'id'))['n'];
            if ($err !== '') { // lingkungan bermasalah: sisa antrian ikut ditandai gagal supaya pengguna melihat sebabnya, bukan menunggu tanpa akhir
                $out['error'] = $err;
                x("UPDATE comment_jobs SET status='error', error=?, finished_at=? WHERE status='queued'", [$err, now_utc()]);
                break;
            }
            if ($queueFull) { $out['error'] = 'Antrian browser masih dipakai crawler lain; sisa postingan tetap menunggu (tombol Lanjutkan atau cron akan meneruskan)'; break; }
        }
        try { if (ai_has_key()) comments_ai_classify(120); } catch (Throwable $e) { /* klasifikasi AI gagal: dashboard memakai perkiraan kamus */ }
    } finally { flock($lock, LOCK_UN); fclose($lock); }
    return $out;
}
/** Cek lingkungan (php cron.php comments check): menjalankan scraper dengan --check. */
function comments_check(): array {
    if (!comments_can_spawn()) return [false, 'proc_open dimatikan di PHP ini (disable_functions)'];
    $proc = @proc_open(comments_cmd(['--check']), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOT, comments_proc_env());
    if (!is_resource($proc)) return [false, 'Tidak bisa menjalankan ' . env('COMMENTS_PYTHON', 'python3')];
    $o = trim((string)stream_get_contents($pipes[1])); $e = trim((string)stream_get_contents($pipes[2])); fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code === 0, $code === 0 ? $o : ($e !== '' ? mb_substr($e, -600) : $o)];
}
/** Koreksi manual sentimen satu komentar pada project. $value: positif|netral|negatif, atau null = kembali ke perkiraan otomatis. Hanya komentar postingan milik project (dan tidak dihapus dari project). */
function comments_set_sentiment(string $slug, int $commentId, ?string $value): void {
    if (!isset(projects()[$slug])) throw new RuntimeException('Project tidak ditemukan');
    if ($value !== null && !in_array($value, ['positif', 'netral', 'negatif'], true)) throw new InvalidArgumentException('Sentimen tidak valid');
    comments_schema(); project_schema(); project_excluded_schema();
    $ok = one("SELECT c.id FROM source_comments c JOIN sources s ON s.id=c.source_id WHERE c.id=? AND s.demo=0 AND EXISTS (SELECT 1 FROM source_subjects ss WHERE ss.source_id=s.id AND ss.project=?) AND NOT EXISTS (SELECT 1 FROM project_excluded e WHERE e.project=? AND e.source_id=s.id)", [$commentId, $slug, $slug]);
    if (!$ok) throw new InvalidArgumentException('Komentar tidak ditemukan pada project ini');
    x('UPDATE source_comments SET sentiment=? WHERE id=?', [$value, $commentId]);
}
/** Klasifikasi sentimen komentar memakai AI (batch 25). Hanya komentar tanpa koreksi manual dan belum dinilai. $slug = batasi ke komentar project itu. */
function comments_ai_classify(int $limit = 60, ?string $slug = null): array {
    comments_schema();
    if (!ai_has_key()) return ['classified' => 0, 'error' => 'AI belum aktif (isi API key Gemini/OpenAI)'];
    $fh = @fopen(DATA . '/comments_ai.lock', 'c'); if (!$fh || !flock($fh, LOCK_EX | LOCK_NB)) return ['classified' => 0, 'error' => 'klasifikasi sedang berjalan'];
    $done = 0; $err = '';
    try {
        $lim = max(1, min(300, $limit));
        if ($slug !== null) { project_schema(); project_excluded_schema();
            $rows = q("SELECT c.id, c.text FROM source_comments c JOIN sources s ON s.id=c.source_id WHERE c.ai_sentiment IS NULL AND c.sentiment IS NULL AND s.demo=0 AND EXISTS (SELECT 1 FROM source_subjects ss WHERE ss.source_id=s.id AND ss.project=?) ORDER BY c.id DESC LIMIT $lim", [$slug]);
        } else $rows = q("SELECT id, text FROM source_comments WHERE ai_sentiment IS NULL AND sentiment IS NULL ORDER BY id DESC LIMIT $lim");
        $sys = 'Anda menilai sentimen komentar media sosial berbahasa Indonesia (termasuk bahasa gaul, singkatan, emoji, dan sindiran) terhadap isu atau pihak yang dibicarakan. Tiap komentar: "positif" (mendukung, memuji, senang, berterima kasih, optimis), "negatif" (mengkritik, mencela, marah, kecewa, mengejek, menolak, menuduh, sindiran sinis), atau "netral" (bertanya, informasi, sekadar tag/mention, tidak ada opini). Perhatikan sindiran (mis. "mantap banget korupnya" = negatif) dan negasi (mis. "tidak buruk" = positif). Jangan memaksa netral bila ada opini yang jelas. Balas HANYA JSON: {"hasil":[{"id":<id>,"s":"positif|netral|negatif"}]}';
        $st = db()->prepare('UPDATE source_comments SET ai_sentiment=? WHERE id=? AND ai_sentiment IS NULL');
        foreach (array_chunk($rows, 25) as $chunk) {
            $ids = array_map(fn($r) => (int)$r['id'], $chunk);
            $list = array_map(fn($r) => ['id' => (int)$r['id'], 'teks' => mb_substr(preg_replace('/\s+/u', ' ', (string)$r['text']), 0, 300)], $chunk);
            try { $j = chat_json($sys, json_encode($list, JSON_UNESCAPED_UNICODE), 'fast'); } catch (Throwable $e) { $err = mb_substr($e->getMessage(), 0, 200); break; }
            foreach ((array)($j['hasil'] ?? []) as $h) {
                $id = (int)($h['id'] ?? 0); $v = mb_strtolower((string)($h['s'] ?? ''));
                if (in_array($v, ['positif', 'netral', 'negatif'], true) && in_array($id, $ids, true)) { $st->execute([$v, $id]); $done++; }
            }
        }
    } finally { flock($fh, LOCK_UN); fclose($fh); }
    return ['classified' => $done, 'error' => $err];
}
/** Data panel "Komentar Instagram, Threads, Facebook, TikTok & X" dashboard project: komentar postingan project (rentang $hours jam), status crawl terakhir per postingan, dan keadaan antrian. */
function project_comments(string $slug, int $hours = 720): array {
    if (!isset(projects()[$slug])) throw new RuntimeException('Project tidak ditemukan');
    comments_schema(); project_schema(); project_excluded_schema();
    $ts = 'COALESCE(s.published_at,s.fetched_at)';
    $own = "s.status!='rejected' AND s.demo=0 AND EXISTS (SELECT 1 FROM source_subjects ss WHERE ss.source_id=s.id AND ss.project=?) AND NOT EXISTS (SELECT 1 FROM project_excluded e WHERE e.project=? AND e.source_id=s.id)";
    $rows = q("SELECT c.id, c.source_id sid, c.username u, c.text t, c.permalink p, c.sentiment s, c.ai_sentiment a FROM source_comments c JOIN sources s ON s.id=c.source_id WHERE $own AND $ts>=? ORDER BY c.id DESC LIMIT 30000", [$slug, $slug, cutoff('-' . max(1, $hours) . ' hour')]);
    $sv = ['negatif' => 0, 'netral' => 1, 'positif' => 2];
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['sid'] = (int)$r['sid']; $r['s'] = $sv[(string)$r['s']] ?? null; $r['a'] = $sv[(string)$r['a']] ?? null; } unset($r); // s: koreksi manual (0 negatif, 1 netral, 2 positif) atau null
    $pend = 0; foreach ($rows as $r) if ($r['s'] === null && $r['a'] === null) $pend++;
    $posts = []; // status crawl terakhir per postingan (dari project mana pun: komentar melekat pada postingan)
    foreach (q("SELECT j.source_id sid, j.status, j.n, j.error, j.finished_at FROM comment_jobs j JOIN sources s ON s.id=j.source_id WHERE j.id IN (SELECT MAX(id) FROM comment_jobs GROUP BY source_id) AND $own", [$slug, $slug]) as $j)
        $posts[(int)$j['sid']] = ['status' => $j['status'], 'n' => (int)$j['n'], 'error' => (string)$j['error'], 'at' => $j['finished_at']];
    foreach (q("SELECT c.source_id sid, COUNT(*) n FROM source_comments c JOIN sources s ON s.id=c.source_id WHERE $own GROUP BY c.source_id", [$slug, $slug]) as $c) {
        $sid = (int)$c['sid']; $posts[$sid] = ($posts[$sid] ?? ['status' => 'done', 'error' => '', 'at' => null]); $posts[$sid]['saved'] = (int)$c['n'];
    }
    $qn = one("SELECT COALESCE(SUM(status='queued'),0) q, COALESCE(SUM(status='running'),0) r FROM comment_jobs WHERE status IN ('queued','running')");
    $active = (int)$qn['q'] + (int)$qn['r']; $alive = $active ? comments_worker_alive() : false;
    return ['comments' => $rows, 'posts' => (object)$posts, 'ai' => ['on' => ai_has_key(), 'pending' => $pend],
            'queue' => ['browser' => browser_queue_status(), 'queued' => (int)$qn['q'], 'running' => (int)$qn['r'], 'alive' => $alive, 'stalled' => $active > 0 && !$alive, 'can_spawn' => comments_can_spawn()],
            'limits' => ['per_request' => COMMENTS_MAX_PER_REQUEST]];
}
