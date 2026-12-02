<?php
// Tes sisi PHP: antrian browser (status, postingan komentar yang ditunda, batas waktu Run), komentar TikTok tanpa duplikat, dan akses layar VNC (hanya administrator utama).
// Pakai:  php tools/tests/test_browser_queue.php <root proyek>  — memakai salinan sementara + crawler Python PALSU; menjalankan php -S; tidak butuh browser/internet/akun.
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_bq_' . getmypid(); foreach (['src', 'tools', 'public', 'data/browser_queue', 'data/social_session', 'projects/uji-a'] as $d) @mkdir("$tmp/$d", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
copy("$root/public/api.php", "$tmp/public/api.php");
file_put_contents("$tmp/projects/uji-a/project.json", json_encode(['slug' => 'uji-a', 'name' => 'Uji A', 'subjects' => ['A' => ['label' => 'Sarmuji', 'keywords' => ['Sarmuji'], 'search' => ['Sarmuji']]]]));
file_put_contents("$tmp/.env", "ADMIN_PASSWORD=rahasia-utama\nBROWSER_QUEUE_WAIT=30\n");
file_put_contents("$tmp/tools/social_crawl.py", <<<'PY'
import sys, json, os, time
raw = json.loads(sys.stdin.read() or "[]"); base = os.path.join(os.path.dirname(__file__), "..")
mode = open(os.path.join(base, "mode.txt")).read().strip()
def out(o): print(json.dumps(o), flush=True)
if "--comments" in sys.argv:
    if mode == "full": out({"queue": "wait", "behind": "pencarian"}); [out({"id": p["id"], "status": "deferred", "reason": "queue", "comments": []}) for p in raw]
    elif mode == "yield":
        flag = os.path.join(base, "yielded")
        for n, p in enumerate(raw):
            if n >= 2 and not os.path.exists(flag): out({"id": p["id"], "status": "deferred", "reason": "yield", "comments": []})
            else: out({"id": p["id"], "status": "success", "comments": [{"comment_id": "c%d" % p["id"], "username": "a", "text": "komentar"}]})
        open(flag, "w").close()
else:
    out({"queue": "wait", "behind": "komentar TikTok"}); time.sleep(8); out({"queue": "start"}); time.sleep(0.2)
    for j in raw["jobs"]: out({"id": j["id"], "platform": j["platform"], "status": "no_results", "items": []})
PY);
require "$tmp/src/config.php";
foreach (['db','http','collectors','ai','pipeline','reports','demo','instagram','projects','comments','social_crawl'] as $f) require_once "$tmp/src/$f.php";
$fail = 0; $mode = fn(string $m) => file_put_contents("$tmp/mode.txt", $m);
function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }
project_schema(); project_excluded_schema(); comments_schema();
$src = function (string $vid) { $id = x("INSERT INTO sources(url,title,snippet,media,origin,province,status,score,fetched_at,published_at,demo,sentiment,cluster) VALUES(?,?,'','@b','TikTok','Nasional','approved',60,?,?,0,'netral','')", ["https://www.tiktok.com/@b/video/$vid", "T $vid", now_utc(), now_utc()]);
    x("INSERT INTO source_subjects(source_id,project,subject,via) VALUES(?,'uji-a','A','kw')", [$id]); return $id; };
$st = fn() => array_column(q('SELECT status, COUNT(*) n FROM comment_jobs GROUP BY status'), 'n', 'status');

echo "[Status antrian browser]\n";
t('antrian kosong', browser_queue_status() === ['active' => null, 'waiting' => []]);
$mk = function (string $name, string $label, string $state) { $p = DATA . "/browser_queue/$name.json"; file_put_contents($p, json_encode(['label' => $label, 'state' => $state])); $h = fopen($p, 'r'); return $h; };
$a = $mk('001', 'komentar TikTok', 'active'); flock($a, LOCK_EX); $b = $mk('002', 'pencarian', 'waiting'); flock($b, LOCK_EX); $dead = $mk('000', 'mati', 'active');
t('yang aktif & menunggu terbaca; tiket proses mati diabaikan', browser_queue_status() === ['active' => 'komentar TikTok', 'waiting' => ['pencarian']], json_encode(browser_queue_status()));
fclose($a); fclose($b); fclose($dead); array_map('unlink', glob(DATA . '/browser_queue/*.json'));

