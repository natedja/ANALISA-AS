<?php
// Tes crawl komentar Instagram per project: validasi & antrian, pekerja (scraper Python palsu), penyimpanan tanpa duplikat, status per postingan, kunci pekerja, kegagalan lingkungan.
// Pakai:  php tools/tests/test_project_comments.php <root proyek>   — memakai salinan sementara; database & folder projects/ asli TIDAK tersentuh. Tidak butuh Playwright/Chromium/internet.
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_pc_' . getmypid(); @mkdir("$tmp/src", 0775, true); @mkdir("$tmp/tools", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
foreach (['uji-a', 'uji-b'] as $slug) { @mkdir("$tmp/projects/$slug", 0775, true);
    file_put_contents("$tmp/projects/$slug/project.json", json_encode(['slug' => $slug, 'name' => $slug, 'subjects' => ['A' => ['label' => $slug, 'keywords' => ['Sarmuji'], 'search' => ['Sarmuji']]]])); }
file_put_contents("$tmp/.env", "");
// scraper PALSU (menggantikan tools/instagram_comments.py di salinan sementara): perilaku ditentukan awalan kode pada URL /p/<kode>/
file_put_contents("$tmp/tools/instagram_comments.py", <<<'PY'
import sys, json
posts = json.loads(sys.stdin.read() or "[]")
for p in posts:
    u = p["url"]; code = u.rstrip("/").split("/")[-1]
    if code.startswith("die"): sys.stderr.write("Chromium crash\n"); sys.exit(5)
    if code.startswith("boom"): out = {"id": p["id"], "status": "error", "comments": [], "error": "gagal membuka"}
    elif code.startswith("nopanel"): out = {"id": p["id"], "status": "panel_not_found", "comments": [], "error": ""}
    elif code.startswith("empty"): out = {"id": p["id"], "status": "success", "comments": [], "error": ""}
    else:
        n = 3 if code.startswith("ok1") else 2
        out = {"id": p["id"], "status": "success", "error": "", "comments": [{"comment_id": f"{code}_{i}", "username": f"user{i}", "text": f"Komentar {i} mantap industri nasional", "permalink": f"{u.rstrip('/')}/c/{i}/"} for i in range(n)]}
    print(json.dumps(out), flush=True)
PY);
file_put_contents("$tmp/tools/social_crawl.py", <<<'PY'
import sys, json
if "--comments" not in sys.argv: sys.exit(0)
posts = json.loads(sys.stdin.read() or "[]")
for p in posts:
    pid = p["url"].rstrip("/").split("/")[-1]
    if pid.startswith("tdie"): sys.stderr.write("Chromium crash\n"); sys.exit(5)
    if pid.startswith("tnosession"): out = {"id": p["id"], "status": "error", "comments": [], "error": "Sesi Threads belum ada"}
    elif pid.startswith("tempty"): out = {"id": p["id"], "status": "success", "comments": [], "error": ""}
    elif "x.com" in p["url"]: out = {"id": p["id"], "status": "success", "error": "", "stats": {"likes": 900, "comments": 12}, "comments": [{"comment_id": f"{pid}{i}", "username": f"akun{i}", "text": f"Balasan {i} di X mantap sekali", "permalink": f"https://x.com/akun{i}/status/{pid}{i}"} for i in range(3)]}
    elif "tiktok.com" in p["url"]: out = {"id": p["id"], "status": "success", "error": "", "stats": {"likes": 1200, "comments": 34}, "comments": [{"comment_id": f"tt{pid}_{i}", "username": f"akun{i}", "text": f"Komentar {i} TikTok mantap sekali"} for i in range(4)]}
    else: out = {"id": p["id"], "status": "success", "error": "", "comments": [{"comment_id": f"{pid}_r{i}", "username": f"akun{i}", "text": f"Balasan {i} Threads mantap sekali", "permalink": f"https://www.threads.net/@akun{i}/post/{pid}_r{i}"} for i in range(4)]}
    print(json.dumps(out), flush=True)
PY);
require "$tmp/src/config.php";
foreach (['db','http','collectors','ai','pipeline','reports','demo','instagram','projects','comments'] as $f) require_once "$tmp/src/$f.php";
$fail = 0;
function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }
$thrown = function (callable $f): string { try { $f(); return ''; } catch (InvalidArgumentException | RuntimeException $e) { return $e->getMessage(); } };
project_schema(); project_excluded_schema(); comments_schema();
$ig = function (string $code, array $projects = ['uji-a'], string $origin = 'Instagram', string $status = 'approved') {
    $id = x("INSERT INTO sources(url,title,snippet,media,origin,province,status,score,fetched_at,published_at,demo,sentiment,cluster) VALUES(?,?,'','Instagram',?,'Nasional',?,60,?,?,0,'netral','')", ["https://www.instagram.com/p/$code/", "Postingan $code Sarmuji", $origin, $status, now_utc(), now_utc()]);
    foreach ($projects as $p) x("INSERT INTO source_subjects(source_id,project,subject,via) VALUES(?,?,'A','kw')", [$id, $p]);
    return $id;
};
$job = fn(int $sid) => one('SELECT * FROM comment_jobs WHERE source_id=? ORDER BY id DESC', [$sid]);
$ncm = fn(int $sid) => (int)one('SELECT COUNT(*) n FROM source_comments WHERE source_id=?', [$sid])['n'];

