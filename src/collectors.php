<?php
/** Item: url,title,snippet,media,published_at(ISO UTC|null),origin,province_hint */
function names(): array { return $GLOBALS['DATA']['NAMES']; }
function strip_html(string $s): string { return trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8')))); }
function iso_ts(?int $t): ?string { return $t ? gmdate(FMT, $t) : null; }

function default_feeds(): array {
    $f = [
        ['name'=>'Antara - Terkini','url'=>'https://www.antaranews.com/rss/terkini.xml','province'=>null],
        ['name'=>'Detik','url'=>'https://rss.detik.com/index.php/detikcom','province'=>null],
        ['name'=>'CNN Indonesia - Nasional','url'=>'https://www.cnnindonesia.com/nasional/rss','province'=>null],
        ['name'=>'Tempo - Nasional','url'=>'https://rss.tempo.co/nasional','province'=>null],
        ['name'=>'Republika','url'=>'https://www.republika.co.id/rss','province'=>null],
    ];
    foreach ($GLOBALS['DATA']['P'] as $p) if ($p[2]) $f[] = ['name'=>"Antara {$p[1]}", 'url'=>"https://{$p[2]}.antaranews.com/rss/terkini.xml", 'province'=>$p[1]];
    return $f;
}
function load_feeds(): array {
    $file = DATA . '/feeds.json';
    if (!is_file($file)) file_put_contents($file, json_encode(default_feeds(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return json_decode(file_get_contents($file), true) ?: [];
}
function norm_url(string $u): string {
    $p = parse_url(trim($u)); if (!$p || empty($p['host'])) return '';
    parse_str($p['query'] ?? '', $q);
    foreach ($q as $k => $_) if (preg_match('/^(utm_|fbclid|gclid)/i', (string)$k)) unset($q[$k]);
    return ($p['scheme'] ?? 'https') . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '') . (rtrim($p['path'] ?? '', '/') ?: '/') . ($q ? '?' . http_build_query($q) : '');
}
/** Kunci tautan untuk cek silang antar sumber: abaikan skema (http/https), www/m/amp, fragmen, parameter pelacak, "page=all", dan slash akhir. Artikel yang sama dari sumber berbeda = kunci sama. */
function url_key(string $u): string {
    $p = parse_url(trim($u)); if (!$p || empty($p['host'])) return '';
    $h = preg_replace('/^(www\d?|m|mobile|amp)\./', '', strtolower($p['host']));
    $path = preg_replace('~/(amp|index\.html?|index\.php|default\.aspx?)/?$~i', '', $p['path'] ?? '/'); $path = rtrim($path, '/') ?: '/';
    parse_str($p['query'] ?? '', $q);
    foreach ($q as $k => $v) if (preg_match('/^(utm_|mc_|fbclid$|gclid$|igshid$|ref$|ref_src$|amp$|output$|ocid$|_ga$|spm$|cmpid$|single$)/i', (string)$k) || ($k === 'page' && in_array((string)$v, ['all', '1'], true))) unset($q[$k]);
    ksort($q);
    return $h . $path . ($q ? '?' . http_build_query($q) : '');
}
/** Situs induk dari host (detik.com, kompas.com, bbc.co.uk-style .co.id dst.) supaya news.detik.com = www.detik.com. */
function site_of(string $host): string {
    $l = explode('.', preg_replace('/^(www\d?|m|mobile|amp)\./', '', strtolower($host)));
    $n = preg_match('/\.(co|or|go|ac|web|my|sch)\.id$/', implode('.', $l)) ? 3 : 2;
    return implode('.', array_slice($l, -$n));
}
/** Kunci dedupe sebuah item: [kunci tautan, kunci situs+judul]. Kunci kedua menangkap artikel yang sama dengan URL berbeda dari situs yang sama (mis. RSS vs NewsAPI). Kosong bila tautan tidak valid. */
function item_keys(string $url, string $title, string $media = ''): array {
    $u = norm_url($url); $uk = url_key($u); if ($uk === '') return [];
    $t = trim($title);
    if ($media !== '' && preg_match('/^(.*\S)\s+[-–|]\s+(.{2,40})$/u', $t, $m) && (str_contains(norm($m[2]), norm($media)) || str_contains(norm($media), norm($m[2])))) $t = $m[1]; // buang akhiran " - Nama Media"
    $keys = ['u:' . md5($uk)]; $nt = norm($t);
    if (mb_strlen($nt) >= 15) $keys[] = 't:' . md5(site_of((string)parse_url($u, PHP_URL_HOST)) . '|' . $nt);
    return $keys;
}
function parse_feed(string $xml, array $f): array {
    libxml_use_internal_errors(true);
    $x = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA);
    if (!$x) return [];
    $items = [];
    if (isset($x->channel->item)) foreach ($x->channel->item as $e) $items[] = [(string)$e->link, (string)$e->title, (string)$e->description, (string)($e->pubDate ?? '')];
    elseif (isset($x->entry)) foreach ($x->entry as $e) { $l = ''; foreach ($e->link as $lk) { $l = (string)$lk['href']; break; } $items[] = [$l, (string)$e->title, (string)($e->summary ?? $e->content ?? ''), (string)($e->updated ?? $e->published ?? '')]; }
    $out = [];
    foreach (array_slice($items, 0, 40) as [$link, $title, $desc, $date]) {
        $ts = $date ? strtotime($date) : false;
        $out[] = ['url'=>$link,'title'=>strip_html($title),'snippet'=>mb_substr(strip_html($desc), 0, 400),'media'=>$f['name'],
                  'published_at'=>iso_ts($ts ?: null),'origin'=>'RSS','province_hint'=>$f['province'] ?? null];
    }
    return $out;
}
function col_rss(array $s, callable $L): array {
    $feeds = load_feeds();
    $res = http_multi(array_map(fn($f) => ['url'=>$f['url'], 'timeout'=>15], $feeds));
    $out = []; $fails = [];
    foreach ($feeds as $i => $f) {
        $items = ok_status($res[$i]) ? parse_feed($res[$i][1], $f) : [];
        if (!$items) $fails[] = $f['name'] . ' (' . ($res[$i][0] ?: 'tanpa respons') . ')'; else $out = array_merge($out, $items);
    }
    $L('RSS: ' . (count($feeds) - count($fails)) . '/' . count($feeds) . ' feed berhasil' . ($fails ? ' · gagal: ' . implode('; ', array_slice($fails, 0, 8)) . (count($fails) > 8 ? ' +' . (count($fails) - 8) . ' lagi' : '') : ''));
    if ($feeds && count($fails) === count($feeds)) throw new RuntimeException('semua feed RSS gagal');
    return $out;
}
function check_feeds(): array {
    $feeds = load_feeds();
    $res = http_multi(array_map(fn($f) => ['url'=>$f['url'], 'timeout'=>12], $feeds));
    foreach ($feeds as $i => &$f) { $n = ok_status($res[$i]) ? count(parse_feed($res[$i][1], $f)) : 0; $f += ['ok'=>$n > 0, 'entries'=>$n, 'http'=>$res[$i][0] ?: ($res[$i][2] ?: 'err')]; }
    return $feeds;
}

/** ---- Sinkron daftar RSS (php cron.php feeds sync): tambah feed baru yang aktif, cari pengganti bila mati ---- */
function feed_valid(array $r, array $f): array { $n = ok_status($r) ? count(parse_feed($r[1], $f)) : 0; return [$n > 0, $n]; }
function feed_abs(string $href, string $origin, string $scheme): string {
    $href = html_entity_decode(trim($href));
    if (preg_match('~^https?://~i', $href)) return $href;
    if (str_starts_with($href, '//')) return $scheme . ':' . $href;
    return $origin . '/' . ltrim($href, '/');
}
/** Kandidat pengganti untuk feed yang mati: tautan <link rel="alternate"> di beranda situs (yang jalurnya mirip diutamakan), lalu pola umum (/feed, /rss, /rss.xml). */
function feed_candidates(string $url): array {
    $p = parse_url($url); if (!$p || empty($p['host'])) return [];
    $scheme = $p['scheme'] ?? 'https'; $origin = $scheme . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    $path = rtrim($p['path'] ?? '', '/'); $found = [];
    $r = http_multi([['url'=>$origin . '/', 'timeout'=>12]])[0];
    if (ok_status($r) && preg_match_all('/<link\b[^>]*>/i', $r[1], $m)) foreach ($m[0] as $tag) {
        if (!preg_match('~type\s*=\s*["\']application/(rss|atom)\+xml~i', $tag) || !preg_match('/href\s*=\s*["\']([^"\']+)/i', $tag, $h)) continue;
        $found[] = feed_abs($h[1], $origin, $scheme);
    }
    $toks = array_filter(preg_split('~[^a-z0-9]+~', strtolower($path)), fn($t) => strlen($t) > 2 && !in_array($t, ['rss', 'feed', 'xml', 'index'], true));
    usort($found, fn($a, $b) => count(array_filter($toks, fn($t) => stripos($b, $t) !== false)) <=> count(array_filter($toks, fn($t) => stripos($a, $t) !== false)));
    if ($toks) $found = array_values(array_filter($found, fn($u) => array_filter($toks, fn($t) => stripos($u, $t) !== false))); // feed kategori hanya boleh diganti feed yang jalurnya memuat nama kategori, bukan feed umum situs
    $pat = [];
    foreach (array_unique([$path, in_array(dirname($path), ['.', '/', '\\'], true) ? '' : dirname($path)] + ($toks ? [] : [2 => ''])) as $b) foreach (['/feed', '/feed/', '/rss', '/rss.xml', '/feed.xml'] as $x) $pat[] = $origin . $b . $x;
    $out = []; $seen = [url_key($url) => true];
    foreach (array_merge($found, $pat) as $c) { $k = url_key($c); if ($k === '' || isset($seen[$k])) continue; $seen[$k] = true; $out[] = $c; }
    return array_slice($out, 0, 10);
}
/** $cands: [{name,url,province?}]. Hasil: ['added'=>[[name,url,n,pengganti?]], 'exists'=>[nama], 'failed'=>[[name,url,alasan]]]. Tulis data/feeds.json bila $apply. */
function feeds_sync(array $cands, bool $apply, callable $L): array {
    $feeds = load_feeds(); $have = [];
    foreach ($feeds as $f) $have[url_key($f['url'])] = true;
    $todo = []; $exists = [];
    foreach ($cands as $c) {
        $name = trim((string)($c['name'] ?? '')); $url = trim((string)($c['url'] ?? ''));
        if ($name === '' || !preg_match('~^https?://~i', $url)) continue;
        $k = url_key($url); if (isset($have[$k])) { $exists[] = $name; continue; }
        $have[$k] = true; $todo[] = ['name'=>$name, 'url'=>$url, 'province'=>$c['province'] ?? null];
    }
    $res = http_multi(array_map(fn($t) => ['url'=>$t['url'], 'timeout'=>15], $todo));
    $added = []; $failed = []; $bad = []; $retry = [];
    foreach ($todo as $i => $t) if (!feed_valid($res[$i], $t)[0]) $retry[$i] = $t;
    if ($retry) { // kegagalan bisa sesaat (situs membatasi banyak permintaan sekaligus): ulangi sekali, bergantian per host
        sleep(2);
        foreach (array_chunk($retry, 4, true) as $chunk) {
            $rr = http_multi(array_map(fn($t) => ['url'=>$t['url'], 'timeout'=>15], array_values($chunk))); $k = 0;
            foreach ($chunk as $i => $t) { $res[$i] = $rr[$k++]; }
            sleep(1);
        }
    }
    foreach ($todo as $i => $t) {
        [$ok, $n] = feed_valid($res[$i], $t);
        if ($ok) { $feeds[] = $t; $added[] = [$t['name'], $t['url'], $n, false]; }
        else $bad[] = [$t, (string)($res[$i][0] ?: ($res[$i][2] ?: 'tanpa respons')) . (ok_status($res[$i]) ? ', tidak ada item terbaca' : '')];
    }
    foreach ($bad as [$t, $why]) {
        $cs = feed_candidates($t['url']); $found = null;
        if ($cs) {
            $rs = http_multi(array_map(fn($u) => ['url'=>$u, 'timeout'=>12], $cs));
            foreach ($cs as $j => $u) {
                if (isset($have[url_key($u)])) continue;
                [$ok, $n] = feed_valid($rs[$j], $t); if ($ok) { $found = [$u, $n]; break; }
            }
        }
        if ($found) { $have[url_key($found[0])] = true; $feeds[] = ['name'=>$t['name'], 'url'=>$found[0], 'province'=>$t['province']]; $added[] = [$t['name'], $found[0], $found[1], $t['url']]; }
        else $failed[] = [$t['name'], $t['url'], $why];
    }
    if ($apply && $added) {
        $file = DATA . '/feeds.json';
        if (is_file($file)) @copy($file, $file . '.bak');
        file_put_contents($file, json_encode(array_values($feeds), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }
    foreach ($added as [$nm, $u, $n, $rep]) $L(($rep ? '↻ ' : '+ ') . "$nm — $n item — $u" . ($rep ? "  (pengganti dari $rep)" : ''));
    foreach ($exists as $nm) $L("= $nm — sudah ada");
    foreach ($failed as [$nm, $u, $why]) $L("✕ $nm — gagal ($why), tidak ada pengganti aktif — $u");
    return ['added'=>$added, 'exists'=>$exists, 'failed'=>$failed];
}

/** Hapus feed dari data/feeds.json berdasarkan alamat (php cron.php feeds remove <url>). Mengembalikan jumlah yang dihapus. */
function feeds_remove(string $url): int {
    $feeds = load_feeds(); $k = url_key($url); if ($k === '') return 0;
    $keep = array_values(array_filter($feeds, fn($f) => url_key($f['url']) !== $k)); $n = count($feeds) - count($keep);
    if ($n) { $file = DATA . '/feeds.json'; @copy($file, $file . '.bak'); file_put_contents($file, json_encode($keep, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX); }
    return $n;
}

/** Parameter from/to GNews (ISO 8601 UTC) bila crawling punya periode; kosong bila tidak. */
function gnews_range(): array { $w = crawl_win(); return $w ? ['from'=>gmdate('Y-m-d\TH:i:s\Z', $w['from']), 'to'=>gmdate('Y-m-d\TH:i:s\Z', $w['to'])] : []; }
/** $part: 'base' = 3 query nasional, 'province' = 1 query per provinsi, 'auto' = base (+ provinsi bila news_per_province aktif). */
function col_news(array $s, callable $L, string $part = 'auto'): array {
    $qs = $part === 'province' ? [] : [['Indonesia berita terkini', null], ['pemerintah kebijakan Indonesia', null], ['bencana banjir gempa Indonesia', null]];
    if ($part === 'province' || ($part === 'auto' && !empty($s['news_per_province']))) foreach (names() as $n) $qs[] = ['"' . $n . '"', $n];
    $out = []; $nreq = 0; $bad = 0;
    foreach ($qs as [$qq, $hint]) {
        $nreq++;
        $url = 'https://gnews.io/api/v4/search?' . http_build_query(['q'=>$qq,'lang'=>'id','country'=>'id','max'=>10,'sortby'=>'publishedAt','apikey'=>env('GNEWS_API_KEY')] + gnews_range());
        $r = http('GET', $url);
        if (!ok_status($r)) { $bad++; $L("  GNews gagal untuk $qq (HTTP {$r[0]})"); continue; }
        foreach ((json_decode($r[1], true)['articles'] ?? []) as $a)
            $out[] = ['url'=>$a['url'] ?? '','title'=>$a['title'] ?? '','snippet'=>mb_substr($a['description'] ?? '', 0, 400),'media'=>$a['source']['name'] ?? 'News API',
                      'published_at'=>iso_ts(isset($a['publishedAt']) ? strtotime($a['publishedAt']) : null),'origin'=>'News API','province_hint'=>$hint,'hint_soft'=>$hint !== null];
        usleep(600000);
    }
    if ($nreq && $bad === $nreq) throw new RuntimeException('GNews: semua permintaan gagal (cek key / kuota)');
    return $out;
}

/** NewsAPI.org: parameter language TIDAK mendukung bahasa Indonesia, jadi dipakai country=id (headline) dan domains= (media Indonesia). */
const NEWSAPI_DOMAINS = 'detik.com,kompas.com,cnnindonesia.com,tempo.co,antaranews.com,republika.co.id,liputan6.com,tribunnews.com,kumparan.com,okezone.com,suara.com,sindonews.com,bisnis.com,kontan.co.id,jawapos.com,mediaindonesia.com,merdeka.com,cnbcindonesia.com,idntimes.com';
function col_newsapi(array $s, callable $L): array {
    $w = crawl_win(); // dengan periode: top-headlines (tanpa parameter tanggal) dilewati; everything memakai from/to periode
    $reqs = $w ? [] : ['top-headlines'=>'https://newsapi.org/v2/top-headlines?' . http_build_query(['country'=>'id','pageSize'=>100])];
    $reqs['everything'] = 'https://newsapi.org/v2/everything?' . http_build_query(['domains'=>NEWSAPI_DOMAINS,'from'=>gmdate('Y-m-d\TH:i:s', $w ? $w['from'] : time() - $s['max_age_hours'] * 3600)] + ($w ? ['to'=>gmdate('Y-m-d\TH:i:s', $w['to'])] : []) + ['sortBy'=>'publishedAt','pageSize'=>100]);
    $res = http_multi(array_map(fn($u) => ['url'=>$u, 'headers'=>['X-Api-Key: ' . env('NEWSAPI_KEY')]], array_values($reqs)));
    $out = []; $bad = 0;
    foreach (array_keys($reqs) as $i => $name) {
        $j = json_decode($res[$i][1], true) ?: [];
        if (!ok_status($res[$i]) || ($j['status'] ?? '') !== 'ok') { $bad++; $L("  NewsAPI.org $name gagal (HTTP {$res[$i][0]}" . (!empty($j['code']) ? ": {$j['code']}" : '') . (!empty($j['message']) ? ' - ' . mb_substr((string)$j['message'], 0, 100) : '') . ')'); continue; }
        foreach ($j['articles'] ?? [] as $a) {
            if (($a['title'] ?? '') === '[Removed]') continue;
            $out[] = ['url'=>$a['url'] ?? '','title'=>$a['title'] ?? '','snippet'=>mb_substr((string)($a['description'] ?? ''), 0, 400),'media'=>$a['source']['name'] ?? 'NewsAPI.org',
                      'published_at'=>iso_ts(isset($a['publishedAt']) ? strtotime($a['publishedAt']) : null),'origin'=>'NewsAPI.org','province_hint'=>null];
        }
    }
    if ($bad === count($reqs)) throw new RuntimeException('NewsAPI.org: semua permintaan gagal (cek key / kuota)');
    return $out;
}

const TRENDS_PER_GEO = 10; // tren teratas (volume) per wilayah yang diambil berita rujukannya; 1 panggilan SerpApi per tren
/** $part: 'base' = tren nasional, 'province' = tren per provinsi, 'auto' = nasional (+ provinsi bila trends_per_province aktif). */
function col_trends(array $s, callable $L, string $part = 'auto'): array {
    $geos = $part === 'province' ? [] : [['ID', 'Nasional']];
    if ($part === 'province' || ($part === 'auto' && !empty($s['trends_per_province']))) foreach ($GLOBALS['DATA']['ISO'] as $n => $c) $geos[] = ["ID-$c", $n];
    $out = []; $noNews = 0; $bad = 0;
    foreach ($geos as [$geo, $hint]) {
        $r = http('GET', 'https://serpapi.com/search.json?' . http_build_query(['engine'=>'google_trends_trending_now','geo'=>$geo,'hl'=>'id','api_key'=>env('SERPAPI_KEY')]));
        if (!ok_status($r)) { $bad++; $L("  Trends gagal $geo (HTTP {$r[0]})"); continue; }
        $ts = array_values(array_filter(json_decode($r[1], true)['trending_searches'] ?? [], fn($t) => !empty($t['query']) && !empty($t['news_page_token'])));
        usort($ts, fn($a, $b) => ($b['search_volume'] ?? 0) <=> ($a['search_volume'] ?? 0));
        $ts = array_slice($ts, 0, TRENDS_PER_GEO);
        if (!$ts) continue;
        $res = http_multi(array_map(fn($t) => ['url'=>'https://serpapi.com/search.json?' . http_build_query(['engine'=>'google_trends_news','page_token'=>$t['news_page_token'],'api_key'=>env('SERPAPI_KEY')]), 'timeout'=>30], $ts));
        foreach ($ts as $i => $t) {
            $inc = $t['increase_percentage'] ?? null; $vol = $t['search_volume'] ?? null; $found = 0;
            foreach ((ok_status($res[$i]) ? (json_decode($res[$i][1], true)['news'] ?? []) : []) as $a) {
                $u = (string)($a['link'] ?? ''); // sumber harus tautan berita asli, bukan halaman Google Trends
                if (!str_starts_with($u, 'http') || str_contains($u, 'trends.google.')) continue;
                $ts2 = !empty($a['date']) ? strtotime((string)$a['date']) : false;
                $out[] = ['url'=>$u,'title'=>(string)($a['title'] ?? ''),'snippet'=>"Tren pencarian \"{$t['query']}\" ($geo): volume " . ($vol ?? '?') . ', naik ' . ($inc ?? '?') . '%',
                          'media'=>(string)($a['source'] ?? 'Google Trends'),'published_at'=>iso_ts($ts2 ?: null),'origin'=>'Google Trends','province_hint'=>$hint,
                          'cluster'=>$t['query'],'cluster_fixed'=>true,'trend_boost'=>is_numeric($inc) ? min(100, intdiv((int)$inc, 10)) : 20];
                $found++;
            }
            if (!$found) $noNews++;
        }
    }
    if ($noNews) $L("  Trends: $noNews tren dilewati (tidak ada tautan berita)");
    if ($geos && $bad === count($geos)) throw new RuntimeException('Google Trends: semua permintaan gagal (cek key / kuota SerpApi)');
    return $out;
}

function article_text(string $url, int $limit = 4000): string {
    if (env('FIRECRAWL_API_KEY')) {
        $r = http('POST', 'https://api.firecrawl.dev/v1/scrape', ['headers'=>['Authorization: Bearer ' . env('FIRECRAWL_API_KEY')],'json'=>['url'=>$url,'formats'=>['markdown'],'onlyMainContent'=>true],'timeout'=>60]);
        return ok_status($r) ? mb_substr(json_decode($r[1], true)['data']['markdown'] ?? '', 0, $limit) : '';
    }
    $r = http('GET', $url);
    if (!ok_status($r)) return '';
    $h = preg_replace('~<(script|style|nav|footer|header|aside)\b[^>]*>.*?</\1>~is', ' ', $r[1]);
    return mb_substr(strip_html($h), 0, $limit);
}
