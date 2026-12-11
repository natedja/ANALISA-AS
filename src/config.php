<?php
declare(strict_types=1);
define('ROOT', dirname(__DIR__));
define('DATA', ROOT . '/data');
date_default_timezone_set('Asia/Jakarta');
const SOCIAL = ['Facebook', 'Instagram', 'Threads', 'TikTok', 'X', 'YouTube']; // nilai kolom sources.origin untuk media sosial
@mkdir(DATA, 0775, true);
$GLOBALS['DATA'] = require __DIR__ . '/data.php';

function env(string $k, string $d = ''): string {
    static $e = null;
    if ($e === null) {
        $e = [];
        $f = ROOT . '/.env';
        if (is_file($f)) foreach (file($f, FILE_IGNORE_NEW_LINES) as $l) {
            $l = trim($l);
            if ($l === '' || $l[0] === '#' || !str_contains($l, '=')) continue;
            [$kk, $v] = explode('=', $l, 2);
            $v = trim($v);
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) $v = substr($v, 1, -1);
            else $v = trim(preg_replace('/\s+#.*$/', '', $v));
            $e[trim($kk)] = $v;
        }
    }
    $v = $e[$k] ?? getenv($k);
    return ($v !== false && $v !== null && trim((string)$v) !== '') ? trim((string)$v) : $d;
}
function openai_base(): string { return rtrim(env('OPENAI_BASE_URL', 'https://api.openai.com/v1'), '/'); }
function news_provider(): string { return env('GNEWS_API_KEY') ? 'gnews' : ''; }
function connections(): array {
    $n = news_provider();
    return [
        ['id'=>'openai','label'=>'OpenAI API','note'=>'Klasifikasi, pengelompokan, ringkasan, GPT web search','vars'=>'OPENAI_API_KEY','ok'=>env('OPENAI_API_KEY')!==''],
        ['id'=>'gemini','label'=>'Gemini (Google AI Studio)','note'=>'Alternatif OpenAI: klasifikasi, ringkasan, Google Search. Pilih lewat AI_PROVIDER','vars'=>'GEMINI_API_KEY','ok'=>env('GEMINI_API_KEY')!==''],
        ['id'=>'news','label'=>'GNews','note'=>'Pencarian berita Indonesia','vars'=>'GNEWS_API_KEY','ok'=>$n!==''],
        ['id'=>'newsapi','label'=>'NewsAPI.org','note'=>'Headline Indonesia + artikel media Indonesia pilihan','vars'=>'NEWSAPI_KEY','ok'=>env('NEWSAPI_KEY')!==''],
        ['id'=>'serpapi','label'=>'SerpApi (Google Trends)','note'=>'Tren pencarian nasional / per provinsi','vars'=>'SERPAPI_KEY','ok'=>env('SERPAPI_KEY')!==''],
        ['id'=>'instagram','label'=>'Instagram Graph API','note'=>'Crawling hashtag project (token Instagram/Facebook Login; bukan token Threads)','vars'=>'INSTAGRAM_ACCESS_TOKEN','ok'=>env('INSTAGRAM_ACCESS_TOKEN')!==''],
        ['id'=>'facebook','label'=>'Facebook Graph API (Halaman)','note'=>'Postingan + komentar Halaman terdaftar per project (project.json → facebook.pages). Halaman publik orang lain butuh Page Public Content Access','vars'=>'FACEBOOK_ACCESS_TOKEN (cadangan: INSTAGRAM_ACCESS_TOKEN)','ok'=>env('FACEBOOK_ACCESS_TOKEN')!==''||env('INSTAGRAM_ACCESS_TOKEN')!==''],
        ['id'=>'threads','label'=>'Threads API','note'=>'Pencarian postingan + balasan Threads (token Threads, bukan token Instagram; kuota ± 500 kueri/7 hari)','vars'=>'THREADS_ACCESS_TOKEN','ok'=>env('THREADS_ACCESS_TOKEN')!==''],
        ['id'=>'youtube','label'=>'YouTube Data API v3','note'=>'Crawling video + komentar YouTube untuk project (kuota 10.000 unit/hari)','vars'=>'YOUTUBE_API_KEY','ok'=>env('YOUTUBE_API_KEY')!==''],
        ['id'=>'firecrawl','label'=>'Firecrawl','note'=>'Ekstraksi teks artikel (tanpa key: scraper sederhana)','vars'=>'FIRECRAWL_API_KEY','ok'=>env('FIRECRAWL_API_KEY')!==''],
        ['id'=>'telegram','label'=>'Telegram','note'=>'Kirim laporan ke chat/grup','vars'=>'TELEGRAM_BOT_TOKEN + TELEGRAM_CHAT_ID','ok'=>env('TELEGRAM_BOT_TOKEN')!==''&&env('TELEGRAM_CHAT_ID')!==''],
        ['id'=>'webhook','label'=>'Webhook','note'=>'POST JSON laporan (WhatsApp gateway, n8n, dsb.)','vars'=>'REPORT_WEBHOOK_URL','ok'=>env('REPORT_WEBHOOK_URL')!==''],
        ['id'=>'ingstudio','label'=>'ING Studio Ai','note'=>'Tombol "Send proses": kirim ringkasan isu ke Buat Konten Baru','vars'=>'ING_STUDIO_URL + ING_STUDIO_TOKEN','ok'=>function_exists('ing_ready') ? ing_ready() : (env('ING_STUDIO_URL')!=='' && env('ING_STUDIO_TOKEN')!=='')],
        ['id'=>'rss','label'=>'RSS media','note'=>'Tanpa API key; daftar di data/feeds.json','vars'=>'-','ok'=>true],
        ['id'=>'database','label'=>'Database','note'=>'SQLite (data/analisaas.db)','vars'=>'-','ok'=>true],
    ];
}

