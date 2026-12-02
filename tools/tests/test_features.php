<?php
// Tes fitur: YouTube API v3 (HTTP palsu), hapus massal, rangkuman isu (tanpa AI = versi sederhana), penjadwal project & komentar.
// Pakai: php tools/tests/test_features.php <root proyek>  — memakai salinan sementara; database & folder projects/ asli tidak tersentuh. Tanpa internet.
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_ft_' . getmypid(); @mkdir("$tmp/src", 0775, true); @mkdir("$tmp/tools", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
foreach (['uji-a', 'uji-b'] as $slug) { @mkdir("$tmp/projects/$slug", 0775, true);
    file_put_contents("$tmp/projects/$slug/project.json", json_encode(['slug' => $slug, 'name' => $slug, 'subjects' => ['A' => ['label' => $slug, 'keywords' => ['Sarmuji'], 'search' => ['Sarmuji']]]])); }
file_put_contents("$tmp/.env", "YOUTUBE_API_KEY=KUNCI_UJI\n");
require "$tmp/src/config.php";
foreach (['db','http','collectors','ai','pipeline','reports','demo','instagram','projects','comments','youtube','topics','scheduler'] as $f) require_once "$tmp/src/$f.php";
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
