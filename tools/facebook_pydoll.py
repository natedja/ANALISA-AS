#!/usr/bin/env python3
"""
Mesin pencarian Facebook: Pydoll + Google Chrome NON-HEADLESS di layar virtual (Xvfb) yang SAMA dengan TikTok (terlihat lewat VNC/noVNC yang sama).
TIDAK RESMI dan rapuh. Dipakai otomatis oleh tools/social_crawl.py untuk pencarian Facebook (FACEBOOK_ENGINE=pydoll, bawaan); komentar Facebook tetap Playwright.

Tidak mengubah apa pun pada TikTok. Yang dipakai bersama: layar virtual, VNC, noVNC (port yang sama), file Chrome, dan antrian browser (satu crawler pada satu waktu).
Yang terpisah: profil Chrome (data/facebook_profile), port debug CDP (9334; TikTok 9333), kunci (facebook_browser.lock), dan log (data/facebook_chrome.log).

Perintah:
  python3 tools/facebook_pydoll.py open [URL]      # buka Chrome Facebook di layar VNC (untuk login manual); tetap terbuka sampai Anda menekan Enter / Ctrl+C
  python3 tools/facebook_pydoll.py login-check     # uji pencarian; bila lolos, Facebook ditandai siap dipakai ▶ Run
  python3 tools/facebook_pydoll.py check           # cek Pydoll, Chrome, layar, VNC, dan sesi

Pengaturan (.env, semuanya opsional): lihat bagian "Crawler Facebook (Pydoll)" di .env.example.
Captcha/verifikasi TIDAK diselesaikan otomatis: bila muncul, crawler menunggu FACEBOOK_CAPTCHA_WAIT detik supaya Anda menyelesaikannya lewat VNC.
"""
from __future__ import annotations

import argparse
import asyncio
import json
import logging
import os
import random
import re
import subprocess
import sys
import time
import urllib.request
from urllib.parse import quote

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(HERE)
if HERE not in sys.path:
    sys.path.insert(0, HERE)

if "social_crawl" not in sys.modules and sys.modules.get("__main__") is not None and os.path.basename(getattr(sys.modules["__main__"], "__file__", "") or "") == "social_crawl.py":
    sys.modules["social_crawl"] = sys.modules["__main__"]   # dimuat dari social_crawl.py yang sedang berjalan: jangan memuat salinan kedua

import social_crawl as sc  # noqa: E402
import tiktok_pydoll as tp  # noqa: E402  (layar virtual, VNC, Chrome, dan kunci dipakai bersama; modul ini TIDAK mengubahnya)

_ENV_KEYS = ("ENGINE", "CDP_PORT", "PROFILE_DIR", "CHROME_ARGS", "PROXY", "NO_SANDBOX", "START_TIMEOUT", "BLOCK_MEDIA", "CAPTCHA_WAIT", "PAGE_RETRIES", "PAGE_TIMEOUT",
             "RESULT_WAIT", "JOB_TIMEOUT", "SEARCH_SECONDS", "SCROLLS", "STALE_LIMIT", "SCROLL_PX", "SCROLL_WAIT_MS", "HOME_URL")


def load_env_file(path: str = os.path.join(ROOT, ".env")) -> None:
    """Baca FACEBOOK_<kunci> (daftar di atas) dari .env bila belum ada di environment (FACEBOOK_USE_API, FACEBOOK_ACCESS_TOKEN, dsb. TIDAK dibaca)."""
    pat = re.compile(r"^\s*(FACEBOOK_(?:" + "|".join(_ENV_KEYS) + r"))\s*=\s*(.*?)\s*$")
    try:
        with open(path, encoding="utf-8") as f:
            for line in f:
                m = pat.match(line)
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
cfg, num, log = tp.cfg, tp.num, tp.log
TabLost = tp.TabLost


# ---------- pengaturan ----------
def profile_dir() -> str:
    return cfg("FACEBOOK_PROFILE_DIR", os.path.join(tp.data_dir(), "facebook_profile"))


def ready_marker() -> str:
    return os.path.join(profile_dir(), ".analisaas_ready")


def cdp_port() -> int:
    return num("FACEBOOK_CDP_PORT", 9334, 1024, 65535)


def engine_wanted() -> bool:
    return cfg("FACEBOOK_ENGINE", "pydoll").lower() == "pydoll"


