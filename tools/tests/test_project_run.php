<?php
// Tes tombol "Run" dashboard project (crawling khusus project + verifikasi otomatis) dan data sortir "Top post" Instagram.
// Pakai:  php tools/tests/test_project_run.php <root proyek>
// Kode src/ disalin ke folder sementara dan jaringan diganti stub, jadi database asli & API asli TIDAK tersentuh.
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_prun_' . getmypid(); @mkdir("$tmp/src", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
foreach (['tes-run' => ['Tokoh Uji', 'tokohuji'], 'lain' => ['Subjek Lain', 'subjeklain']] as $slug => [$kw, $tag]) {
    @mkdir("$tmp/projects/$slug", 0775, true);
    file_put_contents("$tmp/projects/$slug/project.json", json_encode(['slug' => $slug, 'name' => $kw, 'subjects' => ['A' => ['label' => $kw, 'keywords' => [$kw], 'search' => [$kw], 'exclude' => [], 'instagram' => ['hashtags' => [$tag]]]]]));
}
foreach (['OPENAI_API_KEY', 'GEMINI_API_KEY', 'GNEWS_API_KEY', 'NEWSAPI_KEY'] as $k) putenv("$k=");
putenv('INSTAGRAM_ACCESS_TOKEN=tok'); putenv('INSTAGRAM_ACCOUNT_ID=17841000');
require "$tmp/src/config.php";
foreach (['db', 'collectors', 'ai', 'pipeline', 'reports', 'projects'] as $f) require "$tmp/src/$f.php"; // http.php diganti stub di bawah

$GLOBALS['CALLS'] = []; $GLOBALS['LIKES'] = 10;
$iso = fn($t) => gmdate('Y-m-d\TH:i:s\Z', $t); $now = time();
$GLOBALS['STUB'] = function ($r) use ($now) {
    $u = $r['url'];
    if (str_contains($u, 'news.google.com')) {
        $it = fn($n, $t) => "<item><title>$t - Media$n</title><link>https://www.media$n.com/berita/$n</link><pubDate>" . gmdate('r', $now - 3600 * $n) . '</pubDate></item>';
        return [200, '<?xml version="1.0"?><rss><channel>' . $it(1, 'Tokoh Uji meresmikan pabrik baru di Karawang') . $it(2, 'Kritik keras untuk Tokoh Uji soal kebijakan impor') . '</channel></rss>', ''];
    }
    if (str_contains($u, 'ig_hashtag_search')) return [200, json_encode(['data' => [['id' => 'h1']]]), ''];
    if (str_contains($u, 'recent_media')) return [200, json_encode(['data' => [
        ['id' => 'p1', 'caption' => 'Kunjungan kerja #tokohuji ke kawasan industri hari ini', 'permalink' => 'https://www.instagram.com/p/AAA/', 'timestamp' => gmdate('c', $now - 7200), 'like_count' => $GLOBALS['LIKES'], 'comments_count' => 2],
        ['id' => 'p2', 'caption' => 'Dialog bersama pelaku UMKM #tokohuji sore tadi', 'permalink' => 'https://www.instagram.com/p/BBB/', 'timestamp' => gmdate('c', $now - 600), 'like_count' => 500, 'comments_count' => 40],
    ]]), ''];
    if (str_contains($u, 'graph.facebook.com')) return [200, json_encode(['id' => '17841000', 'username' => 'uji']), ''];
    return [404, '', ''];
};
function http(string $m, string $u, array $o = []): array { return http_multi([['method' => $m, 'url' => $u] + $o])[0]; }
function http_multi(array $reqs): array { $o = []; foreach ($reqs as $i => $r) { $GLOBALS['CALLS'][] = $r['url']; $o[$i] = ($GLOBALS['STUB'])($r); } return $o; }
function ok_status(array $r): bool { return $r[0] >= 200 && $r[0] < 300; }

$fail = 0;
function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }

