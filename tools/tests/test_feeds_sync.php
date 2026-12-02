<?php
// Tes sinkron daftar RSS (php cron.php feeds sync): feed aktif ditambah, duplikat dilewati, feed mati diganti feed aktif (dari <link rel=alternate> beranda atau pola /feed), feed mati tanpa pengganti dilaporkan, dry-run tidak menulis.
// Pakai:  php tools/tests/test_feeds_sync.php <root proyek>   — memakai salinan sementara + server PHP lokal; data asli TIDAK tersentuh.
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_fs_' . getmypid(); @mkdir("$tmp/src", 0775, true); @mkdir("$tmp/data", 0775, true); @mkdir("$tmp/www", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
file_put_contents("$tmp/.env", "");
$rss = fn($t) => '<?xml version="1.0"?><rss version="2.0"><channel><title>x</title><item><title>Berita ' . $t . ' satu</title><link>http://h/' . $t . '/1</link><description>d</description><pubDate>Thu, 19 Nov 2026 10:00:00 +0700</pubDate></item><item><title>Berita ' . $t . ' dua</title><link>http://h/' . $t . '/2</link></item></channel></rss>';
$atom = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><entry><title>Atom satu</title><link href="http://h/a/1"/><updated>2026-11-19T10:00:00Z</updated></entry></feed>';
file_put_contents("$tmp/www/router.php", '<?php $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $m = ' . var_export([
    '/ok1.xml' => $rss('ok1'), '/ok2.xml' => $rss('ok2'), '/atom.xml' => $atom, '/alt/news.xml' => $rss('alt'), '/alt/politik.xml' => $rss('pol'), '/dead2/feed' => $rss('d2'),
    '/' => '<html><head><link rel="alternate" type="application/rss+xml" href="/alt/news.xml"><link rel="alternate" type="application/rss+xml" href="/alt/politik.xml"></head></html>',
], true) . '; if (isset($m[$p])) { header("Content-Type: " . ($p === "/" ? "text/html" : "application/xml")); echo $m[$p]; } else { http_response_code(404); echo "nf"; }');
$port = 18400 + getmypid() % 500; $srv = proc_open(['php', '-S', "127.0.0.1:$port", "$tmp/www/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pp);
usleep(600000); $B = "http://127.0.0.1:$port";
require "$tmp/src/config.php";
foreach (['db','http','collectors'] as $f) require_once "$tmp/src/$f.php";
$fail = 0; function t($n, $c, $x = '') { global $fail; echo ($c ? '  PASS ' : '  FAIL ') . $n . ($c ? '' : " $x") . "\n"; if (!$c) $fail++; }
file_put_contents("$tmp/data/feeds.json", json_encode([['name'=>'Lama', 'url'=>"$B/ok1.xml", 'province'=>null]]));
$cands = [
    ['name'=>'Ada Sudah (www/slash beda)', 'url'=>"$B/ok1.xml/"],
    ['name'=>'Baru OK', 'url'=>"$B/ok2.xml"],
    ['name'=>'Atom', 'url'=>"$B/atom.xml"],
    ['name'=>'Mati politik', 'url'=>"$B/politik/rss"],
    ['name'=>'Mati root', 'url'=>"$B/rss"],
    ['name'=>'Mati pola', 'url'=>"$B/dead2/rss"],
    ['name'=>'Mati kategori', 'url'=>"$B/dead1/rss"],
    ['name'=>'Mati total', 'url'=>"$B/dead3/rss"],
    ['name'=>'Tanpa url', 'url'=>''],
];
$log = []; $L = function ($m) use (&$log) { $log[] = $m; };
echo "[dry-run]\n";
$r = feeds_sync($cands, false, $L);
t("dry-run: tidak menulis feeds.json", count(json_decode(file_get_contents("$tmp/data/feeds.json"), true)) === 1);
t("dry-run: 5 ditambah, 1 sudah ada, 2 gagal", count($r['added']) === 5 && count($r['exists']) === 1 && count($r['failed']) === 2, json_encode($r));
echo "[simpan]\n";
$log = []; $r = feeds_sync($cands, true, $L);
$f = json_decode(file_get_contents("$tmp/data/feeds.json"), true); $by = array_column($f, 'url', 'name');
t("feeds.json berisi 6 feed (1 lama + 5 baru), cadangan .bak dibuat", count($f) === 6 && is_file("$tmp/data/feeds.json.bak"), json_encode($by));
t("feed aktif baru dan Atom ditambah dengan nama dari daftar", ($by['Baru OK'] ?? '') === "$B/ok2.xml" && isset($by['Atom']));
t("feed kategori mati diganti feed beranda yang jalurnya memuat nama kategori", ($by['Mati politik'] ?? '') === "$B/alt/politik.xml", $by['Mati politik'] ?? '-');
t("feed induk (tanpa kategori) mati boleh diganti feed umum dari beranda", ($by['Mati root'] ?? '') === "$B/alt/news.xml", $by['Mati root'] ?? '-');
t("feed kategori mati TIDAK diganti feed umum situs (dilaporkan gagal)", !isset($by['Mati kategori']) && str_contains(implode("\n", $log), '✕ Mati kategori'));
t("feed mati diganti dari pola /feed", ($by['Mati pola'] ?? '') === "$B/dead2/feed", $by['Mati pola'] ?? '-');
t("feed mati tanpa pengganti tidak ditambah dan dilaporkan", !isset($by['Mati total']) && in_array('Mati total', array_column($r['failed'], 0), true) && str_contains(implode("\n", $log), '✕ Mati total'));
t("log menandai pengganti dengan ↻ dan alamat asal", str_contains(implode("\n", $log), "↻ Mati politik") && str_contains(implode("\n", $log), "pengganti dari $B/politik/rss"));
echo "[ulang]\n";
$r = feeds_sync($cands, true, $L);
t("jalan ulang tidak menggandakan: 0 baru", count($r['added']) === 0 && count(json_decode(file_get_contents("$tmp/data/feeds.json"), true)) === 6, json_encode($r['added']));
t("col_rss memakai daftar baru (check_feeds: 6 feed, 6 aktif)", count(array_filter(check_feeds(), fn($x) => $x['ok'])) === 6);
echo "[hapus feed]\n";
t("feeds_remove: hapus feed berdasarkan alamat (abaikan slash/www), yang tidak ada = 0", feeds_remove("$B/alt/news.xml/") === 1 && feeds_remove("$B/tidak-ada.xml") === 0 && count(json_decode(file_get_contents("$tmp/data/feeds.json"), true)) === 5);
proc_terminate($srv); proc_close($srv);
exec('rm -rf ' . escapeshellarg($tmp));
echo $fail ? "\n$fail GAGAL\n" : "\nSemua lulus\n"; exit($fail ? 1 : 0);
