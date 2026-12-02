<?php
// Tes cek silang antar sumber + provider AI ringkasan.  Pakai:  php tools/tests/test_dedupe.php <root proyek>
// Kode src/ disalin ke folder sementara, jadi database asli (data/analisaas.db) TIDAK tersentuh.
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_test_' . getmypid(); @mkdir("$tmp/src", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
require "$tmp/src/config.php";
foreach (['db','collectors','ai','pipeline','reports','demo'] as $f) require "$tmp/src/$f.php"; // http.php diganti stub di bawah

$GLOBALS['STUB'] = fn($r) => [404, '', ''];
$GLOBALS['CALLS'] = [];
function http(string $m, string $u, array $o = []): array { return http_multi([['method'=>$m,'url'=>$u]+$o])[0]; }
function http_multi(array $reqs): array { $o = []; foreach ($reqs as $i => $r) { $r['method'] = $r['method'] ?? 'GET'; $GLOBALS['CALLS'][] = $r['method'] . ' ' . $r['url']; $o[$i] = ($GLOBALS['STUB'])($r); } return $o; }
function ok_status(array $r): bool { return $r[0] >= 200 && $r[0] < 300; }

$fail = 0;
function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }
$noLog = function ($m) {};
$now = time();
$iso = fn($t) => gmdate('Y-m-d\TH:i:s\Z', $t);

echo "[url_key: tautan artikel yang sama dari sumber berbeda]\n";
$same = [
  'https://www.antaranews.com/berita/111/banjir-bekasi', 'http://antaranews.com/berita/111/banjir-bekasi/', 'https://m.antaranews.com/berita/111/banjir-bekasi?utm_source=x&fbclid=1',
  'https://antaranews.com/berita/111/banjir-bekasi#komentar', 'https://antaranews.com/berita/111/banjir-bekasi/amp', 'https://antaranews.com/berita/111/banjir-bekasi?page=all',
];
$k0 = url_key($same[0]); foreach ($same as $u) t("sama: $u", url_key($u) === $k0, url_key($u));
t('beda artikel = kunci beda', url_key('https://antaranews.com/berita/112/lain') !== $k0);
t('parameter id dipertahankan', url_key('https://x.id/read?id=5') !== url_key('https://x.id/read?id=6'));
t('urutan parameter tidak berpengaruh', url_key('https://x.id/r?a=1&b=2') === url_key('https://x.id/r?b=2&a=1'));
t('site_of: news.detik.com = www.detik.com', site_of('news.detik.com') === site_of('www.detik.com') && site_of('news.detik.com') === 'detik.com');
t('site_of: media .co.id', site_of('www.republika.co.id') === 'republika.co.id');
$ka = item_keys('https://www.detik.com/a/1', 'Banjir rendam ribuan rumah warga Bekasi', 'Detik');
$kb = item_keys('https://news.detik.com/berita/zzz', 'Banjir rendam ribuan rumah warga Bekasi - Detik.com', 'Detik.com');
t('judul sama di situs yang sama (URL beda, akhiran media) = kunci judul sama', array_intersect($ka, $kb) !== [] && count(array_intersect($ka, $kb)) === 1);
$kc = item_keys('https://www.kompas.com/b/9', 'Banjir rendam ribuan rumah warga Bekasi', 'Kompas');
t('judul sama di MEDIA BEDA tetap dihitung terpisah (sinyal "ramai")', array_intersect($ka, $kc) === []);

