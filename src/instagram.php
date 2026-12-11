<?php
/** INSTAGRAM (Graph API) — crawling hashtag per subjek project. Diadaptasi dari notebook "Trend Test Instagram":
 *  me/accounts → akun profesional IG → ig_hashtag_search (ID hashtag) → {hashtag-id}/recent_media (postingan 24 jam terakhir).
 *  Hashtag per subjek dibaca dari projects/<slug>/project.json (subjects.X.instagram.hashtags). Hasilnya masuk antrian crawling
 *  sebagai origin 'Instagram' (media sosial: status pending di antrian approval) dan langsung ditautkan ke subjeknya.
 *  Batasan Meta: hanya postingan PUBLIK dari 24 jam terakhir, maks. 30 hashtag unik per akun per 7 hari (ID hashtag di-cache di tabel ig_hashtags
 *  supaya pencarian ulang tidak menghabiskan jatah), dan akun harus Instagram Business/Creator yang terhubung ke Halaman Facebook. */
const IG_POSTS_PER_TAG = 1000;  // maks. postingan per hashtag per crawling (setara TARGET_POSTS di notebook Colab)
const IG_PAGE_SIZE = 50;        // batas per halaman recent_media
const IG_FIELDS = 'id,caption,media_type,permalink,timestamp,like_count,comments_count';

function ig_base(): string { return 'https://graph.facebook.com/' . (env('INSTAGRAM_GRAPH_VERSION', 'v23.0')); }
/** appsecret_proof (HMAC-SHA256 token dengan App Secret) — wajib bila aplikasi Meta menyalakan "Require App Secret". Kosong bila META_APP_SECRET tidak diisi. */
function meta_proof_params(string $token): array {
    $sec = env('META_APP_SECRET'); return ($sec !== '' && $token !== '') ? ['appsecret_proof' => hash_hmac('sha256', $token, $sec)] : [];
}
/** Parameter proof untuk panggilan Instagram. Seperti notebook Colab: MULAI TANPA appsecret_proof; baru dipakai bila Meta menjawab "require an appsecret_proof"
 *  (lihat ig_call). Dengan begitu App Secret yang salah/tertukar tidak lagi merusak crawling bila aplikasi tidak mewajibkan proof. */