def has_session(session_dir: str) -> bool:
    """Ada sesi login: facebook.json (cookie hasil --login, diimpor ke profil) ATAU profil Chrome yang sudah lolos `login-check`."""
    return os.path.isfile(os.path.join(session_dir, "facebook.json")) or os.path.isfile(ready_marker())


def check_ports() -> None:
    if cdp_port() == tp.cdp_port():
        raise RuntimeError(f"FACEBOOK_CDP_PORT ({cdp_port()}) sama dengan TIKTOK_CDP_PORT: ganti salah satunya")
    if os.path.abspath(profile_dir()) == os.path.abspath(tp.profile_dir()):
        raise RuntimeError("FACEBOOK_PROFILE_DIR sama dengan profil TikTok: pakai folder berbeda")


# ---------- Chrome (layar & VNC dipakai bersama TikTok) ----------
def cdp_json(path: str, method: str = "GET", timeout: float = 3.0):
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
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
    """Tutup Chrome Facebook lewat Browser.close supaya cookie tersimpan ke profil."""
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
        except Exception:  # noqa: BLE001
            pass
        try:
            proc.wait(timeout=12)
        except subprocess.TimeoutExpired:
            pass
    tp.stop_proc(proc)


def chrome_command(exe: str, no_sandbox: bool, start_url: str = "about:blank") -> list[str]:
    w, h = (cfg("TIKTOK_SCREEN", "1366x900x24").split("x") + ["900"])[:2]
    cmd = [exe, f"--user-data-dir={profile_dir()}", "--remote-debugging-address=127.0.0.1", f"--remote-debugging-port={cdp_port()}",
           "--no-first-run", "--no-default-browser-check", "--hide-crash-restore-bubble", "--password-store=basic", "--disable-dev-shm-usage", "--disable-gpu",
           "--lang=id-ID", f"--window-size={w},{h}", "--window-position=0,0", "--autoplay-policy=user-gesture-required",
           "--disable-background-timer-throttling", "--disable-renderer-backgrounding", "--disable-backgrounding-occluded-windows"]
    if no_sandbox:
        cmd.append("--no-sandbox")
    if cfg("FACEBOOK_PROXY"):
        cmd.append("--proxy-server=" + cfg("FACEBOOK_PROXY"))
    cmd += cfg("FACEBOOK_CHROME_ARGS").split()
    cmd.append(start_url)
    return cmd


def launch_chrome(start_url: str = "about:blank") -> subprocess.Popen:
    """Nyalakan Chrome Facebook (non-headless) di layar virtual bersama dan tunggu port debug-nya siap."""
    check_ports()
    exe = tp.find_chrome()
    if not exe:
        raise RuntimeError("Google Chrome tidak ditemukan: pasang google-chrome-stable atau isi TIKTOK_CHROME_PATH")
    if tp.port_open(cdp_port()):
        raise RuntimeError(f"Port debug {cdp_port()} dipakai proses lain (ganti FACEBOOK_CDP_PORT)")
    os.makedirs(profile_dir(), mode=0o700, exist_ok=True)
    env = {**os.environ, "DISPLAY": tp.display_name(), "TZ": "Asia/Jakarta", "LANGUAGE": "id_ID"}
    forced = cfg("FACEBOOK_NO_SANDBOX") == "1" or cfg("TIKTOK_NO_SANDBOX") == "1" or (hasattr(os, "geteuid") and os.geteuid() == 0)
    for no_sandbox in ([True] if forced else [False, True]):
        proc = tp.spawn(chrome_command(exe, no_sandbox, start_url), "facebook_chrome.log", env)
        end = time.time() + num("FACEBOOK_START_TIMEOUT", 30, 5, 120)
        while time.time() < end and proc.poll() is None:
            if cdp_ws():
                return proc
            time.sleep(0.25)
        tp.stop_proc(proc)
    raise RuntimeError("Chrome Facebook gagal dijalankan (lihat data/facebook_chrome.log)")


# ---------- skrip halaman ----------
JS_STATE = r"""
() => {
  const body = (document.body ? document.body.innerText : '') || '';
  return {url: location.href, body: body.slice(0, 6000).toLowerCase(), password: !!document.querySelector('input[type="password"]'),
    posts: document.querySelectorAll('[role="feed"] a[href], [role="article"] a[href]').length,
    articles: document.querySelectorAll('[role="article"]').length};
}
"""

