<?php
const BLN = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
function tgl(?int $t = null): string { $t ??= time(); return (int)date('j', $t) . ' ' . BLN[(int)date('n', $t) - 1] . ' ' . date('Y', $t); }
function cutoff(string $mod): string { return gmdate(FMT, strtotime($mod)); }

function build_report(string $session, string $mode): string {
    $iss = q('SELECT * FROM issues WHERE approved_at>=? ORDER BY score DESC', [cutoff('-1 day')]);
    $jam = $session === '0930' ? '09:30' : '14:30';
    $L = ['# Laporan Isu Trending Indonesia', tgl() . " · Sesi $jam WIB · " . count($iss) . ' isu terverifikasi', '', '## Isu Nasional'];
    $nas = array_values(array_filter($iss, fn($i) => $i['province'] === 'Nasional'));
    foreach (array_slice($nas, 0, 10) as $i) { $L[] = "### {$i['title']}  (skor {$i['score']}, {$i['category']})"; $L[] = trim((string)$i['summary']); $L[] = ''; }
    if (!$nas) { $L[] = '_Belum ada isu nasional terverifikasi._'; $L[] = ''; }
    $L[] = '## Isu per Provinsi';
    $by = []; foreach ($iss as $i) if ($i['province'] !== 'Nasional') $by[$i['province']][] = $i;
    uasort($by, fn($a, $b) => max(array_column($b, 'score')) <=> max(array_column($a, 'score')));
    foreach ($by as $p => $list) {
        $L[] = "### $p";
        foreach (array_slice($list, 0, 3) as $i) $L[] = "- **{$i['title']}** (skor {$i['score']}, {$i['category']}): " . mb_substr(preg_replace('/\s+/u', ' ', (string)$i['summary']), 0, 300);
        $L[] = '';
    }
    if (!$by) { $L[] = '_Belum ada isu daerah terverifikasi._'; $L[] = ''; }
    if ($mode === 'A') {
        $L[] = '## Belum diverifikasi (akan diperbarui setelah approval)';
        $pend = q("SELECT title,province,media,score FROM sources WHERE status='pending' ORDER BY score DESC LIMIT 15");
        foreach ($pend as $p) $L[] = "- [{$p['province']}] {$p['title']} — {$p['media']} (skor {$p['score']})";
        if (!$pend) $L[] = '_Tidak ada._';
    }
    return implode("\n", $L);
}
function md_inline(string $s): string { $s = htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); $s = preg_replace('/\*\*(.+?)\*\*/', '<b>$1</b>', $s); return preg_replace('/(?<![\w])_(.+?)_(?![\w])/', '<i>$1</i>', $s); }
function to_html(string $md): string {
    $o = ''; $ul = false;
    foreach (explode("\n", $md) as $l) {
        $isli = str_starts_with($l, '- ');
        if ($ul && !$isli) { $o .= '</ul>'; $ul = false; }
        if (str_starts_with($l, '### ')) $o .= '<h3>' . md_inline(substr($l, 4)) . '</h3>';
        elseif (str_starts_with($l, '## ')) $o .= '<h2>' . md_inline(substr($l, 3)) . '</h2>';
        elseif (str_starts_with($l, '# ')) $o .= '<h1>' . md_inline(substr($l, 2)) . '</h1>';
        elseif ($isli) { if (!$ul) { $o .= '<ul>'; $ul = true; } $o .= '<li>' . md_inline(substr($l, 2)) . '</li>'; }
        elseif (trim($l) !== '') $o .= '<p>' . md_inline($l) . '</p>';
    }
    return $o . ($ul ? '</ul>' : '');
}
function print_page(string $md): string {
    return '<!doctype html><html lang="id"><meta charset="utf-8"><title>Laporan Analisaas</title><style>body{font:14px/1.6 Georgia,serif;max-width:780px;margin:30px auto;padding:0 18px;color:#111}h1{font-size:24px}h2{border-bottom:1px solid #ccc;padding-bottom:4px;margin-top:26px}h3{font-size:15px;margin-bottom:4px}.bar{background:#fffbe6;border:1px solid #e6d98a;padding:8px 12px;margin-bottom:16px;font:13px sans-serif}@media print{.bar{display:none}}</style><div class="bar">Pilih <b>Cetak → Simpan sebagai PDF</b> di dialog browser. <button onclick="print()">Cetak / PDF</button></div>' . to_html($md) . '<script>setTimeout(()=>print(),400)</script></html>';
}
function to_docx(string $md): string {
    $w = function (string $t, bool $b = false, int $sz = 22): string { return '<w:p><w:r><w:rPr>' . ($b ? '<w:b/>' : '') . "<w:sz w:val=\"$sz\"/></w:rPr><w:t xml:space=\"preserve\">" . htmlspecialchars($t, ENT_XML1) . '</w:t></w:r></w:p>'; };
    $body = '';
    foreach (explode("\n", $md) as $l) {
        $c = fn($s) => preg_replace('/[*_]{1,2}/', '', $s);
        if (str_starts_with($l, '### ')) $body .= $w($c(substr($l, 4)), true, 26);
        elseif (str_starts_with($l, '## ')) $body .= $w($c(substr($l, 3)), true, 30);
        elseif (str_starts_with($l, '# ')) $body .= $w($c(substr($l, 2)), true, 40);
        elseif (str_starts_with($l, '- ')) $body .= $w('• ' . $c(substr($l, 2)));
        elseif (trim($l) !== '') $body .= $w($c($l));
    }
    $tmp = tempnam(sys_get_temp_dir(), 'dx'); $z = new ZipArchive(); $z->open($tmp, ZipArchive::OVERWRITE);
    $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
    $z->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' . $body . '</w:body></w:document>');
    $z->close(); $d = file_get_contents($tmp); unlink($tmp); return $d;
}
function notify_report(string $md, array $s): array {
    $sent = [];
    if (!empty($s['notify_telegram']) && env('TELEGRAM_BOT_TOKEN') && env('TELEGRAM_CHAT_ID')) { $r = http('POST', 'https://api.telegram.org/bot' . env('TELEGRAM_BOT_TOKEN') . '/sendMessage', ['json'=>['chat_id'=>env('TELEGRAM_CHAT_ID'),'text'=>mb_substr($md, 0, 4000)]]); $sent[] = 'telegram:' . $r[0]; }
    if (!empty($s['notify_webhook']) && env('REPORT_WEBHOOK_URL')) { $r = http('POST', env('REPORT_WEBHOOK_URL'), ['json'=>['title'=>strtok($md, "\n"),'markdown'=>$md]]); $sent[] = 'webhook:' . $r[0]; }
    return $sent;
}
function generate_report(string $session, ?string $mode = null, bool $send = false): int {
    $s = settings(); $mode = $mode ?: $s['report_mode']; $md = build_report($session, $mode);
    $n = count(q('SELECT id FROM issues WHERE approved_at>=?', [cutoff('-1 day')]));
    $id = x('INSERT INTO reports(session,tanggal,mode,konten,n_issues,created_at) VALUES(?,?,?,?,?,?)', [$session, tgl(), $mode, $md, $n, now_utc()]);
    if ($send) notify_report($md, $s);
    return $id;
}
