<?php
const CATS = ['Bencana','Ekonomi','Politik','Hukum','Sosial','Transportasi','Pendidikan','Kesehatan','Infrastruktur','Pariwisata','Lingkungan','Teknologi','Olahraga','Lainnya'];
const CAT_KW = ['Bencana'=>'banjir gempa longsor erupsi tsunami kebakaran puting beliung bencana angin kencang','Ekonomi'=>'harga inflasi pasar ekonomi rupiah ekspor impor pangan cabai beras bbm investasi',
 'Politik'=>'pemilu dpr presiden menteri partai pilkada gubernur bupati politik','Hukum'=>'korupsi kpk polisi tersangka pengadilan hukum jaksa kasus','Transportasi'=>'lalu lintas macet kereta bandara tol ojol angkutan pelabuhan',
 'Pendidikan'=>'sekolah siswa guru kampus kurikulum pendidikan beasiswa','Kesehatan'=>'rumah sakit kesehatan penyakit vaksin dbd bpjs','Infrastruktur'=>'jalan jembatan infrastruktur bendungan proyek',
 'Pariwisata'=>'wisata turis wisatawan destinasi hotel','Lingkungan'=>'sampah polusi hutan karhutla lingkungan','Olahraga'=>'liga sepak bola timnas atlet pssi'];
const STOP = 'yang dan di ke dari untuk dengan pada ini itu akan telah sudah oleh dalam atau juga tidak adalah warga kata ada saat bisa hari';