function ig_auth_params(string $token): array { return ($GLOBALS['IG_PROOF'] ?? false) === true ? meta_proof_params($token) : []; }
/** Ubah URL sesuai jawaban Meta soal proof: "Invalid appsecret_proof" → buang proof; "require an appsecret_proof" → tambahkan (butuh META_APP_SECRET). null bila tidak ada yang bisa diubah. */
function ig_fix_proof(string $url, bool $invalid): ?string {
    $p = parse_url($url); if (!$p || empty($p['host'])) return null; parse_str($p['query'] ?? '', $q);
    if ($invalid) { if (!isset($q['appsecret_proof'])) return null; unset($q['appsecret_proof']); $GLOBALS['IG_PROOF'] = false; }
    else { if (isset($q['appsecret_proof']) || empty($q['access_token']) || env('META_APP_SECRET') === '') return null; $q += meta_proof_params((string)$q['access_token']); $GLOBALS['IG_PROOF'] = true; }
    return ($p['scheme'] ?? 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? '') . '?' . http_build_query($q);
}
function ig_ready(): bool { return env('INSTAGRAM_ACCESS_TOKEN') !== ''; }
function ig_schema(): void {
    static $done = false; if ($done) return;
    db()->exec('CREATE TABLE IF NOT EXISTS ig_hashtags(name TEXT PRIMARY KEY, hid TEXT, found_at TEXT)');
    $done = true;
}
/** Panggilan Graph API (URL penuh, termasuk URL "paging.next"). Melempar RuntimeException berisi pesan Meta; kode 190 = token kedaluwarsa/salah. */
function ig_call(string $url, bool $retry = true): array {
    $r = isset($GLOBALS['IG_HTTP']) ? ($GLOBALS['IG_HTTP'])($url) : http('GET', $url, ['timeout' => 40]); // IG_HTTP: pengganti HTTP untuk tes
    $j = json_decode((string)$r[1], true);
    if (!ok_status($r) || !is_array($j) || isset($j['error'])) {
        $e = is_array($j) ? ($j['error'] ?? []) : [];
        $msg = $e['message'] ?? ($r[2] ?: 'respons tidak valid');
        if ($retry && stripos((string)$msg, 'appsecret_proof') !== false) { // sesuaikan proof lalu ulangi sekali
            $invalid = stripos((string)$msg, 'invalid') !== false; $u2 = ig_fix_proof($url, $invalid);
            if ($u2 !== null) {
                try { return ig_call($u2, false); }
                catch (RuntimeException $e2) { if ($invalid) throw new RuntimeException($e2->getMessage() . ' [META_APP_SECRET tidak cocok dengan aplikasi penerbit token: salin ulang App Secret dari aplikasi yang sama, atau matikan "Require App Secret" di Meta]', $e2->getCode()); throw $e2; }
            }
        }
        throw new RuntimeException('Instagram API: ' . mb_substr((string)$msg, 0, 200) . ' (HTTP ' . $r[0] . (isset($e['code']) ? ', kode ' . $e['code'] : '') . ')', (int)($e['code'] ?? 0));
    }
    return $j;
}
function ig_get(string $path, array $params): array {
    return ig_call(ig_base() . $path . '?' . http_build_query($params + ['access_token' => env('INSTAGRAM_ACCESS_TOKEN')] + ig_auth_params(env('INSTAGRAM_ACCESS_TOKEN'))));
}
/** Cari akun profesional Instagram lewat me/accounts (akun pertama yang terhubung ke Halaman Facebook) dan simpan sebagai cache. */
function ig_discover_account(): string {
    $j = ig_get('/me/accounts', ['fields' => 'id,name,instagram_business_account']);
    foreach ($j['data'] ?? [] as $pg) if (!empty($pg['instagram_business_account']['id'])) {
        $id = (string)$pg['instagram_business_account']['id'];
        x('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', ['ig_account_id', $id]);
        return $id;
    }
    throw new RuntimeException('Tidak ada akun Instagram profesional yang terhubung ke Halaman Facebook pada token ini. Isi INSTAGRAM_ACCOUNT_ID (ID akun Instagram, biasanya diawali 17841) di .env.');
}
/** ID akun profesional Instagram: INSTAGRAM_ACCOUNT_ID di .env (kecuali sudah ditolak Meta, lihat ig_acc_checked), lalu cache, lalu pencarian otomatis. $rediscover=true memaksa pencarian ulang. */
function ig_account_id(bool $rediscover = false): string {
    if (!$rediscover) {
        $id = env('INSTAGRAM_ACCOUNT_ID'); $bad = one("SELECT value FROM settings WHERE key='ig_env_bad'")['value'] ?? '';
        if ($id !== '' && $id !== $bad) return $id;
        $c = one("SELECT value FROM settings WHERE key='ig_account_id'")['value'] ?? ''; if ($c !== '') return $c;
    }
    return ig_discover_account();
}
/** ID akun yang SUDAH DIVERIFIKASI ke Meta (satu kali per proses). Penyebab umum "Param user_id is not a valid Instagram User ID": INSTAGRAM_ACCOUNT_ID di .env berisi ID Halaman Facebook / App,
 *  bukan ID akun Instagram. Bila ditolak, ID itu diabaikan dan akun dicari otomatis lewat me/accounts. Token kedaluwarsa (kode 190) langsung dilempar. */
function ig_acc_checked(callable $L): string {
    static $ok = null; if ($ok !== null) return $ok;
    $id = ig_account_id();
    try { $j = ig_get("/$id", ['fields' => 'id,username']); return $ok = (string)($j['id'] ?? $id); }
    catch (Throwable $e) {
        if ($e->getCode() === 190) throw $e;
        $L("  Instagram: ID akun $id ditolak Meta (" . mb_substr($e->getMessage(), 0, 120) . ') → mencari akun otomatis lewat me/accounts');
        x('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value', ['ig_env_bad', $id]);
        x("DELETE FROM settings WHERE key='ig_account_id'");
        $ok = ig_account_id(true);
        $L("  Instagram: memakai akun $ok. Sebaiknya ubah INSTAGRAM_ACCOUNT_ID di .env menjadi $ok");
        return $ok;
    }
}
/** Hashtag tanpa # dan spasi, huruf kecil (aturan hashtag Instagram: huruf, angka, garis bawah). */
function ig_tag(string $t): string { return mb_strtolower(preg_replace('/[^\p{L}\p{N}_]+/u', '', $t)); }
/** Hashtag sebuah subjek: dari project.json (instagram.hashtags); bila kunci itu TIDAK ADA, diturunkan dari kata kunci subjek.
 *  Daftar yang ditulis eksplisit (termasuk [] setelah admin menghapus semua hashtag) dipakai apa adanya. */