echo "[Run project: crawling khusus project + verifikasi otomatis]\n";
x("INSERT INTO sources(url,title,snippet,media,origin,status,score,fetched_at) VALUES('https://lama.id/a','Sumber lama yang masih menunggu approval','','Lama','RSS','pending',50,?)", [now_utc()]);
$rid = run_pipeline(null, 'manual', true, ['project' => 'tes-run']);
$run = one('SELECT * FROM runs WHERE id=?', [$rid]); $log = (string)$run['log'];
t('run selesai tanpa error', $run['status'] === 'done', $log);
t('log menyebut mode Run project', str_contains($log, 'Mode: Run project "Tokoh Uji"'), $log);
t('hanya kueri project ini yang dipanggil (project lain tidak)', !array_filter($GLOBALS['CALLS'], fn($u) => stripos(urldecode($u), 'Subjek Lain') !== false || stripos($u, 'subjeklain') !== false));
t('AI web search dilewati tanpa API key (tidak menggagalkan run)', str_contains($log, 'AI web search') && str_contains($log, 'dilewati'), $log);
$new = q("SELECT * FROM sources WHERE url!='https://lama.id/a' ORDER BY id");
t('2 berita online + 2 postingan Instagram tersimpan', count($new) === 4 && count(array_filter($new, fn($s) => $s['origin'] === 'Instagram')) === 2, count($new) . ' baris');
t('semua hasil run langsung berstatus approved', !array_filter($new, fn($s) => $s['status'] !== 'approved'), json_encode(array_column($new, 'status')));
t('log mencatat jumlah terverifikasi otomatis', (bool)preg_match('/Terverifikasi otomatis: 4 sumber → \d+ isu/u', $log), $log);
$iss = q('SELECT * FROM issues');
t('isu terverifikasi dibuat atas nama "Otomatis (Run project)"', count($iss) >= 1 && !array_filter($iss, fn($i) => $i['approved_by'] !== 'Otomatis (Run project)' || $i['status'] !== 'approved'));
t('setiap sumber baru tertaut ke sebuah isu', (int)one('SELECT COUNT(DISTINCT source_id) n FROM issue_sources')['n'] === 4);
t('sumber lama yang pending tidak ikut diverifikasi', one("SELECT status FROM sources WHERE url='https://lama.id/a'")['status'] === 'pending');
t('hasil ditautkan ke subjek project ini saja', (int)one("SELECT COUNT(*) n FROM source_subjects WHERE project='tes-run'")['n'] === 4 && (int)one("SELECT COUNT(*) n FROM source_subjects WHERE project='lain'")['n'] === 0);
t('run project tidak memulai jeda kuota sumber', (int)one('SELECT COUNT(*) n FROM crawl_state')['n'] === 0);

echo "[Data dashboard: interaksi Instagram untuk sortir Top post]\n";
$d = project_data('tes-run', 720)['data']['A'];
$ig = array_values(array_filter($d, fn($q) => $q['pl'] === 1)); usort($ig, fn($a, $b) => ($b['lk'] + $b['cm']) <=> ($a['lk'] + $a['cm']));
t('postingan Instagram membawa lk & cm', count($ig) === 2 && $ig[0]['lk'] === 500 && $ig[0]['cm'] === 40 && $ig[1]['lk'] === 10 && $ig[1]['cm'] === 2, json_encode($ig));
t('berita online tidak membawa lk/cm', !array_filter($d, fn($q) => $q['pl'] === 0 && isset($q['lk'])));
t('project_engagement: tanpa angka = kosong', project_engagement('Instagram', 'caption saja') === [] && project_engagement('RSS', 'x (suka 1, komentar 2)') === []);

echo "[Run ulang: tidak ada duplikat, engagement diperbarui]\n";
$GLOBALS['LIKES'] = 9000;
$rid2 = run_pipeline(null, 'manual', true, ['project' => 'tes-run']);
$log2 = (string)one('SELECT log FROM runs WHERE id=?', [$rid2])['log'];
t('tidak ada sumber ganda', (int)one('SELECT COUNT(*) n FROM sources')['n'] === 5);
t('log run kedua: 0 terverifikasi', str_contains($log2, 'Terverifikasi otomatis: 0 sumber'), $log2);
$ig2 = array_values(array_filter(project_data('tes-run', 720)['data']['A'], fn($q) => $q['pl'] === 1)); usort($ig2, fn($a, $b) => $b['lk'] <=> $a['lk']);
t('suka postingan lama diperbarui (10 → 9000) sehingga urutan Top post berubah', $ig2[0]['lk'] === 9000 && str_contains($ig2[0]['u'], '/AAA'), json_encode($ig2));