echo "[Komentar ditunda karena antrian]\n";
$ids = array_map(fn($i) => $src("743700000000000010$i"), [1, 2, 3, 4]);
comments_enqueue('uji-a', $ids, 'admin'); $mode('full'); $w = comments_work(60);
t('antrian browser penuh: semua kembali menunggu, bukan gagal, percobaan tidak dihitung', $st() === ['queued' => 4] && $w['processed'] === 0 && str_contains($w['error'], 'tetap menunggu') && (int)one('SELECT MAX(attempts) n FROM comment_jobs')['n'] === 0, json_encode([$w, $st()]));
$mode('yield'); $w = comments_work(60);
t('memberi giliran di tengah jalan: sisanya diteruskan sampai selesai', $st() === ['done' => 4] && $w['error'] === '' && $w['processed'] === 4, json_encode([$w, $st()]));

echo "[Komentar TikTok tanpa duplikat]\n";
$s = $ids[0]; x('DELETE FROM source_comments');
comments_store($s, [['comment_id' => 'lama', 'username' => 'Siti Nurhaliza', 'text' => 'Setuju sekali']]);
x("UPDATE source_comments SET sentiment='positif'");
$n = comments_store($s, [['comment_id' => '999', 'username' => 'siti.n', 'nickname' => 'Siti Nurhaliza', 'text' => 'Setuju sekali']]);
$r = q('SELECT comment_id, username, sentiment FROM source_comments');
t('komentar lama (nama tampilan) diperbarui di tempat; koreksi sentimen tetap', $n === 0 && $r === [['comment_id' => '999', 'username' => 'siti.n', 'sentiment' => 'positif']], json_encode([$n, $r]));
comments_store($s, [['comment_id' => '999', 'username' => 'siti.n', 'nickname' => 'Siti Nurhaliza', 'text' => 'Setuju sekali']]);
t('crawl ulang tidak menggandakan', (int)one('SELECT COUNT(*) n FROM source_comments')['n'] === 1);

echo "[Run project menunggu giliran]\n";
$logs = []; $mode('x'); $t0 = time();
$res = social_crawl_exec([[1, 'x', 'Sarmuji']], -52, function ($m) use (&$logs) { $logs[] = $m; }); // batas tanpa antrian = 8 detik; menunggu giliran menambah batas
t('waktu menunggu tidak memotong crawler; log menjelaskan', count($res) === 1 && time() - $t0 >= 8 && str_contains(implode("\n", $logs), 'menunggu giliran browser (sedang berjalan: komentar TikTok)') && str_contains(implode("\n", $logs), 'giliran browser didapat'), json_encode([$res, $logs]));

