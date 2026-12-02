#!/usr/bin/env python3
"""Tes tools/tiktok_pydoll.py dengan Google Chrome + Xvfb SUNGGUHAN terhadap HALAMAN TIRUAN TikTok di 127.0.0.1 (tanpa internet).
Yang diuji: alur Pydoll, gulir & pengumpulan kartu, pemulihan saat tab/browser tertutup atau halaman kosong, captcha/login, komentar,
impor cookie, dan layanan desktop VNC. DOM asli TikTok TIDAK diuji.
Butuh: pydoll-python, Chrome, Xvfb (x11vnc/websockify untuk bagian VNC). Dilewati bila tidak tersedia.
Jalankan: python3 tools/tests/test_tiktok_pydoll.py"""
import asyncio, contextlib, io, json, os, shutil, signal, socket, stat, subprocess, sys, tempfile, threading, time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlparse

TOOLS = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..")
sys.path.insert(0, TOOLS)


def free_port() -> int:
    with socket.socket() as s:
        s.bind(("127.0.0.1", 0))
        return s.getsockname()[1]


TMP = tempfile.mkdtemp(prefix="ttpd_")
DISP = f":{80 + os.getpid() % 15}"
os.environ.update({"TIKTOK_DATA_DIR": TMP, "TIKTOK_PROFILE_DIR": os.path.join(TMP, "profile"), "TIKTOK_DISPLAY": DISP, "TIKTOK_CDP_PORT": str(free_port()),
                   "TIKTOK_VNC_PORT": str(free_port()), "TIKTOK_NOVNC_PORT": str(free_port()), "TIKTOK_VNC_PASSFILE": os.path.join(TMP, "vnc.pass"),
                   "TIKTOK_RESULT_WAIT": "4", "TIKTOK_CAPTCHA_WAIT": "12", "TIKTOK_PAGE_TIMEOUT": "10", "TIKTOK_PROXY": "", "TIKTOK_ENGINE": "pydoll"})

import social_crawl as sc  # noqa: E402
import tiktok_pydoll as tp  # noqa: E402

if not (tp.pydoll_available() and tp.find_chrome() and shutil.which("Xvfb")):
    print("LEWATI: pydoll-python / Chrome / Xvfb tidak tersedia")
    sys.exit(0)

fail = 0


def t(name, ok, d=""):
    global fail
    print(("  PASS " if ok else "  FAIL ") + name + ("" if ok else f"  -> {d}"), flush=True)
    fail += 0 if ok else 1


BASE = 7437000000000000000
HITS: dict[str, int] = {}
HOOKS: dict = {}


def card(i):
    vid = BASE + i * 5000000000
    return (f'<div class="card" id="grid-item-container-{i}"><a href="https://www.tiktok.com/@akun{i}/video/{vid}"><img src="data:," '
            f'alt="Kemenperin resmikan pabrik nomor {i} di Cikarang created by Akun {i} with Akun {i}’s original sound - Akun {i}"></a><div>1.2K</div></div>')


def grid_page(total=30, delay=300):
    # Seperti TikTok: kontainer #grid-main yang digulir, kartu dimuat bertahap, kartu di luar layar dikosongkan.
    cards = json.dumps([card(i) for i in range(total)])
    return f"""<html><body style="margin:0"><div id="grid-main" style="height:600px;overflow-y:auto"></div><script>
const all={cards};let n=0,busy=false;const g=document.getElementById('grid-main');
function add(){{all.slice(n,n+6).forEach(h=>{{const w=document.createElement('div');w.style.height='220px';w.innerHTML=h;g.appendChild(w)}});n+=6;busy=false;
  [...g.children].slice(0,Math.max(0,n-12)).forEach(c=>c.innerHTML='')}}
setTimeout(add,{delay});
g.addEventListener('scroll',()=>{{if(!busy&&n<all.length&&g.scrollTop+g.clientHeight>g.scrollHeight-500){{busy=true;setTimeout(add,250)}}}});
</script></body></html>"""


VIDEO = """<html><body><div data-e2e="video-desc">Kemenperin resmikan pabrik</div><strong data-e2e="like-count">1.2K</strong><strong data-e2e="comment-count">34</strong>
<button onclick="this.remove();show()"><span data-e2e="comment-icon">k</span></button><div id=c></div><script>
function row(u,x,l){return `<div><a data-e2e="comment-username-1" href="/@${u}">${u}</a><p data-e2e="comment-level-${l||1}">${x}</p></div>`}
function show(){setTimeout(()=>{c.innerHTML=row('Siti','Setuju sekali dengan program ini')+row('Budi','Mantap bro lanjutkan terus')+row('Andi','Balasan untuk Budi, setuju banget',2)},300)}
</script></body></html>"""
def apic(user, nick, text, vid=BASE, replies=None):
    return {"cid": str(abs(hash(user + text))), "aweme_id": str(vid), "text": text, "user": {"unique_id": user, "nickname": nick}, "reply_comment": replies}