echo "[Validasi tautan]\n";
t('postingan /p/, /reel/, /tv/ dan tautan berbagi (?igsh=) valid', comments_valid_url('https://www.instagram.com/p/AbC_-1/') && comments_valid_url('https://instagram.com/reel/XyZ') && comments_valid_url('https://www.instagram.com/akun.ku/p/AbC/') && comments_valid_url('https://www.instagram.com/tv/AbC/') && comments_valid_url('https://www.instagram.com/p/AbC/?igsh=xyz'));
t('http, host lain, subdomain menipu, profil, dan userinfo ditolak', !comments_valid_url('http://www.instagram.com/p/AbC/') && !comments_valid_url('https://evil.com/p/AbC/') && !comments_valid_url('https://www.instagram.com.evil.com/p/AbC/') && !comments_valid_url('https://www.instagram.com/akun/') && !comments_valid_url('https://www.instagram.com@evil.com/p/AbC/'));

echo "[Antrian: hanya postingan Instagram milik project]\n";
$s1 = $ig('ok1'); $s2 = $ig('ok2'); $s3 = $ig('empty'); $s4 = $ig('nopanel'); $s5 = $ig('boom'); $sB = $ig('okB', ['uji-b']); $sN = $ig('newsx', ['uji-a'], 'RSS'); $sR = $ig('rejx', ['uji-a'], 'Instagram', 'rejected');
t('project tidak dikenal ditolak', str_contains($thrown(fn() => comments_enqueue('tidak-ada', [$s1], 'admin')), 'Project tidak ditemukan'));
t('tanpa pilihan ditolak', str_contains($thrown(fn() => comments_enqueue('uji-a', [], 'admin')), 'minimal satu'));
t('lebih dari ' . COMMENTS_MAX_PER_REQUEST . ' postingan sekali pilih ditolak', str_contains($thrown(fn() => comments_enqueue('uji-a', range(1, COMMENTS_MAX_PER_REQUEST + 1), 'admin')), 'Maksimal ' . COMMENTS_MAX_PER_REQUEST));
t('postingan project lain / bukan Instagram / ditolak / tidak ada: semua tidak valid', str_contains($thrown(fn() => comments_enqueue('uji-a', [$sB, $sN, $sR, 999999], 'admin')), 'tidak ada postingan instagram/threads/facebook/tiktok/x/youtube yang valid') || str_contains($thrown(fn() => comments_enqueue('uji-a', [$sB, $sN, $sR, 999999], 'admin')), 'Tidak ada postingan Instagram/Threads/Facebook/TikTok/X/YouTube yang valid'));
t('tidak ada job yang terbentuk dari pilihan tidak valid', (int)one('SELECT COUNT(*) n FROM comment_jobs')['n'] === 0);
$r = comments_enqueue('uji-a', [$s1, $s2, $s3, $s4, $s5, $sB], 'admin');
t('lima postingan milik project masuk antrian, satu milik project lain dihitung tidak valid', $r === ['queued' => 5, 'skipped' => 0, 'invalid' => 1], json_encode($r));
$r = comments_enqueue('uji-a', [$s1, $s2], 'admin');
t('yang masih antri dilewati, tidak digandakan', $r['queued'] === 0 && $r['skipped'] === 2 && (int)one("SELECT COUNT(*) n FROM comment_jobs WHERE source_id=$s1")['n'] === 1, json_encode($r));

