<?php
/** PENCARIAN MEDIA SOSIAL berdasarkan hashtag / kata kunci yang diketik di kolom pencarian (halaman Sumber Data > Media Sosial).
 *  Input dipisah dengan koma / baris baru:  "#banjir, #jakarta, kenaikan harga beras"
 *    - "#kata"            → hashtag (Instagram: ig_hashtag_search + recent_media; platform lain: AI web search)
 *    - "kata atau frasa"  → kata kunci. Instagram Graph API TIDAK punya pencarian teks bebas, jadi kata kunci diubah jadi hashtag
 *                           gabungan ("harga beras" → #hargaberas). Untuk Facebook / Threads / TikTok / X, kata kunci dicari lewat AI web search.
 *  Periode (crawl_win) ikut diterapkan: Instagram memfilter timestamp; AI web search diminta hanya postingan pada rentang itu. */
const SEARCH_MAX_TAGS = 5, SEARCH_MAX_KW = 5;
const IG_TAG_QUOTA = 30; // batas Meta: hashtag unik per akun per 7 hari

/** Pecah input pengguna → ['tags' => [hashtag tanpa #], 'keywords' => [frasa]]. */
function parse_terms(string $raw): array {
    $tags = []; $kws = [];
    foreach (preg_split('/[,;\n]+/u', $raw) as $seg) {
        $seg = trim($seg); if ($seg === '') continue;
        if (preg_match_all('/#([\p{L}\p{N}_]+)/u', $seg, $m)) {
            foreach ($m[1] as $t) { $t = ig_tag($t); if ($t !== '') $tags[] = $t; }
            $seg = trim(preg_replace('/#[\p{L}\p{N}_]+/u', ' ', $seg));
        }
        $seg = trim(preg_replace('/\s+/u', ' ', $seg));
        if (mb_strlen($seg) >= 2) $kws[] = mb_substr($seg, 0, 80);
    }
    return ['tags' => array_slice(array_values(array_unique($tags)), 0, SEARCH_MAX_TAGS), 'keywords' => array_slice(array_values(array_unique(array_map('mb_strtolower', $kws))), 0, SEARCH_MAX_KW)];
}
function terms_label(array $t): string { return implode(', ', array_merge(array_map(fn($x) => "#$x", $t['tags']), $t['keywords'])); }
/** Hashtag Instagram yang dicari: hashtag eksplisit + hashtag turunan dari kata kunci (maks. 3 kata, spasi dibuang). */
function ig_search_tags(array $t): array {
    $o = $t['tags'];
    foreach ($t['keywords'] as $k) if (count(preg_split('/\s+/u', $k)) <= 3) { $g = ig_tag($k); if ($g !== '') $o[] = $g; }
    return array_values(array_unique($o));
}
/** Hashtag yang sudah dicari 7 hari terakhir (dipakai untuk memantau kuota 30 hashtag Meta). */
function ig_quota_used(): int { ig_schema(); return (int)one('SELECT COUNT(*) n FROM ig_hashtags WHERE found_at>=?', [cutoff('-7 day')])['n']; }

