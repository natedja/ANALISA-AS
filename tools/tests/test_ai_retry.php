<?php
// Tes pemulihan otomatis pemakaian model AI (coba ulang, ganti model, pindah provider).  Pakai:  php tools/tests/test_ai_retry.php <root proyek>
// Tanpa internet: http() diganti tiruan. Kode src/ disalin ke folder sementara dengan .env palsu.
$root = rtrim($argv[1] ?? dirname(__DIR__, 2), '/');
$tmp = sys_get_temp_dir() . '/ams_ai_' . getmypid(); @mkdir("$tmp/src", 0775, true); @mkdir("$tmp/data", 0775, true);
foreach (glob("$root/src/*.php") as $f) copy($f, "$tmp/src/" . basename($f));
file_put_contents("$tmp/.env", "OPENAI_API_KEY=sk-test\nGEMINI_API_KEY=g-test\nAI_PROVIDER=auto\n");
require "$tmp/src/config.php"; require "$tmp/src/ai.php";

$GLOBALS['SLEPT'] = []; $GLOBALS['AI_SLEEP'] = function ($s) { $GLOBALS['SLEPT'][] = $s; };
$GLOBALS['CALLS'] = []; $GLOBALS['SCRIPT'] = fn(string $prov, string $model, int $n) => [200, ['ok'=>1]];
function ok_status(array $r): bool { return $r[0] >= 200 && $r[0] < 300; }
function http(string $m, string $u, array $o = []): array {
    if (str_contains($u, '/models?')) { $GLOBALS['CALLS'][] = 'list'; return [200, json_encode(['models'=>array_map(fn($n) => ['name'=>"models/$n", 'supportedGenerationMethods'=>['generateContent']], ['gemini-4.0-flash', 'gemini-4.0-flash-lite'])]), '']; }
    $gem = str_contains($u, ':generateContent'); $prov = $gem ? 'gemini' : 'openai';
    $model = $gem ? preg_replace('~^.*/models/([^:]+):.*$~', '$1', $u) : $o['json']['model'];
    $GLOBALS['CALLS'][] = "$prov:$model"; $n = count(array_filter($GLOBALS['CALLS'], fn($c) => $c === "$prov:$model"));
    [$code, $body, $err] = ($GLOBALS['SCRIPT'])($prov, $model, $n) + [2=>''];
    if ($code === 200 && !isset($body['raw'])) $body = $gem ? ['candidates'=>[['content'=>['parts'=>[['text'=>json_encode($body)]]]]]] : ['choices'=>[['message'=>['content'=>json_encode($body)]]]];
    if (isset($body['raw'])) $body = $gem ? ['candidates'=>[]] : ['choices'=>[['message'=>['content'=>$body['raw']]]]];
    return [$code, json_encode($body), $err];
}
$fail = 0;
function t(string $n, bool $ok, string $d = ''): void { global $fail; echo ($ok ? '  PASS ' : '  FAIL ') . $n . ($ok ? '' : "  -> $d") . "\n"; if (!$ok) $fail++; }
$reset = function (callable $s) { ai_refresh(); $GLOBALS['CALLS'] = []; $GLOBALS['SLEPT'] = []; $GLOBALS['SCRIPT'] = $s; };
$err = fn(int $c, string $m = 'x', array $extra = []) => [$c, ['error'=>['message'=>$m] + $extra]];
$run = function (string $prov = 'openai') { try { return [chat_json_prov($prov, 's', 'u', 'summary'), null]; } catch (RuntimeException $e) { return [null, $e]; } };

$reset(fn($p, $m, $n) => $n < 3 ? $err(503, 'overloaded') : [200, ['a'=>1]]);
[$j] = $run();
t('server sibuk (503): dicoba ulang dengan jeda lalu berhasil', $j === ['a'=>1] && count($GLOBALS['CALLS']) === 3 && count($GLOBALS['SLEPT']) === 2 && $GLOBALS['SLEPT'][1] > $GLOBALS['SLEPT'][0], json_encode([$j, $GLOBALS['CALLS'], $GLOBALS['SLEPT']]));

$reset(fn($p, $m, $n) => $n < 2 ? $err(429, 'Rate limit reached. Please try again in 3s.') : [200, ['a'=>2]]);
[$j] = $run();
t('batas laju: menunggu sesuai petunjuk server', $j === ['a'=>2] && abs($GLOBALS['SLEPT'][0] - 3.5) < 0.01, json_encode($GLOBALS['SLEPT']));