/** Variabel .env yang boleh diubah dari halaman Pengaturan. secret = nilai tidak pernah dikirim balik ke browser. */
const ENV_MANAGED = [
    'AI_PROVIDER'=>['secret'=>false,'group'=>'ai'], 'GEMINI_API_KEY'=>['secret'=>true,'group'=>'ai'], 'OPENAI_API_KEY'=>['secret'=>true,'group'=>'ai'],
    'GEMINI_MODEL_FAST'=>['secret'=>false,'group'=>'ai'], 'GEMINI_MODEL_SUMMARY'=>['secret'=>false,'group'=>'ai'], 'GEMINI_MODEL_SEARCH'=>['secret'=>false,'group'=>'ai'],
    'OPENAI_MODEL_FAST'=>['secret'=>false,'group'=>'ai'], 'OPENAI_MODEL_SUMMARY'=>['secret'=>false,'group'=>'ai'], 'OPENAI_MODEL_SEARCH'=>['secret'=>false,'group'=>'ai'],
    'GNEWS_API_KEY'=>['secret'=>true,'group'=>'news'], 'NEWSAPI_KEY'=>['secret'=>true,'group'=>'news'], 'SERPAPI_KEY'=>['secret'=>true,'group'=>'news'], 'FIRECRAWL_API_KEY'=>['secret'=>true,'group'=>'news'], 'YOUTUBE_API_KEY'=>['secret'=>true,'group'=>'news'], 'THREADS_ACCESS_TOKEN'=>['secret'=>true,'group'=>'news'], 'FACEBOOK_ACCESS_TOKEN'=>['secret'=>true,'group'=>'news'], 'META_APP_ID'=>['secret'=>false,'group'=>'news'], 'META_APP_SECRET'=>['secret'=>true,'group'=>'news'], 'INSTAGRAM_ACCESS_TOKEN'=>['secret'=>true,'group'=>'news'], 'INSTAGRAM_ACCOUNT_ID'=>['secret'=>false,'group'=>'news'],
    'THREADS_USE_API'=>['secret'=>false,'group'=>'crawl'], 'FACEBOOK_USE_API'=>['secret'=>false,'group'=>'crawl'], 'SOCIAL_SCROLLS'=>['secret'=>false,'group'=>'crawl'], 'SOCIAL_SCROLL_WAIT_MS'=>['secret'=>false,'group'=>'crawl'], 'SOCIAL_SCROLL_PX'=>['secret'=>false,'group'=>'crawl'], 'SOCIAL_COMMENT_SCROLLS'=>['secret'=>false,'group'=>'crawl'],
    'TELEGRAM_BOT_TOKEN'=>['secret'=>true,'group'=>'notif'], 'TELEGRAM_CHAT_ID'=>['secret'=>false,'group'=>'notif'], 'REPORT_WEBHOOK_URL'=>['secret'=>true,'group'=>'notif'],
];
/** Tulis/ubah variabel di file .env (komentar & baris lain dipertahankan). Nilai kosong = baris dikosongkan. */
function env_write(array $kv): void {
    $f = ROOT . '/.env';
    if (!is_file($f) && !@touch($f)) throw new RuntimeException('File .env tidak bisa dibuat (cek izin folder aplikasi)');
    if (!is_writable($f)) throw new RuntimeException('File .env tidak bisa ditulis (cek izin file)');
    $fh = fopen($f, 'c+'); if (!$fh) throw new RuntimeException('File .env tidak bisa dibuka');
    flock($fh, LOCK_EX);
    $lines = preg_split('/\R/', rtrim((string)stream_get_contents($fh), "\r\n")); if ($lines === [''] ) $lines = [];
    foreach ($kv as $k => $v) {
        if (!isset(ENV_MANAGED[$k])) continue;
        $v = trim((string)$v);
        if (preg_match('/[\r\n"\']/', $v)) throw new RuntimeException("Nilai $k mengandung karakter tidak valid");
        $new = $k . '=' . (preg_match('/[\s#]/', $v) ? '"' . $v . '"' : $v); $hit = false;
        foreach ($lines as $i => $l) if (preg_match('/^\s*' . preg_quote($k, '/') . '\s*=/', $l)) { $lines[$i] = $new; $hit = true; break; }
        if (!$hit) $lines[] = $new;
    }
    ftruncate($fh, 0); rewind($fh); fwrite($fh, implode("\n", $lines) . "\n"); fflush($fh); flock($fh, LOCK_UN); fclose($fh);
    @chmod($f, 0600);
}
function env_status(): array {
    $o = [];
    foreach (ENV_MANAGED as $k => $m) { $v = env($k); $o[$k] = ['secret'=>$m['secret'], 'group'=>$m['group'], 'set'=>$v !== '', 'value'=>$m['secret'] ? '' : $v, 'preview'=>$m['secret'] && $v !== '' ? '••••' . (strlen($v) > 8 ? substr($v, -4) : '') : '']; }
    return $o;
}

/** Hanya tautan konten (berita, blog, postingan sosial) yang boleh jadi sumber. Halaman Google Trends / hasil pencarian Google / redirect grounding Google ditolak. */
const BAD_LINK_SQL = "lower(url) LIKE '%trends.google.%' OR lower(url) LIKE '%google.%/trends%' OR lower(url) LIKE '%vertexaisearch.cloud.google.com%' OR lower(url) LIKE '%google.%/search?%' OR lower(url) LIKE '%google.%/search/%'";
function is_content_link(string $u): bool {
    $p = parse_url(trim($u)); $h = strtolower($p['host'] ?? ''); $path = strtolower($p['path'] ?? '/');
    if (!in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || $h === '') return false;
    if (str_starts_with($h, 'trends.google.') || $h === 'vertexaisearch.cloud.google.com') return false;
    if (preg_match('/(^|\.)google\.[a-z.]+$/', $h) && (str_starts_with($path, '/trends') || str_starts_with($path, '/search'))) return false;
    return true;
}
