<?php
function demo_seed(): int {
    if (one('SELECT id FROM sources WHERE demo=1 LIMIT 1')) return 0;
    $D = $GLOBALS['DATA']; $n = 0; $ins = 'INSERT OR IGNORE INTO sources(url,title,snippet,media,published_at,origin,province,category,sentiment,cluster,score,status,session,fetched_at,demo) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,1)';
    foreach ($D['SRC'] as $i => [$t, $m, $p, $o, $c, $s]) { x($ins, ["https://contoh.invalid/sumber/$i", $t, 'Cuplikan contoh.', $m, now_utc(), $o, $p, $c, 'netral', $t, $s, 'pending', '0930', now_utc()]); $n++; }
    foreach ($D['ISS'] as $k => [$t, $p, $c, $s, $ns]) {
        $iid = x('INSERT INTO issues(title,province,category,score,summary,summary_status,status,approved_by,approved_at,created_at,demo) VALUES(?,?,?,?,?,?,?,?,?,?,1)', [$t, $p, $c, $s, $D['SUM'], 'done', 'approved', 'Admin (contoh)', now_utc(), now_utc()]);
        for ($j = 0; $j < min($ns, 3); $j++) {
            $sid = x($ins, ["https://contoh.invalid/isu/$k/$j", "$t (laporan " . ($j + 1) . ')', 'Cuplikan contoh.', ['Contoh Media Nasional', 'Contoh Portal Daerah', 'Data tren ilustratif'][$j], now_utc(), ['News API', 'RSS', 'Google Trends'][$j], $p, $c, 'netral', $t, $s, 'approved', '0930', now_utc()]);
            x('INSERT OR IGNORE INTO issue_sources VALUES(?,?)', [$iid, $sid]);
        }
    }
    return $n;
}
function demo_clear(): void {
    foreach (q('SELECT id FROM issues WHERE demo=1') as $r) x('DELETE FROM issue_sources WHERE issue_id=?', [$r['id']]);
    x('DELETE FROM issues WHERE demo=1'); x('DELETE FROM sources WHERE demo=1');
}