function ig_subject_tags(array $sub): array {
    $src = ($sub['hashtags'] || !empty($sub['hashtags_set'])) ? $sub['hashtags'] : $sub['keywords'];
    return array_values(array_unique(array_filter(array_map('ig_tag', $src), fn($t) => $t !== '')));
}
/** ID hashtag (di-cache). null bila hashtag tidak ditemukan. */
function ig_hashtag_id(string $tag, string $acc): ?string {
    ig_schema();
    $c = one('SELECT hid FROM ig_hashtags WHERE name=?', [$tag]); if ($c) return (string)$c['hid'];
    $j = ig_get('/ig_hashtag_search', ['user_id' => $acc, 'q' => $tag]);
    $hid = $j['data'][0]['id'] ?? null; if (!$hid) return null;
    x('INSERT OR REPLACE INTO ig_hashtags(name,hid,found_at) VALUES(?,?,?)', [$tag, (string)$hid, now_utc()]);
    return (string)$hid;
}
/** Postingan terbaru sebuah hashtag, mengikuti paging.next sampai $max (atau habis). Bila crawling punya periode (crawl_win), hanya postingan di dalam periode yang dipakai;
 *  recent_media berurutan dari yang terbaru, jadi paging berhenti begitu postingan lebih tua dari awal periode. Catatan Meta: recent_media hanya memuat 24 jam terakhir. */
function ig_recent(string $hid, string $acc, int $max, ?array &$stat = null): array {
    $posts = []; $seen = []; $w = crawl_win(); $stat = ['raw' => 0, 'outside' => 0, 'oldest' => null];
    $url = ig_base() . "/$hid/recent_media?" . http_build_query(['user_id' => $acc, 'fields' => IG_FIELDS, 'limit' => min(IG_PAGE_SIZE, $max), 'access_token' => env('INSTAGRAM_ACCESS_TOKEN')] + ig_auth_params(env('INSTAGRAM_ACCESS_TOKEN')));
    while ($url && count($posts) < $max) {
        $j = ig_call($url); $stop = false;
        foreach ($j['data'] ?? [] as $p) {
            $id = (string)($p['id'] ?? ''); if ($id === '' || isset($seen[$id])) continue; $seen[$id] = 1; $stat['raw']++;
            $ts = !empty($p['timestamp']) ? strtotime((string)$p['timestamp']) : false;
            if ($ts && ($stat['oldest'] === null || $ts < $stat['oldest'])) $stat['oldest'] = $ts;
            if ($w && $ts) {
                if ($ts < $w['from']) { $stat['outside']++; $stop = true; continue; }
                if ($ts > $w['to']) { $stat['outside']++; continue; }
            }
            $posts[] = $p; if (count($posts) >= $max) break;
        }
        if (!($j['data'] ?? []) || $stop) break;
        $url = $j['paging']['next'] ?? null;
        if ($url) usleep(300000);
    }
    usort($posts, fn($a, $b) => ((int)($b['like_count'] ?? 0) + (int)($b['comments_count'] ?? 0)) <=> ((int)($a['like_count'] ?? 0) + (int)($a['comments_count'] ?? 0))); // peringkat engagement (suka + komentar) seperti notebook
    return $posts;
}
/** Satu postingan Instagram → item crawling. Judul = awal caption (min. 15 karakter agar lolos filter dasar). */
function ig_item(array $p, string $tag): ?array {
    $link = (string)($p['permalink'] ?? ''); if ($link === '') return null;
    $cap = trim(preg_replace('/\s+/u', ' ', (string)($p['caption'] ?? '')));
    $title = mb_strlen($cap) > 140 ? rtrim(mb_substr($cap, 0, 140)) . '…' : $cap;
    if (mb_strlen($title) < 15) $title = "Postingan Instagram #$tag" . ($cap !== '' ? ": $cap" : '');
    $lk = isset($p['like_count']) ? (int)$p['like_count'] : null; $cm = isset($p['comments_count']) ? (int)$p['comments_count'] : null;
    $eng = ($lk !== null || $cm !== null) ? ' (suka ' . ($lk ?? 0) . ', komentar ' . ($cm ?? 0) . ')' : '';
    $ts = !empty($p['timestamp']) ? strtotime((string)$p['timestamp']) : false;
    return ['url' => $link, 'hashtags' => post_hashtags_str($cap), 'title' => $title, 'snippet' => mb_substr($cap, 0, 380) . $eng, 'media' => 'Instagram', 'published_at' => iso_ts($ts ?: null),
            'origin' => 'Instagram', 'province_hint' => null, 'force_keep' => true, 'subjects' => [], 'ig_engagement' => ($lk ?? 0) + ($cm ?? 0)];
}
/** USERNAME PEMILIK POSTINGAN lewat Instagram oEmbed (fitur Meta "oEmbed Read"): recent_media hashtag tidak menyertakan akun, jadi username dicari per tautan postingan (author_name).
 *  Hasil dicache di tabel ig_authors (gagal dicoba lagi setelah 3 hari). Mengembalikan username tanpa @, atau null bila tidak diketahui. $err diisi kalau Meta menolak karena izin/batas laju (hentikan sisa panggilan). */