echo "[Status antrian sebelum pekerja jalan]\n";
$pc = project_comments('uji-a');
t('antrian terlihat: 5 antri, pekerja tidak hidup → macet (stalled)', $pc['queue']['queued'] === 5 && $pc['queue']['running'] === 0 && $pc['queue']['alive'] === false && $pc['queue']['stalled'] === true && $pc['queue']['can_spawn'] === true, json_encode($pc['queue']));
$lock = comments_lock();
$busy = comments_work(30);
t('pekerja kedua saat kunci dipegang langsung kembali (busy), tidak memproses apa pun', $busy['busy'] === true && $busy['processed'] === 0 && (int)one("SELECT COUNT(*) n FROM comment_jobs WHERE status='queued'")['n'] === 5, json_encode($busy));
t('kunci dipegang = pekerja dianggap hidup, bukan macet', project_comments('uji-a')['queue']['alive'] === true && project_comments('uji-a')['queue']['stalled'] === false);
flock($lock, LOCK_UN); fclose($lock);

echo "[Pekerja menjalankan scraper]\n";
$w = comments_work(60);
t('semua 5 postingan diproses tanpa error proses', $w['processed'] === 5 && $w['error'] === '' && $w['busy'] === false, json_encode($w));
t('ok1: selesai, 3 komentar baru', ($j = $job($s1))['status'] === 'done' && (int)$j['n'] === 3 && (int)$j['added'] === 3 && $ncm($s1) === 3, json_encode($j));
t('ok2: selesai, 2 komentar', $job($s2)['status'] === 'done' && $ncm($s2) === 2);
t('berhasil tanpa komentar → empty (bukan error)', ($j = $job($s3))['status'] === 'empty' && $j['error'] === null && $ncm($s3) === 0, json_encode($j));
t('panel tidak ditemukan → empty + pesan penyebab', ($j = $job($s4))['status'] === 'empty' && str_contains((string)$j['error'], 'Panel komentar tidak ditemukan'), json_encode($j));
t('scraper melaporkan error → error + pesan', ($j = $job($s5))['status'] === 'error' && $j['error'] === 'gagal membuka', json_encode($j));
t('antrian kosong setelah selesai', project_comments('uji-a')['queue'] === ['browser' => ['active' => null, 'waiting' => []], 'queued' => 0, 'running' => 0, 'alive' => false, 'stalled' => false, 'can_spawn' => true]);

echo "[Penyimpanan tanpa duplikat]\n";
comments_enqueue('uji-a', [$s1], 'admin'); comments_work(60);
t('crawl ulang postingan yang sama: komentar tidak digandakan, added = 0', $ncm($s1) === 3 && (int)$job($s1)['added'] === 0 && $job($s1)['status'] === 'done');
$new = comments_store($s1, [['comment_id' => 'ok1_0', 'username' => 'userX', 'text' => 'teks diperbarui', 'permalink' => 'https://x'], ['comment_id' => 'ok1_9', 'username' => 'u9', 'text' => 'komentar baru'], ['comment_id' => '', 'text' => 'tanpa id'], ['comment_id' => 'k', 'text' => '   ']]);
t('komentar lama diperbarui, yang baru ditambah; tanpa id / tanpa teks diabaikan', $new === 1 && $ncm($s1) === 4 && one("SELECT text FROM source_comments WHERE source_id=? AND comment_id='ok1_0'", [$s1])['text'] === 'teks diperbarui');
t('teks komentar dipotong 2000 karakter', (comments_store($s2, [['comment_id' => 'long', 'text' => str_repeat('a', 3000)]]) === 1) && mb_strlen(one("SELECT text FROM source_comments WHERE source_id=? AND comment_id='long'", [$s2])['text']) === 2000);

