<?php
/** PROJECT = satu folder di projects/<slug>/project.json (subjek + kata kunci). Berita/postingan yang cocok ditandai ke subjek lewat tabel source_subjects,
 *  lalu dibaca dashboard project (public/project.html). Memakai crawling, klasifikasi AI, dan database Analisaas yang sama. */
const PROJECT_PLATFORMS = ['Berita online', 'Instagram', 'Facebook', 'Threads', 'X (Twitter)', 'TikTok', 'YouTube']; // urutan = indeks `pl` di dashboard
function project_schema(): void {
    static $done = false; if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS source_subjects(source_id INTEGER, project TEXT, subject TEXT, via TEXT DEFAULT 'kw', PRIMARY KEY(source_id, project, subject));
                CREATE INDEX IF NOT EXISTS ix_ss_proj ON source_subjects(project, subject);");
    // Migrasi sekali: project kemenperin-sarmudji digabung jadi SATU subjek "A" (dulu A = Menperin, B = Sarmuji). Tag subjek B dipindah ke A (duplikat otomatis hilang
    // karena kunci unik), lalu tag kata kunci dibuat ulang dari daftar kata kunci baru pada pemeriksaan berikutnya.
    if (!one("SELECT 1 x FROM settings WHERE key='pjmerge_v1'")) {
        x("UPDATE OR IGNORE source_subjects SET subject='A' WHERE project='kemenperin-sarmudji' AND subject='B'");
        x("DELETE FROM source_subjects WHERE project='kemenperin-sarmudji' AND subject='B'");
        x("DELETE FROM source_subjects WHERE project='kemenperin-sarmudji' AND via='kw'");
        x("DELETE FROM settings WHERE key='ptag_kemenperin-sarmudji'");
        x("INSERT OR REPLACE INTO settings(key,value) VALUES('pjmerge_v1','1')");
    }
    $done = true;
}
function projects(bool $reload = false): array { // $reload=true: baca ulang project.json (dipakai setelah kata kunci/hashtag diubah dalam permintaan yang sama)
    static $c = null; if ($c !== null && !$reload) return $c;
    $c = [];
    foreach (glob(ROOT . '/projects/*/project.json') ?: [] as $f) {
        $j = json_decode((string)file_get_contents($f), true); $slug = basename(dirname($f));
        if (!is_array($j) || !preg_match('/^[a-z0-9-]+$/', $slug) || empty($j['subjects']) || !is_array($j['subjects'])) continue;
        $lst = fn($v) => array_values(array_filter(array_map(fn($x) => trim((string)$x), (array)$v), fn($x) => $x !== ''));
        $subs = [];
        foreach (array_slice($j['subjects'], 0, 4, true) as $k => $s) {
            if (!preg_match('/^[A-Za-z0-9]{1,8}$/', (string)$k) || !is_array($s)) continue;
            $subs[(string)$k] = ['label' => (string)($s['label'] ?? $k), 'keywords' => $lst($s['keywords'] ?? []), 'search' => $lst($s['search'] ?? []), 'exclude' => $lst($s['exclude'] ?? []), 'hashtags' => $lst(is_array($s['instagram'] ?? null) ? ($s['instagram']['hashtags'] ?? []) : []),
                                 'hashtags_set' => is_array($s['instagram'] ?? null) && is_array($s['instagram']['hashtags'] ?? null)]; // true = daftar hashtag ditulis eksplisit (walau kosong) → tidak diturunkan dari kata kunci
        }
        if (!$subs) continue;
        // Kelompok tampilan (opsional): memecah data satu project jadi beberapa tombol di dashboard, mis. Kemenperin / Sarmuji. Item masuk kelompok bila judul/cuplikan/klaster memuat salah satu kata kuncinya.
        $grps = [];
        foreach (array_slice((array)($j['groups'] ?? []), 0, 4) as $g) {
            if (!is_array($g) || !preg_match('/^[a-z0-9-]{1,20}$/', (string)($g['key'] ?? ''))) continue;
            $kw = $lst($g['keywords'] ?? []); if (!$kw) continue;
            $grps[] = ['key' => (string)$g['key'], 'label' => (string)($g['label'] ?? $g['key']), 'keywords' => $kw];
        }
        $c[$slug] = ['slug' => $slug, 'name' => (string)($j['name'] ?? $slug), 'title' => (string)($j['title'] ?? $j['name'] ?? $slug), 'subtitle' => (string)($j['subtitle'] ?? ''), 'subjects' => $subs, 'groups' => $grps, 'youtube' => ['channels' => array_slice($lst(is_array($j['youtube'] ?? null) ? ($j['youtube']['channels'] ?? []) : []), 0, 10)],
                  'facebook' => ['pages' => array_slice($lst(is_array($j['facebook'] ?? null) ? ($j['facebook']['pages'] ?? []) : []), 0, 20)]];
    }
    return $c;
}
/** Regex "salah satu kata/frasa, utuh" (bukan potongan kata). Kosong bila daftar kosong. */
function project_rx(array $words): string {
    return $words ? '/(?<![\p{L}\p{N}])(?:' . implode('|', array_map(fn($w) => preg_quote($w, '/'), $words)) . ')(?![\p{L}\p{N}])/iu' : '';
}
function project_match(array $sub, string $text): bool {
    $in = project_rx($sub['keywords']); $ex = project_rx($sub['exclude']);
    return $in !== '' && preg_match($in, $text) === 1 && ($ex === '' || preg_match($ex, $text) !== 1);
}
/** Tandai sumber yang belum diperiksa ke subjek project (kata kunci di judul / cuplikan / klaster). $reset=true: periksa ulang semua (tanda dari kueri pencarian dipertahankan). $only = slug: hanya project itu. */
function project_tag_new(bool $reset = false, ?string $only = null): int {
    project_schema(); $n = 0;
    $ins = db()->prepare("INSERT OR IGNORE INTO source_subjects(source_id,project,subject,via) VALUES(?,?,?,'kw')");
    foreach (projects() as $slug => $p) {
        if ($only !== null && $slug !== $only) continue;
        $key = "ptag_$slug";
        if ($reset) { x("DELETE FROM source_subjects WHERE project=? AND via='kw'", [$slug]); x('DELETE FROM settings WHERE key=?', [$key]); }
        $last = (int)(one('SELECT value FROM settings WHERE key=?', [$key])['value'] ?? 0);
        $rows = q('SELECT id,title,snippet,cluster FROM sources WHERE id>? AND demo=0 ORDER BY id LIMIT 50000', [$last]);
        if (!$rows) continue;
        db()->beginTransaction();
        try {
            foreach ($rows as $r) {
                $t = $r['title'] . ' ' . $r['snippet'] . ' ' . $r['cluster']; $last = (int)$r['id'];
                foreach ($p['subjects'] as $k => $s) if (project_match($s, $t)) { $ins->execute([$r['id'], $slug, $k]); $n += $ins->rowCount(); }
            }
            x('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', [$key, (string)$last]);
            db()->commit();
        } catch (Throwable $e) { db()->rollBack(); throw $e; }
    }
    return $n;
}
/** Tautkan sumber (berdasarkan URL) ke subjek yang diminta kueri pencarian project. */
function project_link(string $url, array $subjects): void {
    project_schema(); $id = one('SELECT id FROM sources WHERE url=?', [$url])['id'] ?? null; if (!$id) return;
    foreach ($subjects as [$slug, $k]) x("INSERT OR IGNORE INTO source_subjects(source_id,project,subject,via) VALUES(?,?,?,'search')", [$id, $slug, $k]);
}
function project_platform(string $origin): int { return ['Instagram' => 1, 'Facebook' => 2, 'Threads' => 3, 'X' => 4, 'TikTok' => 5, 'YouTube' => 6][$origin] ?? 0; }