function ig_authors_schema(): void {
    static $done = false; if ($done) return;
    db()->exec('CREATE TABLE IF NOT EXISTS ig_authors(url_key TEXT PRIMARY KEY, username TEXT, tried_at TEXT NOT NULL)');
    $done = true;
}
/** ID aplikasi Meta (untuk app access token "ID|SECRET" yang dipakai oEmbed): META_APP_ID di .env, atau diambil dari token lewat GET /app lalu dicache. */
function ig_app_id(): string {
    static $tried = false; $e = env('META_APP_ID'); if ($e !== '') return $e;
    $r = one("SELECT value FROM settings WHERE key='meta_app_id'"); if ($r && ($v = (string)json_decode((string)$r['value'], true)) !== '') return $v;
    if ($tried) return ''; $tried = true;
    try { $id = (string)(ig_get('/app', ['fields' => 'id'])['id'] ?? ''); if ($id !== '') x("INSERT INTO settings(key,value) VALUES('meta_app_id',?) ON CONFLICT(key) DO UPDATE SET value=excluded.value", [json_encode($id)]); return $id; }
    catch (Throwable $e) { return ''; }
}
/** Token yang dicoba untuk oEmbed, berurutan: app access token (ID|SECRET, bila META_APP_SECRET terisi; ini yang dianjurkan Meta untuk oEmbed) lalu token pengguna. */
function ig_oembed_tokens(): array {
    $t = []; $sec = env('META_APP_SECRET');
    if ($sec !== '' && ($id = ig_app_id()) !== '') $t[] = ['app', "$id|$sec"];
    if (env('INSTAGRAM_ACCESS_TOKEN') !== '') $t[] = ['pengguna', env('INSTAGRAM_ACCESS_TOKEN')];
    return $t;
}
/** Satu panggilan oEmbed dengan satu token. Mengembalikan respons (array) atau melempar RuntimeException. */
function ig_oembed_raw(string $permalink, string $token, bool $proof): array {
    return ig_call(ig_base() . '/instagram_oembed?' . http_build_query(['url' => $permalink, 'access_token' => $token] + ($proof ? meta_proof_params($token) : [])));
}
function ig_oembed_author(string $permalink, ?string &$stop = null): ?string {
    ig_authors_schema(); $k = url_key(norm_url($permalink)); if ($k === '') return null;
    $c = one('SELECT username, tried_at FROM ig_authors WHERE url_key=?', [$k]);
    if ($c && !in_array(($c['username'] ?? ''), ['', '-'], true)) return (string)$c['username'];
    $user = null; $toks = ig_oembed_tokens(); $last = null;
    foreach ($toks as $i => [$kind, $tok]) {
        try { $j = ig_oembed_raw($permalink, $tok, $kind === 'pengguna'); $a = ltrim(trim((string)($j['author_name'] ?? '')), '@'); if (preg_match('/^[A-Za-z0-9._]{1,30}$/', $a)) { $user = $a; } $last = null; break; }
        catch (Throwable $e) { $last = $e; if (!in_array($e->getCode(), [190, 10, 200, 3, 102], true) || $i === count($toks) - 1) break; } // token ini ditolak: coba token berikutnya
    }
    if ($last !== null) { $stop = mb_substr($last->getMessage(), 0, 200); return null; } // oEmbed ditolak (izin/ token/ batas laju): tidak dicache; pemanggil memutuskan lanjut atau berhenti
    if ($user !== null) x('INSERT INTO ig_authors(url_key,username,tried_at) VALUES(?,?,?) ON CONFLICT(url_key) DO UPDATE SET username=excluded.username, tried_at=excluded.tried_at', [$k, $user, now_utc()]);
    return $user;
}
/** Uji mandiri (php cron.php ig-authors): token yang tersedia, hasil oEmbed mentah untuk beberapa postingan terbaru, lalu pengisian akun seperti saat Run. */
function ig_authors_check(): array {
    $o = [];
    if (!ig_ready()) $o[] = 'INSTAGRAM_ACCESS_TOKEN belum diisi: oEmbed Meta dilewati, hanya halaman embed publik yang dipakai';
    else {
        $toks = ig_oembed_tokens(); $o[] = 'Token oEmbed yang dicoba: ' . implode(' → ', array_map(fn($t) => $t[0] === 'app' ? 'app access token (ID|SECRET)' : 'token pengguna', $toks));
        if (env('META_APP_SECRET') === '') $o[] = 'META_APP_SECRET belum diisi: oEmbed hanya memakai token pengguna. Meta menganjurkan app access token untuk oEmbed; isi META_APP_SECRET (App Secret) di Pengaturan.';
        elseif (count($toks) < 2) $o[] = 'ID aplikasi tidak bisa dibaca: isi META_APP_ID di .env agar app access token bisa dipakai.';
    }
    $recent = q("SELECT url FROM sources WHERE origin='Instagram' ORDER BY COALESCE(published_at,fetched_at) DESC LIMIT 3");
    foreach ($recent as $r) foreach (ig_ready() ? ig_oembed_tokens() : [] as [$kind, $tok]) {
        try { $j = ig_oembed_raw((string)$r['url'], $tok, $kind === 'pengguna'); $o[] = "{$r['url']} [oEmbed $kind] → akun: " . ($j['author_name'] ?? '(author_name kosong)'); }
        catch (Throwable $e) { $o[] = "{$r['url']} [oEmbed $kind] GAGAL: " . $e->getMessage(); }
    }
    foreach (ig_embed_fetch(array_column($recent, 'url'), true) as $url => $r) $o[] = "$url [halaman v{$r['variant']}] HTTP {$r['code']}, " . strlen($r['html']) . ' byte → akun: ' . ($r['user'] ?? '(tidak terbaca)');
    if ($recent) { // contoh HTML untuk menyesuaikan pembaca bila akun tidak terbaca
        foreach ([1, 2] as $v) { $rq = ig_embed_req((string)$recent[0]['url'], $v); if (!$rq) continue; $res = http('GET', $rq['url'], ['headers' => $rq['headers'], 'timeout' => 15]);
            @file_put_contents(DATA . "/ig_embed_sample_v$v.html", (string)$res[1]); $o[] = "Contoh HTML varian $v disimpan: data/ig_embed_sample_v$v.html (HTTP {$res[0]}, " . strlen((string)$res[1]) . ' byte)';
            preg_match_all('~.{0,70}(?:username|utm_source|canonical|og:url|og:title|login).{0,110}~is', (string)$res[1], $mm); foreach (array_slice($mm[0], 0, 6) as $l) $o[] = '    … ' . preg_replace('/\s+/', ' ', $l); }
    }
    $none = []; ig_fill_authors($none, function ($m) use (&$o) { $o[] = trim($m); });
    return $o;
}
/** Kode pendek postingan dari tautan Instagram: [jenis, kode] atau null. */
function ig_shortcode(string $url): ?array {
    return preg_match('~instagram\.com/(?:[^/?#]+/)?(p|reel|reels|tv)/([A-Za-z0-9_-]{5,})~i', $url, $m) ? [strtolower($m[1]), $m[2]] : null;
}
/** Username pemilik postingan dari HTML halaman embed/postingan Instagram (beberapa pola, dari yang paling pasti), atau null. */
function ig_author_from_html(string $html): ?string {
    $bad = ['instagram', 'explore', 'accounts', 'p', 'reel', 'reels', 'tv', 'stories', 'direct', 'about', 'login', 'web', 'static', 'graphql'];
    $pats = [
        '~class="UsernameText"[^>]*>\s*([A-Za-z0-9._]{1,30})\s*<~',
        '~instagram\.com/([A-Za-z0-9._]{1,30})/?\?utm_source=ig_embed~',
        '~(?:og:url"[^>]*content|rel="canonical"[^>]*href)="https?://www\.instagram\.com/([A-Za-z0-9._]{1,30})/(?:p|reel|tv)/~',
        '~"alternateName"\s*:\s*"@([A-Za-z0-9._]{1,30})"~',
        '~\\\\?"owner\\\\?":\s*\{[^{}]{0,400}?\\\\?"username\\\\?":\s*\\\\?"([A-Za-z0-9._]{1,30})\\\\?"~',
        '~\\\\?"username\\\\?":\s*\\\\?"([A-Za-z0-9._]{1,30})\\\\?"~',
        '~data-username="([A-Za-z0-9._]{1,30})"~',
        '~<meta[^>]+property="og:description"[^>]+content="[^"]*?\s-\s([A-Za-z0-9._]{1,30}) on [^"]*"~u',
        '~<meta[^>]+(?:property="og:title"|name="twitter:title")[^>]+content="[^"]*\(@([A-Za-z0-9._]{1,30})\)[^"]*"~',
        '~<link[^>]+rel="canonical"[^>]+href="https?://www\.instagram\.com/([A-Za-z0-9._]{1,30})/(?:p|reel|tv)/~',
        '~"@id":\s*"https?://www\.instagram\.com/([A-Za-z0-9._]{1,30})/?"~',
    ];
    foreach ($pats as $p) if (preg_match_all($p, $html, $mm)) foreach ($mm[1] as $u) if (!in_array(strtolower($u), $bad, true)) return $u;
    return null;
}
/** Permintaan halaman Instagram untuk satu tautan. Varian 1 = halaman embed publik (UA browser); varian 2 = halaman postingan (UA pratinjau tautan, memuat canonical/og:url yang berisi username). */
function ig_embed_req(string $url, int $variant): ?array {
    $sc = ig_shortcode($url); if (!$sc) return null;
    $ua = $variant === 1 ? 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36' : 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)';
    $path = $variant === 1 ? 'p/' . $sc[1] . '/embed/captioned/' : $sc[0] . '/' . $sc[1] . '/';
    return ['method' => 'GET', 'url' => 'https://www.instagram.com/' . $path, 'timeout' => 15, 'headers' => ['User-Agent: ' . $ua, 'Accept: text/html,application/xhtml+xml', 'Accept-Language: en-US,en;q=0.9']];
}
/** Ambil halaman Instagram (embed lalu halaman postingan bila akun belum terbaca) untuk banyak tautan sekaligus (paralel). Hasil: url => ['code' => HTTP, 'user' => username|null] (+ html, variant bila $keepHtml). */
function ig_embed_fetch(array $urls, bool $keepHtml = false): array {
    $out = [];
    foreach ([1, 2] as $variant) {
        $reqs = []; $keys = [];
        foreach ($urls as $u) { $u = (string)$u; if (isset($out[$u]) && $out[$u]['user'] !== null) continue; $rq = ig_embed_req($u, $variant); if ($rq) { $keys[] = $u; $reqs[] = $rq; } }
        if (!$reqs) break;
        foreach (http_multi($reqs) as $i => $r) {
            $code = (int)$r[0]; $user = ($code >= 200 && $code < 300) ? ig_author_from_html((string)$r[1]) : null;
            $out[$keys[$i]] = ['code' => $code, 'user' => $user] + ($keepHtml ? ['html' => (string)$r[1], 'variant' => $variant] : []);
        }
    }
    return $out;
}
/** Isi nama akun ('@username') pada item hasil collector (media) dan pada postingan Instagram lama yang masih bernama "Instagram".
 *  Urutan: cache (ig_authors) -> oEmbed Meta (bila token ada dan fitur "oEmbed Read" aktif) -> halaman embed publik Instagram (tanpa izin khusus, paralel).
 *  Maks. IG_OEMBED_MAX tautan baru per Run (bawaan 300); sisanya dikerjakan Run berikutnya. $maxOverride = jatah lain (php cron.php ig-authors fill N). */
