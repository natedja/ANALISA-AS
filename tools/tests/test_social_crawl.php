<?php
// Tes sisi PHP crawling Threads & Facebook (tanpa API): daftar pencarian, pengubahan hasil jadi sumber, exclude, kegagalan, kunci, kaitan ke antrian Run project.
// Pakai:  php tools/tests/test_social_crawl.php <root proyek>  — memakai salinan sementara + crawler Python PALSU; tidak butuh Playwright/internet/akun.
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_sc_' . getmypid(); @mkdir("$tmp/src", 0775, true); @mkdir("$tmp/tools", 0775, true); @mkdir("$tmp/data/social_session", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
@mkdir("$tmp/projects/uji-a", 0775, true);
file_put_contents("$tmp/projects/uji-a/project.json", json_encode(['slug' => 'uji-a', 'name' => 'Uji A', 'subjects' => [
    'A' => ['label' => 'Sarmuji', 'keywords' => ['Sarmuji', 'Kemenperin', 'industri baja'], 'search' => ['Sarmuji'], 'exclude' => ['sponsor']],
    'B' => ['label' => 'Bahlil', 'keywords' => ['Bahlil', 'ESDM'], 'search' => ['Bahlil']]]]));
file_put_contents("$tmp/.env", "SOCIAL_CRAWL_MAX_TERMS=4\n");
file_put_contents("$tmp/tools/social_crawl.py", <<<'PY'
import sys, json, os
cfg = json.loads(sys.stdin.read() or "{}"); mode = open(os.path.join(os.path.dirname(__file__), "..", "mode.txt")).read().strip()
if mode == "die": sys.stderr.write("Chromium crash\n"); sys.exit(5)
open(os.path.join(os.path.dirname(__file__), "..", "limits.json"), "w").write(json.dumps({j["platform"]: j["limit"] for j in cfg.get("jobs", [])}))
T = {"threads": [{"url": "https://www.threads.net/@budi/post/AAA1", "account": "budi", "text": "Menperin Sarmuji dukung industri nasional", "published_at": "2026-11-16T03:00:00Z", "likes": 12, "replies": 7},
                 {"url": "https://www.threads.net/@x/post/BBB2", "account": "x", "text": "postingan tidak relevan sama sekali tentang cuaca", "published_at": "2026-11-16T03:00:00Z"},
                 {"url": "https://www.threads.net/@c/post/CCC3", "account": "c", "text": "Iklan sponsor Sarmuji diskon besar", "published_at": "2026-11-16T03:00:00Z"},
                 {"url": "https://www.threads.net/@d/post/DDD4", "account": "d", "text": "Bahlil bahas ESDM dan Sarmuji", "published_at": "2026-11-16T04:00:00Z", "replies": 3}],
     "tiktok": [{"url": "https://www.tiktok.com/@budi/video/7437000000000000001", "account": "budi", "text": "Menperin Sarmuji tinjau pabrik #industri", "published_at": "2026-11-16T03:00:00Z"},
                {"url": "https://www.tiktok.com/@x/video/7437000000000000002", "account": "x", "text": "video joget tanpa kaitan sama sekali", "published_at": "2026-11-16T03:00:00Z"}],
     "x": [{"url": "https://x.com/budi/status/1857000000000000001", "account": "budi", "text": "Menperin Sarmuji resmikan pabrik baru #industri", "published_at": "2026-11-16T03:00:00Z", "likes": 1200, "replies": 34},
           {"url": "https://x.com/x/status/1857000000000000002", "account": "x", "text": "tweet tanpa kaitan sama sekali dengan kata kunci", "published_at": "2026-11-16T03:00:00Z"}],
     "facebook": [{"url": "https://www.facebook.com/PageA/posts/pfbid0aaa", "account": "Page A", "text": "Kemenperin resmikan pabrik baru di Cikarang", "published_at": None, "likes": 1200, "replies": 34}]}
for j in cfg["jobs"]:
    pf = j["platform"]; b = {"id": j["id"], "platform": pf, "term": j["term"], "items": [], "error": ""}
    if mode == "empty": st = "no_results"
    elif mode == "login" or (mode == "mixed" and pf == "facebook"): st = "login_required"; b["error"] = "Sesi login tidak berlaku"
    else: st = "ok"; b["items"] = T[pf]
    print(json.dumps(b | {"status": st}), flush=True)
PY);
require "$tmp/src/config.php";
foreach (['db','http','collectors','ai','pipeline','reports','demo','instagram','projects','comments','social_crawl'] as $f) require_once "$tmp/src/$f.php";
$fail = 0; $mode = fn(string $m) => file_put_contents("$tmp/mode.txt", $m); $L = function ($m) {}; $logs = []; $LL = function ($m) use (&$logs) { $logs[] = $m; };
function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }
$thrown = function (callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage(); } };
$sess = fn(array $pf) => array_map(fn($k) => file_put_contents(social_crawl_dir() . "/$k.json", '{}'), $pf);
$clear = function () { foreach (glob(social_crawl_dir() . '/*.json') as $f) unlink($f); };