echo "[merge_batch: cek silang database & antar sumber]\n";
$mk = fn($u, $t, $o = []) => $o + ['url'=>$u, 'title'=>$t, 'snippet'=>'', 'media'=>'M', 'published_at'=>null, 'origin'=>'RSS', 'province_hint'=>null];
db(); $items = []; $run = [];
$st = merge_batch($items, [$mk('https://a.id/1', 'Judul berita pertama yang cukup panjang'), $mk('https://b.id/2', 'Judul berita kedua yang cukup panjang')], $run);
t('batch pertama: 2 baru', $st['new'] === 2 && count($items) === 2, json_encode($st));
$st = merge_batch($items, [$mk('https://www.a.id/1?utm_source=z', 'Judul berita pertama yang cukup panjang', ['origin'=>'News API']), $mk('https://c.id/3', 'Judul berita ketiga yang cukup panjang', ['origin'=>'News API'])], $run);
t('sumber kedua: tautan yang sama (bentuk URL beda) = duplikat antar sumber, 1 baru', $st['dup_run'] === 1 && $st['new'] === 1 && count($items) === 3, json_encode($st));
$st = merge_batch($items, [$mk('https://a.id/1', 'Judul berita pertama yang cukup panjang', ['origin'=>'Google Trends', 'trend_boost'=>40, 'cluster'=>'banjir bekasi'])], $run);
t('duplikat dari Google Trends: sinyal tren digabung ke item yang ada', $st['dup_run'] === 1 && ($items[0]['trend_boost'] ?? null) === 40 && ($items[0]['cluster'] ?? '') === 'banjir bekasi', json_encode($items[0]));
// simpan ke seen seperti run_pipeline
foreach ($items as $i) foreach ($i['_keys'] as $k) x('INSERT INTO seen(k,kind,stored,origin,seen_at) VALUES(?,?,?,?,?)', [$k, $k[0], $i['url'] === 'https://c.id/3' ? 0 : 1, $i['origin'], now_utc()]);
$items2 = []; $run2 = [];
$st = merge_batch($items2, [$mk('https://a.id/1/', 'Judul berita pertama yang cukup panjang'), $mk('https://c.id/3', 'Judul berita ketiga yang cukup panjang'), $mk('https://c.id/3', 'Judul berita ketiga yang cukup panjang', ['trend_boost'=>10, 'cluster'=>'x']), $mk('https://d.id/4', 'Judul berita keempat yang cukup panjang')], $run2);
t('crawling berikutnya: yang tersimpan (stored=1) dan yang pernah dibuang skor rendah (stored=0) sama-sama duplikat', $st['dup_db'] === 2, json_encode($st));
t('item skor-rendah boleh masuk lagi bila kini membawa sinyal tren; item baru masuk', $st['new'] === 2, json_encode($st));

x('INSERT INTO seen(k,kind,stored,origin,seen_at) VALUES(?,?,1,?,?)', [item_keys('https://r.id/x1', 'Prakiraan cuaca Jakarta hari ini', 'R')[1], 't', 'RSS', gmdate('Y-m-d\TH:i:s\Z', time() - 5 * 86400)]);
$items3 = []; $run3 = [];
$st = merge_batch($items3, [$mk('https://r.id/x2', 'Prakiraan cuaca Jakarta hari ini', ['media'=>'R']), $mk('https://r.id/x1', 'Judul lain lagi yang cukup panjang', ['media'=>'R'])], $run3);
t('judul rutin yang sama 5 hari lalu BUKAN duplikat (jendela judul 3 hari); tautan yang sama tetap dicek per URL', $st['new'] === 2, json_encode($st));

echo "[run_pipeline: sumber A lalu sumber B tidak menduplikasi]\n";
putenv('NEWSAPI_KEY=testkey'); putenv('GNEWS_API_KEY=testkey'); putenv('OPENAI_API_KEY='); putenv('GEMINI_API_KEY=');
$rss = function (array $its) use ($now) {
    $x = '<?xml version="1.0"?><rss version="2.0"><channel><title>t</title>';
    foreach ($its as [$u, $title]) $x .= '<item><title>' . htmlspecialchars($title) . '</title><link>' . htmlspecialchars($u) . '</link><description>d</description><pubDate>' . gmdate('r', $now - 600) . '</pubDate></item>';
    return $x . '</channel></rss>';
};
$GLOBALS['STUB'] = function ($r) use ($rss) {
    if ($r['url'] === 'https://www.antaranews.com/rss/terkini.xml')
        return [200, $rss([['https://www.antaranews.com/berita/111/banjir-bekasi', 'Banjir rendam ribuan rumah warga Bekasi'], ['https://www.antaranews.com/berita/112/harga-cabai', 'Harga cabai rawit naik di pasar Medan'], ['https://www.antaranews.com/berita/113/gempa-malang', 'Gempa guncang Malang, warga berhamburan keluar']]), ''];
    return [404, '', ''];
};
save_settings(['threshold'=>0, 'src_rss'=>true, 'src_newsapi'=>false, 'src_news'=>false, 'src_trends'=>false, 'src_gpt'=>false, 'src_social'=>false, 'src_firecrawl'=>false]);
$rid = run_pipeline('0930', 'manual', true);
$n1 = one('SELECT COUNT(*) n FROM sources')['n']; $log = one('SELECT log FROM runs WHERE id=?', [$rid])['log'];
t('run 1 (RSS saja): 3 sumber masuk', $n1 === 3, "n=$n1\n$log");
t('log menampilkan hitungan baru/duplikat per sumber', str_contains($log, '3 baru, 0 duplikat'), $log);

