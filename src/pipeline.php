<?php
require_once __DIR__ . '/instagram.php'; // crawler Instagram (antrian crawling memanggil ig_ready() / col_instagram())
require_once __DIR__ . '/social_search.php'; // pencarian hashtag / kata kunci media sosial
const W_MEDIA = 35, W_ART = 20, W_RECENCY = 25, W_TREND = 20, W_MULTIPROV = 5; // bobot skor "ramai" (usulan awal)

/** PERIODE CRAWLING. Dipilih dari kolom tanggal (dari–sampai, hari kalender WIB). null = tanpa periode (mode biasa: usia maksimum berita = setting max_age_hours).
 *  Struktur: from/to = timestamp (awal hari "dari" s/d akhir hari "sampai", WIB), from_iso/to_iso = UTC ISO, from_d/to_d = YYYY-MM-DD. */
const WINDOW_MAX_DAYS = 31;
function day_window(string $from, string $to): array {
    foreach ([$from, $to] as $d) if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4))) throw new InvalidArgumentException('Format tanggal harus YYYY-MM-DD');
    if ($from > $to) [$from, $to] = [$to, $from];
    $today = date('Y-m-d');
    if ($from > $today) throw new InvalidArgumentException('Tanggal mulai belum terjadi');
    if ($to > $today) $to = $today;
    $f = strtotime("$from 00:00:00"); $t = strtotime("$to 23:59:59");
    if (($t - $f) > WINDOW_MAX_DAYS * 86400) throw new InvalidArgumentException('Periode maksimal ' . WINDOW_MAX_DAYS . ' hari per crawling');
    return ['from' => $f, 'to' => min($t, time()), 'from_iso' => gmdate(FMT, $f), 'to_iso' => gmdate(FMT, $t), 'from_d' => $from, 'to_d' => $to];
}
function make_window(?string $from, ?string $to): ?array {
    $from = trim((string)$from); $to = trim((string)$to);
    if ($from === '' && $to === '') return null;
    return day_window($from ?: $to, $to ?: $from);
}
/** Periode crawling yang sedang berjalan (diset run_pipeline); dibaca collector yang mendukung filter tanggal. */
function crawl_win(): ?array { return $GLOBALS['CRAWL_WIN'] ?? null; }

function current_session(?int $ts = null): string { return (int)date('G', $ts ?? time()) < 12 ? '0930' : '1430'; }
function is_running(): bool {
    $r = one("SELECT started_at FROM runs WHERE status='running' ORDER BY id DESC LIMIT 1");
    if (!$r) return false;
    if (strtotime($r['started_at']) < time() - 1200) { x("UPDATE runs SET status='error' WHERE status='running'"); return false; } // run macet > 20 menit
    return true;
}
/** Filter dasar per item: tautan konten valid, judul cukup panjang, dan waktu terbit. Tanpa periode: tidak lebih tua dari usia maksimum (postingan media sosial minimal 24 jam,
 *  karena Instagram recent_media memang 24 jam). Dengan periode: hanya item yang terbit di dalam periode; item tanpa tanggal terbit dibuang. URL dinormalisasi. */
function valid_items(array $items, array $s, ?array $win = null): array {
    $out = [];
    foreach ($items as $it) {
        $u = norm_url($it['url'] ?? '');
        if (!str_starts_with($u, 'http') || !is_content_link($u) || mb_strlen($it['title'] ?? '') < 15) continue;
        $ts = !empty($it['published_at']) ? strtotime($it['published_at']) : false;
        if ($win) { if (!$ts || $ts < $win['from'] || $ts > $win['to'] + 60) continue; }
        else { $h = in_array($it['origin'] ?? '', SOCIAL, true) ? max((int)$s['max_age_hours'], 24) : (int)$s['max_age_hours']; if ($ts && $ts < time() - $h * 3600) continue; }
        $it['url'] = $u; $out[] = $it;
    }
    return $out;
}
const TITLE_DUP_DAYS = 3; // kunci situs+judul hanya dianggap duplikat dalam jendela ini (judul rutin seperti "Prakiraan cuaca hari ini" muncul lagi esok hari); kunci tautan berlaku selamanya
/** CEK SILANG antar sumber. Tiap batch hasil sebuah sumber dibandingkan dengan (1) semua tautan yang sudah ada di database / pernah diproses crawling sebelumnya (tabel seen), dan
 *  (2) item yang sudah dibawa sumber lain pada crawling ini ($run: kunci => indeks di $items). Duplikat dibuang; item baru ditambahkan ke $items.
 *  Duplikat dalam crawling yang sama tidak hilang begitu saja: sinyal tren (trend_boost + cluster) dari Google Trends digabungkan ke item yang sudah ada supaya skor "ramai" tidak turun.
 *  Item yang dulu dibuang karena skor rendah (stored=0) boleh masuk lagi hanya bila kini membawa sinyal tren. Mengembalikan jumlah: new, dup_db, dup_run. */
