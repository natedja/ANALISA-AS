<?php
// Tes tombol "Send proses" (kirim isu ke ING Studio Ai): muatan, penjagaan status ringkasan, header token, pemetaan pesan error.
// Pakai:  php tools/tests/test_ing.php <root proyek>   — memakai salinan sementara + .env palsu; database & .env asli TIDAK tersentuh.
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_ing_' . getmypid(); @mkdir("$tmp/src", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
file_put_contents("$tmp/.env", "ING_STUDIO_URL=https://ing.test/\nING_STUDIO_TOKEN=" . str_repeat('k', 40) . "\n");
require "$tmp/src/config.php";
foreach (['db','collectors','ai','pipeline','reports','demo','ing'] as $f) require "$tmp/src/$f.php";

$GLOBALS['REQ'] = []; $GLOBALS['RESP'] = [200, json_encode(['ok'=>true,'id'=>'x','url'=>'https://ing.test/index.php?inbox=abc']), ''];
function http(string $m, string $u, array $o = []): array { $GLOBALS['REQ'][] = ['m'=>$m,'u'=>$u,'o'=>$o]; return $GLOBALS['RESP']; }
function ok_status(array $r): bool { return $r[0] >= 200 && $r[0] < 300; }
$fail = 0;
function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }
function mk(string $title, string $status, string $sum, array $links): int {
    $iid = x('INSERT INTO issues(title,province,category,score,summary,summary_status,status,approved_by,approved_at,created_at,sentiment) VALUES(?,?,?,?,?,?,?,?,?,?,?)', [$title,'Jawa Barat','Bencana',77,$sum,$status,'approved','Admin',now_utc(),now_utc(),'negatif']);
    foreach ($links as $k => [$url, $media, $prov]) { $sid = x('INSERT INTO sources(url,title,media,origin,province,status,score,fetched_at) VALUES(?,?,?,?,?,?,?,?)', [$url,"J$k",$media,'RSS',$prov,'approved',50,now_utc()]); x('INSERT OR IGNORE INTO issue_sources VALUES(?,?)', [$iid,$sid]); }
    return $iid;
}
$thrown = function (callable $f): string { try { $f(); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } };

$ok = mk('Banjir Bekasi', 'done', "P1.\n\nP2.", [['https://detik.com/a','Detik','Jawa Barat'], ['https://trends.google.com/trends/x','GT','Jawa Barat'], ['https://kompas.com/b','Kompas','DKI Jakarta']]);
$r = send_to_ing($ok); $req = $GLOBALS['REQ'][0]; $p = $req['o']['json'];
t('kirim sukses mengembalikan tautan pembuka', $r['ok'] === true && $r['url'] === 'https://ing.test/index.php?inbox=abc');
t('POST ke /api/inbox.php?a=receive (slash akhir URL dibuang)', $req['m'] === 'POST' && $req['u'] === 'https://ing.test/api/inbox.php?a=receive', $req['u']);
t('header X-Inbox-Token terkirim', in_array('X-Inbox-Token: ' . str_repeat('k', 40), $req['o']['headers'], true));
t('judul, ringkasan, kategori, sentimen, skor ikut', $p['title'] === 'Banjir Bekasi' && $p['summary'] === "P1.\n\nP2." && $p['category'] === 'Bencana' && $p['sentiment'] === 'negatif' && $p['score'] === 77);
t('tautan Google Trends dibuang, 2 sumber konten tersisa', count($p['sources']) === 2 && $p['sources'][0]['url'] !== 'https://trends.google.com/trends/x', json_encode($p['sources']));
t('provinsi diambil dari tautan (lintas provinsi)', $p['provinces'] === ['Jawa Barat', 'DKI Jakarta'], json_encode($p['provinces']));
t('ringkasan "done" tidak ditandai sementara', $p['summary_temp'] === false);

$GLOBALS['REQ'] = [];
t('ringkasan pending ditolak, tidak ada request', str_contains($thrown(fn() => send_to_ing(mk('P', 'pending', '', []))), 'masih disusun') && !$GLOBALS['REQ']);
t('ringkasan error / kosong ditolak', str_contains($thrown(fn() => send_to_ing(mk('E', 'error', '', []))), 'belum ada') && !$GLOBALS['REQ']);
t('isu tidak ada ditolak', str_contains($thrown(fn() => send_to_ing(9999)), 'tidak ditemukan'));
$fb = mk('F', 'fallback', 'Cuplikan.', [['https://antaranews.com/a','Antara','Jawa Barat']]);
send_to_ing($fb); t('ringkasan fallback boleh, ditandai sementara', end($GLOBALS['REQ'])['o']['json']['summary_temp'] === true);

foreach ([[401, 'Token ditolak'], [503, 'belum aktif'], [404, 'tidak ditemukan'], [422, 'menolak kiriman'], [500, 'HTTP 500']] as [$code, $needle]) {
    $GLOBALS['RESP'] = [$code, json_encode(['error'=>'x']), '']; $m = $thrown(fn() => send_to_ing($ok));
    t("HTTP $code → pesan jelas ($needle)", str_contains($m, $needle), $m);
}
$GLOBALS['RESP'] = [0, '', 'Connection refused']; t('server mati → pesan koneksi', str_contains($thrown(fn() => send_to_ing($ok)), 'Tidak bisa menghubungi'));
$GLOBALS['RESP'] = [200, json_encode(['ok'=>true,'url'=>'https://evil.example/phish']), '']; t('tautan di luar ING_STUDIO_URL ditolak', $thrown(fn() => send_to_ing($ok)) !== '');
$GLOBALS['RESP'] = [200, 'bukan json', '']; t('balasan bukan JSON ditolak', $thrown(fn() => send_to_ing($ok)) !== '');

// ing_ready(): env() dibaca sekali per proses, jadi tiap kasus dijalankan di proses PHP baru
$ready = function (string $env) use ($tmp): string {
    file_put_contents("$tmp/.env", $env);
    return trim((string)shell_exec('php -r ' . escapeshellarg("require '$tmp/src/config.php'; require '$tmp/src/ing.php'; echo ing_ready() ? 'ya' : 'tidak';") . ' 2>/dev/null'));
};
t('ing_ready: URL + token 40 karakter → siap', $ready("ING_STUDIO_URL=https://ing.test\nING_STUDIO_TOKEN=" . str_repeat('k', 40) . "\n") === 'ya');
t('ing_ready: token < 32 karakter → belum siap', $ready("ING_STUDIO_URL=https://ing.test\nING_STUDIO_TOKEN=short\n") === 'tidak');
t('ing_ready: URL kosong → belum siap', $ready("ING_STUDIO_URL=\nING_STUDIO_TOKEN=" . str_repeat('k', 40) . "\n") === 'tidak');
t('ing_ready: URL tanpa http(s) → belum siap', $ready("ING_STUDIO_URL=ai.iotomagz.com\nING_STUDIO_TOKEN=" . str_repeat('k', 40) . "\n") === 'tidak');
echo $fail ? "\n$fail GAGAL\n" : "\nSemua lulus\n"; exit($fail ? 1 : 0);
