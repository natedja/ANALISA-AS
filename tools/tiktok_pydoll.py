#!/usr/bin/env python3
"""
Mesin crawling TikTok: Pydoll + Google Chrome (Linux) di layar virtual (Xvfb) yang bisa dilihat/dikendalikan lewat VNC. TIDAK RESMI dan rapuh.

Dipakai otomatis oleh tools/social_crawl.py untuk pencarian dan komentar TikTok (TIKTOK_ENGINE=pydoll, bawaan). Platform lain tetap memakai Playwright.

Dua cara Chrome berjalan:
  1) Layanan desktop (disarankan): `tiktok_pydoll.py desktop` menjaga Xvfb + Chrome + x11vnc + noVNC tetap hidup (systemd: lihat deploy/).
     Tab/jendela yang tertutup, Chrome yang mati atau macet dibuka ulang otomatis. Crawler tersambung ke Chrome ini (tanpa waktu buka browser).
  2) Sesuai kebutuhan: bila layanan tidak berjalan, crawler menyalakan Xvfb + Chrome sendiri lalu menutupnya setelah selesai (tanpa VNC).

Perintah:
  python3 tools/tiktok_pydoll.py desktop            # layanan desktop virtual (jalan terus)
  python3 tools/tiktok_pydoll.py open [URL]         # buka halaman di Chrome layanan (mis. untuk login manual lewat VNC)
  python3 tools/tiktok_pydoll.py login-check        # uji pencarian; bila lolos, TikTok ditandai siap dipakai ▶ Run
  python3 tools/tiktok_pydoll.py check              # cek Pydoll, Chrome, Xvfb, VNC, dan sesi
  python3 tools/tiktok_pydoll.py diagnose <tautan>  # cari sebab video/komentar ditolak: profil crawler dibandingkan jendela tamu

Pengaturan (.env, semuanya opsional): lihat bagian "Crawler TikTok" di .env.example.
Captcha/verifikasi TIDAK diselesaikan otomatis: bila muncul, crawler menunggu TIKTOK_CAPTCHA_WAIT detik supaya Anda menyelesaikannya lewat VNC.
"""
from __future__ import annotations

import argparse
import asyncio
import fcntl
import json
import logging
import os
import random
import re
import secrets
import shutil
import signal
import socket
import subprocess
import sys
import time
import urllib.request
from urllib.parse import quote, urlsplit

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)
if HERE not in sys.path:
    sys.path.insert(0, HERE)

import social_crawl as sc  # noqa: E402  (ekstraksi, pembersih teks, dan aturan penghalang dipakai bersama)


def load_env_file(path: str = os.path.join(ROOT, ".env")) -> None:
    """Baca TIKTOK_* dari .env (layanan systemd tidak lewat PHP). Variabel yang sudah ada di environment tidak ditimpa."""
    try:
        with open(path, encoding="utf-8") as f:
            for line in f:
                m = re.match(r"^\s*(TIKTOK_[A-Z0-9_]+|COMMENTS_CHROME_PATH)\s*=\s*(.*?)\s*$", line)
                if not m:
                    continue
                v = m.group(2)
                if len(v) >= 2 and v[0] == v[-1] and v[0] in "\"'":
                    v = v[1:-1]
                else:
                    v = re.sub(r"(^|\s+)#.*$", "", v).strip()
                if v and not os.environ.get(m.group(1)):
                    os.environ[m.group(1)] = v
    except OSError:
        pass


load_env_file()
logging.getLogger("pydoll").setLevel(logging.CRITICAL)   # galat sambungan sudah ditangani & dicatat di sini


def cfg(name: str, default: str = "") -> str:
    return (os.environ.get(name) or "").strip() or default


def num(name: str, default: int, lo: int = 0, hi: int = 10**9) -> int:
    try:
        return max(lo, min(hi, int(cfg(name, str(default)))))
    except ValueError:
        return default


def log(*a) -> None:
    print(*a, file=sys.stderr, flush=True)


def data_dir() -> str:
    return cfg("TIKTOK_DATA_DIR", os.path.join(ROOT, "data"))


def profile_dir() -> str:
    return cfg("TIKTOK_PROFILE_DIR", os.path.join(data_dir(), "tiktok_profile"))


def ready_marker() -> str:
    return os.path.join(profile_dir(), ".analisaas_ready")


def display_name() -> str:
    return cfg("TIKTOK_DISPLAY", ":99")


def cdp_port() -> int:
    return num("TIKTOK_CDP_PORT", 9333, 1024, 65535)


def vnc_port() -> int:
    return num("TIKTOK_VNC_PORT", 5999, 0, 65535)


def novnc_port() -> int:
    return num("TIKTOK_NOVNC_PORT", 6099, 0, 65535)


def pydoll_available() -> bool:
    try:
        import pydoll  # noqa: F401
        from pydoll.browser.chromium import Chrome  # noqa: F401
        return True
    except Exception:  # noqa: BLE001
        return False


def has_session(session_dir: str) -> bool:
    """Ada sesi login: berkas tiktok.json (cara lama, cookie diimpor) ATAU profil Chrome yang sudah lolos `login-check`."""
    return os.path.isfile(os.path.join(session_dir, "tiktok.json")) or os.path.isfile(ready_marker())


# ---------- proses: layar virtual, Chrome, VNC ----------
def find_chrome() -> str | None:
    cands = [cfg("TIKTOK_CHROME_PATH"), cfg("COMMENTS_CHROME_PATH")]
    cands += [shutil.which(n) or "" for n in ("google-chrome", "google-chrome-stable")]
    cands += ["/opt/google/chrome/chrome", "/opt/chrome-linux64/chrome"]
    cands += [shutil.which(n) or "" for n in ("chromium", "chromium-browser")]
    return next((c for c in cands if c and os.path.isfile(c) and os.access(c, os.X_OK)), None)


def port_open(port: int) -> bool:
    if not port:
        return False
    try:
        with socket.create_connection(("127.0.0.1", port), timeout=0.5):
            return True
    except OSError:
        return False


def display_ready(disp: str) -> bool:
    n = disp.split(":")[-1].split(".")[0]
    path = f"/tmp/.X11-unix/X{n}"
    for target in (path, "\0" + path):  # soket berkas atau abstrak
        s = socket.socket(socket.AF_UNIX)
        s.settimeout(0.5)
        try:
            s.connect(target)
            return True
        except OSError:
            continue
        finally:
            s.close()
    return False


def spawn(cmd: list[str], logname: str, env: dict | None = None) -> subprocess.Popen:
    os.makedirs(data_dir(), exist_ok=True)
    path = os.path.join(data_dir(), logname)
    if os.path.isfile(path) and os.path.getsize(path) > 5_000_000:
        os.replace(path, path + ".1")
    with open(path, "ab") as out:
        return subprocess.Popen(cmd, stdin=subprocess.DEVNULL, stdout=out, stderr=subprocess.STDOUT, env=env, start_new_session=True)


def stop_proc(proc: subprocess.Popen | None, wait: float = 8.0) -> None:
    if proc is None or proc.poll() is not None:
        return
    try:
        os.killpg(proc.pid, signal.SIGTERM)
        proc.wait(timeout=wait)
    except subprocess.TimeoutExpired:
        try:
            os.killpg(proc.pid, signal.SIGKILL)
            proc.wait(timeout=5)
        except (OSError, subprocess.TimeoutExpired):
            pass
    except OSError:
        pass


def start_xvfb() -> subprocess.Popen:
    exe = shutil.which("Xvfb")
    if not exe:
        raise RuntimeError("Xvfb belum terpasang (apt install xvfb)")
    disp = display_name()
    proc = spawn([exe, disp, "-screen", "0", cfg("TIKTOK_SCREEN", "1366x900x24"), "-nolisten", "tcp"], "tiktok_xvfb.log")
    for _ in range(50):
        if display_ready(disp):
            return proc
        if proc.poll() is not None:
            break
        time.sleep(0.2)
    stop_proc(proc)
    raise RuntimeError(f"Layar virtual {disp} gagal dinyalakan (lihat data/tiktok_xvfb.log; ganti TIKTOK_DISPLAY bila nomor sudah dipakai user lain)")


def cdp_json(path: str, method: str = "GET", timeout: float = 3.0):
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))  # jangan pernah lewat proxy
    req = urllib.request.Request(f"http://127.0.0.1:{cdp_port()}{path}", method=method)
    with opener.open(req, timeout=timeout) as r:
        body = r.read().decode("utf-8", "replace")
    try:
        return json.loads(body)
    except ValueError:
        return body


def cdp_ws() -> str | None:
    try:
        return cdp_json("/json/version").get("webSocketDebuggerUrl")
    except Exception:  # noqa: BLE001
        return None


def quit_chrome(proc: subprocess.Popen | None) -> None:
    """Tutup Chrome lewat perintah Browser.close supaya cookie (sesi login) sempat tersimpan ke profil; SIGTERM saja bisa membuang cookie terbaru."""
    if proc is None or proc.poll() is not None:
        return
    ws = cdp_ws()
    if ws:
        try:
            import websockets
            from websockets.sync.client import connect
            extra = {"proxy": None} if int(websockets.__version__.split(".")[0]) >= 15 else {}
            with connect(ws, open_timeout=5, close_timeout=2, max_size=None, **extra) as c:
                c.send(json.dumps({"id": 1, "method": "Browser.close"}))
                c.recv(timeout=5)
        except Exception:  # noqa: BLE001  koneksi memang bisa terputus saat Chrome menutup
            pass
        try:
            proc.wait(timeout=12)
        except subprocess.TimeoutExpired:
            pass
    stop_proc(proc)


