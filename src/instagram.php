<?php
/** INSTAGRAM (Graph API) — crawling hashtag per subjek project. Diadaptasi dari notebook "Trend Test Instagram":
 *  me/accounts → akun profesional IG → ig_hashtag_search (ID hashtag) → {hashtag-id}/recent_media (postingan 24 jam terakhir).
 *  Hashtag per subjek dibaca dari projects/<slug>/project.json (subjects.X.instagram.hashtags). Hasilnya masuk antrian crawling
 *  sebagai origin 'Instagram' (media sosial: status pending di antrian approval) dan langsung ditautkan ke subjeknya.
 *  Batasan Meta: hanya postingan PUBLIK dari 24 jam terakhir, maks. 30 hashtag unik per akun per 7 hari (ID hashtag di-cache di tabel ig_hashtags
 *  supaya pencarian ulang tidak menghabiskan jatah), dan akun harus Instagram Business/Creator yang terhubung ke Halaman Facebook. */
const IG_POSTS_PER_TAG = 100;   // maks. postingan per hashtag per crawling
const IG_PAGE_SIZE = 50;        // batas per halaman recent_media
const IG_FIELDS = 'id,caption,media_type,permalink,timestamp,like_count,comments_count';

function ig_base(): string { return 'https://graph.facebook.com/' . (env('INSTAGRAM_GRAPH_VERSION', 'v23.0')); }
/** appsecret_proof (HMAC-SHA256 token dengan App Secret) — wajib bila aplikasi Meta menyalakan "Require App Secret". Kosong bila META_APP_SECRET tidak diisi. */
function meta_proof_params(string $token): array {
    $sec = env('META_APP_SECRET'); return ($sec !== '' && $token !== '') ? ['appsecret_proof' => hash_hmac('sha256', $token, $sec)] : [];
}
function ig_ready(): bool { return env('INSTAGRAM_ACCESS_TOKEN') !== ''; }
function ig_schema(): void {
    static $done = false; if ($done) return;
    db()->exec('CREATE TABLE IF NOT EXISTS ig_hashtags(name TEXT PRIMARY KEY, hid TEXT, found_at TEXT)');
    $done = true;
}
/** Panggilan Graph API (URL penuh, termasuk URL "paging.next"). Melempar RuntimeException berisi pesan Meta; kode 190 = token kedaluwarsa/salah. */
function ig_call(string $url): array {
    $r = http('GET', $url, ['timeout' => 40]);
    $j = json_decode((string)$r[1], true);
    if (!ok_status($r) || !is_array($j) || isset($j['error'])) {
        $e = is_array($j) ? ($j['error'] ?? []) : [];
        $msg = $e['message'] ?? ($r[2] ?: 'respons tidak valid');
        throw new RuntimeException('Instagram API: ' . mb_substr((string)$msg, 0, 200) . ' (HTTP ' . $r[0] . (isset($e['code']) ? ', kode ' . $e['code'] : '') . ')', (int)($e['code'] ?? 0));
    }
    return $j;
}
function ig_get(string $path, array $params): array {
    return ig_call(ig_base() . $path . '?' . http_build_query($params + ['access_token' => env('INSTAGRAM_ACCESS_TOKEN')] + meta_proof_params(env('INSTAGRAM_ACCESS_TOKEN'))));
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
    $url = ig_base() . "/$hid/recent_media?" . http_build_query(['user_id' => $acc, 'fields' => IG_FIELDS, 'limit' => min(IG_PAGE_SIZE, $max), 'access_token' => env('INSTAGRAM_ACCESS_TOKEN')]);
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
    $L('Instagram: ' . count($tags) . ' hashtag (' . ($bad ? "$bad gagal, " : '') . "$raw postingan mentah) → " . count($by) . ' postingan unik');
    if ($bad === count($tags)) throw new RuntimeException('Instagram: semua hashtag gagal (cek token / izin instagram_basic & Instagram Public Content Access)');
    return array_values($by);
}
/** Uji koneksi (tombol "Uji" di Pengaturan): mengembalikan [status, body, error] seperti http(). */
function ig_ping(): array {
    if (!ig_ready()) return [0, '', 'INSTAGRAM_ACCESS_TOKEN belum diisi di .env'];
    try { $id = ig_acc_checked(function ($m) {}); } catch (Throwable $e) { return [0, '', $e->getMessage()]; }
    return http('GET', ig_base() . "/$id?" . http_build_query(['fields' => 'id,username', 'access_token' => env('INSTAGRAM_ACCESS_TOKEN')] + meta_proof_params(env('INSTAGRAM_ACCESS_TOKEN'))), ['timeout' => 30]);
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