/** Instagram: postingan terbaru dari hashtag hasil pencarian (hanya yang berada dalam periode crawling). */
function col_instagram_query(array $terms, callable $L): array {
    ig_schema(); $tags = ig_search_tags($terms);
    if (!$tags) { $L('  Instagram: tidak ada hashtag untuk dicari'); return []; }
    $acc = ig_acc_checked($L); $by = []; $bad = 0; $raw = 0; $quota = ig_quota_used();
    $L("  Instagram: kuota hashtag Meta terpakai $quota/" . IG_TAG_QUOTA . ' (7 hari terakhir); recent_media hanya memuat 24 jam terakhir');
    foreach ($tags as $tag) {
        try {
            if (!one('SELECT hid FROM ig_hashtags WHERE name=?', [$tag]) && $quota >= IG_TAG_QUOTA) { $bad++; $L("  Instagram #$tag dilewati: kuota 30 hashtag/7 hari habis (hashtag baru ditolak Meta)"); continue; }
            $hid = ig_hashtag_id($tag, $acc);
            if ($hid === null) { $L("  Instagram #$tag: hashtag tidak ditemukan"); continue; }
            $posts = ig_recent($hid, $acc, IG_POSTS_PER_TAG, $st);
        } catch (Throwable $e) {
            $bad++; $L("  Instagram #$tag gagal: " . mb_substr($e->getMessage(), 0, 180));
            if ($e->getCode() === 190) throw new RuntimeException('Instagram: token tidak valid/kedaluwarsa (kode 190), buat access token baru');
            continue;
        }
        $raw += count($posts); $n = 0;
        foreach ($posts as $p) {
            $it = ig_item($p, $tag); if (!$it) continue;
            $uk = url_key(norm_url($it['url'])); if ($uk === '' || isset($by[$uk])) continue;
            $by[$uk] = $it; $n++;
        }
        $L("  Instagram #$tag: {$st['raw']} postingan diambil" . ($st['outside'] ? ", {$st['outside']} di luar periode" : '') . " → $n dipakai");
    }
    if ($bad === count($tags)) throw new RuntimeException('Instagram: semua hashtag gagal (cek token / izin instagram_basic & Instagram Public Content Access)');
    return array_values($by);
}

/** Semua platform: AI web search untuk hashtag / kata kunci pada periode tertentu. Hanya postingan publik yang terindeks mesin pencari. */
function col_social_query(array $terms, ?array $win, callable $L): array {
    $periode = $win ? "yang DIPOSTING antara {$win['from_d']} dan {$win['to_d']} (WIB), jangan sertakan di luar rentang itu" : 'yang diposting dalam 7 hari terakhir';
    $prompt = 'Gunakan web search untuk mencari postingan media sosial PUBLIK di Indonesia (X/x.com, Instagram, Facebook, Threads, TikTok) yang memuat atau membahas: ' . terms_label($terms) . ". Hanya postingan $periode. "
        . 'Beri sampai 20 postingan, usahakan beragam platform dan provinsi. Hanya sertakan postingan dengan URL nyata yang kamu temukan (jangan mengarang URL) dan tanggal posting YYYY-MM-DD. '
        . 'Balas HANYA JSON: {"items":[{"title":"ringkasan isi postingan dalam 1 kalimat","url":"","platform":"X|Instagram|Facebook|Threads|TikTok","account":"@akun","province":"nama provinsi atau Nasional","published":"YYYY-MM-DD","snippet":"konteks 1 kalimat"}]}';
    return web_collect($prompt, ['x.com', 'twitter.com', 'instagram.com', 'facebook.com', 'threads.net', 'threads.com', 'tiktok.com'], true, 'X', $L);
}

/** Antrian khusus pencarian: bentuk sama dengan crawl_queue. Pencarian eksplisit tidak mengikuti toggle sumber di Pengaturan (selama key tersedia) dan tidak memakai jeda kuota. */
function social_search_queue(array $terms, ?array $win, callable $L): array {
    $noai = 'OPENAI_API_KEY/GEMINI_API_KEY kosong';
    return [
        ['igq', 'Instagram: pencarian hashtag/kata kunci', true, ig_ready(), 'INSTAGRAM_ACCESS_TOKEN kosong', 0, fn() => col_instagram_query($terms, $L), 'social', true], // Meta: recent_media hanya 24 jam terakhir
        ['aiq', 'Media sosial via AI web search: pencarian', true, ai_has_key(), $noai, 0, fn() => col_social_query($terms, $win, $L), 'social', false],
    ];
}

/** ===== DAFTAR DEFAULT (tombol "Jalankan crawling · online + sosial" di Overview) =====
 *  Seluruh provinsi + kota Indonesia, dalam bentuk kata kunci (nama wilayah) dan hashtag (#namawilayah). Pisahkan dengan koma; yang diawali # = hashtag.
 *  Hanya dipakai dari tombol Overview. Pencarian manual di Sumber Data > Media Sosial memakai isian pengguna (wajib), bukan daftar ini. */
