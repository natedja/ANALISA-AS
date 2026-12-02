<?php
/** YOUTUBE — crawling lewat YouTube Data API v3 (resmi, memakai API key).
 *  1) Pencarian video per kata kunci / hashtag subjek project (search.list → videos.list untuk statistik + deskripsi lengkap), dipakai tombol ▶ Run dan jadwal crawling project.
 *  2) Video dari kanal tertentu (opsional, "youtube": {"channels": ["@handle", "UC…"]} di projects/<slug>/project.json) lewat daftar unggahan kanal (murah: 1 unit per halaman).
 *  3) Komentar video (commentThreads.list + comments.list untuk balasan) lewat antrian komentar yang sama dengan platform lain (tanpa browser).
 *  Kuota bawaan Google: 10.000 unit/hari. search.list = 100 unit per halaman (maks. 50 hasil), lainnya 1 unit. Pemakaian dicatat per hari (zona Pasifik, sama dengan reset kuota Google)
 *  dan pencarian dihentikan bila melewati YOUTUBE_DAILY_UNITS (bawaan 9000) supaya komentar masih bisa diambil. */
const YT_BASE = 'https://www.googleapis.com/youtube/v3';
const YT_COST = ['search' => 100];

class YtException extends RuntimeException {
    public string $reason;
    public function __construct(string $msg, int $http = 0, string $reason = '') { parent::__construct($msg, $http); $this->reason = $reason; }
    public function quota(): bool { return in_array($this->reason, ['quotaExceeded', 'dailyLimitExceeded', 'rateLimitExceeded', 'userRateLimitExceeded'], true); }
}
function yt_key(): string { return env('YOUTUBE_API_KEY'); }
function yt_ready(): bool { return yt_key() !== ''; }
/** Pengambil HTTP; bisa diganti di tes lewat $GLOBALS['YT_HTTP'] (fn(string $url): array [status, body, error]). */
function yt_fetch(string $url): array {
    if (isset($GLOBALS['YT_HTTP'])) return ($GLOBALS['YT_HTTP'])($url);
    return http('GET', $url, ['timeout' => 25, 'headers' => ['Accept: application/json']]);
}
function yt_day_key(string $mod = 'now'): string { return 'yt_units_' . (new DateTime($mod, new DateTimeZone('America/Los_Angeles')))->format('Ymd'); }
function yt_units_today(): int { return (int)(one('SELECT value FROM settings WHERE key=?', [yt_day_key()])['value'] ?? 0); }
function yt_units_add(int $n): void {
    if ($n <= 0) return;
    x('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=CAST(value AS INTEGER)+?', [yt_day_key(), (string)$n, $n]);
    x("DELETE FROM settings WHERE key LIKE 'yt_units_%' AND key<?", [yt_day_key('-5 day')]);
}
function yt_budget(): int { return max(500, min(10000000, (int)(env('YOUTUBE_DAILY_UNITS', '9000') ?: 9000))); }
/** Satu panggilan API. $path mis. 'search'. Melempar YtException (->reason = alasan Google, mis. quotaExceeded, commentsDisabled). Dicoba ulang sekali untuk galat jaringan / 5xx. */
function yt_call(string $path, array $params): array {
    if (!yt_ready()) throw new YtException('YOUTUBE_API_KEY belum diisi', 0, 'noKey');
    $url = YT_BASE . '/' . $path . '?' . http_build_query($params + ['key' => yt_key()]);
    for ($try = 0; ; $try++) {
        $r = yt_fetch($url);
        if (ok_status($r)) { yt_units_add(YT_COST[$path] ?? 1); $j = json_decode((string)$r[1], true); return is_array($j) ? $j : []; }
        if (($r[0] === 0 || $r[0] >= 500) && $try < 1) { ai_sleep(1.5); continue; }
        $j = json_decode((string)$r[1], true); $e = is_array($j) ? ($j['error'] ?? []) : []; $reason = (string)($e['errors'][0]['reason'] ?? ($e['status'] ?? ''));
        $msg = (string)($e['message'] ?? ($r[2] ?: 'tidak ada jawaban'));
        throw new YtException('YouTube API HTTP ' . $r[0] . ($reason !== '' ? " ($reason)" : '') . ': ' . mb_substr($msg, 0, 180), (int)$r[0], $reason);
    }
}
/** Uji koneksi (tombol "Uji" di Pengaturan): [status, body, error] seperti http(). 1 unit kuota. */
function yt_ping(): array { return yt_fetch(YT_BASE . '/videos?' . http_build_query(['part' => 'id', 'chart' => 'mostPopular', 'regionCode' => 'ID', 'maxResults' => 1, 'key' => yt_key()])); }