echo "[Sesi & kesiapan]\n";
t('tanpa berkas sesi: tidak siap, langkah dilewati tanpa hasil', !social_crawl_ready() && social_crawl_sessions() === ['threads' => null, 'facebook' => null, 'tiktok' => null, 'x' => null]);
$mode('ok'); t('tanpa sesi: col_project_scrape mengembalikan kosong dan mencatat penyebab', col_project_scrape('uji-a', null, $LL) === [] && str_contains(implode(' ', $logs), 'sesi login belum dipasang'));
$q = project_run_queue('uji-a', [], null, $L); $e = array_values(array_filter($q, fn($j) => $j[0] === 'pj_scrape'))[0] ?? null;
t('antrian Run project memuat langkah Threads & Facebook, belum siap tanpa sesi', $e !== null && $e[3] === false && $e[7] === 'social' && $e[8] === false);
$sess(['threads']); t('satu sesi cukup untuk siap; umur sesi terbaca (0 hari)', social_crawl_ready() && social_crawl_sessions() === ['threads' => 0, 'facebook' => null, 'tiktok' => null, 'x' => null]);
$q = project_run_queue('uji-a', [], null, $L); t('langkah siap di antrian setelah sesi ada', array_values(array_filter($q, fn($j) => $j[0] === 'pj_scrape'))[0][3] === true);

echo "[Daftar pencarian]\n";
$sess(['threads', 'facebook']); $jobs = social_crawl_jobs('uji-a', ['threads', 'facebook']);
$terms = array_values(array_unique(array_map(fn($j) => $j[2], $jobs)));
t('maks. SOCIAL_CRAWL_MAX_TERMS kata kunci per platform (4) → 8 pencarian', count($jobs) === 8 && count($terms) === 4, json_encode($jobs));
t('bergiliran antar subjek: kata kunci pertama tiap subjek lebih dulu, tanpa duplikat huruf besar/kecil', in_array('Sarmuji', $terms) && in_array('Bahlil', $terms) && count($terms) === count(array_unique(array_map('mb_strtolower', $terms))), json_encode($terms));
t('id unik tiap pencarian', count(array_unique(array_column($jobs, 0))) === 8);

echo "[Hasil menjadi sumber project]\n";
$mode('ok'); $logs = []; $items = col_project_scrape('uji-a', null, $LL);
$by = []; foreach ($items as $i) $by[$i['url']] = $i;
t('postingan yang kata kuncinya cocok dipakai; yang tidak menyebut kata kunci dibuang', isset($by['https://www.threads.net/@budi/post/AAA1']) && !isset($by['https://www.threads.net/@x/post/BBB2']), implode(',', array_keys($by)));
t('postingan yang terkena frasa exclude (sponsor) dibuang', !isset($by['https://www.threads.net/@c/post/CCC3']));
t('tanpa duplikat walau muncul di beberapa pencarian', count($items) === count($by) && count($items) === 3, (string)count($items));
$b = $by['https://www.threads.net/@budi/post/AAA1'];
t('bentuk item: origin Threads, media @akun, tanggal, force_keep, subjek A', $b['origin'] === 'Threads' && $b['media'] === '@budi' && $b['published_at'] === '2026-11-16T03:00:00Z' && $b['force_keep'] === true && $b['subjects'] === [['uji-a', 'A']], json_encode($b));
t('Threads: jumlah suka/balasan ditulis di akhir cuplikan; tanpa suka hanya balasan', str_ends_with($b['snippet'], '(suka 12, balasan 7)') && str_ends_with($by['https://www.threads.net/@d/post/DDD4']['snippet'], '(balasan 3)'), $b['snippet']);
t('project_engagement membaca suffix Threads', project_engagement('Threads', $b['snippet']) === ['lk' => 12, 'cm' => 7] && project_engagement('Threads', 'x (balasan 3)') === ['cm' => 3] && project_engagement('Threads', 'caption') === [] && project_engagement('Facebook', 'x (balasan 3)') === [] && project_engagement('Facebook', 'x (suka 1200, komentar 34)') === ['lk' => 1200, 'cm' => 34] && project_engagement('Facebook', 'x (suka 7)') === ['lk' => 7] && project_engagement('Facebook', 'x (komentar 2)') === ['cm' => 2] && project_engagement('Threads', 'x (suka 4)') === ['lk' => 4]);
t('satu postingan yang menyebut dua subjek ditautkan ke keduanya', count($by['https://www.threads.net/@d/post/DDD4']['subjects']) === 2);
$f = $by['https://www.facebook.com/PageA/posts/pfbid0aaa'] ?? null;
t('Facebook: origin Facebook, media nama halaman, tanpa tanggal (null)', $f && $f['origin'] === 'Facebook' && $f['media'] === 'Page A' && $f['published_at'] === null, json_encode($f));
t('Facebook: suffix suka/komentar di cuplikan', str_ends_with($f['snippet'], '(suka 1200, komentar 34)'), $f['snippet'] ?? '');
t('judul diambil dari isi, dan cukup panjang untuk lolos valid_items', mb_strlen($b['title']) >= 15 && count(valid_items($items, ['max_age_hours' => 99999], null)) === 3);
$logs = []; col_project_scrape('uji-a', null, $LL); t('log menampilkan status tiap pencarian', (bool)preg_grep('/Threads "Sarmuji": ok, 4 postingan/', $logs), implode("\n", $logs));

