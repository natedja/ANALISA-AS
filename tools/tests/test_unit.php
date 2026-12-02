<?php
// Unit test: php test_unit.php <root proyek>
$root = $argv[1];
require "$root/src/config.php";
foreach (['db','collectors','ai','pipeline','reports','demo'] as $f) require "$root/src/$f.php";
$GLOBALS['STUB'] = fn($u) => [404, '', ''];
function http(string $m, string $u, array $o = []): array { return http_multi([['method'=>$m,'url'=>$u]+$o])[0]; }
function http_multi(array $reqs): array { $o = []; foreach ($reqs as $i => $r) $o[$i] = ($GLOBALS['STUB'])($r['url']); return $o; }
function ok_status(array $r): bool { return $r[0] >= 200 && $r[0] < 300; }

$fail = 0;
function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }

echo "[detect_province: nama provinsi yang memuat nama provinsi lain]\n";
foreach ([
  ['Pemprov Kepulauan Riau resmikan jembatan baru', 'Kepulauan Riau'],
  ['Banjir di Pekanbaru, Riau, rendam permukiman', 'Riau'],
  ['Gubernur Papua Barat Daya lantik pejabat', 'Papua Barat Daya'],
  ['Pemkab di Papua Barat gelar festival', 'Papua Barat'],
  ['Warga Papua Selatan menanti jalan trans', 'Papua Selatan'],
  ['Gempa guncang Maluku Utara pagi ini', 'Maluku Utara'],
  ['Festival budaya digelar di Ambon, Maluku', 'Maluku'],
  ['Harga cabai naik di berbagai daerah', 'Nasional'],
] as [$txt, $exp]) { $got = detect_province($txt); t("$exp <= \"$txt\"", $got === $exp, "dapat $got"); }

echo "[heuristic: hint provinsi]\n";
$mk = fn($o) => $o + ['url'=>'https://x.id/a','title'=>'Banjir besar rendam ratusan rumah warga','snippet'=>'','media'=>'M','published_at'=>null,'origin'=>'News API','province_hint'=>null];
$r = heuristic([$mk(['province_hint'=>'Riau','hint_soft'=>true,'title'=>'Gempa guncang Sumatera Barat, warga Padang panik'])]);
t('hint lunak (query News API) kalah oleh provinsi yang jelas di teks', $r[0]['province'] === 'Sumatera Barat', 'dapat ' . $r[0]['province']);
$r = heuristic([$mk(['province_hint'=>'Riau','hint_soft'=>true,'title'=>'Warga mengeluhkan harga beras yang terus naik'])]);
t('hint lunak dipakai bila teks tidak menyebut provinsi', $r[0]['province'] === 'Riau', 'dapat ' . $r[0]['province']);
$r = heuristic([$mk(['province_hint'=>'Bali','title'=>'Pelabuhan Surabaya ramai menjelang libur'])]);
t('hint tegas (geo Trends / feed regional) tidak ditimpa', $r[0]['province'] === 'Bali', 'dapat ' . $r[0]['province']);
$r = heuristic([$mk(['cluster'=>'banjir bandang','title'=>'Banjir besar rendam ratusan rumah warga'])]);
t('cluster bawaan collector dipertahankan', $r[0]['cluster'] === 'banjir bandang', 'dapat ' . $r[0]['cluster']);

echo "[is_content_link]\n";
foreach (['https://trends.google.com/trends/explore?q=a'=>false,'https://www.google.com/trends/x'=>false,'https://www.google.com/search?q=a'=>false,'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc'=>false,'javascript:alert(1)'=>false,
  'https://www.kompas.com/banjir'=>true,'https://x.com/a/status/1'=>true,'https://blog.contoh.id/post'=>true,'https://www.tiktok.com/@a/video/1'=>true] as $u => $ok)
    t("link $u " . ($ok ? 'diterima' : 'ditolak'), is_content_link($u) === $ok);
echo "[col_trends: sumber = link berita, bukan Google Trends]\n";
$calls = ['now'=>0,'news'=>0]; $nd = fn($tok) => $tok;
$GLOBALS['STUB'] = function ($u) use (&$calls) {
    parse_str(parse_url($u, PHP_URL_QUERY), $q);
    if (($q['engine'] ?? '') === 'google_trends_trending_now') {
        $calls['now']++;
        $ts = [['query'=>'tanpa berita','search_volume'=>999999,'increase_percentage'=>900,'news_page_token'=>'tokB'],
               ['query'=>'banjir bekasi','search_volume'=>5000,'increase_percentage'=>400,'news_page_token'=>'tokA'],
               ['query'=>'tanpa token','search_volume'=>9000,'increase_percentage'=>100]];
        for ($i = 0; $i < 12; $i++) $ts[] = ['query'=>"tren $i",'search_volume'=>10 + $i,'increase_percentage'=>50,'news_page_token'=>'tokC'];
        return [200, json_encode(['trending_searches'=>$ts]), ''];
    }
    if (($q['engine'] ?? '') === 'google_trends_news') {
        $calls['news']++;
        $tok = $q['page_token'] ?? '';
        $news = $tok === 'tokA' ? [
            ['title'=>'Banjir rendam Bekasi, ribuan warga mengungsi','link'=>'https://www.kompas.com/banjir-bekasi','source'=>'Kompas','date'=>'2026-10-22 08:00'],
            ['title'=>'Lihat tren banjir bekasi di Google Trends','link'=>'https://trends.google.com/trends/explore?q=banjir','source'=>'Google Trends','date'=>'2026-10-22 08:00'],
        ] : ($tok === 'tokC' ? [['title'=>'Berita contoh untuk tren ke sekian','link'=>'https://contoh.id/' . $calls['news'],'source'=>'Contoh','date'=>'2026-10-22 08:00']] : []);
        return [200, json_encode(['news'=>$news]), ''];
    }
    return [404, '', ''];
};
$logs = []; $items = col_trends(['trends_per_province'=>false], function ($m) use (&$logs) { $logs[] = $m; });
$A = array_values(array_filter($items, fn($i) => $i['cluster'] === 'banjir bekasi'));
t('tren menghasilkan item berita', count($A) === 1, 'jumlah ' . count($A));
t('url = link berita, bukan trends.google.com', $A && $A[0]['url'] === 'https://www.kompas.com/banjir-bekasi', $A ? $A[0]['url'] : 'kosong');
t('media = nama media berita', $A && $A[0]['media'] === 'Kompas', $A ? $A[0]['media'] : '');
t('judul = judul berita', $A && str_starts_with($A[0]['title'], 'Banjir rendam Bekasi'), $A ? $A[0]['title'] : '');
t('tidak ada satu pun url trends.google.*', !array_filter($items, fn($i) => str_contains($i['url'], 'trends.google.')));
t('tren tanpa berita dilewati & dicatat di log', !array_filter($items, fn($i) => $i['cluster'] === 'tanpa berita') && (bool)array_filter($logs, fn($l) => str_contains($l, 'dilewati')), implode(' | ', $logs));
t('hanya TRENDS_PER_GEO tren teratas (volume) yang diambil beritanya', $calls['news'] <= 10, 'panggilan berita ' . $calls['news']);
t('origin tetap Google Trends & hint provinsi = Nasional', $A && $A[0]['origin'] === 'Google Trends' && $A[0]['province_hint'] === 'Nasional');

echo $fail ? "\n$fail GAGAL\n" : "\nSEMUA LULUS\n";
exit($fail ? 1 : 0);
