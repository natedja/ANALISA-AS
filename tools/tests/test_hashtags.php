<?php
// Tes hashtag cloud: hashtag hanya dari isi postingan (tanpa potongan / kode HTML), diambil dari teks LENGKAP, tersimpan untuk semua platform, data lama dibersihkan & dilengkapi saat crawl ulang.
// Pakai:  php tools/tests/test_hashtags.php <root proyek>
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_ht_' . getmypid(); @mkdir("$tmp/src", 0775, true); @mkdir("$tmp/tools", 0775, true); @mkdir("$tmp/data/social_session", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
@mkdir("$tmp/projects/tes-soc", 0775, true);
file_put_contents("$tmp/projects/tes-soc/project.json", json_encode(['slug' => 'tes-soc', 'name' => 'Tokoh Uji', 'subjects' => ['A' => ['label' => 'Tokoh Uji', 'keywords' => ['Tokoh Uji'], 'search' => ['Tokoh Uji'], 'exclude' => []]]]));
file_put_contents("$tmp/.env", ""); file_put_contents("$tmp/data/social_session/threads.json", '{}'); file_put_contents("$tmp/data/social_session/facebook.json", '{}');
$now = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
foreach (['tiktok', 'x'] as $s) file_put_contents("$tmp/data/social_session/$s.json", '{}');
file_put_contents("$tmp/tools/social_crawl.py", <<<PY
import sys, json
cfg = json.loads(sys.stdin.read())
long = "Tokoh Uji " + "kata panjang sekali " * 30 + "#viral #menperinsarmuji"
U = {"threads": "https://www.threads.net/@a/post/AAA1", "facebook": "https://www.facebook.com/a/posts/123", "tiktok": "https://www.tiktok.com/@a/video/7000000000000000001", "x": "https://x.com/a/status/123456"}
seen = set()
for j in cfg["jobs"]:
    p = j["platform"]
    it = [] if p in seen else [{"url": U[p], "account": "a", "text": long + " #dari" + p, "published_at": "$now", "hashtags": ["ekstra" + p]}]
    seen.add(p)
    print(json.dumps({"id": j["id"], "platform": p, "term": j["term"], "status": "ok", "items": it, "error": ""}), flush=True)
PY);
foreach (['OPENAI_API_KEY', 'GEMINI_API_KEY', 'GNEWS_API_KEY', 'NEWSAPI_KEY', 'INSTAGRAM_ACCESS_TOKEN'] as $k) putenv("$k=");
require "$tmp/src/config.php";
foreach (['db', 'collectors', 'ai', 'pipeline', 'reports', 'projects', 'comments', 'social_crawl'] as $f) require "$tmp/src/$f.php";
function http(string $m, string $u, array $o = []): array { return [404, '', '']; }
function http_multi(array $reqs): array { return array_map(fn($r) => [404, '', ''], $reqs); }
function ok_status(array $r): bool { return $r[0] >= 200 && $r[0] < 300; }
$fail = 0; function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }


echo "-- pembacaan hashtag\n";
t('hashtag biasa, huruf kecil, unik', project_hashtags('Halo #Viral #viral #FYP_ku!') === ['viral', 'fyp_ku'], json_encode(project_hashtags('Halo #Viral #viral #FYP_ku!')));
t('kode HTML &#39; bukan hashtag', project_hashtags("Kata &#39;uji&#39; dan &amp;#39;lagi&amp;#39; &#x27;x&#x27;") === []);
t('angka saja dan bagian URL dibuang', project_hashtags('nomor #39 #2026 baca https://a.id/h#bagian') === []);
t('potongan di ujung teks dibuang', project_hashtags('isi #berita #vir…') === ['berita'] && project_hashtags('isi #vir... more') === [] && project_hashtags('isi #vir… (suka 3)') === []);
t('titik-titik di tengah kalimat tidak membuang hashtag', project_hashtags('tunggu #sabar... nanti ya') === ['sabar']);
t('hashtag menempel & lebih dari 40 huruf utuh', project_hashtags('#satu#dua ＃tiga #' . str_repeat('a', 55)) === ['satu', 'dua', 'tiga', str_repeat('a', 55)]);
$full = 'Menteri hadir ' . str_repeat('x', 120) . ' #viral';
$cut = mb_substr($full, 0, mb_strpos($full, '#') + 4);
t('data lama: judul terpotong tidak menghasilkan #vir', project_row_hashtags(['title' => $cut . '…', 'snippet' => $full, 'origin' => 'TikTok']) === ['viral']);
$s400 = str_pad('#awal ', 395, 'y ') . ' #viral'; $s400 = mb_substr($s400, 0, 400);
t('data lama: cuplikan terpotong di 400 (+ angka suka) dibuang ujungnya', project_row_hashtags(['title' => 'a', 'snippet' => $s400 . ' (suka 4, komentar 2)', 'origin' => 'TikTok']) === ['awal'], json_encode(project_row_hashtags(['title' => 'a', 'snippet' => $s400, 'origin' => 'TikTok'])));
$s380 = mb_substr(str_pad('#awal ', 376, 'y ') . ' #viral', 0, 380);
t('data lama: batas Instagram 380', project_row_hashtags(['title' => 'a', 'snippet' => $s380, 'origin' => 'Instagram']) === ['awal']);
t('awalan "Postingan Instagram #tag" tidak dihitung', project_row_hashtags(['title' => 'Postingan Instagram #dicari: hai', 'snippet' => 'hai', 'origin' => 'Instagram']) === []);
$ig = ig_item(['permalink' => 'https://www.instagram.com/p/abc/', 'caption' => str_repeat('panjang ', 70) . '#ujung #akhir', 'timestamp' => gmdate('c')], 'dicari');
t('Instagram: hashtag dari caption lengkap', $ig['hashtags'] === 'ujung akhir', $ig['hashtags']);

echo "-- Run project, semua platform\n";
$old = 'https://x.com/a/status/123456';
x("INSERT INTO sources(url,title,snippet,media,published_at,origin,status,fetched_at) VALUES(?,?,?,?,?,?,?,?)", [$old, 'Tokoh Uji #lama #vir…', 'Tokoh Uji #lama', '@a', $now, 'X', 'approved', $now]);
$rid = run_pipeline(null, 'manual', true, ['project' => 'tes-soc']);
$d = project_data('tes-soc'); $by = []; foreach ($d['data']['A'] as $r) $by[$r['u']] = $r['h'];
$log = one('SELECT log FROM runs WHERE id=?', [$rid])['log'] ?? '';
foreach (['threads' => 'threads.net', 'facebook' => 'facebook.com', 'tiktok' => 'tiktok.com', 'x' => 'x.com'] as $pf => $host) {
    $row = one("SELECT hashtags, snippet FROM sources WHERE url LIKE ?", ["https://%$host/%"]);
    $h = explode(' ', (string)($row['hashtags'] ?? ''));
    t("$pf: hashtag setelah batas potong tetap tersimpan, tanpa potongan", !array_diff(['viral', 'menperinsarmuji', "dari$pf", "ekstra$pf"], $h) && !array_diff($h, ['viral', 'menperinsarmuji', "dari$pf", "ekstra$pf", 'lama']), json_encode($h) . "\n$log");
}
t('postingan lama (sudah ada di database) dilengkapi', str_contains((string)one('SELECT hashtags FROM sources WHERE url=?', [$old])['hashtags'], 'menperinsarmuji'));
x("INSERT INTO sources(url,title,snippet,media,published_at,origin,status,fetched_at) VALUES(?,?,?,?,?,?,?,?)", ['https://x.com/b/status/999999', 'Tokoh Uji #Tokoh &#39; #vir…', 'Tokoh Uji #Tokoh', '@b', $now, 'X', 'approved', $now]);
$id = (int)one("SELECT id FROM sources WHERE url LIKE '%999999'")['id']; x('INSERT INTO source_subjects(source_id,project,subject) VALUES(?,?,?)', [$id, 'tes-soc', 'A']);
$d = project_data('tes-soc'); $r = array_values(array_filter($d['data']['A'], fn($r) => $r['id'] === $id));
t('dashboard: data lama tampil bersih', $r && $r[0]['h'] === ['tokoh'], json_encode($r));
echo $fail ? "$fail GAGAL\n" : "SEMUA LULUS\n"; exit($fail ? 1 : 0);