API_LIST = {"total": 57, "has_more": 0, "comments": [apic("siti.n", "Siti Nurhaliza", "Setuju sekali dengan program ini", replies=[apic("ina", "Ina", "ikut setuju")]),
                                                     apic("budi01", "Budi", "10"), apic("lain", "Lain", "komentar milik video lain", vid=BASE + 5)]}
API_REPLIES = {"total": 3, "comments": [apic("andi", "Andi", "Balasan untuk Budi, setuju banget"), apic("ina", "Ina", "ikut setuju")]}
# halaman video yang memuat komentar lewat API (seperti TikTok); tampilan komentarnya sengaja TIDAK memakai penanda data-e2e
APIVIDEO = f"""<html><body><div data-e2e="video-desc">Video</div><strong data-e2e="like-count">10</strong><div id=c></div><script>
setTimeout(async()=>{{await (await fetch('/api/comment/list/?aweme_id={BASE}&cursor=0')).text();
 const b=document.createElement('div');b.setAttribute('role','button');b.textContent='View 1 reply';
 b.onclick=async()=>{{b.remove();await (await fetch('/api/comment/list/reply/?item_id={BASE}')).text()}};c.appendChild(b)}},300)
</script></body></html>"""
SILENT, DENIED, ZERO = BASE + 11, BASE + 12, BASE + 13


TOGGLE, OTHERTAB, REPLIES = BASE + 21, BASE + 22, BASE + 23


def panel_page(start: str, delay: int) -> str:
    """Panel kanan seperti TikTok: tab Komentar / Anda mungkin suka berupa div biasa, ikon komentar buka-tutup, dan tab 'Komentar' tersembunyi milik panel notifikasi."""
    return f"""<html><body><div data-e2e="inbox-bar" style="visibility:hidden"><div onclick="document.title='inbox'">Komentar</div></div>
<div data-e2e="video-desc">Video</div><button id=ik><span data-e2e="comment-icon">k</span></button><strong data-e2e="comment-count">2</strong>
<div><div id=tk style="width:90px">Komentar</div><div id=ts style="width:150px">Anda mungkin suka</div></div><div id=c></div><script>
let tab='{start}',ready=false;
function draw(){{c.innerHTML=(tab==='k'&&ready)?['ani','budi'].map(u=>`<div><a data-e2e="comment-username-1" href="/@${{u}}">${{u}}</a><p data-e2e="comment-level-1">komentar dari ${{u}}</p></div>`).join(''):''}}
tk.onclick=()=>{{tab='k';ready=false;draw();setTimeout(()=>{{ready=true;draw()}},700)}};ts.onclick=()=>{{tab='s';draw()}};
ik.onclick=()=>{{tab=tab==='k'?'s':'k';draw()}};setTimeout(()=>{{ready=true;draw()}},{delay});
</script></body></html>"""


# 3 komentar induk; balasan dibuka bertahap & lambat ("Lihat 2 balasan" lalu "Lihat 1 lagi"), teks tombol di dalam span
REPLY_PAGE = """<html><body><div data-e2e="video-desc">Video</div><strong data-e2e="comment-count">12</strong><div id=c></div><script>
const row=(u,l)=>{const d=document.createElement('div');d.innerHTML=`<a data-e2e="comment-username-${l}" href="/@${u}">${u}</a><p data-e2e="comment-level-${l}">isi komentar ${u}</p>`;return d};
for(let i=0;i<3;i++){const box=document.createElement('div');box.appendChild(row('induk'+i,1));c.appendChild(box);let step=0;
 const more=document.createElement('div');more.setAttribute('role','button');more.innerHTML='<span>Lihat 2 balasan</span>';box.appendChild(more);let busy=false;
 more.onclick=()=>{if(busy)return;busy=true;setTimeout(()=>{const n=step++;const add=n?[2]:[0,1];add.forEach(k=>box.insertBefore(row('balas'+i+'_'+k,2),more));busy=false;if(n)more.remove();else more.innerHTML='<span>Lihat 1 lagi</span>'},3000)}}
</script></body></html>"""


def quiet_page(count):
    """Halaman video yang tidak menampilkan komentar sama sekali dan tidak memanggil API komentar sendiri."""
    return f'<html><body><div data-e2e="video-desc">Video</div><strong data-e2e="comment-count">{count}</strong></body></html>'


def silent_api(path, query):
    vid = int((query.get("aweme_id") or query.get("item_id"))[0])
    cursor = int(query.get("cursor", ["0"])[0])
    if vid == DENIED:
        return b""
    if vid == ZERO:
        return json.dumps({"status_code": 0, "total": 0, "has_more": 0, "comments": None}).encode()
    if "/reply" in path:
        return json.dumps({"status_code": 0, "has_more": 0, "comments": [apic("rina", "Rina", "balasan lewat API langsung", vid=vid)]}).encode()
    if cursor == 0:
        first = apic("dewi", "Dewi", "komentar halaman pertama", vid=vid)
        first["reply_comment_total"], first["cid"] = 1, "7001"
        return json.dumps({"status_code": 0, "total": 3, "has_more": 1, "cursor": 20, "comments": [first]}).encode()
    return json.dumps({"status_code": 0, "total": 3, "has_more": 0, "cursor": 40, "comments": [apic("eko", "Eko", "komentar halaman kedua", vid=vid)]}).encode()


