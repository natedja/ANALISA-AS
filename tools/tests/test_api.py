"""Tes API: python3 test_api.py <root proyek>  (menjalankan php -S di salinan proyek)"""
import sys, os, json, time, sqlite3, subprocess, urllib.request, urllib.parse, shutil, datetime as dt
root = sys.argv[1]
fails = 0
def t(name, ok, detail=''):
    global fails
    print(('  PASS ' if ok else '  FAIL ') + name + ('' if ok else f'  -> {detail}'))
    if not ok: fails += 1
PORT = 8099
srv = subprocess.Popen(['php', '-S', f'127.0.0.1:{PORT}', '-t', f'{root}/public'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
time.sleep(1)
def api(path, method='GET', body=None):
    a, _, b = path.partition('?')
    url = f'http://127.0.0.1:{PORT}/api.php?r={a}' + ('&' + b if b else '')
    req = urllib.request.Request(url, method=method, data=json.dumps(body).encode() if body is not None else None, headers={'Content-Type': 'application/json'})
    try:
        with urllib.request.urlopen(req, timeout=60) as r: return r.status, json.loads(r.read())
    except urllib.error.HTTPError as e: return e.code, json.loads(e.read() or b'{}')
try:
    api('meta')
    db = sqlite3.connect(f'{root}/data/analisaas.db'); db.execute('PRAGMA busy_timeout=8000')
    F = '%Y-%m-%dT%H:%M:%SZ'; now = dt.datetime.now(dt.timezone.utc)
    ago = lambda h: (now - dt.timedelta(hours=h)).strftime(F)
    def src(title, prov, origin, status='pending', pub_h=1, cluster=None, media='M'):
        c = db.execute("INSERT INTO sources(url,title,snippet,media,published_at,origin,province,category,sentiment,cluster,score,status,session,fetched_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            (f'http://127.0.0.1:1/{title.replace(" ","-")}-{time.time_ns()}', title, '', media, ago(pub_h), origin, prov, 'Lainnya', 'netral', cluster, 70, status, '0930', ago(pub_h)))
        return c.lastrowid
    def issue(title, prov, pub_h):
        sid = src(title, prov, 'RSS', 'approved', pub_h)
        i = db.execute("INSERT INTO issues(title,province,category,score,summary,summary_status,status,approved_by,approved_at,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)",
            (title, prov, 'Lainnya', 60, 'x', 'done', 'approved', 'T', ago(0), ago(0))).lastrowid
        db.execute('INSERT INTO issue_sources VALUES(?,?)', (i, sid)); return i

    print('[filter waktu isu: 12j / 24j / 3h / 7h / 14h / 30h / semua]')
    ages = [6, 18, 48, 120, 240, 480, 960]          # jam sejak berita terbit; semuanya BARU disetujui
    for k, h in enumerate(ages): issue(f'Isu umur {h} jam', 'Jawa Barat' if k % 2 == 0 else 'Jawa Timur', h)
    db.commit()
    for hrs, exp in [(12, 1), (24, 2), (72, 3), (168, 4), (336, 5), (720, 6), (0, 7)]:
        s, r = api(f'issues?hours={hrs}'); t(f'hours={hrs} -> {exp} isu', s == 200 and len(r) == exp, f'status {s}, dapat {len(r) if isinstance(r, list) else r}')
    s, r = api('issues?hours=24&province=Jawa+Timur'); t('province + hours 24 (Jatim): isu Jabar tidak bocor', s == 200 and all(x['province'] == 'Jawa Timur' for x in r) and len(r) == 1, str(r)[:200])
    s, r = api('issues?hours=0&province=Jawa+Barat'); t('province Jabar semua waktu: 4 isu, semuanya Jabar', s == 200 and len(r) == 4 and all(x['province'] == 'Jawa Barat' for x in r), str(len(r)))
    s, m = api('map?hours=24'); c = m.get('counts', {}); t('map hours=24: Jabar 1 (umur 6j), Jatim 1 (umur 18j)', c.get('Jawa Barat', {}).get('issues') == 1 and c.get('Jawa Timur', {}).get('issues') == 1, str(c))
    s, m = api('map?hours=12'); c = m.get('counts', {}); t('map hours=12: hanya Jabar 1', c.get('Jawa Barat', {}).get('issues') == 1 and 'Jawa Timur' not in c, str(c))

    print('[approve: isu tidak boleh memuat sumber lintas provinsi]')
    a = src('Banjir A', 'Jawa Barat', 'RSS', cluster='Banjir X'); b = src('Banjir B', 'Jawa Timur', 'RSS', cluster='Banjir X'); c2 = src('Banjir C', 'Jawa Barat', 'RSS', cluster='Banjir X'); db.commit()
    s, r = api('sources/approve', 'POST', {'ids': [a, b, c2]}); t('approve 3 sumber (klaster sama, 2 provinsi) -> 2 isu', s == 200 and len(r.get('issues', [])) == 2, str((s, r)))
    time.sleep(1.5)
    got = {}
    for iid in r.get('issues', []):
        s2, d = api(f'issues/{iid}'); got[d['province']] = sorted(x['province'] for x in d['sources'])
    t('isu Jabar hanya berisi sumber Jabar', got.get('Jawa Barat') == ['Jawa Barat', 'Jawa Barat'], str(got))
    t('isu Jatim hanya berisi sumber Jatim', got.get('Jawa Timur') == ['Jawa Timur'], str(got))
    d1 = src('Gabung D', 'Jawa Barat', 'RSS'); e1 = src('Gabung E', 'Jawa Timur', 'RSS'); db.commit()
    s, r = api('sources/approve', 'POST', {'ids': [d1, e1], 'merge': True, 'title': 'Gabungan'}); t('gabung sumber beda provinsi ditolak (400)', s == 400, str((s, r)))
    still = db.execute("SELECT COUNT(*) FROM sources WHERE id IN (?,?) AND status='pending'", (d1, e1)).fetchone()[0]; t('sumber yang gagal digabung tetap pending', still == 2, str(still))
    f1 = src('Gabung F', 'Bali', 'RSS'); g1 = src('Gabung G', 'Bali', 'RSS'); db.commit()
    s, r = api('sources/approve', 'POST', {'ids': [f1, g1], 'merge': True, 'title': 'Gabungan Bali'}); t('gabung sumber satu provinsi tetap bisa', s == 200 and len(r.get('issues', [])) == 1, str((s, r)))
    time.sleep(1.5)

    print('[media sosial: menu terpisah, hitungan terpisah]')
    for p, h in [('Facebook', 2), ('Instagram', 3), ('Threads', 5), ('TikTok', 30), ('X', 1)]: src(f'Post {p}', 'DKI Jakarta', p, 'pending', h, media='@akun')
    db.commit()
    s, r = api('sources?channel=social&status=pending'); t('channel=social hanya platform sosial', s == 200 and len(r) == 5 and all(x['origin'] in ('Facebook', 'Instagram', 'Threads', 'TikTok', 'X') for x in r), str([x['origin'] for x in r]))
    s, r = api('sources?channel=online&status=pending'); t('channel=online tidak memuat sosial', s == 200 and r and all(x['origin'] not in ('Facebook', 'Instagram', 'Threads', 'TikTok', 'X') for x in r), str([x['origin'] for x in r]))
    s, r = api('sources?channel=social&status=pending&hours=12'); t('sources hours=12 (sosial) -> 4 post (TikTok 30j gugur)', s == 200 and len(r) == 4, str(len(r)))
    s, r = api('sources?channel=social&origin=X'); t('filter platform X', s == 200 and len(r) == 1 and r[0]['origin'] == 'X', str(len(r)))
    s, st = api('stats'); n_on = db.execute("SELECT COUNT(*) FROM sources WHERE status='pending' AND origin NOT IN ('Facebook','Instagram','Threads','TikTok','X')").fetchone()[0]
    t('stats.pending = antrian media online saja', st.get('pending') == n_on, f"{st.get('pending')} vs {n_on}")
    t('stats.social_captured (24 jam) = 4', st.get('social_captured') == 4, str(st.get('social_captured')))
    t('stats.social_pending = 4 (pending di jendela 24 jam yang sama dgn kartu)', st.get('social_pending') == 4, str(st.get('social_pending')))
    n24 = len(api('issues?hours=24')[1]); t('stats.verified_today = jumlah isu pada filter 24 jam (kartu = halaman tujuan)', st.get('verified_today') == n24, f"{st.get('verified_today')} vs {n24}")
    s, mt = api('meta'); t('meta.pending (online) & meta.pending_social terpisah', mt.get('pending') == n_on and mt.get('pending_social') == 5, f"{mt.get('pending')}/{mt.get('pending_social')}")
finally:
    srv.terminate()
print(f'\n{fails} GAGAL' if fails else '\nSEMUA LULUS'); sys.exit(1 if fails else 0)