const DEFAULT_SOCIAL_RAW = <<<'TXT'
Aceh, Banda Aceh, Sabang, Lhokseumawe, Langsa, Subulussalam, Sumatera Utara, Medan, Binjai, Pematangsiantar, Tanjungbalai, Tebing Tinggi, Padang Sidempuan, Gunungsitoli, Sumatera Barat, Padang, Bukittinggi, Padang Panjang, Payakumbuh, Sawahlunto, Solok, Pariaman, Riau, Pekanbaru, Dumai, Kepulauan Riau, Tanjungpinang, Batam, Jambi, Sungai Penuh, Sumatera Selatan, Palembang, Lubuklinggau, Pagar Alam, Prabumulih, Bengkulu, Kepulauan Bangka Belitung, Pangkalpinang, Lampung, Bandar Lampung, Metro, DKI Jakarta, Jakarta, Jakarta Pusat, Jakarta Utara, Jakarta Barat, Jakarta Selatan, Jakarta Timur, Jawa Barat, Bandung, Bogor, Depok, Bekasi, Cimahi, Sukabumi, Tasikmalaya, Cirebon, Banjar, Banten, Serang, Cilegon, Tangerang, Tangerang Selatan, Jawa Tengah, Semarang, Surakarta, Salatiga, Pekalongan, Tegal, Magelang, Daerah Istimewa Yogyakarta, Yogyakarta, Jawa Timur, Surabaya, Malang, Madiun, Kediri, Blitar, Mojokerto, Pasuruan, Probolinggo, Batu, Bali, Denpasar, Nusa Tenggara Barat, Mataram, Bima, Nusa Tenggara Timur, Kupang, Kalimantan Barat, Pontianak, Singkawang, Kalimantan Tengah, Palangka Raya, Kalimantan Selatan, Banjarmasin, Banjarbaru, Kalimantan Timur, Samarinda, Balikpapan, Bontang, Kalimantan Utara, Tanjung Selor, Tarakan, Gorontalo, Sulawesi Utara, Manado, Bitung, Tomohon, Kotamobagu, Sulawesi Tengah, Palu, Sulawesi Barat, Mamuju, Sulawesi Selatan, Makassar, Parepare, Palopo, Sulawesi Tenggara, Kendari, Bau-Bau, Maluku, Ambon, Tual, Maluku Utara, Sofifi, Ternate, Tidore Kepulauan, Papua, Jayapura, Papua Barat, Manokwari, Papua Selatan, Merauke, Papua Tengah, Nabire, Papua Pegunungan, Wamena, Papua Barat Daya, Sorong, #aceh, #bandaaceh, #sabang, #lhokseumawe, #langsa, #subulussalam, #sumaterautara, #medan, #binjai, #pematangsiantar, #tanjungbalai, #tebingtinggi, #padangsidempuan, #gunungsitoli, #sumaterabarat, #padang, #bukittinggi, #padangpanjang, #payakumbuh, #sawahlunto, #solok, #pariaman, #riau, #pekanbaru, #dumai, #kepulauanriau, #tanjungpinang, #batam, #jambi, #sungaipenuh, #sumateraselatan, #palembang, #lubuklinggau, #pagaralam, #prabumulih, #bengkulu, #kepulauanbangkabelitung, #pangkalpinang, #lampung, #bandarlampung, #metro, #dkijakarta, #jakarta, #jakartapusat, #jakartautara, #jakartabarat, #jakartaselatan, #jakartatimur, #jawabarat, #bandung, #bogor, #depok, #bekasi, #cimahi, #sukabumi, #tasikmalaya, #cirebon, #banjar, #banten, #serang, #cilegon, #tangerang, #tangerangselatan, #jawatengah, #semarang, #surakarta, #salatiga, #pekalongan, #tegal, #magelang, #daerahistimewayogyakarta, #yogyakarta, #jawatimur, #surabaya, #malang, #madiun, #kediri, #blitar, #mojokerto, #pasuruan, #probolinggo, #batu, #bali, #denpasar, #nusatenggarabarat, #mataram, #bima, #nusatenggaratimur, #kupang, #kalimantanbarat, #pontianak, #singkawang, #kalimantantengah, #palangkaraya, #kalimantanselatan, #banjarmasin, #banjarbaru, #kalimantantimur, #samarinda, #balikpapan, #bontang, #kalimantanutara, #tanjungselor, #tarakan, #gorontalo, #sulawesiutara, #manado, #bitung, #tomohon, #kotamobagu, #sulawesitengah, #palu, #sulawesibarat, #mamuju, #sulawesiselatan, #makassar, #parepare, #palopo, #sulawesitenggara, #kendari, #baubau, #maluku, #ambon, #tual, #malukuutara, #sofifi, #ternate, #tidorekepulauan, #papua, #jayapura, #papuabarat, #manokwari, #papuaselatan, #merauke, #papuatengah, #nabire, #papuapegunungan, #wamena, #papuabaratdaya, #sorong
TXT;
const DEFAULT_AI_CHUNK = 20;   // jumlah wilayah (+ hashtag-nya) per satu pencarian AI web search; 140 wilayah → 7 pencarian per crawling
const DEFAULT_IG_PER_RUN = 10; // hashtag Instagram per crawling; dicari bergiliran (kursor) karena Meta hanya mengizinkan 30 hashtag unik per 7 hari