function merge_batch(array &$items, array $batch, array &$run): array {
    $cand = []; $all = [];
    foreach ($batch as $n => $it) { $ks = item_keys((string)$it['url'], (string)($it['title'] ?? ''), (string)($it['media'] ?? '')); if (!$ks) continue; $cand[$n] = $ks; foreach ($ks as $k) $all[$k] = 1; }
    $known = [];
    $tcut = cutoff('-' . TITLE_DUP_DAYS . ' day');
    foreach (array_chunk(array_keys($all), 500) as $ch) foreach (q('SELECT k,stored,seen_at FROM seen WHERE k IN (' . in_marks($ch) . ')', $ch) as $r) {
        if ($r['k'][0] === 't' && (string)$r['seen_at'] < $tcut) continue; // kunci judul lama diabaikan
        $known[$r['k']] = (int)$r['stored'];
    }
    $st = ['new'=>0, 'dup_db'=>0, 'dup_run'=>0];
    foreach ($cand as $n => $ks) {
        $it = $batch[$n]; $j = null;
        foreach ($ks as $k) if (isset($run[$k])) { $j = $run[$k]; break; }
        if ($j !== null) {
            if (isset($it['trend_boost']) && !isset($items[$j]['trend_boost'])) { $items[$j]['trend_boost'] = $it['trend_boost']; $items[$j]['cluster'] = $it['cluster']; $items[$j]['cluster_fixed'] = true; }
            foreach ($ks as $k) $run[$k] = $j;
            $st['dup_run']++; continue;
        }
        $was = -1; foreach ($ks as $k) $was = max($was, $known[$k] ?? -1);
        if ($was === 1 || ($was === 0 && !isset($it['trend_boost']) && empty($it['force_keep']))) { $st['dup_db']++; continue; }
        $it['_keys'] = $ks; $items[] = $it; $j = array_key_last($items);
        foreach ($ks as $k) $run[$k] = $j;
        $st['new']++;
    }
    return $st;
}
function score_items(array $items, ?array $win = null): array {
    $g = []; foreach ($items as $k => $it) $g[norm($it['cluster'] ?? $it['title'])][] = $k;
    foreach ($g as $ks) {
        $media = count(array_unique(array_map(fn($k) => $items[$k]['media'], $ks))); $n = count($ks);
        $hasT = (bool)array_filter($ks, fn($k) => $items[$k]['origin'] === 'Google Trends' || isset($items[$k]['trend_boost']));
        $trend = $hasT ? max(array_map(fn($k) => $items[$k]['trend_boost'] ?? 0, $ks)) : 0;
        $provs = array_unique(array_filter(array_map(fn($k) => $items[$k]['province'], $ks), fn($p) => $p !== 'Nasional'));
        foreach ($ks as $k) {
            $it = &$items[$k]; $age = 12.0;
            if (!empty($it['published_at'])) $age = (time() - strtotime($it['published_at'])) / 3600;
            $rec = $win ? 0.5 : max(0.0, 1 - $age / 24); // dengan periode (backdate) kesegaran netral, supaya hari-hari awal periode tidak otomatis kalah skor
            $tr = $trend ? 0.5 + min($trend, 100) / 200 : ($it['origin'] === 'GPT Web Search' ? 0.3 : 0);
            $it['score'] = (int)round(min(100, W_MEDIA * min($media, 4) / 4 + W_ART * min($n, 6) / 6 + W_RECENCY * $rec + W_TREND * $tr + (count($provs) > 1 ? W_MULTIPROV : 0)));
            unset($it);
        }
    }
    return $items;
}
/** Firecrawl: lengkapi teks berita baru yang cuplikannya kosong/pendek (maks. FIRECRAWL_PER_RUN per crawling) agar klasifikasi AI lebih akurat. Hanya berita yang belum ada di database. */
const FIRECRAWL_PER_RUN = 10;
function fc_fill(array &$items, callable $L): int {
    $n = 0;
    foreach ($items as &$it) {
        if ($n >= FIRECRAWL_PER_RUN) break;
        if (mb_strlen((string)($it['snippet'] ?? '')) >= 80 || in_array($it['origin'] ?? '', SOCIAL, true) || one('SELECT id FROM sources WHERE url=?', [norm_url((string)$it['url'])])) continue;
        $t = article_text((string)$it['url'], 500); if ($t) { $it['snippet'] = $t; $n++; }
    }
    $L("  Firecrawl: $n berita dilengkapi teksnya (batas " . FIRECRAWL_PER_RUN . ' per crawling)');
    return $n;
}
/** Antrian crawling, urut dari sumber dengan jatah gratis terbesar ke terkecil.
 *  [kunci, label, aktif?, key tersedia?, pesan bila key kosong, jeda menit, fungsi, kanal ('online'|'social'), hanya-data-terkini?].
 *  Kanal dipakai tombol "Jalankan crawling": Overview = semua, Media Online = 'online', Media Sosial = 'social'.
 *  hanya-data-terkini = sumber yang tidak bisa mundur ke tanggal lampau (Google Trends, AI web search): dilewati bila periode berakhir > 24 jam lalu. */
