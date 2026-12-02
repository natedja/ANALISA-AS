<?php
/** RANGKUMAN ISU (Top Isu di dashboard Project) — saat sebuah isu/topik diklik, dashboard mengirim daftar ID berita & postingan pada topik itu (sesuai rentang waktu terpilih);
 *  server membuat rangkuman terstruktur lewat AI: apa yang terjadi, dampaknya, dan rekomendasi penanganan / mitigasi. Hasil disimpan (cache) per kumpulan sumber,
 *  jadi membuka isu yang sama lagi tidak memanggil AI lagi; kumpulan sumber berubah (crawling baru / rentang waktu lain) = rangkuman dibuat ulang otomatis. */
const TOPIC_MAX_IDS = 600;      // maks. ID sumber per permintaan
const TOPIC_CONTEXT_ITEMS = 16; // jumlah sumber yang dikirim ke AI

function topic_schema(): void {
    static $done = false; if ($done) return;
    db()->exec('CREATE TABLE IF NOT EXISTS project_topic_summaries(project TEXT NOT NULL, hash TEXT NOT NULL, topic TEXT, n INTEGER, body TEXT, by TEXT, created_at TEXT, PRIMARY KEY(project, hash))');
    $done = true;
}
/** Sumber milik project (bukan contoh / ditolak / sudah dihapus dari project) untuk daftar ID. */
function topic_sources(string $slug, array $ids): array {
    project_schema(); project_excluded_schema();
    $rows = [];
    foreach (array_chunk($ids, 400) as $ch)
        $rows = array_merge($rows, q('SELECT s.id, s.title, s.snippet, s.media, s.origin, s.sentiment, COALESCE(s.published_at,s.fetched_at) ts FROM sources s WHERE s.id IN (' . in_marks($ch) . ") AND s.demo=0 AND s.status!='rejected'
            AND EXISTS (SELECT 1 FROM source_subjects ss WHERE ss.source_id=s.id AND ss.project=?) AND NOT EXISTS (SELECT 1 FROM project_excluded e WHERE e.project=? AND e.source_id=s.id)", [...$ch, $slug, $slug]));
    return $rows;
}
function topic_engagement(array $r): int { $e = project_engagement((string)$r['origin'], (string)$r['snippet']); return (int)($e['lk'] ?? 0) + (int)($e['cm'] ?? 0); }
/** Cuplikan bersih untuk AI: tanpa akhiran "(suka N, komentar M)" dan tautan. */
function topic_clean_snippet(string $s): string {
    $s = (string)preg_replace('/\s*\((?:suka \d+(?:, (?:komentar|balasan) \d+)?|(?:komentar|balasan) \d+)\)\s*$/u', '', $s);
    return trim(mb_substr((string)preg_replace('~\s+|https?://\S+~u', ' ', $s), 0, 260));
}
/** Pilih sumber yang dikirim ke AI: media online terbaru + postingan sosial ber-engagement tertinggi, bergantian supaya dua sudut pandang terwakili. */
function topic_pick(array $rows): array {
    $on = array_values(array_filter($rows, fn($r) => !in_array($r['origin'], SOCIAL, true))); $so = array_values(array_filter($rows, fn($r) => in_array($r['origin'], SOCIAL, true)));
    usort($on, fn($a, $b) => strcmp((string)$b['ts'], (string)$a['ts']));
    usort($so, fn($a, $b) => topic_engagement($b) <=> topic_engagement($a) ?: strcmp((string)$b['ts'], (string)$a['ts']));
    $out = []; $seen = [];
    for ($i = 0; count($out) < TOPIC_CONTEXT_ITEMS && ($i < count($on) || $i < count($so)); $i++)
        foreach ([$on[$i] ?? null, $so[$i] ?? null] as $r) if ($r && count($out) < TOPIC_CONTEXT_ITEMS) { $k = mb_strtolower(mb_substr((string)$r['title'], 0, 60)); if (isset($seen[$k])) continue; $seen[$k] = 1; $out[] = $r; }
    return $out;
}
/** Rangkuman sederhana tanpa AI (API key belum diisi / AI gagal): hanya merangkum angka dan judul yang ada. Tidak mengarang dampak atau saran spesifik. */
function topic_fallback(string $topic, array $pick, array $stat): array {
    $titles = array_map(fn($r) => '“' . trim(mb_substr((string)$r['title'], 0, 110)) . '”', array_slice($pick, 0, 3));
    $neg = $stat['n'] ? round($stat['neg'] * 100 / $stat['n']) : 0;
    return ['terjadi' => 'Isu “' . $topic . '” muncul pada ' . $stat['n'] . ' berita dan postingan (' . $stat['online'] . ' media online, ' . $stat['social'] . ' media sosial). Contoh pemberitaan: ' . implode('; ', $titles) . '.',
            'dampak' => ['Sebaran isu: ' . $stat['n'] . ' tautan; sentimen negatif ' . $neg . '%, positif ' . ($stat['n'] ? round($stat['pos'] * 100 / $stat['n']) : 0) . '%.'],
            'rekomendasi' => ['Rangkuman AI belum tersedia: isi OPENAI_API_KEY atau GEMINI_API_KEY (dan aktifkan providernya di Pengaturan), lalu tekan “Buat ulang rangkuman”.']];
}
function topic_list(array $a, int $max, int $len): array {
    $o = []; foreach ($a as $v) { $v = trim(is_array($v) ? implode(' ', array_map('strval', $v)) : (string)$v); if ($v !== '') $o[] = mb_substr($v, 0, $len); if (count($o) >= $max) break; }
    return $o;
}
/** Rangkuman satu isu. $ids = ID sumber pada isu itu (rentang waktu terpilih). $force = abaikan cache. Mengembalikan terjadi/dampak/rekomendasi + keterangan pembuat. */
function project_topic_summary(string $slug, string $topic, array $ids, bool $force = false): array {
    $p = projects()[$slug] ?? null; if (!$p) throw new InvalidArgumentException('Project tidak ditemukan');
    $topic = trim(mb_substr((string)preg_replace('/\s+/u', ' ', $topic), 0, 160)); if ($topic === '') throw new InvalidArgumentException('Isu tidak valid');
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0))); sort($ids);
    if (!$ids) throw new InvalidArgumentException('Tidak ada berita/postingan pada isu ini');
    if (count($ids) > TOPIC_MAX_IDS) $ids = array_slice($ids, -TOPIC_MAX_IDS);
    topic_schema(); $rows = topic_sources($slug, $ids);
    if (!$rows) throw new InvalidArgumentException('Berita/postingan isu ini tidak ditemukan pada project');
    $hash = sha1(mb_strtolower($topic) . '|' . implode(',', array_column($rows, 'id')));
    if (!$force && ($c = one('SELECT * FROM project_topic_summaries WHERE project=? AND hash=?', [$slug, $hash]))) { $b = json_decode((string)$c['body'], true); if (is_array($b) && !empty($b['terjadi']) && !empty($c['by'])) return $b + ['by' => $c['by'], 'at' => $c['created_at'], 'cached' => true, 'n' => (int)$c['n']]; }
    $stat = ['n' => count($rows), 'online' => 0, 'social' => 0, 'pos' => 0, 'neg' => 0, 'neu' => 0, 'pl' => []];
    foreach ($rows as $r) { in_array($r['origin'], SOCIAL, true) ? $stat['social']++ : $stat['online']++; $stat[['positif' => 'pos', 'negatif' => 'neg'][$r['sentiment']] ?? 'neu']++; if (in_array($r['origin'], SOCIAL, true)) $stat['pl'][$r['origin']] = ($stat['pl'][$r['origin']] ?? 0) + 1; }
    $pick = topic_pick($rows); $subj = implode(', ', array_map(fn($s) => $s['label'], $p['subjects']));
    $ctx = ''; foreach ($pick as $i => $r) { $sn = topic_clean_snippet((string)$r['snippet']); $ctx .= '[' . ($i + 1) . '] ' . (in_array($r['origin'], SOCIAL, true) ? $r['origin'] : 'Media online') . ' · ' . $r['media'] . ' · ' . substr((string)$r['ts'], 0, 10) . ' · sentimen ' . ($r['sentiment'] ?: 'netral') . "\n" . trim((string)$r['title']) . ($sn !== '' && $sn !== trim((string)$r['title']) ? "\n$sn" : '') . "\n\n"; }
    $sys = 'Kamu analis media monitoring untuk dashboard komunikasi publik. Dari daftar judul/cuplikan berita online dan postingan media sosial tentang SATU isu, tulis rangkuman terstruktur dalam bahasa Indonesia yang ringkas dan netral. '
         . 'Gunakan HANYA informasi dari sumber; jangan mengarang angka, nama, atau kejadian. Tulis ulang dengan kata-katamu sendiri (jangan menyalin kalimat panjang). Bila sumber bertentangan atau informasinya tipis, katakan. '
         . 'Rekomendasi adalah saran analitik untuk pihak yang dipantau (bukan pernyataan resmi): konkret, bisa dikerjakan, urut prioritas, disesuaikan dengan arah sentimen. '
         . 'Balas HANYA JSON: {"terjadi":"2-4 kalimat: apa yang terjadi, siapa terlibat, kapan/di mana bila ada","dampak":["2-4 poin dampak atau risiko (reputasi, operasional, publik, pasar) berdasarkan sumber"],"rekomendasi":["3-5 langkah penanganan/mitigasi"]}';
    $user = "Project: {$p['name']} · subjek: $subj\nIsu: $topic\nJumlah tautan: {$stat['n']} (media online {$stat['online']}, media sosial {$stat['social']}). Sentimen: positif {$stat['pos']}, netral {$stat['neu']}, negatif {$stat['neg']}.\n\nSUMBER (contoh terpilih):\n$ctx";
    $by = null; $res = null; $err = [];
    foreach (summary_providers() as $pv) {
        try { $j = chat_json_prov($pv, $sys, $user, 'summary'); $t = trim((string)($j['terjadi'] ?? '')); if ($t === '') { $err[] = ai_name($pv) . ': respons kosong'; continue; }
              $res = ['terjadi' => mb_substr($t, 0, 900), 'dampak' => topic_list((array)($j['dampak'] ?? []), 5, 300), 'rekomendasi' => topic_list((array)($j['rekomendasi'] ?? []), 6, 300)]; $by = ai_name($pv); break; }
        catch (Throwable $e) { $err[] = ai_name($pv) . ': ' . mb_substr($e->getMessage(), 0, 100); }
    }
    if ($res === null) return topic_fallback($topic, $pick, $stat) + ['by' => null, 'at' => now_utc(), 'cached' => false, 'n' => $stat['n'], 'error' => $err ? implode(' | ', $err) : 'API key AI belum diisi / belum diaktifkan'];
    x('INSERT INTO project_topic_summaries(project,hash,topic,n,body,by,created_at) VALUES(?,?,?,?,?,?,?) ON CONFLICT(project,hash) DO UPDATE SET body=excluded.body, by=excluded.by, created_at=excluded.created_at, n=excluded.n', [$slug, $hash, $topic, $stat['n'], json_encode($res, JSON_UNESCAPED_UNICODE), $by, now_utc()]);
    x('DELETE FROM project_topic_summaries WHERE created_at<?', [cutoff('-60 day')]);
    return $res + ['by' => $by, 'at' => now_utc(), 'cached' => false, 'n' => $stat['n']];
}