CLASSDOM = """<html><body><div data-e2e="video-desc">Video</div><strong data-e2e="comment-count">1</strong>
<div class="css-1x-DivCommentItemContainer"><a href="/@tono_91"><span class="css-2-SpanUserName">Tono</span></a><p class="css-3-PCommentText"><span>komentar tanpa penanda data-e2e</span></p></div></body></html>"""
CAPTCHA = '<html><body><div class="captcha-box" style="width:300px;height:200px">Verify to continue</div></body></html>'


def captcha_solved():
    inner = json.dumps(card(1) + card(2))
    return f"""<html><body><div class="captcha-box" id=cp style="width:300px;height:200px">Drag the slider</div><div id="grid-main"></div><script>
setTimeout(()=>{{cp.remove();document.getElementById('grid-main').innerHTML={inner}}},4000)</script></body></html>"""


class H(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def do_GET(self):
        u = urlparse(self.path)
        q = parse_qs(u.query).get("q", [""])[0]
        key = q or u.path
        HITS[key] = HITS.get(key, 0) + 1
        n = HITS[key]
        refuse = HOOKS.get("refuse", {})
        if u.path in refuse and refuse[u.path][1] > 0:   # TikTok membalas kode galat tanpa isi
            code, left = refuse[u.path]
            refuse[u.path] = (code, left - 1)
            self.send_response(code)
            self.send_header("Content-Length", "0")
            self.end_headers()
            return
        if u.path.startswith("/api/comment/list"):
            query = parse_qs(u.query)
            vid = (query.get("aweme_id") or query.get("item_id") or [str(BASE)])[0]
            if vid == str(BASE):
                data = json.dumps(API_REPLIES if "/reply" in u.path else API_LIST).encode()
            else:
                data = silent_api(u.path, query)
            self.send_response(200)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(data)))
            self.end_headers()
            with contextlib.suppress(OSError):
                self.wfile.write(data)
            return
        if u.path.startswith("/panel/"):
            body = panel_page("k", 6500) if u.path.endswith(str(TOGGLE)) else panel_page("s", 200)
        elif u.path.startswith("/replies/"):
            body = REPLY_PAGE
        elif u.path.startswith("/quiet/"):
            body = quiet_page(0 if u.path.endswith(str(ZERO)) else 3)
        elif u.path.startswith("/classdom"):
            body = CLASSDOM
        elif u.path.startswith("/apivideo"):
            body = APIVIDEO
        elif u.path.startswith("/video"):
            body = VIDEO
        elif q == "blank":
            body = "<html><body></body></html>" if n == 1 else grid_page(4)
        elif q == "banyak":
            body = grid_page(150)
        elif q == "errorpage":
            body = "<html><body><h2>Something went wrong</h2></body></html>" if n == 1 else grid_page(4)
        elif q in ("closetab", "killbrowser"):
            if n == 1:
                threading.Timer(1.2, HOOKS[q]).start()
                body = grid_page(4, delay=6000)
            else:
                body = grid_page(4)
        elif q == "captcha":
            body = CAPTCHA
        elif q == "solve":
            body = captcha_solved()
        elif q == "login":
            body = "<html><body>Log in to TikTok</body></html>"
        elif q == "empty":
            body = "<html><body><p>Tidak ada hasil</p></body></html>"
        else:
            body = grid_page(30)
        data = body.encode()
        self.send_response(200)
        self.send_header("Content-Type", "text/html; charset=utf-8")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        with contextlib.suppress(OSError):
            self.wfile.write(data)


srv = ThreadingHTTPServer(("127.0.0.1", 0), H)
threading.Thread(target=srv.serve_forever, daemon=True).start()
WEB = f"http://127.0.0.1:{srv.server_port}"
os.environ["TIKTOK_SEARCH_URL"] = WEB + "/search?q={q}"
sdir = os.path.join(TMP, "social_session")
os.makedirs(sdir)


def close_search_tab():
    for p in tp.cdp_json("/json/list"):
        if p.get("type") == "page" and "closetab" in p.get("url", ""):
            tp.cdp_json("/json/close/" + p["id"])


def chrome_pids():
    out = []
    for pid in os.listdir("/proc"):
        if pid.isdigit():
            try:
                cmd = open(f"/proc/{pid}/cmdline", "rb").read().decode("utf-8", "replace")
            except OSError:
                continue
            if f"--remote-debugging-port={tp.cdp_port()}" in cmd and "--type=" not in cmd:
                out.append(int(pid))
    return out


