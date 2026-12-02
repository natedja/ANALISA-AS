#!/usr/bin/env python3
"""
Crawler komentar Instagram — versi VPS dari notebook "Crawler_Comments" (Playwright + Chromium headless, tanpa login).

Dipanggil oleh Analisaas (src/comments.php), bukan dijalankan manual:
  masukan  (stdin) : JSON  [{"id": 123, "url": "https://www.instagram.com/p/XXXX/"}, ...]
  keluaran (stdout): SATU baris JSON per postingan, langsung setelah postingan itu selesai:
                     {"id": 123, "status": "success" | "panel_not_found" | "error", "comments": [...], "error": "..."}
                     tiap komentar: {"comment_id", "username", "text", "permalink"}
  log      (stderr): catatan proses (dibaca Analisaas hanya bila gagal).

Pasang sekali di server (sebagai user situs):
  pip install -r tools/requirements.txt
  python3 -m playwright install chromium
  sudo python3 -m playwright install-deps chromium      # pustaka sistem (libatk, libgbm, libnss3, ...)

Cek:   python3 tools/instagram_comments.py --check
Uji:   echo '[{"id":1,"url":"https://www.instagram.com/p/XXXX/"}]' | python3 tools/instagram_comments.py

Catatan: ini membaca halaman publik Instagram seperti browser biasa. Instagram bisa mengubah tampilan atau meminta login kapan saja;
bila itu terjadi, status menjadi "panel_not_found" dan POST_SELECTOR di bawah perlu disesuaikan.
"""
from __future__ import annotations

import argparse
import asyncio
import json
import os
import re
import sys
from urllib.parse import urlparse

# ---- konfigurasi (nilai notebook, dipersingkat supaya satu postingan tidak memakan waktu terlalu lama) ----
WAIT_SECONDS = 7            # tunggu setelah halaman terbuka
SCROLL_AMOUNT = 500
WAIT_AFTER_SCROLL = 1500    # ms
MAX_SCROLLS = 120           # notebook: 300
IDLE_LIMIT = 4              # berhenti setelah N kali di dasar panel tanpa komentar baru (notebook: 10)
MAX_COMMENTS = 1000         # batas komentar per postingan
POST_SELECTOR = "div.x5yr21d.xw2csxc.x1odjw0f.x1n2onr6"   # panel komentar (kelas CSS Instagram; sama dengan notebook)

IG_HOSTS = {"instagram.com", "www.instagram.com"}
IG_PATH = re.compile(r"^/(?:[A-Za-z0-9._]+/)?(?:p|reel|reels|tv)/[A-Za-z0-9_-]+/?$")

# baris yang bukan isi komentar pada teks blok komentar (nama akun, waktu, tombol)
_TIME = re.compile(r"^\d+\s?(s|m|h|d|w|y|dtk|mnt|j|hr|mgg|bln|thn|detik|menit|jam|hari|minggu|bulan|tahun|sec|min|hours?|days?|weeks?|years?)\.?$", re.I)
_META = re.compile(
    r"^(reply|balas|see translation|lihat terjemahan|edited|diedit|verified|terverifikasi|author|pembuat|pinned|disematkan|like|suka|·|•|"
    r"[\d.,]+\s*(rb|jt|k|m)?\s*(likes?|suka)|"
    r"(view|lihat|hide|sembunyikan)\b.*\b(repl(y|ies)|balasan)\b.*|"
    r"[—–-]+\s*(view|lihat|hide|sembunyikan)\b.*)$",
    re.I,
)


def log(*a) -> None:
    print(*a, file=sys.stderr, flush=True)


def emit(obj: dict) -> None:
    sys.stdout.write(json.dumps(obj, ensure_ascii=False) + "\n")
    sys.stdout.flush()


def valid_instagram_url(url: str) -> bool:
    try:
        u = urlparse(url)
    except ValueError:
        return False
    return u.scheme == "https" and (u.hostname or "").lower() in IG_HOSTS and bool(IG_PATH.match(u.path))


def clean_comment(raw: str, username: str) -> str:
    """Ambil isi komentar dari teks blok komentar: buang nama akun, waktu ("2w", "3 mgg"), jumlah suka, tombol Balas/Reply, dst."""
    out = []
    for line in (raw or "").splitlines():
        s = line.strip()
        if not s or (username and s.lower() == username.lower()) or _TIME.match(s) or _META.match(s):
            continue
        out.append(s)
    return re.sub(r"\s+", " ", " ".join(out)).strip()[:2000]