function crawl_queue(array $s, callable $L, array &$items): array {
    $cd = (int)$s['quota_cooldown_min']; $ai = ai_has_key(); $noai = 'OPENAI_API_KEY/GEMINI_API_KEY kosong';
    return [
        ['rss', 'RSS media nasional & lokal', $s['src_rss'], true, '', 15, fn() => col_rss($s, $L), 'online', false],
        ['project_kw', 'Project: kata kunci subjek (projects/)', $s['src_project'] ?? true, true, '', $cd, fn() => col_project($s, $L), 'online', false],
        ['instagram', 'Instagram: hashtag subjek project (Graph API)', $s['src_instagram'] ?? true, ig_ready(), 'INSTAGRAM_ACCESS_TOKEN kosong', $cd, fn() => col_instagram($s, $L), 'social', true], // Meta: recent_media hanya 24 jam terakhir
        ['firecrawl', 'Firecrawl (lengkapi teks berita)', $s['src_firecrawl'], env('FIRECRAWL_API_KEY') !== '', 'FIRECRAWL_API_KEY kosong', 0, function () use (&$items, $L) { fc_fill($items, $L); return []; }, 'online', false],
        ['newsapi', 'NewsAPI.org', $s['src_newsapi'], env('NEWSAPI_KEY') !== '', 'NEWSAPI_KEY kosong', $cd, fn() => col_newsapi($s, $L), 'online', false],
        ['gnews', 'GNews', $s['src_news'], news_provider() !== '', 'GNEWS_API_KEY kosong', $cd, fn() => col_news($s, $L, 'base'), 'online', false],
        ['trends', 'Google Trends via SerpApi', $s['src_trends'], env('SERPAPI_KEY') !== '', 'SERPAPI_KEY kosong', $cd, fn() => col_trends($s, $L, 'base'), 'online', true],
        ['gnews_prov', 'GNews: 1 query per provinsi', $s['src_news'] && $s['news_per_province'], news_provider() !== '', 'GNEWS_API_KEY kosong', $cd * 3, fn() => col_news($s, $L, 'province'), 'online', false],
        ['trends_prov', 'Trends per provinsi', $s['src_trends'] && $s['trends_per_province'], env('SERPAPI_KEY') !== '', 'SERPAPI_KEY kosong', $cd * 3, fn() => col_trends($s, $L, 'province'), 'online', true],
        ['ai_web', 'AI Web Search (' . ai_label() . ')', $s['src_gpt'], $ai, $noai, $cd, fn() => col_gpt($L), 'online', true],
        ['ai_social', 'Media sosial via AI web search', $s['src_social'], $ai, $noai, $cd, fn() => col_social_ai($L), 'social', true],
    ];
}
/** VERIFIKASI: sumber pending → isu terverifikasi. Topik sama (klaster) = SATU isu; topik yang sudah jadi isu 3 hari terakhir tinggal ditambahi tautannya.
 *  $merge=true: semua baris jadi satu isu (gabung manual, boleh lintas provinsi) dengan judul $title. Dipakai tombol approval dan verifikasi otomatis "Run" project.
 *  Mengembalikan daftar id isu yang dibuat / ditambahi (ringkasannya dibuat pemanggil: summarize_issue / backfill_summaries). */