def kill_chrome():
    for pid in chrome_pids():
        with contextlib.suppress(OSError):
            os.kill(pid, signal.SIGKILL)


HOOKS.update({"closetab": close_search_tab, "killbrowser": kill_chrome})

print("[Fungsi murni]")
now = time.time()
ck = tp.cookie_params([{"name": "sessionid", "value": "abc", "domain": ".tiktok.com", "path": "/", "expires": now + 999, "secure": True, "httpOnly": True, "sameSite": "None"},
                       {"name": "old", "value": "1", "domain": ".tiktok.com", "expires": now - 10}, {"name": "x", "value": "1", "domain": ".eviltiktok.com"}, {"name": "s", "value": "1", "domain": "www.tiktok.com", "expires": -1}])
t("cookie: hanya domain TikTok yang masih berlaku", [c["name"] for c in ck] == ["sessionid", "s"] and "expires" not in ck[1], str(ck))
t("Chrome: sandbox aktif kecuali diminta, port debug hanya 127.0.0.1, tanpa proxy bawaan", "--no-sandbox" not in tp.chrome_command("c", False) and "--remote-debugging-address=127.0.0.1" in tp.chrome_command("c", False) and not any(a.startswith("--proxy") for a in tp.chrome_command("c", False)))
t("has_session: kosong = belum ada", not tp.has_session(sdir))
with open(os.path.join(sdir, "tiktok.json"), "w") as f:
    json.dump({"cookies": [{"name": "sessionid", "value": "UJI", "domain": ".tiktok.com", "path": "/", "expires": now + 999, "secure": True}]}, f)
t("has_session: tiktok.json dikenali", tp.has_session(sdir))