/** Collector kata kunci project: Google News RSS (tanpa key) + GNews + NewsAPI.org (bila key ada). Hasil selalu lolos ambang skor dan langsung ditautkan ke subjeknya. */
function col_project(array $s, callable $L, ?string $only = null): array {
    $gn = news_provider() !== ''; $na = env('NEWSAPI_KEY') !== ''; $reqs = []; $meta = [];
    $days = max(1, (int)ceil($s['max_age_hours'] / 24)); $w = crawl_win();
    // Google News RSS: periode lewat operator after:/before: (before = eksklusif, jadi hari terakhir + 1); tanpa periode: when:Nd
    $gnWhen = $w ? 'after:' . gmdate('Y-m-d', strtotime($w['from_d'] . ' -1 day')) . ' before:' . gmdate('Y-m-d', strtotime($w['to_d'] . ' +2 day')) : "when:{$days}d";
    foreach (projects() as $slug => $p) foreach ($p['subjects'] as $k => $sub) foreach ($sub['search'] as $qq) {
        if ($only !== null && $slug !== $only) continue; // tombol Run di dashboard project: hanya project itu
        $reqs[] = ['url' => 'https://news.google.com/rss/search?' . http_build_query(['q' => "$qq $gnWhen", 'hl' => 'id', 'gl' => 'ID', 'ceid' => 'ID:id']), 'timeout' => 15]; $meta[] = ['rss', $slug, $k, $qq];
        if ($gn) { $reqs[] = ['url' => 'https://gnews.io/api/v4/search?' . http_build_query(['q' => $qq, 'lang' => 'id', 'country' => 'id', 'max' => 10, 'sortby' => 'publishedAt', 'apikey' => env('GNEWS_API_KEY')] + gnews_range())]; $meta[] = ['gnews', $slug, $k, $qq]; }
        if ($na) { $reqs[] = ['url' => 'https://newsapi.org/v2/everything?' . http_build_query(['q' => $qq, 'domains' => NEWSAPI_DOMAINS, 'from' => gmdate('Y-m-d\TH:i:s', $w ? $w['from'] : time() - $s['max_age_hours'] * 3600)] + ($w ? ['to' => gmdate('Y-m-d\TH:i:s', $w['to'])] : []) + ['sortBy' => 'publishedAt', 'pageSize' => 20]), 'headers' => ['X-Api-Key: ' . env('NEWSAPI_KEY')]]; $meta[] = ['newsapi', $slug, $k, $qq]; }
    }
    if (!$reqs) { $L('Project: tidak ada kueri pencarian di projects/*/project.json'); return []; }
    $res = http_multi($reqs); $by = []; $bad = 0; $raw = 0;
    foreach ($meta as $i => [$src, $slug, $k, $qq]) {
        if (!ok_status($res[$i])) { $bad++; continue; }
        $cand = [];
        if ($src === 'rss') {
            foreach (array_slice(parse_feed($res[$i][1], ['name' => 'Google News', 'province' => null]), 0, $w ? 40 : 15) as $it) {
                $t = $it['title']; $m = 'Google News';
                if (preg_match('/^(.*\S)\s+-\s+([^-]{2,40})$/u', $t, $mm)) { $t = $mm[1]; $m = trim($mm[2]); }
                $cand[] = ['url' => $it['url'], 'title' => $t, 'snippet' => '', 'media' => $m, 'published_at' => $it['published_at'], 'origin' => 'Google News'];
            }
        } else {
            foreach ((json_decode($res[$i][1], true)['articles'] ?? []) as $a) {
                if (($a['title'] ?? '') === '[Removed]') continue;
                $cand[] = ['url' => $a['url'] ?? '', 'title' => $a['title'] ?? '', 'snippet' => mb_substr((string)($a['description'] ?? ''), 0, 400), 'media' => $a['source']['name'] ?? 'News API',
                           'published_at' => iso_ts(isset($a['publishedAt']) ? strtotime($a['publishedAt']) : null), 'origin' => $src === 'gnews' ? 'News API' : 'NewsAPI.org'];
            }
        }
        $words = array_filter(preg_split('/\s+/u', mb_strtolower($qq)));
        foreach ($cand as $it) {
            $raw++; $txt = mb_strtolower($it['title'] . ' ' . $it['snippet']);
            $okq = project_match(projects()[$slug]['subjects'][$k], $txt) || !array_filter($words, fn($w) => !str_contains($txt, $w)); // kata kunci subjek ATAU semua kata kueri ada di teks
            if (!$okq) continue;
            $uk = url_key(norm_url((string)$it['url'])); if ($uk === '') continue;
            if (!isset($by[$uk])) $by[$uk] = $it + ['province_hint' => null, 'force_keep' => true, 'subjects' => []];
            $by[$uk]['subjects'][$slug . '|' . $k] = [$slug, $k];
        }
    }
    foreach ($by as &$it) $it['subjects'] = array_values($it['subjects']); unset($it);
    $L('Project: ' . count($reqs) . ' permintaan (' . ($bad ? "$bad gagal, " : '') . "$raw hasil mentah) → " . count($by) . ' artikel relevan');
    if ($bad === count($reqs)) throw new RuntimeException('Project: semua permintaan gagal');
    return array_values($by);
}