function gemini_base(): string { return rtrim(env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'), '/'); }
/** Provider AI aktif: AI_PROVIDER=openai|gemini|auto (auto: OpenAI bila ada key, selain itu Gemini). */
function ai_provider(): string {
    if (!empty($GLOBALS['AI_FORCE_GEMINI'])) return 'gemini';
    $p = strtolower(env('AI_PROVIDER', 'auto')); $o = env('OPENAI_API_KEY') !== ''; $g = env('GEMINI_API_KEY') !== '';
    if ($p === 'openai') return $o ? 'openai' : '';
    if ($p === 'gemini') return $g ? 'gemini' : '';
    return $o ? 'openai' : ($g ? 'gemini' : '');
}
function ai_has_key(): bool { return ai_provider() !== ''; }
function ai_label(): string { return ['openai'=>'GPT','gemini'=>'Gemini'][ai_provider()] ?? 'AI'; }
/** Nama model per peran (fast|summary|search) sesuai provider. */
function ai_model(string $role, ?string $prov = null): string {
    $prov = $prov ?? ai_provider();
    if ($prov === 'gemini') return env('GEMINI_MODEL_' . strtoupper($role), ['fast'=>'gemini-3.5-flash-lite','summary'=>'gemini-3.8-flash','search'=>'gemini-3.8-flash'][$role]);
    return env('OPENAI_MODEL_' . ['fast'=>'FAST','summary'=>'SUMMARY','search'=>'SEARCH'][$role], ['fast'=>'gpt-4o-mini','summary'=>'gpt-4o','search'=>'gpt-4o'][$role]);
}
function toks(string $s): array {
    preg_match_all('/[a-z0-9]{3,}/', mb_strtolower($s), $m);
    return array_values(array_diff(array_unique($m[0]), explode(' ', STOP)));
}
function jac(array $a, array $b): float { if (!$a || !$b) return 0.0; return count(array_intersect($a, $b)) / count(array_unique(array_merge($a, $b))); }
function norm(string $s): string { return trim(preg_replace('/[^a-z0-9 ]/', '', mb_strtolower($s))); }

function detect_province(string $text): string {
    static $kws = null;
    if ($kws === null) { // [kata kunci, provinsi, bobot]; yang terpanjang dicocokkan dulu
        $kws = [];
        foreach ($GLOBALS['DATA']['P'] as $p) {
            $list = array_values(array_filter(array_merge([$p[1]], explode(',', $p[3]))));
            if ($p[1] === 'DI Yogyakarta') $list[] = 'Daerah Istimewa Yogyakarta';
            foreach ($list as $i => $k) $kws[] = [$k, $p[1], $i === 0 ? 3 : 1];
        }
        usort($kws, fn($a, $b) => mb_strlen($b[0]) <=> mb_strlen($a[0]));
    }
    $sc = [];
    foreach ($kws as [$k, $prov, $w]) // teks yang sudah cocok ditutup, supaya "Kepulauan Riau" tidak ikut dihitung sebagai "Riau"
        $text = preg_replace_callback('/\b' . preg_quote($k, '/') . '\b/iu', function () use (&$sc, $prov, $w, $k) { $sc[$prov] = ($sc[$prov] ?? 0) + $w; return str_repeat(' ', mb_strlen($k)); }, $text);
    if (!$sc) return 'Nasional';
    arsort($sc); return array_key_first($sc);
}
function heuristic(array $items): array {
    $reps = [];
    foreach ($items as &$it) {
        $txt = $it['title'] . ' ' . $it['snippet']; $low = mb_strtolower($txt);
        $det = detect_province($txt); // hint_soft (query per provinsi) hanya dipakai bila teks tidak menyebut provinsi lain
        $it['province'] = !empty($it['hint_soft']) ? ($det !== 'Nasional' ? $det : $it['province_hint']) : ($it['province_hint'] ?: $det);
        $bestc = 'Lainnya'; $bn = 0;
        foreach (CAT_KW as $c => $kw) { $n = 0; foreach (explode(' ', $kw) as $w) if (str_contains($low, $w)) $n++; if ($n > $bn) { $bn = $n; $bestc = $c; } }
        $it['category'] = $bestc; $it['sentiment'] = 'netral';
        if (!empty($it['cluster'])) continue; // cluster dari collector (mis. kata kunci tren) tidak diganti
        $t = toks($it['title']); $found = null;
        foreach ($reps as [$ts, $lab]) if (jac($t, $ts) >= 0.4) { $found = $lab; break; }
        if ($found === null) { $reps[] = [$t, $it['title']]; $found = $it['title']; }
        $it['cluster'] = $found;
    }
    return $items;
}
/** Pilih model Gemini terbaik (flash stabil) yang benar-benar tersedia untuk key ini lewat ListModels. Hasil di-cache 1 hari. */
function gemini_pick_model(bool $lite = false): ?string {
    $f = DATA . '/gemini_models.json'; $c = is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
    if (!empty($c['t']) && $c['t'] > time() - 86400 && !empty($c[$lite ? 'lite' : 'full']) && ($c['key'] ?? '') === md5(env('GEMINI_API_KEY'))) return $c[$lite ? 'lite' : 'full'];
    $r = http('GET', gemini_base() . '/models?pageSize=200', ['headers'=>['x-goog-api-key: ' . env('GEMINI_API_KEY')]]);
    if (!ok_status($r)) return null;
    $best = ['full'=>[null, [0]], 'lite'=>[null, [0]]];
    foreach (json_decode($r[1], true)['models'] ?? [] as $m) {
        $n = preg_replace('~^models/~', '', $m['name'] ?? '');
        if (!in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true)) continue;
        if (!preg_match('/^gemini-(\d+(?:\.\d+)?)-flash(-lite)?$/', $n, $mm)) continue; // hanya rilis stabil: tanpa -preview/-image/-tts/-live
        $k = !empty($mm[2]) ? 'lite' : 'full'; $v = array_map('intval', explode('.', $mm[1]));
        if ($v > $best[$k][1]) $best[$k] = [$n, $v];
    }
    $c = ['t'=>time(), 'key'=>md5(env('GEMINI_API_KEY')), 'full'=>$best['full'][0] ?? $best['lite'][0], 'lite'=>$best['lite'][0] ?? $best['full'][0]];
    @file_put_contents($f, json_encode($c));
    return $c[$lite ? 'lite' : 'full'];
}
/** ===== PEMULIHAN OTOMATIS PEMAKAIAN MODEL AI =====
 *  Setiap panggilan model lewat ai_call(): gangguan sementara (timeout, 5xx, batas laju) dicoba ulang dengan jeda; model yang tidak tersedia atau terus sibuk
 *  diganti model cadangan, dan daftar model disegarkan. Model bermasalah diingat sementara (data/ai_health.json) supaya panggilan berikutnya tidak membuang waktu.
 *  Galat yang tidak akan sembuh sendiri (key salah, saldo/kuota habis, permintaan ditolak) TIDAK diulang. */
function ai_sleep(float $sec): void { if (isset($GLOBALS['AI_SLEEP'])) { ($GLOBALS['AI_SLEEP'])($sec); return; } usleep((int)($sec * 1e6)); }
function ai_health(): array { $f = DATA . '/ai_health.json'; $h = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null; return is_array($h) ? array_filter($h, fn($v) => ($v['until'] ?? 0) > time()) : []; }
/** Tandai model bermasalah selama $sec detik ($sec = 0: pulihkan). */
function ai_health_set(string $prov, string $model, int $sec, string $why = ''): void {
    $h = ai_health(); $k = "$prov:$model";
    if ($sec <= 0) { if (!isset($h[$k])) return; unset($h[$k]); } else $h[$k] = ['until'=>time() + $sec, 'why'=>$why];
    @file_put_contents(DATA . '/ai_health.json', json_encode($h), LOCK_EX);
}
/** Lupakan catatan model bermasalah dan daftar model (diambil ulang saat dibutuhkan). */
function ai_refresh(): void { @unlink(DATA . '/ai_health.json'); @unlink(DATA . '/gemini_models.json'); unset($GLOBALS['AI_FORCE_GEMINI']); }
/** Jenis hasil panggilan: [ok|model|busy|timeout|ratelimit|fatal, jeda yang diminta server (detik) atau null]. */
function ai_classify(array $r): array {
    $c = (int)$r[0]; if ($c >= 200 && $c < 300) return ['ok', null];
    $e = json_decode((string)$r[1], true)['error'] ?? [];
    $m = strtolower(is_array($e) ? implode(' ', array_filter([$e['message'] ?? '', $e['code'] ?? '', $e['type'] ?? '', $e['status'] ?? ''], 'is_scalar')) : (string)$e);
    if ($c === 0) return [preg_match('/timed? ?out/i', (string)($r[2] ?? '')) ? 'timeout' : 'busy', null];
    if ($c === 404 || ($c === 400 && preg_match('/model_not_found|model.{0,80}(not found|does not exist|not supported|deprecated|no longer|decommission|unavailable)/', $m))) return ['model', null];
    if ($c === 429) {
        $wait = preg_match('/(?:retry|try again) in\s+([\d.]+)\s*(ms|s)\b/', $m, $w) ? (float)$w[1] / ($w[2] === 'ms' ? 1000 : 1) : null;
        foreach (is_array($e) ? ($e['details'] ?? []) : [] as $d) if (!empty($d['retryDelay'])) $wait = (float)$d['retryDelay'];
        if (str_contains($m, 'insufficient_quota') || ($wait === null && preg_match('/quota|billing|credit|balance/', $m))) return ['fatal', null];
        return ['ratelimit', $wait];
    }
    return [in_array($c, [408, 500, 502, 503, 504, 529], true) ? 'busy' : 'fatal', null];
}
/** Model cadangan untuk peran tertentu (tanpa model utama). */
function ai_alternates(string $prov, string $role): array {
    if ($prov === 'gemini') $l = [gemini_pick_model($role === 'fast'), gemini_pick_model($role !== 'fast')];
    else $l = $role === 'fast' ? [ai_model('fast', 'openai'), 'gpt-4o-mini', ai_model('summary', 'openai')] : [ai_model($role, 'openai'), 'gpt-4o', ai_model('fast', 'openai'), 'gpt-4o-mini'];
    $x = trim(env(strtoupper($prov) . '_MODEL_FALLBACK', '')); if ($x !== '') $l = array_merge(array_map('trim', explode(',', $x)), $l);
    return array_values(array_diff(array_unique(array_filter($l)), [ai_model($role, $prov)]));
}
/** Panggil $send(nama model) sampai berhasil atau pilihan habis. Mengembalikan [respons http, model yang dipakai terakhir]. */
function ai_call(string $prov, string $role, callable $send): array {
    $retries = max(0, min(5, (int)(env('AI_RETRIES', '2') !== '' ? env('AI_RETRIES', '2') : 2)));
    $main = ai_model($role, $prov); $queue = [$main]; $expanded = false; $tried = []; $timeouts = 0; $last = [[0, '', 'tidak ada model yang bisa dicoba'], $main];
    if (isset(ai_health()["$prov:$main"])) { $queue = array_merge(ai_alternates($prov, $role), [$main]); $expanded = true; } // model utama sedang bermasalah: cadangan dulu
    while ($queue && count($tried) < 3) {
        $model = array_shift($queue); if (isset($tried[$model])) continue; $tried[$model] = 1;
        for ($n = 0; ; $n++) {
            $r = $send($model); $last = [$r, $model]; [$kind, $wait] = ai_classify($r);
            if ($kind === 'ok') { ai_health_set($prov, $model, 0); return $last; }
            if ($kind === 'fatal') return $last;
            if ($kind === 'model') { ai_health_set($prov, $model, 21600, 'tidak tersedia'); if ($prov === 'gemini') @unlink(DATA . '/gemini_models.json'); break; }
            if ($kind === 'timeout' && ++$timeouts >= 2) { ai_health_set($prov, $model, 600, 'timeout'); return $last; } // menunggu lebih lama lagi tidak berguna
            if ($n >= $retries || ($wait !== null && $wait > 20)) { ai_health_set($prov, $model, $kind === 'ratelimit' ? 120 : 600, $kind); break; }
            ai_sleep($wait !== null ? $wait + 0.5 : min(20, 2 ** $n + mt_rand(0, 500) / 1000));
        }
        if (!$expanded) { $queue = array_merge($queue, ai_alternates($prov, $role)); $expanded = true; }
    }
    return $last;
}
/** generateContent Gemini dengan pemulihan otomatis (coba ulang, ganti model). */
function gemini_generate(string $role, array $payload, int $timeout): array {
    [$r, $model] = ai_call('gemini', $role, fn(string $m) => http('POST', gemini_base() . '/models/' . $m . ':generateContent', ['headers'=>['x-goog-api-key: ' . env('GEMINI_API_KEY')], 'timeout'=>$timeout, 'json'=>$payload]));
    if (!ok_status($r)) {
        $msg = json_decode($r[1], true)['error']['message'] ?? ($r[2] ?? '');
        throw new RuntimeException('Gemini HTTP ' . $r[0] . ' (model ' . $model . ')' . ($msg ? ': ' . mb_substr($msg, 0, 160) : ''), (int)$r[0]);
    }
    return json_decode($r[1], true) ?: [];
}
function parse_json_text(string $t): array {
    $t = trim(preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($t)));
    $j = json_decode($t, true);
    if (!is_array($j) && preg_match('/\{.*\}/s', $t, $m)) $j = json_decode($m[0], true);
    return is_array($j) ? $j : [];
}
function gemini_text(array $resp): string {
    $txt = '';
    foreach ($resp['candidates'][0]['content']['parts'] ?? [] as $p) if (empty($p['thought'])) $txt .= $p['text'] ?? '';
    return $txt;
}
/** Satu panggilan chat JSON ke provider tertentu (openai|gemini), tanpa pindah provider otomatis. Exception OpenAI membawa kode HTTP. */
function chat_json_prov(string $prov, string $system, string $user, string $role): array {
    $j = chat_json_once($prov, $system, $user, $role);
    return $j ?: chat_json_once($prov, $system, $user, $role); // jawaban kosong / bukan JSON: minta sekali lagi
}
function chat_json_once(string $prov, string $system, string $user, string $role): array {
    if ($prov === 'gemini')
        return parse_json_text(gemini_text(gemini_generate($role, ['systemInstruction'=>['parts'=>[['text'=>$system]]],'contents'=>[['role'=>'user','parts'=>[['text'=>$user]]]],
                     'generationConfig'=>['temperature'=>0.2,'responseMimeType'=>'application/json']], 120)));
    [$r, $model] = ai_call('openai', $role, fn(string $m) => http('POST', openai_base() . '/chat/completions', ['headers'=>['Authorization: Bearer ' . env('OPENAI_API_KEY')], 'timeout'=>120,
        'json'=>['model'=>$m,'temperature'=>0.2,'response_format'=>['type'=>'json_object'],'messages'=>[['role'=>'system','content'=>$system],['role'=>'user','content'=>$user]]]]));
    if (!ok_status($r)) { $msg = json_decode($r[1], true)['error']['message'] ?? ($r[2] ?? ''); throw new RuntimeException('OpenAI HTTP ' . $r[0] . ' (model ' . $model . ')' . ($msg ? ': ' . mb_substr($msg, 0, 160) : ''), (int)$r[0]); }
    return parse_json_text(json_decode($r[1], true)['choices'][0]['message']['content'] ?? '');
}
function chat_json(string $system, string $user, string $role): array {
    $prov = ai_provider();
    try { return chat_json_prov($prov, $system, $user, $role); }
    catch (RuntimeException $e) {
        // saldo OpenAI habis / key ditolak -> otomatis pindah ke Gemini bila key-nya ada dan AI_PROVIDER=auto
        if ($prov === 'openai' && strtolower(env('AI_PROVIDER', 'auto')) === 'auto' && env('GEMINI_API_KEY') !== '') {
            if (in_array($e->getCode(), [401, 402, 429], true)) { $GLOBALS['AI_FORCE_GEMINI'] = true; return chat_json($system, $user, $role); }
            // OpenAI terus gagal walau sudah dicoba ulang & ganti model: pakai Gemini untuk panggilan ini saja
            if (in_array($e->getCode(), [0, 404, 408, 500, 502, 503, 504, 529], true)) return chat_json_prov('gemini', $system, $user, $role);
        }
        throw $e;
    }
}
/** ===== AI untuk RINGKASAN ISU per provinsi =====
 *  Provider terdeteksi otomatis: dipakai bila tombol aktivasinya (Pengaturan) menyala DAN API key-nya terisi.
 *  Bila dua-duanya aktif: urutan mengikuti AI_PROVIDER (gemini dulu bila dipilih; selain itu OpenAI dulu), yang kedua jadi cadangan bila yang pertama error. */