def chrome_command(exe: str, no_sandbox: bool, start_url: str = "about:blank") -> list[str]:
    w, h = (cfg("TIKTOK_SCREEN", "1366x900x24").split("x") + ["900"])[:2]
    cmd = [exe, f"--user-data-dir={profile_dir()}", "--remote-debugging-address=127.0.0.1", f"--remote-debugging-port={cdp_port()}",
           "--no-first-run", "--no-default-browser-check", "--hide-crash-restore-bubble", "--password-store=basic", "--disable-dev-shm-usage", "--disable-gpu",
           "--lang=id-ID", f"--window-size={w},{h}", "--window-position=0,0", "--autoplay-policy=user-gesture-required",
           "--disable-background-timer-throttling", "--disable-renderer-backgrounding", "--disable-backgrounding-occluded-windows"]
    if no_sandbox:
        cmd.append("--no-sandbox")
    if cfg("TIKTOK_PROXY"):
        cmd.append("--proxy-server=" + cfg("TIKTOK_PROXY"))
    cmd += cfg("TIKTOK_CHROME_ARGS").split()
    cmd.append(start_url)
    return cmd


def launch_chrome(start_url: str = "about:blank") -> subprocess.Popen:
    """Nyalakan Chrome di layar virtual dan tunggu port debug siap. Bila sandbox Chrome tidak bisa dipakai di server ini, ulangi dengan --no-sandbox."""
    exe = find_chrome()
    if not exe:
        raise RuntimeError("Google Chrome tidak ditemukan: pasang google-chrome-stable atau isi TIKTOK_CHROME_PATH")
    if port_open(cdp_port()):
        raise RuntimeError(f"Port debug {cdp_port()} dipakai proses lain (ganti TIKTOK_CDP_PORT)")
    os.makedirs(profile_dir(), mode=0o700, exist_ok=True)
    env = {**os.environ, "DISPLAY": display_name(), "TZ": "Asia/Jakarta", "LANGUAGE": "id_ID"}
    forced = cfg("TIKTOK_NO_SANDBOX") == "1" or (hasattr(os, "geteuid") and os.geteuid() == 0)
    for no_sandbox in ([True] if forced else [False, True]):
        proc = spawn(chrome_command(exe, no_sandbox, start_url), "tiktok_chrome.log", env)
        end = time.time() + num("TIKTOK_START_TIMEOUT", 30, 5, 120)
        while time.time() < end and proc.poll() is None:
            if cdp_ws():
                if no_sandbox and not forced:
                    log("tiktok: Chrome berjalan dengan --no-sandbox (sandbox tidak tersedia di server ini)")
                return proc
            time.sleep(0.25)
        stop_proc(proc)
    raise RuntimeError("Chrome gagal dijalankan (lihat data/tiktok_chrome.log)")


