<?php
// Tes pengajuan project baru + hashtag cloud: validasi, slug, status pending → admin setujui/tolak, project.json tertulis, project_data memuat hashtag.
// Pakai:  php tools/tests/test_project_request.php <root proyek>   — memakai salinan sementara; database & folder projects/ asli TIDAK tersentuh.
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_pr_' . getmypid(); @mkdir("$tmp/src", 0775, true); @mkdir("$tmp/projects", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
file_put_contents("$tmp/.env", "");
require "$tmp/src/config.php";
foreach (['db','collectors','ai','pipeline','reports','demo','projects'] as $f) require "$tmp/src/$f.php";
$fail = 0;
function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }
$thrown = function (callable $f): string { try { $f(); return ''; } catch (InvalidArgumentException | RuntimeException $e) { return $e->getMessage(); } };

t('nama terlalu pendek ditolak', str_contains($thrown(fn() => project_request_add('ab', 'kata', 'u1')), 'Nama project'));
t('tanpa kata kunci ditolak', str_contains($thrown(fn() => project_request_add('Pilkada Jabar', ' , ', 'u1')), 'kata kunci'));
t('11 kata kunci ditolak', str_contains($thrown(fn() => project_request_add('Pilkada Jabar', implode(',', range(10, 20)), 'u1')), 'kata kunci'));
t('nama non-latin saja ditolak (slug kosong)', str_contains($thrown(fn() => project_request_add('!!!???', 'kata', 'u1')), 'huruf atau angka'));
t('nama "requests" dicadangkan', str_contains($thrown(fn() => project_request_add('Requests', 'kata', 'u1')), 'huruf atau angka'));

$id = project_request_add('Pilkada Jawa Barat!', 'Dedi Mulyadi, #dedimulyadi, Dedi Mulyadi', 'u1');
$r = one('SELECT * FROM project_requests WHERE id=?', [$id]);
t('pengajuan tersimpan pending dengan slug bersih', $r['status'] === 'pending' && $r['slug'] === 'pilkada-jawa-barat' && $r['requested_by'] === 'u1', json_encode($r));
t('kata kunci dipisah koma dan duplikat dibuang', json_decode($r['keywords'], true) === ['Dedi Mulyadi', '#dedimulyadi'], $r['keywords']);
t('belum ada folder project sebelum disetujui', !is_dir("$tmp/projects/pilkada-jawa-barat") && !isset(projects()['pilkada-jawa-barat']));
t('nama sama saat masih pending ditolak', str_contains($thrown(fn() => project_request_add('pilkada jawa barat', 'x1', 'u2')), 'sudah dipakai'));

project_request_decide($id, true, 'admin');
$cfg = json_decode((string)@file_get_contents("$tmp/projects/pilkada-jawa-barat/project.json"), true);
t('disetujui → project.json tertulis dengan subjek A', ($cfg['subjects']['A']['keywords'] ?? null) === ['Dedi Mulyadi', '#dedimulyadi'] && $cfg['name'] === 'Pilkada Jawa Barat!', json_encode($cfg));
t('status approved + pemutus tercatat', (one('SELECT status,decided_by FROM project_requests WHERE id=?', [$id]) ?: []) === ['status' => 'approved', 'decided_by' => 'admin']);
// projects() menyimpan cache per permintaan; pemeriksaan setelah persetujuan dijalankan di proses baru (seperti permintaan berikutnya di server)
function fresh(string $code): string {
    global $tmp; file_put_contents("$tmp/child.php", "<?php require '$tmp/src/config.php'; foreach (['db','collectors','ai','pipeline','reports','demo','projects'] as \$f) require '$tmp/src/'.\$f.'.php'; $code");
    return trim((string)shell_exec('php ' . escapeshellarg("$tmp/child.php") . ' 2>&1'));
}
t('project terbaca oleh loader projects() di permintaan berikutnya', fresh("echo json_encode(projects()['pilkada-jawa-barat']['subjects']['A']['search'] ?? null);") === '["Dedi Mulyadi","#dedimulyadi"]');
t('diputuskan dua kali ditolak', str_contains($thrown(fn() => project_request_decide($id, true, 'admin')), 'sudah diputuskan'));
t('nama project yang sudah aktif ditolak', str_contains(fresh("try { project_request_add('Pilkada Jawa Barat', 'x1', 'u2'); echo 'lolos'; } catch (InvalidArgumentException \$e) { echo \$e->getMessage(); }"), 'sudah dipakai'));

$id2 = project_request_add('Proyek Ditolak', 'ditolak', 'u2'); project_request_decide($id2, false, 'admin');
t('ditolak → status rejected, tanpa folder', one('SELECT status FROM project_requests WHERE id=?', [$id2])['status'] === 'rejected' && !is_dir("$tmp/projects/proyek-ditolak"));

t('hashtag: unik, huruf kecil, tanpa #, abaikan # di tengah kata dan 1 huruf', project_hashtags('Tren #Sarmuji dan #sarmuji, #A cek a#b #Ekonomi_Hijau') === ['sarmuji', 'ekonomi_hijau'], json_encode(project_hashtags('Tren #Sarmuji dan #sarmuji, #A cek a#b #Ekonomi_Hijau')));

// project_data memuat hashtag dari judul/cuplikan
$sid = x("INSERT INTO sources(url,title,snippet,media,origin,province,status,score,fetched_at,published_at,demo,sentiment,cluster) VALUES(?,?,?,?,?,?,?,?,?,?,0,'positif',?)", ['https://x.test/1', 'Dedi Mulyadi hadir #Jabar', 'cuplikan #DediMulyadi', 'Detik', 'Instagram', 'Jawa Barat', 'approved', 60, now_utc(), now_utc(), 'Kunjungan Dedi Mulyadi']);
$d = json_decode(fresh("echo json_encode(project_data('pilkada-jawa-barat', 24)['data']['A']);"), true);
t('project_data: item memuat h = hashtag judul + cuplikan', count($d) === 1 && $d[0]['h'] === ['jabar', 'dedimulyadi'], json_encode($d));
t('project_data: item memuat k = topik (cluster) untuk Top isu', $d[0]['k'] === 'Kunjungan Dedi Mulyadi', json_encode($d));

echo $fail ? "\n$fail GAGAL\n" : "\nSemua lulus\n"; exit($fail ? 1 : 0);