function ig_fill_authors(array &$items, callable $L, ?int $maxOverride = null): void {
    $max = $maxOverride ?? (int)(env('IG_OEMBED_MAX', '300') ?: 300); $max = max(0, min(5000, $max)); if ($max === 0) return;
    ig_authors_schema();
    $got = []; $todo = [];
    $consider = function (string $url) use (&$got, &$todo) {
        $k = url_key(norm_url($url)); if ($k === '') return;
        $c = one('SELECT username, tried_at FROM ig_authors WHERE url_key=?', [$k]);
        if ($c && !in_array(($c['username'] ?? ''), ['', '-'], true)) { $got[$url] = (string)$c['username']; return; }
        if ($c && ($c['username'] ?? '') === '-' && strtotime((string)$c['tried_at']) > time() - 3 * 86400) return; // gagal terkonfirmasi belum lama: jangan diulang dulu
        if (ig_shortcode($url)) $todo[$url] = $k;
    };
    foreach ($items as $it) if (($it['origin'] ?? '') === 'Instagram') $consider((string)$it['url']);
    $old = q("SELECT id,url FROM sources WHERE origin='Instagram' AND media='Instagram' ORDER BY COALESCE(published_at,fetched_at) DESC LIMIT 3000");
    foreach ($old as $r) $consider((string)$r['url']);
    $pending = count($todo); $todo = array_slice($todo, 0, $max, true);
    $save = fn(string $k, ?string $u) => x('INSERT INTO ig_authors(url_key,username,tried_at) VALUES(?,?,?) ON CONFLICT(url_key) DO UPDATE SET username=excluded.username, tried_at=excluded.tried_at', [$k, $u ?? '', now_utc()]);
    $n = ['oembed' => 0, 'embed' => 0, 'ok' => 0]; $oeFail = 0; $stop = null; $blocked = null; $rest = [];
    foreach ($todo as $url => $k) { // 1) oEmbed resmi Meta
        if (ig_ready() && $stop === null) {
            $n['oembed']++; $u = ig_oembed_author($url, $stop);
            if ($u !== null) { $got[$url] = $u; $n['ok']++; $oeFail = 0; continue; }
            if ($stop !== null && ++$oeFail < 3) $stop = null; // satu kegagalan belum tentu izin: berhenti setelah 3 berturut-turut
        }
        $rest[$url] = $k;
    }
    $miss = 0;
    foreach (array_chunk($rest, 6, true) as $chunk) { // 2) halaman embed publik
        if ($blocked !== null) break;
        $res = ig_embed_fetch(array_keys($chunk)); $n['embed'] += count($res);
        foreach ($res as $url => $r) {
            $k = $chunk[$url];
            if ($r['user'] !== null) { $got[$url] = $r['user']; $n['ok']++; $miss = 0; $save($k, $r['user']); }
            elseif (in_array($r['code'], [404, 410], true)) $save($k, '-'); // postingan sudah dihapus
            else { $miss++; if ($n['ok'] > 0) $save($k, '-'); if (in_array($r['code'], [403, 429], true) || ($r['code'] === 0 && $miss >= 6)) $blocked = 'HTTP ' . $r['code'] . ' dari Instagram (alamat IP server dibatasi)'; }
        }
        if ($blocked === null && $miss >= 12 && $n['ok'] === 0) $blocked = 'halaman embed tidak memuat nama akun (Instagram meminta login atau tampilannya berubah)';
        usleep(400000);
    }
    foreach ($items as &$it) { if (($it['origin'] ?? '') !== 'Instagram') continue; $u = $got[(string)$it['url']] ?? null; if ($u !== null) $it['media'] = '@' . $u; } unset($it);
    $upd = 0; foreach ($old as $r) { $u = $got[(string)$r['url']] ?? null; if ($u !== null) { x('UPDATE sources SET media=? WHERE id=?', ['@' . $u, $r['id']]); $upd++; } }
    $left = $pending - count($todo);
    $L("Instagram akun pemilik: {$n['oembed']} lewat oEmbed, {$n['embed']} lewat halaman embed, {$n['ok']} akun baru ditemukan" . ($upd ? ", $upd postingan dilengkapi akunnya" : '')
        . ($stop !== null && $n['embed'] === 0 ? " · oEmbed ditolak Meta: $stop" : '') . ($blocked !== null ? " · berhenti: $blocked" : '') . ($left > 0 ? " · $left tautan menunggu Run berikutnya" : ''));
}
/** Postingan yang SUDAH tersimpan tidak diproses ulang oleh cek silang, jadi angka suka/komentarnya (di akhir cuplikan) diperbarui di sini
 *  setiap kali postingan itu masih muncul di recent_media (24 jam pertama). Dipakai sortir "Top post" dan kartu interaksi di dashboard project. */