function ai_name(string $p): string { return ['openai'=>'OpenAI','gemini'=>'Gemini'][$p] ?? $p; }
function summary_providers(?array $s = null): array {
    $s = $s ?? settings(); $on = [];
    foreach (['openai', 'gemini'] as $p) if (!empty($s['ai_sum_' . $p]) && env(strtoupper($p) . '_API_KEY') !== '') $on[] = $p;
    if (strtolower(env('AI_PROVIDER', 'auto')) === 'gemini') $on = array_reverse($on);
    return $on;
}
function summary_ai_info(?array $s = null): array {
    $s = $s ?? settings(); $o = [];
    foreach (['openai', 'gemini'] as $p) { $k = env(strtoupper($p) . '_API_KEY') !== ''; $on = !empty($s['ai_sum_' . $p]); $o[$p] = ['name'=>ai_name($p), 'key'=>$k, 'on'=>$on, 'active'=>$k && $on]; }
    $order = summary_providers($s);
    return ['providers'=>$o, 'order'=>$order, 'label'=>$order ? implode(' → ', array_map('ai_name', $order)) : 'tanpa AI'];
}
function enrich(array $items, callable $L): array {
    if (!$items) return $items;
    $items = heuristic($items);
    if (!ai_has_key()) { $L('AI: belum ada OPENAI_API_KEY/GEMINI_API_KEY (atau AI_PROVIDER tidak cocok), memakai klasifikasi heuristik'); return $items; }
    $N = $GLOBALS['DATA']['NAMES'];
    $sys = 'Kamu analis isu publik Indonesia. Untuk tiap berita tentukan: province (salah satu dari: ' . implode(', ', $N) . ", atau 'Nasional' bila lintas daerah/nasional), category (salah satu: " . implode(', ', CATS) . '), sentiment (positif|netral|negatif), cluster (label singkat 3-8 kata; berita yang membahas peristiwa/isu SAMA wajib memakai label SAMA persis). Balas JSON: {"items":[{"i":0,"province":"","category":"","sentiment":"","cluster":""}]}';
    $done = 0;
    foreach (array_chunk(array_keys($items), 30) as $idx) {
        $payload = []; foreach ($idx as $k => $gi) $payload[] = ['i'=>$k,'title'=>$items[$gi]['title'],'snippet'=>mb_substr($items[$gi]['snippet'], 0, 200),'hint'=>$items[$gi]['province_hint']];
        try {
            $res = chat_json($sys, json_encode($payload, JSON_UNESCAPED_UNICODE), 'fast');
            foreach ($res['items'] ?? [] as $r) {
                $gi = $idx[$r['i'] ?? -1] ?? null; if ($gi === null) continue;
                $strict = !empty($items[$gi]['province_hint']) && empty($items[$gi]['hint_soft']);
                if (!$strict && in_array($r['province'] ?? '', array_merge($N, ['Nasional']), true)) $items[$gi]['province'] = $r['province'];
                if (in_array($r['category'] ?? '', CATS, true)) $items[$gi]['category'] = $r['category'];
                if (in_array($r['sentiment'] ?? '', ['positif','netral','negatif'], true)) $items[$gi]['sentiment'] = $r['sentiment'];
                if (!empty($r['cluster']) && empty($items[$gi]['cluster_fixed'])) $items[$gi]['cluster'] = trim($r['cluster']);
            }
            $done += count($idx);
        } catch (Throwable $e) { $L('  AI enrich batch gagal (' . $e->getMessage() . '); batch itu pakai heuristik'); }
    }
    $L("AI: $done/" . count($items) . ' item diperkaya ' . ai_label());
    return $items;
}
function summarize(string $title, array $srcs, ?string $prov = null): string {
    $ctx = ''; foreach ($srcs as $i => [$m, $u, $t]) $ctx .= '[' . ($i + 1) . "] $m - $u\n$t\n\n";
    $sys = 'Kamu editor ringkasan isu untuk dashboard monitoring. Tulis TEPAT 3 paragraf bahasa Indonesia: (1) apa yang terjadi, (2) dampak/konteks, (3) perkembangan terkini. Gunakan HANYA informasi dari teks sumber; jika tidak ada di sumber, jangan ditulis. Tulis ulang dengan kata-katamu sendiri (jangan menyalin kalimat/kutipan panjang). Bila sumber bertentangan, sebutkan. Balas JSON: {"p1":"","p2":"","p3":""}';
    $r = $prov ? chat_json_prov($prov, $sys, "Judul isu: $title\n\nSUMBER:\n$ctx", 'summary') : chat_json($sys, "Judul isu: $title\n\nSUMBER:\n$ctx", 'summary');
    return implode("\n\n", array_filter(array_map(fn($k) => trim($r[$k] ?? ''), ['p1', 'p2', 'p3'])));
}
function fallback_summary(array $srcs, ?string $note = null): string {
    $ps = []; foreach ($srcs as [$m, , $t]) if ($t && count($ps) < 3) $ps[] = "$m: " . trim(mb_substr(preg_replace('/\s+/u', ' ', $t), 0, 240));
    return $ps ? implode("\n\n", $ps) . "\n\n(" . ($note ?? 'Ringkasan sederhana tanpa AI. Isi API key OpenAI/Gemini lalu aktifkan providernya di Pengaturan untuk ringkasan 3 paragraf otomatis.') . ')' : '(Belum ada teks sumber yang bisa diambil.)';
}
/** Provider web search berurutan: yang dipilih AI_PROVIDER dulu; mode auto mencoba keduanya (yang kedua jadi cadangan bila kuota/key yang pertama bermasalah). */
function web_providers(): array {
    $o = env('OPENAI_API_KEY') !== ''; $g = env('GEMINI_API_KEY') !== ''; $pref = strtolower(env('AI_PROVIDER', 'auto')); $l = [];
    if ($pref === 'openai') return $o ? ['openai'] : [];
    if ($pref === 'gemini') return $g ? ['gemini'] : [];
    if ($o) $l[] = 'openai'; if ($g) $l[] = 'gemini';
    return $l;
}
/** Ikuti redirect / cek status banyak URL sekaligus (GET berkas kecil). Hasil: url => [url akhir, status HTTP]. Dipakai untuk membuka tautan redirect grounding Gemini dan memverifikasi tautan hasil web search. */
function resolve_urls(array $urls, int $timeout = 12): array {
    $mh = curl_multi_init(); $hs = [];
    foreach (array_values(array_unique($urls)) as $u) {
        $c = curl_init($u);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>true, CURLOPT_MAXREDIRS=>8, CURLOPT_TIMEOUT=>$timeout, CURLOPT_CONNECTTIMEOUT=>8, CURLOPT_RANGE=>'0-2047', CURLOPT_ENCODING=>'',
            CURLOPT_USERAGENT=>'Mozilla/5.0 (compatible; Analisaas/0.3; +monitoring isu publik)', CURLOPT_WRITEFUNCTION=>fn($ch, $d) => strlen($d)]);
        curl_multi_add_handle($mh, $c); $hs[$u] = $c;
    }
    do { $st = curl_multi_exec($mh, $act); if ($act) curl_multi_select($mh, 1.0); } while ($act && $st === CURLM_OK);
    $out = [];
    foreach ($hs as $u => $c) { $out[$u] = [(string)curl_getinfo($c, CURLINFO_EFFECTIVE_URL) ?: $u, (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE)]; curl_multi_remove_handle($mh, $c); curl_close($c); }
    curl_multi_close($mh);
    return $out;
}
/** Satu panggilan web search ke provider tertentu. Mengembalikan ['text'=>jawaban model, 'cites'=>[[url, judul], ...]] — sitasi = halaman yang BENAR-BENAR ditemukan mesin pencari (bukan karangan model). $domains hanya membatasi OpenAI. */
function web_search_full(string $prompt, array $domains, string $prov): array {
    if ($prov === 'gemini') { // google_search tidak bisa digabung dengan responseMimeType JSON, jadi JSON diparse dari teks
        $resp = gemini_generate('search', ['contents'=>[['role'=>'user','parts'=>[['text'=>$prompt]]]],'tools'=>[['google_search'=>new stdClass()]]], 180);
        $cites = []; foreach ($resp['candidates'][0]['groundingMetadata']['groundingChunks'] ?? [] as $ch) if (!empty($ch['web']['uri'])) $cites[] = [(string)$ch['web']['uri'], (string)($ch['web']['title'] ?? '')];
        $red = array_values(array_filter(array_column($cites, 0), fn($u) => str_contains($u, 'vertexaisearch.cloud.google.com'))); // tautan grounding = redirect ke penerbit asli
        if ($red) { $m = resolve_urls($red); foreach ($cites as &$c) if (isset($m[$c[0]]) && $m[$c[0]][1] > 0 && $m[$c[0]][1] < 400) $c[0] = $m[$c[0]][0]; unset($c); }
        return ['text'=>gemini_text($resp), 'cites'=>$cites];
    }
    $tool = ['type'=>'web_search', 'user_location'=>['type'=>'approximate', 'country'=>'ID', 'timezone'=>'Asia/Jakarta']]; if ($domains) $tool['filters'] = ['allowed_domains'=>$domains];
    [$r] = ai_call('openai', 'search', fn(string $m) => http('POST', openai_base() . '/responses', ['headers'=>['Authorization: Bearer ' . env('OPENAI_API_KEY')], 'timeout'=>180,
        'json'=>['model'=>$m, 'tools'=>[$tool], 'tool_choice'=>'required', 'input'=>$prompt]]));
    if (!ok_status($r)) { $msg = json_decode($r[1], true)['error']['message'] ?? ''; throw new RuntimeException('OpenAI HTTP ' . $r[0] . ($msg ? ': ' . mb_substr($msg, 0, 160) : ($r[2] ? ': ' . $r[2] : ''))); }
    $txt = ''; $cites = [];
    foreach (json_decode($r[1], true)['output'] ?? [] as $o) if (($o['type'] ?? '') === 'message') foreach ($o['content'] ?? [] as $p) if (($p['type'] ?? '') === 'output_text') {
        $txt .= $p['text'] ?? '';
        foreach ($p['annotations'] ?? [] as $a) if (($a['type'] ?? '') === 'url_citation' && !empty($a['url'])) $cites[] = [(string)$a['url'], (string)($a['title'] ?? '')];
    }
    return ['text'=>$txt, 'cites'=>$cites];
}
/** Kompatibilitas: teks jawaban web search lewat provider pertama yang tersedia. */
function ai_web_search(string $prompt, array $domains = []): string { return web_search_full($prompt, $domains, web_providers()[0] ?? ai_provider() ?: 'openai')['text']; }
function ai_province_hint($v): ?string { return in_array($v ?? '', array_merge($GLOBALS['DATA']['NAMES'], ['Nasional']), true) ? $v : null; }
/** Ubah hasil web search jadi item crawling. Hanya TAUTAN NYATA yang lolos: ditemukan mesin pencari (sitasi) atau, bila tidak, dicek langsung (404/tanpa respons dibuang).
 *  Sumber item: (1) JSON dari model, (2) tautan markdown di jawaban, (3) sitasi mesin pencari yang judulnya informatif — jadi hasil tetap ada walau model tidak patuh format JSON. */