async def on_demand():
    print("[Chrome dinyalakan sesuai kebutuhan]")
    x = tp.TikTok(sdir, time.time() + 900)
    t0 = time.time()
    await x.open()
    try:
        cookies = await x.browser.get_cookies()
        t("cookie tiktok.json diimpor ke profil Chrome", any(c["name"] == "sessionid" and c["value"] == "UJI" for c in cookies), str([c["name"] for c in cookies]))
        t0 = time.time()
        st, items, err = await x.search("kemenperin", 25)
        dt = time.time() - t0
        t(f"pencarian: kartu bertahap di #grid-main digulir & dikumpulkan walau kartu lama dikosongkan (25 video, {dt:.1f} dtk)", st == "ok" and len(items) == 25 and len({i["url"] for i in items}) == 25, f"{st} {len(items)} {err}")
        first = next((i for i in items if i["url"].endswith(f"/video/{BASE}")), None)
        t("teks dari alt gambar tanpa embel-embel 'created by', akun dari URL, tanggal dari ID", bool(first) and first["text"] == "Kemenperin resmikan pabrik nomor 0 di Cikarang" and first["account"] == "akun0" and first["published_at"] == sc.tiktok_published(str(BASE)), str(first))
        began = time.time()
        st, items, err = await x.search("banyak", 200)
        t(f"150 hasil dimuat bertahap terbaca semua (tidak berhenti di belasan) ({time.time() - began:.0f} dtk)", st == "ok" and len(items) == 150, f"{st} {len(items)} {err}")
        began = time.time()
        st, items, err = await x.search("banyak", 1000, 6)
        t("batas waktu per pencarian dipatuhi dan hasil yang sudah terbaca tetap dikembalikan", st == "ok" and 0 < len(items) < 150 and time.time() - began < 25, f"{st} {len(items)} {time.time() - began:.0f} dtk")
        for term, label in (("blank", "halaman kosong dimuat ulang otomatis"), ("errorpage", "'Something went wrong' dimuat ulang otomatis"),
                            ("closetab", "tab ditutup di tengah jalan -> dibuka lagi otomatis"), ("killbrowser", "browser mati di tengah jalan -> dinyalakan ulang otomatis")):
            st, items, err = await x.search(term, 4)
            t(label, st == "ok" and len(items) == 4 and HITS[term] >= 2, f"{st} {len(items)} {err} hit={HITS.get(term)}")
        r = await x.search("captcha", 5)
        t("captcha tanpa VNC -> blocked (tidak diselesaikan otomatis)", r[0] == "blocked" and not r[1], str(r))
        r = await x.search("login", 5)
        t("diminta login -> login_required", r[0] == "login_required", str(r))
        r = await x.search("empty", 5)
        t("halaman tanpa hasil -> no_results", r[0] == "no_results", str(r))
        orig = sc.tiktok_nav_url
        sc.tiktok_nav_url = lambda u: f"{WEB}/video/{BASE}" if orig(u) else None
        try:
            sc.tiktok_nav_url = lambda u: f"{WEB}/video/{DENIED}" if orig(u) else None   # API langsung ditolak: hanya tampilan halaman
            c = await x.comments(f"https://www.tiktok.com/@budi/video/{BASE}")
            sc.tiktok_nav_url = lambda u: f"{WEB}/video/{BASE}" if orig(u) else None
            bad = await x.comments("https://www.facebook.com/x/posts/1")
            sc.tiktok_nav_url = lambda u: f"{WEB}/apivideo/{BASE}" if orig(u) else None
            a = await x.comments(f"https://www.tiktok.com/@budi/video/{BASE}")
            await x.browser.delete_all_cookies()   # keadaan "belum login" yang pasti (tidak bergantung waktu simpan cookie)
            quiet = {}
            for key in (SILENT, DENIED, ZERO):
                sc.tiktok_nav_url = lambda u, k=key: f"{WEB}/quiet/{k}"
                quiet[key] = await x.comments(f"https://www.tiktok.com/@budi/video/{key}")
            sc.tiktok_nav_url = lambda u: f"{WEB}/classdom/{BASE + 14}"
            cd = await x.comments(f"https://www.tiktok.com/@budi/video/{BASE + 14}")
        finally:
            sc.tiktok_nav_url = orig
        t("komentar: panel dibuka, komentar + balasan + statistik terbaca", c[0] == "success" and [v["username"] for v in c[1]] == ["Siti", "Budi", "Andi"] and c[3] == {"likes": 1200, "comments": 34}, str(c))
        got = [(v["username"], v["text"]) for v in a[1]]
        t("komentar lewat jawaban API halaman: komentar, balasan (termasuk yang perlu diklik), komentar pendek; video lain dibuang", a[0] == "success" and got == [("siti.n", "Setuju sekali dengan program ini"), ("ina", "ikut setuju"), ("budi01", "10"), ("andi", "Balasan untuk Budi, setuju banget")], str(a))
        t("komentar API: jumlah total TikTok dan nama tampilan ikut dikirim", a[3] == {"likes": 10, "comments": 57} and a[1][0]["nickname"] == "Siti Nurhaliza", str((a[3], a[1][:1])))
        q = quiet[SILENT]
        got = [(v["username"], v["text"]) for v in q[1]]
        t("komentar tidak tampil di halaman: diambil langsung dari API lewat Chrome (halaman 1, 2, dan balasan)", q[0] == "success" and got == [("dewi", "komentar halaman pertama"), ("eko", "komentar halaman kedua"), ("rina", "balasan lewat API langsung")], str(q))
        q = quiet[DENIED]
        t("TikTok punya komentar tetapi tidak terbaca: dilaporkan error beserta sebabnya, bukan 'kosong'", q[0] == "error" and "3 komentar" in q[2] and "jawaban kosong" in q[2] and "belum login" in q[2] and len(q[2]) <= 300, str(q))
        q = quiet[ZERO]
        t("video tanpa komentar tetap 'success' kosong", q[0] == "success" and q[1] == [] and q[3] == {"comments": 0}, str(q))
        t("komentar tanpa atribut data-e2e terbaca lewat nama kelas", cd[0] == "success" and [(v["username"], v["text"]) for v in cd[1]] == [("tono_91", "komentar tanpa penanda data-e2e")], str(cd))
        t("komentar: tautan bukan TikTok ditolak", bad[0] == "error" and "bukan tautan" in bad[2], str(bad))
        pages = [p for p in tp.cdp_json("/json/list") if p.get("type") == "page"]
        t("tab pekerjaan ditutup setelah dipakai (tidak menumpuk)", len(pages) <= 2 and all(p["url"] == "about:blank" for p in pages), str([p["url"] for p in pages]))
    finally:
        await x.close()
    await asyncio.sleep(1)
    t("mode sesuai kebutuhan: Chrome & Xvfb ditutup setelah selesai", not chrome_pids() and not tp.display_ready(DISP), f"{chrome_pids()} {tp.display_ready(DISP)}")


def wait_for(cond, secs=40):
    end = time.time() + secs
    while time.time() < end:
        try:
            if cond():
                return True
        except Exception:  # noqa: BLE001
            pass
        time.sleep(0.3)
    return False


def pages():
    return [p for p in tp.cdp_json("/json/list") if p.get("type") == "page"]


