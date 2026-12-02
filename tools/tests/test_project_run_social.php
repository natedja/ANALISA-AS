<?php
// Tes terpadu: ▶ Run project dengan langkah Threads & Facebook (crawler Python PALSU, jaringan di-stub). Hasil harus tersimpan, terverifikasi, dan tampil di data dashboard.
// Pakai:  php tools/tests/test_project_run_social.php <root proyek>
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_prsoc_' . getmypid(); @mkdir("$tmp/src", 0775, true); @mkdir("$tmp/tools", 0775, true); @mkdir("$tmp/data/social_session", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
@mkdir("$tmp/projects/tes-soc", 0775, true);
file_put_contents("$tmp/projects/tes-soc/project.json", json_encode(['slug' => 'tes-soc', 'name' => 'Tokoh Uji', 'subjects' => ['A' => ['label' => 'Tokoh Uji', 'keywords' => ['Tokoh Uji'], 'search' => ['Tokoh Uji'], 'exclude' => []]]]));
file_put_contents("$tmp/.env", ""); file_put_contents("$tmp/data/social_session/threads.json", '{}'); file_put_contents("$tmp/data/social_session/facebook.json", '{}');
$now = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
file_put_contents("$tmp/tools/social_crawl.py", <<<PY
import sys, json
cfg = json.loads(sys.stdin.read())
for j in cfg["jobs"]:
    if j["platform"] == "threads":
        it = [{"url": "https://www.threads.net/@budi/post/AAA1", "account": "budi", "text": "Tokoh Uji meresmikan pabrik baru dan membuka lapangan kerja", "published_at": "$now"},
              {"url": "https://www.threads.net/@x/post/BBB2", "account": "x", "text": "cuaca cerah hari ini tidak ada hubungannya dengan siapa pun", "published_at": "$now"}]
        print(json.dumps({"id": j["id"], "platform": "threads", "term": j["term"], "status": "ok", "items": it, "error": ""}), flush=True)
    else:
        print(json.dumps({"id": j["id"], "platform": "facebook", "term": j["term"], "status": "login_required", "items": [], "error": "Sesi login tidak berlaku"}), flush=True)
PY);
foreach (['OPENAI_API_KEY', 'GEMINI_API_KEY', 'GNEWS_API_KEY', 'NEWSAPI_KEY', 'INSTAGRAM_ACCESS_TOKEN'] as $k) putenv("$k=");
require "$tmp/src/config.php";
foreach (['db', 'collectors', 'ai', 'pipeline', 'reports', 'projects', 'comments', 'social_crawl'] as $f) require "$tmp/src/$f.php";
function http(string $m, string $u, array $o = []): array { return [404, '', '']; }
function http_multi(array $reqs): array { return array_map(fn($r) => [404, '', ''], $reqs); }
function ok_status(array $r): bool { return $r[0] >= 200 && $r[0] < 300; }
$fail = 0; function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }

$rid = run_pipeline(null, 'manual', true, ['project' => 'tes-soc']);
$run = one('SELECT * FROM runs WHERE id=?', [$rid]); $log = (string)$run['log'];
t('run selesai', $run['status'] === 'done', $log);
t('log memuat langkah Threads & Facebook dan statusnya', str_contains($log, 'Threads, Facebook, TikTok & X via browser') && str_contains($log, 'Threads "Tokoh Uji": ok, 2 postingan') && str_contains($log, 'Facebook "Tokoh Uji": login_required'), $log);
$s = q("SELECT * FROM sources WHERE origin='Threads'");
t('hanya postingan yang menyebut kata kunci tersimpan (1 Threads)', count($s) === 1 && $s[0]['url'] === 'https://www.threads.net/@budi/post/AAA1', json_encode(array_column($s, 'url')));
t('langsung terverifikasi (approved) dan media = @akun', ($s[0]['status'] ?? '') === 'approved' && ($s[0]['media'] ?? '') === '@budi');
t('Facebook yang gagal login tidak menggagalkan run', !q("SELECT 1 FROM sources WHERE origin='Facebook'"));
$d = project_data('tes-soc', 720); $row = $d['data']['A'][0] ?? [];
t('muncul di data dashboard project sebagai platform Threads (pl = 3)', ($row['pl'] ?? null) === 3 && str_contains((string)($row['u'] ?? ''), 'threads.net/@budi/post/AAA1'), json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
$rid2 = run_pipeline(null, 'manual', true, ['project' => 'tes-soc']);
t('Run kedua tidak menggandakan postingan', (int)one("SELECT COUNT(*) n FROM sources WHERE origin='Threads'")['n'] === 1);
echo $fail ? "\n$fail GAGAL\n" : "\nSemua lulus\n"; exit($fail ? 1 : 0);