async def dismiss_popups(page) -> None:
    for name in ("Decline optional cookies", "Tolak cookie opsional"):
        cookie = page.get_by_role("button", name=name, exact=True)
        if await cookie.count():
            try:
                await cookie.first.click(timeout=3000)
                log("  dialog cookie ditutup")
                await page.wait_for_timeout(1000)
            except Exception:
                pass
    close = page.locator('svg[aria-label="Close"], svg[aria-label="Tutup"]')
    if await close.count():
        try:
            await close.first.click(timeout=3000)
            log("  popup daftar/login ditutup")
            await page.wait_for_timeout(1000)
        except Exception:
            pass


async def find_comments_panel(page):
    candidates = page.locator(POST_SELECTOR)
    for i in range(await candidates.count()):
        candidate = candidates.nth(i)
        try:
            if await candidate.locator('a[href*="/c/"]').count() > 0:
                h = await candidate.evaluate("el => el.clientHeight")
                if h > 100:
                    return candidate
        except Exception:
            continue
    return None


# String mentah (r""") supaya \/ di regex JavaScript tidak dianggap escape Python.
_EXTRACT_JS = r"""
panel => {
  const out = [];
  // Teks komentar per simpul teks (satu baris per simpul): tidak bergantung pada baris baru dari innerText, jadi nama akun / waktu / "Reply"
  // yang berada di baris yang sama tetap terpisah dan bisa dibuang oleh clean_comment().
  const lines = el => { const r = [], w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT); let n; while ((n = w.nextNode())) { const t = (n.nodeValue || "").trim(); if (t) r.push(t); } return r; };
  for (const anchor of panel.querySelectorAll('a[href*="/c/"]')) {
    const href = anchor.getAttribute('href') || '';
    const m = href.match(/\/c\/([^/?#]+)/);
    if (!m) continue;
    let node = anchor, box = null;
    for (let i = 0; i < 10 && node; i++) {
      if (/Reply|Balas/i.test(node.innerText || '')) { box = node; break; }
      node = node.parentElement;
    }
    if (!box) box = anchor.parentElement;
    const userOf = el => {
      for (const a of (el ? el.querySelectorAll('a[href^="/"]') : [])) {
        const h = a.getAttribute('href') || '';
        if (h && !h.includes('/c/') && !h.includes('/p/') && !h.includes('/reel/') && !h.includes('/explore/')) {
          const u = h.split('/').filter(Boolean)[0] || '';
          if (u) return u;
        }
      }
      return '';
    };
    const ids = el => new Set([...el.querySelectorAll('a[href*="/c/"]')].map(a => ((a.getAttribute('href') || '').match(/\/c\/([^/?#]+)/) || [])[1])).size;
    let username = userOf(box);
    // Blok tanpa tautan profil = baru baris waktu/Balas saja: naik lagi sampai nama akun ikut (selama masih hanya memuat komentar ini)
    for (let i = 0; i < 6 && !username && box && box.parentElement && box.parentElement !== panel && ids(box.parentElement) === 1; i++) {
      box = box.parentElement; username = userOf(box);
    }
    out.push({comment_id: m[1], href: href, username: username, raw: box ? lines(box).join('\n') : ''});
  }
  return out;
}
"""


async def extract_comments(panel, base: str) -> list[dict]:
    """Semua komentar yang sedang termuat di panel (satu panggilan JavaScript, bukan satu per tautan seperti di notebook)."""
    try:
        rows = await panel.evaluate(_EXTRACT_JS)
    except Exception:
        return []
    out = []
    for r in rows:
        text = clean_comment(r.get("raw", ""), r.get("username", ""))
        if not text:
            continue
        href = r.get("href", "")
        out.append({
            "comment_id": str(r.get("comment_id", ""))[:64],
            "username": str(r.get("username", ""))[:64],
            "text": text,
            "permalink": href if href.startswith("http") else base + href,
        })
    return out


async def process_post(page, url: str, cfg) -> tuple[list[dict], str]:
    log("Membuka:", url)
    await page.goto(url, wait_until="domcontentloaded", timeout=60000)
    await page.wait_for_timeout(int(cfg.wait * 1000))
    await dismiss_popups(page)

    panel = await find_comments_panel(page)
    if panel is None:
        log("  panel komentar tidak ditemukan")
        return [], "panel_not_found"

    u = urlparse(url)
    base = f"{u.scheme}://{u.netloc}"
    found: dict[str, dict] = {}
    for c in await extract_comments(panel, base):
        found[c["comment_id"]] = c
    log("  komentar awal:", len(found))

    idle = 0
    for n in range(1, cfg.max_scrolls + 1):
        try:
            await panel.evaluate("(el, amount) => { el.scrollTop += amount; }", SCROLL_AMOUNT)
        except Exception as e:  # panel hilang (navigasi / popup login)
            log("  gagal menggulir:", e)
            break
        await page.wait_for_timeout(cfg.scroll_wait)
        before = len(found)
        for c in await extract_comments(panel, base):
            found[c["comment_id"]] = c
        try:
            st = await panel.evaluate("el => ({top: el.scrollTop, h: el.scrollHeight, c: el.clientHeight})")
        except Exception:
            break
        at_bottom = st["top"] + st["c"] >= st["h"] - 5
        if len(found) > before:
            idle = 0
        elif at_bottom:
            idle += 1
        else:
            idle = 0
        if len(found) >= cfg.max_comments:
            log(f"  batas {cfg.max_comments} komentar tercapai")
            break
        if idle >= IDLE_LIMIT:
            break
    log(f"  total komentar: {len(found)}")
    return list(found.values())[: cfg.max_comments], "success"