async def desktop():
    print("[Layanan desktop + VNC]")
    env = {**os.environ, "TIKTOK_HOME_URL": WEB + "/home", "TIKTOK_KEEP_CHROME": "1"}
    sup = subprocess.Popen([sys.executable, os.path.join(TOOLS, "tiktok_pydoll.py"), "desktop"], env=env, stdout=open(os.path.join(TMP, "sup.log"), "w"), stderr=subprocess.STDOUT)
    try:
        t("layanan menyalakan layar virtual + Chrome", wait_for(lambda: tp.display_ready(DISP) and tp.cdp_ws() and tp.supervisor_running()))
        if shutil.which("x11vnc"):
            t("VNC mendengarkan di port yang diatur", wait_for(lambda: tp.port_open(tp.vnc_port())))
            mode = stat.S_IMODE(os.stat(os.environ["TIKTOK_VNC_PASSFILE"]).st_mode)
            with socket.create_connection(("127.0.0.1", tp.vnc_port()), 3) as s:
                s.settimeout(3)
                s.sendall(s.recv(12))
                types = s.recv(16)
            t("VNC wajib kata sandi (bukan tanpa autentikasi) & berkas sandi 600", mode == 0o600 and types and 1 not in types[1:1 + types[0]], f"{oct(mode)} {types!r}")
        if shutil.which("websockify") and os.path.isdir("/usr/share/novnc"):
            t("noVNC (VNC lewat browser) aktif", wait_for(lambda: tp.port_open(tp.novnc_port())))
        t("tab utama dibuka", wait_for(lambda: any("/home" in p["url"] for p in pages())))
        old = pages()
        for p in old[:-1] if len(old) > 1 else []:
            with contextlib.suppress(OSError):   # tab bisa sudah tertutup sendiri
                tp.cdp_json("/json/close/" + p["id"])
        extra = tp.cdp_json("/json/new?about:blank", "PUT")["id"]
        for p in pages():
            if p["id"] != extra:
                with contextlib.suppress(OSError):
                    tp.cdp_json("/json/close/" + p["id"])
        t("tab utama ditutup -> dibuka ulang otomatis", wait_for(lambda: any("/home" in p["url"] for p in pages()), 25), str([p["url"] for p in pages()]))
        before = chrome_pids()
        kill_chrome()
        t("Chrome dimatikan -> dinyalakan ulang otomatis", wait_for(lambda: tp.cdp_ws() and chrome_pids() and chrome_pids() != before), str((before, chrome_pids())))
        pid = chrome_pids()
        x = tp.TikTok(sdir, time.time() + 200)
        await x.open()
        try:
            st, items, err = await x.search("kemenperin", 8)
        finally:
            await x.close()
        await asyncio.sleep(1)
        t("crawler menyambung ke Chrome layanan dan tidak menutupnya", st == "ok" and len(items) == 8 and chrome_pids() == pid and tp.cdp_ws(), f"{st} {len(items)} {err}")
        x = tp.TikTok(sdir, time.time() + 200)
        await x.open()
        try:
            r = await x.search("solve", 2)
        finally:
            await x.close()
        t("captcha dengan VNC aktif: menunggu diselesaikan manusia lalu lanjut", r[0] == "ok" and len(r[1]) == 2 if shutil.which("x11vnc") else r[0] in ("ok", "blocked"), str(r))
        out = io.StringIO()
        os.environ["TIKTOK_SEARCH_URL"] = WEB + "/search?q={q}"
        with contextlib.redirect_stdout(out):
            await sc.run({"session_dir": sdir, "max_seconds": 200, "jobs": [{"id": 1, "platform": "tiktok", "term": "kemenperin", "limit": 6}, {"id": 2, "platform": "tiktok", "term": "blank2", "limit": 3}]})
        res = [json.loads(line) for line in out.getvalue().splitlines() if line.startswith("{")]
        t("social_crawl.run memakai mesin Pydoll; format keluaran untuk PHP tetap", [r["id"] for r in res] == [1, 2] and res[0]["status"] == "ok" and len(res[0]["items"]) == 6 and {"id", "platform", "term", "status", "items", "error"} <= set(res[0]), out.getvalue()[:400])
        c = io.StringIO()
        with contextlib.redirect_stdout(c):
            code = await tp.login_check(sdir)
        t("login-check lolos -> penanda siap dibuat", code == 0 and os.path.isfile(tp.ready_marker()), c.getvalue())
    finally:
        sup.terminate()
        try:
            sup.wait(30)
        except subprocess.TimeoutExpired:
            sup.kill()
    await asyncio.sleep(1)
    t("layanan dihentikan: Chrome, VNC, dan layar ikut berhenti", not chrome_pids() and not tp.port_open(tp.vnc_port()) and not tp.display_ready(DISP), str((chrome_pids(), tp.port_open(tp.vnc_port()), tp.display_ready(DISP))))