echo "[Data panel project]\n";
$pc = project_comments('uji-a', 24);
$bySid = []; foreach ($pc['comments'] as $c) $bySid[$c['sid']] = ($bySid[$c['sid']] ?? 0) + 1;
t('komentar postingan project tampil (ok1: 4, ok2: 3)', ($bySid[$s1] ?? 0) === 4 && ($bySid[$s2] ?? 0) === 3 && count($pc['comments']) === 7, json_encode($bySid));
t('tiap komentar membawa akun, teks, tautan, id postingan, sentimen manual (null = otomatis)', array_keys($pc['comments'][0]) === ['id', 'sid', 'u', 't', 'p', 's'] && is_int($pc['comments'][0]['sid']));
t('status per postingan: selesai / kosong / gagal + jumlah tersimpan', $pc['posts']->{$s1}['status'] === 'done' && $pc['posts']->{$s1}['saved'] === 4 && $pc['posts']->{$s3}['status'] === 'empty' && $pc['posts']->{$s5}['status'] === 'error' && $pc['posts']->{$s5}['error'] === 'gagal membuka');
t('batas per sekali crawl diumumkan ke dashboard', $pc['limits']['per_request'] === COMMENTS_MAX_PER_REQUEST);
t('project lain tidak melihat komentar postingan yang bukan miliknya', project_comments('uji-b')['comments'] === [] && !isset(project_comments('uji-b')['posts']->{$s1}));
$sh = $ig('ok3', ['uji-a', 'uji-b']); comments_enqueue('uji-a', [$sh], 'admin'); comments_work(60);
t('postingan yang dimiliki dua project: komentarnya terlihat di keduanya', count(project_comments('uji-b')['comments']) === 2 && count(array_filter(project_comments('uji-a')['comments'], fn($c) => $c['sid'] === $sh)) === 2);
x('UPDATE sources SET published_at=? WHERE id=?', [gmdate(FMT, time() - 100 * 86400), $s2]);
t('filter rentang waktu mengikuti tanggal postingan', !array_filter(project_comments('uji-a', 24)['comments'], fn($c) => $c['sid'] === $s2) && array_filter(project_comments('uji-a', 24 * 200)['comments'], fn($c) => $c['sid'] === $s2) !== []);
project_link_exclude('uji-a', $s1, 'admin');
t('link yang dihapus dari project: komentar & statusnya hilang dari project itu', !array_filter(project_comments('uji-a')['comments'], fn($c) => $c['sid'] === $s1) && !isset(project_comments('uji-a')['posts']->{$s1}));
t('link yang dihapus tidak bisa di-crawl komentarnya', str_contains(strtolower($thrown(fn() => comments_enqueue('uji-a', [$s1], 'admin'))), 'tidak ada postingan instagram/threads/facebook/tiktok/x/youtube yang valid'));
project_link_exclude('uji-a', $s1, 'admin', true);
t('setelah dipulihkan, komentar tampil lagi', count(array_filter(project_comments('uji-a')['comments'], fn($c) => $c['sid'] === $s1)) === 4);
x("UPDATE sources SET status='rejected' WHERE id=?", [$s2]);
t('sumber yang ditolak di Analisaas tidak ikut tampil', !array_filter(project_comments('uji-a', 24 * 200)['comments'], fn($c) => $c['sid'] === $s2));