$reset(fn() => $err(429, 'You exceeded your current quota', ['code'=>'insufficient_quota']));
[$j, $e] = $run();
t('kuota/saldo habis: TIDAK diulang, kode 429 dipertahankan', $j === null && $e->getCode() === 429 && count($GLOBALS['CALLS']) === 1 && !$GLOBALS['SLEPT'], json_encode($GLOBALS['CALLS']));

$reset(fn() => $err(401, 'bad key'));
[$j, $e] = $run();
t('key salah: tidak diulang', $e && $e->getCode() === 401 && count($GLOBALS['CALLS']) === 1);

$reset(fn($p, $m) => $m === 'gpt-4o' ? $err(404, 'The model does not exist', ['code'=>'model_not_found']) : [200, ['a'=>3]]);
[$j] = $run();
$first = $GLOBALS['CALLS']; $GLOBALS['CALLS'] = []; $run();
t('model tidak tersedia: otomatis ganti model, dan diingat untuk panggilan berikutnya', $j === ['a'=>3] && $first === ['openai:gpt-4o', 'openai:gpt-4o-mini'] && $GLOBALS['CALLS'] === ['openai:gpt-4o-mini'] && isset(ai_health()['openai:gpt-4o']), json_encode([$first, $GLOBALS['CALLS']]));
ai_refresh();
t('ai refresh: catatan model dihapus', ai_health() === []);

$reset(fn($p, $m) => $m === 'gemini-3.8-flash' ? $err(404, 'model not found') : [200, ['g'=>1]]);
file_put_contents(DATA . '/gemini_models.json', json_encode(['t'=>time(), 'key'=>md5('g-test'), 'full'=>'gemini-3.8-flash', 'lite'=>'gemini-3.8-flash']));
[$j] = $run('gemini');
t('Gemini model dipensiunkan: daftar model disegarkan dari server lalu dipakai yang baru', $j === ['g'=>1] && in_array('list', $GLOBALS['CALLS'], true) && end($GLOBALS['CALLS']) === 'gemini:gemini-4.0-flash', json_encode($GLOBALS['CALLS']));

$reset(fn($p, $m) => $m === 'gpt-4o' ? [0, [], 'Operation timed out after 120000 ms'] : [200, ['a'=>4]]);
[$j, $e] = $run();
t('timeout: maksimal 2 kali menunggu (tidak menggantung lama)', $j === null && $e->getCode() === 0 && count($GLOBALS['CALLS']) === 2, json_encode($GLOBALS['CALLS']));

$reset(fn($p, $m, $n) => $n === 1 ? [200, ['raw'=>'maaf, ini bukan json']] : [200, ['a'=>5]]);
[$j] = $run();
t('jawaban bukan JSON: diminta sekali lagi', $j === ['a'=>5] && count($GLOBALS['CALLS']) === 2);

$reset(fn($p) => $p === 'openai' ? $err(500, 'boom') : [200, ['dari'=>'gemini']]);
$j = chat_json('s', 'u', 'summary');
t('OpenAI terus 500: pindah ke Gemini untuk panggilan ini saja', $j === ['dari'=>'gemini'] && ai_provider() === 'openai', json_encode($GLOBALS['CALLS']));
$n = count(array_filter($GLOBALS['CALLS'], fn($c) => str_starts_with($c, 'openai:')));
t('jumlah percobaan dibatasi (maks. 3 model x 3 percobaan)', $n > 1 && $n <= 9, (string)$n);

$reset(fn($p) => $p === 'openai' ? $err(429, 'quota', ['code'=>'insufficient_quota']) : [200, ['dari'=>'gemini']]);
$j = chat_json('s', 'u', 'summary');
t('kuota OpenAI habis (auto): tetap pindah ke Gemini seperti sebelumnya', $j === ['dari'=>'gemini'] && ai_provider() === 'gemini');

array_map('unlink', array_merge(glob("$tmp/src/*"), glob("$tmp/data/*"), ["$tmp/.env"])); @rmdir("$tmp/src"); @rmdir("$tmp/data"); @rmdir($tmp);
echo $fail ? "$fail GAGAL\n" : "SEMUA LULUS\n"; exit($fail ? 1 : 0);
