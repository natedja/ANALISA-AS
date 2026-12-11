<?php
// Tes fitur: YouTube API v3 (HTTP palsu), hapus massal, rangkuman isu (tanpa AI = versi sederhana), penjadwal project & komentar.
// Pakai: php tools/tests/test_features.php <root proyek>  — memakai salinan sementara; database & folder projects/ asli tidak tersentuh. Tanpa internet.
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_ft_' . getmypid(); @mkdir("$tmp/src", 0775, true); @mkdir("$tmp/tools", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
foreach (['uji-a', 'uji-b'] as $slug) { @mkdir("$tmp/projects/$slug", 0775, true);
    file_put_contents("$tmp/projects/$slug/project.json", json_encode(['slug' => $slug, 'name' => $slug, 'subjects' => ['A' => ['label' => $slug, 'keywords' => ['Sarmuji'], 'search' => ['Sarmuji']]], 'facebook' => ['pages' => ['kemenperin.ri', 'https://www.facebook.com/media.uji', '???']]])); }
file_put_contents("$tmp/.env", "YOUTUBE_API_KEY=KUNCI_UJI\nTHREADS_ACCESS_TOKEN=TOKEN_UJI\nTHREADS_USE_API=1\nFACEBOOK_USE_API=1\nFACEBOOK_ACCESS_TOKEN=FB_UJI\nINSTAGRAM_ACCESS_TOKEN=IG_UJI\nIG_OEMBED_MAX=3\nMETA_APP_SECRET=RAHASIA\n");
require "$tmp/src/config.php";
foreach (['db','http','collectors','ai','pipeline','reports','demo','instagram','projects','comments','youtube','threads','facebook','social_crawl','topics','scheduler'] as $f) require_once "$tmp/src/$f.php";
$fail = 0;
function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }
project_schema(); project_excluded_schema(); comments_schema(); sched_schema();