async def parked():
    print("[Layanan desktop hemat RAM: Chrome hanya saat dipakai]")
    import browser_queue as bq
    env = {**os.environ, "TIKTOK_HOME_URL": WEB + "/home", "TIKTOK_KEEP_CHROME": "0", "TIKTOK_IDLE_CLOSE": "2"}
    sup = subprocess.Popen([sys.executable, os.path.join(TOOLS, "tiktok_pydoll.py"), "desktop"], env=env, stdout=open(os.path.join(TMP, "sup2.log"), "w"), stderr=subprocess.STDOUT)
    try:
        t("layar & VNC siap tanpa Chrome", wait_for(lambda: tp.supervisor_running() and tp.display_ready(DISP) and tp.port_open(tp.vnc_port())))
        await asyncio.sleep(3)
        t("menganggur: Chrome tidak dijalankan", not chrome_pids(), str(chrome_pids()))
        x = tp.TikTok(sdir, time.time() + 200)
        await x.open()
        try:
            st, items, err = await x.search("kemenperin", 6)
            cookies = await x.browser.get_cookies()
            await x.browser.set_cookies([{"name": "tahan", "value": "ya", "domain": ".tiktok.com", "path": "/", "expires": time.time() + 999}])
        finally:
            await x.close()
        t("crawl TikTok: layanan menyalakan Chrome saat dibutuhkan", st == "ok" and len(items) == 6, f"{st} {len(items)} {err}")
        t("selesai dipakai: Chrome diistirahatkan", wait_for(lambda: not chrome_pids(), 25), str(chrome_pids()))
        x = tp.TikTok(sdir, time.time() + 200)
        await x.open()
        try:
            kept = any(c["name"] == "tahan" for c in await x.browser.get_cookies())
        finally:
            await x.close()
        t("cookie tetap tersimpan setelah Chrome diistirahatkan", kept)
        wait_for(lambda: not chrome_pids(), 25)
        viewer = socket.create_connection(("127.0.0.1", tp.vnc_port()), 3)
        t("penonton VNC tersambung -> Chrome dinyalakan", wait_for(lambda: tp.vnc_viewers() >= 1 and chrome_pids() and tp.cdp_ws(), 25), str((tp.vnc_viewers(), chrome_pids())))
        await asyncio.sleep(4)
        t("selama ditonton Chrome tetap hidup", bool(chrome_pids()))
        viewer.close()
        t("penonton pergi -> Chrome diistirahatkan", wait_for(lambda: not chrome_pids(), 40), str(chrome_pids()))
        turn = bq.Turn("komentar Instagram")
        turn.acquire(5)
        viewer = socket.create_connection(("127.0.0.1", tp.vnc_port()), 3)
        await asyncio.sleep(5)
        t("crawler lain sedang jalan: membuka VNC tidak menyalakan Chrome", not chrome_pids(), str(chrome_pids()))
        turn.release()
        t("crawler lain selesai: Chrome dinyalakan untuk penonton", wait_for(lambda: bool(chrome_pids()), 25))
        viewer.close()
        t0 = time.time()
        await tp.wait_chrome_parked()
        t("browser lain menunggu sampai Chrome TikTok berhenti", not tp.cdp_ws(), f"{time.time() - t0:.1f}")
        x = tp.TikTok(sdir, time.time() + 60)
        await x.open()
        await x.browser.set_cookies([{"name": "akhir", "value": "ya", "domain": ".tiktok.com", "path": "/", "expires": time.time() + 999}])
        await x.close()
        sup.terminate()   # layanan dihentikan/di-restart selagi Chrome masih hidup
        sup.wait(30)
        x = tp.TikTok(sdir, time.time() + 90)
        await x.open()
        try:
            kept = any(c["name"] == "akhir" for c in await x.browser.get_cookies())
        finally:
            await x.close()
        t("cookie tetap tersimpan setelah layanan dihentikan", kept)
    finally:
        sup.terminate()
        try:
            sup.wait(30)
        except subprocess.TimeoutExpired:
            sup.kill()