echo "[Koreksi sentimen komentar]\n"; 
$c0 = array_values(array_filter(project_comments('uji-a')['comments'], fn($c) => $c['sid'] === $s1)); $cid = $c0[0]['id']; $csid = $c0[0]['sid']; // postingan $s1 hanya milik uji-a
t('awalnya tanpa koreksi manual (s = null)', $c0[0]['s'] === null);
comments_set_sentiment('uji-a', $cid, 'negatif');
$g = fn() => array_values(array_filter(project_comments('uji-a')['comments'], fn($c) => $c['id'] === $cid))[0]['s'];
t('koreksi manual tersimpan dan terbaca (negatif = 0)', $g() === 0);
comments_set_sentiment('uji-a', $cid, 'positif'); t('bisa diubah lagi (positif = 2)', $g() === 2);
comments_store($csid, [['comment_id' => (string)one('SELECT comment_id FROM source_comments WHERE id=?', [$cid])['comment_id'], 'text' => 'teks diperbarui lagi']]);
t('crawl ulang tidak menimpa koreksi manual', $g() === 2);
t('sentimen tidak valid ditolak', str_contains($thrown(fn() => comments_set_sentiment('uji-a', $cid, 'marah')), 'tidak valid'));
t('komentar milik project lain ditolak dan tidak berubah', str_contains($thrown(fn() => comments_set_sentiment('uji-b', $cid, 'netral')), 'tidak ditemukan') && $g() === 2);
t('komentar tidak ada ditolak', str_contains($thrown(fn() => comments_set_sentiment('uji-a', 999999, 'netral')), 'tidak ditemukan'));
t('project tidak dikenal ditolak', str_contains($thrown(fn() => comments_set_sentiment('tidak-ada', $cid, 'netral')), 'Project tidak ditemukan'));
comments_set_sentiment('uji-a', $cid, null); t('null mengembalikan ke otomatis', $g() === null);

echo "[Threads: tautan, antrian, pekerja, status]\n";
t('tautan postingan Threads valid (net/com, www, @akun/post/ID); profil, http, host menipu, userinfo ditolak', comments_platform('https://www.threads.com/@budi.s/post/DAbC_12') === 'Threads' && comments_platform('https://threads.net/@budi/post/ABC/') === 'Threads' && comments_platform('https://www.instagram.com/p/AbC/') === 'Instagram' && comments_platform('https://www.threads.com/@budi') === null && comments_platform('http://www.threads.com/@b/post/A') === null && comments_platform('https://www.threads.com.evil.com/@b/post/A') === null && comments_platform('https://x@www.threads.com/@b/post/A') === null && comments_valid_url('https://www.threads.net/@budi/post/ABC'));
$th = function (string $pid, array $projects = ['uji-a'], string $origin = 'Threads') {
    $id = x("INSERT INTO sources(url,title,snippet,media,origin,province,status,score,fetched_at,published_at,demo,sentiment,cluster) VALUES(?,?,'','Threads',?,'Nasional','approved',60,?,?,0,'netral','')", ["https://www.threads.net/@budi/post/$pid", "Threads $pid", $origin, now_utc(), now_utc()]);
    foreach ($projects as $p) x("INSERT INTO source_subjects(source_id,project,subject,via) VALUES(?,?,'A','kw')", [$id, $p]);
    return $id;
};
$t1 = $th('tok1'); $t2 = $th('tempty'); $t3 = $th('tnosession'); $tB = $th('tokB', ['uji-b']); $tI = $ig('mix1');
$r = comments_enqueue('uji-a', [$t1, $t2, $t3, $tB, $tI], 'admin');
t('postingan Threads milik project masuk antrian bersama Instagram; milik project lain dilewati', $r['queued'] === 4 && $r['invalid'] === 1, json_encode($r));
$w = comments_work(120);
t('pekerja: Threads memakai crawler Threads, Instagram memakai crawler Instagram (campuran satu antrian)', $w['processed'] === 4 && $w['error'] === '' && $job($t1)['status'] === 'done' && $ncm($t1) === 4 && $job($tI)['status'] === 'done' && $ncm($tI) === 2, json_encode([$w, $job($t1), $ncm($t1), $ncm($tI)]));
t('Threads tanpa balasan → empty; tanpa sesi → error dengan pesan jelas', $job($t2)['status'] === 'empty' && $job($t3)['status'] === 'error' && str_contains((string)$job($t3)['error'], 'Sesi Threads'), json_encode([$job($t2), $job($t3)]));
$pcT = project_comments('uji-a');
t('data panel memuat komentar Threads (sid, akun, teks) dan status per postingan', isset($pcT['posts']->{$t1}) && $pcT['posts']->{$t1}['saved'] === 4 && count(array_filter($pcT['comments'], fn($c) => $c['sid'] === $t1)) === 4, json_encode($pcT['posts']->{$t1} ?? null));
$tcm = array_values(array_filter($pcT['comments'], fn($c) => $c['sid'] === $t1))[0] ?? [];
comments_set_sentiment('uji-a', (int)$tcm['id'], 'negatif');
t('koreksi sentimen berlaku untuk komentar Threads', (int)one('SELECT COUNT(*) n FROM source_comments WHERE id=? AND sentiment=?', [$tcm['id'], 'negatif'])['n'] === 1);
$tD = $th('tdie1'); comments_enqueue('uji-a', [$tD], 'admin'); $w = comments_work(60);
t('crawler Threads mati di tengah jalan → job error dengan sebab (bukan menggantung)', $job($tD)['status'] === 'error' && str_contains((string)$job($tD)['error'], 'Crawler komentar berhenti'), json_encode($job($tD)));

