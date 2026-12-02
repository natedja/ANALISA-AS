<?php
// Tes ringkasan isu (dipakai ulang antar isu kembar, fallback, backfill) + web search.  Pakai:  php tools/tests/test_summary.php <root proyek>
// Kode src/ disalin ke folder sementara dengan .env palsu, jadi database & .env asli TIDAK tersentuh.
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_sum_' . getmypid(); @mkdir("$tmp/src", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
file_put_contents("$tmp/.env", "OPENAI_API_KEY=sk-test\nAI_PROVIDER=auto\n");
require "$tmp/src/config.php";
foreach (['db','collectors','ai','pipeline','reports','demo'] as $f) require "$tmp/src/$f.php";

$GLOBALS['CALLS'] = []; $GLOBALS['CHAT'] = [200, ['p1'=>'Banjir merendam permukiman.','p2'=>'Ratusan warga mengungsi.','p3'=>'Air mulai surut.']]; $GLOBALS['WEB'] = [200, []];
function http(string $m, string $u, array $o = []): array { return http_multi([['method'=>$m,'url'=>$u]+$o])[0]; }
function http_multi(array $reqs): array {
    $o = [];
    foreach ($reqs as $i => $r) {
        $u = $r['url']; $GLOBALS['CALLS'][] = $u;
        if (str_contains($u, '/chat/completions')) { [$c, $j] = $GLOBALS['CHAT']; $o[$i] = [$c, json_encode($c === 200 ? ['choices'=>[['message'=>['content'=>json_encode($j)]]]] : ['error'=>['message'=>'quota']]), '']; }
        elseif (str_contains($u, '/responses')) { [$c, $out] = $GLOBALS['WEB']; $o[$i] = [$c, json_encode($c === 200 ? ['output'=>$out] : ['error'=>['message'=>'quota']]), '']; }
        else $o[$i] = [200, '<html><body><p>Isi artikel contoh tentang banjir di Bekasi yang merendam rumah.</p></body></html>', ''];
    }
    return $o;
}
function ok_status(array $r): bool { return $r[0] >= 200 && $r[0] < 300; }
$fail = 0;
function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }
$nChat = fn() => count(array_filter($GLOBALS['CALLS'], fn($u) => str_contains($u, '/chat/completions')));
$noLog = function ($m) {};
function mk_issue(string $title, string $prov): int {
    $iid = x('INSERT INTO issues(title,province,category,score,summary_status,status,approved_by,approved_at,created_at) VALUES(?,?,?,?,?,?,?,?,?)', [$title, $prov, 'Bencana', 50, 'pending', 'approved', 'Admin', now_utc(), now_utc()]);
    $sid = x('INSERT INTO sources(url,title,snippet,media,published_at,origin,province,status,score,fetched_at) VALUES(?,?,?,?,?,?,?,?,?,?)', ["https://x.id/" . uniqid(), "$title ($prov)", 'Cuplikan berita.', 'Media', now_utc(), 'RSS', $prov, 'approved', 50, now_utc()]);
    x('INSERT INTO issue_sources VALUES(?,?)', [$iid, $sid]); return $iid;
}

echo "[ringkasan: isu yang sama antar daerah tidak dibuat ulang]\n";
$a = mk_issue('Banjir rendam Bekasi', 'Jawa Barat'); $b = mk_issue('Banjir rendam Bekasi', 'DKI Jakarta'); $c = mk_issue('Gempa guncang Cianjur', 'Jawa Barat');
t('isu pertama dibuat dengan AI', summarize_issue($a) === 'ai' && $nChat() === 1);
$ra = one('SELECT * FROM issues WHERE id=?', [$a]);
t('status done + summary_by openai + 3 paragraf', $ra['summary_status'] === 'done' && $ra['summary_by'] === 'openai' && count(explode("\n\n", $ra['summary'])) === 3, json_encode($ra));
t('isu kembar di daerah lain: disalin, TANPA panggilan AI', summarize_issue($b) === 'shared' && $nChat() === 1);
$rb = one('SELECT * FROM issues WHERE id=?', [$b]);
t('ringkasan isu kembar sama persis', $rb['summary'] === $ra['summary'] && $rb['summary_status'] === 'done');
t('isu yang sudah punya ringkasan dilewati', summarize_issue($a) === 'skip' && $nChat() === 1);
t('tombol "Buat ulang" (force) memang membuat ulang', summarize_issue($a, true) === 'ai' && $nChat() === 2);
t('isu berbeda tidak ikut disalin', summarize_issue($c) === 'ai' && $nChat() === 3);