/** ID video (11 karakter) dari tautan watch?v= / youtu.be / shorts / live / embed; null bila bukan tautan video YouTube. */
function yt_video_id(string $url): ?string {
    $u = parse_url(trim($url)); if (!is_array($u) || !in_array($u['scheme'] ?? '', ['http', 'https'], true)) return null;
    $h = preg_replace('/^(www|m|music)\./', '', strtolower((string)($u['host'] ?? ''))); $path = (string)($u['path'] ?? '');
    if ($h === 'youtu.be') return preg_match('~^/([A-Za-z0-9_-]{11})/?$~', $path, $m) ? $m[1] : null;
    if ($h !== 'youtube.com') return null;
    if ($path === '/watch') { parse_str((string)($u['query'] ?? ''), $q); return isset($q['v']) && preg_match('/^[A-Za-z0-9_-]{11}$/', (string)$q['v']) ? (string)$q['v'] : null; }
    return preg_match('~^/(?:shorts|live|embed|v)/([A-Za-z0-9_-]{11})/?$~', $path, $m) ? $m[1] : null;
}
function yt_watch_url(string $id): string { return 'https://www.youtube.com/watch?v=' . $id; }
function yt_clean(string $s): string { return trim((string)preg_replace('/\s+/u', ' ', html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'))); }

/** Detail video (judul, deskripsi lengkap, tag, statistik) untuk daftar ID, 50 per panggilan. Mengembalikan id => item API. */
function yt_videos(array $ids): array {
    $out = [];
    foreach (array_chunk(array_values(array_unique($ids)), 50) as $ch) {
        $j = yt_call('videos', ['part' => 'snippet,statistics', 'id' => implode(',', $ch), 'maxResults' => 50, 'hl' => 'id']);
        foreach ($j['items'] ?? [] as $v) if (!empty($v['id'])) $out[(string)$v['id']] = $v;
    }
    return $out;
}
/** Item standar pipeline dari satu video. Suka/komentar ditulis di akhir cuplikan "(suka N, komentar M)" (dibaca project_engagement()); ditiadakan bila disembunyikan pemilik video. */
function yt_item(array $v): ?array {
    $id = (string)($v['id'] ?? ''); $sn = $v['snippet'] ?? []; if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $id) || !$sn) return null;
    $title = yt_clean((string)($sn['title'] ?? '')); $desc = yt_clean((string)($sn['description'] ?? '')); $chan = yt_clean((string)($sn['channelTitle'] ?? ''));
    if ($title === '' || strtolower((string)($sn['liveBroadcastContent'] ?? '')) === 'upcoming') return null;
    $st = $v['statistics'] ?? []; $lk = isset($st['likeCount']) ? (int)$st['likeCount'] : null; $cm = isset($st['commentCount']) ? (int)$st['commentCount'] : null;
    $eng = ($lk !== null || $cm !== null) ? ' (' . ($lk !== null ? "suka $lk" . ($cm !== null ? ', ' : '') : '') . ($cm !== null ? "komentar $cm" : '') . ')' : '';
    $t = mb_strlen($title) > 140 ? rtrim(mb_substr($title, 0, 140)) . '…' : $title;
    if (mb_strlen($t) < 15) $t = 'Video YouTube' . ($chan !== '' ? " $chan" : '') . ": $t";
    $ts = !empty($sn['publishedAt']) ? strtotime((string)$sn['publishedAt']) : false;
    $tags = array_values(array_filter(array_map('strval', (array)($sn['tags'] ?? [])), fn($x) => preg_match('/^[\p{L}\p{N}_]{2,60}$/u', $x) === 1)); // hanya tag satu kata yang bisa jadi hashtag
    return ['url' => yt_watch_url($id), 'hashtags' => post_hashtags_str($title . ' ' . $desc, $tags), 'title' => $t, 'snippet' => mb_substr($desc !== '' ? $desc : $title, 0, 380) . $eng,
            'media' => $chan !== '' ? $chan : 'YouTube', 'published_at' => iso_ts($ts ?: null), 'origin' => 'YouTube', 'province_hint' => null, 'hint_soft' => true, 'force_keep' => true, 'subjects' => [],
            '_text' => $title . ' ' . $desc . ' ' . implode(' ', (array)($sn['tags'] ?? []))];
}
/** Kata kunci/hashtag yang dicari di YouTube: bergiliran antar subjek (kata kunci dulu, lalu hashtag), maks. YOUTUBE_MAX_TERMS (bawaan 4, 1–12) supaya kuota tidak habis. */
function yt_terms(string $slug): array {
    $p = projects()[$slug] ?? null; if (!$p) return [];
    $max = max(1, min(12, (int)(env('YOUTUBE_MAX_TERMS', '4') ?: 4))); $per = [];
    foreach ($p['subjects'] as $sub) { $t = project_social_terms($sub); $w = []; foreach ($t['keywords'] as $k) $w[] = $k; foreach ($t['tags'] as $g) $w[] = '#' . ltrim($g, '#'); $per[] = $w; }
    $terms = []; $seen = [];
    for ($i = 0; count($terms) < $max; $i++) {
        $any = false;
        foreach ($per as $w) if (isset($w[$i])) { $any = true; $k = mb_strtolower($w[$i]); if (!isset($seen[$k]) && count($terms) < $max) { $seen[$k] = 1; $terms[] = $w[$i]; } }
        if (!$any) break;
    }
    return $terms;
}
/** Pencarian video satu istilah: daftar ID. Halaman sampai YOUTUBE_SEARCH_PAGES (bawaan 2, maks. 5), urut terbaru, dalam periode crawling (atau usia maksimum bila tanpa periode). $stop = 'budget' bila berhenti karena batas kuota harian aplikasi. */
function yt_search(string $term, ?array $win, int $maxAgeH, ?string &$stop = null): array {
    $pages = max(1, min(5, (int)(env('YOUTUBE_SEARCH_PAGES', '2') ?: 2)));
    $after = $win ? gmdate('Y-m-d\TH:i:s\Z', $win['from']) : gmdate('Y-m-d\TH:i:s\Z', time() - max($maxAgeH, 24) * 3600);
    $before = $win ? gmdate('Y-m-d\TH:i:s\Z', $win['to'] + 60) : null;
    $ids = []; $tok = null;
    for ($i = 0; $i < $pages; $i++) {
        if (yt_units_today() + YT_COST['search'] > yt_budget()) { $stop = 'budget'; break; }
        $j = yt_call('search', ['part' => 'snippet', 'type' => 'video', 'q' => $term, 'order' => 'date', 'maxResults' => 50, 'publishedAfter' => $after, 'regionCode' => 'ID', 'relevanceLanguage' => 'id']
            + ($before ? ['publishedBefore' => $before] : []) + ($tok ? ['pageToken' => $tok] : []));
        foreach ($j['items'] ?? [] as $it) if (!empty($it['id']['videoId'])) $ids[(string)$it['id']['videoId']] = true;
        $tok = $j['nextPageToken'] ?? null; if (!$tok) break;
    }
    return array_keys($ids);
}
/** Video terbaru satu kanal lewat daftar unggahan (1 unit/halaman). $ref = ID kanal (UC…) atau @handle. Berhenti setelah lewat awal periode. */
function yt_channel_videos(string $ref, ?array $win, int $maxAgeH): array {
    $ref = trim($ref);
    if (preg_match('/^UC[A-Za-z0-9_-]{22}$/', $ref)) $uploads = 'UU' . substr($ref, 2);
    else {
        $j = yt_call('channels', ['part' => 'contentDetails', 'forHandle' => '@' . ltrim($ref, '@')]);
        $uploads = (string)($j['items'][0]['contentDetails']['relatedPlaylists']['uploads'] ?? '');
        if ($uploads === '') throw new YtException("Kanal $ref tidak ditemukan", 404, 'channelNotFound');
    }
    $from = $win ? $win['from'] : time() - max($maxAgeH, 24) * 3600; $to = $win ? $win['to'] + 60 : PHP_INT_MAX; $ids = []; $tok = null;
    for ($i = 0; $i < 3; $i++) {
        $j = yt_call('playlistItems', ['part' => 'contentDetails', 'playlistId' => $uploads, 'maxResults' => 50] + ($tok ? ['pageToken' => $tok] : []));
        $old = false;
        foreach ($j['items'] ?? [] as $it) {
            $ts = strtotime((string)($it['contentDetails']['videoPublishedAt'] ?? '')) ?: 0; $vid = (string)($it['contentDetails']['videoId'] ?? '');
            if ($vid === '' || !$ts) continue;
            if ($ts < $from) { $old = true; continue; }
            if ($ts <= $to) $ids[$vid] = true;
        }
        $tok = $j['nextPageToken'] ?? null; if ($old || !$tok) break;
    }
    return array_keys($ids);
}
/** Collector YouTube untuk ▶ Run project dan jadwal. Hasil langsung ditautkan ke subjek yang kata kuncinya ada di judul/deskripsi/tag video (dan tidak kena kata pengecualian). */
function col_youtube(array $s, callable $L, string $slug): array {
    $p = projects()[$slug] ?? null; if (!$p) return [];
    $win = crawl_win(); $terms = yt_terms($slug); $chans = array_slice((array)($p['youtube']['channels'] ?? []), 0, 10);
    if (!$terms && !$chans) { $L('YouTube: tidak ada kata kunci/hashtag/kanal untuk dicari'); return []; }
    $u0 = yt_units_today(); $cand = []; $fail = 0; $calls = 0; $quota = false;
    $L('  YouTube: ' . count($terms) . ' kata kunci/hashtag' . ($chans ? ', ' . count($chans) . ' kanal' : '') . ' (kuota hari ini terpakai ±' . $u0 . ' dari batas aplikasi ' . yt_budget() . ')');
    foreach ($terms as $t) {
        if ($quota) break; $calls++;
        try {
            $stop = null; $ids = yt_search($t, $win, (int)$s['max_age_hours'], $stop); foreach ($ids as $id) $cand[$id] = true;
            $L("  YouTube \"$t\": " . count($ids) . ' video' . ($stop === 'budget' ? ' (berhenti: batas kuota harian aplikasi tercapai)' : '')); if ($stop === 'budget') $quota = true;
        } catch (YtException $e) {
            $fail++; $L("  YouTube \"$t\" gagal: " . $e->getMessage()); if ($e->quota()) $quota = true;
            if (in_array($e->reason, ['keyInvalid', 'accessNotConfigured', 'noKey'], true)) throw new RuntimeException($e->getMessage()); // semua permintaan pasti gagal juga
        }
    }
    foreach ($chans as $c) {
        $calls++;
        try { $ids = yt_channel_videos($c, $win, (int)$s['max_age_hours']); foreach ($ids as $id) $cand[$id] = true; $L("  YouTube kanal $c: " . count($ids) . ' video dalam periode'); }
        catch (YtException $e) { $fail++; $L("  YouTube kanal $c gagal: " . $e->getMessage()); if ($e->quota()) break; }
    }
    if (!$cand) { if ($calls && $fail === $calls) throw new RuntimeException('YouTube: semua permintaan gagal (cek YOUTUBE_API_KEY, API "YouTube Data API v3" sudah diaktifkan, dan kuota harian)'); return []; }
    try { $det = yt_videos(array_keys($cand)); } catch (YtException $e) { throw new RuntimeException('YouTube: detail video gagal (' . $e->getMessage() . ')'); }
    $by = []; $drop = 0; $out = 0;
    foreach ($det as $v) {
        $it = yt_item($v); if (!$it) continue;
        $ts = $it['published_at'] ? strtotime($it['published_at']) : 0;
        if ($win && (!$ts || $ts < $win['from'] || $ts > $win['to'] + 60)) { $out++; continue; }
        $use = []; foreach ($p['subjects'] as $k => $sub) if (project_match($sub, $it['_text'])) $use[$slug . '|' . $k] = [$slug, $k];
        unset($it['_text']);
        if (!$use) { $drop++; continue; }
        $uk = url_key(norm_url($it['url'])); if ($uk === '') continue;
        $by[$uk] = $it; $by[$uk]['subjects'] = array_values($use);
    }
    // jumlah suka/komentar video yang SUDAH ada di database diperbarui (angkanya berubah terus)
    $upd = 0;
    foreach ($by as $it) if (preg_match('/\((?:suka \d+(?:, komentar \d+)?|komentar \d+)\)$/u', (string)$it['snippet']))
        $upd += (int)x("UPDATE sources SET snippet=? WHERE url=? AND origin='YouTube' AND snippet!=?", [$it['snippet'], norm_url((string)$it['url']), $it['snippet']]);
    $L('YouTube: ' . count($cand) . ' video unik ditemukan → ' . count($by) . ' cocok kata kunci project' . ($drop ? ", $drop dibuang (teks tidak memuat kata kunci / kena kata pengecualian)" : '') . ($out ? ", $out di luar periode" : '')
        . ($upd ? ", jumlah suka/komentar $upd video lama diperbarui" : '') . ' · kuota terpakai run ini ±' . (yt_units_today() - $u0) . ' unit');
    return array_values($by);
}

/** Komentar satu video: ['comments' => [[comment_id, username, text, permalink], ...], 'stats' => [likes, comments], 'disabled' => bool]. Komentar utama = commentThreads (urut terbaru);
 *  balasan yang tidak ikut (lebih dari 5 per utas) diambil lewat comments.list untuk maks. YOUTUBE_REPLY_THREADS utas. Batas YOUTUBE_COMMENT_LIMIT per video (bawaan 300, 20–3000). */
function yt_comments(string $videoId, int $limit = 0): array {
    $limit = $limit ?: max(20, min(3000, (int)(env('YOUTUBE_COMMENT_LIMIT', '300') ?: 300))); $replyThreads = max(0, min(100, (int)(env('YOUTUBE_REPLY_THREADS', '30') ?: 30)));
    $res = ['comments' => [], 'stats' => [], 'disabled' => false]; $seen = [];
    try {
        $st = yt_videos([$videoId])[$videoId]['statistics'] ?? [];
        if (isset($st['likeCount'])) $res['stats']['likes'] = (int)$st['likeCount'];
        if (isset($st['commentCount'])) $res['stats']['comments'] = (int)$st['commentCount'];
    } catch (YtException $e) { if ($e->quota()) throw $e; }
    $add = function (array $c) use (&$res, &$seen, $videoId, $limit) {
        $id = (string)($c['id'] ?? ''); $sn = $c['snippet'] ?? []; $text = trim((string)($sn['textDisplay'] ?? $sn['textOriginal'] ?? ''));
        if ($id === '' || $text === '' || isset($seen[$id]) || count($res['comments']) >= $limit) return;
        $seen[$id] = 1; $res['comments'][] = ['comment_id' => $id, 'username' => trim((string)($sn['authorDisplayName'] ?? '')), 'text' => $text, 'permalink' => yt_watch_url($videoId) . '&lc=' . $id];
    };
    $tok = null; $more = [];
    try {
        for ($i = 0; $i < 40 && count($res['comments']) < $limit; $i++) {
            $j = yt_call('commentThreads', ['part' => 'snippet,replies', 'videoId' => $videoId, 'maxResults' => 100, 'order' => 'time', 'textFormat' => 'plainText'] + ($tok ? ['pageToken' => $tok] : []));
            foreach ($j['items'] ?? [] as $th) {
                $top = $th['snippet']['topLevelComment'] ?? []; $add($top);
                $inc = $th['replies']['comments'] ?? []; foreach ($inc as $rp) $add($rp);
                if ((int)($th['snippet']['totalReplyCount'] ?? 0) > count($inc) && !empty($top['id'])) $more[] = (string)$top['id'];
            }
            $tok = $j['nextPageToken'] ?? null; if (!$tok) break;
        }
    } catch (YtException $e) {
        if ($e->reason === 'commentsDisabled') { $res['disabled'] = true; return $res; }
        if ($e->reason === 'videoNotFound' || $e->getCode() === 404) throw new YtException('Video tidak ditemukan / sudah dihapus', 404, 'videoNotFound');
        throw $e;
    }
    foreach (array_slice($more, 0, $replyThreads) as $pid) {
        if (count($res['comments']) >= $limit) break;
        $rt = null;
        for ($i = 0; $i < 5 && count($res['comments']) < $limit; $i++) {
            try { $j = yt_call('comments', ['part' => 'snippet', 'parentId' => $pid, 'maxResults' => 100, 'textFormat' => 'plainText'] + ($rt ? ['pageToken' => $rt] : [])); }
            catch (YtException $e) { if ($e->quota()) throw $e; break; }
            foreach ($j['items'] ?? [] as $rp) $add($rp);
            $rt = $j['nextPageToken'] ?? null; if (!$rt) break;
        }
    }
    return $res;
}
/** Kerjakan job komentar YouTube (tanpa browser); hasil per job disimpan lewat comments_finish_job(). Kuota habis / key bermasalah: sisa job YouTube ditandai gagal dengan pesan jelas.
 *  Mengembalikan '' (kegagalan YouTube tidak boleh menggagalkan platform lain di batch yang sama). */
function yt_run_group(array $jobs): string {
    $dead = null;
    foreach ($jobs as $j) {
        if ($dead !== null) { comments_finish_job($j, ['status' => 'error', 'error' => $dead]); continue; }
        $vid = yt_video_id((string)$j['url']);
        if ($vid === null) { comments_finish_job($j, ['status' => 'error', 'error' => 'Tautan bukan video YouTube']); continue; }
        if (!yt_ready()) { $dead = 'YOUTUBE_API_KEY belum diisi di .env'; comments_finish_job($j, ['status' => 'error', 'error' => $dead]); continue; }
        try {
            $r = yt_comments($vid);
            if ($r['disabled']) comments_finish_job($j, ['status' => 'no_comments', 'error' => 'Pemilik video menonaktifkan komentar', 'stats' => $r['stats']]);
            else comments_finish_job($j, ['status' => 'success', 'comments' => $r['comments'], 'stats' => $r['stats']]);
        } catch (YtException $e) {
            if ($e->quota()) $dead = 'Kuota harian YouTube API habis (reset sekitar pukul 14.00 WIB). Crawl komentar lagi setelah itu.';
            elseif (in_array($e->reason, ['keyInvalid', 'accessNotConfigured', 'ipRefererBlocked'], true)) $dead = mb_substr($e->getMessage(), 0, 280);
            comments_finish_job($j, ['status' => 'error', 'error' => $dead ?? mb_substr($e->getMessage(), 0, 280)]);
        } catch (Throwable $e) { comments_finish_job($j, ['status' => 'error', 'error' => mb_substr($e->getMessage(), 0, 280)]); }
    }
    return '';
}