/** TOMBOL "RUN" DI DASHBOARD PROJECT: crawling khusus satu project memakai kata kunci + hashtag TERBARU di project.json (dibaca ulang tiap run).
 *  Media online = kueri `search` (Google News RSS + GNews + NewsAPI.org). Media sosial = hashtag Instagram (Graph API) + AI web search (X, Facebook, Threads, TikTok, Instagram).
 *  Bentuk antrian sama dengan crawl_queue. Run eksplisit tidak mengikuti toggle sumber di Pengaturan (selama key tersedia) dan tidak memakai / memulai jeda kuota. */
function project_run_queue(string $slug, array $s, ?array $win, callable $L): array {
    return [
        ['pj_kw', 'Project: kata kunci (media online)', true, true, '', 0, fn() => col_project($s, $L, $slug), 'online', false],
        ['pj_ig', 'Project: hashtag Instagram (Graph API)', true, ig_ready(), 'INSTAGRAM_ACCESS_TOKEN kosong', 0, fn() => col_instagram($s, $L, $slug), 'social', true], // Meta: recent_media hanya 24 jam terakhir
        ['pj_th', 'Project: Threads (Threads API)', true, function_exists('th_ready') && th_ready(), 'API Threads nonaktif (isi THREADS_USE_API=1 + token); Run memakai browser', 0, fn() => col_threads($s, $L, $slug), 'social', false],
        ['pj_ai', 'Project: media sosial via AI web search (hashtag + kata kunci)', true, ai_has_key(), 'OPENAI_API_KEY/GEMINI_API_KEY kosong', 0, fn() => col_project_social($slug, $win, $L), 'social', false],
        ['pj_yt', 'Project: YouTube (Data API v3)', true, function_exists('yt_ready') && yt_ready(), 'YOUTUBE_API_KEY kosong', 0, fn() => col_youtube($s, $L, $slug), 'social', false],
        ['pj_fb', 'Project: Facebook Halaman (Graph API)', true, function_exists('fb_ready') && fb_ready(), 'API Facebook nonaktif (isi FACEBOOK_USE_API=1 + token); Run memakai browser', 0, fn() => col_facebook($s, $L, $slug), 'social', false],
        ['pj_scrape', 'Project: Threads, Facebook, TikTok & X via browser (tanpa API, tidak resmi)', true, function_exists('social_crawl_ready') && social_crawl_ready(), 'sesi login Threads/Facebook/TikTok/X belum dipasang atau Python tidak bisa dijalankan (php cron.php social check)', 0, fn() => col_project_scrape($slug, $win, $L), 'social', false],
    ];
}
/** Hashtag + kata kunci sebuah subjek untuk pencarian media sosial (maks. 8 masing-masing supaya prompt tidak membengkak). */
function project_social_terms(array $sub): array {
    $kw = [];
    foreach (array_merge($sub['keywords'], $sub['search']) as $w) { $w = trim($w); if ($w !== '' && $w[0] !== '#') $kw[mb_strtolower($w)] = $w; }
    return ['tags' => array_slice(ig_subject_tags($sub), 0, 8), 'keywords' => array_slice(array_values($kw), 0, 8)];
}
/** AI web search postingan publik per subjek project. Hasil langsung ditautkan ke subjeknya (via 'search'); postingan yang terkena frasa `exclude` dibuang. */
function col_project_social(string $slug, ?array $win, callable $L): array {
    $p = projects()[$slug] ?? null; if (!$p) return [];
    $by = []; $fail = 0; $n = 0;
    foreach ($p['subjects'] as $k => $sub) {
        $terms = project_social_terms($sub); if (!$terms['tags'] && !$terms['keywords']) continue;
        $n++; $L("  AI web search [{$sub['label']}]: " . terms_label($terms));
        try { $r = col_social_query($terms, $win, $L); }
        catch (Throwable $e) { $fail++; $L('  gagal: ' . mb_substr($e->getMessage(), 0, 140)); continue; }
        $ex = project_rx($sub['exclude']);
        foreach ($r as $it) {
            if ($ex !== '' && preg_match($ex, ($it['title'] ?? '') . ' ' . ($it['snippet'] ?? '')) === 1) continue;
            $uk = url_key(norm_url((string)($it['url'] ?? ''))); if ($uk === '') continue;
            if (!isset($by[$uk])) $by[$uk] = $it + ['force_keep' => true, 'subjects' => []];
            $by[$uk]['subjects'][$slug . '|' . $k] = [$slug, $k];
        }
    }
    if ($n && $fail === $n) throw new RuntimeException('AI web search gagal untuk semua subjek project');
    foreach ($by as &$it) $it['subjects'] = array_values($it['subjects']); unset($it);
    return array_values($by);
}

/** Hashtag unik (huruf kecil, tanpa #) pada teks, untuk hashtag cloud dashboard.
 *  Yang BUKAN hashtag postingan dibuang: kode HTML (&#39;), bagian alamat web (…/halaman#bagian), angka saja, dan potongan di ujung teks yang terpotong ("#vir…"). */
