<?php
// Dijalankan oleh cron (CLI):  php cron.php crawl 0930 | crawl 1430 | report 0930 | report 1430
// Tambahkan argumen "force" untuk mengabaikan pengaturan auto_schedule.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/src/config.php'; foreach (['db','http','collectors','ai','pipeline','reports','projects','comments','topics','scheduler','social_crawl'] as $f) require __DIR__ . "/src/$f.php";
set_time_limit(1800);
[$_, $job, $ses] = $argv + [null, '', ''];
$force = in_array('force', $argv, true);
if ($job === 'ig-authors' && ($argv[2] ?? '') === 'fill') { // `php cron.php ig-authors fill [N]` = lengkapi akun pemilik postingan Instagram lama sebanyak N tautan (bawaan 1000)
    try { $none = []; ig_fill_authors($none, function ($m) { echo trim($m) . "\n"; }, max(1, (int)($argv[3] ?? 1000))); exit(0); } catch (Throwable $e) { echo 'GAGAL: ' . $e->getMessage() . "\n"; exit(1); }
}
if ($job === 'ig-authors') { try { echo implode("\n", ig_authors_check()) . "\n"; exit(0); } catch (Throwable $e) { echo 'GAGAL: ' . $e->getMessage() . "\n"; exit(1); } } // uji akun pemilik postingan Instagram lewat oEmbed
if ($job === 'instagram') { try { echo implode("\n", ig_check()) . "\n"; exit(0); } catch (Throwable $e) { echo 'GAGAL: ' . $e->getMessage() . "\n"; exit(1); } } // cek koneksi & hashtag Instagram tanpa menyimpan data (tidak terpengaruh auto_schedule)
if ($job === 'social') { // cek crawler Threads/Facebook/TikTok/X (Python + Playwright + Chromium + berkas sesi login). `php cron.php social check`
    [$ok, $msg] = social_crawl_check(); echo ($ok ? '' : 'GAGAL: ') . $msg . "\n"; foreach (social_crawl_sessions() as $k => $age) echo "  sesi $k: " . ($age === null ? 'belum dipasang (' . social_crawl_dir() . "/$k.json)" : "ada, $age hari") . "\n"; exit($ok ? 0 : 1);
}
if ($job === 'feeds') { // `php cron.php feeds check` = uji semua feed RSS; `php cron.php feeds sync [berkas.json] [dry]` = tambah feed dari berkas (bawaan tools/feeds_import.json), cari pengganti bila mati
    if (($argv[2] ?? '') === 'check') { $f = check_feeds(); $n = 0; foreach ($f as $x) { if ($x['ok']) $n++; else echo "  ✕ {$x['name']} (http {$x['http']}) {$x['url']}\n"; } echo "$n/" . count($f) . " feed aktif\n"; exit(0); }
    if (($argv[2] ?? '') === 'sync') {
        $src = ($argv[3] ?? 'dry') !== 'dry' ? $argv[3] : __DIR__ . '/tools/feeds_import.json'; $dry = in_array('dry', $argv, true);
        $c = is_file($src) ? json_decode(file_get_contents($src), true) : null; if (!is_array($c)) { echo "berkas daftar tidak ditemukan / bukan JSON: $src\n"; exit(1); }
        $r = feeds_sync($c, !$dry, function ($m) { echo $m . "\n"; });
        echo ($dry ? '[DRY-RUN, tidak disimpan] ' : '') . count($r['added']) . ' ditambahkan, ' . count($r['exists']) . ' sudah ada, ' . count($r['failed']) . " gagal\n"; exit(0);
    }
    if (($argv[2] ?? '') === 'remove' && !empty($argv[3])) { echo feeds_remove($argv[3]) . " feed dihapus\n"; exit(0); }
    echo "Pakai: php cron.php feeds check | feeds sync [berkas.json] [dry] | feeds remove <url>\n"; exit(1);
}
if ($job === 'comments') { // antrian crawl komentar Instagram (tidak terpengaruh auto_schedule). `php cron.php comments check` = cek Python + Playwright + Chromium
    if (($argv[2] ?? '') === 'check') { [$ok, $msg] = comments_check(); echo ($ok ? '' : 'GAGAL: ') . $msg . "\n"; exit($ok ? 0 : 1); }
    $r = comments_work(1500); echo $r['busy'] ? "pekerja komentar lain sedang berjalan\n" : "komentar: {$r['processed']} postingan diproses" . ($r['error'] !== '' ? " · {$r['error']}" : '') . "\n"; exit($r['error'] !== '' ? 1 : 0);
}
if ($job === 'ai') { // `php cron.php ai status` = model yang sedang dihindari; `php cron.php ai refresh` = lupakan catatan & ambil ulang daftar model
    if (($argv[2] ?? '') === 'refresh') { ai_refresh(); echo "catatan model AI disegarkan\n"; exit(0); }
    foreach (['openai', 'gemini'] as $p) if (env(strtoupper($p) . '_API_KEY') !== '') echo ai_name($p) . ': ' . implode(', ', array_map(fn($r) => "$r=" . ai_model($r, $p), ['fast', 'summary', 'search'])) . "\n";
    $h = ai_health(); if (!$h) echo "tidak ada model yang sedang dihindari\n"; foreach ($h as $k => $v) echo "  dihindari: $k ({$v['why']}), sampai " . ceil(($v['until'] - time()) / 60) . " menit lagi\n"; exit(0);
}
if ($job === 'tick') { foreach (sched_tick() as $l) echo date('Y-m-d H:i') . ' ' . $l . "\n"; exit(0); } // penjadwal project + komentar (cron tiap 5 menit); tidak terpengaruh auto_schedule
if (!$force && empty(settings()['auto_schedule'])) { echo "auto_schedule nonaktif, dilewati\n"; exit(0); }
$ses = in_array($ses, ['0930', '1430'], true) ? $ses : current_session();
if ($job === 'crawl') { $r = run_pipeline($ses, $force ? 'manual' : 'auto'); echo $r ? "crawl selesai (run #$r)\n" : "crawl lain sedang berjalan\n"; }
elseif ($job === 'summaries') { $r = backfill_summaries(500, 1500, in_array('fallback', $argv, true)); echo $r['busy'] ? "proses ringkasan lain sedang berjalan\n" : "ringkasan: {$r['ai']} AI, {$r['shared']} disalin dari isu sama, {$r['simple']} sederhana, {$r['fallback']} sementara, {$r['error']} error, sisa {$r['left']}\n"; }
elseif ($job === 'report') { $b = backfill_summaries(200, 600); $id = generate_report($ses, null, true); echo "laporan #$id dibuat (ringkasan baru: " . ($b['ai'] + $b['shared'] + $b['simple']) . ")\n"; } // ringkasan yang masih kosong dilengkapi dulu supaya laporan tidak berisi isu tanpa ringkasan
elseif ($job === 'retag') { echo 'project: ' . project_tag_new(true) . " tanda subjek dibuat ulang\n"; }
else { echo "Pakai: php cron.php tick | crawl|report 0930|1430 [force] | summaries [fallback] | retag | instagram | comments [check] | social check | ai [status|refresh] | feeds check|sync\n"; exit(1); }