echo "[Kegagalan]\n";
$mode('ok'); $logs = []; $now = time(); $win = ['from' => $now - 86400 * 3, 'to' => $now];
col_project_scrape('uji-a', $win, $LL);
t('dengan rentang waktu: log merinci per platform (dalam periode / di luar periode / tanpa tanggal terbit)', (bool)preg_grep('/^\s+(Threads|Facebook): .*(dalam periode|di luar periode|tanpa tanggal terbit)/', $logs), implode("\n", $logs));
$mode('empty'); t('semua pencarian tanpa hasil: kosong, bukan error', col_project_scrape('uji-a', null, $L) === []);
$mode('login'); $m = $thrown(fn() => col_project_scrape('uji-a', null, $L));
t('semua platform ditolak login: error dengan sebab per platform', str_contains($m, 'Threads: login_required') && str_contains($m, 'Facebook: login_required'), $m);
$mode('mixed'); $items = col_project_scrape('uji-a', null, $LL);
t('satu platform gagal login, lainnya berhasil: hasil tetap dipakai, tidak error', count($items) === 2 && !array_filter($items, fn($i) => $i['origin'] === 'Facebook'));
$mode('die'); $m = $thrown(fn() => col_project_scrape('uji-a', null, $L));
t('crawler mati: error jelas dengan pesan terakhirnya', str_contains($m, 'Crawler Threads/Facebook/TikTok/X berhenti (kode 5)') && str_contains($m, 'Chromium crash'), $m);
putenv('COMMENTS_PYTHON=/tidak/ada/python'); $mode('ok'); $m = $thrown(fn() => col_project_scrape('uji-a', null, $L)); putenv('COMMENTS_PYTHON');
t('interpreter Python tidak ada: error yang bisa ditindaklanjuti', $m !== '' && (str_contains($m, 'COMMENTS_PYTHON') || str_contains($m, 'berhenti')), $m);
$lk = social_crawl_lock(); $m = $thrown(fn() => col_project_scrape('uji-a', null, $L)); flock($lk, LOCK_UN); fclose($lk);
t('pekerja lain sedang berjalan: ditolak dengan pesan, tidak menumpuk browser', str_contains($m, 'sedang berjalan'), $m);
$clear(); $sess(['threads']); $mode('ok'); $logs = []; col_project_scrape('uji-a', null, $LL);
t('hanya platform ber-sesi yang dicari (Facebook tidak diminta)', !preg_grep('/Facebook "/', $logs) && (bool)preg_grep('/Threads "/', $logs));
$old = social_crawl_dir() . '/threads.json'; touch($old, time() - 40 * 86400); $logs = []; col_project_scrape('uji-a', null, $LL);
t('sesi berumur >30 hari diberi peringatan', (bool)preg_grep('/sesi berumur 40 hari/', $logs));