function approve_sources(array $rows, string $by, bool $merge = false, string $title = ''): array {
    if (!$rows) return [];
    $groups = [];
    if ($merge) $groups['_'] = $rows;
    else foreach ($rows as $x) $groups[norm($x['cluster'] ?: $x['title'])][] = $x;
    $recent = $merge ? [] : q('SELECT id,title FROM issues WHERE created_at>=? AND demo=0', [cutoff('-3 day')]);
    $made = [];
    foreach ($groups as $gk => $g) {
        usort($g, fn($a, $b) => $b['score'] <=> $a['score']); $top = $g[0];
        $t = $merge && trim($title) !== '' ? trim($title) : ($top['cluster'] ?: $top['title']);
        $iid = null;
        if (!$merge) foreach ($recent as $ri) if (norm($ri['title']) === (string)$gk) { $iid = (int)$ri['id']; break; }
        if ($iid === null) $iid = x('INSERT INTO issues(title,province,category,score,summary_status,status,approved_by,approved_at,created_at) VALUES(?,?,?,?,?,?,?,?,?)', [$t, $top['province'], mode_of(array_column($g, 'category'), 'Lainnya'), max(array_column($g, 'score')), 'pending', 'approved', $by, now_utc(), now_utc()]);
        else x("UPDATE issues SET score=MAX(score,?), summary_status=CASE WHEN summary_status='done' AND trim(COALESCE(summary,''))!='' THEN 'done' ELSE 'pending' END WHERE id=?", [max(array_column($g, 'score')), $iid]); // isu yang sama (antar daerah) dan sudah punya ringkasan: ringkasan dipakai apa adanya, tidak dibuat ulang
        foreach ($g as $x) { x('INSERT OR IGNORE INTO issue_sources VALUES(?,?)', [$iid, $x['id']]); x("UPDATE sources SET status='approved' WHERE id=?", [$x['id']]); }
        refresh_issue($iid);
        $made[] = $iid;
    }
    return $made;
}
/** Lepas sumber dari isu terverifikasi: tautan isu dihapus, isu yang jadi kosong dihapus, sisanya dihitung ulang. Dipakai Tolak & Hapus terpilih. */
function sources_detach(array $ids): void {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0))); if (!$ids) return;
    $aff = [];
    foreach (array_chunk($ids, 400) as $ch) { $m = in_marks($ch);
        foreach (q("SELECT DISTINCT issue_id FROM issue_sources WHERE source_id IN ($m)", $ch) as $r) $aff[] = (int)$r['issue_id'];
        x("DELETE FROM issue_sources WHERE source_id IN ($m)", $ch); }
    foreach (array_unique($aff) as $iid) {
        if ((int)one('SELECT COUNT(*) n FROM issue_sources WHERE issue_id=?', [$iid])['n'] === 0) x('DELETE FROM issues WHERE id=?', [$iid]);
        else refresh_issue($iid);
    }
}
/** Hapus permanen sumber terpilih beserta tautan isu, komentar, antrian komentar, dan keterkaitan project. Kunci dedupe (tabel seen) tetap, jadi tautan yang sama tidak masuk lagi saat crawling. */
function sources_delete(array $ids): int {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0))); if (!$ids) return 0;
    sources_detach($ids); $n = 0;
    foreach (array_chunk($ids, 400) as $ch) { $m = in_marks($ch);
        foreach (['source_comments', 'comment_jobs', 'source_subjects', 'project_excluded'] as $t) { try { x("DELETE FROM $t WHERE source_id IN ($m)", $ch); } catch (Throwable $e) { /* tabel belum dibuat */ } }
        $n += (int)one("SELECT COUNT(*) n FROM sources WHERE id IN ($m)", $ch)['n'];
        x("DELETE FROM sources WHERE id IN ($m)", $ch); }
    return $n;
}
/** $opts: project = slug project (tombol "Run" di dashboard project): hanya kata kunci + hashtag project itu, media online + media sosial, dan hasilnya LANGSUNG terverifikasi (tanpa antrian approval).
 *  $opts: channel = 'all' (online + sosial, default) | 'online' | 'social'; win = periode dari make_window() atau null; terms = hasil parse_terms() (pencarian hashtag/kata kunci, hanya kanal social).
 *  Crawling dengan periode atau pencarian selalu mengabaikan jeda kuota (parameternya berbeda dari crawling biasa) dan TIDAK memulai jeda sumber. */