JS_RECT = r"""
(id) => {
  const a = document.querySelector('[data-tsx="' + id + '"]'); if (!a) return null;
  try { a.scrollIntoView({block: 'nearest'}); } catch (e) {}
  const r = a.getBoundingClientRect();
  if (r.width < 2 || r.height < 2 || r.bottom < 0 || r.top > innerHeight) return null;
  return {x: r.left + r.width / 2, y: r.top + r.height / 2};
}
"""

JS_SCROLL = r"""
() => { const d = document.scrollingElement || document.documentElement; return {y: Math.round(d.scrollTop), h: d.scrollHeight, ih: innerHeight}; }
"""


def wall_of(state: dict) -> str | None:
    """login_required / blocked bila halaman bukan hasil pencarian Facebook, selain itu None."""
    url = str(state.get("url") or "").lower()
    if "/checkpoint" in url or "captcha" in url or "/challenge" in url:
        return "blocked"
    if "/login" in url or "login.php" in url or state.get("password"):
        return "login_required"
    if not state.get("posts") and any(k in str(state.get("body") or "") for k in sc._BLOCKED_ANY):
        return "blocked"
    return None


def cookie_params(cookies: list[dict], now: float | None = None) -> list[dict]:
    """Cookie storage_state Playwright -> parameter CDP. Hanya domain Facebook yang belum kedaluwarsa."""
    now = time.time() if now is None else now
    out = []
    for c in cookies:
        host = str(c.get("domain") or "").lstrip(".").lower()
        if not (host == "facebook.com" or host.endswith(".facebook.com")) or not c.get("name"):
            continue
        p = {"name": c["name"], "value": str(c.get("value", "")), "domain": str(c.get("domain")), "path": c.get("path") or "/", "secure": bool(c.get("secure")), "httpOnly": bool(c.get("httpOnly"))}
        if c.get("sameSite") in ("Strict", "Lax", "None"):
            p["sameSite"] = c["sameSite"]
        exp = c.get("expires", -1)
        if isinstance(exp, (int, float)) and exp > 0:
            if exp < now:
                continue
            p["expires"] = exp
        out.append(p)
    return out