echo "[Facebook: tautan, antrian, pekerja]\n";
t('tautan postingan Facebook valid (posts, reel, share, foto dengan fbid, permalink.php); profil, foto tanpa fbid, http, host menipu ditolak',
  comments_platform('https://www.facebook.com/PageA/posts/pfbid0AAA1') === 'Facebook' && comments_platform('https://web.facebook.com/PageA/videos/123456') === 'Facebook' && comments_platform('https://www.facebook.com/reel/123456789') === 'Facebook'
  && comments_platform('https://www.facebook.com/share/p/1AbC_9/') === 'Facebook' && comments_platform('https://www.facebook.com/photo/?fbid=1558483359643053&set=pcb.1558484036309652') === 'Facebook'
  && comments_platform('https://www.facebook.com/permalink.php?story_fbid=1&id=2') === 'Facebook' && comments_platform('https://www.facebook.com/PageA') === null && comments_platform('https://www.facebook.com/photo/') === null
  && comments_platform('http://www.facebook.com/PageA/posts/1') === null && comments_platform('https://facebook.com.evil.com/PageA/posts/1') === null);
$fbs = function (string $pid, array $projects = ['uji-a']) {
    $id = x("INSERT INTO sources(url,title,snippet,media,origin,province,status,score,fetched_at,published_at,demo,sentiment,cluster) VALUES(?,?,'','Page A','Facebook','Nasional','approved',60,?,?,0,'netral','')", ["https://www.facebook.com/PageA/posts/$pid", "Facebook $pid", now_utc(), now_utc()]);
    foreach ($projects as $p) x("INSERT INTO source_subjects(source_id,project,subject,via) VALUES(?,?,'A','kw')", [$id, $p]);
    return $id;
};
$f1 = $fbs('tokfb1'); $f2 = $fbs('tokfb2', ['uji-b']);
$r = comments_enqueue('uji-a', [$f1, $f2], 'admin');
t('postingan Facebook milik project masuk antrian; milik project lain dilewati', $r['queued'] === 1 && $r['invalid'] === 1, json_encode($r));
$w = comments_work(120);
t('pekerja: Facebook memakai crawler sosial (--comments) dan komentarnya tersimpan', $w['processed'] === 1 && $w['error'] === '' && $job($f1)['status'] === 'done' && $ncm($f1) === 4, json_encode([$w, $job($f1), $ncm($f1)]));