function run_pipeline(?string $session = null, string $trigger = 'manual', bool $force = false, array $opts = []): ?int {
    if (is_running()) return null;
    $ch = in_array($opts['channel'] ?? 'all', ['online', 'social'], true) ? $opts['channel'] : 'all'; $win = $opts['win'] ?? null; $terms = $opts['terms'] ?? null;
    $pj = isset($opts['project']) && isset(projects()[$opts['project']]) ? projects()[(string)$opts['project']] : null; if ($pj) { $ch = 'all'; $terms = null; }
    $defsoc = !empty($opts['default_social']) && !$terms && $ch === 'all'; // tombol Overview: sosial memakai daftar hashtag/kata kunci default wilayah
    $free = $force || $win || $terms || $pj; // abaikan jeda kuota
    $record = !$win && !$terms && !$pj;        // hanya crawling biasa (juga yang dipaksa Shift+klik) memulai jeda sumber; periode / pencarian tidak
    $GLOBALS['CRAWL_WIN'] = $win;
    $s = settings(); $session = $session ?: current_session();
    $rid = x('INSERT INTO runs(session,trigger,started_at,status,log) VALUES(?,?,?,?,?)', [$session, $trigger, now_utc(), 'running', '']);
    $log = [];
    x("DELETE FROM seen WHERE (stored=0 OR kind='t') AND seen_at<?", [cutoff('-14 day')]); // item skor rendah & kunci judul lama dilupakan setelah 14 hari
    $L = function (string $m) use (&$log, $rid) { $log[] = $m; x('UPDATE runs SET log=? WHERE id=?', [implode("\n", $log), $rid]); };
    try {
        if ($pj) $L('Mode: Run project "' . $pj['name'] . '" · kata kunci + hashtag terbaru (media online + media sosial)' . ($win ? " · periode {$win['from_d']} s/d {$win['to_d']} (WIB)" : '') . ' · hasil terverifikasi otomatis');
        else $L('Mode: ' . ['all' => 'Overview (media online + media sosial)', 'online' => 'media online saja', 'social' => 'media sosial saja'][$ch]
           . ($win ? " · periode {$win['from_d']} s/d {$win['to_d']} (WIB)" : '') . ($terms ? ' · pencarian: ' . terms_label($terms) : '') . ($defsoc ? ' · sosial: daftar default ' . count(default_social_terms()['keywords']) . ' wilayah + hashtag' : ''));
        $items = []; $run = []; $tagmap = []; // url => hashtag dari teks lengkap (semua item mentah, termasuk yang sudah ada di database)
        if ($pj) $active = project_run_queue($pj['slug'], $s, $win, $L);
        elseif ($terms) $active = social_search_queue($terms, $win, $L);
        else { $queue = crawl_queue($s, $L, $items); $active = array_values(array_filter($queue, fn($j) => $j[2] && ($ch === 'all' || $j[7] === $ch)));
            if ($defsoc) $active = array_merge(array_values(array_filter($active, fn($j) => $j[0] !== 'ai_social')), array_values(array_filter(default_social_queue($s, $win, $L), fn($j) => $j[2]))); }
        if (!$active) $L('Tidak ada sumber aktif.'); else $L('Antrian crawling: ' . implode(' → ', array_map(fn($j, $i) => ($i + 1) . ') ' . $j[1], $active, array_keys($active))));
        foreach ($active as [$key, $label, , $hasKey, $missing, $cool, $fn, , $live]) {
            if (!$hasKey) { $L("$label: dilewati ($missing)"); continue; }
            if ($win && $live && $win['to_iso'] < gmdate(FMT, time() - 86400)) { $L("$label: dilewati (hanya menyediakan data terkini, tidak bisa mundur ke periode {$win['from_d']} s/d {$win['to_d']})"); continue; }
            $last = one('SELECT last_ok FROM crawl_state WHERE step=?', [$key])['last_ok'] ?? null;
            if (!$free && $cool > 0 && $last && time() - strtotime($last) < $cool * 60) { $L("$label: dilewati, terakhir sukses " . intdiv(time() - strtotime($last), 60) . " menit lalu (jeda $cool menit, hemat kuota)"); continue; }
            try {
                $r = $fn(); if ($key === 'firecrawl') continue; // bukan sumber tautan
                if (!$r) { $L("$label: 0 item (tidak dihitung sukses, jeda tidak dimulai)"); continue; }
                foreach ($r as $it) if (isset($it['hashtags']) && ($u = norm_url((string)($it['url'] ?? ''))) !== '') $tagmap[$u] = trim(($tagmap[$u] ?? '') . ' ' . $it['hashtags']);
                $v = valid_items($r, $s, $win); $m = merge_batch($items, $v, $run); $dup = $m['dup_db'] + $m['dup_run'];
                $L("$label: " . count($r) . ' item mentah → ' . $m['new'] . ' baru, ' . $dup . ' duplikat (' . $m['dup_db'] . ' sudah ada di database, ' . $m['dup_run'] . ' sudah dibawa sumber lain)' . (count($r) > count($v) ? ', ' . (count($r) - count($v)) . ($win ? ' di luar periode / tanpa tanggal terbit / tidak valid' : ' tidak valid/kedaluwarsa') : ''));
                if ($record) x('INSERT INTO crawl_state(step,last_ok,last_n) VALUES(?,?,?) ON CONFLICT(step) DO UPDATE SET last_ok=excluded.last_ok,last_n=excluded.last_n', [$key, now_utc(), count($r)]);
            } catch (Throwable $e) { $L("$label: GAGAL (" . substr($e->getMessage(), 0, 160) . ')'); }
        }
        $L('Cek silang selesai: ' . count($items) . ' item baru dari semua sumber (tanpa duplikat)');
        $items = score_items(enrich($items, $L), $win);
        $ok = 0; $forced = 0; $kept = []; db()->beginTransaction();
        foreach ($items as $i) {
            // hasil AI web search / media sosial AI sudah dipilih mesin pencari sebagai yang sedang ramai, tetapi skornya selalu rendah (tanpa sinyal tren/banyak media): jangan dibuang oleh ambang skor
            $viaSearch = in_array($i['origin'] ?? '', array_merge(['GPT Web Search'], SOCIAL), true); if ($viaSearch && $i['score'] < $s['threshold']) $forced++;
            $keep = $i['score'] >= $s['threshold'] || $viaSearch || !empty($i['force_keep']); // force_keep: hasil kueri project, selalu masuk
            if ($keep) {
                x('INSERT OR IGNORE INTO sources(url,title,snippet,media,published_at,origin,province,category,sentiment,cluster,score,status,session,fetched_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                  [$i['url'],$i['title'],$i['snippet'],$i['media'],$i['published_at'],$i['origin'],$i['province'],$i['category'],$i['sentiment'],$i['cluster'] ?? null,$i['score'],'pending',$session,now_utc()]); $ok++; $kept[] = $i['url'];
                if (!empty($i['subjects'])) project_link((string)$i['url'], $i['subjects']);
            }
            // semua item yang diproses dicatat (juga yang skornya rendah) supaya sumber lain di crawling berikutnya tidak memprosesnya lagi
            foreach ($i['_keys'] ?? [] as $k) x('INSERT INTO seen(k,kind,stored,origin,seen_at) VALUES(?,?,?,?,?) ON CONFLICT(k) DO UPDATE SET stored=MAX(stored,excluded.stored), seen_at=excluded.seen_at', [$k, $k[0], (int)$keep, $i['origin'] ?? '', now_utc()]);
        }
        db()->commit();
        try { $ht = sources_save_hashtags($tagmap); if ($ht) $L("Hashtag: $ht postingan diperbarui daftar hashtag-nya"); } catch (Throwable $e) { $L('Hashtag: gagal disimpan (' . substr($e->getMessage(), 0, 120) . ')'); }
        try { $pt = project_tag_new(); if ($pt) $L("Project: $pt tanda subjek baru (kata kunci)"); } catch (Throwable $e) { $L('Project: tag gagal (' . substr($e->getMessage(), 0, 120) . ')'); }
        if ($pj) { // Run project: semua yang baru tersimpan pada run ini langsung jadi isu terverifikasi (sumber lama yang masih pending tidak disentuh)
            $rows = []; foreach (array_chunk($kept, 400) as $c) $rows = array_merge($rows, q("SELECT * FROM sources WHERE status='pending' AND url IN (" . in_marks($c) . ')', $c));
            $made = approve_sources($rows, 'Otomatis (Run project)');
            $L('Terverifikasi otomatis: ' . count($rows) . ' sumber → ' . count(array_unique($made)) . ' isu (tanpa antrian approval)');
        } else
        $L("Masuk antrian approval: $ok (skor >= {$s['threshold']}" . ($forced ? ", termasuk $forced hasil web search yang dimasukkan walau skor di bawah ambang" : '') . '); dibuang karena skor rendah: ' . (count($items) - $ok));
        x("UPDATE runs SET status='done', finished_at=? WHERE id=?", [now_utc(), $rid]);
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); $L('ERROR: ' . $e->getMessage()); x("UPDATE runs SET status='error', finished_at=? WHERE id=?", [now_utc(), $rid]); }
    finally { unset($GLOBALS['CRAWL_WIN']); }
    return $rid;
}
/** Ringkasan yang sudah jadi untuk ISU YANG SAMA (judul identik / sangat mirip, mis. isu sama di beberapa provinsi) supaya dipakai ulang tanpa panggilan AI. */
function find_shared_summary(array $iss, bool $needAi): ?array {
    $nt = norm((string)$iss['title']); if ($nt === '') return null; $tk = toks((string)$iss['title']);
    $rows = q("SELECT id,title,summary,summary_by FROM issues WHERE id!=? AND summary_status='done' AND summary IS NOT NULL AND trim(summary)!='' AND demo=0 AND created_at>=? ORDER BY id DESC LIMIT 400", [$iss['id'], cutoff('-14 day')]);
    foreach ($rows as $r) {
        if ($needAi && !$r['summary_by']) continue; // AI aktif: jangan menyalin ringkasan versi sederhana
        if (norm((string)$r['title']) === $nt || jac($tk, toks((string)$r['title'])) >= 0.8) return $r;
    }
    return null;
}
/** Pilih sumber untuk bahan ringkasan, bergiliran per provinsi (skor tertinggi dulu) supaya isu lintas daerah terwakili semua. */
function pick_sources(array $all, int $max = 5): array {
    $by = []; foreach ($all as $s) $by[$s['province']][] = $s;
    $out = [];
    for ($round = 0; count($out) < $max; $round++) {
        $added = false;
        foreach ($by as $l) if (isset($l[$round]) && count($out) < $max) { $out[] = $l[$round]; $added = true; }
        if (!$added) break;
    }
    return $out;
}
/** Buat ringkasan sebuah isu. Mengembalikan: skip (sudah ada), shared (disalin dari isu yang sama), ai, simple (tanpa AI aktif), fallback (AI gagal, ringkasan sementara), error.
 *  $force=true (tombol "Buat ulang") selalu membuat ulang; tanpa force, ringkasan yang sudah ada tidak disentuh dan isu yang sama tidak dibuat ulang. */
