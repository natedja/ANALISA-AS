<?php
/**
 * Penjadwal crawling untuk PROJECT dan untuk KOMENTAR media sosial.
 * Satu cron saja (tiap 5 menit):  php8.3 /path/cron.php tick
 * Setiap tick (a) memperbarui detak jantung, (b) mengecek jadwal project_schedule & comment_schedule (zona waktu Asia/Jakarta),
 * (c) menjalankan slot yang jamnya sudah lewat (maks. SCHED_GRACE detik terlambat) dan belum pernah dijalankan. Slot dicatat di tabel
 * sched_log sehingga tidak dobel walau cron tumpang tindih.
 */
const SCHED_GRACE = 10800;          // slot yang terlambat sampai 3 jam masih dikejar (mis. VPS baru menyala)
const SCHED_BEAT_STALE = 900;       // detak jantung > 15 menit = cron tick tidak berjalan
const SCHED_PLATFORMS = ['Instagram', 'Threads', 'Facebook', 'TikTok', 'X', 'YouTube'];

function sched_schema(): void {
    static $done = false; if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS sched_log(id INTEGER PRIMARY KEY, kind TEXT NOT NULL, project TEXT NOT NULL, slot TEXT NOT NULL, started_at TEXT, finished_at TEXT, status TEXT, note TEXT, UNIQUE(kind, project, slot));");
    $done = true;
}
/** Bersihkan & batasi nilai jadwal dari pengguna. $kind: 'project_schedule' | 'comment_schedule'. */
function sched_clean(string $kind, $v): array {
    $v = is_array($v) ? $v : [];
    $times = [];
    foreach ((array)($v['times'] ?? []) as $t) { $t = trim((string)$t); if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) && !in_array($t, $times, true)) $times[] = $t; }
    sort($times); $times = array_slice($times, 0, 6);
    $slugs = array_values(array_filter(array_map('strval', (array)($v['projects'] ?? [])), fn($s) => preg_match('/^[a-z0-9-]{1,60}$/', $s) === 1));
    $o = ['on' => !empty($v['on']), 'times' => $times, 'days' => max(1, min(30, (int)($v['days'] ?? ($kind === 'project_schedule' ? 1 : 3)))), 'projects' => array_slice($slugs, 0, 100)];
    if ($kind === 'comment_schedule') {
        $o['max_posts'] = max(1, min(100, (int)($v['max_posts'] ?? 20)));
        $o['recrawl_hours'] = max(1, min(720, (int)($v['recrawl_hours'] ?? 24)));
        $pf = array_values(array_intersect(SCHED_PLATFORMS, array_map('strval', (array)($v['platforms'] ?? SCHED_PLATFORMS))));
        $o['platforms'] = $pf;
    }
    return $o;
}
function sched_get(string $kind): array { $d = DEFAULTS[$kind] ?? []; $s = settings()[$kind] ?? $d; return sched_clean($kind, array_merge($d, is_array($s) ? $s : [])); }
function sched_beat(): void { x("INSERT INTO settings(key,value) VALUES('sched_beat',?) ON CONFLICT(key) DO UPDATE SET value=excluded.value", [json_encode(time())]); }
function sched_beat_age(): ?int { $r = one("SELECT value FROM settings WHERE key='sched_beat'"); $t = $r ? (int)json_decode($r['value'], true) : 0; return $t > 0 ? time() - $t : null; }
/** Slot (YYYY-MM-DD HH:MM, WIB) yang sudah jatuh tempo dan masih dalam masa kejar. */
function sched_due_slots(array $times, ?int $now = null): array {
    $now = $now ?? time(); $out = [];
    foreach ($times as $t) { $ts = strtotime(date('Y-m-d', $now) . " $t:00"); if ($ts !== false && $ts <= $now && $now - $ts <= SCHED_GRACE) $out[] = date('Y-m-d H:i', $ts); }
    return $out;
}
/** Tandai slot dipakai. true = slot ini milik kita (belum pernah dijalankan). */
function sched_claim(string $kind, string $project, string $slot): bool {
    $s = db()->prepare("INSERT OR IGNORE INTO sched_log(kind,project,slot,started_at,status) VALUES(?,?,?,?, 'running')"); $s->execute([$kind, $project, $slot, now_utc()]); return $s->rowCount() === 1;
}
function sched_finish(string $kind, string $project, string $slot, string $status, string $note = ''): void {
    x('UPDATE sched_log SET finished_at=?, status=?, note=? WHERE kind=? AND project=? AND slot=?', [now_utc(), $status, mb_substr($note, 0, 500), $kind, $project, $slot]);
}
function sched_targets(array $cfg): array {
    $all = array_keys(projects()); $sel = array_values(array_intersect($all, $cfg['projects'])); return $cfg['projects'] ? $sel : $all;
}
function sched_window(int $days): ?array { $to = date('Y-m-d'); $from = date('Y-m-d', strtotime($to . ' -' . max(0, $days - 1) . ' day')); return day_window($from, $to); }
/** Postingan media sosial project yang layak di-crawl komentarnya: terbit dalam $days hari, belum antri, belum di-crawl dalam $recrawl jam. Terbaru lebih dulu. */
function sched_comment_candidates(string $slug, array $platforms, int $days, int $recrawlHours, int $limit): array {
    comments_schema(); project_schema(); project_excluded_schema();
    if (!$platforms || $limit < 1) return [];
    $from = gmdate(FMT, time() - $days * 86400); $again = gmdate(FMT, time() - $recrawlHours * 3600);
    $rows = q("SELECT s.id, s.url, s.origin FROM sources s
        WHERE s.origin IN (" . in_marks($platforms) . ") AND s.status!='rejected' AND s.published_at>=?
          AND EXISTS (SELECT 1 FROM source_subjects ss WHERE ss.source_id=s.id AND ss.project=?)
          AND NOT EXISTS (SELECT 1 FROM project_excluded e WHERE e.project=? AND e.source_id=s.id)
          AND NOT EXISTS (SELECT 1 FROM comment_jobs j WHERE j.source_id=s.id AND (j.status IN ('queued','running') OR (j.status IN ('done','empty') AND j.finished_at>=?)))
        ORDER BY s.published_at DESC LIMIT " . ($limit * 3), [...$platforms, $from, $slug, $slug, $again]);
    $out = []; foreach ($rows as $r) { if (comments_valid_url((string)$r['url'])) $out[] = $r; if (count($out) >= $limit) break; }
    return $out;
}
function sched_run_project_slot(string $slug, string $slot, array $cfg): string {
    if (is_running()) return 'tunda';
    if (!sched_claim('project', $slug, $slot)) return 'lewat';
    try {
        $r = run_pipeline(null, 'auto', true, ['project' => $slug, 'win' => sched_window($cfg['days'])]);
        if ($r === null) { x('DELETE FROM sched_log WHERE kind=? AND project=? AND slot=?', ['project', $slug, $slot]); return 'tunda'; } // ada crawling lain: coba lagi tick berikutnya
        backfill_summaries(40, 300);
        sched_finish('project', $slug, $slot, 'ok', "run #$r");
        return 'ok';
    } catch (Throwable $e) { sched_finish('project', $slug, $slot, 'error', $e->getMessage()); return 'error'; }
}
function sched_run_comment_slot(string $slug, string $slot, array $cfg): string {
    if (!sched_claim('comments', $slug, $slot)) return 'lewat';
    try {
        $c = sched_comment_candidates($slug, $cfg['platforms'], $cfg['days'], $cfg['recrawl_hours'], $cfg['max_posts']); $queued = 0;
        foreach (array_chunk(array_column($c, 'id'), COMMENTS_MAX_PER_REQUEST) as $chunk) {
            try { $queued += comments_enqueue($slug, $chunk, 'jadwal')['queued']; } catch (InvalidArgumentException $e) { sched_finish('comments', $slug, $slot, $queued ? 'ok' : 'error', "antri $queued: " . $e->getMessage()); return $queued ? 'ok' : 'error'; }
        }
        sched_finish('comments', $slug, $slot, 'ok', $queued ? "$queued postingan masuk antrian" : 'tidak ada postingan baru yang perlu di-crawl');
        return 'ok';
    } catch (Throwable $e) { sched_finish('comments', $slug, $slot, 'error', $e->getMessage()); return 'error'; }
}
/** Dipanggil cron tiap 5 menit. Mengembalikan baris log singkat. */
function sched_tick(?int $now = null): array {
    sched_schema(); sched_beat(); $log = [];
    $lock = @fopen(DATA . '/sched.lock', 'c'); if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ['tick lain sedang berjalan'];
    try {
        if (function_exists('th_token') && th_token() !== '') { $age = th_refresh_age_days(); if ($age === null || $age >= 7) { try { $log[] = th_refresh_token() ? 'token Threads diperpanjang' : 'token Threads belum bisa diperpanjang (dicoba lagi nanti)'; } catch (Throwable $e) { $log[] = 'token Threads: ' . $e->getMessage(); } } }
        x("DELETE FROM sched_log WHERE started_at<?", [gmdate(FMT, time() - 45 * 86400)]);
        x("UPDATE sched_log SET status='error', note='terhenti sebelum selesai', finished_at=? WHERE status='running' AND started_at<?", [now_utc(), gmdate(FMT, time() - 7200)]);
        $pc = sched_get('project_schedule');
        if ($pc['on']) foreach (sched_due_slots($pc['times'], $now) as $slot) foreach (sched_targets($pc) as $slug) {
            if (one("SELECT 1 x FROM sched_log WHERE kind='project' AND project=? AND slot=?", [$slug, $slot])) continue;
            $r = sched_run_project_slot($slug, $slot, $pc); if ($r !== 'lewat') $log[] = "project $slug $slot: $r";
        }
        $cc = sched_get('comment_schedule');
        if ($cc['on'] && $cc['platforms']) {
            $did = false;
            foreach (sched_due_slots($cc['times'], $now) as $slot) foreach (sched_targets($cc) as $slug) {
                if (one("SELECT 1 x FROM sched_log WHERE kind='comments' AND project=? AND slot=?", [$slug, $slot])) continue;
                $r = sched_run_comment_slot($slug, $slot, $cc); if ($r !== 'lewat') { $log[] = "komentar $slug $slot: $r"; $did = true; }
            }
            if ($did || one("SELECT 1 x FROM comment_jobs WHERE status='queued' AND requested_by='jadwal'")) { $w = comments_work(1500); $log[] = $w['busy'] ? 'pekerja komentar lain sedang berjalan' : "komentar diproses: {$w['processed']}" . ($w['error'] !== '' ? " · {$w['error']}" : ''); }
        }
    } finally { flock($lock, LOCK_UN); fclose($lock); }
    return $log ?: ['tidak ada jadwal jatuh tempo'];
}
/** Ringkasan untuk halaman Pengaturan. */
function sched_status(): array {
    sched_schema(); $out = ['beat_age' => sched_beat_age(), 'stale' => SCHED_BEAT_STALE, 'cron' => '*/5 * * * * php8.3 ' . ROOT . '/cron.php tick >> ' . DATA . '/cron.log 2>&1', 'kinds' => []];
    foreach (['project' => 'project_schedule', 'comments' => 'comment_schedule'] as $k => $key) {
        $cfg = sched_get($key); $next = null;
        if ($cfg['on'] && $cfg['times']) {
            foreach ([0, 1] as $d) foreach ($cfg['times'] as $t) { $ts = strtotime(date('Y-m-d', time() + $d * 86400) . " $t:00"); if ($ts > time() && ($next === null || $ts < $next)) $next = $ts; }
        }
        $last = q('SELECT project, slot, status, note, finished_at FROM sched_log WHERE kind=? ORDER BY id DESC LIMIT 8', [$k]);
        $out['kinds'][$k] = ['next' => $next ? date('Y-m-d H:i', $next) : null, 'last' => $last, 'targets' => count(sched_targets($cfg))];
    }
    return $out;
}