/** ['tags' => [tanpa #], 'keywords' => [nama wilayah]] dari DEFAULT_SOCIAL_RAW, tanpa batas SEARCH_MAX_* (itu hanya untuk isian manual). */
function default_social_terms(): array {
    static $c = null; if ($c !== null) return $c;
    $tags = []; $kws = [];
    foreach (explode(',', DEFAULT_SOCIAL_RAW) as $seg) {
        $seg = trim(preg_replace('/\s+/u', ' ', $seg)); if ($seg === '') continue;
        if ($seg[0] === '#') { $t = ig_tag($seg); if ($t !== '') $tags[] = $t; } else $kws[] = $seg;
    }
    return $c = ['tags' => array_values(array_unique($tags)), 'keywords' => array_values(array_unique($kws))];
}
/** Pecah daftar default jadi kelompok kecil (tiap kelompok = satu pencarian AI), supaya prompt tidak membengkak. */
function default_social_chunks(): array {
    $t = default_social_terms(); $nk = count($t['keywords']); if (!$nk) return [];
    $n = max(1, (int)ceil($nk / DEFAULT_AI_CHUNK));
    $k = array_chunk($t['keywords'], (int)ceil($nk / $n)); $g = $t['tags'] ? array_chunk($t['tags'], (int)ceil(count($t['tags']) / $n)) : [];
    $o = []; foreach ($k as $i => $kw) $o[] = ['keywords' => $kw, 'tags' => $g[$i] ?? []];
    return $o;
}
/** Instagram: DEFAULT_IG_PER_RUN hashtag default per crawling, bergiliran. Hashtag yang sudah dikenal (cache ig_hashtags) tidak memakai kuota Meta; hashtag baru hanya diambil selama kuota 7 hari masih ada. */
function col_instagram_default(callable $L): array {
    ig_schema(); $all = default_social_terms()['tags']; $n = count($all); if (!$n) return [];
    $cur = (int)(one("SELECT last_n FROM crawl_state WHERE step='ig_default_cursor'")['last_n'] ?? 0) % $n;
    $quota = ig_quota_used(); $pick = []; $new = 0; $adv = 0; // adv = berapa hashtag sampai pilihan terakhir; kursor maju sejauh itu saja (bukan sampai ujung daftar), supaya giliran tidak balik ke awal saat kuota habis
    for ($i = 0; $i < $n && count($pick) < DEFAULT_IG_PER_RUN; $i++) {
        $tag = $all[($cur + $i) % $n];
        if (one('SELECT hid FROM ig_hashtags WHERE name=?', [$tag])) { $pick[] = $tag; $adv = $i + 1; }
        elseif ($quota + $new < IG_TAG_QUOTA) { $pick[] = $tag; $new++; $adv = $i + 1; }
    }
    if ($pick) x("INSERT INTO crawl_state(step,last_ok,last_n) VALUES('ig_default_cursor',?,?) ON CONFLICT(step) DO UPDATE SET last_ok=excluded.last_ok,last_n=excluded.last_n", [now_utc(), ($cur + $adv) % $n]);
    if (!$pick) { $L("  Instagram: kuota hashtag Meta ($quota/" . IG_TAG_QUOTA . ' per 7 hari) habis; tidak ada hashtag default baru yang bisa dicari sekarang'); return []; }
    $L('  Instagram: ' . count($pick) . " dari $n hashtag default dicari kali ini (bergiliran): #" . implode(' #', $pick));
    return col_instagram_query(['tags' => $pick, 'keywords' => []], $L);
}
/** Semua platform: AI web search per kelompok wilayah dari daftar default. Satu kelompok gagal tidak menghentikan yang lain. */
function col_social_default(?array $win, callable $L): array {
    $chunks = default_social_chunks(); if (!$chunks) return [];
    $periode = $win ? "yang DIPOSTING antara {$win['from_d']} dan {$win['to_d']} (WIB), jangan sertakan di luar rentang itu" : 'yang diposting dalam 7 hari terakhir';
    $by = []; $fail = 0;
    foreach ($chunks as $i => $c) {
        $L('  AI web search wilayah ' . ($i + 1) . '/' . count($chunks) . ': ' . implode(', ', array_slice($c['keywords'], 0, 4)) . ', …');
        $prompt = 'Gunakan web search untuk mencari postingan media sosial PUBLIK di Indonesia (X/x.com, Instagram, Facebook, Threads, TikTok) yang membahas isu publik atau berita yang sedang ramai di wilayah berikut (nama wilayah atau hashtag-nya): ' . terms_label($c) . ". Hanya postingan $periode. "
            . 'Beri sampai 20 postingan, usahakan beragam platform dan wilayah. Hanya sertakan postingan dengan URL nyata yang kamu temukan (jangan mengarang URL) dan tanggal posting YYYY-MM-DD. '
            . 'Balas HANYA JSON: {"items":[{"title":"ringkasan isi postingan dalam 1 kalimat","url":"","platform":"X|Instagram|Facebook|Threads|TikTok","account":"@akun","province":"nama provinsi atau Nasional","published":"YYYY-MM-DD","snippet":"konteks 1 kalimat"}]}';
        try { $r = web_collect($prompt, ['x.com', 'twitter.com', 'instagram.com', 'facebook.com', 'threads.net', 'threads.com', 'tiktok.com'], true, 'X', $L); }
        catch (Throwable $e) { $fail++; $L('  kelompok ' . ($i + 1) . ' gagal: ' . mb_substr($e->getMessage(), 0, 140)); continue; }
        foreach ($r as $it) { $uk = url_key(norm_url((string)($it['url'] ?? ''))); if ($uk === '' || isset($by[$uk])) continue; $by[$uk] = $it; }
    }
    if ($fail === count($chunks)) throw new RuntimeException('AI web search gagal untuk semua kelompok wilayah');
    return array_values($by);
}
/** Antrian sosial untuk Overview: menggantikan pencarian sosial umum ("viral hari ini") dengan daftar default wilayah. Mengikuti toggle sumber di Pengaturan. */
function default_social_queue(array $s, ?array $win, callable $L): array {
    return [
        ['igdef', 'Instagram: hashtag default wilayah (bergiliran)', $s['src_instagram'] ?? true, ig_ready(), 'INSTAGRAM_ACCESS_TOKEN kosong', 0, fn() => col_instagram_default($L), 'social', true],
        ['aidef', 'Media sosial via AI web search: kata kunci default wilayah', $s['src_social'], ai_has_key(), 'OPENAI_API_KEY/GEMINI_API_KEY kosong', 0, fn() => col_social_default($win, $L), 'social', false],
    ];
}
