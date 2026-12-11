<?php
/** CRAWLING THREADS, FACEBOOK, TIKTOK & X TANPA API RESMI (tidak resmi, rapuh) — dipakai tombol ▶ Run di dashboard Project.
 *  Membuka pencarian Threads/Facebook/TikTok/X di Chromium (tools/social_crawl.py) memakai SESI LOGIN akun khusus yang disalin ke data/social_session/<platform>.json
 *  (cara membuat: lihat docstring tools/social_crawl.py dan README). Tanpa berkas sesi, langkah ini dilewati. Hasil langsung ditautkan ke subjek project
 *  yang kata kuncinya cocok dengan isi postingan, jadi postingan hasil pencarian yang tidak menyebut kata kunci dibuang. */
require_once __DIR__ . '/comments.php'; // comments_can_spawn(), comments_proc_env()

const SOCIAL_CRAWL_PLATFORMS = ['threads' => 'Threads', 'facebook' => 'Facebook', 'tiktok' => 'TikTok', 'x' => 'X'];
function social_crawl_dir(): string { return DATA . '/social_session'; }
/** platform => umur berkas sesi (hari) atau null bila belum ada. */
function social_crawl_sessions(): array {
    $o = []; foreach (SOCIAL_CRAWL_PLATFORMS as $k => $_) {
        $files = [social_crawl_dir() . "/$k.json"]; if ($k === 'tiktok' && ($m = social_crawl_tiktok_marker()) !== null) $files[] = $m; if ($k === 'facebook' && ($m = social_crawl_facebook_marker()) !== null) $files[] = $m;
        $t = 0; foreach ($files as $f) { clearstatcache(true, $f); if (is_file($f)) $t = max($t, (int)filemtime($f)); }
        $o[$k] = $t ? max(0, (int)floor((time() - $t) / 86400)) : null;
    }
    return $o;
}
/** TikTok (mesin Pydoll) juga siap bila login dilakukan langsung di profil Chrome lewat VNC lalu lolos `tiktok_pydoll.py login-check`. */
function social_crawl_tiktok_marker(): ?string {
    if (strtolower(env('TIKTOK_ENGINE', 'pydoll') ?: 'pydoll') !== 'pydoll') return null;
    return (env('TIKTOK_PROFILE_DIR') ?: (env('TIKTOK_DATA_DIR') ?: DATA) . '/tiktok_profile') . '/.analisaas_ready';
}
/** Facebook (mesin Pydoll) juga siap bila login dilakukan di profil Chrome Facebook lewat VNC lalu lolos `facebook_pydoll.py login-check`. */
function social_crawl_facebook_marker(): ?string {
    if (strtolower(env('FACEBOOK_ENGINE', 'pydoll') ?: 'pydoll') !== 'pydoll') return null;
    return (env('FACEBOOK_PROFILE_DIR') ?: (env('TIKTOK_DATA_DIR') ?: DATA) . '/facebook_profile') . '/.analisaas_ready';
}
function social_crawl_ready(): bool { return comments_can_spawn() && count(array_filter(social_crawl_sessions(), fn($v) => $v !== null)) > 0; }
function social_crawl_cmd(array $extra = []): array {
    return array_merge([env('COMMENTS_PYTHON', 'python3'), ROOT . '/tools/social_crawl.py', '--session-dir', social_crawl_dir()], $extra);
}
function social_crawl_lock() {
    $fh = @fopen(DATA . '/social_crawl.lock', 'c'); if (!$fh) return null;
    if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return null; }
    return $fh;
}
/** Daftar pencarian: kata kunci tiap subjek project (bergiliran antar subjek) x platform yang sesinya ada. Dibatasi SOCIAL_CRAWL_MAX_TERMS kata kunci per platform
 *  (default 4) supaya akun tidak dibanjiri pencarian. Mengembalikan [[id, platform, term], ...]. */