$news = fn() => json_encode(['status'=>'ok', 'articles'=>[
    ['title'=>'Banjir rendam ribuan rumah warga Bekasi', 'url'=>'https://antaranews.com/berita/111/banjir-bekasi?utm_source=newsapi', 'description'=>'x', 'source'=>['name'=>'Antara'], 'publishedAt'=>gmdate('Y-m-d\TH:i:s\Z', time() - 300)],
    ['title'=>'Harga cabai rawit naik di pasar Medan - Antara', 'url'=>'https://m.antaranews.com/amp/berita/lain-url-cabai', 'description'=>'x', 'source'=>['name'=>'Antara'], 'publishedAt'=>gmdate('Y-m-d\TH:i:s\Z', time() - 300)],
    ['title'=>'Gubernur resmikan jembatan baru penghubung dua kabupaten', 'url'=>'https://www.kompas.com/jembatan-baru', 'description'=>'x', 'source'=>['name'=>'Kompas'], 'publishedAt'=>gmdate('Y-m-d\TH:i:s\Z', time() - 300)],
]]);
$GLOBALS['STUB'] = fn($r) => str_contains($r['url'], 'newsapi.org') ? [200, $news(), ''] : [404, '', ''];
save_settings(['src_rss'=>false, 'src_newsapi'=>true]);
$rid = run_pipeline('0930', 'manual', true);
$n2 = one('SELECT COUNT(*) n FROM sources')['n']; $log = one('SELECT log FROM runs WHERE id=?', [$rid])['log'];
t('run 2 (NewsAPI saja): hanya 1 artikel benar-benar baru yang masuk (2 lainnya sudah ada dari RSS)', $n2 === 4, "n=$n2\n$log");
t('log: duplikat terhadap database terhitung', str_contains($log, 'sudah ada di database'), $log);
t('tidak ada tautan ganda di tabel sources', one('SELECT COUNT(*) n FROM (SELECT url FROM sources GROUP BY url HAVING COUNT(*)>1)')['n'] === 0);

echo "[run_pipeline: skor rendah tetap dicatat; kegagalan tidak memulai jeda; jeda berlaku]\n";
save_settings(['threshold'=>101, 'src_newsapi'=>true]);
$GLOBALS['STUB'] = fn($r) => str_contains($r['url'], 'newsapi.org') ? [200, json_encode(['status'=>'ok', 'articles'=>[['title'=>'Berita lain tentang pelabuhan yang ramai', 'url'=>'https://www.cnnindonesia.com/pelabuhan-ramai', 'description'=>'x', 'source'=>['name'=>'CNN'], 'publishedAt'=>gmdate('Y-m-d\TH:i:s\Z', time() - 300)]]]), ''] : [404, '', ''];
run_pipeline('0930', 'manual', true);
t('item skor rendah tidak masuk sources', one('SELECT COUNT(*) n FROM sources')['n'] === 4);
t('...tetapi tercatat di seen (stored=0)', (int)one("SELECT COUNT(*) n FROM seen WHERE stored=0")['n'] >= 1);
$rid = run_pipeline('0930', 'manual', true); $log = one('SELECT log FROM runs WHERE id=?', [$rid])['log'];
t('dijalankan lagi (sumber lain/ulang): item skor rendah itu dikenali sebagai duplikat', str_contains($log, '0 baru, 2 duplikat'), $log);
$rid = run_pipeline('0930', 'manual', false); $log = one('SELECT log FROM runs WHERE id=?', [$rid])['log'];
t('tanpa force: NewsAPI yang baru sukses dilewati (jeda)', str_contains($log, 'dilewati, terakhir sukses'), $log);
save_settings(['src_newsapi'=>false, 'src_news'=>true]);
$GLOBALS['STUB'] = fn($r) => [429, '{"errors":["quota"]}', ''];
$rid = run_pipeline('0930', 'manual', true); $log = one('SELECT log FROM runs WHERE id=?', [$rid])['log'];
t('GNews error 429: dicatat GAGAL', str_contains($log, 'GNews: GAGAL'), $log);
t('GNews gagal TIDAK memulai jeda (crawl_state kosong)', one("SELECT last_ok FROM crawl_state WHERE step='gnews'") === null);
t('alur lanjut tanpa crash (status run = done)', one('SELECT status FROM runs WHERE id=?', [$rid])['status'] === 'done');