class Lock:
    def __init__(self, name: str):
        self.path = os.path.join(data_dir(), name)
        self.fh = None

    def acquire(self) -> bool:
        os.makedirs(data_dir(), exist_ok=True)
        fh = open(self.path, "a")
        try:
            fcntl.flock(fh, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            fh.close()
            return False
        self.fh = fh
        return True

    def release(self) -> None:
        if self.fh:
            fcntl.flock(self.fh, fcntl.LOCK_UN)
            self.fh.close()
            self.fh = None


def supervisor_running() -> bool:
    return lock_held("tiktok_desktop.lock")


def lock_held(name: str) -> bool:
    """Apakah kunci dipegang proses lain (diperiksa dengan kunci bersama, tidak merebutnya)."""
    try:
        fh = open(os.path.join(data_dir(), name), "r")
    except OSError:
        return False
    with fh:
        try:
            fcntl.flock(fh, fcntl.LOCK_SH | fcntl.LOCK_NB)
        except OSError:
            return True
        fcntl.flock(fh, fcntl.LOCK_UN)
    return False


def vnc_viewers() -> int:
    """Jumlah penonton VNC yang sedang tersambung (popup di dashboard lewat noVNC, atau klien VNC lewat SSH)."""
    port, n = vnc_port(), 0
    if not port:
        return 0
    for path in ("/proc/net/tcp", "/proc/net/tcp6"):
        try:
            with open(path) as f:
                rows = f.read().split("\n")[1:]
        except OSError:
            continue
        for row in rows:
            c = row.split()
            if len(c) > 3 and c[3] == "01" and int(c[1].rsplit(":", 1)[1], 16) == port:
                n += 1
    return n


def keep_path() -> str:
    return os.path.join(data_dir(), "tiktok_keep_until")


def keep_requested() -> bool:
    try:
        with open(keep_path()) as f:
            return float(f.read().strip()) > time.time()
    except (OSError, ValueError):
        return False


def request_chrome(seconds: int) -> None:
    os.makedirs(data_dir(), exist_ok=True)
    with open(keep_path(), "w") as f:
        f.write(str(int(time.time() + seconds)))


def other_crawler_active() -> bool:
    """Ada giliran antrian yang sedang berjalan tetapi bukan memakai browser TikTok."""
    try:
        import browser_queue
    except ImportError:
        return False
    return any(t.get("state") == "active" for t in browser_queue.tickets()) and not lock_held("tiktok_browser.lock")


async def wait_chrome_parked(timeout: float = 20.0) -> None:
    """Sebelum browser lain dinyalakan: tunggu layanan desktop menghentikan Chrome TikTok (kecuali sedang ditonton / diminta tetap hidup)."""
    if cfg("TIKTOK_KEEP_CHROME") == "1" or not supervisor_running():
        return
    end = time.time() + timeout
    while time.time() < end and cdp_ws() is not None and not vnc_viewers() and not keep_requested():
        await asyncio.sleep(0.5)


# ---------- layanan desktop (VNC) dengan pemulihan otomatis ----------
def ensure_vnc_pass() -> str:
    """Berkas kata sandi VNC. x11vnc TIDAK pernah dijalankan tanpa kata sandi."""
    path = cfg("TIKTOK_VNC_PASSFILE", os.path.join(data_dir(), "tiktok_vnc.pass"))
    if os.path.isfile(path):
        return path
    pw = cfg("TIKTOK_VNC_PASSWORD") or secrets.token_urlsafe(6)[:8]
    os.makedirs(os.path.dirname(path), exist_ok=True)
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as f:
        f.write(pw[:8] + "\n")
    log(f"tiktok: kata sandi VNC dibuat di {path} (baca dengan: cat {path})")
    return path


class Desktop:
    def __init__(self):
        self.procs: dict[str, subprocess.Popen | None] = {"xvfb": None, "wm": None, "vnc": None, "novnc": None, "chrome": None}
        self.chrome_fail = 0
        self.home_id: str | None = None
        self.stop = False
        self.restarts: dict[str, int] = {}
        self.idle_since: float | None = None

    def alive(self, k: str) -> bool:
        p = self.procs[k]
        return p is not None and p.poll() is None

    def started(self, k: str, proc: subprocess.Popen) -> None:
        self.procs[k] = proc
        self.restarts[k] = self.restarts.get(k, 0) + 1
        log(f"tiktok desktop: {k} dinyalakan (ke-{self.restarts[k]}, pid {proc.pid})")

    def tick(self) -> None:
        disp = display_name()
        if not display_ready(disp):
            for k in ("chrome", "vnc", "wm"):  # semuanya bergantung pada layar
                stop_proc(self.procs[k])
                self.procs[k] = None
            stop_proc(self.procs["xvfb"])
            self.started("xvfb", start_xvfb())
        if shutil.which("fluxbox") and not self.alive("wm"):
            self.started("wm", spawn(["fluxbox"], "tiktok_wm.log", {**os.environ, "DISPLAY": disp}))
        if vnc_port() and not self.alive("vnc") and not port_open(vnc_port()):
            if shutil.which("x11vnc"):
                pw = ensure_vnc_pass()
                self.started("vnc", spawn(["x11vnc", "-display", disp, "-forever", "-shared", "-localhost", "-rfbport", str(vnc_port()),
                                           "-passwdfile", pw, "-noxdamage", "-quiet"], "tiktok_vnc.log"))
            elif "vnc" not in self.restarts:
                self.restarts["vnc"] = 0
                log("tiktok desktop: x11vnc belum terpasang (apt install x11vnc)")
        if vnc_port() and novnc_port() and not self.alive("novnc") and not port_open(novnc_port()) and shutil.which("websockify") and os.path.isdir("/usr/share/novnc"):
            self.started("novnc", spawn(["websockify", "--web=/usr/share/novnc/", f"127.0.0.1:{novnc_port()}", f"127.0.0.1:{vnc_port()}"], "tiktok_novnc.log"))
        self.tick_chrome()

    def chrome_wanted(self) -> bool:
        """Chrome (pemakai RAM terbesar) hanya hidup saat dibutuhkan: crawl TikTok berjalan, ada penonton VNC, atau diminta (`open`).
        Penonton VNC tidak menyalakan Chrome bila crawler lain sedang berjalan. TIKTOK_KEEP_CHROME=1 = selalu hidup."""
        if cfg("TIKTOK_KEEP_CHROME") == "1" or lock_held("tiktok_browser.lock"):
            self.idle_since = None
            return True
        if vnc_viewers() or keep_requested():
            self.idle_since = None
            return self.alive("chrome") or not other_crawler_active()
        if not self.alive("chrome"):
            return False
        if other_crawler_active():
            return False
        if self.idle_since is None:
            self.idle_since = time.time()
        return time.time() - self.idle_since < num("TIKTOK_IDLE_CLOSE", 20, 0, 86400)

    def park_chrome(self) -> None:
        """Hentikan Chrome dengan baik (cookie tersimpan di profil)."""
        p = self.procs["chrome"]
        if p is not None and p.poll() is None:
            quit_chrome(p)
            log("tiktok desktop: Chrome diistirahatkan (tidak dipakai), RAM dibebaskan")
        self.procs["chrome"] = None
        self.home_id = None
        self.chrome_fail = 0
        self.idle_since = None

    def tick_chrome(self) -> None:
        home = cfg("TIKTOK_HOME_URL", "https://www.tiktok.com/")
        if not self.chrome_wanted():
            if self.procs["chrome"] is not None:
                self.park_chrome()
            return
        if cdp_ws() is None:
            if self.alive("chrome"):
                self.chrome_fail += 1
                if self.chrome_fail < 6:
                    return
                log("tiktok desktop: Chrome tidak merespons, dimulai ulang")
            stop_proc(self.procs["chrome"])
            self.procs["chrome"] = None
            self.home_id = None
            self.chrome_fail = 0
            self.started("chrome", launch_chrome(home))
        self.chrome_fail = 0
        try:  # tab utama ditutup (lewat VNC / crash) -> buka lagi
            pages = [t for t in cdp_json("/json/list") if t.get("type") == "page"]
            ids = {t["id"] for t in pages}
            if self.home_id not in ids:
                first = self.home_id is None
                found = next((t for t in pages if "tiktok.com" in t.get("url", "") and "/search" not in t.get("url", "") and "/video/" not in t.get("url", "")), None)
                if found:
                    self.home_id = found["id"]
                else:
                    self.home_id = cdp_json("/json/new?" + quote(home, safe=":/?=&%"), "PUT")["id"]
                    if not first:
                        log("tiktok desktop: tab tertutup, dibuka ulang otomatis")
        except Exception as e:  # noqa: BLE001
            log("tiktok desktop: tidak bisa memeriksa tab:", type(e).__name__, str(e)[:120])

    def run(self, interval: float = 1.5) -> int:
        lock = Lock("tiktok_desktop.lock")
        if not lock.acquire():
            log("Layanan desktop TikTok sudah berjalan.")
            return 1

        def quit_(*_):
            self.stop = True

        signal.signal(signal.SIGTERM, quit_)
        signal.signal(signal.SIGINT, quit_)
        log(f"tiktok desktop: layar {display_name()}, CDP 127.0.0.1:{cdp_port()}, VNC 127.0.0.1:{vnc_port() or 'mati'}, noVNC 127.0.0.1:{novnc_port() or 'mati'}")
        errors = 0
        try:
            while not self.stop:
                try:
                    self.tick()
                    errors = 0
                except Exception as e:  # noqa: BLE001  (layanan tidak boleh mati karena satu kegagalan)
                    errors += 1
                    log(f"tiktok desktop: {type(e).__name__}: {e}")
                end = time.time() + min(interval * (1 + errors * 2), 60)
                while not self.stop and time.time() < end:
                    time.sleep(0.25)
        finally:
            quit_chrome(self.procs["chrome"])
            for k in ("novnc", "vnc", "wm", "xvfb"):
                stop_proc(self.procs[k])
            lock.release()
        return 0


# ---------- skrip halaman ----------
JS_GRID = r"""
() => {
  const ID = h => { const m = String(h || '').match(/^(?:https?:\/\/[^/?#]+)?(\/@([^/?#]+)\/(video|photo)\/(\d{8,25}))/); return m ? {path: m[1], account: m[2], id: m[4]} : null; };
  const CUT = /\s+(created by .{1,120}? with .*|dibuat oleh .{1,120}? dengan .*)$/i;
  const out = [];
  document.querySelectorAll('[id^="grid-item-container-"]').forEach(card => {
    const a = card.querySelector('a[href*="/video/"], a[href*="/photo/"]'); if (!a) return;
    const m = ID(a.getAttribute('href')); if (!m || /^\d+$/.test(m.account)) return;
    if (card.closest('[data-e2e*="inbox"], [data-e2e*="notification"], [role="dialog"], header, nav')) return;
    const d = card.querySelector('[data-e2e="search-card-desc"], [data-e2e="video-desc"], [data-e2e="search-video-desc"]')
           || (card.parentElement && card.parentElement.querySelectorAll('[id^="grid-item-container-"]').length === 1 ? card.parentElement.querySelector('[data-e2e="search-card-desc"], [data-e2e="video-desc"]') : null);
    let text = d ? (d.innerText || '').trim() : '';
    const alt = ([...card.querySelectorAll('img[alt]')].map(i => i.getAttribute('alt') || '').sort((x, y) => y.length - x.length)[0] || '').replace(CUT, '').trim();   // memuat caption lengkap walau teks kartu dipotong
    if (!text) text = alt;
    text = text.replace(/\s+/g, ' ').trim();
    out.push({path: m.path, account: m.account, id: m.id, lines: text ? [text] : [], full: alt, inner: (card.innerText || '').split('\n').slice(0, 20)});
  });
  return out;
}
"""

JS_STATE = r"""
() => {
  const vis = e => { const r = e.getBoundingClientRect(); const s = getComputedStyle(e); return r.width > 20 && r.height > 20 && s.visibility !== 'hidden' && s.display !== 'none'; };
  const body = (document.body ? document.body.innerText : '') || '';
  return {url: location.href, ready: document.readyState, body: body.slice(0, 6000).toLowerCase(),
    password: !!document.querySelector('input[type="password"]'),
    captcha: [...document.querySelectorAll('[id*="captcha" i], [class*="captcha" i], [data-e2e*="captcha"]')].some(vis),
    posts: document.querySelectorAll('a[href*="/video/"], a[href*="/photo/"]').length,
    cards: document.querySelectorAll('[id^="grid-item-container-"] a[href], [data-e2e*="search"] a[href*="/video/"], [data-e2e*="search"] a[href*="/photo/"]').length,
    comments: document.querySelectorAll('[data-e2e="comment-level-1"], [class*="CommentItemContainer"], [class*="CommentObjectWrapper"]').length,
    video: document.querySelectorAll('[data-e2e="comment-count"], [data-e2e="browse-video-desc"], [data-e2e="video-desc"], video').length};
}
"""

JS_OPEN_COMMENTS = r"""
() => {
  // Tab "Komentar" yang terlihat didahulukan. Ikon komentar bersifat buka-tutup: bila panel sudah terbuka, mengkliknya justru berpindah ke "Anda mungkin suka".
  const vis = e => { const r = e.getBoundingClientRect(); const s = getComputedStyle(e); return r.width > 5 && r.height > 5 && r.right > 0 && r.left < innerWidth && s.visibility !== 'hidden' && s.display !== 'none'; };
  const re = /^(komentar|comments?)(\s*\(?[\d.,kmrbjt ]+\)?)?$/i;
  const tabs = [...document.querySelectorAll('[role="tab"], button, div, span, p')].filter(e => re.test((e.innerText || '').trim()) && vis(e) && !e.closest('[data-e2e^="inbox"], [data-e2e="comments"]'));
  if (tabs.length) { tabs[tabs.length - 1].click(); return 'tab'; }   // elemen terdalam; klik naik ke tabnya
  const b = document.querySelector('[data-e2e="comment-icon"], [data-e2e="browse-comment-icon"]');
  if (b) { (b.closest('button') || b).click(); return 'ikon'; }
  return ''; }
"""

JS_SCROLL = r"""
() => {
  let el = document.querySelector('#grid-main');
  if (!el || el.scrollHeight <= el.clientHeight + 10) {
    let p = document.querySelector('[id^="grid-item-container-"], a[href*="/video/"]'); el = null;
    while (p && p !== document.body && p !== document.documentElement) { const s = getComputedStyle(p); if (/(auto|scroll)/.test(s.overflowY) && p.scrollHeight > p.clientHeight + 10) { el = p; break; } p = p.parentElement; }
  }
  if (el) el.scrollTop = Math.min(el.scrollTop + el.clientHeight * 0.85, el.scrollHeight); else window.scrollBy(0, Math.round(innerHeight * 0.85));
  const d = el || document.scrollingElement || document.body;
  return d.scrollTop + d.clientHeight >= d.scrollHeight - 600;   // true = sudah dekat ujung: isi baru harus dimuat dulu
}
"""

ERROR_TEXTS = ("something went wrong", "terjadi kesalahan", "ada yang tidak beres", "sesuatu yang salah", "server error", "tidak dapat memuat", "couldn't load", "this site can’t be reached", "this site can't be reached", "situs ini tidak dapat dijangkau")


class TabLost(Exception):
    """Tab/halaman tertutup, crash, atau tidak merespons."""


class Refused(Exception):
    """TikTok membalas halaman dengan kode galat HTTP. Tidak diulang terus-menerus: pengulangan justru memperpanjang pembatasan."""

    def __init__(self, message: str, status: int = 0, site: bool = False):
        super().__init__(message)
        self.status = status
        self.site = site      # True = seluruh TikTok menolak (bukan hanya satu halaman)


# keadaan akun pada halaman TikTok (hanya ada/tidaknya login; nama akun dipakai untuk diagnosa)
JS_ACCOUNT = """() => { try { const d = JSON.parse(document.getElementById('__UNIVERSAL_DATA_FOR_REHYDRATION__').textContent).__DEFAULT_SCOPE__['webapp.app-context'];
  return {known: !!d, user: String((d && d.user && d.user.uniqueId) || '')}; } catch (e) { return {known: false, user: ''}; } }"""


def cooldown_path() -> str:
    return os.path.join(data_dir(), "tiktok_cooldown")


def cooldown_message() -> str:
    """Pesan bila TikTok baru saja menolak server dan jedanya belum habis; "" bila boleh jalan."""
    try:
        with open(cooldown_path(), encoding="utf-8") as f:
            d = json.load(f)
        until, status = float(d["until"]), int(d.get("status") or 0)
    except (OSError, ValueError, KeyError, TypeError):
        return ""
    left = until - time.time()
    if left <= 0 or left > num("TIKTOK_COOLDOWN", 600, 0, 86400):   # habis, atau pengaturan jeda sudah diperkecil
        return ""
    wib = time.strftime("%H:%M", time.gmtime(until + 7 * 3600))
    return f"TikTok baru saja menolak server ini (HTTP {status or '?'}). Crawl TikTok dijeda sampai {wib} WIB supaya blokirnya tidak makin lama. Cek: tiktok_pydoll.py diagnose <tautan>"


def set_cooldown(status: int) -> None:
    secs = num("TIKTOK_COOLDOWN", 600, 0, 86400)
    if not secs:
        return
    try:
        os.makedirs(data_dir(), exist_ok=True)
        with open(cooldown_path(), "w", encoding="utf-8") as f:
            json.dump({"until": time.time() + secs, "status": status}, f)
    except OSError:
        pass


def clear_cooldown() -> None:
    try:
        os.remove(cooldown_path())
    except OSError:
        pass


def home_of(url: str) -> str:
    u = urlsplit(url)
    return f"{u.scheme}://{u.netloc}/"


class TikTok:
    """Satu sesi crawling: menyambung ke Chrome (layanan desktop, atau dinyalakan sendiri) dan memulihkan tab/browser yang tertutup."""

    def __init__(self, session_dir: str, deadline: float | None = None):
        self.session_dir = session_dir
        self.deadline = deadline or time.time() + 600
        self.browser = None
        self.own_chrome: subprocess.Popen | None = None
        self.own_xvfb: subprocess.Popen | None = None
        self.owned = False      # True = tidak ada layanan desktop: Chrome ditutup setelah selesai
        self.lock = Lock("tiktok_browser.lock")
        self.cookies_done = False
        self.ignore_cooldown = False   # uji manual (login-check, --probe) tetap boleh mencoba saat jeda

    # --- browser ---
    async def open(self) -> None:
        while not self.lock.acquire():  # pencarian (▶ Run) dan komentar bergantian memakai browser
            if time.time() > self.deadline - 20:
                raise RuntimeError("Browser TikTok sedang dipakai proses lain; coba lagi")
            await asyncio.sleep(2)
        await self.ensure_browser()

    async def alive(self) -> bool:
        if self.browser is None or cdp_ws() is None:
            return False
        try:
            await asyncio.wait_for(self.browser.get_targets(), 8)
            return True
        except Exception:  # noqa: BLE001
            return False

    async def ensure_browser(self) -> None:
        from pydoll.browser.chromium import Chrome
        from pydoll.browser.options import ChromiumOptions
        from pydoll.constants import PageLoadState

        if await self.alive():
            return
        await self._drop_connection()
        managed = supervisor_running()
        ws = cdp_ws()
        if ws is None and managed:   # layanan sedang memulai ulang Chrome: tunggu
            end = time.time() + 40
            while ws is None and time.time() < end:
                await asyncio.sleep(1)
                ws = cdp_ws()
            if ws is None:
                raise RuntimeError("Layanan desktop TikTok berjalan tetapi Chrome tidak merespons (lihat data/tiktok_chrome.log)")
        if ws is None:
            if not display_ready(display_name()):
                self.own_xvfb = start_xvfb()
            self.own_chrome = launch_chrome()
            ws = cdp_ws()
        self.owned = not managed
        options = ChromiumOptions()
        options.page_load_state = PageLoadState.INTERACTIVE   # tidak menunggu semua gambar/video selesai: jauh lebih cepat
        self.browser = Chrome(options=options)
        await asyncio.wait_for(self.browser.connect(ws), 20)
        self.cookies_done = False
        await self.import_cookies()

    async def import_cookies(self) -> None:
        """Cookie dari data/social_session/tiktok.json (hasil --login) dimasukkan ke profil Chrome bila berkasnya lebih baru dari impor terakhir."""
        if self.cookies_done:
            return
        self.cookies_done = True
        src = os.path.join(self.session_dir, "tiktok.json")
        stamp = os.path.join(profile_dir(), ".analisaas_cookies")
        try:
            mtime = str(int(os.path.getmtime(src)))
        except OSError:
            return
        try:
            if open(stamp).read().strip() == mtime:
                return
        except OSError:
            pass
        try:
            with open(src, encoding="utf-8") as f:
                cookies = cookie_params(json.load(f).get("cookies") or [])
            if not cookies:
                log("tiktok: tiktok.json tidak berisi cookie TikTok yang masih berlaku")
                return
            await asyncio.wait_for(self.browser.set_cookies(cookies), 20)
            os.makedirs(profile_dir(), exist_ok=True)
            with open(stamp, "w") as f:
                f.write(mtime)
            log(f"tiktok: {len(cookies)} cookie sesi diimpor ke profil Chrome")
        except Exception as e:  # noqa: BLE001
            log("tiktok: cookie sesi gagal diimpor:", type(e).__name__, str(e)[:150])

    async def _drop_connection(self) -> None:
        if self.browser is not None:
            try:
                await asyncio.wait_for(self.browser.close(), 8)  # hanya memutus sambungan, Chrome tetap hidup
            except Exception:  # noqa: BLE001
                pass
            self.browser = None

    async def close(self) -> None:
        try:
            if self.browser is not None and self.owned:
                try:
                    await asyncio.wait_for(self.browser.stop(), 15)  # tutup dengan baik supaya cookie tersimpan
                    self.browser = None
                except Exception:  # noqa: BLE001
                    pass
            await self._drop_connection()
        finally:
            if self.owned:
                quit_chrome(self.own_chrome)
                stop_proc(self.own_xvfb)
            self.lock.release()

    # --- tab ---
    async def new_tab(self, block: bool = True):
        tab = await asyncio.wait_for(self.browser.new_tab(), 20)
        if block and cfg("TIKTOK_BLOCK_MEDIA", "1") == "1":  # video & font tidak dibutuhkan: halaman jauh lebih cepat (gambar tetap dimuat supaya captcha terlihat di VNC)
            try:
                await asyncio.wait_for(tab.enable_network_events(), 10)
                await asyncio.wait_for(tab._execute_command({"method": "Network.setBlockedURLs", "params": {"urls": [
                    "*.mp4*", "*.webm*", "*.m3u8*", "*mime_type=video*", "*/video/tos/*", "*.woff", "*.woff2", "*.ttf"]}}), 10)
            except Exception as e:  # noqa: BLE001
                log("tiktok: pemblokiran video tidak aktif:", type(e).__name__)
        return tab

    async def drop_tab(self, tab) -> None:
        if tab is None:
            return
        try:
            await asyncio.wait_for(tab.close(), 8)
        except Exception:  # noqa: BLE001
            pass

    async def with_tab(self, work, label: str, block: bool = True):
        """Jalankan work(tab). Bila tab/browser tertutup, crash, atau macet: buka tab baru (nyalakan ulang browser bila perlu) lalu ulangi."""
        tries = num("TIKTOK_PAGE_RETRIES", 3, 1, 6)
        last = ""
        for n in range(1, tries + 1):
            tab = None
            try:
                await self.ensure_browser()
                tab = await self.new_tab(block)
                budget = num("TIKTOK_JOB_TIMEOUT", 150, 30, 600) + num("TIKTOK_CAPTCHA_WAIT", 60, 0, 600)
                return await asyncio.wait_for(work(tab), min(budget, max(20.0, self.deadline - time.time() + 20)))   # jangan melewati batas waktu pemanggil
            except Refused as e:
                log(f"tiktok {label}: {e}")
                raise
            except Exception as e:  # noqa: BLE001
                last = f"{type(e).__name__}: {str(e)[:160]}"
                log(f"tiktok {label}: halaman terputus ({last})" + (f", dibuka ulang otomatis ({n + 1}/{tries})" if n < tries else ""))
                if not await self.alive():
                    await self._drop_connection()
                if n >= tries or time.time() > self.deadline - 15:
                    break
                await asyncio.sleep(min(2 * n, 6))
            finally:
                await self.drop_tab(tab)
        raise TabLost(last or "halaman tidak bisa dibuka")

    async def js(self, tab, fn: str, timeout: float = 15.0):
        # Runtime.evaluate langsung: execute_script Pydoll menebak ada/tidaknya "return" dan bisa salah membungkus skrip berisi regex
        res = await asyncio.wait_for(tab._execute_command({"method": "Runtime.evaluate", "params": {"expression": f"JSON.stringify(({fn.strip()})())", "returnByValue": True}}), timeout)
        out = res.get("result", {})
        if out.get("exceptionDetails"):
            raise TabLost("skrip halaman gagal: " + str(out["exceptionDetails"].get("text", ""))[:120])
        v = out.get("result", {}).get("value")
        if v is None:
            raise TabLost("halaman tidak memberi jawaban")
        return json.loads(v)

    async def watch_status(self, tab) -> list[int]:
        """Catat kode HTTP halaman (dokumen) yang diterima tab."""
        seen = getattr(tab, "_analisaas_status", None)
        if seen is not None:
            return seen
        from pydoll.protocol.network.events import NetworkEvent
        seen = []

        def on_response(event) -> None:
            p = event.get("params", {})
            if p.get("type") == "Document":
                seen.append(int(p.get("response", {}).get("status") or 0))

        try:
            await asyncio.wait_for(tab.enable_network_events(), 10)
            await tab.on(NetworkEvent.RESPONSE_RECEIVED, on_response)
        except Exception as e:  # noqa: BLE001
            log("tiktok: kode HTTP halaman tidak bisa dipantau:", type(e).__name__)
        tab._analisaas_status = seen
        return seen

    async def visit(self, tab, url: str) -> tuple[int, str]:
        """Buka url. Hasil: (kode HTTP atau 0, "" bila halaman terbuka / teks galat navigasi Chrome)."""
        from pydoll.exceptions import NavigationError, PageLoadTimeout
        seen = await self.watch_status(tab)
        seen.clear()
        limit = num("TIKTOK_PAGE_TIMEOUT", 30, 5, 120)
        error = ""
        try:
            await asyncio.wait_for(tab.go_to(url, timeout=limit), limit + 10)
        except (PageLoadTimeout, asyncio.TimeoutError):
            log("tiktok: halaman lambat selesai dimuat, isi yang sudah ada diperiksa")
        except NavigationError as e:
            error = str(e.error_text)
        end = time.time() + 1.0
        while error and not seen and time.time() < end:   # peristiwa jaringan bisa tiba sedikit belakangan
            await asyncio.sleep(0.1)
        return (seen[0] if seen else 0), error

    async def goto(self, tab, url: str) -> None:
        """Buka url. Bila TikTok membalas kode galat HTTP: mampir ke beranda lalu coba SEKALI lagi; tetap ditolak -> Refused."""
        status, error = await self.visit(tab, url)
        if not error:
            clear_cooldown()
            return
        if "ERR_HTTP_RESPONSE_CODE_FAILURE" not in error:
            raise TabLost(f"navigasi gagal: {error}")
        log(f"tiktok: halaman ditolak (HTTP {status or '?'}), mampir ke beranda lalu dicoba sekali lagi")
        await asyncio.sleep(random.uniform(2.0, 4.0))
        home = home_of(url)
        home_status, home_error = await self.visit(tab, home)
        if not home_error:
            await asyncio.sleep(random.uniform(2.0, 4.0))
            status, error = await self.visit(tab, url)
            if not error:
                clear_cooldown()
                return
        site = bool(home_error)
        status = status or home_status
        if site or status in (403, 429):
            set_cooldown(status)
        code = f"HTTP {status}" if status else "kode galat HTTP"
        if site:
            msg = f"TikTok menolak Chrome di server ini ({code}, beranda juga ditolak). Penyebabnya di sisi TikTok (IP/sesi server)."
        else:
            msg = f"TikTok menolak halaman ini ({code}) padahal beranda terbuka: video dihapus/dibatasi, atau sesi/IP sedang ditahan."
        raise Refused(msg + " Cek: tiktok_pydoll.py diagnose <tautan>", status, site)

    async def wait_content(self, tab, url: str, key: str, label: str) -> tuple[str | None, dict]:
        """Buka url lalu tunggu isi sungguhan muncul (tanpa jeda tetap). Halaman galat/kosong dimuat ulang otomatis.
        key: 'cards' (pencarian) atau 'video' (halaman video). Hasil: (penghalang|None, keadaan halaman)."""
        reloads = num("TIKTOK_PAGE_RETRIES", 3, 1, 6) - 1
        wait = num("TIKTOK_RESULT_WAIT", 15, 3, 90)
        await self.goto(tab, url)
        captcha_waited = False
        state: dict = {}
        for attempt in range(reloads + 1):
            start = time.time()
            while True:
                state = await self.js(tab, JS_STATE)
                wall = tiktok_wall(state)
                if state.get(key, 0) > 0 and not wall:
                    return None, state
                if wall == "blocked" and not captcha_waited:
                    captcha_waited = True
                    if await self.wait_human(tab, label):
                        start = time.time()
                        continue
                if wall and time.time() - start >= 2.0:  # beri waktu halaman menyelesaikan pengalihan
                    return wall, state
                errored = any(t in state.get("body", "") for t in ERROR_TEXTS) and time.time() - start >= 3.0
                if time.time() - start >= wait or errored:
                    break
                if time.time() > self.deadline:
                    return wall, state
                await asyncio.sleep(0.4)
            if attempt < reloads and time.time() < self.deadline - 10:
                log(f"tiktok {label}: isi belum muncul, halaman dimuat ulang otomatis ({attempt + 1}/{reloads})")
                try:
                    await asyncio.wait_for(tab.refresh(), 40)
                except Exception:  # noqa: BLE001
                    await self.goto(tab, url)
        return tiktok_wall(state), state

    async def wait_human(self, tab, label: str) -> bool:
        """Captcha: TIDAK diselesaikan otomatis. Bila VNC aktif, tunggu Anda menyelesaikannya."""
        secs = num("TIKTOK_CAPTCHA_WAIT", 60, 0, 600)
        if not secs or not port_open(vnc_port()):
            return False
        log(f"tiktok {label}: captcha/verifikasi muncul. Selesaikan lewat VNC (port {vnc_port()} / noVNC {novnc_port()}) dalam {secs} detik…")
        try:
            await asyncio.wait_for(tab.bring_to_front(), 5)
        except Exception:  # noqa: BLE001
            pass
        end = min(time.time() + secs, self.deadline - 10)
        while time.time() < end:
            await asyncio.sleep(2)
            if tiktok_wall(await self.js(tab, JS_STATE)) != "blocked":
                log(f"tiktok {label}: verifikasi selesai, crawling dilanjutkan")
                return True
        return False

    async def debug_dump(self, tab, name: str, force: bool = False, folder: str = "") -> None:
        if not (os.environ.get("SOCIAL_CRAWL_DEBUG") or force):
            return
        d = os.environ.get("SOCIAL_CRAWL_DEBUG_DIR") or folder or "social_debug"
        try:
            os.makedirs(d, exist_ok=True)
            if folder and d == folder:   # simpanan otomatis: hanya beberapa kegagalan terakhir
                for old in sorted((os.path.join(d, f) for f in os.listdir(d) if f.startswith("tiktok_")), key=os.path.getmtime)[:-18]:
                    os.remove(old)
            base = os.path.join(d, f"tiktok_{re.sub(r'[^a-z0-9]+', '_', name.lower())[:40]}_{int(time.time())}")
            with open(base + ".struct.json", "w", encoding="utf-8") as f:
                json.dump(await self.js(tab, sc.JS_STRUCT), f, ensure_ascii=False, indent=1)
            await asyncio.wait_for(tab.take_screenshot(base + ".png"), 20)
            log("debug disimpan:", base + ".png / .struct.json")
        except Exception as e:  # noqa: BLE001
            log("debug gagal:", type(e).__name__, str(e)[:120])

    # --- pencarian ---
    async def search(self, term: str, limit: int, seconds: float | None = None) -> tuple[str, list[dict], str]:
        # waktu menggulir per kata kunci; selalu lebih kecil dari batas pekerjaan tab (TIKTOK_JOB_TIMEOUT)
        seconds = min(seconds or num("TIKTOK_SEARCH_SECONDS", 90, 20, 600), num("TIKTOK_JOB_TIMEOUT", 150, 30, 600) - 20)
        stop_at = min(self.deadline - 10, time.time() + seconds)
        info = {"scrolls": 0, "why": "batas guliran"}
        found: dict[str, dict] = {}   # dikumpulkan lintas gulir & lintas percobaan: kartu di luar layar dibuang/dikosongkan TikTok
        url = cfg("TIKTOK_SEARCH_URL", "https://www.tiktok.com/search?q={q}").replace("{q}", quote(term))

        def merge(raw: list[dict]) -> None:
            for r in raw:
                old = found.get(r["id"])
                if old and len(old.get("full") or "") > len(r.get("full") or ""):
                    r["full"] = old["full"]
                elif old and r.get("full"):
                    old["full"] = r["full"]
                if old is None or len(" ".join(r.get("lines") or [])) > len(" ".join(old.get("lines") or [])):
                    found[r["id"]] = r

        def items() -> list[dict]:
            return sc.items_from_raw(list(found.values()), "tiktok", limit)

        async def work(tab):
            wall, _ = await self.wait_content(tab, url, "cards", f"'{term}'")
            if wall:
                await self.debug_dump(tab, term)
                return wall
            stale = 0
            patience = num("TIKTOK_STALE_LIMIT", 6, 2, 30)   # guliran di ujung halaman tanpa kartu baru sebelum berhenti
            for n in range(num("TIKTOK_SCROLLS", 80, 0, 300) + 1):
                before = len(items())
                merge(await self.js(tab, JS_GRID))
                merge(await self.js(tab, sc.JS_TIKTOK))
                if len(items()) >= limit:
                    info["why"] = "batas jumlah"
                    break
                known = set(found)
                at_end = await self.js(tab, JS_SCROLL)
                info["scrolls"] = n + 1
                end = time.time() + (3.0 if at_end else 1.2)   # lanjut begitu kartu baru muncul; di ujung ditunggu lebih lama
                while time.time() < end:
                    await asyncio.sleep(0.3)
                    merge(await self.js(tab, JS_GRID))
                    if set(found) - known:
                        break
                if set(found) - known or len(items()) > before:
                    stale = 0
                elif at_end:
                    stale += 1
                if stale >= (patience if found else 3):
                    info["why"] = "tidak ada hasil baru"
                    break
                if time.time() > stop_at:
                    info["why"] = "batas waktu"
                    break
                if tiktok_wall(await self.js(tab, JS_STATE)) == "blocked":
                    if not await self.wait_human(tab, f"'{term}'"):
                        info["why"] = "captcha"
                        break
            merge(await self.js(tab, JS_GRID))
            merge(await self.js(tab, sc.JS_TIKTOK))
            log(f"tiktok '{term}': {len(found)} kartu terbaca, {len(items())} dipakai, {info['scrolls']} guliran, berhenti karena {info['why']}")
            if not items():
                await self.debug_dump(tab, term)
            elif sc.PROBE:
                await self.debug_dump(tab, term, force=True)
            return None

        if not (self.ignore_cooldown or sc.PROBE) and (paused := cooldown_message()):
            return "blocked", [], paused
        try:
            wall = await self.with_tab(work, f"'{term}'")
        except Refused as e:
            if items():
                return "ok", items(), ""
            return ("blocked" if e.site or e.status in (403, 429) else "error"), [], str(e)
        except TabLost as e:
            return ("ok", items(), "") if items() else ("error", [], str(e))
        if items():
            if os.path.isfile(ready_marker()):
                os.utime(ready_marker())   # sesi profil terbukti masih berlaku
            return "ok", items(), ""
        if wall:
            return wall, [], {"login_required": "Sesi login TikTok tidak berlaku: login lewat VNC lalu jalankan `tiktok_pydoll.py login-check`, atau --login tiktok",
                              "blocked": "TikTok menahan akun (captcha / pembatasan): selesaikan lewat VNC lalu Run lagi"}[wall]
        return "no_results", [], ""

    # --- komentar ---
    async def watch_comments(self, tab):
        """Pantau jawaban /api/comment/list yang diminta halaman itu sendiri. Hasil: fungsi async yang mengembalikan [(url, isi)] yang baru selesai."""
        from pydoll.protocol.network.events import NetworkEvent

        pending: dict[str, str] = {}
        done: list[tuple[str, str]] = []

        def on_response(event) -> None:
            p = event.get("params", {})
            u = p.get("response", {}).get("url", "")
            if re.search(r"/api/comment/list(/reply)?/?\?", u):
                pending[p.get("requestId", "")] = u

        def on_finished(event) -> None:
            rid = event.get("params", {}).get("requestId", "")
            if rid in pending:
                done.append((rid, pending.pop(rid)))

        try:
            await asyncio.wait_for(tab.enable_network_events(), 10)
            await tab.on(NetworkEvent.RESPONSE_RECEIVED, on_response)
            await tab.on(NetworkEvent.LOADING_FINISHED, on_finished)
        except Exception as e:  # noqa: BLE001  (tetap jalan dengan membaca tampilan saja)
            log("tiktok: pemantauan komentar lewat jaringan tidak aktif:", type(e).__name__)

        async def drain() -> list[tuple[str, str]]:
            out = []
            while done:
                rid, u = done.pop(0)
                try:
                    out.append((u, await asyncio.wait_for(tab.get_network_response_body(rid), 10)))
                except Exception:  # noqa: BLE001
                    pass
            return out

        return drain
    async def api_get(self, tab, path: str) -> tuple[int, str]:
        """GET same-origin dari dalam halaman video (cookie sesi Chrome ikut). Hasil: (kode HTTP, isi); (0, sebab) bila gagal."""
        expr = (f"fetch({json.dumps(path)}, {{credentials: 'include', signal: AbortSignal.timeout(12000)}})"
                ".then(async r => JSON.stringify({s: r.status, b: await r.text()})).catch(e => JSON.stringify({s: 0, b: String(e)}))")
        try:
            res = await asyncio.wait_for(tab._execute_command({"method": "Runtime.evaluate", "params": {"expression": expr, "awaitPromise": True, "returnByValue": True}}), 18)
            v = json.loads(res["result"]["result"]["value"])
            return int(v["s"]), str(v["b"])
        except Exception as e:  # noqa: BLE001
            return 0, type(e).__name__

    async def api_comments(self, tab, vid: str, add, count, limit: int, stop_at: float, diag: dict) -> None:
        """Jalur kedua: minta daftar komentar (dan balasannya) langsung ke API komentar TikTok dari halaman video itu sendiri."""
        common = "aid=1988&app_name=tiktok_web&device_platform=web_pc&app_language=id-ID&count=20"
        parents: list[str] = []

        async def page(path: str) -> dict | None:
            status, body = await self.api_get(tab, path)
            try:
                data = json.loads(body)
            except ValueError:
                data = None
            if status != 200 or not isinstance(data, dict) or data.get("status_code") not in (0, None):
                if not body.strip():
                    why = "jawaban kosong"
                elif isinstance(data, dict):
                    why = f"kode TikTok {data.get('status_code')} {str(data.get('status_msg') or '')[:60]}"
                else:
                    why = "jawaban bukan data komentar"
                diag["direct"] = f"HTTP {status}, {why}"
                return None
            diag["direct"] = "ok"
            return data

        async def walk(base: str, pages: int) -> None:
            cursor = 0
            for _ in range(pages):
                if count() >= limit or time.time() > stop_at:
                    return
                data = await page(f"{base}&cursor={cursor}")
                if data is None:
                    return
                data["_url"] = base
                add(data)
                for c in data.get("comments") or []:
                    if isinstance(c, dict) and c.get("reply_comment_total") and str(c.get("cid", "")).isdigit():
                        parents.append(str(c["cid"]))
                nxt = data.get("cursor")
                if not data.get("has_more") or not isinstance(nxt, int) or nxt <= cursor:
                    return
                cursor = nxt
                await asyncio.sleep(random.uniform(0.6, 1.4))

        await walk(f"/api/comment/list/?aweme_id={vid}&{common}", limit // 20 + 1)
        for cid in list(dict.fromkeys(parents))[:30]:
            if count() >= limit or time.time() > stop_at:
                break
            await asyncio.sleep(random.uniform(0.4, 1.0))
            await walk(f"/api/comment/list/reply/?item_id={vid}&comment_id={cid}&{common}", 3)

    async def show_comments(self, tab, pull, got_api, stop_at: float) -> None:
        """Pastikan daftar komentar tampil: tunggu dulu muncul sendiri, baru buka tab/panel Komentar; terakhir muat ulang sekali."""
        wait = num("TIKTOK_COMMENT_WAIT", 5, 2, 30)
        for step in ("tunggu", "buka", "buka", "muat ulang", "buka"):
            if step == "buka":
                await self.js(tab, JS_OPEN_COMMENTS)
            elif step == "muat ulang":
                log("tiktok: komentar belum tampil, halaman dimuat ulang sekali")
                try:
                    await asyncio.wait_for(tab.refresh(), 40)
                except Exception as e:  # noqa: BLE001
                    log("tiktok: muat ulang gagal:", type(e).__name__)
            end = min(stop_at, time.time() + wait)
            while time.time() < end:
                await asyncio.sleep(0.4)
                await pull()
                if got_api() or (await self.js(tab, JS_STATE)).get("comments"):
                    return
            if time.time() >= stop_at:
                return

    async def comments(self, url: str) -> tuple[str, list[dict], str, dict]:
        nav = sc.tiktok_nav_url(url)
        if not nav:
            return "error", [], "bukan tautan video TikTok", {}
        vid = nav.rstrip("/").split("/")[-1]
        raw: list[dict] = []
        net: dict[str, dict] = {}     # komentar dari jawaban API yang dimuat halaman (lebih lengkap & tahan perubahan tampilan)
        stats: dict = {}
        limit = num("TIKTOK_COMMENT_LIMIT", sc.TIKTOK_COMMENT_LIMIT, 20, 2000)
        started = time.time()
        diag = {"api": 0, "direct": "tidak dicoba", "dom": 0, "login": None}

        def collected() -> list[dict]:
            dom = sc.tiktok_comments_from_raw(raw, vid, limit)
            return list(net.values())[:limit] if net and len(net) >= len(dom) else dom   # data API diutamakan; tidak dicampur agar tidak ganda

        def add(payload) -> None:
            cms_, total = sc.tiktok_api_comments(payload, vid)
            for c in cms_:
                net.setdefault(c["comment_id"], c)
            if total is not None:
                stats.setdefault("comments", total)

        async def work(tab):
            watcher = await self.watch_comments(tab)

            async def pull() -> None:
                for url_, body in await watcher():
                    try:
                        payload = json.loads(body)
                    except ValueError:
                        continue
                    if isinstance(payload, dict):
                        payload["_url"] = url_
                    diag["api"] += 1
                    add(payload)

            wall, state = await self.wait_content(tab, nav, "video", f"video {vid}")
            if wall:
                await self.debug_dump(tab, "post_" + vid)
                return wall, False
            async def read_stats() -> None:
                s = await self.js(tab, sc.JS_TIKTOK_STATS)
                stats.update({k: v for k, v in ((k, sc.parse_count(s.get(k, ""))) for k in ("likes", "comments")) if isinstance(v, int) and v >= 0})

            stop_at = min(self.deadline, started + num("TIKTOK_JOB_TIMEOUT", 150, 30, 600) - 25)
            await read_stats()
            if stats.get("comments") != 0:
                await self.show_comments(tab, pull, lambda: bool(net), stop_at)
                await read_stats()
            stale = 0
            patience = num("TIKTOK_COMMENT_STALE", 5, 2, 20)   # putaran tanpa komentar baru sebelum berhenti
            for _ in range(num("TIKTOK_COMMENT_SCROLLS", 40, 0, 200) + 1):
                await pull()
                before = len(collected())
                opened = await self.js(tab, sc.JS_TIKTOK_EXPAND)   # "Lihat N balasan"
                await self.js(tab, "() => { const l = document.querySelectorAll('[data-e2e=\"comment-level-1\"], [class*=\"CommentItemContainer\"], [class*=\"CommentObjectWrapper\"]'); if (l.length) l[l.length - 1].scrollIntoView({block: 'end'}); window.scrollBy(0, 1400); return l.length; }")
                end = time.time() + (4.0 if opened else 2.5)   # balasan yang baru dibuka butuh waktu dimuat
                count = before
                while time.time() < end:
                    await asyncio.sleep(0.4)
                    raw.extend(await self.js(tab, sc.JS_TIKTOK_COMMENTS))
                    await pull()
                    count = len(collected())
                    if count > before:
                        break
                stale = 0 if count > before else stale + 1
                done = stats.get("comments") is not None and count >= stats["comments"]
                if count >= limit or done or stale >= patience or time.time() > stop_at:
                    break
            await pull()
            diag["dom"] = len(sc.tiktok_comments_from_raw(raw, vid, limit))
            expected = stats.get("comments")
            have = len(collected())
            if (have == 0 and expected != 0) or (expected is not None and have < min(expected, limit)):
                await self.api_comments(tab, vid, add, lambda: len(collected()), limit, stop_at, diag)
                await pull()
            if not collected():
                diag["login"] = await self.logged_in()
            loaded = bool(stats) or bool(net) or (await self.js(tab, JS_STATE)).get("video", 0) > 0
            if sc.PROBE:
                await self.debug_dump(tab, "post_" + vid, force=True)
            elif not collected() and loaded and stats.get("comments") != 0:   # gagal dari dashboard: simpan bukti tampilan
                await self.debug_dump(tab, "post_" + vid, force=True, folder=os.path.join(data_dir(), "social_debug"))
            return None, loaded

        if not (self.ignore_cooldown or sc.PROBE) and (paused := cooldown_message()):
            return "error", [], paused, {}
        try:
            wall, loaded = await self.with_tab(work, f"video {vid}", block=False)   # halaman komentar dimuat utuh seperti browser biasa
        except Refused as e:
            cms = collected()
            return ("success", cms, "", stats) if cms else ("error", [], str(e), {})
        except TabLost as e:
            cms = collected()
            return ("success", cms, "", stats) if cms else ("error", [], str(e), {})
        cms = collected()
        if wall:
            return "error", [], {"login_required": "Sesi TikTok tidak berlaku / kedaluwarsa: login ulang (VNC atau --login tiktok)", "blocked": "TikTok menahan akun (captcha / pembatasan): selesaikan lewat VNC"}[wall], {}
        if not loaded and not cms:
            return "error", [], "Halaman video TikTok tidak termuat (tampilan berubah, video tidak tersedia, atau diminta verifikasi)", {}
        info = f"jalur halaman {diag['api']} jawaban, tampilan {diag['dom']} komentar, API langsung: {diag['direct']}"
        log(f"tiktok video {vid}: {len(cms)} komentar ({info})")
        expected = stats.get("comments")
        if not cms and expected != 0 and not (expected is None and diag["direct"] == "ok"):   # jangan dilaporkan "kosong" bila komentarnya tidak terbaca
            who = "" if diag["login"] is not False else " Chrome belum login TikTok: login lewat Layar VNC."
            total = f"TikTok menampilkan {expected} komentar, tetapi" if expected else "Komentar"
            return "error", [], f"[Pydoll] {total} tidak terbaca.{who} ({info})", stats
        return "success", cms, "", stats

    async def logged_in(self) -> bool | None:
        try:
            cookies = await asyncio.wait_for(self.browser.get_cookies(), 10)
        except Exception:  # noqa: BLE001
            return None
        return any(c.get("name") == "sessionid" and c.get("value") and "tiktok.com" in str(c.get("domain", "")) for c in cookies)


def tiktok_wall(state: dict) -> str | None:
    return sc.tiktok_wall(state.get("url", ""), state.get("body", ""), bool(state.get("captcha")), state.get("posts", 0) > 0, bool(state.get("password")))


def cookie_params(cookies: list[dict], now: float | None = None) -> list[dict]:
    """Cookie storage_state Playwright -> parameter CDP. Hanya domain TikTok yang belum kedaluwarsa."""
    now = time.time() if now is None else now
    out = []
    for c in cookies:
        dom = str(c.get("domain") or "")
        host = dom.lstrip(".").lower()
        if not (host == "tiktok.com" or host.endswith(".tiktok.com")) or not c.get("name"):
            continue
        p = {"name": c["name"], "value": str(c.get("value", "")), "domain": dom, "path": c.get("path") or "/", "secure": bool(c.get("secure")), "httpOnly": bool(c.get("httpOnly"))}
        if c.get("sameSite") in ("Strict", "Lax", "None"):
            p["sameSite"] = c["sameSite"]
        exp = c.get("expires", -1)
        if isinstance(exp, (int, float)) and exp > 0:
            if exp < now:
                continue
            p["expires"] = exp
        out.append(p)
    return out


# ---------- perintah ----------
async def login_check(session_dir: str) -> int:
    turn = sc.take_turn("uji login TikTok", 600, protocol=False)
    if turn is None:
        print(sc.QUEUE_TIMEOUT_MSG)
        return 1
    try:
        return await _login_check(session_dir)
    finally:
        if turn:
            turn.release()


async def _login_check(session_dir: str) -> int:
    tt = TikTok(session_dir, time.time() + 300)
    tt.ignore_cooldown = True
    try:
        await tt.open()
        st, items, err = await tt.search("indonesia", 5)
    finally:
        await tt.close()
    if st == "ok":
        with open(ready_marker(), "w") as f:
            f.write(str(int(time.time())))
        print(f"Uji pencarian TikTok lolos ({len(items)} video). TikTok siap dipakai ▶ Run.")
        return 0
    print(f"Belum lolos: {st} {err}\nLogin / selesaikan verifikasi di Chrome (lewat VNC), lalu jalankan perintah ini lagi.")
    return 1


# ---------- diagnosa ----------
async def look(tt: TikTok, tab, url: str, vid: str = "") -> dict:
    """Buka satu halaman dan catat apa yang diberikan TikTok (tanpa mencoba mengatasi penolakan)."""
    status, error = await tt.visit(tab, url)
    out = {"status": status, "error": error, "wall": None, "video": False, "user": "", "known": False, "api": None, "count": None}
    if error:
        return out
    state: dict = {}
    end = time.time() + num("TIKTOK_RESULT_WAIT", 15, 3, 90)
    while True:
        await asyncio.sleep(1)
        try:
            state = await tt.js(tab, JS_STATE)
        except TabLost:
            state = {}
        out["wall"] = tiktok_wall(state) if state else None
        out["video"] = state.get("video", 0) > 0
        if (out["video"] if vid else bool(state)) or out["wall"] or time.time() > end:
            break
    try:
        account = await tt.js(tab, JS_ACCOUNT)
        out["user"], out["known"] = account["user"], account["known"]
        if vid:
            out["count"] = sc.parse_count((await tt.js(tab, sc.JS_TIKTOK_STATS)).get("comments", ""))
    except TabLost:
        pass
    if vid:
        code, body = await tt.api_get(tab, f"/api/comment/list/?aweme_id={vid}&aid=1988&app_name=tiktok_web&device_platform=web_pc&app_language=id-ID&count=20&cursor=0")
        try:
            data = json.loads(body)
            n = len(data.get("comments") or [])
            note = f"HTTP {code}, {n} komentar" if data.get("status_code") in (0, None) else f"HTTP {code}, kode TikTok {data.get('status_code')}"
        except (ValueError, AttributeError):
            n, note = 0, f"HTTP {code}, " + ("jawaban kosong" if not body.strip() else "jawaban bukan data komentar")
        out["api"], out["api_note"] = n, note
    return out


def diagnosis(mine: dict, guest: dict | None) -> str:
    """Kesimpulan dari hasil look(): mine = {"home":…, "video":…} profil crawler; guest = sama tetapi jendela tamu tanpa login."""
    pages = [mine["home"], mine["video"]] + ([guest["home"], guest["video"]] if guest else [])
    guest_ok = bool(guest) and guest["video"]["video"]
    video = mine["video"]
    if video.get("api"):
        return "Komentar TERBACA lewat profil crawler. Jalankan Crawl komentar lagi."
    if all(p["error"] and "ERR_HTTP_RESPONSE_CODE_FAILURE" not in p["error"] for p in pages):
        return "Jaringan server / TIKTOK_PROXY bermasalah (bukan penolakan TikTok): periksa DNS, firewall, dan isi TIKTOK_PROXY."
    if (video["error"] or not video["video"]) and guest_ok:
        return ("Tanpa login video TERBUKA, dengan profil crawler TIDAK: sesi/cookie profil bermasalah. Buat profil baru lalu login lagi lewat VNC "
                "(langkahnya ada di README, bagian 'Buat profil TikTok baru').")
    if video["wall"] == "blocked":
        return "TikTok meminta captcha/verifikasi: buka Layar VNC, selesaikan sendiri, lalu jalankan diagnosa lagi."
    if mine["home"]["error"] and (not guest or guest["home"]["error"]):
        return ("TikTok menolak server ini, dengan maupun tanpa login: yang ditolak IP/server. Kode tidak bisa memperbaikinya. Hentikan crawl TikTok beberapa jam, "
                "turunkan TIKTOK_SEARCH_LIMIT, atau jalankan lewat koneksi/proxy milik sendiri (TIKTOK_PROXY).")
    if video["error"] or not video["video"]:
        return "Video tidak terbuka, dengan maupun tanpa login: coba tautan video lain. Bila semua video begitu, TikTok menahan IP server ini."
    if video["known"] and not video["user"]:
        return "Video terbuka tetapi profil crawler TIDAK login: login lewat Layar VNC, lalu `tiktok_pydoll.py login-check`."
    if video.get("count") == 0:
        return "Video ini memang tidak punya komentar menurut TikTok."
    return ("Video terbuka tetapi TikTok tidak memberikan daftar komentar ke Chrome ini. Buka video yang sama di Layar VNC dan klik ikon komentar: "
            "bila di sana juga kosong/diminta verifikasi, itu pembatasan TikTok pada akun/IP; bila di sana tampil, kirim hasil diagnosa ini beserta --probe-post.")


def describe(label: str, r: dict, video: bool) -> str:
    code = f"HTTP {r['status']}" if r["status"] else "tanpa kode HTTP"
    if r["error"]:
        return f"  {label}: DITOLAK/GAGAL ({code}, {r['error']})"
    bits = [code]
    if r["wall"]:
        bits.append({"blocked": "captcha/pembatasan", "login_required": "diminta login"}.get(r["wall"], r["wall"]))
    if video:
        bits.append("video tampil" if r["video"] else "video TIDAK tampil")
        if r.get("count") is not None:
            bits.append(f"jumlah komentar {r['count']}")
        bits.append("API komentar: " + r.get("api_note", "tidak dicoba"))
    if r["known"]:
        bits.append(f"login sebagai @{r['user']}" if r["user"] else "belum login")
    return f"  {label}: " + ", ".join(bits)


async def _diagnose(session_dir: str, nav: str) -> int:
    vid = nav.rstrip("/").split("/")[-1]
    tt = TikTok(session_dir, time.time() + 240)
    tt.ignore_cooldown = True
    results: dict[str, dict] = {}
    try:
        await tt.open()
        for key, title in (("mine", "Profil crawler"), ("guest", "Jendela tamu (tanpa login)")):
            context = tab = None
            try:
                if key == "guest":
                    context = await asyncio.wait_for(tt.browser.create_browser_context(), 20)
                    tab = await asyncio.wait_for(tt.browser.new_tab(browser_context_id=context), 20)
                else:
                    tab = await tt.new_tab(block=False)
                print(title + ":", flush=True)
                res = {"home": await look(tt, tab, home_of(nav))}
                print(describe("beranda", res["home"], False), flush=True)
                await asyncio.sleep(random.uniform(2.0, 4.0))
                res["video"] = await look(tt, tab, nav, vid)
                print(describe("video", res["video"], True), flush=True)
                results[key] = res
            except Exception as e:  # noqa: BLE001
                print(f"  {title}: pemeriksaan gagal ({type(e).__name__}: {str(e)[:160]})")
            finally:
                await tt.drop_tab(tab)
                if context:
                    try:
                        await asyncio.wait_for(tt.browser.delete_browser_context(context), 15)
                    except Exception:  # noqa: BLE001
                        pass
    finally:
        await tt.close()
    if "mine" not in results:
        print("Kesimpulan: Chrome tidak bisa diperiksa (lihat data/tiktok_chrome.log).")
        return 1
    if results["mine"]["video"].get("api"):
        clear_cooldown()
    print("Kesimpulan: " + diagnosis(results["mine"], results.get("guest")))
    return 0


async def diagnose(session_dir: str, url: str) -> int:
    nav = sc.tiktok_nav_url(url)
    if not nav:
        print("Beri tautan video TikTok, mis.: tiktok_pydoll.py diagnose https://www.tiktok.com/@akun/video/ID")
        return 1
    turn = sc.take_turn("diagnosa TikTok", 600, protocol=False)
    if turn is None:
        print(sc.QUEUE_TIMEOUT_MSG)
        return 1
    try:
        return await _diagnose(session_dir, nav)
    finally:
        if turn:
            turn.release()


def check(session_dir: str) -> int:
    ok = True

    def row(name: str, good: bool, note: str, required: bool = True) -> None:
        nonlocal ok
        ok = ok and (good or not required)
        print(f"  {'OK ' if good else 'BELUM'} {name}: {note}")

    print("TikTok (Pydoll + Chrome + VNC):")
    if pydoll_available():
        from importlib.metadata import version
        row("Pydoll", True, version("pydoll-python"))
    else:
        row("Pydoll", False, "pip install -r tools/requirements.txt")
    exe = find_chrome()
    ver = ""
    if exe:
        try:
            ver = subprocess.run([exe, "--version"], capture_output=True, text=True, timeout=15).stdout.strip()
        except (OSError, subprocess.TimeoutExpired):
            ver = "tidak bisa dijalankan"
    row("Chrome", bool(exe), f"{exe} {ver}" if exe else "tidak ditemukan")
    row("Xvfb", bool(shutil.which("Xvfb")), shutil.which("Xvfb") or "apt install xvfb")
    row("x11vnc", bool(shutil.which("x11vnc")), shutil.which("x11vnc") or "apt install x11vnc (untuk VNC)", False)
    novnc = bool(shutil.which("websockify")) and os.path.isdir("/usr/share/novnc")
    row("noVNC", novnc, "terpasang" if novnc else "apt install novnc websockify (opsional, VNC lewat browser)", False)
    row("Layanan desktop", supervisor_running(), "berjalan" if supervisor_running() else "tidak berjalan (Chrome dinyalakan sesuai kebutuhan, tanpa VNC)", False)
    row("Sesi", has_session(session_dir), "ada" if has_session(session_dir) else "login lewat VNC + login-check, atau unggah tiktok.json", False)
    return 0 if ok else 1


def main() -> int:
    ap = argparse.ArgumentParser(description="Crawler TikTok: Pydoll + Chrome Linux + VNC")
    ap.add_argument("command", choices=["desktop", "open", "login-check", "check", "diagnose"])
    ap.add_argument("url", nargs="?", default="https://www.tiktok.com/login")
    ap.add_argument("--session-dir", default=os.path.join(ROOT, "data", "social_session"))
    a = ap.parse_args()
    if a.command == "desktop":
        return Desktop().run()
    if a.command == "check":
        return check(a.session_dir)
    if a.command == "open":
        if supervisor_running():
            request_chrome(900)   # Chrome tetap hidup 15 menit untuk login manual
            end = time.time() + 45
            while cdp_ws() is None and time.time() < end:
                time.sleep(0.5)
        if cdp_ws() is None:
            print("Chrome belum siap: pastikan layanan desktop berjalan (systemctl start analisaas-tiktok) dan tidak ada crawler lain yang sedang jalan.")
            return 1
        cdp_json("/json/new?" + quote(a.url, safe=":/?=&%"), "PUT")
        print("Dibuka di Chrome. Lihat lewat VNC.")
        return 0
    if a.command == "diagnose":
        return asyncio.run(diagnose(a.session_dir, a.url))
    return asyncio.run(login_check(a.session_dir))


if __name__ == "__main__":
    sys.exit(main())
