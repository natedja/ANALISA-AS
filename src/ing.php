<?php
/**
 * Kirim ringkasan isu ke ING Studio Ai (Buat Konten Baru → Prompt & Tema) — tombol "Send proses".
 * Server ke server: POST {ING_STUDIO_URL}/api/inbox.php?a=receive dengan header X-Inbox-Token (= ING_STUDIO_TOKEN,
 * sama dengan 'inbox_token' di app/config.php ING Studio). Balasannya tautan sekali-buka yang dibuka di tab baru.
 */
function ing_url(): string { return rtrim(env('ING_STUDIO_URL'), '/'); }
function ing_ready(): bool { return preg_match('~^https?://~i', ing_url()) === 1 && strlen(env('ING_STUDIO_TOKEN')) >= 32; }

/** Uji koneksi + token (dipakai tombol "Uji" di Pengaturan). Hasil seperti http(): [status, body, error]. */
function ing_ping(): array {
    if (!ing_ready()) return [0, '', 'ING_STUDIO_URL / ING_STUDIO_TOKEN (min. 32 karakter) belum diisi di .env'];
    return http('GET', ing_url() . '/api/inbox.php?a=ping', ['headers'=>['X-Inbox-Token: ' . env('ING_STUDIO_TOKEN')], 'timeout'=>15]);
}

/** Susun muatan dari satu isu. Melempar RuntimeException bila isu belum layak dikirim. */
function ing_payload(int $iid): array {
    $i = one('SELECT * FROM issues WHERE id=?', [$iid]);
    if (!$i) throw new RuntimeException('Isu tidak ditemukan');
    $st = (string)($i['summary_status'] ?? '');
    $sum = trim((string)($i['summary'] ?? ''));
    if (in_array($st, ['pending', 'working'], true)) throw new RuntimeException('Ringkasan masih disusun. Tunggu sampai selesai, lalu kirim lagi.');
    if ($sum === '' || !in_array($st, ['done', 'fallback'], true)) throw new RuntimeException('Ringkasan belum ada. Tekan “Buat ulang ringkasan” dulu, lalu kirim lagi.');
    $src = array_values(array_filter(
        q('SELECT s.* FROM sources s JOIN issue_sources x ON x.source_id=s.id WHERE x.issue_id=? ORDER BY s.score DESC', [$iid]),
        fn($s) => is_content_link((string)$s['url'])));
    return [
        'issue_id'     => (int)$i['id'],
        'title'        => (string)$i['title'],
        'summary'      => $sum,
        'summary_temp' => $st === 'fallback',
        'provinces'    => array_values(array_unique(array_filter(array_column($src, 'province')))) ?: [(string)$i['province']],
        'category'     => (string)$i['category'],
        'sentiment'    => (string)($i['sentiment'] ?: 'netral'),
        'score'        => (int)$i['score'],
        'event_at'     => (string)($i['approved_at'] ?? ''),
        'sources'      => array_map(fn($s) => ['title'=>(string)$s['title'], 'url'=>(string)$s['url'], 'media'=>(string)$s['media'], 'province'=>(string)$s['province']], array_slice($src, 0, 8)),
    ];
}

/** Kirim isu ke ING Studio. Mengembalikan ['ok'=>true,'url'=>tautan pembuka]; melempar RuntimeException berpesan jelas bila gagal. */
function send_to_ing(int $iid): array {
    if (!ing_ready()) throw new RuntimeException('ING Studio belum dikonfigurasi. Isi ING_STUDIO_URL (mis. https://ai.iotomagz.com) dan ING_STUDIO_TOKEN (min. 32 karakter, sama dengan inbox_token di ING Studio) di file .env.');
    $r = http('POST', ing_url() . '/api/inbox.php?a=receive', ['headers'=>['X-Inbox-Token: ' . env('ING_STUDIO_TOKEN')], 'json'=>ing_payload($iid), 'timeout'=>20]);
    [$code, $body, $err] = $r;
    $j = json_decode((string)$body, true);
    $msg = is_array($j) ? (string)($j['error'] ?? '') : '';
    if ($code === 0) throw new RuntimeException('Tidak bisa menghubungi ING Studio' . ($err ? ': ' . $err : '.'));
    if ($code === 401) throw new RuntimeException('Token ditolak ING Studio. Samakan ING_STUDIO_TOKEN dengan inbox_token di app/config.php ING Studio.');
    if ($code === 503) throw new RuntimeException('Fitur kotak masuk belum aktif di ING Studio (isi inbox_token di app/config.php).');
    if ($code === 404) throw new RuntimeException('Endpoint kotak masuk tidak ditemukan di ING Studio. Pastikan file public/api/inbox.php sudah diunggah.');
    if (!ok_status($r) || !is_array($j) || empty($j['url']) || !str_starts_with((string)$j['url'], ing_url() . '/')) throw new RuntimeException('ING Studio menolak kiriman (HTTP ' . $code . ')' . ($msg !== '' ? ': ' . $msg : '.'));
    return ['ok'=>true, 'url'=>(string)$j['url']];
}
