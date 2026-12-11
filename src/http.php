<?php
function http(string $method, string $url, array $o = []): array {
    $r = http_multi([['method'=>$method,'url'=>$url] + $o]);
    return $r[0];
}
/** Banyak request paralel. Tiap elemen: method,url,headers[],json,timeout. Hasil: [status, body, error] per indeks. */
function http_multi(array $reqs): array {
    $mh = curl_multi_init(); $hs = [];
    foreach ($reqs as $i => $r) {
        $c = curl_init($r['url']);
        $ua = ['User-Agent: Analisaas/0.1 (+monitoring isu publik)']; foreach (($r['headers'] ?? []) as $hh) if (stripos($hh, 'User-Agent:') === 0) { $ua = []; break; } // User-Agent yang diberi pemanggil menggantikan bawaan
        $h = array_merge($ua, $r['headers'] ?? []);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>true, CURLOPT_MAXREDIRS=>5,
            CURLOPT_TIMEOUT=>$r['timeout'] ?? 20, CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_CUSTOMREQUEST=>$r['method'] ?? 'GET', CURLOPT_ENCODING=>'']);
        if (isset($r['json'])) { $h[] = 'Content-Type: application/json'; curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($r['json'], JSON_UNESCAPED_UNICODE)); }
        curl_setopt($c, CURLOPT_HTTPHEADER, $h);
        curl_multi_add_handle($mh, $c); $hs[$i] = $c;
    }
    do { $st = curl_multi_exec($mh, $act); if ($act) curl_multi_select($mh, 1.0); } while ($act && $st === CURLM_OK);
    $out = [];
    foreach ($hs as $i => $c) {
        $out[$i] = [curl_getinfo($c, CURLINFO_RESPONSE_CODE), (string)curl_multi_getcontent($c), curl_error($c)];
        curl_multi_remove_handle($mh, $c); curl_close($c);
    }
    curl_multi_close($mh);
    return $out;
}
function ok_status(array $r): bool { return $r[0] >= 200 && $r[0] < 300; }