echo "[approve_sources: dipakai juga oleh approval manual]\n";
$made = approve_sources(q("SELECT * FROM sources WHERE status='pending'"), 'Admin');
t('approval manual tetap membuat isu', count($made) === 1 && one('SELECT approved_by FROM issues WHERE id=?', [$made[0]])['approved_by'] === 'Admin');
t('approve_sources tanpa baris = tidak ada isu', approve_sources([], 'Admin') === []);
x("INSERT INTO sources(url,title,media,origin,status,score,province,fetched_at) VALUES('https://g.id/1','Gabung satu judul pertama','G','RSS','pending',40,'Bali',?),('https://g.id/2','Gabung dua judul berbeda','G','RSS','pending',60,'Riau',?)", [now_utc(), now_utc()]);
$mg = approve_sources(q("SELECT * FROM sources WHERE status='pending'"), 'Admin', true, 'Judul gabungan');
t('gabung manual: dua sumber jadi satu isu dengan judul yang diisi', count($mg) === 1 && one('SELECT title FROM issues WHERE id=?', [$mg[0]])['title'] === 'Judul gabungan' && (int)one('SELECT COUNT(*) n FROM issue_sources WHERE issue_id=?', [$mg[0]])['n'] === 2);

echo "[Run dengan rentang tanggal: hanya terbitan di dalam periode]\n";
$d3 = date('Y-m-d', $now - 3 * 86400); $d2 = date('Y-m-d', $now - 2 * 86400);
$GLOBALS['CALLS'] = [];
$GLOBALS['STUB'] = function ($r) use ($now) {
    if (!str_contains($r['url'], 'news.google.com')) return [404, '', ''];
    $it = fn($n, $t, $age) => "<item><title>$t - Per$n</title><link>https://www.per$n.com/berita/$n</link><pubDate>" . gmdate('r', $now - $age) . '</pubDate></item>';
    return [200, '<?xml version="1.0"?><rss><channel>' . $it(1, 'Tokoh Uji dalam periode yang dipilih pengguna', (int)(2.5 * 86400)) . $it(2, 'Tokoh Uji berita hari ini di luar periode', 3600) . $it(3, 'Tokoh Uji berita lama sebelum periode dimulai', 9 * 86400) . '</channel></rss>', ''];
};
$rid4 = run_pipeline(null, 'manual', true, ['project' => 'tes-run', 'win' => make_window($d3, $d2)]);
$log4 = (string)one('SELECT log FROM runs WHERE id=?', [$rid4])['log'];
t('log menyebut periode', str_contains($log4, "periode $d3 s/d $d2"), $log4);
t('kueri Google News memakai after:/before: periode', (bool)array_filter($GLOBALS['CALLS'], fn($u) => str_contains(urldecode($u), 'after:') && str_contains(urldecode($u), 'before:')));
t('hanya berita di dalam periode yang tersimpan & terverifikasi', (one("SELECT status FROM sources WHERE url LIKE '%per1.com%'")['status'] ?? '') === 'approved' && !one("SELECT id FROM sources WHERE url LIKE '%per2.com%' OR url LIKE '%per3.com%'"), $log4);
t('Instagram dilewati untuk periode lampau (Meta: 24 jam terakhir)', (bool)preg_match('/hashtag Instagram[^\n]*dilewati \(hanya menyediakan data terkini/u', $log4), $log4);
$bad = false; try { make_window(date('Y-m-d', $now - 40 * 86400), date('Y-m-d', $now)); } catch (InvalidArgumentException $e) { $bad = true; }
t('rentang lebih dari 31 hari ditolak', $bad);

echo "[Crawling biasa tidak berubah: tetap masuk antrian approval]\n";
save_settings(['src_rss' => false, 'src_instagram' => false, 'src_firecrawl' => false, 'src_news' => false, 'src_newsapi' => false, 'src_trends' => false, 'src_gpt' => false, 'src_social' => false, 'src_project' => true]);
$GLOBALS['STUB'] = fn($r) => str_contains($r['url'], 'news.google.com') ? [200, '<?xml version="1.0"?><rss><channel><item><title>Subjek Lain tampil di pameran dagang nasional - MediaX</title><link>https://www.mediax.com/berita/9</link><pubDate>' . gmdate('r', $now - 1800) . '</pubDate></item></channel></rss>', ''] : [404, '', ''];
$rid3 = run_pipeline(null, 'manual', true);
t('hasil crawling biasa berstatus pending', (one("SELECT status FROM sources WHERE url LIKE '%mediax.com%'")['status'] ?? '') === 'pending', (string)one('SELECT log FROM runs WHERE id=?', [$rid3])['log']);

array_map('unlink', array_merge(glob("$tmp/src/*"), glob("$tmp/data/*"), glob("$tmp/projects/*/*"))); foreach (glob("$tmp/projects/*") as $dd) @rmdir($dd); foreach (['src', 'data', 'projects'] as $dd) @rmdir("$tmp/$dd"); @rmdir($tmp);
echo $fail ? "\n$fail tes GAGAL\n" : "\nSemua tes lulus\n"; exit($fail ? 1 : 0);