async def launch(p):
    exe = os.environ.get("COMMENTS_CHROME_PATH", "").strip() or None
    return await p.chromium.launch(headless=True, args=["--no-sandbox", "--disable-dev-shm-usage"], executable_path=exe)


async def run(posts: list[dict], cfg, turn=None) -> int:
    from playwright.async_api import async_playwright

    try:
        import tiktok_pydoll
        await tiktok_pydoll.wait_chrome_parked()   # Chrome TikTok (layanan desktop) berhenti dulu
    except ImportError:
        pass

    async with async_playwright() as p:
        browser = await launch(p)
        context = await browser.new_context(viewport={"width": 1440, "height": 1000}, locale="id-ID")
        page = await context.new_page()
        for n, post in enumerate(posts):
            pid, url = post.get("id"), str(post.get("url", ""))
            if n >= 2 and turn is not None and turn.others_waiting():   # crawler lain menunggu: beri giliran, sisanya menyusul
                emit({"id": pid, "status": "deferred", "reason": "yield", "comments": [], "error": ""})
                continue
            if not cfg.allow_any_host and not valid_instagram_url(url):
                emit({"id": pid, "status": "error", "comments": [], "error": "bukan tautan postingan Instagram"})
                continue
            try:
                comments, status = await process_post(page, url, cfg)
                emit({"id": pid, "status": status, "comments": comments, "error": ""})
            except Exception as e:
                log("  ERROR:", e)
                emit({"id": pid, "status": "error", "comments": [], "error": str(e)[:300]})
        await browser.close()
    return 0


async def check() -> int:
    from playwright.async_api import async_playwright

    async with async_playwright() as p:
        browser = await launch(p)
        page = await browser.new_page()
        await page.set_content("<p id=x>ok</p>")
        ok = await page.inner_text("#x") == "ok"
        ver = browser.version
        await browser.close()
    print(f"OK: Playwright + Chromium {ver} siap" if ok else "GAGAL: halaman uji tidak terbaca")
    return 0 if ok else 1


def queued_run(posts: list[dict], cfg) -> int:
    """Ambil giliran di antrian browser (hanya satu crawler memakai browser pada satu waktu), lalu jalankan."""
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
    import browser_queue

    turn = browser_queue.Turn("komentar Instagram")

    def on_wait(behind: str) -> None:
        log("antrian browser: menunggu giliran (sedang berjalan:", behind + ")")
        emit({"queue": "wait", "behind": behind})

    if not turn.acquire(browser_queue.wait_limit(900), on_wait):
        for p in posts:
            emit({"id": p.get("id"), "status": "deferred", "reason": "queue", "comments": [], "error": "Antrian browser masih dipakai crawler lain; coba lagi nanti"})
        return 0
    try:
        return asyncio.run(run(posts, cfg, turn))
    finally:
        turn.release()


def main() -> int:
    ap = argparse.ArgumentParser(description="Crawler komentar Instagram untuk Analisaas")
    ap.add_argument("--check", action="store_true", help="cek Playwright + Chromium, lalu keluar")
    ap.add_argument("--max-scrolls", type=int, default=MAX_SCROLLS)
    ap.add_argument("--max-comments", type=int, default=MAX_COMMENTS)
    ap.add_argument("--wait", type=float, default=WAIT_SECONDS, help="detik tunggu setelah halaman terbuka")
    ap.add_argument("--scroll-wait", type=int, default=WAIT_AFTER_SCROLL, help="ms tunggu setelah menggulir")
    ap.add_argument("--allow-any-host", action="store_true", help="hanya untuk tes dengan halaman tiruan lokal")
    cfg = ap.parse_args()
    try:
        import playwright  # noqa: F401
    except ImportError:
        log("Playwright belum terpasang. Jalankan: pip install -r tools/requirements.txt && python3 -m playwright install chromium")
        return 3
    try:
        if cfg.check:
            return asyncio.run(check())
        posts = json.loads(sys.stdin.read() or "[]")
        if not isinstance(posts, list):
            raise ValueError("masukan harus berupa daftar JSON")
        return queued_run(posts, cfg)
    except Exception as e:
        log("GAGAL:", str(e)[:500])
        return 2


if __name__ == "__main__":
    sys.exit(main())