function social_crawl_jobs(string $slug, array $platforms): array {
    $p = projects()[$slug] ?? null; if (!$p) return [];
    $max = max(1, min(12, (int)(env('SOCIAL_CRAWL_MAX_TERMS', '4') ?: 4)));
    $per = []; foreach ($p['subjects'] as $sub) { $w = []; foreach (project_social_terms($sub)['keywords'] as $k) $w[] = $k; foreach (project_social_terms($sub)['tags'] as $t) $w[] = $t; $per[] = $w; }
    $terms = []; $seen = [];
    for ($i = 0; count($terms) < $max; $i++) {
        $any = false;
        foreach ($per as $w) if (isset($w[$i])) { $any = true; $k = mb_strtolower($w[$i]); if (!isset($seen[$k]) && count($terms) < $max) { $seen[$k] = 1; $terms[] = $w[$i]; } }
        if (!$any) break;
    }
    $jobs = []; $id = 0;
    foreach ($platforms as $pf) foreach ($terms as $t) $jobs[] = [++$id, $pf, $t];
    return $jobs;
}
/** Jalankan crawler untuk daftar job; mengembalikan hasil per job (baris JSON dari stdout). Dihentikan paksa bila melewati $maxSeconds + 60 detik. */
function social_crawl_exec(array $jobs, int $maxSeconds, callable $L): array {
    $limit = max(5, min(40, (int)(env('SOCIAL_CRAWL_LIMIT', '15') ?: 15)));
    $ttLimit = max(15, min(1000, (int)(env('TIKTOK_SEARCH_LIMIT', '200') ?: 200))); // TikTok: hasil dimuat sambil digulir, batasnya terpisah
    $errFile = tempnam(sys_get_temp_dir(), 'amssc');
    $proc = @proc_open(social_crawl_cmd(), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, ROOT, comments_proc_env() + (env('SOCIAL_CRAWL_DEBUG') !== '' ? ['SOCIAL_CRAWL_DEBUG' => '1', 'SOCIAL_CRAWL_DEBUG_DIR' => DATA . '/social_debug'] : []));
    if (!is_resource($proc)) { @unlink($errFile); throw new RuntimeException('Tidak bisa menjalankan ' . env('COMMENTS_PYTHON', 'python3') . ' (periksa COMMENTS_PYTHON di .env)'); }
    fwrite($pipes[0], json_encode(['session_dir' => social_crawl_dir(), 'max_seconds' => $maxSeconds, 'jobs' => array_map(fn($j) => ['id' => $j[0], 'platform' => $j[1], 'term' => $j[2], 'limit' => $j[1] === 'tiktok' ? $ttLimit : $limit], $jobs)], JSON_UNESCAPED_UNICODE)); fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    $res = []; $buf = ''; $dead = time() + $maxSeconds + 60; $timeout = false;
    $queueWait = max(0, min(3600, (int)(env('BROWSER_QUEUE_WAIT', '420') ?: 420)));
    $take = function (string $line) use (&$res, &$dead, $maxSeconds, $queueWait, $L) {
        $j = $line === '' ? null : json_decode($line, true); if (!is_array($j)) return;
        if (isset($j['queue'])) { // antrian browser: batas waktu baru dihitung setelah mendapat giliran
            if ($j['queue'] === 'wait') { $dead = time() + $queueWait + $maxSeconds + 60; $L('  menunggu giliran browser (sedang berjalan: ' . mb_substr((string)($j['behind'] ?? 'crawler lain'), 0, 80) . ')'); }
            else { $dead = time() + $maxSeconds + 60; $L('  giliran browser didapat, crawling dimulai'); }
        } elseif (isset($j['id'])) $res[(int)$j['id']] = $j;
    };
    while (true) {
        $r = [$pipes[1]]; $w = $e = null;
        if (@stream_select($r, $w, $e, 2) > 0) { $chunk = fread($pipes[1], 65536); if ($chunk === '' || $chunk === false) { if (feof($pipes[1])) break; } else $buf .= $chunk; }
        elseif (feof($pipes[1])) break;
        while (($nl = strpos($buf, "\n")) !== false) { $line = trim(substr($buf, 0, $nl)); $buf = substr($buf, $nl + 1); $take($line); }
        if (time() > $dead) { $timeout = true; proc_terminate($proc, 9); break; }
    }
    $take(trim($buf));
    fclose($pipes[1]); $code = proc_close($proc);
    $err = trim((string)@file_get_contents($errFile)); @unlink($errFile);
    if ($timeout) $L('  crawler dihentikan: melewati batas waktu');
    if (count($res) < count($jobs) && !$timeout) {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $err)), fn($l) => $l !== ''));
        throw new RuntimeException('Crawler Threads/Facebook/TikTok/X berhenti (kode ' . $code . ')' . ($lines ? ': ' . mb_substr((string)end($lines), 0, 220) : '') . ($res ? '' : ' — pastikan Playwright terpasang: php cron.php social check'));
    }
    return $res;
}
/** Ubah hasil crawler menjadi item sumber (bentuk yang sama dengan col_instagram). Hanya postingan yang kata kuncinya cocok dengan subjek project yang dipakai. */
function social_crawl_items(string $slug, array $res, callable $L): array {
    $p = projects()[$slug]; $by = []; $dropped = [];
    $keepAll = env('TIKTOK_KEEP_ALL', '0') === '1'; // 1 = semua hasil pencarian TikTok dipakai, walau teksnya tidak memuat kata kunci
    foreach ($res as $r) {
        $pf = SOCIAL_CRAWL_PLATFORMS[$r['platform'] ?? ''] ?? null; if (!$pf) continue;
        foreach ((array)($r['items'] ?? []) as $it) {
            $text = trim(preg_replace('/\s+/u', ' ', (string)($it['text'] ?? ''))); $url = (string)($it['url'] ?? '');
            if ($text === '' || $url === '' || social_platform($url) !== $pf) continue;
            $use = []; // subjek yang kata kuncinya ada di isi postingan dan tidak terkena frasa exclude
            foreach ($p['subjects'] as $k => $sub) if (project_match($sub, $text)) $use[$slug . '|' . $k] = [$slug, $k];
            if (!$use && $keepAll && $pf === 'TikTok') foreach ($p['subjects'] as $k => $sub) { // tautkan ke subjek pemilik kata kunci yang dicari
                $t = project_social_terms($sub); $term = mb_strtolower((string)($r['term'] ?? ''));
                $ex = project_rx($sub['exclude']);
                if (in_array($term, array_map('mb_strtolower', array_merge($t['keywords'], $t['tags'])), true) && ($ex === '' || preg_match($ex, $text) !== 1)) $use[$slug . '|' . $k] = [$slug, $k];
            }
            if (!$use) { $dropped[$pf][$url] = 1; continue; }
            $uk = url_key(norm_url($url)); if ($uk === '') continue;
            $acct = trim((string)($it['account'] ?? '')); $acct = $acct !== '' && in_array($pf, ['Threads', 'TikTok', 'X'], true) ? '@' . ltrim($acct, '@') : $acct;
            $title = mb_strlen($text) > 140 ? rtrim(mb_substr($text, 0, 140)) . '…' : $text;
            if (mb_strlen($title) < 15) $title = "Postingan $pf" . ($acct !== '' ? " $acct" : '') . ": $text";
            $ts = !empty($it['published_at']) ? strtotime((string)$it['published_at']) : false;
            $eng = social_eng_suffix($pf, $it); // jumlah suka / balasan(komentar) di kartu, di akhir cuplikan (dibaca project_engagement()) supaya tampil di daftar isu sebelum komentarnya di-crawl
            $tags = post_hashtags_str(mb_strlen($text) >= 1200 ? $text . '…' : $text, (array)($it['hashtags'] ?? [])); // 1200 = batas potong teks di crawler
            if (isset($by[$uk])) $by[$uk]['hashtags'] = implode(' ', array_unique(preg_split('/ /', $by[$uk]['hashtags'] . ' ' . $tags, -1, PREG_SPLIT_NO_EMPTY)));
            if (!isset($by[$uk])) $by[$uk] = ['url' => $url, 'hashtags' => $tags, 'title' => $title, 'snippet' => mb_substr($text, 0, 400) . $eng, 'media' => $acct !== '' ? $acct : $pf, 'published_at' => iso_ts($ts ?: null),
                                              'origin' => $pf, 'province_hint' => null, 'hint_soft' => true, 'force_keep' => true, 'subjects' => []];
            $by[$uk]['subjects'] = $by[$uk]['subjects'] + $use;
        }
    }
    foreach ($by as &$it) $it['subjects'] = array_values($it['subjects']); unset($it);
    foreach ($dropped as $pf => $urls) $L("  $pf: " . count(array_filter(array_keys($urls), fn($u) => !isset($by[url_key(norm_url($u))]))) . ' postingan dibuang karena teksnya tidak memuat kata kunci project (atau terkena kata pengecualian)'
        . ($pf === 'TikTok' && !$keepAll ? '; isi TIKTOK_KEEP_ALL=1 di .env untuk memakai semua hasil pencarian TikTok' : ''));
    return array_values($by);
}
/** Akhiran cuplikan berisi jumlah suka/komentar kartu: Threads/X "(suka N, balasan M)", Facebook "(suka N, komentar M)"; salah satunya boleh tidak ada. Kosong bila tidak ada angka terbaca. */
function social_eng_suffix(string $pf, array $it): string {
    $lk = isset($it['likes']) && is_int($it['likes']) && $it['likes'] >= 0 ? $it['likes'] : null;
    $cm = isset($it['replies']) && is_int($it['replies']) && $it['replies'] >= 0 ? $it['replies'] : null;
    $w = in_array($pf, ['Threads', 'X'], true) ? 'balasan' : 'komentar';
    if ($lk !== null && $cm !== null) return " (suka $lk, $w $cm)";
    if ($lk !== null) return " (suka $lk)";
    return $cm !== null ? " ($w $cm)" : '';
}
/** Langkah antrian Run project: Threads, Facebook, TikTok & X lewat browser (tanpa API). */
function col_project_scrape(string $slug, ?array $win, callable $L): array {
    $sess = social_crawl_sessions(); $have = array_keys(array_filter($sess, fn($v) => $v !== null));
    foreach ($sess as $k => $age) if ($age === null) $L('  ' . SOCIAL_CRAWL_PLATFORMS[$k] . ': sesi login belum dipasang, dilewati (lihat README: Crawling Threads, Facebook, TikTok & X)');
    elseif ($age > 30) $L('  ' . SOCIAL_CRAWL_PLATFORMS[$k] . ": sesi berumur $age hari, mungkin kedaluwarsa (buat ulang dengan --login bila gagal)");
    if (function_exists('th_ready') && th_ready() && env('THREADS_SCRAPE_ALSO', '0') !== '1' && in_array('threads', $have, true) && !(function_exists('th_perm_denied') && th_perm_denied())) { $have = array_values(array_diff($have, ['threads'])); $L('  Threads: memakai Threads API (browser dilewati; isi THREADS_SCRAPE_ALSO=1 di .env untuk tetap memakai browser juga)'); }
    if (function_exists('th_perm_denied') && th_ready() && th_perm_denied() && in_array('threads', $have, true)) $L('  Threads: API menolak (izin belum disetujui Meta), memakai browser sebagai cadangan');
    if (!$have) return []; // tidak ada sesi: sudah dicatat di atas
    $jobs = social_crawl_jobs($slug, $have); if (!$jobs) { $L('  tidak ada kata kunci untuk dicari'); return []; }
    $lock = social_crawl_lock(); if (!$lock) throw new RuntimeException('Crawler Threads/Facebook/TikTok/X sedang berjalan untuk permintaan lain; coba lagi nanti');
    try { $res = social_crawl_exec($jobs, max(300, min(1700, (int)(env('SOCIAL_CRAWL_SECONDS', '540') ?: 540))), $L); } finally { flock($lock, LOCK_UN); fclose($lock); }
    $bad = []; $nItems = 0;
    foreach ($jobs as [$id, $pf, $term]) {
        $r = $res[$id] ?? ['status' => 'skipped_time', 'items' => [], 'error' => 'tidak ada hasil']; $n = count((array)($r['items'] ?? [])); $nItems += $n;
        $L('  ' . SOCIAL_CRAWL_PLATFORMS[$pf] . " \"$term\": " . $r['status'] . ($n ? ", $n postingan" : '') . (($r['error'] ?? '') !== '' && $r['status'] !== 'ok' ? ' (' . mb_substr($r['error'], 0, 140) . ')' : ''));
        if (!in_array($r['status'], ['ok', 'no_results'], true)) $bad[$pf][$r['status']] = $r['error'] ?? '';
    }
    $items = social_crawl_items($slug, $res, $L);
    $upd = 0; // postingan Threads/Facebook yang sudah ada di database: perbarui jumlah suka/komentarnya (angka itu berubah terus)
    foreach ($items as $it) if (in_array($it['origin'] ?? '', ['Threads', 'Facebook', 'TikTok', 'X'], true) && preg_match('/\((?:suka \d+(?:, (?:balasan|komentar) \d+)?|(?:balasan|komentar) \d+)\)$/u', (string)$it['snippet'])) {
        $upd += (int)x("UPDATE sources SET snippet=? WHERE url=? AND origin=? AND snippet!=?", [$it['snippet'], norm_url((string)$it['url']), $it['origin'], $it['snippet']]);
    }
    if ($upd) $L("  Threads/Facebook/TikTok/X: jumlah suka/komentar $upd postingan yang sudah ada diperbarui");
    $L('  Threads/Facebook/TikTok/X: ' . count($jobs) . ' pencarian, ' . $nItems . ' postingan mentah → ' . count($items) . ' cocok dengan kata kunci project');
    if ($win && $items) { // rincian per platform: berapa yang lolos rentang waktu Run (postingan tanpa tanggal terbit atau di luar periode dibuang tahap berikutnya)
        $c = []; foreach ($items as $it) { $ts = !empty($it['published_at']) ? strtotime((string)$it['published_at']) : false;
            $k = !$ts ? 'tanpa tanggal terbit' : (($ts < $win['from'] || $ts > $win['to'] + 60) ? 'di luar periode' : 'dalam periode'); $c[$it['origin']][$k] = ($c[$it['origin']][$k] ?? 0) + 1; }
        foreach ($c as $pf => $a) $L("  $pf: " . implode(', ', array_map(fn($k, $v) => "$v $k", array_keys($a), $a)));
    }
    if (count($bad) === count($have) && !$items) { // semua platform gagal total: tampilkan sebab yang bisa ditindaklanjuti
        $why = []; foreach ($bad as $pf => $st) $why[] = SOCIAL_CRAWL_PLATFORMS[$pf] . ': ' . implode('; ', array_map(fn($s, $m) => $s . ($m !== '' ? " ($m)" : ''), array_keys($st), $st));
        throw new RuntimeException(implode(' | ', $why));
    }
    return $items;
}
/** Cek lingkungan (php cron.php social check): Playwright + Chromium + berkas sesi. */
function social_crawl_check(): array {
    if (!comments_can_spawn()) return [false, 'proc_open dimatikan di PHP ini (disable_functions)'];
    $proc = @proc_open(social_crawl_cmd(['--check']), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, ROOT, comments_proc_env());
    if (!is_resource($proc)) return [false, 'Tidak bisa menjalankan ' . env('COMMENTS_PYTHON', 'python3')];
    $o = trim((string)stream_get_contents($pipes[1])); $e = trim((string)stream_get_contents($pipes[2])); fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($proc);
    return [$code === 0, $code === 0 ? $o : ($e !== '' ? mb_substr($e, -600) : $o)];
}