echo "[TikTok]\n";
$clear(); $sess(['tiktok']); $mode('ok'); $logs = []; $items = col_project_scrape('uji-a', null, $LL);
$by = []; foreach ($items as $i) $by[$i['url']] = $i; $tk = $by['https://www.tiktok.com/@budi/video/7437000000000000001'] ?? null;
t('TikTok: video yang menyebut kata kunci dipakai, yang tidak terkait dibuang', $tk !== null && !isset($by['https://www.tiktok.com/@x/video/7437000000000000002']) && count($items) === 1, implode(',', array_keys($by)));
t('TikTok: origin TikTok, media @akun, tanggal, tanpa angka palsu (pencarian tidak memuat suka/komentar)', $tk['origin'] === 'TikTok' && $tk['media'] === '@budi' && $tk['published_at'] === '2026-11-16T03:00:00Z' && !preg_match('/\(suka|\(komentar/', $tk['snippet']) && project_platform('TikTok') === 5, json_encode($tk));
t('TikTok: log memuat pencarian TikTok', (bool)preg_grep('/TikTok "Sarmuji": ok, 2 postingan/', $logs), implode("\n", $logs));
t('project_engagement TikTok membaca (suka N, komentar M)', project_engagement('TikTok', 'x (suka 1200, komentar 34)') === ['lk' => 1200, 'cm' => 34] && project_engagement('TikTok', 'x (balasan 3)') === []);

t('TikTok: batas hasil per kata kunci terpisah dan lebih besar (200)', json_decode(file_get_contents("$tmp/limits.json"), true) === ['tiktok' => 200], file_get_contents("$tmp/limits.json"));
t('TikTok: jumlah yang dibuang karena tanpa kata kunci dicatat di log beserta cara memakainya', (bool)preg_grep('/TikTok: 1 postingan dibuang .*TIKTOK_KEEP_ALL=1/', $logs), implode("\n", $logs));
file_put_contents("$tmp/.env", "SOCIAL_CRAWL_MAX_TERMS=4\nTIKTOK_KEEP_ALL=1\n");
$code = 'require $argv[1]."/src/config.php"; foreach (["db","http","collectors","ai","pipeline","reports","demo","instagram","projects","comments","social_crawl"] as $f) require_once $argv[1]."/src/$f.php";'
    . '$v = ["url" => "https://www.tiktok.com/@x/video/7437000000000000002", "account" => "x", "text" => "video joget tanpa kaitan sama sekali", "published_at" => null];'
    . '$ad = ["url" => "https://www.tiktok.com/@y/video/7437000000000000003", "account" => "y", "text" => "joget sponsor diskon besar", "published_at" => null];'
    . 'echo json_encode(social_crawl_items("uji-a", [["platform" => "tiktok", "term" => "sarmuji", "items" => [$v, $ad]], ["platform" => "threads", "term" => "Sarmuji", "items" => [["url" => "https://www.threads.net/@x/post/BBB2"] + $v]]], function ($m) {}));';
$keep = json_decode((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' -- ' . escapeshellarg($tmp)), true);
t('TIKTOK_KEEP_ALL=1: hasil TikTok tanpa kata kunci dipakai dan ditautkan ke subjek pencarinya; exclude & platform lain tetap disaring', is_array($keep) && count($keep) === 1 && $keep[0]['origin'] === 'TikTok' && $keep[0]['subjects'] === [['uji-a', 'A']], json_encode($keep));
echo "[X (Twitter)]\n";
$clear(); $sess(['x']); $mode('ok'); $logs = []; $items = col_project_scrape('uji-a', null, $LL);
$by = []; foreach ($items as $i) $by[$i['url']] = $i; $xt = $by['https://x.com/budi/status/1857000000000000001'] ?? null;
t('X: tweet yang menyebut kata kunci dipakai, yang tidak terkait dibuang', $xt !== null && !isset($by['https://x.com/x/status/1857000000000000002']) && count($items) === 1, implode(',', array_keys($by)));
t('X: origin X, media @akun, tanggal, suka & balasan di akhir cuplikan', $xt['origin'] === 'X' && $xt['media'] === '@budi' && $xt['published_at'] === '2026-11-16T03:00:00Z' && str_ends_with($xt['snippet'], ' (suka 1200, balasan 34)') && project_platform('X') === 4, json_encode($xt));
t('project_engagement X membaca (suka N, balasan M); kata "komentar" bukan milik X', project_engagement('X', 'x (suka 1200, balasan 34)') === ['lk' => 1200, 'cm' => 34] && project_engagement('X', 'x (balasan 3)') === ['cm' => 3] && project_engagement('X', 'x (suka 5, komentar 2)') === []);
t('X: log memuat pencarian X', (bool)preg_grep('/X "Sarmuji": ok, 2 postingan/', $logs), implode("\n", $logs));
echo $fail ? "\n$fail GAGAL\n" : "\nSemua lulus\n"; exit($fail ? 1 : 0);