echo "[Layar VNC: hanya administrator utama]\n";
file_put_contents(DATA . '/tiktok_vnc.pass', "sandiVNC\n");
x("INSERT INTO users(username,password_hash,role,active,created_at) VALUES('admin2',?,'admin',1,?),('biasa',?,'user',1,?)", [password_hash('pw-admin2x', PASSWORD_DEFAULT), now_utc(), password_hash('pw-biasaxx', PASSWORD_DEFAULT), now_utc()]);
$port = 8000 + (getmypid() % 900) + 50;
$boot = function () use ($tmp, $port) { $p = proc_open(['php', '-S', "127.0.0.1:$port", '-t', "$tmp/public"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pp); usleep(700000); return $p; };
$req = function (string $route, string $cookie = '', array $hdr = [], ?array $body = null) use ($port) {
    $h = array_merge(["Content-Type: application/json"], $hdr); if ($cookie !== '') $h[] = "Cookie: $cookie";
    $resp = file_get_contents("http://127.0.0.1:$port/api.php?r=$route", false, stream_context_create(['http' => ['method' => $body === null ? 'GET' : 'POST', 'header' => implode("\r\n", $h), 'content' => $body === null ? '' : json_encode($body), 'ignore_errors' => true]]));
    $hs = $http_response_header; preg_match('~ (\d{3})~', $hs[0], $m); $ck = ''; foreach ($hs as $x) if (preg_match('~^Set-Cookie: (ams=[^;]+)~i', $x, $c)) $ck = $c[1];
    return ['code' => (int)$m[1], 'body' => (string)$resp, 'json' => json_decode((string)$resp, true), 'cookie' => $ck, 'headers' => implode("\n", $hs)];
};
$srv = $boot();
$login = fn(string $u, string $p) => $req('login', '', [], ['username' => $u, 'password' => $p])['cookie'];
$main = $login('admin', 'rahasia-utama'); $a2 = $login('admin2', 'pw-admin2x'); $usr = $login('biasa', 'pw-biasaxx');
t('tiga akun bisa masuk', $main !== '' && $a2 !== '' && $usr !== '', json_encode([$main, $a2, $usr]));
$r = $req('vnc/status', $main);
t('administrator utama: status + kata sandi VNC, tidak disimpan cache', $r['code'] === 200 && ($r['json']['password'] ?? '') === 'sandiVNC' && stripos($r['headers'], 'no-store') !== false && isset($r['json']['queue']), $r['code'] . ' ' . $r['body']);
t('vnc/auth administrator utama: 204', $req('vnc/auth', $main)['code'] === 204);
$deny = true; $seen = [];
foreach (['admin lain' => $a2, 'user' => $usr, 'tanpa login' => '', 'cookie palsu' => 'ams=palsu'] as $k => $c) foreach (['vnc/auth', 'vnc/status'] as $rt) { $r = $req($rt, $c); $seen["$k $rt"] = $r['code']; if (!in_array($r['code'], [401, 403], true) || str_contains($r['body'], 'sandiVNC')) $deny = false; }
t('admin lain, user, tanpa login, cookie palsu: ditolak tanpa kata sandi', $deny, json_encode($seen));
t('asal sama diterima', $req('vnc/auth', $main, ["X-Original-Origin: http://127.0.0.1:$port"])['code'] === 204);
t('asal situs lain / subdomain / "null" ditolak', $req('vnc/auth', $main, ['X-Original-Origin: https://jahat.example'])['code'] === 403 && $req('vnc/auth', $main, ['X-Original-Origin: https://sub.127.0.0.1'])['code'] === 403 && $req('vnc/auth', $main, ['X-Original-Origin: null'])['code'] === 403);
t('meta: tombol hanya untuk administrator utama', $req('meta', $main)['json']['vnc'] === true && $req('meta', $a2)['json']['vnc'] === false && $req('meta', $usr)['json']['vnc'] === false);
proc_terminate($srv); proc_close($srv);
file_put_contents("$tmp/.env", "ADMIN_PASSWORD=rahasia-utama\nTIKTOK_ENGINE=playwright\n"); $srv = $boot();
t('mesin bukan Pydoll: layar VNC dinonaktifkan', $req('vnc/status', $login('admin', 'rahasia-utama'))['code'] === 403);
proc_terminate($srv); proc_close($srv);
file_put_contents("$tmp/.env", "ADMIN_PASSWORD=\n"); $srv = $boot();
t('tanpa ADMIN_PASSWORD (aplikasi terbuka): layar VNC tetap tertutup', $req('vnc/status')['code'] === 403 && $req('vnc/auth')['code'] === 403 && $req('meta')['json']['vnc'] === false);
proc_terminate($srv); proc_close($srv);
exec('rm -rf ' . escapeshellarg($tmp));
echo $fail ? "\n$fail GAGAL\n" : "\nSemua lulus\n"; exit($fail ? 1 : 0);