echo "[ringkasan: AI gagal tetap menghasilkan ringkasan sementara, bisa dicoba lagi]\n";
$GLOBALS['CHAT'] = [429, []];
$d = mk_issue('Kebakaran pasar Medan', 'Sumatera Utara');
t('AI gagal -> fallback (tidak kosong)', summarize_issue($d) === 'fallback');
$rd = one('SELECT * FROM issues WHERE id=?', [$d]);
t('status fallback, summary terisi, error tercatat', $rd['summary_status'] === 'fallback' && trim($rd['summary']) !== '' && str_contains((string)$rd['summary_err'], 'OpenAI'), json_encode($rd));
t('ringkasan sementara tidak disalin ke isu lain', find_shared_summary(['id'=>0,'title'=>'Kebakaran pasar Medan'], true) === null);
t('fallback tidak dihitung "kosong" tapi bisa diulang', summary_missing_count() === 0 && summary_missing_count(true) === 1);
$GLOBALS['CHAT'] = [200, ['p1'=>'Api padam.','p2'=>'Kerugian besar.','p3'=>'Polisi menyelidiki.']];
$r = backfill_summaries(50, 60, true);
t('backfill mengulang fallback sampai jadi ringkasan AI', $r['ai'] === 1 && one('SELECT summary_status s FROM issues WHERE id=?', [$d])['s'] === 'done', json_encode($r));

echo "[backfill: isu kosong/error/macet dilengkapi, isu kembar cukup disalin]\n";
$e1 = mk_issue('Harga cabai naik', 'Jawa Timur'); $e2 = mk_issue('Harga cabai naik', 'Bali'); $e3 = mk_issue('Pemadaman listrik Palembang', 'Sumatera Selatan'); $e4 = mk_issue('Longsor Banjarnegara', 'Jawa Tengah');
x("UPDATE issues SET summary_status='error', summary='Gagal membuat ringkasan: Call to undefined function summary_providers()' WHERE id=?", [$e3]);
x("UPDATE issues SET summary_status='working', summary_at=? WHERE id=?", [cutoff('-30 minute'), $e4]);
t('terhitung kosong: pending + error + working macet', summary_missing_count() === 4, 'jumlah ' . summary_missing_count());
$before = $nChat(); $r = backfill_summaries(50, 60);
t('semua terisi, 0 tersisa', $r['left'] === 0 && summary_missing_count() === 0, json_encode($r));
t('isu kembar (Harga cabai naik) hanya 1 panggilan AI → total 3 panggilan untuk 4 isu', $nChat() - $before === 3 && $r['shared'] === 1, 'panggilan ' . ($nChat() - $before) . ' ' . json_encode($r));
t('working yang baru (< 10 menit) tidak diganggu', (function () { $i = mk_issue('Isu sedang berjalan', 'Aceh'); x("UPDATE issues SET summary_status='working', summary_at=? WHERE id=?", [now_utc(), $i]); return summary_missing_count() === 0; })());
$GLOBALS['CHAT'] = [429, []]; foreach (['Isu A kosong satu', 'Isu B kosong dua', 'Isu C kosong tiga', 'Isu D kosong empat', 'Isu E kosong lima'] as $k => $tt) mk_issue($tt, 'Bali');
$before = $nChat(); $r = backfill_summaries(50, 60);
t('AI bermasalah: berhenti setelah 3 kegagalan beruntun (hemat kuota)', $nChat() - $before === 3, 'panggilan ' . ($nChat() - $before));
t('sisanya tetap punya ringkasan sementara / menunggu, bukan kosong', (int)one("SELECT COUNT(*) n FROM issues WHERE summary_status='fallback' AND trim(summary)!=''")['n'] === 3);
t('lock mencegah dua backfill bersamaan', (function () { $l = fopen(DATA . '/summary.lock', 'c'); flock($l, LOCK_EX); $r = backfill_summaries(5, 5); flock($l, LOCK_UN); return $r['busy'] === true; })());