function ig_refresh_engagement(array $it): void {
    if (!preg_match('/\(suka \d+, komentar \d+\)$/', (string)$it['snippet'])) return;
    x("UPDATE sources SET snippet=? WHERE url=? AND origin='Instagram' AND snippet!=?", [$it['snippet'], norm_url((string)$it['url']), $it['snippet']]);
}
/** Collector Instagram untuk antrian crawling. Hasil selalu masuk (force_keep) dan ditautkan ke subjek project pemilik hashtag-nya. */
function col_instagram(array $s, callable $L, ?string $only = null): array {
    ig_schema();
    $tags = []; // hashtag => [[slug, kunci subjek], ...]
    foreach (projects() as $slug => $p) { if ($only !== null && $slug !== $only) continue; foreach ($p['subjects'] as $k => $sub) foreach (ig_subject_tags($sub) as $t) $tags[$t][] = [$slug, $k]; }
    if (!$tags) { $L('Instagram: tidak ada hashtag (isi subjects.X.instagram.hashtags di projects/*/project.json)'); return []; }
    $acc = ig_acc_checked($L); $by = []; $bad = 0; $raw = 0;
    foreach ($tags as $tag => $subs) {
        try {
            $hid = ig_hashtag_id($tag, $acc);
            if ($hid === null) { $L("  Instagram #$tag: hashtag tidak ditemukan"); continue; }
            $posts = ig_recent($hid, $acc, IG_POSTS_PER_TAG, $st);
        } catch (Throwable $e) {
            $bad++; $L("  Instagram #$tag gagal: " . mb_substr($e->getMessage(), 0, 180));
            if ($e->getCode() === 190) throw new RuntimeException('Instagram: token tidak valid/kedaluwarsa (kode 190), buat access token baru'); // semua hashtag pasti gagal juga
            continue;
        }
        $n = 0; $raw += count($posts);
        foreach ($posts as $p) {
            $it = ig_item($p, $tag); if (!$it) continue;
            ig_refresh_engagement($it);
            $cap = $it['title'] . ' ' . $it['snippet'];
            $use = []; // subjek yang caption-nya tidak terkena frasa exclude
            foreach ($subs as [$slug, $k]) { $ex = project_rx(projects()[$slug]['subjects'][$k]['exclude']); if ($ex === '' || preg_match($ex, $cap) !== 1) $use[$slug . '|' . $k] = [$slug, $k]; }
            if (!$use) continue;
            $uk = url_key(norm_url($it['url'])); if ($uk === '') continue;
            if (!isset($by[$uk])) $by[$uk] = $it;
            $by[$uk]['subjects'] = $by[$uk]['subjects'] + $use; $n++;
        }
        $L("  Instagram #$tag: " . count($posts) . " postingan" . (($st['outside'] ?? 0) ? ", {$st['outside']} di luar periode" : '') . " → $n dipakai");
    }
    foreach ($by as &$it) $it['subjects'] = array_values($it['subjects']); unset($it);
    try { ig_fill_authors($by, $L); } catch (Throwable $e) { $L('Instagram oEmbed gagal: ' . mb_substr($e->getMessage(), 0, 160)); }
    $L('Instagram: ' . count($tags) . ' hashtag (' . ($bad ? "$bad gagal, " : '') . "$raw postingan mentah) → " . count($by) . ' postingan unik');
    if ($bad === count($tags)) throw new RuntimeException('Instagram: semua hashtag gagal (cek token / izin instagram_basic & Instagram Public Content Access)');
    return array_values($by);
}
/** Uji koneksi (tombol "Uji" di Pengaturan): mengembalikan [status, body, error] seperti http(). */
function ig_ping(): array {
    if (!ig_ready()) return [0, '', 'INSTAGRAM_ACCESS_TOKEN belum diisi di .env'];
    try { $id = ig_acc_checked(function ($m) {}); } catch (Throwable $e) { return [0, '', $e->getMessage()]; }
    try { return [200, json_encode(ig_get("/$id", ['fields' => 'id,username'])), '']; } catch (Throwable $e) { return [0, '', $e->getMessage()]; }
}
/** Cek mandiri lewat CLI (php cron.php instagram): akun, hashtag project, ID hashtag, dan jumlah postingan terbaru — tanpa menyimpan apa pun ke tabel sources. */
function ig_check(): array {
    $o = [];
    if (!ig_ready()) return ['INSTAGRAM_ACCESS_TOKEN belum diisi di .env'];
    $acc = ig_acc_checked(function ($m) use (&$o) { $o[] = trim($m); }); $o[] = "Akun Instagram profesional: $acc";
    $j = ig_get("/$acc", ['fields' => 'id,username']); $o[] = 'Username: @' . ($j['username'] ?? '?');
    foreach (projects() as $slug => $p) foreach ($p['subjects'] as $k => $sub) foreach (ig_subject_tags($sub) as $t) {
        $hid = ig_hashtag_id($t, $acc);
        $o[] = "[$slug/$k {$sub['label']}] #$t → " . ($hid ? "ID $hid, " . count(ig_recent($hid, $acc, IG_PAGE_SIZE)) . ' postingan terbaru (halaman pertama)' : 'hashtag tidak ditemukan');
    }
    return $o;
}