async def refused():
    print("[TikTok menolak halaman (HTTP galat)]")
    orig = sc.tiktok_nav_url
    url = f"https://www.tiktok.com/@budi/video/{BASE}"
    sc.tiktok_nav_url = lambda u: f"{WEB}/video/{BASE}" if orig(u) else None
    page = f"/video/{BASE}"
    x = tp.TikTok(sdir, time.time() + 600)
    await x.open()
    try:
        def hits():
            return HITS.get(page, 0)

        HOOKS["refuse"] = {page: (403, 1)}
        before = hits()
        r = await x.comments(url)
        t("ditolak sekali: mampir beranda, dicoba lagi, komentar terbaca", r[0] == "success" and len(r[1]) == 3 and hits() - before == 2 and not tp.cooldown_message(), f"{r} {hits() - before}")
        HOOKS["refuse"] = {page: (404, 99)}
        before = hits()
        r = await x.comments(url)
        t("hanya video ditolak (404): pesan jelas dengan kode HTTP, dua percobaan saja, tanpa jeda", r[0] == "error" and "HTTP 404" in r[2] and "beranda terbuka" in r[2] and "NavigationError" not in r[2] and len(r[2]) <= 300 and hits() - before == 2 and not tp.cooldown_message(), f"{r} {hits() - before}")
        HOOKS["refuse"] = {page: (403, 99), "/": (403, 99)}
        before = hits()
        r = await x.comments(url)
        t("beranda ikut ditolak (403): dilaporkan penolakan server, tidak diulang, jeda dipasang", r[0] == "error" and "HTTP 403" in r[2] and "beranda juga ditolak" in r[2] and len(r[2]) <= 300 and hits() - before == 1 and "dijeda sampai" in tp.cooldown_message(), f"{r} {hits() - before}")
        before = hits()
        r = await x.comments(url)
        s = await x.search("kemenperin", 5)
        t("selama jeda: TikTok tidak dihubungi, komentar error & pencarian blocked", r[0] == "error" and "dijeda" in r[2] and s[0] == "blocked" and "dijeda" in s[2] and hits() == before, f"{r} {s}")
        os.environ["TIKTOK_COOLDOWN"] = "0"
        t("TIKTOK_COOLDOWN=0 mematikan jeda", tp.cooldown_message() == "")
        os.environ.pop("TIKTOK_COOLDOWN")
        HOOKS["refuse"] = {"/search": (429, 99), "/": (429, 99)}
        tp.clear_cooldown()
        s = await x.search("kemenperin", 5)
        t("pencarian ditolak 429 -> blocked (kata kunci TikTok berikutnya dihentikan)", s[0] == "blocked" and "HTTP 429" in s[2], str(s))
        HOOKS["refuse"] = {}
        x.ignore_cooldown = True
        r = await x.comments(url)
        t("setelah TikTok menerima lagi: berhasil dan jeda dihapus", r[0] == "success" and not os.path.exists(tp.cooldown_path()), str(r))
    finally:
        await x.close()
    try:
        for name, refuse, expect in (("diagnosa: server ditolak penuh", {page: (403, 99), "/": (403, 99)}, "menolak server ini"),
                                     ("diagnosa: profil ditolak tetapi tamu bisa", {page: (403, 1)}, "sesi/cookie profil bermasalah"),
                                     ("diagnosa: komentar terbaca", {}, "TERBACA")):
            HOOKS["refuse"] = refuse
            out = io.StringIO()
            with contextlib.redirect_stdout(out):
                code = await tp.diagnose(sdir, url)
            text = out.getvalue()
            t(name, code == 0 and "Jendela tamu" in text and expect in text and "UJI" not in text, text)
    finally:
        HOOKS["refuse"] = {}
        sc.tiktok_nav_url = orig
    base = {"status": 200, "error": "", "wall": None, "video": True, "user": "", "known": True, "api": 0, "count": 5}
    t("diagnosa: video terbuka tetapi belum login", "TIDAK login" in tp.diagnosis({"home": base, "video": base}, {"home": base, "video": base}))
    t("diagnosa: login tetapi daftar komentar tidak diberikan", "tidak memberikan daftar komentar" in tp.diagnosis({"home": base, "video": base | {"user": "akun"}}, None))
    bad = base | {"error": "net::ERR_PROXY_CONNECTION_FAILED", "video": False, "api": None, "status": 0}
    t("diagnosa: galat jaringan/proxy dibedakan dari penolakan TikTok", "Jaringan server" in tp.diagnosis({"home": bad, "video": bad}, {"home": bad, "video": bad}))


async def panel():
    print("[Tab Komentar & balasan]")
    orig = sc.tiktok_nav_url
    x = tp.TikTok(sdir, time.time() + 600)
    await x.open()
    try:
        async def run(kind, vid):
            sc.tiktok_nav_url = lambda u: f"{WEB}/{kind}/{vid}"
            return await x.comments(f"https://www.tiktok.com/@budi/video/{vid}")

        r = await run("panel", TOGGLE)
        t("komentar lambat pada panel yang sudah terbuka: tidak terpindah ke 'Anda mungkin suka'", r[0] == "success" and [c["username"] for c in r[1]] == ["ani", "budi"], str(r))
        r = await run("panel", OTHERTAB)
        t("panel berada di 'Anda mungkin suka': tab Komentar yang terlihat diklik (bukan milik notifikasi)", r[0] == "success" and len(r[1]) == 2, str(r))
        began = time.time()
        r = await run("replies", REPLIES)
        names = sorted(c["username"] for c in r[1])
        t(f"semua balasan terbuka walau lambat dan bertahap (3 induk + 9 balasan, {time.time() - began:.0f} dtk)", r[0] == "success" and len(names) == 12 and len(set(names)) == 12, f"{r[0]} {names}")
        d = os.path.join(tp.data_dir(), "social_debug")
        r = await run("quiet", DENIED)
        files = os.listdir(d) if os.path.isdir(d) else []
        t("gagal dari dashboard: tangkapan layar disimpan di data/social_debug", r[0] == "error" and any(f.endswith(".png") for f in files), f"{r[:1]} {files}")
    finally:
        sc.tiktok_nav_url = orig
        await x.close()


async def main():
    await on_demand()
    await panel()
    await refused()
    await desktop()
    await parked()


try:
    asyncio.run(main())
finally:
    kill_chrome()
    srv.shutdown()
if fail and os.environ.get("KEEP_TMP"):
    print("data uji:", TMP)
else:
    shutil.rmtree(TMP, ignore_errors=True)
print("SEMUA LULUS" if not fail else f"{fail} GAGAL")
sys.exit(1 if fail else 0)