function summarize_issue(int $id, bool $force = false): string {
    $iss = one('SELECT * FROM issues WHERE id=?', [$id]); if (!$iss) return 'missing';
    if (!$force && $iss['summary_status'] === 'done' && trim((string)$iss['summary']) !== '') return 'skip';
    $provs = summary_providers();
    if (!$force && ($sh = find_shared_summary($iss, (bool)$provs))) {
        x("UPDATE issues SET summary=?, summary_status='done', summary_by=?, summary_at=?, summary_err=NULL WHERE id=?", [$sh['summary'], $sh['summary_by'], now_utc(), $id]);
        return 'shared';
    }
    x("UPDATE issues SET summary_status='working', summary_at=?, summary_err=NULL WHERE id=?", [now_utc(), $id]);
    try {
        $texts = [];
        foreach (pick_sources(q('SELECT s.* FROM sources s JOIN issue_sources i ON i.source_id=s.id WHERE i.issue_id=? ORDER BY s.score DESC', [$id])) as $s) {
            $t = in_array($s['origin'], SOCIAL, true) ? '' : article_text($s['url']); $texts[] = [$s['media'], $s['url'], $t ?: ($s['snippet'] ?: $s['title'])];
        }
        if (!$texts) throw new RuntimeException('isu ini tidak punya sumber');
        if (!$provs) { x("UPDATE issues SET summary=?, summary_status='done', summary_by=NULL, summary_at=? WHERE id=?", [fallback_summary($texts), now_utc(), $id]); return 'simple'; }
        // provider AI untuk ringkasan terdeteksi otomatis dari tombol aktivasi + API key (Pengaturan); provider berikutnya jadi cadangan bila yang pertama error
        $by = null; $sum = ''; $err = [];
        foreach ($provs as $p) {
            try { $sum = summarize($iss['title'], $texts, $p); if (trim($sum) !== '') { $by = $p; break; } $err[] = ai_name($p) . ': respons kosong'; }
            catch (Throwable $e) { $err[] = ai_name($p) . ': ' . substr($e->getMessage(), 0, 120); }
        }
        if ($by === null) { // AI gagal: tetap simpan ringkasan sementara dari teks sumber (tidak kosong), status 'fallback' supaya bisa dicoba lagi
            $msg = implode(' | ', $err);
            x("UPDATE issues SET summary=?, summary_status='fallback', summary_by=NULL, summary_at=?, summary_err=? WHERE id=?", [fallback_summary($texts, 'Ringkasan sementara: AI gagal membuat ringkasan. Tekan "Buat ulang ringkasan" untuk mencoba lagi.'), now_utc(), $msg, $id]);
            return 'fallback';
        }
        x("UPDATE issues SET summary=?, summary_status='done', summary_by=?, summary_at=?, summary_err=NULL WHERE id=?", [$sum, $by, now_utc(), $id]);
        return 'ai';
    } catch (Throwable $e) {
        x("UPDATE issues SET summary_status='error', summary_at=?, summary_err=? WHERE id=?", [now_utc(), substr($e->getMessage(), 0, 300), $id]);
        return 'error';
    }
}
/** WHERE untuk isu yang ringkasannya belum ada: kosong, pending, error, atau 'working' yang macet > 10 menit. $fallback=true menyertakan ringkasan sementara (AI gagal). Argumen: [batas working macet]. */
function summary_missing_where(bool $fallback = false): string {
    // 'working' yang masih baru (< 10 menit) sedang dikerjakan proses lain: jangan diambil lagi walau ringkasannya masih kosong
    return "demo=0 AND ((summary_status='working' AND COALESCE(summary_at,'')<?) OR (COALESCE(summary_status,'pending')!='working' AND (summary IS NULL OR trim(summary)='' OR COALESCE(summary_status,'pending') IN ('pending','error'" . ($fallback ? ",'fallback'" : '') . '))))';
}
function summary_missing_count(bool $fallback = false): int {
    return (int)one('SELECT COUNT(*) n FROM issues WHERE ' . summary_missing_where($fallback), [cutoff('-10 minute')])['n'];
}
/** Lengkapi ringkasan semua isu yang belum punya (urut skor tertinggi). Isu yang sama dengan yang sudah punya ringkasan hanya disalin. Satu proses pada satu waktu (lock). */
function backfill_summaries(int $limit = 300, int $budget = 780, bool $fallback = false): array {
    $st = ['ai'=>0, 'shared'=>0, 'simple'=>0, 'fallback'=>0, 'error'=>0, 'busy'=>false, 'left'=>0];
    $lock = @fopen(DATA . '/summary.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { $st['busy'] = true; return $st; }
    $t0 = time(); $bad = 0;
    foreach (q('SELECT id FROM issues WHERE ' . summary_missing_where($fallback) . ' ORDER BY score DESC, id DESC LIMIT ' . max(1, $limit), [cutoff('-10 minute')]) as $r) {
        if (time() - $t0 > $budget) break;
        $res = summarize_issue((int)$r['id']);
        if (isset($st[$res])) $st[$res]++;
        $bad = in_array($res, ['fallback', 'error'], true) ? $bad + 1 : 0;
        if ($bad >= 3) break; // AI sedang bermasalah (kuota/key): berhenti, jangan menghabiskan waktu & kuota
    }
    $st['left'] = summary_missing_count($fallback);
    flock($lock, LOCK_UN); fclose($lock);
    return $st;
}