echo "[web search: hanya berita nyata yang tercrawl]\n";
$GLOBALS['CHAT'] = [200, ['p1'=>'x','p2'=>'y','p3'=>'z']];
$msg = fn(string $txt, array $cites) => [['type'=>'web_search_call'], ['type'=>'message', 'content'=>[['type'=>'output_text', 'text'=>$txt, 'annotations'=>array_map(fn($c) => ['type'=>'url_citation', 'url'=>$c[0], 'title'=>$c[1]], $cites)]]]];
$json = json_encode(['items'=>[
    ['title'=>'Banjir rendam ratusan rumah di Bekasi', 'url'=>'https://www.kompas.com/banjir-bekasi?utm_source=openai', 'media'=>'Kompas', 'province'=>'Jawa Barat', 'published'=>gmdate('Y-m-d'), 'snippet'=>'Banjir.'],
    ['title'=>'Berita karangan model yang tidak ada', 'url'=>'http://127.0.0.1:9/fake-article-xyz', 'media'=>'Palsu', 'province'=>'Bali'],
    ['title'=>'Halaman Google Trends bukan berita', 'url'=>'https://trends.google.com/trends/explore?q=a', 'media'=>'G', 'province'=>'Nasional'],
]]);
$GLOBALS['WEB'] = [200, $msg($json, [['https://www.kompas.com/banjir-bekasi', 'Banjir rendam ratusan rumah di Bekasi']])];
$logs = []; $L = function ($m) use (&$logs) { $logs[] = $m; };
$items = col_gpt($L);
t('tautan hasil pencarian (sitasi) lolos, utm dibuang', count($items) === 1 && $items[0]['url'] === 'https://www.kompas.com/banjir-bekasi', json_encode(array_column($items, 'url')));
t('tautan karangan model & halaman Google Trends dibuang', !array_filter($items, fn($i) => str_contains($i['url'], '127.0.0.1') || str_contains($i['url'], 'trends.google')));
t('hint provinsi, media, origin, tanggal terbit terbaca', $items && $items[0]['province_hint'] === 'Jawa Barat' && $items[0]['media'] === 'Kompas' && $items[0]['origin'] === 'GPT Web Search' && !empty($items[0]['published_at']));
t('log mencatat jumlah jawaban/sitasi/kandidat', (bool)array_filter($logs, fn($l) => str_contains($l, 'sitasi') && str_contains($l, 'tautan nyata')), implode(' | ', $logs));
$GLOBALS['WEB'] = [200, $msg('Hari ini ramai: banjir di Bekasi dan gempa di Cianjur (tidak ada format JSON).', [['https://www.detik.com/jabar/banjir-bekasi-123', 'Banjir Bekasi rendam permukiman, warga mengungsi'], ['https://www.cnnindonesia.com', 'CNN']])];
$items = col_gpt($noLog);
t('jawaban bukan JSON: tetap ada hasil dari sitasi (judul informatif), situs-saja ditolak', count($items) === 1 && $items[0]['url'] === 'https://www.detik.com/jabar/banjir-bekasi-123', json_encode(array_column($items, 'url')));
$GLOBALS['WEB'] = [200, $msg('Tidak ada isu.', [])]; $logs = [];
$callsBefore = count($GLOBALS['CALLS']); $items = col_gpt($L);
t('benar-benar kosong: [] + dicoba ulang sekali + cuplikan jawaban di log', $items === [] && count($GLOBALS['CALLS']) - $callsBefore === 2 && (bool)array_filter($logs, fn($l) => str_contains($l, 'cuplikan jawaban')), implode(' | ', $logs));
$GLOBALS['WEB'] = [429, []];
t('semua provider error -> exception dengan pesan jelas', (function () use ($noLog) { try { col_gpt($noLog); return false; } catch (RuntimeException $e) { return str_contains($e->getMessage(), 'OpenAI HTTP 429'); } })());

echo "[pipeline: hasil web search tidak dibuang ambang skor]\n";
save_settings(['src_rss'=>false,'src_news'=>false,'src_newsapi'=>false,'src_trends'=>false,'src_firecrawl'=>false,'src_social'=>false,'src_gpt'=>true,'threshold'=>67,'quota_cooldown_min'=>0]);
$GLOBALS['CHAT'] = [404, []];
$GLOBALS['WEB'] = [200, $msg(json_encode(['items'=>[['title'=>'Pemprov Bali resmikan jalan baru di Denpasar', 'url'=>'https://www.antaranews.com/berita/9/jalan-bali', 'media'=>'Antara', 'province'=>'Bali']]]), [['https://www.antaranews.com/berita/9/jalan-bali', 'Pemprov Bali resmikan jalan baru di Denpasar']])];
$rid = run_pipeline('0930', 'manual', true);
$row = one("SELECT * FROM sources WHERE url LIKE '%jalan-bali%'");
t('hasil web search masuk antrian approval walau skor < ambang 67', $row && $row['status'] === 'pending' && $row['score'] < 67, $row ? json_encode($row) : one('SELECT log FROM runs WHERE id=?', [$rid])['log']);
t('log menyebut hasil web search yang dimasukkan di bawah ambang', str_contains((string)one('SELECT log FROM runs WHERE id=?', [$rid])['log'], 'hasil web search'));

echo $fail ? "\n$fail GAGAL\n" : "\nSEMUA LULUS\n";
exit($fail ? 1 : 0);