echo "[YouTube API v3]\n";
$calls = [];
$GLOBALS['YT_HTTP'] = function (string $url) use (&$calls): array {
    $p = parse_url($url); parse_str($p['query'] ?? '', $q); $path = basename($p['path']); $calls[] = $path;
    if (($q['key'] ?? '') !== 'KUNCI_UJI') return [403, json_encode(['error' => ['message' => 'bad key', 'errors' => [['reason' => 'keyInvalid']]]]), ''];
    if ($path === 'search') return [200, json_encode(['items' => [['id' => ['videoId' => 'AAAAAAAAAAA']], ['id' => ['videoId' => 'BBBBBBBBBBB']]]]), ''];
    if ($path === 'videos') return [200, json_encode(['items' => array_map(fn($id) => ['id' => $id, 'snippet' => ['title' => "Sarmuji video $id", 'description' => 'Bicara industri', 'channelTitle' => 'Kanal Uji', 'publishedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600)], 'statistics' => ['viewCount' => '1000', 'likeCount' => '50', 'commentCount' => '7']], explode(',', $q['id']))]), ''];
    if ($path === 'commentThreads') return [200, json_encode(['items' => [['id' => 'c1', 'snippet' => ['topLevelComment' => ['id' => 'c1', 'snippet' => ['authorDisplayName' => 'Budi', 'textDisplay' => 'Mantap sekali pak', 'likeCount' => 2]], 'totalReplyCount' => 0]]]]), ''];
    return [404, '{}', ''];
};
t('yt_video_id mengenali watch / youtu.be / shorts', yt_video_id('https://www.youtube.com/watch?v=AAAAAAAAAAA') === 'AAAAAAAAAAA' && yt_video_id('https://youtu.be/BBBBBBBBBBB') === 'BBBBBBBBBBB' && yt_video_id('https://www.youtube.com/shorts/CCCCCCCCCCC') === 'CCCCCCCCCCC' && yt_video_id('https://evil.com/watch?v=AAAAAAAAAAA') === null);
t('comments_platform mengenali YouTube', comments_platform('https://www.youtube.com/watch?v=AAAAAAAAAAA') === 'YouTube');
$items = col_youtube(settings(), function ($m) {}, 'uji-a');
t('col_youtube mengembalikan video dengan origin YouTube & tautan watch', count($items) >= 1 && $items[0]['origin'] === 'YouTube' && str_contains($items[0]['url'], 'youtube.com/watch?v='), json_encode(array_slice($items, 0, 1)));
t('kuota tercatat (search=100, videos=1)', yt_units_today() >= 101, (string)yt_units_today());
$cm = yt_comments('AAAAAAAAAAA', 50);
t('yt_comments mengambil komentar', !empty($cm) && ($cm['comments'][0]['text'] ?? '') !== '', json_encode($cm));

echo "[Hapus massal]\n";
$mk = function (string $u, string $origin = 'RSS', string $sent = 'netral', array $pj = ['uji-a']) { $id = x("INSERT INTO sources(url,title,snippet,media,origin,province,status,score,fetched_at,published_at,demo,sentiment,cluster) VALUES(?,?,'cuplikan','Media',?, 'Nasional','approved',60,?,?,0,?,'')", [$u, "Judul $u", $origin, now_utc(), now_utc(), $sent]); foreach ($pj as $p) x("INSERT INTO source_subjects(source_id,project,subject,via) VALUES(?,?,'A','kw')", [$id, $p]); return $id; };
$a = $mk('https://a.test/1'); $b = $mk('https://a.test/2', 'RSS', 'negatif'); $c = $mk('https://www.instagram.com/p/xx1/', 'Instagram', 'positif'); $d = $mk('https://a.test/other', 'RSS', 'netral', ['uji-b']);
$r = project_links_exclude('uji-a', [$a, $c, $d], 'admin');
t('menghapus tautan milik project, melewati milik project lain', $r['ok'] && count($r['removed']) === 2 && $r['skipped'] === 1, json_encode($r));
t('tautan terhapus tercatat di project_excluded', (int)one('SELECT COUNT(*) n FROM project_excluded WHERE project=?', ['uji-a'])['n'] === 2);
t('tautan project lain tidak berubah', !one('SELECT 1 x FROM project_excluded WHERE project=? AND source_id=?', ['uji-b', $d]));

echo "[Rangkuman isu tanpa AI]\n";
$res = project_topic_summary('uji-a', 'Isu uji', [$b], true);
t('mengembalikan terjadi/dampak/rekomendasi (fallback sederhana)', !empty($res['terjadi']) && is_array($res['dampak']) && is_array($res['rekomendasi']), json_encode($res));
$thrown = ''; try { project_topic_summary('uji-a', 'Isu uji', [999999], true); } catch (InvalidArgumentException $e) { $thrown = $e->getMessage(); }
t('id tak dikenal ditolak', $thrown !== '', $thrown);


echo "[Threads API]\n";
$thCalls = [];
$GLOBALS['TH_HTTP'] = function (string $url) use (&$thCalls): array {
    $p = parse_url($url); parse_str($p['query'] ?? '', $q); $path = ltrim($p['path'], '/'); $thCalls[] = $path;
    if (($q['access_token'] ?? '') !== 'TOKEN_UJI') return [400, json_encode(['error' => ['message' => 'Invalid OAuth access token', 'code' => 190]]), ''];
    if (str_ends_with($path, 'keyword_search')) {
        if (str_contains($q['fields'] ?? '', 'like_count')) return [400, json_encode(['error' => ['message' => 'field not supported', 'code' => 100]]), '']; // paksa jalur cadangan tanpa kolom suka
        if (($q['search_mode'] ?? '') === 'TAG') return [200, json_encode(['data' => []]), ''];
        return [200, json_encode(['data' => [
            ['id' => '111', 'text' => 'Menteri Sarmuji bicara soal industri nasional hari ini', 'permalink' => 'https://www.threads.com/@budi/post/ABC123', 'timestamp' => gmdate('Y-m-d\TH:i:s', time() - 600) . '+0000', 'username' => 'budi', 'is_reply' => false],
            ['id' => '222', 'text' => 'cuaca cerah tidak ada hubungannya sama sekali', 'permalink' => 'https://www.threads.com/@ani/post/XYZ789', 'timestamp' => gmdate('Y-m-d\TH:i:s', time() - 600) . '+0000', 'username' => 'ani'],
            ['id' => '333', 'text' => 'Sarmuji ini balasan, harus dibuang', 'permalink' => 'https://www.threads.com/@cc/post/REP1', 'username' => 'cc', 'is_reply' => true]]]), ''];
    }
    if (str_ends_with($path, '111/conversation')) return [200, json_encode(['data' => [['id' => 'r1', 'text' => 'Setuju pak', 'username' => 'dewi', 'permalink' => 'https://www.threads.com/@dewi/post/R1'], ['id' => 'r2', 'text' => 'Kurang tepat', 'username' => 'eko']]]), ''];
    if (str_ends_with($path, '/me')) return [200, json_encode(['id' => '9', 'username' => 'uji']), ''];
    return [404, json_encode(['error' => ['message' => 'not found', 'code' => 100, 'error_subcode' => 33]]), ''];
};
$res = col_threads(settings(), function ($m) {}, 'uji-a');
t('col_threads: postingan cocok masuk, yang tak cocok & balasan dibuang', count($res) === 1 && $res[0]['origin'] === 'Threads' && $res[0]['media'] === '@budi', json_encode($res));
t('ID postingan dicatat untuk crawl balasan', th_media_id('https://www.threads.com/@budi/post/ABC123') === '111');
t('kueri pencarian tercatat untuk batas mingguan', th_queries_week() >= 2, (string)th_queries_week());
t('th_ping memakai token', json_decode(th_ping()[1], true)['username'] === 'uji');
t('pencarian sukses menghapus penanda izin ditolak', th_perm_denied() === false);
$okHook = $GLOBALS['TH_HTTP'];
$GLOBALS['TH_HTTP'] = fn(string $url): array => [403, json_encode(['error' => ['message' => 'Application does not have permission for this action', 'code' => 10]]), ''];
$cnt = 0; try { col_threads(settings(), function ($m) {}, 'uji-a'); } catch (Throwable $e) { $cnt = 1; }
t('izin ditolak Meta (kode 10) memasang penanda cadangan browser', th_perm_denied() === true);
$logs = []; $sc = file_get_contents(__DIR__ . '/../../src/social_crawl.php');
t('col_project_scrape tidak lagi melewati Threads saat penanda terpasang', str_contains($sc, '!(function_exists(\'th_perm_denied\') && th_perm_denied())'));
$GLOBALS['TH_HTTP'] = $okHook; col_threads(settings(), function ($m) {}, 'uji-a');
t('penanda dihapus lagi setelah izin disetujui (pencarian berhasil)', th_perm_denied() === false);
$r = th_replies('111', 'https://www.threads.com/@budi/post/ABC123');
t('th_replies mengambil balasan + jumlahnya masuk statistik', count($r['comments']) === 2 && ($r['stats']['comments'] ?? 0) === 2, json_encode($r));
$thId = $mk('https://www.threads.com/@budi/post/ABC123', 'Threads'); $thUn = $mk('https://www.threads.com/@zz/post/NOID', 'Threads');
comments_enqueue('uji-a', [$thId, $thUn], 'admin'); x("UPDATE comment_jobs SET status='running' WHERE source_id IN (?,?)", [$thId, $thUn]);
$jobs = q('SELECT * FROM comment_jobs WHERE source_id IN (?,?) ORDER BY source_id', [$thId, $thUn]); $unId = (int)one('SELECT id FROM comment_jobs WHERE source_id=?', [$thUn])['id'];
$rest = th_run_group($jobs);
t('th_run_group: ID dikenal dikerjakan API, ID tak dikenal diserahkan ke browser', count($rest) === 1 && (int)$rest[0]['id'] === $unId, json_encode($rest));
t('balasan Threads tersimpan', (int)one('SELECT COUNT(*) n FROM source_comments WHERE source_id=?', [$thId])['n'] === 2);
putenv('THREADS_WEEKLY_QUERIES=20'); x('DELETE FROM th_calls'); for ($i = 0; $i < 25; $i++) x('INSERT INTO th_calls(at) VALUES(?)', [now_utc()]);
$L2 = []; col_threads(settings(), function ($m) use (&$L2) { $L2[] = $m; }, 'uji-a');
t('batas kueri mingguan menghentikan pencarian', str_contains(implode(' ', $L2), 'batas kueri pekan ini'), implode(' | ', $L2));

echo "[Facebook API]\n";
t('fb_page_ref: username, ID, alamat, profile.php, pages/Nama/ID', fb_page_ref('@kemenperin.ri') === 'kemenperin.ri' && fb_page_ref('https://www.facebook.com/media.uji/') === 'media.uji' && fb_page_ref('facebook.com/profile.php?id=1000123') === '1000123'
    && fb_page_ref('https://www.facebook.com/pages/Nama-Halaman/55555') === '55555' && fb_page_ref('???') === '' && fb_page_ref('https://example.com/x') === '' && fb_page_ref('https://www.facebook.com/share/abc') === '');
t('appsecret_proof = HMAC-SHA256(token, secret)', (meta_proof_params('TOK')['appsecret_proof'] ?? '') === hash_hmac('sha256', 'TOK', 'RAHASIA'));
$fbUrls = [];
$GLOBALS['FB_HTTP'] = function (string $url) use (&$fbUrls): array {
    $p = parse_url($url); parse_str($p['query'] ?? '', $q); $path = ltrim($p['path'], '/'); $fbUrls[] = $url;
    if (($q['access_token'] ?? '') !== 'FB_UJI') return [400, json_encode(['error' => ['message' => 'Invalid OAuth access token', 'code' => 190]]), ''];
    if (($q['appsecret_proof'] ?? '') !== hash_hmac('sha256', 'FB_UJI', 'RAHASIA')) return [400, json_encode(['error' => ['message' => 'API calls from the server require an appsecret_proof argument', 'code' => 100]]), ''];
    if (str_ends_with($path, 'kemenperin.ri/posts')) return [200, json_encode(['data' => [
        ['id' => '9_111', 'message' => 'Menperin Sarmuji meninjau pabrik di Bekasi hari ini', 'created_time' => gmdate('Y-m-d\TH:i:s', time() - 900) . '+0000', 'permalink_url' => 'https://www.facebook.com/kemenperin.ri/posts/111', 'from' => ['id' => '9', 'name' => 'Kemenperin RI'],
         'reactions' => ['summary' => ['total_count' => 120]], 'comments' => ['summary' => ['total_count' => 7]]],
        ['id' => '9_222', 'message' => 'Selamat Hari Raya untuk semua pengikut halaman ini', 'created_time' => gmdate('Y-m-d\TH:i:s', time() - 900) . '+0000', 'permalink_url' => 'https://www.facebook.com/kemenperin.ri/posts/222'],
        ['id' => '9_333', 'created_time' => gmdate('Y-m-d\TH:i:s', time() - 900) . '+0000', 'permalink_url' => 'https://www.facebook.com/kemenperin.ri/posts/333']]]), ''];
    if (str_ends_with($path, 'media.uji/posts')) return [400, json_encode(['error' => ['message' => "(#10) To use 'Page Public Content Access', your use of this endpoint must be reviewed and approved by Facebook.", 'code' => 10]]), ''];
    if (str_ends_with($path, '9_111/comments')) return [200, json_encode(['summary' => ['total_count' => 2], 'data' => [['id' => 'c1', 'message' => 'Mantap pak', 'from' => ['name' => 'Dewi'], 'permalink_url' => 'https://www.facebook.com/kemenperin.ri/posts/111?comment_id=c1'], ['id' => 'c2', 'message' => 'Kurang tepat', 'from' => ['name' => 'Eko']]]]), ''];
    if (str_ends_with($path, '/me')) return [200, json_encode(['id' => '9', 'name' => 'Pengguna Uji']), ''];
    return [404, json_encode(['error' => ['message' => 'not found', 'code' => 100, 'error_subcode' => 33]]), ''];
};
$fbLog = []; $res = col_facebook(settings(), function ($m) use (&$fbLog) { $fbLog[] = $m; }, 'uji-a');
t('col_facebook: hanya postingan memuat kata kunci yang masuk', count($res) === 1 && $res[0]['origin'] === 'Facebook' && $res[0]['media'] === 'Kemenperin RI' && str_contains($res[0]['snippet'], '(suka 120, komentar 7)'), json_encode($res));
t('Halaman publik tanpa izin dicatat, tidak menggagalkan Run', count(array_filter($fbLog, fn($l) => str_contains($l, 'media.uji gagal'))) === 1 && count(array_filter($fbLog, fn($l) => str_contains($l, 'Page Public Content Access'))) >= 1, implode(' | ', $fbLog));
t('nama Halaman tak dikenal dicatat', count(array_filter($fbLog, fn($l) => str_contains($l, 'tidak dikenali'))) === 1);
t('ID postingan dicatat untuk crawl komentar', fb_post_id('https://www.facebook.com/kemenperin.ri/posts/111') === '9_111');
$r = fb_comments('9_111', 'https://www.facebook.com/kemenperin.ri/posts/111');
t('fb_comments mengambil komentar + jumlah total', count($r['comments']) === 2 && ($r['stats']['comments'] ?? 0) === 2 && $r['comments'][0]['username'] === 'Dewi', json_encode($r));
$fbA = $mk('https://www.facebook.com/kemenperin.ri/posts/111', 'Facebook'); $fbB = $mk('https://www.facebook.com/lain/posts/999', 'Facebook');
comments_enqueue('uji-a', [$fbA, $fbB], 'admin'); x("UPDATE comment_jobs SET status='running' WHERE source_id IN (?,?)", [$fbA, $fbB]);
$jobs = q('SELECT * FROM comment_jobs WHERE source_id IN (?,?) ORDER BY source_id', [$fbA, $fbB]); $rest = fb_run_group($jobs);
t('fb_run_group: ID dikenal dikerjakan API, ID tak dikenal diserahkan ke browser', count($rest) === 1 && (int)$rest[0]['source_id'] === $fbB && (int)one('SELECT COUNT(*) n FROM source_comments WHERE source_id=?', [$fbA])['n'] === 2);
$GLOBALS['FB_HTTP'] = fn(string $url): array => [400, json_encode(['error' => ['message' => 'Unsupported get request', 'code' => 100]]), ''];
$err = ''; try { col_facebook(settings(), function ($m) {}, 'uji-a'); } catch (Throwable $e) { $err = $e->getMessage(); }
t('semua Halaman gagal → Run melaporkan kegagalan', str_contains($err, 'semua Halaman gagal'), $err);
t('fb_ping memakai token', json_decode((($GLOBALS['FB_HTTP'] = fn($u) => [200, '{"id":"9","name":"Uji"}', ''])('x'))[1], true)['name'] === 'Uji' && fb_ping()[0] === 200);

echo "[Instagram oEmbed (akun pemilik postingan)]\n";
$igCalls = []; $GLOBALS['IG_HTTP'] = function (string $url) use (&$igCalls): array {
    $p = parse_url($url); parse_str($p['query'] ?? '', $q);
    if (!str_ends_with($p['path'], '/instagram_oembed')) return [404, '{}', '']; $igCalls[] = $q['url'] ?? '';
    if (str_contains($q['url'], '/p/BAD')) return [400, json_encode(['error' => ['message' => 'Media not found', 'code' => 100]]), ''];
    if (str_contains($q['url'], '/p/PERM')) return [400, json_encode(['error' => ['message' => '(#10) Application does not have permission for this action (oEmbed Read)', 'code' => 10]]), ''];
    return [200, json_encode(['author_name' => 'akun.' . substr(md5($q['url']), 0, 5), 'provider_name' => 'Instagram']), ''];
};
$igLog = []; $items = [['url' => 'https://www.instagram.com/p/AAA/', 'origin' => 'Instagram', 'media' => 'Instagram'], ['url' => 'https://www.instagram.com/p/BAD/', 'origin' => 'Instagram', 'media' => 'Instagram'], ['url' => 'https://x.com/a/status/12345', 'origin' => 'X', 'media' => 'X']];
ig_fill_authors($items, function ($m) use (&$igLog) { $igLog[] = $m; });
t('oEmbed mengisi @username pada postingan Instagram', str_starts_with($items[0]['media'], '@akun.') && $items[1]['media'] === 'Instagram' && $items[2]['media'] === 'X', json_encode($items));
$n1 = count($igCalls); $it2 = [['url' => 'https://www.instagram.com/p/AAA/', 'origin' => 'Instagram', 'media' => 'Instagram']]; ig_fill_authors($it2, function ($m) {});
t('hasil oEmbed dicache (tidak memanggil Meta lagi)', count($igCalls) === $n1 && $it2[0]['media'] === $items[0]['media']);
$id = (int)x("INSERT INTO sources(url,title,snippet,media,origin,province,status,score,fetched_at,published_at,demo,sentiment,cluster) VALUES('https://www.instagram.com/p/OLD1/','t','s','Instagram','Instagram','Nasional','approved',60,?,?,0,'netral','')", [now_utc(), now_utc()]);
$none = []; ig_fill_authors($none, function ($m) use (&$igLog) { $igLog[] = $m; });
t('postingan Instagram lama dilengkapi akunnya', str_starts_with((string)one('SELECT media FROM sources WHERE url=?', ['https://www.instagram.com/p/OLD1/'])['media'], '@akun.'), implode(' | ', $igLog));
t('batas IG_OEMBED_MAX per Run dihormati', count($igCalls) <= 3, (string)count($igCalls));
$igLog = []; $x2 = [['url' => 'https://www.instagram.com/p/PERM1/', 'origin' => 'Instagram', 'media' => 'Instagram']]; x('DELETE FROM ig_authors'); x("DELETE FROM sources WHERE url LIKE '%/p/OLD1/'");
ig_fill_authors($x2, function ($m) use (&$igLog) { $igLog[] = $m; });
t('izin oEmbed ditolak → berhenti dengan petunjuk, postingan tetap "Instagram"', $x2[0]['media'] === 'Instagram' && count(array_filter($igLog, fn($l) => str_contains($l, 'berhenti') && str_contains($l, 'oEmbed Read'))) === 1, implode(' | ', $igLog));
x('DELETE FROM ig_authors'); x("INSERT INTO settings(key,value) VALUES('meta_app_id', ?) ON CONFLICT(key) DO UPDATE SET value=excluded.value", [json_encode('123')]);
$tk = []; $mode = 'app-ditolak';
$GLOBALS['IG_HTTP'] = function (string $url) use (&$tk, &$mode): array {
    $p = parse_url($url); parse_str($p['query'] ?? '', $q); if (!str_ends_with($p['path'], '/instagram_oembed')) return [404, '{}', '']; $tk[] = $q['access_token'];
    if ($q['access_token'] === '123|RAHASIA' && $mode === 'app-ditolak') return [400, json_encode(['error' => ['message' => 'Invalid OAuth access token', 'code' => 190]]), ''];
    return [200, json_encode(['author_name' => 'dari.' . ($q['access_token'] === '123|RAHASIA' ? 'app' : 'user')]), ''];
};
$f1 = [['url' => 'https://www.instagram.com/p/TOK1/', 'origin' => 'Instagram', 'media' => 'Instagram']]; ig_fill_authors($f1, function ($m) {});
t('oEmbed: app access token dicoba dulu, ditolak → jatuh ke token pengguna', $tk === ['123|RAHASIA', 'IG_UJI'] && $f1[0]['media'] === '@dari.user', json_encode([$tk, $f1]));
$tk = []; $mode = 'app-ok'; $f2 = [['url' => 'https://www.instagram.com/p/TOK2/', 'origin' => 'Instagram', 'media' => 'Instagram']]; ig_fill_authors($f2, function ($m) {});
t('oEmbed: app access token dipakai bila diterima', $tk === ['123|RAHASIA'] && $f2[0]['media'] === '@dari.app', json_encode([$tk, $f2]));
t('uji mandiri ig-authors menjelaskan token', str_contains(implode(' ', ig_authors_check()), 'app access token'));
unset($GLOBALS['IG_HTTP']);

echo "[Hapus project (administrator utama)]\n";
foreach (['uji-d', 'uji-e'] as $slug) { @mkdir("$tmp/projects/$slug", 0775, true); file_put_contents("$tmp/projects/$slug/project.json", json_encode(['slug' => $slug, 'name' => $slug, 'subjects' => ['A' => ['label' => $slug, 'keywords' => ['Zzz'], 'search' => ['Zzz']]]])); }
projects(true);
$own = $mk('https://x.test/hapus-own', 'RSS', 'netral', ['uji-d']); $shr = $mk('https://x.test/hapus-shared', 'RSS', 'netral', ['uji-d', 'uji-a']);
x("INSERT INTO source_comments(source_id,comment_id,username,text,fetched_at) VALUES(?,?,?,?,?)", [$own, 'k1', 'u', 'komentar', now_utc()]);
$e = ''; try { project_remove('uji-d', 'sembarang', 'admin'); } catch (Throwable $ex) { $e = get_class($ex); }
t('mode tidak dikenal ditolak', $e === 'InvalidArgumentException');
$e = ''; try { project_remove('../etc', 'delete', 'admin'); } catch (Throwable $ex) { $e = get_class($ex); }
t('slug tidak valid ditolak', $e === 'InvalidArgumentException');
$r = project_remove('uji-d', 'delete', 'admin');
t('hapus data: sumber milik project saja terhapus, komentar ikut', $r['sources'] === 1 && $r['kept_shared'] === 1 && $r['comments'] === 1 && !one('SELECT 1 FROM sources WHERE id=?', [$own]) && !one('SELECT 1 FROM source_comments WHERE source_id=?', [$own]), json_encode($r));
t('hapus data: sumber bersama project lain dipertahankan, hanya tautan dilepas', (bool)one('SELECT 1 FROM sources WHERE id=?', [$shr]) && !one("SELECT 1 FROM source_subjects WHERE source_id=? AND project='uji-d'", [$shr]) && (bool)one("SELECT 1 FROM source_subjects WHERE source_id=? AND project='uji-a'", [$shr]));
t('hapus data: folder & project hilang', !is_dir("$tmp/projects/uji-d") && !isset(projects()['uji-d']) && !glob("$tmp/projects/_hapus-*"));
$k1 = $mk('https://x.test/arsip-1', 'RSS', 'netral', ['uji-e']);
$r = project_remove('uji-e', 'keep', 'admin');
t('pertahankan data: folder diarsipkan, project hilang dari daftar, data tetap', !is_dir("$tmp/projects/uji-e") && is_file("$tmp/$r[archive]/project.json") && !isset(projects()['uji-e']) && (bool)one('SELECT 1 FROM sources WHERE id=?', [$k1]) && (bool)one("SELECT 1 FROM source_subjects WHERE source_id=? AND project='uji-e'", [$k1]), json_encode($r));
t('arsip tidak terbaca sebagai project', count(glob("$tmp/projects/*/project.json")) === 2);
t('project lain tidak terpengaruh', isset(projects()['uji-a']) && isset(projects()['uji-b']));

echo "[Crawling browser: scroll & sumber]\n";
putenv('SOCIAL_SCROLLS=9'); putenv('SOCIAL_SCROLL_WAIT_MS=3000');
$pe = comments_proc_env();
t('opsi scroll diteruskan ke crawler lewat env', ($pe['SOCIAL_SCROLLS'] ?? '') === '9' && ($pe['SOCIAL_SCROLL_WAIT_MS'] ?? '') === '3000');
t('opsi crawling boleh diubah dari Pengaturan', isset(ENV_MANAGED['SOCIAL_SCROLL_PX'], ENV_MANAGED['THREADS_USE_API'], ENV_MANAGED['FACEBOOK_USE_API']));
t('API aktif hanya bila *_USE_API=1 (tes ini mengaktifkan)', th_ready() && fb_ready() && th_api_on() && fb_api_on());
$py = trim((string)shell_exec('cd ' . escapeshellarg(dirname(__DIR__, 2)) . ' && SOCIAL_SCROLLS=9 SOCIAL_SCROLL_WAIT_MS=99999 SOCIAL_SCROLL_PX=abc PYTHONPATH=tools python3 -c "import social_crawl as c; print(c.SCROLLS, c.SCROLL_WAIT_MS, c.SCROLL_PX, c.COMMENT_SCROLLS)" 2>&1'));
t('crawler membaca env scroll, dibatasi & fallback ke bawaan', $py === '9 15000 2200 8', $py);
echo "[Penjadwal]\n";
t('sched_clean membuang jam rusak & membatasi nilai', sched_clean('project_schedule', ['on' => 1, 'times' => ['08:00', '25:00', 'x', '08:00', '16:30'], 'days' => 99])['times'] === ['08:00', '16:30'] && sched_clean('project_schedule', ['days' => 99])['days'] === 30);
$noon = strtotime(date('Y-m-d') . ' 12:00:00');
t('slot jatuh tempo: sudah lewat & dalam masa kejar', sched_due_slots(['11:30', '12:30', '02:00'], $noon) === [date('Y-m-d') . ' 11:30']);
t('sched_claim hanya sekali per slot', sched_claim('project', 'uji-a', 'S1') && !sched_claim('project', 'uji-a', 'S1'));
// jadwal komentar: hanya postingan sosial project, terbit baru, belum antri
$ig1 = $mk('https://www.instagram.com/p/ok1/', 'Instagram'); $ig2 = $mk('https://www.instagram.com/p/ok2/', 'Instagram'); $rss = $mk('https://a.test/rss', 'RSS');
x("UPDATE sources SET published_at=? WHERE id=?", [gmdate(FMT, time() - 20 * 86400), $ig2]);
$cand = sched_comment_candidates('uji-a', SCHED_PLATFORMS, 3, 24, 20);
$ids = array_column($cand, 'id');
t('kandidat komentar: hanya sosial & dalam rentang hari', in_array($ig1, $ids) && !in_array($ig2, $ids) && !in_array($rss, $ids), json_encode($ids));
$cfg = sched_clean('comment_schedule', ['on' => 1, 'times' => ['00:00'], 'days' => 3, 'projects' => ['uji-a'], 'max_posts' => 5, 'platforms' => ['Instagram']]);
save_settings(['comment_schedule' => $cfg]);
$st = sched_run_comment_slot('uji-a', date('Y-m-d') . ' 00:00', $cfg);
t('slot komentar memasukkan postingan ke antrian', $st === 'ok' && (int)one("SELECT COUNT(*) n FROM comment_jobs WHERE source_id=? AND requested_by='jadwal'", [$ig1])['n'] === 1, $st);
t('slot yang sama tidak dijalankan dua kali', sched_run_comment_slot('uji-a', date('Y-m-d') . ' 00:00', $cfg) === 'lewat');
t('postingan yang sudah antri tidak jadi kandidat lagi', !in_array($ig1, array_column(sched_comment_candidates('uji-a', SCHED_PLATFORMS, 3, 24, 20), 'id')));
sched_beat(); t('detak jantung tercatat', sched_beat_age() !== null && sched_beat_age() < 5);
t('sched_status memuat jadwal berikutnya', is_array(sched_status()['kinds']['comments']));
echo $fail ? "\n$fail GAGAL\n" : "\nSemua lulus\n"; exit($fail ? 1 : 0);