function project_hashtags(string $text): array {
    for ($i = 0; $i < 2 && str_contains($text, '&'); $i++) $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'); // 2x: sumber yang ter-encode ganda (&amp;#39;)
    $text = str_replace('＃', '#', $text);
    $text = (string)preg_replace('~\bhttps?://\S+~iu', ' ', $text);
    $text = (string)preg_replace('/(#[\p{L}\p{M}\p{N}_]+)(?=#)/u', '$1 ', $text); // "#viral#fyp" = dua hashtag
    // tag yang langsung disambung "…"/"..." di akhir teks (atau sebelum tombol "selengkapnya") = kata yang terpotong
    $text = (string)preg_replace('/#[\p{L}\p{M}\p{N}_]+(?=(?:…|\.{2,})\s*(?:$|\(|(?:more|see more|lainnya|selengkapnya|lihat selengkapnya)\b))/iu', ' ', $text);
    preg_match_all('/(?<![\p{L}\p{M}\p{N}_&])#([\p{L}\p{M}\p{N}_]{2,100})(?![\p{L}\p{M}\p{N}_])/u', $text, $m);
    $o = []; foreach ($m[1] ?? [] as $t) if (preg_match('/\p{L}/u', $t)) $o[mb_strtolower($t)] = true;
    return array_map('strval', array_keys($o));
}
/** Hashtag sebuah baris sources yang BELUM punya daftar hashtag tersimpan (data lama): dibaca dari judul + cuplikan, yang keduanya bisa terpotong. */
function project_row_hashtags(array $r): array {
    $title = (string)preg_replace('/^Postingan (?:Instagram #[\p{L}\p{M}\p{N}_]+|(?:Threads|Facebook|TikTok|X)(?: @\S+)?)(?::\s*|$)/u', '', (string)($r['title'] ?? '')); // awalan buatan aplikasi, bukan isi postingan
    $body = (string)preg_replace('/ \((?:suka \d+(?:, (?:balasan|komentar) \d+)?|(?:balasan|komentar) \d+)\)$/u', '', (string)($r['snippet'] ?? ''));
    if (mb_strlen($body) >= (($r['origin'] ?? '') === 'Instagram' ? 380 : 400)) $body .= '…'; // cuplikan dipotong tepat di batas ini: tag di ujungnya tidak utuh
    return array_values(array_unique(array_merge(project_hashtags($title), project_hashtags($body))));
}
/** Hashtag dari teks LENGKAP sebuah postingan (sebelum judul/cuplikan dipotong) + daftar tambahan dari crawler. Hasil: teks dipisah spasi untuk kolom sources.hashtags. */
function post_hashtags_str(string $full, array $extra = []): string {
    $o = project_hashtags($full);
    foreach ($extra as $t) if (is_string($t)) $o = array_merge($o, project_hashtags('#' . ltrim($t, '#')));
    return implode(' ', array_unique($o));
}
/** Simpan hashtag hasil crawling ke postingan di database, baik yang baru maupun yang sudah lama ada (crawl ulang melengkapi data lama). $found: url => "tag tag". */
function sources_save_hashtags(array $found): int {
    $n = 0;
    foreach ($found as $url => $str) {
        $r = one('SELECT id,title,snippet,origin,hashtags FROM sources WHERE url=?', [(string)$url]); if (!$r) continue;
        $old = $r['hashtags'] !== null ? preg_split('/ /', (string)$r['hashtags'], -1, PREG_SPLIT_NO_EMPTY) : project_row_hashtags($r);
        $new = implode(' ', array_unique(array_merge($old, preg_split('/ /', (string)$str, -1, PREG_SPLIT_NO_EMPTY))));
        if ($new !== $r['hashtags']) { x('UPDATE sources SET hashtags=? WHERE id=?', [$new, $r['id']]); $n++; }
    }
    return $n;
}