function web_items(array $res, string $label, string $origin, bool $social, callable $L): array {
    $raw = parse_json_text($res['text'])['items'] ?? [];
    if (!$raw && preg_match_all('/\[([^\]\n]{12,200})\]\((https?:\/\/[^)\s]+)\)/u', $res['text'], $mm, PREG_SET_ORDER)) foreach ($mm as $m) $raw[] = ['title'=>$m[1], 'url'=>$m[2]];
    $cited = []; foreach ($res['cites'] as [$u, $t]) { $k = url_key(norm_url($u)); if ($k !== '') $cited[$k] = $t; }
    $have = []; foreach ($raw as $it) $have[url_key(norm_url((string)($it['url'] ?? '')))] = 1;
    foreach ($res['cites'] as [$u, $t]) { $k = url_key(norm_url($u)); if ($k !== '' && !isset($have[$k]) && mb_strlen(trim($t)) >= 15 && !preg_match('/^[\w.-]+\.[a-z]{2,}$/i', trim($t))) { $raw[] = ['title'=>$t, 'url'=>$u]; $have[$k] = 1; } }
    $cand = [];
    foreach ($raw as $it) {
        $u = norm_url((string)($it['url'] ?? '')); $t = trim((string)($it['title'] ?? ''));
        if (!str_starts_with($u, 'http') || !is_content_link($u) || $t === '') continue;
        if ($social && !social_platform($u)) continue; // platform ditentukan dari URL, bukan dari klaim model
        $cand[] = [$u, $t, $it];
    }
    $unk = []; if (!$social) foreach ($cand as [$u]) if (!isset($cited[url_key($u)])) $unk[] = $u;
    $chk = $unk ? resolve_urls($unk, 10) : []; $dropped = 0; $out = [];
    foreach ($cand as [$u, $t, $it]) {
        if (isset($chk[$u]) && (in_array($chk[$u][1], [0, 404, 410], true) || !is_content_link($chk[$u][0]))) { $dropped++; continue; } // tautan karangan model
        if (isset($chk[$u]) && $chk[$u][0] !== $u) $u = norm_url($chk[$u][0]) ?: $u;
        $ts = !empty($it['published']) ? strtotime((string)$it['published']) : false;
        $media = trim((string)($it['media'] ?? $it['account'] ?? '')) ?: ($social ? (social_platform($u) ?? $label) : site_of((string)parse_url($u, PHP_URL_HOST)));
        $o = ['url'=>$u, 'title'=>$t, 'snippet'=>mb_substr(trim((string)($it['snippet'] ?? '')), 0, 400), 'media'=>$media, 'published_at'=>iso_ts($ts ?: null),
              'origin'=>$social ? (social_platform($u) ?? $origin) : $origin, 'province_hint'=>ai_province_hint($it['province'] ?? '')];
        if ($social) $o['hint_soft'] = true;
        $out[] = $o;
    }
    $L("  $label: jawaban " . mb_strlen($res['text']) . ' karakter, ' . count($res['cites']) . ' sitasi, ' . count($raw) . ' kandidat → ' . count($out) . ' tautan nyata' . ($dropped ? ", $dropped dibuang (tautan tidak ditemukan)" : ''));
    if (!$out) $L('  cuplikan jawaban: ' . (mb_substr(preg_replace('/\s+/u', ' ', $res['text']), 0, 200) ?: '(kosong)'));
    return $out;
}
/** Jalankan web search di semua provider yang tersedia sampai ada hasil (provider berikutnya = cadangan bila error/kuota atau hasil kosong). */
function web_collect(string $prompt, array $domains, bool $social, string $origin, callable $L): array {
    $provs = web_providers(); if (!$provs) throw new RuntimeException('tidak ada API key OpenAI/Gemini yang cocok dengan AI_PROVIDER');
    $errs = [];
    foreach ($provs as $prov) {
        $label = $prov === 'gemini' ? 'Gemini Web Search' : 'GPT Web Search';
        foreach ([$prompt, $prompt . "\n\nPENTING: jawab dengan daftar JSON saja, tanpa penjelasan, dan pastikan setiap URL berasal dari hasil pencarian."] as $try => $p) {
            try { $items = web_items(web_search_full($p, $domains, $prov), $label, $origin, $social, $L); }
            catch (Throwable $e) { $errs[] = "$label: " . substr($e->getMessage(), 0, 140); $L("  $label gagal: " . substr($e->getMessage(), 0, 140)); break; } // error (kuota/key): langsung ke provider cadangan
            if ($items) return $items;
            if ($try === 0) $L('  tanpa hasil, mencoba sekali lagi dengan instruksi lebih ketat');
        }
    }
    if ($errs && count($errs) === count($provs)) throw new RuntimeException(implode(' | ', $errs));
    return [];
}
function col_gpt(callable $L): array {
    $hari = function_exists('tgl') ? tgl() : date('j F Y');
    $prompt = "Hari ini $hari (WIB). Gunakan web search untuk mencari berita yang sedang ramai/trending HARI INI atau 24 jam terakhir di Indonesia (nasional) dan di berbagai provinsi Indonesia. Beri 15-25 isu dari media berita yang berbeda-beda. "
        . 'Hanya sertakan berita yang benar-benar kamu temukan lewat pencarian, dengan URL artikelnya yang asli (jangan mengarang URL, jangan memakai halaman beranda). '
        . 'Balas HANYA JSON: {"items":[{"title":"judul artikel","url":"","media":"nama media","province":"nama provinsi atau Nasional","published":"tanggal terbit YYYY-MM-DD","snippet":"1 kalimat"}]}';
    return web_collect($prompt, [], false, 'GPT Web Search', $L);
}
/** Platform media sosial dari host URL; null bila bukan platform yang dikenal. */
function social_platform(string $url): ?string {
    $h = preg_replace('/^(www|m|mobile|web|vt|vm)\./', '', strtolower((string)parse_url($url, PHP_URL_HOST)));
    foreach (['Facebook'=>['facebook.com','fb.com','fb.watch'],'Instagram'=>['instagram.com'],'Threads'=>['threads.net','threads.com'],'TikTok'=>['tiktok.com'],'X'=>['x.com','twitter.com'],'YouTube'=>['youtube.com','youtu.be']] as $p => $hosts)
        foreach ($hosts as $d) if ($h === $d || str_ends_with($h, '.' . $d)) return $p;
    return null;
}
/** Postingan media sosial PUBLIK yang terindeks mesin pencari. Bukan crawler: akun privat / balik login tidak terjangkau. */
function col_social_ai(callable $L): array {
    $prompt = 'Hari ini ' . (function_exists('tgl') ? tgl() : date('j F Y')) . ' (WIB). Gunakan web search untuk mencari postingan media sosial PUBLIK yang viral atau ramai dibahas HARI INI tentang isu publik di Indonesia (nasional maupun daerah) di platform: X (x.com), Instagram, Facebook, Threads, dan TikTok. '
        . 'Beri sampai 20 postingan, usahakan beragam platform dan provinsi. Hanya sertakan postingan dengan URL nyata yang kamu temukan (jangan mengarang URL). '
        . 'Balas HANYA JSON: {"items":[{"title":"ringkasan isi postingan dalam 1 kalimat","url":"","platform":"X|Instagram|Facebook|Threads|TikTok","account":"@akun","province":"nama provinsi atau Nasional","snippet":"konteks 1 kalimat"}]}';
    return web_collect($prompt, ['x.com','twitter.com','instagram.com','facebook.com','threads.net','threads.com','tiktok.com'], true, 'X', $L);
}