echo "[ringkasan isu: deteksi & aktivasi provider AI]\n";
putenv('OPENAI_API_KEY=sk-test'); putenv('GEMINI_API_KEY=gm-test'); putenv('AI_PROVIDER=auto');
save_settings(['ai_sum_openai'=>true, 'ai_sum_gemini'=>true]);
t('kedua key terisi & aktif: urutan OpenAI lalu Gemini (AI_PROVIDER=auto)', summary_providers() === ['openai', 'gemini'], json_encode(summary_providers()));
putenv('AI_PROVIDER=gemini'); t('AI_PROVIDER=gemini: Gemini didahulukan', summary_providers() === ['gemini', 'openai']); putenv('AI_PROVIDER=auto');
save_settings(['ai_sum_openai'=>false]); t('tombol OpenAI dimatikan: hanya Gemini', summary_providers() === ['gemini']);
save_settings(['ai_sum_openai'=>true]); putenv('GEMINI_API_KEY='); t('key Gemini kosong: terdeteksi otomatis tidak aktif meski tombol menyala', summary_providers() === ['openai'] && summary_ai_info()['providers']['gemini']['active'] === false);
putenv('GEMINI_API_KEY=gm-test');
$iid = x("INSERT INTO issues(title,province,category,score,summary_status,status,approved_by,approved_at,created_at) VALUES('Banjir Bekasi','Jawa Barat','Bencana',80,'pending','approved','Admin',?,?)", [now_utc(), now_utc()]);
$sid = (int)one("SELECT id FROM sources LIMIT 1")['id']; x('INSERT INTO issue_sources VALUES(?,?)', [$iid, $sid]);
$GLOBALS['STUB'] = function ($r) {
    if (str_contains($r['url'], 'api.openai.com')) return [429, '{"error":"quota"}', ''];
    if (str_contains($r['url'], 'generativelanguage')) return [200, json_encode(['candidates'=>[['content'=>['parts'=>[['text'=>'{"p1":"Banjir terjadi.","p2":"Warga terdampak.","p3":"Evakuasi berlangsung."}']]]]]]), ''];
    return [404, '', ''];
};
summarize_issue($iid); $i = one('SELECT * FROM issues WHERE id=?', [$iid]);
t('OpenAI 429 -> otomatis pakai Gemini (cadangan); ringkasan 3 paragraf tersimpan', $i['summary_status'] === 'done' && substr_count($i['summary'], "\n\n") === 2, json_encode($i));
t('provider pembuat ringkasan tercatat', $i['summary_by'] === 'gemini', (string)$i['summary_by']);
save_settings(['ai_sum_gemini'=>false]); summarize_issue($iid, true); $i = one('SELECT * FROM issues WHERE id=?', [$iid]);
t('hanya OpenAI aktif & error -> ringkasan sementara (tidak kosong) + pesan error jelas', $i['summary_status'] === 'fallback' && trim($i['summary']) !== '' && str_contains((string)$i['summary_err'], 'OpenAI'), json_encode($i));
save_settings(['ai_sum_openai'=>false]); summarize_issue($iid, true); $i = one('SELECT * FROM issues WHERE id=?', [$iid]);
t('semua provider dinonaktifkan -> ringkasan sederhana tanpa AI (summary_by kosong)', $i['summary_status'] === 'done' && $i['summary_by'] === null && str_contains($i['summary'], 'tanpa AI'), json_encode($i));

echo $fail ? "\n$fail GAGAL\n" : "\nSEMUA LULUS\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fail ? 1 : 0);