/** Pengajuan project baru: user mengajukan (status pending), admin menyetujui → projects/<slug>/project.json dibuat dan project ikut crawling. Pengajuan admin langsung disetujui oleh pemanggil. */
function project_request_add(string $name, $kw, string $by): int {
    $name = trim($name);
    $kw = array_values(array_unique(array_filter(array_map('trim', is_array($kw) ? $kw : explode(',', (string)$kw)), fn($k) => $k !== '')));
    if (mb_strlen($name) < 3 || mb_strlen($name) > 60) throw new InvalidArgumentException('Nama project 3–60 karakter');
    if (!$kw || count($kw) > 10 || array_filter($kw, fn($k) => mb_strlen($k) < 2 || mb_strlen($k) > 40)) throw new InvalidArgumentException('Isi 1–10 kata kunci, masing-masing 2–40 karakter');
    $slug = rtrim(substr(trim(preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($name)), '-'), 0, 40), '-');
    if ($slug === '' || $slug === 'requests') throw new InvalidArgumentException('Nama project harus memuat huruf atau angka dan tidak boleh "requests"');
    if (isset(projects()[$slug]) || one("SELECT 1 x FROM project_requests WHERE slug=? AND status='pending'", [$slug])) throw new InvalidArgumentException('Nama project sudah dipakai atau sedang diajukan');
    return x('INSERT INTO project_requests(slug,name,keywords,requested_by,created_at) VALUES(?,?,?,?,?)', [$slug, $name, json_encode($kw, JSON_UNESCAPED_UNICODE), $by, now_utc()]);
}
function project_request_decide(int $id, bool $approve, string $by): void {
    $r = one("SELECT * FROM project_requests WHERE id=? AND status='pending'", [$id]);
    if (!$r) throw new RuntimeException('Pengajuan tidak ditemukan atau sudah diputuskan');
    if ($approve) {
        $dir = ROOT . '/projects/' . $r['slug']; $kw = json_decode($r['keywords'], true);
        if (isset(projects()[$r['slug']])) throw new RuntimeException('Project dengan nama ini sudah ada');
        $cfg = ['slug' => $r['slug'], 'name' => $r['name'], 'title' => $r['name'], 'subtitle' => 'Pemantauan sentimen secara real-time',
                'subjects' => ['A' => ['label' => $r['name'], 'keywords' => $kw, 'search' => $kw, 'exclude' => []]]];
        if ((!is_dir($dir) && !@mkdir($dir, 0775, true)) || @file_put_contents($dir . '/project.json', json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false)
            throw new RuntimeException('Gagal menulis folder projects/' . $r['slug'] . ' (periksa izin tulis folder projects/)');
    }
    x('UPDATE project_requests SET status=?, decided_by=?, decided_at=? WHERE id=?', [$approve ? 'approved' : 'rejected', $by, now_utc(), $id]);
}

/* ---------- HAPUS PROJECT (khusus administrator utama) ----------
   mode 'keep'  = PERTAHANKAN DATA: folder projects/<slug> dipindah ke projects/_arsip/<slug>-<waktu> (project hilang dari dashboard & jadwal), seluruh berita/postingan/komentar di database tetap ada.
                  Memulihkan = pindahkan foldernya kembali ke projects/<slug>. Catatan: membuat project baru dengan slug yang sama akan memunculkan lagi data lama itu.
   mode 'delete'= HAPUS DATA: konfigurasi + semua data project dihapus permanen. Berita/postingan yang HANYA milik project ini ikut dihapus (beserta komentar, antrian komentar, tautan isu);
                  yang juga dipakai project lain dipertahankan (hanya tautan ke project ini dilepas). */
function project_remove(string $slug, string $mode, string $by): array {
    if (!preg_match('/^[a-z0-9-]+$/', $slug) || !isset(projects()[$slug])) throw new InvalidArgumentException('Project tidak ditemukan');
    if (!in_array($mode, ['keep', 'delete'], true)) throw new InvalidArgumentException('Pilih "hapus data" atau "pertahankan data"');
    $base = realpath(ROOT . '/projects'); $dir = realpath(ROOT . '/projects/' . $slug);
    if (!$base || !$dir || dirname($dir) !== $base) throw new RuntimeException('Folder project tidak valid');
    $stamp = gmdate('Ymd-His'); $res = ['slug' => $slug, 'mode' => $mode, 'sources' => 0, 'kept_shared' => 0, 'comments' => 0, 'archive' => null];
    if ($mode === 'keep') {
        $arc = $base . '/_arsip'; if (!is_dir($arc) && !@mkdir($arc, 0775, true)) throw new RuntimeException('Gagal membuat folder projects/_arsip (periksa izin tulis folder projects/)');
        $to = "$arc/$slug-$stamp"; if (!@rename($dir, $to)) throw new RuntimeException('Gagal memindahkan folder project (periksa izin tulis folder projects/)');
        $res['archive'] = 'projects/_arsip/' . "$slug-$stamp"; projects(true); sched_forget_project($slug);
        return $res;
    }
    $tmp = "$base/_hapus-$slug-$stamp"; if (!@rename($dir, $tmp)) throw new RuntimeException('Gagal menghapus folder project (periksa izin tulis folder projects/)');
    try {
        project_schema(); project_excluded_schema(); comments_schema(); topic_schema(); project_terms_schema(); $pdo = db(); $pdo->beginTransaction();
        $ids = array_map('intval', array_column(q('SELECT DISTINCT source_id FROM source_subjects WHERE project=?', [$slug]), 'source_id'));
        $shared = []; foreach (array_chunk($ids, 400) as $ch) foreach (q('SELECT source_id FROM source_subjects WHERE source_id IN (' . in_marks($ch) . ') AND project!=?', [...$ch, $slug]) as $o) $shared[(int)$o['source_id']] = 1;
        $own = array_values(array_filter($ids, fn($i) => empty($shared[$i]))); $res['kept_shared'] = count($ids) - count($own);
        foreach (array_chunk($own, 400) as $ch) { $m = in_marks($ch);
            $urls = array_column(q("SELECT url FROM sources WHERE id IN ($m)", $ch), 'url');
            $res['comments'] += (int)(one("SELECT COUNT(*) n FROM source_comments WHERE source_id IN ($m)", $ch)['n'] ?? 0);
            $aff = array_column(q("SELECT DISTINCT issue_id FROM issue_sources WHERE source_id IN ($m)", $ch), 'issue_id');
            foreach (['source_comments', 'comment_jobs', 'issue_sources', 'source_subjects', 'project_excluded'] as $t) x("DELETE FROM $t WHERE source_id IN ($m)", $ch);
            x("DELETE FROM sources WHERE id IN ($m)", $ch); $res['sources'] += count($ch);
            foreach ($urls as $u) { $k = url_key(norm_url((string)$u)); if ($k !== '') x('DELETE FROM seen WHERE k=?', [$k]); }
            foreach (array_unique($aff) as $iid) { if ((int)(one('SELECT COUNT(*) n FROM issue_sources WHERE issue_id=?', [$iid])['n'] ?? 0) === 0) x('DELETE FROM issues WHERE id=?', [$iid]); elseif (function_exists('refresh_issue')) refresh_issue((int)$iid, $pdo); }
        }
        foreach (['source_subjects', 'project_excluded', 'comment_jobs', 'project_topic_summaries', 'project_changes', 'sched_log'] as $t) { try { x("DELETE FROM $t WHERE project=?", [$slug]); } catch (Throwable $e) {} }
        $pdo->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        @rename($tmp, $dir); // gagal: kembalikan folder, tidak ada yang berubah
        throw new RuntimeException('Gagal menghapus data project: ' . $e->getMessage());
    }
    $rm = function (string $d) use (&$rm) { foreach (scandir($d) ?: [] as $f) { if ($f === '.' || $f === '..') continue; $p = "$d/$f"; is_dir($p) && !is_link($p) ? $rm($p) : @unlink($p); } @rmdir($d); };
    if (str_starts_with(realpath($tmp) ?: '', $base . '/_hapus-')) $rm($tmp);
    projects(true); sched_forget_project($slug);
    return $res;
}
/** Lepaskan project dari pengaturan jadwal (project_schedule / comment_schedule). */
function sched_forget_project(string $slug): void {
    foreach (['project_schedule', 'comment_schedule'] as $kind) {
        $r = one('SELECT value FROM settings WHERE key=?', [$kind]); if (!$r) continue; $v = json_decode((string)$r['value'], true);
        if (!is_array($v) || empty($v['projects']) || !is_array($v['projects'])) continue;
        $v['projects'] = array_values(array_filter($v['projects'], fn($p) => $p !== $slug)); x('UPDATE settings SET value=? WHERE key=?', [json_encode($v), $kind]);
    }
}

/* ---------- KELOLA KATA KUNCI & HASHTAG PROJECT (khusus administrator) ----------
   Tambah / hapus kata kunci dan hashtag sebuah subjek langsung dari dashboard; tersimpan ke projects/<slug>/project.json.
   - Kata kunci : masuk ke `keywords` (penanda berita/postingan) + `search` (kueri crawling media online).
   - Hashtag    : masuk ke `instagram.hashtags` (crawling Instagram + AI web search media sosial) + `keywords` sebagai "#tag" (penanda).
   Setiap perubahan dicatat di tabel project_changes (siapa, kapan, apa) dan data lama project itu langsung ditandai ulang. */
const PROJECT_TERM_MAX = 20; // maks. kata kunci dan maks. hashtag per subjek
function project_terms_schema(): void {
    static $done = false; if ($done) return;
    db()->exec("CREATE TABLE IF NOT EXISTS project_changes(id INTEGER PRIMARY KEY, project TEXT NOT NULL, subject TEXT NOT NULL, action TEXT NOT NULL, type TEXT NOT NULL, value TEXT NOT NULL, by TEXT, at TEXT);
                CREATE INDEX IF NOT EXISTS ix_pc_proj ON project_changes(project, id);");
    $done = true;
}
/** Kata kunci (tanpa yang berawalan #) dan hashtag efektif (tanpa #, huruf kecil) sebuah subjek, seperti yang dipakai crawling. */
function project_subject_terms(array $sub): array {
    $kw = []; $tags = [];
    foreach (array_merge($sub['keywords'], $sub['search']) as $w) {
        if ($w[0] === '#') { $t = ig_tag($w); if ($t !== '') $tags[$t] = $t; }
        elseif (!isset($kw[mb_strtolower($w)])) $kw[mb_strtolower($w)] = $w;
    }
    foreach (ig_subject_tags($sub) as $t) $tags[$t] = $t;
    return ['keywords' => array_values($kw), 'hashtags' => array_values($tags)];
}
function project_terms(string $slug): array {
    $p = projects()[$slug] ?? null; if (!$p) throw new RuntimeException('Project tidak ditemukan');
    $subs = []; foreach ($p['subjects'] as $k => $s) $subs[$k] = ['label' => $s['label']] + project_subject_terms($s);
    return ['slug' => $slug, 'name' => $p['name'], 'max' => PROJECT_TERM_MAX, 'subjects' => $subs, 'log' => project_term_log($slug), 'excluded' => project_excluded($slug)];
}
function project_term_log(string $slug, int $limit = 30): array {
    project_terms_schema();
    return q('SELECT id,subject,action,type,value,by,at FROM project_changes WHERE project=? ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)), [$slug]);
}
/** Tambah ($action='add') / hapus ('remove') satu kata kunci ($type='keyword') atau hashtag ('hashtag') pada subjek project. Mengembalikan project_terms() terbaru + jumlah tanda yang dibuat ulang.
 *  InvalidArgumentException = masukan ditolak (pesan untuk pengguna); RuntimeException = gagal menulis file. */
function project_term_change(string $slug, string $subject, string $action, string $type, string $value, string $by): array {
    $p = projects(true)[$slug] ?? null; if (!$p) throw new InvalidArgumentException('Project tidak ditemukan');
    if (!isset($p['subjects'][$subject])) throw new InvalidArgumentException('Subjek project tidak ditemukan');
    if (!in_array($action, ['add', 'remove'], true)) throw new InvalidArgumentException('Aksi harus add atau remove');
    if (!in_array($type, ['keyword', 'hashtag'], true)) throw new InvalidArgumentException('Jenis harus keyword atau hashtag');
    $value = trim((string)preg_replace('/\s+/u', ' ', $value));
    if ($type === 'keyword' && str_starts_with($value, '#')) $type = 'hashtag'; // "#contoh" di kolom kata kunci = hashtag
    $file = ROOT . "/projects/$slug/project.json";
    $j = json_decode((string)@file_get_contents($file), true);
    if (!is_array($j) || !is_array($j['subjects'][$subject] ?? null)) throw new RuntimeException("projects/$slug/project.json tidak terbaca");
    $s = $j['subjects'][$subject]; $cur = project_subject_terms($p['subjects'][$subject]);
    $lst = fn($v) => array_values(array_filter(array_map(fn($x) => trim((string)$x), (array)$v), fn($x) => $x !== ''));
    $kws = $lst($s['keywords'] ?? []); $srch = $lst($s['search'] ?? []);
    $lc = fn(string $w) => mb_strtolower($w); $tags = $cur['hashtags'];
    if ($type === 'keyword') {
        if (mb_strlen($value) < 2 || mb_strlen($value) > 40) throw new InvalidArgumentException('Kata kunci 2–40 karakter');
        $has = in_array($lc($value), array_map($lc, $cur['keywords']), true);
        if ($action === 'add') {
            if ($has) throw new InvalidArgumentException("Kata kunci \"$value\" sudah ada");
            if (count($cur['keywords']) >= PROJECT_TERM_MAX) throw new InvalidArgumentException('Maksimal ' . PROJECT_TERM_MAX . ' kata kunci per subjek. Hapus yang tidak dipakai dulu.');
            if (!in_array($lc($value), array_map($lc, $kws), true)) $kws[] = $value;
            if (!in_array($lc($value), array_map($lc, $srch), true)) $srch[] = $value;
        } else {
            if (!$has) throw new InvalidArgumentException("Kata kunci \"$value\" tidak ditemukan");
            $keep = fn($w) => $lc($w) !== $lc($value);
            $kws = array_values(array_filter($kws, $keep)); $srch = array_values(array_filter($srch, $keep));
        }
    } else {
        $tag = ig_tag($value); $value = '#' . $tag;
        if (mb_strlen($tag) < 2 || mb_strlen($tag) > 40) throw new InvalidArgumentException('Hashtag 2–40 karakter (huruf, angka, garis bawah; tanpa spasi)');
        $has = in_array($tag, $tags, true);
        $isTag = fn($w) => $w !== '' && $w[0] === '#' && ig_tag($w) === $tag;
        if ($action === 'add') {
            if ($has) throw new InvalidArgumentException("Hashtag $value sudah ada");
            if (count($tags) >= PROJECT_TERM_MAX) throw new InvalidArgumentException('Maksimal ' . PROJECT_TERM_MAX . ' hashtag per subjek. Hapus yang tidak dipakai dulu.');
            $tags[] = $tag;
            if (!array_filter($kws, $isTag)) $kws[] = $value;
        } else {
            if (!$has) throw new InvalidArgumentException("Hashtag $value tidak ditemukan");
            $tags = array_values(array_filter($tags, fn($t) => $t !== $tag));
            $kws = array_values(array_filter($kws, fn($w) => !$isTag($w))); $srch = array_values(array_filter($srch, fn($w) => !$isTag($w)));
        }
    }
    // Daftar hashtag selalu ditulis eksplisit (walau kosong) begitu subjek diubah dari dashboard: kata kunci baru tidak otomatis menjadi hashtag Instagram
    // (jatah Meta 30 hashtag unik / 7 hari), dan hashtag yang dihapus tidak muncul lagi lewat turunan dari kata kunci.
    $s['instagram'] = (is_array($s['instagram'] ?? null) ? $s['instagram'] : []); $s['instagram']['hashtags'] = $tags;
    if (!$kws) throw new InvalidArgumentException('Subjek harus punya minimal satu kata kunci atau hashtag penanda. Tambahkan yang baru dulu sebelum menghapus yang ini.');
    $s['keywords'] = $kws; $s['search'] = $srch; $j['subjects'][$subject] = $s;
    $json = json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $tmp = $file . '.tmp' . getmypid(); // tulis ke file sementara lalu ganti nama: pembaca lain tidak pernah melihat file setengah jadi
    if ($json === false || ((@file_put_contents($tmp, $json, LOCK_EX) === false || !@rename($tmp, $file)) && (@unlink($tmp) || true) && @file_put_contents($file, $json, LOCK_EX) === false))
        throw new RuntimeException("Gagal menulis projects/$slug/project.json (periksa izin tulis folder projects/)");
    if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);
    project_terms_schema();
    x('INSERT INTO project_changes(project,subject,action,type,value,by,at) VALUES(?,?,?,?,?,?,?)', [$slug, $subject, $action, $type, $value, $by, now_utc()]);
    projects(true); // muat ulang konfigurasi, lalu tandai ulang data lama project ini dengan daftar kata kunci baru
    $tagged = project_tag_new(true, $slug);
    return project_terms($slug) + ['tagged' => $tagged, 'change' => ['action' => $action, 'type' => $type, 'value' => $value, 'subject' => $subject]];
}

/* ---------- HAPUS LINK TIDAK RELEVAN DARI PROJECT (khusus administrator) ----------
   Berita/postingan yang ikut ter-crawl karena hashtag / kata kunci yang sama tetapi tidak relevan bisa dikeluarkan dari dashboard project.
   Dicatat di tabel project_excluded (per project), jadi TIDAK muncul lagi walau ter-crawl ulang, ditandai ulang, atau kata kunci diubah.
   Sumbernya sendiri tidak dihapus dari Analisaas (Isu Terverifikasi / laporan tidak berubah) dan bisa dipulihkan kapan saja. */
function project_excluded_schema(): void {
    static $done = false; if ($done) return;
    db()->exec('CREATE TABLE IF NOT EXISTS project_excluded(project TEXT NOT NULL, source_id INTEGER NOT NULL, by TEXT, at TEXT, PRIMARY KEY(project, source_id))');
    $done = true;
}
/** Link yang dikeluarkan dari project (terbaru dulu), lengkap dengan judul & tautan untuk daftar "Link dihapus". */
function project_excluded(string $slug, int $limit = 50): array {
    project_excluded_schema();
    return q('SELECT e.source_id id, s.title, s.url, s.media, s.origin, e.by, e.at FROM project_excluded e JOIN sources s ON s.id=e.source_id WHERE e.project=? ORDER BY e.at DESC, e.source_id DESC LIMIT ' . max(1, min(500, $limit)), [$slug]);
}
/** Keluarkan ($restore=false) / pulihkan ($restore=true) satu link pada project. Tercatat di log perubahan project (type 'link'). */
function project_link_exclude(string $slug, int $sourceId, string $by, bool $restore = false): array {
    if (!isset(projects()[$slug])) throw new InvalidArgumentException('Project tidak ditemukan');
    project_schema(); project_excluded_schema(); project_terms_schema();
    $src = one('SELECT s.id, s.title FROM sources s WHERE s.id=? AND EXISTS (SELECT 1 FROM source_subjects ss WHERE ss.source_id=s.id AND ss.project=?)', [$sourceId, $slug]);
    $was = (bool)one('SELECT 1 x FROM project_excluded WHERE project=? AND source_id=?', [$slug, $sourceId]);
    if ($restore) {
        if (!$was) throw new InvalidArgumentException('Link ini tidak ada di daftar yang dihapus');
        x('DELETE FROM project_excluded WHERE project=? AND source_id=?', [$slug, $sourceId]);
        $src = $src ?: one('SELECT id, title FROM sources WHERE id=?', [$sourceId]);
    } else {
        if (!$src) throw new InvalidArgumentException('Link tidak ditemukan di project ini');
        if ($was) throw new InvalidArgumentException('Link ini sudah dihapus dari project');
        x('INSERT INTO project_excluded(project,source_id,by,at) VALUES(?,?,?,?)', [$slug, $sourceId, $by, now_utc()]);
    }
    $title = mb_substr(trim((string)($src['title'] ?? '')), 0, 120) ?: "sumber #$sourceId";
    x('INSERT INTO project_changes(project,subject,action,type,value,by,at) VALUES(?,?,?,?,?,?,?)', [$slug, '', $restore ? 'restore' : 'remove', 'link', $title, $by, now_utc()]);
    return ['ok' => true, 'id' => $sourceId, 'restored' => $restore, 'title' => $title];
}

/** Keluarkan banyak link sekaligus dari project (tombol 🗑 di header kolom Sentimen). Setiap link tercatat di log perubahan seperti hapus satu per satu. Maks. 200 per permintaan.
 *  Mengembalikan ['ok' => true, 'removed' => [id...], 'skipped' => jumlah yang tidak ditemukan / sudah dihapus]. */
function project_links_exclude(string $slug, array $ids, string $by): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
    if (!$ids) throw new InvalidArgumentException('Pilih minimal satu berita/postingan');
    if (count($ids) > 200) throw new InvalidArgumentException('Maksimal 200 link per sekali hapus');
    $removed = []; $skipped = 0;
    foreach ($ids as $id) { try { project_link_exclude($slug, $id, $by); $removed[] = $id; } catch (InvalidArgumentException $e) { $skipped++; } }
    return ['ok' => true, 'removed' => $removed, 'skipped' => $skipped];
}

/** Interaksi postingan, dibaca dari akhir cuplikan. Instagram: "(suka N, komentar M)" ditulis ig_item(). Threads: "(suka N, balasan M)", Facebook/TikTok: "(suka N, komentar M)" — ditulis crawler
 *  Threads/Facebook (pencarian) dan TikTok (statistik halaman video saat crawl komentar); suka atau komentar boleh tidak ada ("(suka N)", "(komentar M)"). Kosong untuk sumber lain / postingan tanpa angka. lk = suka, cm = komentar/balasan. */
function project_engagement(string $origin, string $snippet): array {
    if ($origin === 'Instagram') return preg_match('/\(suka (\d+), komentar (\d+)\)\s*$/u', $snippet, $m) ? ['lk' => (int)$m[1], 'cm' => (int)$m[2]] : [];
    $w = in_array($origin, ['Threads', 'X'], true) ? 'balasan' : (in_array($origin, ['Facebook', 'TikTok', 'YouTube'], true) ? 'komentar' : '');
    if ($w === '' || !preg_match('/\((?:suka (\d+)(?:, ' . $w . ' (\d+))?|' . $w . ' (\d+))\)\s*$/u', $snippet, $m)) return [];
    $o = [];
    if (($m[1] ?? '') !== '') $o['lk'] = (int)$m[1];
    $c = ($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '');
    if ($c !== '') $o['cm'] = (int)$c;
    return $o;
}
/** Data untuk dashboard project: item per subjek dalam $hours jam terakhir (sumber yang ditolak & contoh tidak ikut). s: 0 negatif, 1 netral, 2 positif. */
function project_data(string $slug, int $hours = 720): array {
    $p = projects()[$slug] ?? null; if (!$p) throw new RuntimeException('Project tidak ditemukan');
    project_schema(); project_excluded_schema(); project_tag_new();
    $ts = "COALESCE(s.published_at,s.fetched_at)"; $data = []; foreach ($p['subjects'] as $k => $_) $data[$k] = [];
    $sm = ['negatif' => 0, 'netral' => 1, 'positif' => 2];
    $grx = []; foreach ($p['groups'] as $g) $grx[$g['key']] = project_rx($g['keywords']);
    foreach (q("SELECT s.id,s.title,s.snippet,s.cluster,s.url,s.media,s.origin,s.province,s.category,s.sentiment,s.hashtags,$ts ts,ss.subject FROM source_subjects ss JOIN sources s ON s.id=ss.source_id
                WHERE ss.project=? AND s.demo=0 AND s.status!='rejected' AND NOT EXISTS (SELECT 1 FROM project_excluded e WHERE e.project=ss.project AND e.source_id=s.id) AND $ts GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]T*' AND $ts>=? ORDER BY $ts DESC LIMIT 20000", [$slug, cutoff('-' . max(1, $hours) . ' hour')]) as $r) if (isset($data[$r['subject']]))
        $data[$r['subject']][] = ['id' => (int)$r['id'], 't' => $r['title'], 'u' => $r['url'], 'md' => $r['media'], 'pl' => project_platform((string)$r['origin']), 'pv' => $r['province'], 'c' => $r['category'], 's' => $sm[$r['sentiment']] ?? 1, 'ts' => $r['ts'], 'g' => array_keys(array_filter($grx, fn($rx) => $rx !== '' && preg_match($rx, $r['title'] . ' ' . $r['snippet'] . ' ' . $r['cluster']) === 1)), 'h' => $r['hashtags'] !== null ? preg_split('/ /', $r['hashtags'], -1, PREG_SPLIT_NO_EMPTY) : project_row_hashtags($r), 'k' => mb_substr(trim((string)$r['cluster']), 0, 120)] + project_engagement((string)$r['origin'], (string)$r['snippet']);
    return ['project' => ['slug' => $slug, 'name' => $p['name'], 'title' => $p['title'], 'subtitle' => $p['subtitle'], 'subjects' => array_map(fn($s) => $s['label'], $p['subjects']),
                          'groups' => array_map(fn($g) => ['key' => $g['key'], 'label' => $g['label']], $p['groups']),
                          'keywords' => array_values(array_unique(array_merge([], ...array_column($p['subjects'], 'keywords'))))],
            'platforms' => PROJECT_PLATFORMS, 'data' => $data, 'now' => now_utc()];
}