# ---------- sesi crawling ----------
class Facebook:
    """Satu sesi pencarian Facebook: menyalakan (atau menyambung ke) Chrome Facebook di layar virtual bersama, lalu menutupnya setelah selesai bila dinyalakan di sini."""

    def __init__(self, session_dir: str, deadline: float | None = None):
        self.session_dir = session_dir
        self.deadline = deadline or time.time() + 600
        self.browser = None
        self.own_chrome: subprocess.Popen | None = None
        self.own_xvfb: subprocess.Popen | None = None
        self.lock = tp.Lock("facebook_browser.lock")
        self.cookies_done = False

    # --- browser ---
    async def open(self) -> None:
        check_ports()
        while not self.lock.acquire():
            if time.time() > self.deadline - 20:
                raise RuntimeError("Browser Facebook sedang dipakai proses lain; coba lagi")
            await asyncio.sleep(2)
        try:
            await self.ensure_browser()
        except BaseException:
            self.lock.release()
            raise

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
        ws = cdp_ws()
        if ws is None:
            await tp.wait_chrome_parked()   # beri waktu layanan desktop mengistirahatkan Chrome TikTok (RAM), kecuali sedang ditonton lewat VNC
            if not tp.display_ready(tp.display_name()):
                self.own_xvfb = tp.start_xvfb()
            self.own_chrome = launch_chrome()
            ws = cdp_ws()
        options = ChromiumOptions()
        options.page_load_state = PageLoadState.INTERACTIVE
        self.browser = Chrome(options=options)
        await asyncio.wait_for(self.browser.connect(ws), 20)
        self.cookies_done = False
        await self.import_cookies()

    async def import_cookies(self) -> None:
        """Cookie dari data/social_session/facebook.json (hasil --login) dimasukkan ke profil Chrome bila berkasnya lebih baru dari impor terakhir."""
        if self.cookies_done:
            return
        self.cookies_done = True
        src = os.path.join(self.session_dir, "facebook.json")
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
                log("facebook: facebook.json tidak berisi cookie Facebook yang masih berlaku")
                return
            await asyncio.wait_for(self.browser.set_cookies(cookies), 20)
            os.makedirs(profile_dir(), exist_ok=True)
            with open(stamp, "w") as f:
                f.write(mtime)
            log(f"facebook: {len(cookies)} cookie sesi diimpor ke profil Chrome")
        except Exception as e:  # noqa: BLE001
            log("facebook: cookie sesi gagal diimpor:", type(e).__name__, str(e)[:150])

    async def _drop_connection(self) -> None:
        if self.browser is not None:
            try:
                await asyncio.wait_for(self.browser.close(), 8)   # hanya memutus sambungan
            except Exception:  # noqa: BLE001
                pass
            self.browser = None

    async def close(self) -> None:
        try:
            if self.browser is not None and self.own_chrome is not None:
                try:
                    await asyncio.wait_for(self.browser.stop(), 15)
                    self.browser = None
                except Exception:  # noqa: BLE001
                    pass
            await self._drop_connection()
        finally:
            if self.own_chrome is not None:
                quit_chrome(self.own_chrome)
                self.own_chrome = None
            if self.own_xvfb is not None:
                tp.stop_proc(self.own_xvfb)
                self.own_xvfb = None
            self.lock.release()

    # --- tab & halaman ---
    async def new_tab(self):
        tab = await asyncio.wait_for(self.browser.new_tab(), 20)
        if cfg("FACEBOOK_BLOCK_MEDIA", "1") == "1":   # video & font tidak dibutuhkan; gambar tetap dimuat supaya captcha terlihat di VNC
            try:
                await asyncio.wait_for(tab.enable_network_events(), 10)
                await asyncio.wait_for(tab._execute_command({"method": "Network.setBlockedURLs", "params": {"urls": ["*.mp4*", "*.webm*", "*.m3u8*", "*.woff", "*.woff2", "*.ttf"]}}), 10)
            except Exception as e:  # noqa: BLE001
                log("facebook: pemblokiran video tidak aktif:", type(e).__name__)
        return tab

    async def drop_tab(self, tab) -> None:
        if tab is None:
            return
        try:
            await asyncio.wait_for(tab.close(), 8)
        except Exception:  # noqa: BLE001
            pass

    async def with_tab(self, work, label: str):
        """Jalankan work(tab). Bila tab/browser tertutup, crash, atau macet: buka tab baru (nyalakan ulang browser bila perlu) lalu ulangi."""
        tries = num("FACEBOOK_PAGE_RETRIES", 3, 1, 6)
        last = ""
        for n in range(1, tries + 1):
            tab = None
            try:
                await self.ensure_browser()
                tab = await self.new_tab()
                budget = num("FACEBOOK_JOB_TIMEOUT", 240, 30, 900) + num("FACEBOOK_CAPTCHA_WAIT", 60, 0, 600)
                return await asyncio.wait_for(work(tab), min(budget, max(20.0, self.deadline - time.time() + 20)))
            except Exception as e:  # noqa: BLE001
                last = f"{type(e).__name__}: {str(e)[:160]}"
                log(f"facebook {label}: halaman terputus ({last})" + (f", dibuka ulang otomatis ({n + 1}/{tries})" if n < tries else ""))
                if not await self.alive():
                    await self._drop_connection()
                if n >= tries or time.time() > self.deadline - 15:
                    break
                await asyncio.sleep(min(2 * n, 6))
            finally:
                await self.drop_tab(tab)
        raise TabLost(last or "halaman tidak bisa dibuka")

    async def js(self, tab, fn: str, arg=None, timeout: float = 15.0):
        # Runtime.evaluate langsung (sama seperti TikTok): hasil selalu JSON; arg (bila ada) diteruskan sebagai argumen tunggal fungsi
        call = "" if arg is None else json.dumps(arg)
        res = await asyncio.wait_for(tab._execute_command({"method": "Runtime.evaluate", "params": {"expression": f"JSON.stringify(({fn.strip()})({call}))", "returnByValue": True}}), timeout)
        out = res.get("result", {})
        if out.get("exceptionDetails"):
            raise TabLost("skrip halaman gagal: " + str(out["exceptionDetails"].get("text", ""))[:120])
        v = out.get("result", {}).get("value")
        if v is None:
            raise TabLost("halaman tidak memberi jawaban")
        return json.loads(v)

    async def goto(self, tab, url: str) -> None:
        from pydoll.exceptions import NavigationError, PageLoadTimeout
        limit = num("FACEBOOK_PAGE_TIMEOUT", 30, 5, 120)
        try:
            await asyncio.wait_for(tab.go_to(url, timeout=limit), limit + 10)
        except (PageLoadTimeout, asyncio.TimeoutError):
            log("facebook: halaman lambat selesai dimuat, isi yang sudah ada diperiksa")
        except NavigationError as e:
            raise TabLost(f"navigasi gagal: {e.error_text}")

    async def mouse(self, tab, kind: str, x: float, y: float, dy: float = 0) -> None:
        params = {"type": kind, "x": x, "y": y}
        if kind == "mouseWheel":
            params.update({"deltaX": 0, "deltaY": dy})
        await asyncio.wait_for(tab._execute_command({"method": "Input.dispatchMouseEvent", "params": params}), 8)

    async def wait_human(self, tab, label: str) -> bool:
        """Captcha/checkpoint: TIDAK diselesaikan otomatis. Bila VNC aktif, tunggu Anda menyelesaikannya."""
        secs = num("FACEBOOK_CAPTCHA_WAIT", 60, 0, 600)
        if not secs or not tp.port_open(tp.vnc_port()):
            return False
        log(f"facebook {label}: verifikasi muncul. Selesaikan lewat VNC (port {tp.vnc_port()} / noVNC {tp.novnc_port()}) dalam {secs} detik…")
        try:
            await asyncio.wait_for(tab.bring_to_front(), 5)
        except Exception:  # noqa: BLE001
            pass
        end = min(time.time() + secs, self.deadline - 10)
        while time.time() < end:
            await asyncio.sleep(2)
            if wall_of(await self.js(tab, JS_STATE)) != "blocked":
                log(f"facebook {label}: verifikasi selesai, crawling dilanjutkan")
                return True
        return False

    async def debug_dump(self, tab, name: str, force: bool = False) -> None:
        if not (os.environ.get("SOCIAL_CRAWL_DEBUG") or force):
            return
        d = os.environ.get("SOCIAL_CRAWL_DEBUG_DIR") or "social_debug"
        try:
            os.makedirs(d, exist_ok=True)
            base = os.path.join(d, f"facebook_{re.sub(r'[^a-z0-9]+', '_', name.lower())[:40]}_{int(time.time())}")
            with open(base + ".struct.json", "w", encoding="utf-8") as f:
                json.dump(await self.js(tab, sc.JS_STRUCT), f, ensure_ascii=False, indent=1)
            await asyncio.wait_for(tab.take_screenshot(base + ".png"), 20)
            log("debug disimpan:", base + ".png / .struct.json")
        except Exception as e:  # noqa: BLE001
            log("debug gagal:", type(e).__name__, str(e)[:120])

    async def reveal_links(self, tab, cap: int = 14) -> None:
        """Facebook mengisi alamat asli tautan waktu & tooltip tanggalnya baru saat kursor diarahkan ke sana (sama seperti versi Playwright)."""
        try:
            ids = await self.js(tab, sc.JS_TAG_TS, cap)
        except Exception:  # noqa: BLE001
            return
        for i in ids:
            try:
                pos = await self.js(tab, JS_RECT, i)
                if not pos:
                    continue
                await self.mouse(tab, "mouseMoved", pos["x"], pos["y"])
                await asyncio.sleep(0.26)
                await self.js(tab, sc.JS_TIP, i)
            except Exception:  # noqa: BLE001
                pass

    # --- pencarian ---
    async def search(self, term: str, limit: int, seconds: float | None = None) -> tuple[str, list[dict], str]:
        seconds = min(seconds or num("FACEBOOK_SEARCH_SECONDS", 120, 20, 900), num("FACEBOOK_JOB_TIMEOUT", 240, 30, 900) - 20)
        stop_at = min(self.deadline - 10, time.time() + seconds)
        info = {"scrolls": 0, "why": "batas guliran"}
        found: dict[str, dict] = {}   # dikumpulkan lintas gulir: feed Facebook membuang kartu yang keluar layar
        url = sc.PLATFORMS["facebook"]["search"].format(q=quote(term))

        def merge(raw: list[dict]) -> None:
            for r in raw:
                key = sc.canon_url(r.get("href", ""), "facebook")
                old = found.get(key)
                if old is None or len(" ".join(r.get("lines") or [])) > len(" ".join(old.get("lines") or [])):
                    found[key] = r

        def items() -> list[dict]:
            return sc.items_from_raw(list(found.values()), "facebook", limit)

        async def collect(tab) -> None:
            try:   # "Lihat selengkapnya": hashtag biasanya di akhir caption
                if await self.js(tab, sc.JS_FB_SEE_MORE):
                    await asyncio.sleep(0.6)
            except TabLost:
                pass
            await self.reveal_links(tab)
            merge(await self.js(tab, sc.JS_FACEBOOK))

        async def work(tab):
            await self.goto(tab, url)
            wait = num("FACEBOOK_RESULT_WAIT", 20, 3, 90)
            start, reloaded, state, wall = time.time(), False, {}, None
            while True:   # tunggu sampai hasil sungguhan muncul (halaman dimuat bertahap)
                state = await self.js(tab, JS_STATE)
                wall = wall_of(state)
                if state.get("posts", 0) > 0 and not wall:
                    break
                if wall == "blocked" and await self.wait_human(tab, f"'{term}'"):
                    start = time.time()
                    continue
                if wall and time.time() - start >= 2.0:
                    await self.debug_dump(tab, term)
                    return wall
                if time.time() - start >= wait:
                    if reloaded or time.time() > self.deadline - 15:
                        break
                    reloaded = True
                    log(f"facebook '{term}': isi belum muncul, halaman dimuat ulang otomatis")
                    try:
                        await asyncio.wait_for(tab.refresh(), 40)
                    except Exception:  # noqa: BLE001
                        await self.goto(tab, url)
                    start = time.time()
                await asyncio.sleep(0.5)
            patience = num("FACEBOOK_STALE_LIMIT", 6, 2, 30)
            stale = 0
            px = num("FACEBOOK_SCROLL_PX", 1800, 400, 6000)
            wait_ms = num("FACEBOOK_SCROLL_WAIT_MS", 2500, 300, 15000)
            for n in range(num("FACEBOOK_SCROLLS", 60, 0, 400) + 1):
                before = len(items())
                await collect(tab)
                if len(items()) >= limit:
                    info["why"] = "batas jumlah"
                    break
                known = set(found)
                await self.mouse(tab, "mouseWheel", 683, 450, px)
                info["scrolls"] = n + 1
                end = time.time() + wait_ms / 1000
                while time.time() < end:   # lanjut begitu kartu baru muncul
                    await asyncio.sleep(0.4)
                    merge(await self.js(tab, sc.JS_FACEBOOK))
                    if set(found) - known:
                        break
                sc_state = await self.js(tab, JS_SCROLL)
                at_end = sc_state["y"] + sc_state["ih"] >= sc_state["h"] - 6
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
                if wall_of(await self.js(tab, JS_STATE)) == "blocked" and not await self.wait_human(tab, f"'{term}'"):
                    info["why"] = "captcha"
                    break
            await collect(tab)
            log(f"facebook '{term}': {len(found)} kartu terbaca, {len(items())} dipakai, {info['scrolls']} guliran, berhenti karena {info['why']}")
            if not items() or sc.PROBE:
                await self.debug_dump(tab, term, force=sc.PROBE)
            return None

        try:
            wall = await self.with_tab(work, f"'{term}'")
        except TabLost as e:
            return ("ok", items(), "") if items() else ("error", [], str(e))
        if items():
            if os.path.isfile(ready_marker()):
                os.utime(ready_marker())   # sesi profil terbukti masih berlaku
            return "ok", items(), ""
        if wall:
            return wall, [], {"login_required": "Sesi login Facebook tidak berlaku: login lewat VNC (`facebook_pydoll.py open`) lalu jalankan `facebook_pydoll.py login-check`, atau --login facebook",
                              "blocked": "Facebook menahan akun (captcha / pembatasan): selesaikan lewat VNC lalu Run lagi"}[wall]
        return "no_results", [], ""