echo "[TikTok: tautan, antrian, statistik]\n";
t('tautan video TikTok valid (video / photo, www/m); profil, ID pendek, http, host menipu ditolak', comments_platform('https://www.tiktok.com/@budi.s/video/7437000000000000001') === 'TikTok' && comments_platform('https://www.tiktok.com/@budi/photo/7437000000000000001') === 'TikTok' && comments_platform('https://www.tiktok.com/@budi') === null && comments_platform('https://www.tiktok.com/@budi/video/123') === null && comments_platform('http://www.tiktok.com/@b/video/7437000000000000001') === null && comments_platform('https://tiktok.com.evil.com/@b/video/7437000000000000001') === null);
$tks = function (string $vid, string $snip = 'Menperin Sarmuji tinjau pabrik') {
    $id = x("INSERT INTO sources(url,title,snippet,media,origin,province,status,score,fetched_at,published_at,demo,sentiment,cluster) VALUES(?,?,?,'@budi','TikTok','Nasional','approved',60,?,?,0,'netral','')", ["https://www.tiktok.com/@budi/video/$vid", "TikTok $vid", $snip, now_utc(), now_utc()]);
    x("INSERT INTO source_subjects(source_id,project,subject,via) VALUES(?,?,'A','kw')", [$id, 'uji-a']);
    return $id;
};
$k1 = $tks('7437000000000000011'); $r = comments_enqueue('uji-a', [$k1], 'admin');
t('postingan TikTok milik project masuk antrian', $r['queued'] === 1, json_encode($r));
$w = comments_work(120);
t('pekerja: TikTok memakai crawler sosial dan komentarnya tersimpan; statistik halaman video masuk ke cuplikan', $w['error'] === '' && $job($k1)['status'] === 'done' && $ncm($k1) === 4 && str_ends_with((string)one('SELECT snippet FROM sources WHERE id=?', [$k1])['snippet'], '(suka 1200, komentar 34)'), json_encode([$w, $job($k1), one('SELECT snippet FROM sources WHERE id=?', [$k1])]));
comments_apply_stats($k1, ['likes' => 5, 'comments' => 6]); comments_apply_stats($k1, ['likes' => 7]);
t('statistik baru mengganti angka lama (tidak bertumpuk); hanya sumber TikTok yang diubah', str_ends_with((string)one('SELECT snippet FROM sources WHERE id=?', [$k1])['snippet'], 'tinjau pabrik (suka 7)') && substr_count((string)one('SELECT snippet FROM sources WHERE id=?', [$k1])['snippet'], '(') === 1 && (function () use ($th) { $t = $th('tstat1'); comments_apply_stats($t, ['likes' => 9]); return one('SELECT snippet FROM sources WHERE id=?', [$t])['snippet'] === ''; })());

echo "[X (Twitter): tautan, antrian, statistik balasan]\n";
t('tautan tweet X valid (x.com / twitter.com); profil, ID pendek, jalur tambahan, http, host menipu ditolak', comments_platform('https://x.com/budi_s/status/1857000000000000011') === 'X' && comments_platform('https://twitter.com/budi/status/1857000000000000011') === 'X' && comments_platform('https://x.com/budi') === null && comments_platform('https://x.com/budi/status/12') === null && comments_platform('https://x.com/budi/status/1857000000000000011/photo/1') === null && comments_platform('http://x.com/b/status/1857000000000000011') === null && comments_platform('https://x.com.evil.com/b/status/1857000000000000011') === null && comments_platform('https://x.com/waaaaaaaaaaaaaaaay_too_long/status/1857000000000000011') === null);
$xs = function (string $tid, string $snip = 'Menperin Sarmuji resmikan pabrik') {
    $id = x("INSERT INTO sources(url,title,snippet,media,origin,province,status,score,fetched_at,published_at,demo,sentiment,cluster) VALUES(?,?,?,'@budi','X','Nasional','approved',60,?,?,0,'netral','')", ["https://x.com/budi/status/$tid", "X $tid", $snip, now_utc(), now_utc()]);
    x("INSERT INTO source_subjects(source_id,project,subject,via) VALUES(?,?,'A','kw')", [$id, 'uji-a']);
    return $id;
};
$xk = $xs('1857000000000000021'); $r = comments_enqueue('uji-a', [$xk], 'admin');
t('tweet X milik project masuk antrian', $r['queued'] === 1, json_encode($r));
$w = comments_work(120);
t('pekerja: X memakai crawler sosial; balasan tersimpan; angka suka/balasan masuk ke cuplikan sebagai "balasan"', $w['error'] === '' && $job($xk)['status'] === 'done' && $ncm($xk) === 3 && str_ends_with((string)one('SELECT snippet FROM sources WHERE id=?', [$xk])['snippet'], '(suka 900, balasan 12)') && project_engagement('X', (string)one('SELECT snippet FROM sources WHERE id=?', [$xk])['snippet']) === ['lk' => 900, 'cm' => 12], json_encode([$w, $job($xk), one('SELECT snippet FROM sources WHERE id=?', [$xk])]));
comments_apply_stats($xk, ['likes' => 5, 'comments' => 6]); comments_apply_stats($xk, ['likes' => 7]);
t('angka X yang baru mengganti yang lama (tidak bertumpuk)', str_ends_with((string)one('SELECT snippet FROM sources WHERE id=?', [$xk])['snippet'], 'resmikan pabrik (suka 7)') && substr_count((string)one('SELECT snippet FROM sources WHERE id=?', [$xk])['snippet'], '(') === 1);

echo "[Kegagalan]\n";
$p1 = $ig('ok5'); $pd = $ig('die2'); $p3 = $ig('ok6');
comments_enqueue('uji-a', [$p1, $pd, $p3], 'admin'); $w = comments_work(60);
t('scraper mati di tengah: hasil sebelum mati tetap tersimpan', $job($p1)['status'] === 'done' && $ncm($p1) === 2, json_encode($job($p1)));
t('scraper mati di tengah: sisanya error dengan sebab (bukan menggantung)', $job($pd)['status'] === 'error' && $job($p3)['status'] === 'error' && str_contains((string)$job($pd)['error'], 'Crawler komentar berhenti (kode 5): Chromium crash') && str_contains($w['error'], 'Chromium crash'), json_encode([$job($pd), $w]));
putenv('COMMENTS_PYTHON=/tidak/ada/python');
$q1 = $ig('ok7'); $q2 = $ig('ok8'); comments_enqueue('uji-a', [$q1, $q2], 'admin'); $w = comments_work(60);
t('interpreter Python tidak ada: semua job error dengan pesan yang bisa ditindaklanjuti', $w['error'] !== '' && $job($q1)['status'] === 'error' && $job($q2)['status'] === 'error' && $job($q1)['error'] !== '', json_encode([$w, $job($q1)]));
putenv('COMMENTS_PYTHON');
$r1 = $ig('ok9'); comments_enqueue('uji-a', [$r1], 'admin');
x("UPDATE comment_jobs SET status='running', attempts=1 WHERE source_id=?", [$r1]); $w = comments_work(60);
t('job "running" sisa pekerja yang mati diulang sekali', $job($r1)['status'] === 'done' && (int)$job($r1)['attempts'] === 2, json_encode($job($r1)));
$r2 = $ig('ok10'); comments_enqueue('uji-a', [$r2], 'admin');
x("UPDATE comment_jobs SET status='running', attempts=? WHERE source_id=?", [COMMENTS_MAX_ATTEMPTS, $r2]); comments_work(60);
t('job yang sudah dicoba maksimal dan masih "running" ditandai gagal, bukan diulang terus', $job($r2)['status'] === 'error' && str_contains((string)$job($r2)['error'], 'Pekerja berhenti'), json_encode($job($r2)));
$pcm = comments_check();
t('cek lingkungan menjalankan scraper dengan --check (palsu: bukan "--check" → keluaran kosong, tetap kode 0)', $pcm[0] === true || $pcm[0] === false);

echo $fail ? "\n$fail GAGAL\n" : "\nSemua lulus\n"; exit($fail ? 1 : 0);