# ---------- perintah ----------
async def _login_check(session_dir: str) -> int:
    fb = Facebook(session_dir)
    try:
        await fb.open()
    except Exception as e:  # noqa: BLE001
        print(f"GAGAL membuka Chrome Facebook: {e}")
        return 1
    try:
        st, items, err = await fb.search("indonesia", 3, 60)
    finally:
        await fb.close()
    print(f"Uji pencarian Facebook: {st}, {len(items)} postingan" + (f" ({err})" if err else ""))
    if st == "ok":
        os.makedirs(profile_dir(), exist_ok=True)
        with open(ready_marker(), "w") as f:
            f.write(str(int(time.time())))
        print("Facebook ditandai siap dipakai ▶ Run.")
        return 0
    if os.path.isfile(ready_marker()):
        os.remove(ready_marker())
    return 1


def login_check(session_dir: str) -> int:
    if tp.lock_held("facebook_browser.lock"):
        print("Browser Facebook sedang dipakai proses lain (Run?). Coba lagi nanti.")
        return 1
    return asyncio.run(_login_check(session_dir))


def open_chrome(url: str) -> int:
    """Buka Chrome Facebook di layar VNC bersama (untuk login manual). Tetap terbuka sampai Enter / Ctrl+C, lalu ditutup dengan baik (cookie tersimpan)."""
    check_ports()
    if cdp_ws() is not None:
        print("Chrome Facebook sudah terbuka (lihat lewat VNC/noVNC).")
        return 0
    own_xvfb = None
    if not tp.display_ready(tp.display_name()):
        own_xvfb = tp.start_xvfb()
        print("Layanan desktop TikTok tidak berjalan: layar virtual dinyalakan sementara (VNC tidak tersedia). Jalankan layanan desktop supaya bisa dilihat lewat VNC.")
    proc = launch_chrome(url)
    print(f"Chrome Facebook terbuka di layar {tp.display_name()} (VNC {tp.vnc_port() or 'mati'} / noVNC {tp.novnc_port() or 'mati'}).")
    print("Login ke Facebook dengan AKUN KHUSUS crawling (bukan akun utama), selesaikan verifikasi/2FA, lalu tekan Enter di sini.")
    try:
        input()
    except (EOFError, KeyboardInterrupt):
        pass
    finally:
        quit_chrome(proc)
        if own_xvfb is not None:
            tp.stop_proc(own_xvfb)
    print("Chrome Facebook ditutup (cookie tersimpan). Lanjut: python3 tools/facebook_pydoll.py login-check")
    return 0


def check(session_dir: str) -> int:
    bad = 0

    def row(name: str, good: bool, note: str, required: bool = True) -> None:
        nonlocal bad
        print(f"{'OK  ' if good else ('GAGAL' if required else 'info')}  {name}: {note}")
        if required and not good:
            bad += 1

    row("Pydoll", tp.pydoll_available(), "terpasang" if tp.pydoll_available() else "pip install -r tools/requirements.txt")
    exe = tp.find_chrome()
    row("Google Chrome", bool(exe), exe or "pasang google-chrome-stable atau isi TIKTOK_CHROME_PATH")
    disp = tp.display_ready(tp.display_name())
    row("Layar virtual " + tp.display_name(), disp, "siap (dipakai bersama TikTok)" if disp else "belum hidup: jalankan layanan analisaas-tiktok (dinyalakan sementara saat Run bila tidak ada)", False)
    row("VNC / noVNC", tp.port_open(tp.vnc_port()), f"port {tp.vnc_port()} / {tp.novnc_port()} (sama dengan TikTok)", False)
    try:
        check_ports()
        row("Port & profil terpisah dari TikTok", True, f"CDP {cdp_port()} (TikTok {tp.cdp_port()}), profil {profile_dir()}")
    except RuntimeError as e:
        row("Port & profil terpisah dari TikTok", False, str(e))
    row("Sesi login", has_session(session_dir), "ada (facebook.json atau profil lolos login-check)" if has_session(session_dir) else "belum: `facebook_pydoll.py open` lalu `login-check`, atau unggah facebook.json", False)
    row("Mesin aktif", engine_wanted(), cfg("FACEBOOK_ENGINE", "pydoll"), False)
    return 1 if bad else 0


def main() -> int:
    ap = argparse.ArgumentParser(description="Pencarian Facebook lewat Pydoll (non-headless, layar virtual bersama TikTok)")
    ap.add_argument("command", choices=["open", "login-check", "check"])
    ap.add_argument("url", nargs="?", default="https://www.facebook.com/")
    ap.add_argument("--session-dir", default=os.path.join(tp.data_dir(), "social_session"))
    a = ap.parse_args()
    if a.command == "open":
        return open_chrome(a.url)
    if a.command == "login-check":
        return login_check(a.session_dir)
    return check(a.session_dir)


if __name__ == "__main__":
    sys.exit(main())
