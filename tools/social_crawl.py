#!/usr/bin/env python3
"""
Crawler Threads, Facebook, TikTok & X (Twitter) TANPA API resmi (Playwright + Chromium; TikTok: Pydoll + Chrome Linux + VNC, lihat tiktok_pydoll.py). TIDAK RESMI: melanggar ketentuan layanan platform dan rapuh.

Pencarian kata kunci di Threads dan Facebook umumnya hanya bisa dilihat setelah login, jadi crawler memakai SESI LOGIN akun khusus
(berkas storage_state Playwright, berisi cookie). Pakai akun cadangan khusus crawling, BUKAN akun pribadi/utama: akun itu bisa dibatasi atau diblokir.
Kata sandi tidak pernah dikirim ke aplikasi; hanya cookie sesi yang disalin ke server.

1) Buat sesi login (jalankan di KOMPUTER ANDA yang punya layar, bukan di server):
     pip install playwright && python3 -m playwright install chromium
     python3 tools/social_crawl.py --login threads  --out threads.json
     python3 tools/social_crawl.py --login facebook --out facebook.json
     python3 tools/social_crawl.py --login tiktok   --out tiktok.json
     python3 tools/social_crawl.py --login x        --out x.json
   Browser terbuka -> login manual (termasuk 2FA) -> kembali ke terminal, tekan Enter -> sesi tersimpan.
   --login memakai GOOGLE CHROME ASLI di komputer Anda (dibuka biasa, profil terpisah ./social_login_profile/<platform>) bila terpasang: jauh lebih jarang
   dibatasi X/TikTok. Lokasi manual: --chrome-path "C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe"; --no-chrome = Chromium Playwright; --port bila 9222 terpakai.
2) Unggah ke server, ke folder data/social_session/ (di luar folder publik), lalu: chmod 600 data/social_session/*.json
3) Cek di server:   php cron.php social check
4) Tombol ▶ Run di dashboard Project otomatis ikut mencari di Threads/Facebook bila sesinya ada.

Dipanggil oleh Analisaas (src/social_crawl.php):
  masukan  (stdin) : {"session_dir": "...", "max_seconds": 600, "jobs": [{"id": 1, "platform": "threads|facebook|tiktok|x", "term": "kata kunci", "limit": 15}]}
  keluaran (stdout): SATU baris JSON per job: {"id", "platform", "term", "status", "items": [{"url","account","text","published_at"}], "error"}
     status: ok | no_results | login_required | blocked | session_missing | skipped_time | error
  log (stderr)     : catatan proses.

Bila hasil selalu kosong padahal sesi valid, tampilan platform kemungkinan berubah: jalankan dengan SOCIAL_CRAWL_DEBUG=1 untuk menyimpan
tangkapan layar + HTML ke data/social_debug/, lalu sesuaikan fungsi ekstraksi (JS_THREADS / JS_FACEBOOK).
"""
from __future__ import annotations

import argparse
import hashlib
import asyncio
import shutil
import subprocess
import urllib.request
import json
import os
import random
import re
import sys
import time
from datetime import datetime, timedelta, timezone
from urllib.parse import parse_qsl, quote, urlencode, urlparse

PLATFORMS = {
    "threads": {
        "search": "https://www.threads.com/search?q={q}&serp_type=default",
        "login": "https://www.threads.com/login",
        "hosts": {"threads.net", "www.threads.net", "threads.com", "www.threads.com"},
    },
    "facebook": {
        "search": "https://www.facebook.com/search/posts/?q={q}",
        "login": "https://www.facebook.com/login",
        "hosts": {"facebook.com", "www.facebook.com", "web.facebook.com", "m.facebook.com"},
    },
    "tiktok": {
        "search": "https://www.tiktok.com/search/video?q={q}",
        "login": "https://www.tiktok.com/login",
        "hosts": {"tiktok.com", "www.tiktok.com", "m.tiktok.com"},
    },
    "x": {
        "search": "https://x.com/search?q={q}&src=typed_query&f=live",
        "login": "https://x.com/i/flow/login",
        "hosts": {"x.com", "www.x.com", "twitter.com", "www.twitter.com", "mobile.twitter.com"},
    },
}
def _env_int(name: str, default: int, lo: int, hi: int) -> int:
    try:
        v = int(float((os.environ.get(name) or "").strip() or default))
    except ValueError:
        v = default
    return max(lo, min(hi, v))


# Dapat diubah dari Pengaturan → Crawling (diteruskan lewat env oleh PHP)
SCROLLS = _env_int("SOCIAL_SCROLLS", 4, 1, 60)                    # gulir ke bawah pada pencarian untuk memuat lebih banyak hasil
SCROLL_WAIT_MS = _env_int("SOCIAL_SCROLL_WAIT_MS", 1800, 300, 15000)  # jeda tiap gulir: makin lama makin lengkap, makin lambat
SCROLL_PX = _env_int("SOCIAL_SCROLL_PX", 2200, 400, 6000)          # jarak sekali gulir (piksel)
PAGE_WAIT_MS = 2500      # jeda awal setelah halaman dimuat
RESULT_WAIT_MS = 12000   # lalu tunggu sampai tautan postingan benar-benar muncul (maksimal)
DELAY_BETWEEN = (4.0, 9.0)  # jeda acak antar pencarian (detik): jangan membanjiri platform
MIN_TEXT = 12            # teks lebih pendek dari ini dianggap bukan isi postingan

HERE = os.path.dirname(os.path.abspath(__file__))
_WARNED_PYDOLL = False
PROBE = False            # --probe: simpan tangkapan layar + kerangka halaman pada pencarian apa pun

UA = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36"

# ---------- pembersih teks (murni, bisa diuji tanpa browser) ----------
_TIME = re.compile(r"^(\d+\s?(s|m|h|d|w|y|dtk|mnt|j|hr|mgg|bln|thn|detik|menit|jam|hari|minggu|bulan|tahun|sec|min|hours?|days?|weeks?|years?)\.?|baru saja|just now|kemarin|yesterday)$", re.I)
_NUM = re.compile(r"^[\d.,]+\s*(rb|jt|k|m|ribu|juta)?$", re.I)
_UI = re.compile(
    r"^(suka|like|balas|reply|lihat selengkapnya|see more|selengkapnya|komentari|tulis komentar.*|write a comment.*|kirim ulang|repost|bagikan|share|kutip|quote|terjemahkan|translate|lihat terjemahan|see translation|lainnya|more|"
    r"ikuti|follow|following|diikuti|terverifikasi|verified|lihat aktivitas|view activity|komentar|comments?|tulis komentar|write a comment|"
    r"disematkan|pinned|sunting|edited|diedit|disukai oleh penulis|liked by author|penulis|author|top fan|penggemar teratas|sponsor|sponsored|diiklankan|·|•|…|\.\.\.|\d+\s*(balasan|replies|reply|komentar|comments?|suka|likes?|bagikan|dibagikan|kali dibagikan|shares?)|"
    r"(lihat|view|show)\b.*\b(balasan|repl(y|ies)|komentar|comments?)\b.*)$",
    re.I,
)


def clean_lines(lines: list[str], account: str = "") -> str:
    """Susun isi postingan dari baris teks wadahnya: buang nama akun, waktu, hitungan, dan tombol; gabungkan sisanya."""
    acct = (account or "").lower().lstrip("@")
    seen: set[str] = set()
    out: list[str] = []
    for raw in lines:
        ln = re.sub(r"\s+", " ", raw or "").strip()
        if not ln:
            continue
        low = ln.lower()
        if low in seen:
            continue
        if acct and low.lstrip("@") == acct:
            continue
        if _TIME.match(ln) or _NUM.match(ln) or _UI.match(ln):
            continue
        seen.add(low)
        out.append(ln)
    return " ".join(out).strip()


_FB_KEEP = {"story_fbid", "id", "fbid", "v", "set", "multi_permalinks"}
_FB_QUERY_PATHS = ("/permalink.php", "/story.php", "/photo.php", "/photo", "/watch", "/watch/")


_REL = re.compile(r"^(\d+)\s?(detik|dtk|s|menit|mnt|m|jam|j|hari|h|d|minggu|mgg|w|bulan|bln|tahun|thn|y)\.?$", re.I)
_UNIT = {"detik": 1, "dtk": 1, "s": 1, "menit": 60, "mnt": 60, "m": 60, "jam": 3600, "j": 3600, "hari": 86400, "h": 86400, "d": 86400,
         "minggu": 604800, "mgg": 604800, "w": 604800, "bulan": 2592000, "bln": 2592000, "tahun": 31536000, "thn": 31536000, "y": 31536000}


_MON = {"januari": 1, "january": 1, "jan": 1, "februari": 2, "february": 2, "feb": 2, "maret": 3, "march": 3, "mar": 3, "april": 4, "apr": 4, "mei": 5, "may": 5,
        "juni": 6, "june": 6, "jun": 6, "juli": 7, "july": 7, "jul": 7, "agustus": 8, "august": 8, "agu": 8, "agt": 8, "aug": 8, "september": 9, "sep": 9, "sept": 9,
        "oktober": 10, "october": 10, "okt": 10, "oct": 10, "november": 11, "nov": 11, "desember": 12, "december": 12, "des": 12, "dec": 12}
_ABS_ID = re.compile(r"^(\d{1,2})\s+([A-Za-z]{3,9})\.?(?:\s+(\d{4}))?(?:\s+(?:pada|at|jam|pukul)\s+(\d{1,2})[.:](\d{2}))?", re.I)
_WEEKDAY = re.compile(r"^(senin|selasa|rabu|kamis|jumat|jum'at|sabtu|minggu|monday|tuesday|wednesday|thursday|friday|saturday|sunday)\s*,?\s+", re.I)
_ABS_EN = re.compile(r"^([A-Za-z]{3,9})\s+(\d{1,2})(?:,?\s+(\d{4}))?(?:\s+at\s+(\d{1,2}):(\d{2})\s*(AM|PM)?)?", re.I)
_WIB = timezone(timedelta(hours=7))


def _abs_date(ln: str, now: float) -> str | None:
    """Tanggal mutlak di teks waktu Facebook: "31 Oktober pada 09.14", "7 Oktober", "5 Nov 2025", "October 31 at 9:14 AM". Zona WIB; tanpa jam -> 12.00."""
    ln = _WEEKDAY.sub("", ln.strip())   # tooltip Facebook: "Kamis, 31 Oktober 2026 pukul 09.14"
    m = _ABS_ID.match(ln)
    if m and m.group(2).lower() in _MON:
        d, mon, y, hh, mm = int(m.group(1)), _MON[m.group(2).lower()], m.group(3), m.group(4), m.group(5)
    else:
        m = _ABS_EN.match(ln)
        if not (m and m.group(1).lower() in _MON):
            return None
        d, mon, y, hh, mm = int(m.group(2)), _MON[m.group(1).lower()], m.group(3), m.group(4), m.group(5)
        if hh and (m.group(6) or "").upper() == "PM" and int(hh) < 12:
            hh = str(int(hh) + 12)
    hour, minute = (int(hh), int(mm)) if hh and mm and int(hh) < 24 and int(mm) < 60 else (12, 0)
    nowd = datetime.fromtimestamp(now, _WIB)
    try:
        dt = datetime(int(y) if y else nowd.year, mon, d, hour, minute, tzinfo=_WIB)
        if not y and dt > nowd + timedelta(days=1):
            dt = dt.replace(year=dt.year - 1)
    except ValueError:
        return None
    return dt.astimezone(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


_TIME_LINE = re.compile(r"^(?:(?:senin|selasa|rabu|kamis|jumat|sabtu|minggu)\s*,?\s+)?(?:(\d{1,2})\s+([A-Za-z]{3,9})\.?(?:\s+\d{4})?|([A-Za-z]{3,9})\s+(\d{1,2})(?:,?\s+\d{4})?)(?:\s+(?:pada|at|jam|pukul)\s+\d{1,2}[.:]\d{0,2}\s*(?:AM|PM)?)?.{0,6}$", re.I)


def guess_published(lines: list[str], now: float | None = None) -> str | None:
    """Perkiraan waktu terbit dari teks waktu (locale id-ID): relatif ("3 j" = 3 jam, "2 h" = 2 hari, "Kemarin") atau tanggal mutlak ("31 Oktober pada 09.14").
    Dipakai bila halaman tidak punya atribut datetime (Facebook). Baris PERTAMA (teks tautan waktu, bila ada) boleh diawali tanggal; baris lain hanya dibaca
    sebagai tanggal bila SELURUH baris berupa tanggal (<= 45 karakter), supaya kalimat isi postingan yang kebetulan diawali tanggal tidak salah dibaca. PERKIRAAN."""
    now = time.time() if now is None else now
    for i, raw in enumerate(lines[:40]):
        ln = re.sub(r"\s+", " ", raw or "").strip()
        rl = ln.rstrip(" ·•.\u200e\u200f")   # sisa tanda pemisah di ujung teks waktu ("2 hari ·")
        m = _REL.match(rl)
        if m:
            return time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(now - int(m.group(1)) * _UNIT[m.group(2).lower()]))
        if ln.lower() in ("baru saja", "just now"):
            return time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(now))
        if ln.lower() in ("kemarin", "yesterday") or (len(ln) <= 26 and re.match(r"^(kemarin|yesterday)\s+(pada|at|jam|pukul)\s+\d", ln, re.I)):
            return time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(now - 86400))
        if i == 0 or (len(ln) <= 45 and _TIME_LINE.match(ln)):
            a = _abs_date(ln, now)
            if a:
                return a
    return None


_HASHTAG = re.compile(r"(?<![\w&])#(\w{2,100})")
_HASHTAG_CUT = re.compile(r"#\w+(?=(?:…|\.{2,})\s*(?:$|(?:more|see more|lainnya|selengkapnya|lihat selengkapnya)\b))", re.I)


def hashtags_in(*texts: str) -> list[str]:
    """Hashtag (huruf kecil, tanpa #) dari teks LENGKAP postingan, sebelum teksnya dipotong. Potongan di ujung ("#vir…"), angka saja, dan bagian URL dibuang."""
    out: dict[str, None] = {}
    for t in texts:
        t = re.sub(r"https?://\S+", " ", (t or "").replace("＃", "#"), flags=re.I)
        t = re.sub(r"(#\w+)(?=#)", r"\1 ", t)
        for m in _HASHTAG.findall(_HASHTAG_CUT.sub(" ", t)):
            if any(c.isalpha() for c in m):
                out[m.lower()] = None
    return list(out)


def canon_url(url: str, platform: str) -> str:
    """URL postingan yang bersih: tanpa pelacak. Threads: hanya jalur. Facebook: query hanya untuk bentuk lama yang memerlukannya."""
    u = urlparse(url)
    if platform == "threads":
        return f"https://www.threads.net{u.path.rstrip('/')}"
    if platform == "tiktok":
        return f"https://www.tiktok.com{u.path.rstrip('/')}"
    if platform == "x":
        return f"https://x.com{u.path.rstrip('/')}"
    host = "www.facebook.com"
    q = ""
    if u.path.startswith(_FB_QUERY_PATHS):
        keep = [(k, v) for k, v in parse_qsl(u.query) if k in _FB_KEEP]
        q = urlencode(keep)
    return f"https://{host}{u.path.rstrip('/') if not q else u.path}" + (f"?{q}" if q else "")


def valid_post_url(url: str, platform: str) -> bool:
    u = urlparse(url)
    if u.scheme != "https" or (u.hostname or "").lower() not in PLATFORMS[platform]["hosts"]:
        return False
    if platform == "threads":
        return re.match(r"^/@[A-Za-z0-9._]+/post/[A-Za-z0-9_-]+$", u.path) is not None
    if platform == "tiktok":
        return re.match(r"^/@[A-Za-z0-9._]+/(video|photo)/\d{8,25}$", u.path) is not None
    if platform == "x":
        return re.match(r"^/[A-Za-z0-9_]{1,15}/status/\d{5,25}$", u.path) is not None
    return re.search(r"/(posts|videos|reel|permalink\.php|story\.php|photo\.php|photo|share/(p|v|r)|groups/[^/]+/(posts|permalink))\b|story_fbid", u.path + "?" + u.query) is not None


def log(*a) -> None:
    print(*a, file=sys.stderr, flush=True)


def emit(obj: dict) -> None:
    sys.stdout.write(json.dumps(obj, ensure_ascii=False) + "\n")
    sys.stdout.flush()


# ---------- ekstraksi di halaman (JS). Hasil mentah; pembersihan dilakukan di Python ----------
JS_THREADS = r"""
() => {
  const LINES = el => { const w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, {acceptNode: n => (n.parentElement && /^(SCRIPT|STYLE|NOSCRIPT)$/.test(n.parentElement.tagName)) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT}); const o = []; let n; while ((n = w.nextNode())) { const t = (n.nodeValue || '').replace(/\s+/g, ' ').trim(); if (t) o.push(t); } return o; };
  const out = [], seen = new Set();
  document.querySelectorAll('a[href*="/post/"]').forEach(a => {
    const href = a.getAttribute('href') || '';
    const m = href.match(/^(?:https?:\/\/[^/]+)?(\/@([^/?#]+)\/post\/([A-Za-z0-9_-]+))/);
    const t = a.querySelector('time');
    if (!m || !t || seen.has(m[3])) return;
    seen.add(m[3]);
    let box = a, best = null;
    for (let i = 0; i < 12 && box.parentElement; i++) {
      box = box.parentElement;
      if (box.querySelectorAll('a[href*="/post/"] time').length > 1) break;   // sudah mencakup postingan lain
      if (LINES(box).length > 0) best = box;
    }
    const num = txt => { const m = String(txt || '').replace(/\s+/g, ' ').trim().match(/^(\d+(?:[.,]\d+)?)\s*(rb|ribu|k|jt|juta|m)?$/i); if (!m) return null; let v = parseFloat(m[1].replace(',', '.')); const u = (m[2] || '').toLowerCase(); if (u === 'rb' || u === 'ribu' || u === 'k') v *= 1000; else if (u === 'jt' || u === 'juta' || u === 'm') v *= 1000000; return Math.round(v); };
    // jumlah di samping ikon aksi (ikon berlabel aria-label "Suka"/"Balas"): angka di tombolnya; tanpa angka = 0; ikon tidak ada = tidak diketahui (null)
    const count = re => { if (!best) return null; const ic = [...best.querySelectorAll('[aria-label]')].find(e => re.test(e.getAttribute('aria-label') || '') && !e.closest('a[href*="/post/"]')); if (!ic) return null;
      const btn = ic.closest('[role="button"]') || ic.parentElement; const parts = LINES(btn || ic).map(num).filter(v => v !== null); return parts.length ? parts[0] : 0; };
    // tag Threads tampil sebagai tautan topik tanpa "#": ambil dari alamat tautannya (hanya yang satu kata)
    const tags = best ? [...best.querySelectorAll('a[href*="serp_type=tags"]')].map(x => { try { return new URL(x.getAttribute('href'), 'https://www.threads.com').searchParams.get('q') || ''; } catch (_) { return ''; } }).map(q => q.replace(/^#/, '')).filter(q => /^[\p{L}\p{M}\p{N}_]{2,100}$/u.test(q)) : [];
    out.push({path: m[1], account: m[2], tags: tags, published: t.getAttribute('datetime') || '', lines: best ? LINES(best) : [], likes: count(/^(suka|like)\b/i), replies: count(/^(balas|reply|komentar|comment)/i)});
  });
  return out;
}
"""

JS_FACEBOOK = r"""
() => {
  const vis = n => { const e = n.parentElement; if (!e || /^(SCRIPT|STYLE|NOSCRIPT)$/.test(e.tagName)) return false; try { return e.checkVisibility ? e.checkVisibility({checkOpacity: true, checkVisibilityCSS: true}) : true; } catch (_) { return true; } };
  const LINES = el => { const w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, {acceptNode: n => vis(n) ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT}); const o = []; let n; while ((n = w.nextNode())) { const t = (n.nodeValue || '').replace(/\s+/g, ' ').trim(); if (t) o.push(t); } return o; };
  const PERMA = /\/(posts|videos|reel|permalink\.php|story\.php|photo\.php|photo|share\/(p|v|r)|groups\/[^/]+\/(posts|permalink))\b|story_fbid/;
  const KEY = h => { const m = h.match(/\/(?:posts|videos|reel|share\/[pvr])\/([^/?#]+)/) || h.match(/[?&](?:story_fbid|fbid|v)=([^&#]+)/); return m ? m[1] : h.split('?')[0]; };
  const NOT_TS = /komentar|comment|bagikan|share|suka|like|tayang|views?|ditonton/i;
  const TS = a => { const t = (a.innerText || '').trim(); return t.length > 0 && t.length <= 45 && !NOT_TS.test(t) && (/\d/.test(t) || /kemarin|baru saja|yesterday|just now/i.test(t)); };
  const MSG = '[data-ad-preview="message"], [data-ad-comet-preview="message"]';
  const BARS = '[role="navigation"], [role="banner"], [role="complementary"], [role="search"]';
  const href = a => new URL(a.getAttribute('href'), location.origin).href;
  const acct = box => { const x = [...box.querySelectorAll('a[href]')].find(a => !PERMA.test(a.getAttribute('href') || '') && (a.innerText || '').trim().length > 1 && /^(https?:\/\/[^/]+)?\/(profile\.php\?id=|[^/?#]+\/?(\?|$))/.test(a.getAttribute('href') || '')); return x ? (x.innerText || '').trim() : ''; };
  const OKH = h => PERMA.test(h) && !/^(https?:\/\/[^/]+)?\/(search|hashtag)\//.test(h);
  const RANK = h => /\/(posts|videos|reel|share\/[pvr])\/|permalink\.php|story\.php|story_fbid/.test(h) ? 0 : 1;
  const out = [], seen = new Set();
  const push = (a, box, whenOverride) => {
    const h = href(a), k = KEY(h);
    if (seen.has(k)) return; seen.add(k);
    const msg = [...box.querySelectorAll(MSG)].flatMap(x => LINES(x));
    const full = String(box.innerText || '').split('\n').map(x => x.trim()).filter(Boolean);
    const aria = [...box.querySelectorAll('[aria-label]')].map(e => (e.getAttribute('aria-label') || '').trim()).filter(t => t.length < 90 && /reaksi|reaction|suka|like|komentar|comment/i.test(t)).slice(0, 14);
    out.push({href: h, account: acct(box), published: '', when: whenOverride !== undefined ? whenOverride : (a.innerText || '').trim(), lines: msg.length ? msg : LINES(box), inner: full.slice(0, 40), tail: LINES(box).slice(-16), aria: aria});
  };
  // Strategi 0: tiap anak langsung [role="feed"] = satu postingan (hasil pencarian Facebook memakai feed, bukan role="article").
  // Tautan: utamakan /posts/ /reel/ /videos/ ..., cadangan tautan foto. Waktu: teks tautan berwujud waktu (alamatnya boleh masih "#").
  (() => {
    const f = document.querySelector('[role="feed"]'); if (!f) return;
    let r = f; while (r.children.length === 1) r = r.children[0];
    if (r.children.length < 2) return;
    [...r.children].forEach(u => {
      const as = [...u.querySelectorAll('a[href]')].filter(a => OKH(a.getAttribute('href') || ''));
      if (!as.length) return;
      as.sort((x, y) => RANK(x.getAttribute('href')) - RANK(y.getAttribute('href')));
      const tip = u.querySelector('[data-tip]'), ts = [...u.querySelectorAll('a[href]')].find(x => TS(x));
      push(as[0], u, tip ? tip.getAttribute('data-tip') : (ts ? (ts.innerText || '').trim() : ''));
    });
  })();
  if (out.length) return out;
  // Strategi 1: tautan waktu postingan (satu per postingan) -> naik ke wadah terbesar yang hanya memuat SATU postingan. Tidak bergantung role="article".
  const all = [...document.querySelectorAll('a[href]')].filter(a => OKH(a.getAttribute('href') || ''));
  const prim = all.filter(TS);
  prim.forEach(a => {
    let box = a, best = null;
    for (let i = 0; i < 16 && box.parentElement; i++) {
      const par = box.parentElement;
      if (par === document.body || par.matches('[role="main"], [role="feed"]') || par.querySelector(BARS)) break;
      const ks = new Set(prim.filter(x => par.contains(x)).map(x => KEY(x.getAttribute('href') || '')));
      if (ks.size > 1) break;
      box = par; best = par;
    }
    if (best) push(a, best);
  });
  // Strategi 2 (cadangan): elemen role="article" yang memuat tautan postingan
  document.querySelectorAll('[role="article"]').forEach(art => {
    const a = [...art.querySelectorAll('a[href]')].find(x => PERMA.test(x.getAttribute('href') || ''));
    if (a) push(a, art);
  });
  return out;
}
"""

JS_FB_SEE_MORE = r"""
() => { let n = 0; const re = /^(lihat selengkapnya|selengkapnya|see more)$/i;
  document.querySelectorAll('[role="feed"] [role="button"], [role="article"] [role="button"]').forEach(b => {
    if (n >= 30 || !re.test((b.innerText || '').trim())) return;
    const a = b.closest('a[href]'); if (a && !/^#?$/.test(a.getAttribute('href') || '')) return;   // tautan sungguhan akan pindah halaman
    b.click(); n++; });
  return n; }
"""

JS_TIKTOK = r"""
() => {
  const LINES = el => { const w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, {acceptNode: n => (n.parentElement && /^(SCRIPT|STYLE|NOSCRIPT)$/.test(n.parentElement.tagName)) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT}); const o = []; let n; while ((n = w.nextNode())) { const t = (n.nodeValue || '').replace(/\s+/g, ' ').trim(); if (t) o.push(t); } return o; };
  const ID = h => { const m = String(h || '').match(/^(?:https?:\/\/[^/?#]+)?(\/@([^/?#]+)\/(video|photo)\/(\d{8,25}))/); return m ? {path: m[1], account: m[2], id: m[4]} : null; };
  const out = [], seen = new Set();
  document.querySelectorAll('a[href*="/video/"], a[href*="/photo/"]').forEach(a => {
    const m = ID(a.getAttribute('href')); if (!m || seen.has(m.id)) return;
    if (/^\d+$/.test(m.account)) return;   // tautan notifikasi memakai ID numerik, bukan nama akun
    if (a.closest('[data-e2e*="inbox"], [data-e2e*="notification"], [role="dialog"], [class*="Inbox"], [class*="Notification"], header, nav, [data-e2e*="sidenav"], [data-e2e*="profile-icon"]')) return;   // panel Notifikasi/menu bukan hasil pencarian
    seen.add(m.id);
    let box = a, best = null;
    for (let i = 0; i < 10 && box.parentElement; i++) {
      box = box.parentElement;
      const ids = new Set([...box.querySelectorAll('a[href*="/video/"], a[href*="/photo/"]')].map(x => (ID(x.getAttribute('href')) || {}).id).filter(Boolean));
      if (ids.size > 1) break;
      best = box;
    }
    const unit = best || a;
    const d = unit.querySelector('[data-e2e="search-card-desc"], [data-e2e="video-desc"], [data-e2e="search-video-desc"]');
    if (!d && !unit.closest('[data-e2e*="search"]')) return;   // tanpa teks keterangan hanya diterima bila berada di area hasil pencarian
    const lines = d ? LINES(d) : LINES(unit);
    out.push({path: m.path, account: m.account, id: m.id, lines: lines, inner: LINES(unit).slice(0, 30)});
  });
  return out;
}
"""

JS_TIKTOK_STATS = r"""
() => { const g = k => { const e = document.querySelector('[data-e2e="' + k + '"]'); return e ? (e.innerText || '').trim() : ''; };
  return {likes: g('like-count'), comments: g('comment-count'), shares: g('share-count')}; }
"""

JS_TIKTOK_EXPAND = r"""
() => { let n = 0; const re = /^(lihat|view|show|tampilkan)\b.*\b(balasan|repl(y|ies))\b|^(lihat|view)\s+\d+/i;
  const hit = b => { const t = (b.innerText || '').trim(); return t.length > 3 && t.length < 50 && re.test(t) && b.children.length < 3; };
  const all = [...document.querySelectorAll('[role="button"], [data-e2e*="view-more"], [class*="ViewMore"], [class*="ReplyAction"], span, p')].filter(hit);
  // hanya elemen terdalam (tidak mengklik tombol yang sama dua kali) dan yang tidak sedang dimuat
  all.filter(b => !all.some(o => o !== b && b.contains(o))).forEach(b => { if (n < 8 && !(Date.now() - Number(b.dataset.anKlik || 0) < 3500)) { try { b.dataset.anKlik = Date.now(); b.click(); n++; } catch (_) {} } });
  return n; }
"""

JS_TIKTOK_COMMENTS = r"""
() => {
  const out = [], seenEl = new Set();
  document.querySelectorAll('[data-e2e="comment-level-1"], [data-e2e="comment-level-2"]').forEach(el => {
    if (seenEl.has(el)) return; seenEl.add(el);
    let item = el; for (let i = 0; i < 4 && item.parentElement; i++) { item = item.parentElement; if (item.querySelector('[data-e2e^="comment-username"]')) break; }
    const u = item.querySelector('[data-e2e^="comment-username"]'); const a = u ? (u.innerText || '').trim() : '';
    const link = item.querySelector('a[href^="/@"], a[href*="tiktok.com/@"]');
    const h = link ? (link.getAttribute('href') || '').replace(/^.*\/@/, '').split(/[/?#]/)[0] : '';
    out.push({author: h || a, nickname: a, text: (el.innerText || '').replace(/\s+/g, ' ').trim(), reply: el.getAttribute('data-e2e') === 'comment-level-2'});
  });
  if (!seenEl.size) {   // tampilan TikTok tanpa atribut data-e2e: baca lewat nama kelas komentar
    document.querySelectorAll('[class*="CommentItemContainer"], [class*="CommentContentContainer"], [class*="CommentObjectWrapper"]').forEach(item => {
      const link = item.querySelector('a[href^="/@"], a[href*="tiktok.com/@"]');
      const el = item.querySelector('[data-e2e*="comment-text"], [class*="CommentText"], p[class*="Comment"]');
      if (!link || !el || seenEl.has(el)) return; seenEl.add(el);
      const h = (link.getAttribute('href') || '').replace(/^.*\/@/, '').split(/[/?#]/)[0];
      const u = item.querySelector('[data-e2e*="username"], [class*="UserName"], [class*="Username"]');
      out.push({author: h, nickname: u ? (u.innerText || '').trim() : h, text: (el.innerText || '').replace(/\s+/g, ' ').trim(), reply: !!item.closest('[class*="Reply"]')});
    });
  }
  return out;
}
"""

TIKTOK_COMMENT_LIMIT = 300


def tiktok_published(video_id: str) -> str | None:
    """ID video TikTok memuat waktu unggah pada 32 bit teratas (detik Unix): dipakai sebagai tanggal terbit yang pasti."""
    try:
        ts = int(video_id) >> 32
    except (TypeError, ValueError):
        return None
    if not (1_400_000_000 <= ts <= time.time() + 86400):
        return None
    return datetime.fromtimestamp(ts, timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


JS_TAG_TS = r"""
(cap) => {
  const PERMA = /\/(posts|videos|reel|permalink\.php|story\.php|photo\.php|photo|share\/(p|v|r)|groups\/[^/]+\/(posts|permalink))\b|story_fbid/;
  const SKIP = /ikuti|follow|suka|like|komentar|comment|bagikan|share|balas|reply|lihat|see more|selengkapnya/i;
  window.__tsn = window.__tsn || 0; const ids = [];
  for (const a of document.querySelectorAll('[role="feed"] a[href]')) {
    if (ids.length >= cap) break;
    if (a.hasAttribute('data-tsd')) continue;
    const h = a.getAttribute('href') || '', t = (a.innerText || '').trim();
    const open = h === '' || h.startsWith('#') || h === '?';                                   // alamat asli belum diisi (diisi Facebook saat kursor datang)
    const timeish = t.length > 0 && t.length <= 45 && /\d|kemarin|baru saja|yesterday|just now/i.test(t) && !PERMA.test(h);
    if (!(open || timeish) || SKIP.test(t)) continue;
    a.setAttribute('data-tsd', '1'); a.setAttribute('data-tsx', String(++window.__tsn)); ids.push(window.__tsn);
  }
  return ids;
}
"""

JS_TIP = r"""
(id) => {
  const a = document.querySelector('[data-tsx="' + id + '"]'); if (!a) return '';
  const tips = [...document.querySelectorAll('[role="tooltip"]')].map(x => (x.innerText || '').trim()).filter(Boolean);
  const t = tips.length ? tips[tips.length - 1] : '';
  if (t) a.setAttribute('data-tip', t.slice(0, 90));
  return t;
}
"""


async def reveal_fb_links(page, cap: int = 14) -> int:
    """Facebook mengisi alamat asli tautan waktu (ke postingan) dan menampilkan tanggal lengkapnya (tooltip) baru saat kursor diarahkan ke sana:
    arahkan kursor ke tautan waktu yang belum terbaca, lalu simpan teks tooltip-nya sebagai data-tip pada tautan itu."""
    try:
        ids = await page.evaluate(JS_TAG_TS, cap)
    except Exception:  # noqa: BLE001
        return 0
    n = 0
    for i in ids:
        try:
            await page.hover(f'[data-tsx="{i}"]', timeout=1500)
            await page.wait_for_timeout(260)
            await page.evaluate(JS_TIP, i)
            n += 1
        except Exception:  # noqa: BLE001
            pass
    return n


JS_STRUCT = r"""
() => {
  const PERMA = /\/(posts|videos|reel|permalink\.php|story\.php|photo\.php|photo|share\/(p|v|r)|groups\/[^/]+\/(posts|permalink))\b|story_fbid/;
  const mask = h => { let q = ''; const i = h.indexOf('?'); if (i >= 0) q = '?' + [...new URLSearchParams(h.slice(i + 1).split('#')[0]).keys()].join('&'); return h.replace(/^https?:\/\/[^/]+/, '').split(/[?#]/)[0].replace(/pfbid\w+|\d{5,}/g, 'X') + q; };
  const all = [...document.querySelectorAll('a[href]')].filter(a => PERMA.test(a.getAttribute('href') || ''));
  const chainOf = el => { const c = []; for (let e = el, i = 0; e && i < 14; e = e.parentElement, i++) c.push(e.tagName.toLowerCase() + (e.getAttribute('role') ? '[role=' + e.getAttribute('role') + ']' : '') + '(' + e.children.length + ')'); return c.join(' < '); };
  return {url_path: location.pathname, articles: document.querySelectorAll('[role="article"]').length, feeds: document.querySelectorAll('[role="feed"]').length, main: document.querySelectorAll('[role="main"]').length,
          anchors_total: document.querySelectorAll('a[href]').length, perma_anchors: all.length, post_anchors_threads: document.querySelectorAll('a[href*="/post/"]').length, time_elems: document.querySelectorAll('time').length, tiktok: (() => { const mk = t => String(t).replace(/[A-Za-z]/g, c => c === c.toUpperCase() ? 'A' : 'a').replace(/\d/g, '9').slice(0, 40);
            const L = [...document.querySelectorAll('a[href*="/video/"], a[href*="/photo/"]')]; const acc = new Set(L.map(a => ((a.getAttribute('href') || '').match(/\/@([^/?#]+)\//) || [])[1]).filter(Boolean));
            const e2e = {}; document.querySelectorAll('[data-e2e]').forEach(e => { const k = e.getAttribute('data-e2e'); e2e[k] = (e2e[k] || 0) + 1; });
            return {search: location.search.replace(/=[^&]*/g, '=*'), video_links: L.length, distinct_accounts: acc.size, desc_cards: document.querySelectorAll('[data-e2e="search-card-desc"]').length,
                    e2e_names: Object.entries(e2e).sort((x, y) => y[1] - x[1]).slice(0, 40), tabs: [...document.querySelectorAll('[role="tab"]')].slice(0, 8).map(t => ({text: mk(t.innerText || ''), selected: t.getAttribute('aria-selected')})),
                    headings: [...document.querySelectorAll('h1, h2, h3')].slice(0, 8).map(h => mk(h.innerText || '')), body_start: mk((document.body.innerText || '').replace(/\s+/g, ' ').slice(0, 120))}; })(), x_tweets: document.querySelectorAll('article[data-testid="tweet"]').length, x_cells: document.querySelectorAll('[data-testid="cellInnerDiv"]').length, x_groups: document.querySelectorAll('article[data-testid="tweet"] [role="group"][aria-label]').length,
          perma_shapes: all.slice(0, 14).map(a => ({shape: mask(a.getAttribute('href') || ''), text_len: (a.innerText || '').trim().length, has_digit: /\d/.test(a.innerText || ''), has_img: !!a.querySelector('img')})),
          chain_first: all[0] ? chainOf(all[0]) : '',
          article_labels: [...document.querySelectorAll('[role="article"][aria-label]')].slice(0, 8).map(e => String(e.getAttribute('aria-label') || '').replace(/[A-Za-z]/g, c => c === c.toUpperCase() ? 'A' : 'a').replace(/\d/g, '9').slice(0, 60)),
          comment_articles: [...document.querySelectorAll('[role="article"][aria-label]')].filter(e => /^(komentar|comment|balasan|reply)\b/i.test(e.getAttribute('aria-label') || '')).length,
          unit_debug: (() => { const f = document.querySelector('[role="feed"]'); if (!f) return null; let r = f; while (r.children.length === 1) r = r.children[0];
            const mk = t => String(t).replace(/[A-Za-z]/g, c => c === c.toUpperCase() ? 'A' : 'a').replace(/\d/g, '9').slice(0, 60);
            return [...r.children].filter(u => (u.innerText || '').length > 0).slice(0, 3).map(u => ({
              anchors: [...u.querySelectorAll('a[href]')].slice(0, 14).map(a => ({shape: mask(a.getAttribute('href') || ''), text: mk((a.innerText || '').trim()), aria: !!a.getAttribute('aria-label'), has_img: !!a.querySelector('img')})),
              lines_masked: String(u.innerText || '').split('\n').map(x => x.trim()).filter(Boolean).slice(0, 16).map(mk), tooltips_in_dom: document.querySelectorAll('[role="tooltip"]').length})); })(),
          feed_units: (() => { const f = document.querySelector('[role="feed"]'); if (!f) return null; let r = f; while (r.children.length === 1) r = r.children[0]; return {children: r.children.length, root: chainOf(r).split(' < ').slice(0, 4).join(' < '), first: [...r.children].slice(0, 10).map(u => ({perma: [...u.querySelectorAll('a[href]')].filter(a => PERMA.test(a.getAttribute('href') || '')).length, text_len: (u.innerText || '').length, anchors: u.querySelectorAll('a[href]').length}))}; })(),
          ts_anchors: [...document.querySelectorAll('a[href]')].filter(a => { const t = (a.innerText || '').trim(); return t.length > 0 && t.length <= 45 && /\d/.test(t) && !/komentar|comment|bagikan|share|suka|like/i.test(t); }).slice(0, 12).map(a => ({shape: mask(a.getAttribute('href') || ''), text_len: (a.innerText || '').trim().length}))};
}
"""


_CNT = r"(\d+(?:[.,]\d+)*)\s*(rb|ribu|k|jt|juta|m)?"
_CNT_ONLY = re.compile(r"^" + _CNT + r"$", re.I)


def parse_count(txt: str) -> int | None:
    """"1,2 rb" -> 1200, "3.4K" -> 3400, "1.234" -> 1234, "56" -> 56; bukan angka -> None."""
    m = _CNT_ONLY.match(re.sub(r"\s+", " ", txt or "").strip())
    if not m:
        return None
    num, unit = m.group(1), (m.group(2) or "").lower()
    if unit:
        v = float(num.replace(",", "."))
        return int(round(v * (1000 if unit in ("rb", "ribu", "k") else 1000000)))
    if re.match(r"^\d{1,3}([.,]\d{3})+$", num):
        return int(re.sub(r"[.,]", "", num))
    return int(num) if num.isdigit() else None


_FB_CM = re.compile(r"^" + _CNT + r"\s+(komentar|comments?)$", re.I)
_FB_SH = re.compile(r"^" + _CNT + r"\s+(kali dibagikan|dibagikan|shares?)$", re.I)
_FB_REACT_ARIA = re.compile(r"(?:reaksi|reactions?|suka|likes?)\D{0,12}?:?\s*" + _CNT + r"(?:\s+(?:orang|people|reaksi|reactions?))?\s*$", re.I)


def fb_counts(r: dict) -> dict:
    """Jumlah suka/reaksi dan komentar kartu Facebook dari baris terakhir kartu + aria-label, bila terbaca.
    Hanya diisi yang yakin: komentar "N komentar" (atau 0 bila bilah aksi ada tanpa baris komentar), suka = angka sendiri tepat di atas baris komentar/bagikan/tombol Suka."""
    tail = [re.sub(r"\s+", " ", x or "").strip() for x in (r.get("tail") or [])]
    tail = [x for x in tail if x]
    out: dict = {}
    cm_i = next((i for i, x in enumerate(tail) if _FB_CM.match(x)), None)
    if cm_i is not None:
        m = _FB_CM.match(tail[cm_i])
        out["replies"] = parse_count(m.group(1) + " " + (m.group(2) or ""))
    sh_i = next((i for i, x in enumerate(tail) if _FB_SH.match(x)), None)
    act_i = next((i for i, x in enumerate(tail) if x.lower() in ("suka", "like", "bagikan", "share", "komentari", "comment")), None)
    anchor = next((i for i in (cm_i, sh_i, act_i) if i is not None), None)
    if anchor is not None and anchor > 0 and parse_count(tail[anchor - 1]) is not None and not _TIME.match(tail[anchor - 1]):
        out["likes"] = parse_count(tail[anchor - 1])
    if "likes" not in out:
        for a in (r.get("aria") or []):
            m = _FB_REACT_ARIA.search(a)
            if m:
                v = parse_count(m.group(1) + " " + (m.group(2) or ""))
                if v is not None:
                    out["likes"] = v
                    break
    if "replies" not in out and anchor is not None and act_i is not None:
        out["replies"] = 0    # bilah aksi tampil, tapi tidak ada baris "N komentar" = belum ada komentar
    return {k: v for k, v in out.items() if isinstance(v, int) and v >= 0}


def items_from_raw(raw: list[dict], platform: str, limit: int) -> list[dict]:
    items, seen = [], set()
    for r in raw:
        if platform == "threads":
            url = canon_url("https://www.threads.net" + r.get("path", ""), "threads")
        elif platform == "tiktok":
            url = canon_url("https://www.tiktok.com" + r.get("path", ""), "tiktok")
        elif platform == "x":
            url = canon_url("https://x.com" + r.get("path", ""), "x")
        else:
            url = canon_url(r.get("href", ""), "facebook")
        if url in seen or not valid_post_url(url, platform):
            continue
        account = (r.get("account") or "").strip().lstrip("@")
        if platform == "tiktok" and account.isdigit():
            continue   # tautan notifikasi TikTok (akun berupa ID angka), bukan hasil pencarian
        text = clean_lines(r.get("lines") or [], account)
        if len(text) < MIN_TEXT:
            continue
        seen.add(url)
        pub = (x_iso(r.get("published")) or x_published(r.get("id", "")) if platform == "x" else (r.get("published") or "").strip()) or (tiktok_published(r.get("id", "")) if platform == "tiktok" else None) or guess_published([r.get("when") or ""] + (r.get("inner") or []) + (r.get("lines") or []))
        tags = hashtags_in(text, r.get("full") or "", " ".join("#" + str(x).lstrip("#") for x in (r.get("tags") or [])))
        it = {"url": url, "account": account, "text": text[:1200], "published_at": pub, "hashtags": tags}
        cnt = fb_counts(r) if platform == "facebook" else x_counts(r.get("aria") or "") if platform == "x" else r
        for k in ("likes", "replies"):   # jumlah suka / balasan(komentar) di kartu (Threads, Facebook), bila terbaca
            if isinstance(cnt.get(k), int) and cnt[k] >= 0:
                it[k] = cnt[k]
        items.append(it)
        if len(items) >= limit:
            break
    return items


# ---------- deteksi halaman penghalang ----------
_BLOCKED_ANY = ("temporarily blocked", "diblokir sementara", "you're temporarily restricted", "akun anda dibatasi", "confirm you're human", "verifikasi bahwa anda manusia")
_TIKTOK_CAPTCHA = ("verify to continue", "drag the slider", "slide to verify", "geser potongan", "verifikasi untuk melanjutkan", "puzzle piece", "tarik penggeser", "sesuai dengan puzzle", "fit the puzzle", "drag the puzzle", "select 2 objects", "pilih 2 objek")
async def wall_status(page, platform: str) -> str | None:
    """login_required / blocked bila halaman bukan hasil pencarian, selain itu None."""
    url = page.url.lower()
    if "/checkpoint" in url or "captcha" in url or "/challenge" in url:
        return "blocked"
    if "/login" in url or "/accounts/login" in url or "login.php" in url:
        return "login_required"
    try:
        if await page.locator('input[type="password"]').count() > 0:
            return "login_required"
        body = (await page.inner_text("body", timeout=3000)).lower()
    except Exception:
        return None
    if platform == "threads" and any(k in body for k in ("login atau daftar threads", "log in or sign up for threads", "lanjutkan dengan instagram", "continue with instagram")):
        return "login_required"
    if platform == "tiktok":
        try:
            has_captcha = await page.locator('[id*="captcha" i], [class*="captcha" i], [data-e2e*="captcha"]').count() > 0
        except Exception:
            has_captcha = False
        try:
            has_posts = await page.locator('a[href*="/video/"], a[href*="/photo/"]').count() > 0
        except Exception:
            has_posts = True
        w = tiktok_wall(page.url, body, has_captcha, has_posts, False)
        if w:
            return w
    if platform == "x":
        try:
            has_posts = await page.locator('article[data-testid="tweet"]').count() > 0
        except Exception:
            has_posts = True
        if not has_posts:
            if any(k in body for k in ("your account is suspended", "akun anda ditangguhkan", "your account has been locked", "akun anda dikunci", "unusual login activity", "aktivitas login yang tidak biasa", "rate limit exceeded", "melebihi batas", "verify your identity", "verifikasi identitas anda", "arkose", "start puzzle")):
                return "blocked"
            if any(k in body for k in ("don't miss what's happening", "jangan lewatkan apa yang sedang terjadi", "sign in to x", "masuk ke x", "log in to x", "new to x?", "baru di x?")):
                return "login_required"
    if any(k in body for k in _BLOCKED_ANY):
        return "blocked"
    return None


def tiktok_wall(url: str, body: str, has_captcha: bool, has_posts: bool, has_password: bool) -> str | None:
    """Penghalang halaman TikTok (dipakai mesin Playwright maupun Pydoll): "login_required" / "blocked" / None."""
    url, body = (url or "").lower(), (body or "").lower()
    if "/checkpoint" in url or "captcha" in url or "/challenge" in url:
        return "blocked"
    if "/login" in url or has_password:
        return "login_required"
    if has_captcha or any(k in body for k in _TIKTOK_CAPTCHA):
        return "blocked"
    if not has_posts and any(k in body for k in ("log in to tiktok", "masuk ke tiktok", "login to tiktok", "log in to follow creators", "masuk untuk mengikuti")):
        return "login_required"
    if any(k in body for k in _BLOCKED_ANY):
        return "blocked"
    return None


async def debug_dump(page, platform: str, term: str, force: bool = False) -> None:
    """Tangkapan layar + KERANGKA halaman (hitungan elemen & bentuk tautan, tanpa isi/teks/ID). HTML penuh hanya bila SOCIAL_CRAWL_DEBUG=html
    (HTML akun yang sedang login bisa memuat nama akun & token: jangan dibagikan)."""
    mode = (os.environ.get("SOCIAL_CRAWL_DEBUG") or "").lower()
    if not (mode or force):
        return
    d = os.environ.get("SOCIAL_CRAWL_DEBUG_DIR") or "social_debug"
    os.makedirs(d, exist_ok=True)
    base = os.path.join(d, f"{platform}_{re.sub(r'[^a-z0-9]+', '_', term.lower())[:40]}_{int(time.time())}")
    try:
        await page.screenshot(path=base + ".png", full_page=False)
        with open(base + ".struct.json", "w", encoding="utf-8") as f:
            json.dump(await page.evaluate(JS_STRUCT), f, ensure_ascii=False, indent=1)
        if mode == "html":
            with open(base + ".html", "w", encoding="utf-8") as f:
                f.write(await page.content())
        log("debug disimpan:", base + ".png / .struct.json" + (" / .html" if mode == "html" else ""))
    except Exception as e:  # noqa: BLE001
        log("debug gagal:", e)


async def launch(p, headless: bool = True):
    exe = os.environ.get("COMMENTS_CHROME_PATH") or None
    return await p.chromium.launch(headless=headless, args=["--no-sandbox", "--disable-dev-shm-usage"], executable_path=exe)


async def search_one(ctx, platform: str, term: str, limit: int) -> tuple[str, list[dict], str]:
    page = await ctx.new_page()
    try:
        await page.goto(PLATFORMS[platform]["search"].format(q=quote(term)), wait_until="domcontentloaded", timeout=45000)
        await page.wait_for_timeout(PAGE_WAIT_MS)
        w = await wall_status(page, platform)
        if not w:   # tunggu sampai tautan postingan muncul (halaman dimuat bertahap), jangan hanya menebak lama tunggu
            sel = 'article[data-testid="tweet"]' if platform == "x" else 'a[href*="/video/"], a[href*="/photo/"]' if platform == "tiktok" else 'a[href*="/post/"]' if platform == "threads" else 'a[href*="/posts/"], a[href*="/permalink"], a[href*="story_fbid"], a[href*="/reel/"], a[href*="/videos/"], a[href*="/share/"], [role="feed"] a[href*="/photo"]'
            try:
                await page.wait_for_selector(sel, timeout=RESULT_WAIT_MS)
            except Exception:  # noqa: BLE001
                pass
            w = await wall_status(page, platform)
        if w:
            await debug_dump(page, platform, term)
            return w, [], {"login_required": "Sesi login tidak berlaku / kedaluwarsa: buat ulang dengan --login", "blocked": "Platform menahan akun (checkpoint / captcha / pembatasan)"}[w]
        js = {"threads": JS_THREADS, "tiktok": JS_TIKTOK, "x": JS_X}.get(platform, JS_FACEBOOK)
        raw: list[dict] = []
        for i in range(SCROLLS + 1):
            if platform == "facebook":
                try:   # "Lihat selengkapnya": hashtag biasanya di akhir caption
                    if await page.evaluate(JS_FB_SEE_MORE):
                        await page.wait_for_timeout(600)
                except Exception:  # noqa: BLE001
                    pass
                await reveal_fb_links(page)
            raw = raw + await page.evaluate(js)   # kumpulkan lintas gulir: feed membuang kartu yang keluar layar; URL ganda dibuang di items_from_raw
            if len(items_from_raw(raw, platform, limit)) >= limit:
                break
            if i < SCROLLS:
                await page.mouse.wheel(0, int(2200 * SCROLL_PX / 2200))
                await page.wait_for_timeout(SCROLL_WAIT_MS)
        items = items_from_raw(raw, platform, limit)
        if PROBE or not items:
            await debug_dump(page, platform, term, force=PROBE)
        if not items:
            return "no_results", [], ""
        return "ok", items, ""
    except Exception as e:  # noqa: BLE001
        return "error", [], f"{type(e).__name__}: {str(e)[:200]}"
    finally:
        await page.close()


COMMENT_SCROLLS = _env_int("SOCIAL_COMMENT_SCROLLS", 8, 1, 80)   # gulir saat membaca komentar satu postingan
COMMENT_LIMIT = 300
JS_THREADS_ID = re.compile(r"/post/([A-Za-z0-9_-]+)")


def thread_nav_url(url: str) -> str | None:
    """Alamat halaman postingan Threads yang dibuka browser (hanya /@akun/post/ID di host Threads), selain itu None."""
    u = urlparse(url)
    m = re.match(r"^/@([A-Za-z0-9._]+)/post/([A-Za-z0-9_-]+)/?$", u.path or "")
    if u.scheme != "https" or (u.hostname or "").lower() not in PLATFORMS["threads"]["hosts"] or not m:
        return None
    return f"https://www.threads.com/@{m.group(1)}/post/{m.group(2)}"


def comments_from_raw(raw: list[dict], main_id: str, limit: int = COMMENT_LIMIT) -> list[dict]:
    """Balasan sebuah postingan Threads = semua postingan lain di halamannya (balasan akun lain DAN lanjutan thread oleh penulis yang sama)."""
    out, seen = [], set()
    for r in raw:
        m = JS_THREADS_ID.search(r.get("path", ""))
        if not m or m.group(1) == main_id or m.group(1) in seen:
            continue
        account = (r.get("account") or "").strip().lstrip("@")
        text = clean_lines(r.get("lines") or [], account)
        if len(text) < 2:
            continue
        seen.add(m.group(1))
        out.append({"comment_id": m.group(1)[:64], "username": account, "text": text[:1500], "permalink": canon_url("https://www.threads.net" + r["path"], "threads")})
        if len(out) >= limit:
            break
    return out


async def threads_post_comments(ctx, url: str) -> tuple[str, list[dict], str]:
    nav = thread_nav_url(url)
    if not nav:
        return "error", [], "bukan tautan postingan Threads"
    main_id = nav.rstrip("/").split("/")[-1]
    page = await ctx.new_page()
    try:
        await page.goto(nav, wait_until="domcontentloaded", timeout=45000)
        await page.wait_for_timeout(PAGE_WAIT_MS)
        w = await wall_status(page, "threads")
        if w:
            await debug_dump(page, "threads", "post_" + main_id)
            return "error", [], {"login_required": "Sesi Threads tidak berlaku / kedaluwarsa: buat ulang dengan --login threads", "blocked": "Threads menahan akun (checkpoint / captcha / pembatasan)"}[w]
        try:
            await page.wait_for_selector('a[href*="/post/"] time', timeout=RESULT_WAIT_MS)
        except Exception:  # noqa: BLE001
            pass
        raw: list[dict] = []
        for i in range(COMMENT_SCROLLS + 1):
            raw = raw + await page.evaluate(JS_THREADS)   # kumpulkan lintas gulir (daftar balasan bisa dimuat bertahap / dibuang saat keluar layar)
            if len(comments_from_raw(raw, main_id)) >= COMMENT_LIMIT:
                break
            if i < COMMENT_SCROLLS:
                await page.mouse.wheel(0, int(2400 * SCROLL_PX / 2200))
                await page.wait_for_timeout(SCROLL_WAIT_MS)
        found_main = any(JS_THREADS_ID.search(r.get("path", "")) and JS_THREADS_ID.search(r["path"]).group(1) == main_id for r in raw)
        cms = comments_from_raw(raw, main_id)
        if PROBE or (not cms and not found_main):
            await debug_dump(page, "threads", "post_" + main_id, force=PROBE)
        if not cms and not found_main:
            return "error", [], "Halaman postingan Threads tidak termuat (tampilan berubah atau postingan tidak tersedia)"
        return "success", cms, ""
    except Exception as e:  # noqa: BLE001
        return "error", [], f"{type(e).__name__}: {str(e)[:200]}"
    finally:
        await page.close()


JS_FB_EXPAND = r"""
() => { let n = 0; const re = /^(lihat|view|show|tampilkan)\b.*\b(komentar|comments?|balasan|repl(y|ies))\b|^(komentar|comments?)\s+lainnya$|^(more|lainnya)\s+(comments?|komentar)$/i;
  document.querySelectorAll('[role="button"], span[role="button"]').forEach(b => { const t = (b.innerText || '').trim(); if (n < 4 && t.length < 70 && re.test(t) && !/sembunyikan|hide/i.test(t)) { try { b.click(); n++; } catch (_) {} } });
  return n; }
"""

JS_FB_COMMENTS = r"""
() => {
  const SKIP = /^(SCRIPT|STYLE|NOSCRIPT)$/;
  const lines = el => { const w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, {acceptNode: n => { const e = n.parentElement; if (!e || SKIP.test(e.tagName) || e.closest('[role="article"]') !== el) return NodeFilter.FILTER_REJECT; try { if (e.checkVisibility && !e.checkVisibility({checkOpacity: true, checkVisibilityCSS: true})) return NodeFilter.FILTER_REJECT; } catch (_) {} return NodeFilter.FILTER_ACCEPT; }}); const o = []; let n; while ((n = w.nextNode())) { const t = (n.nodeValue || '').replace(/\s+/g, ' ').trim(); if (t) o.push(t); } return o; };
  const out = [];
  document.querySelectorAll('[role="article"][aria-label]').forEach(el => {
    const label = (el.getAttribute('aria-label') || '').trim();
    const m = label.match(/^(komentar|comment|balasan|reply)\s+(?:oleh|dari|by)\s+(.+?)(?:\s+\d+\s*(?:dtk|detik|mnt|menit|j|jam|h|hari|mgg|minggu|bln|bulan|thn|tahun|s|m|d|w|y|hr|min|hrs?|hours?|days?|weeks?|mos?|years?|yrs?).*)?$/i);
    if (!m) return;
    let cid = '', link = '';
    el.querySelectorAll('a[href]').forEach(a => { const h = a.getAttribute('href') || ''; const x = h.match(/[?&](?:reply_comment_id|comment_id)=(\d+)/); if (x && !cid) { cid = x[1]; link = new URL(h, location.origin).href; } });
    const au = [...el.querySelectorAll('a[href]')].find(a => (a.innerText || '').trim() && !/comment_id=/.test(a.getAttribute('href') || ''));
    out.push({cid: cid, link: link, author: m[2].trim(), lines: lines(el), reply: /^(balasan|reply)/i.test(m[1]), href: au ? au.getAttribute('href') : ''});
  });
  return out;
}
"""

FB_COMMENT_LIMIT = 300


def fb_comments_from_raw(raw: list[dict], limit: int = FB_COMMENT_LIMIT) -> list[dict]:
    """Komentar sebuah postingan Facebook dari elemen komentar (role=article berlabel "Komentar oleh ..."). Balasan atas komentar ikut (jadi komentar biasa)."""
    out, seen = [], set()
    for r in raw:
        author = (r.get("author") or "").strip()
        text = clean_lines(r.get("lines") or [], author)
        if len(text) < 2:
            continue
        cid = str(r.get("cid") or "").strip()
        if not cid:
            cid = "h" + hashlib.sha1((author + "|" + text).encode("utf-8")).hexdigest()[:20]
        if cid in seen:
            continue
        seen.add(cid)
        c = {"comment_id": cid[:64], "username": author[:80], "text": text[:1500]}
        if r.get("link"):
            c["permalink"] = str(r["link"])[:300]
        out.append(c)
        if len(out) >= limit:
            break
    return out


def fb_nav_url(url: str) -> str | None:
    """Alamat postingan Facebook yang boleh dibuka: https di host Facebook dan berbentuk tautan postingan; selain itu None."""
    u = urlparse(url)
    if not valid_post_url(url, "facebook"):
        return None
    return f"https://www.facebook.com{u.path}" + (f"?{u.query}" if u.query else "")


async def facebook_post_comments(ctx, url: str) -> tuple[str, list[dict], str]:
    nav = fb_nav_url(url)
    if not nav:
        return "error", [], "bukan tautan postingan Facebook"
    tag = "post_" + hashlib.sha1(nav.encode()).hexdigest()[:8]
    page = await ctx.new_page()
    try:
        await page.goto(nav, wait_until="domcontentloaded", timeout=45000)
        await page.wait_for_timeout(PAGE_WAIT_MS + 1500)
        w = await wall_status(page, "facebook")
        if w:
            await debug_dump(page, "facebook", tag)
            return "error", [], {"login_required": "Sesi Facebook tidak berlaku / kedaluwarsa: buat ulang dengan --login facebook", "blocked": "Facebook menahan akun (checkpoint / captcha / pembatasan)"}[w]
        try:
            await page.wait_for_selector('[role="article"], [role="main"]', timeout=RESULT_WAIT_MS)
        except Exception:  # noqa: BLE001
            pass
        raw: list[dict] = []
        for i in range(COMMENT_SCROLLS + 1):
            try:
                await page.evaluate(JS_FB_EXPAND)   # "Lihat komentar lainnya" / "Lihat N balasan"
            except Exception:  # noqa: BLE001
                pass
            await page.wait_for_timeout(900)
            raw = raw + await page.evaluate(JS_FB_COMMENTS)   # kumpulkan lintas gulir (Facebook membuang elemen yang keluar layar)
            if len(fb_comments_from_raw(raw)) >= FB_COMMENT_LIMIT:
                break
            if i < COMMENT_SCROLLS:
                await page.mouse.wheel(0, int(2200 * SCROLL_PX / 2200))
                await page.wait_for_timeout(SCROLL_WAIT_MS)
        cms = fb_comments_from_raw(raw)
        loaded = await page.evaluate("() => document.querySelectorAll('[role=\"article\"], [role=\"main\"]').length")
        if PROBE or (not cms and loaded):
            await debug_dump(page, "facebook", tag, force=PROBE)
        if not loaded:
            return "error", [], "Halaman postingan Facebook tidak termuat (tampilan berubah atau postingan tidak tersedia)"
        return "success", cms, ""
    except Exception as e:  # noqa: BLE001
        return "error", [], f"{type(e).__name__}: {str(e)[:200]}"
    finally:
        await page.close()


def comment_platform_of(url: str) -> str | None:
    h = (urlparse(url).hostname or "").lower()
    for k, v in PLATFORMS.items():
        if h in v["hosts"]:
            return k
    return None



def tiktok_nav_url(url: str) -> str | None:
    """Alamat video TikTok yang boleh dibuka: https di host TikTok berbentuk /@akun/video|photo/ID; selain itu None."""
    u = urlparse(url)
    if not valid_post_url(url, "tiktok"):
        return None
    return f"https://www.tiktok.com{u.path}"


def tiktok_comment_id(video_id: str, author: str, text: str) -> str:
    return "t" + hashlib.sha1((video_id + "|" + author + "|" + text).encode("utf-8")).hexdigest()[:20]


def tiktok_api_comments(payload, video_id: str) -> tuple[list[dict], int | None]:
    """Komentar dari jawaban /api/comment/list/ (dan .../reply/) yang dimuat halaman video sendiri. Hanya komentar milik video ini. Hasil: (komentar, total menurut TikTok)."""
    if not isinstance(payload, dict):
        return [], None
    out: list[dict] = []

    def add(c) -> bool:
        if not isinstance(c, dict) or str(c.get("aweme_id") or video_id) != video_id:
            return False
        user = c.get("user") if isinstance(c.get("user"), dict) else {}
        text = re.sub(r"\s+", " ", str(c.get("text") or "")).strip()[:1500]
        author = str(user.get("unique_id") or user.get("nickname") or "").strip().lstrip("@")[:80]
        if text:
            out.append({"comment_id": tiktok_comment_id(video_id, author, text), "username": author, "nickname": str(user.get("nickname") or "")[:80], "text": text})
        for r in c.get("reply_comment") or []:
            add(r)
        return True

    owned = [add(c) for c in payload.get("comments") or []]
    total = payload.get("total")
    return out, total if any(owned) and isinstance(total, int) and total >= 0 and "reply" not in str(payload.get("_url", "")) else None


def tiktok_comments_from_raw(raw: list[dict], video_id: str, limit: int = TIKTOK_COMMENT_LIMIT) -> list[dict]:
    """Komentar video TikTok dari elemen komentar (tingkat 1 dan balasannya). ID komentar turunan dari penulis + isi (TikTok tidak menaruh ID di halaman)."""
    out, seen = [], set()
    for r in raw:
        author = (r.get("author") or "").strip().lstrip("@")
        text = re.sub(r"\s+", " ", r.get("text") or "").strip()
        if len(text) < 2 or _NUM.match(text) or _TIME.match(text):
            continue
        cid = tiktok_comment_id(video_id, author[:80], text[:1500])
        if cid in seen:
            continue
        seen.add(cid)
        nick = str(r.get("nickname") or "").strip()[:80]
        out.append({"comment_id": cid, "username": author[:80], "text": text[:1500], **({"nickname": nick} if nick else {})})
        if len(out) >= limit:
            break
    return out


async def tiktok_post_comments(ctx, url: str) -> tuple[str, list[dict], str, dict]:
    """(status, komentar, error, statistik) — statistik {"likes": n, "comments": n} dibaca dari halaman video bila terlihat."""
    nav = tiktok_nav_url(url)
    if not nav:
        return "error", [], "bukan tautan video TikTok", {}
    vid = nav.rstrip("/").split("/")[-1]
    page = await ctx.new_page()
    try:
        await page.goto(nav, wait_until="domcontentloaded", timeout=45000)
        await page.wait_for_timeout(PAGE_WAIT_MS + 1500)
        w = await wall_status(page, "tiktok")
        if w:
            await debug_dump(page, "tiktok", "post_" + vid)
            return "error", [], {"login_required": "Sesi TikTok tidak berlaku / kedaluwarsa: buat ulang dengan --login tiktok", "blocked": "TikTok menahan akun (captcha / pembatasan)"}[w], {}
        try:
            await page.wait_for_selector('[data-e2e="comment-level-1"], [data-e2e="comment-count"], [data-e2e="browse-video-desc"]', timeout=RESULT_WAIT_MS)
        except Exception:  # noqa: BLE001
            pass
        if await page.locator('[data-e2e="comment-level-1"]').count() == 0:   # panel komentar kadang tertutup: buka lewat ikon komentar
            try:
                await page.locator('[data-e2e="comment-icon"]').first.click(timeout=2500)
                await page.wait_for_timeout(1500)
            except Exception:  # noqa: BLE001
                pass
        stats_raw = await page.evaluate(JS_TIKTOK_STATS)
        stats = {k: parse_count(stats_raw.get(k, "")) for k in ("likes", "comments")}
        stats = {k: v for k, v in stats.items() if isinstance(v, int) and v >= 0}
        raw: list[dict] = []
        for i in range(COMMENT_SCROLLS + 1):
            try:
                await page.evaluate(JS_TIKTOK_EXPAND)   # "Lihat N balasan"
            except Exception:  # noqa: BLE001
                pass
            await page.wait_for_timeout(700)
            raw = raw + await page.evaluate(JS_TIKTOK_COMMENTS)   # kumpulkan lintas gulir (daftar dimuat bertahap)
            if len(tiktok_comments_from_raw(raw, vid)) >= TIKTOK_COMMENT_LIMIT:
                break
            if i < COMMENT_SCROLLS:
                try:
                    await page.evaluate("() => { const l = document.querySelectorAll('[data-e2e=\"comment-level-1\"]'); if (l.length) l[l.length - 1].scrollIntoView({block: 'end'}); }")
                except Exception:  # noqa: BLE001
                    pass
                await page.mouse.wheel(0, int(1800 * SCROLL_PX / 2200))
                await page.wait_for_timeout(SCROLL_WAIT_MS)
        cms = tiktok_comments_from_raw(raw, vid)
        loaded = bool(stats) or await page.evaluate("() => document.querySelectorAll('[data-e2e=\"comment-level-1\"], [data-e2e=\"browse-video-desc\"], [data-e2e=\"video-desc\"], video').length") > 0
        if PROBE or (not cms and loaded):
            await debug_dump(page, "tiktok", "post_" + vid, force=PROBE)
        if not loaded:
            return "error", [], "Halaman video TikTok tidak termuat (tampilan berubah, video tidak tersedia, atau diminta verifikasi)", {}
        return "success", cms, "", stats
    except Exception as e:  # noqa: BLE001
        return "error", [], f"{type(e).__name__}: {str(e)[:200]}", {}
    finally:
        await page.close()



# ---------- X (Twitter) ----------
JS_X_ONE = r"""
const LINES = el => { const w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, {acceptNode: n => (n.parentElement && /^(SCRIPT|STYLE|NOSCRIPT)$/.test(n.parentElement.tagName)) ? NodeFilter.FILTER_REJECT : NodeFilter.FILTER_ACCEPT}); const o = []; let n; while ((n = w.nextNode())) { const t = (n.nodeValue || '').replace(/\s+/g, ' ').trim(); if (t) o.push(t); } return o; };
const ONE = art => {
  let link = null, time = null;
  for (const t of art.querySelectorAll('time')) { const a = t.closest('a[href*="/status/"]'); if (a) { link = a; time = t; break; } }
  if (!link) return null;
  const m = (link.getAttribute('href') || '').match(/^(?:https?:\/\/[^/?#]+)?(\/([A-Za-z0-9_]{1,15})\/status\/(\d{5,25}))/);
  if (!m) return null;
  const tx = art.querySelector('[data-testid="tweetText"]'); const g = art.querySelector('[role="group"][aria-label]');
  return {path: m[1], account: m[2], id: m[3], published: time.getAttribute('datetime') || '', lines: tx ? LINES(tx) : [], aria: g ? (g.getAttribute('aria-label') || '') : ''};
};
"""

JS_X = "() => {" + JS_X_ONE + r"""
  const out = [], seen = new Set();
  document.querySelectorAll('article[data-testid="tweet"]').forEach(art => { const o = ONE(art); if (o && !seen.has(o.id)) { seen.add(o.id); out.push(o); } });
  return out;
}"""

JS_X_REPLIES = "(arg) => {" + JS_X_ONE + r"""
  const STOP = /^(discover more|temukan lebih banyak|more tweets|postingan lainnya|relevant people|orang yang relevan|who to follow|siapa yang diikuti|you might like|mungkin anda suka)/i;
  const out = [], seen = new Set(); let on = !!arg.passed, stopped = false, mainAria = null, sawMain = false;
  document.querySelectorAll('[data-testid="cellInnerDiv"]').forEach(cell => {
    if (stopped) return;
    const art = cell.querySelector('article[data-testid="tweet"]');
    if (!art) { const t = (cell.innerText || '').trim(); if (on && t.length < 60 && STOP.test(t)) stopped = true; return; }
    const o = ONE(art); if (!o) return;
    if (o.id === arg.main) { on = true; sawMain = true; mainAria = o.aria; return; }
    if (!on || seen.has(o.id)) return;
    seen.add(o.id); out.push(o);
  });
  return {items: out, stopped: stopped, sawMain: sawMain, mainAria: mainAria};
}"""

JS_X_EXPAND = r"""
() => { let n = 0; const re = /^(show (more|additional) replies|show replies|tampilkan (balasan|lebih banyak balasan)( lainnya| tambahan)?|lihat (balasan|lebih banyak balasan))$/i;
  document.querySelectorAll('[role="button"]').forEach(b => { const t = (b.innerText || '').trim(); if (n < 3 && t.length < 50 && re.test(t) && !/spam/i.test(t)) { try { b.click(); n++; } catch (_) {} } });
  return n; }
"""

X_COMMENT_LIMIT = 300
_X_LK = re.compile(_CNT + r"\s+(?:likes?|suka)\b", re.I)
_X_RP = re.compile(_CNT + r"\s+(?:repl(?:y|ies)|balasan)\b", re.I)


def x_published(tweet_id: str) -> str | None:
    """ID tweet (snowflake) memuat waktu unggah: (id >> 22) + 1288834974657 milidetik. Dipakai bila atribut waktu tidak terbaca."""
    try:
        ms = (int(tweet_id) >> 22) + 1288834974657
    except (TypeError, ValueError):
        return None
    ts = ms / 1000
    if not (1_400_000_000 <= ts <= time.time() + 86400):
        return None
    return datetime.fromtimestamp(ts, timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def x_iso(v) -> str | None:
    """Atribut datetime elemen <time> ("2026-11-17T03:04:05.000Z") -> "2026-11-17T03:04:05Z"; selain itu None."""
    m = re.match(r"^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d+)?(Z|[+-]00:?00)$", str(v or "").strip())
    return (m.group(1) + "Z") if m else None


def x_counts(aria: str) -> dict:
    """Jumlah suka dan balasan dari aria-label bilah aksi tweet ("5 replies, 2 reposts, 30 likes, 1,2K views" / "5 balasan, 2 repost, 30 suka ...")."""
    out: dict = {}
    for key, rx in (("likes", _X_LK), ("replies", _X_RP)):
        m = rx.search(aria or "")
        if m:
            v = parse_count(m.group(1) + " " + (m.group(2) or ""))
            if v is not None:
                out[key] = v
    return out


def x_nav_url(url: str) -> str | None:
    """Alamat tweet yang boleh dibuka: https di host X/Twitter berbentuk /akun/status/ID; selain itu None."""
    u = urlparse(url)
    if not valid_post_url(url, "x"):
        return None
    return f"https://x.com{u.path}"


def x_comments_from_raw(raw: list[dict], main_id: str, limit: int = X_COMMENT_LIMIT) -> list[dict]:
    """Balasan sebuah tweet = tweet lain pada percakapannya setelah tweet utama (termasuk lanjutan penulis)."""
    out, seen = [], set()
    for r in raw:
        tid = str(r.get("id") or "")
        if not tid or tid == main_id or tid in seen:
            continue
        account = (r.get("account") or "").strip().lstrip("@")
        text = clean_lines(r.get("lines") or [], account)
        if len(text) < 2:
            continue
        seen.add(tid)
        out.append({"comment_id": tid[:64], "username": account, "text": text[:1500], "permalink": canon_url("https://x.com" + r.get("path", ""), "x")})
        if len(out) >= limit:
            break
    return out


async def x_post_comments(ctx, url: str) -> tuple[str, list[dict], str, dict]:
    """(status, balasan, error, statistik) — statistik {"likes": n, "comments": n} dibaca dari bilah aksi tweet utama bila terlihat."""
    nav = x_nav_url(url)
    if not nav:
        return "error", [], "bukan tautan tweet X", {}
    main_id = nav.rstrip("/").split("/")[-1]
    page = await ctx.new_page()
    try:
        await page.goto(nav, wait_until="domcontentloaded", timeout=45000)
        await page.wait_for_timeout(PAGE_WAIT_MS + 1000)
        w = await wall_status(page, "x")
        if w:
            await debug_dump(page, "x", "post_" + main_id)
            return "error", [], {"login_required": "Sesi X tidak berlaku / kedaluwarsa: buat ulang dengan --login x", "blocked": "X menahan akun (verifikasi / pembatasan / batas permintaan)"}[w], {}
        try:
            await page.wait_for_selector('article[data-testid="tweet"]', timeout=RESULT_WAIT_MS)
        except Exception:  # noqa: BLE001
            pass
        raw: list[dict] = []
        passed, main_aria = False, ""
        for i in range(COMMENT_SCROLLS + 1):
            try:
                await page.evaluate(JS_X_EXPAND)   # "Tampilkan balasan lainnya"
            except Exception:  # noqa: BLE001
                pass
            await page.wait_for_timeout(700)
            res = await page.evaluate(JS_X_REPLIES, {"main": main_id, "passed": passed})   # kumpulkan lintas gulir: X membuang tweet yang keluar layar
            raw = raw + list(res.get("items") or [])
            passed = passed or bool(res.get("sawMain"))
            main_aria = main_aria or (res.get("mainAria") or "")
            if res.get("stopped") or len(x_comments_from_raw(raw, main_id)) >= X_COMMENT_LIMIT:
                break
            if i < COMMENT_SCROLLS:
                await page.mouse.wheel(0, int(1800 * SCROLL_PX / 2200))
                await page.wait_for_timeout(SCROLL_WAIT_MS)
        cms = x_comments_from_raw(raw, main_id)
        c = x_counts(main_aria)
        stats = {k: v for k, v in (("likes", c.get("likes")), ("comments", c.get("replies"))) if isinstance(v, int)}
        loaded = passed or bool(stats) or await page.evaluate("() => document.querySelectorAll('article[data-testid=\"tweet\"]').length") > 0
        if PROBE or (not cms and loaded):
            await debug_dump(page, "x", "post_" + main_id, force=PROBE)
        if not loaded:
            return "error", [], "Halaman tweet X tidak termuat (tampilan berubah, tweet dihapus/dibatasi, atau diminta verifikasi)", {}
        return "success", cms, "", stats
    except Exception as e:  # noqa: BLE001
        return "error", [], f"{type(e).__name__}: {str(e)[:200]}", {}
    finally:
        await page.close()


def tiktok_comments_blocked() -> str:
    """Komentar TikTok SELALU lewat Pydoll (kecuali TIKTOK_ENGINE=playwright diisi sengaja). Pesan bila Pydoll tidak bisa dipakai: jangan diam-diam pindah ke Playwright."""
    if tiktok_engine() is not None:
        return ""
    tp = sys.modules.get("tiktok_pydoll")
    wanted = tp.cfg("TIKTOK_ENGINE", "pydoll") if tp else (os.environ.get("TIKTOK_ENGINE") or "pydoll")
    if wanted.strip().lower() == "playwright":
        return ""
    return f"[Pydoll] tidak bisa dipakai oleh {sys.executable}: jalankan bash deploy/install_tiktok.sh dan isi COMMENTS_PYTHON=/opt/analisaas-venv/bin/python di .env"


def tiktok_engine():
    """Modul tiktok_pydoll bila TikTok dikerjakan Pydoll (bawaan); None = Playwright (TIKTOK_ENGINE=playwright, bukan Linux, atau Pydoll belum terpasang)."""
    try:
        if HERE not in sys.path:
            sys.path.insert(0, HERE)
        sys.modules.setdefault("social_crawl", sys.modules[__name__])   # supaya tiktok_pydoll memakai modul ini, bukan memuat salinan kedua
        import tiktok_pydoll as tp
    except ImportError as e:  # fcntl tidak ada di Windows
        log("tiktok: mesin Pydoll tidak bisa dimuat:", e)
        return None
    if tp.cfg("TIKTOK_ENGINE", "pydoll").lower() != "pydoll":
        return None
    if not tp.pydoll_available():
        global _WARNED_PYDOLL
        if not _WARNED_PYDOLL:
            log("tiktok: Pydoll belum terpasang (pip install -r tools/requirements.txt); sementara memakai Playwright")
            _WARNED_PYDOLL = True
        return None
    return tp


def facebook_engine():
    """Modul facebook_pydoll bila pencarian Facebook dikerjakan Pydoll (bawaan, Chrome non-headless di layar virtual TikTok); None = Playwright
    (FACEBOOK_ENGINE=playwright, bukan Linux, atau Pydoll belum terpasang). Komentar Facebook tetap Playwright."""
    try:
        if HERE not in sys.path:
            sys.path.insert(0, HERE)
        sys.modules.setdefault("social_crawl", sys.modules[__name__])
        import facebook_pydoll as fp
    except ImportError as e:   # fcntl tidak ada di Windows
        log("facebook: mesin Pydoll tidak bisa dimuat:", e)
        return None
    if not fp.engine_wanted():
        return None
    if not fp.tp.pydoll_available():
        global _WARNED_FB_PYDOLL
        if not _WARNED_FB_PYDOLL:
            log("facebook: Pydoll belum terpasang (pip install -r tools/requirements.txt); sementara memakai Playwright")
            _WARNED_FB_PYDOLL = True
        return None
    return fp


_WARNED_FB_PYDOLL = False


async def settle_desktop() -> None:
    """Tunggu Chrome TikTok di layanan desktop berhenti (bila tidak ada yang melihat VNC) sebelum browser lain dinyalakan."""
    try:
        if HERE not in sys.path:
            sys.path.insert(0, HERE)
        sys.modules.setdefault("social_crawl", sys.modules[__name__])
        import tiktok_pydoll as tp
        await tp.wait_chrome_parked()
    except ImportError:
        pass


def take_turn(label: str, default_wait: int, protocol: bool = True):
    """Giliran di antrian browser (tools/browser_queue.py). None = batas tunggu habis. protocol: beri tahu PHP lewat stdout."""
    if HERE not in sys.path:
        sys.path.insert(0, HERE)
    try:
        import browser_queue
    except ImportError as e:   # fcntl tidak ada di Windows (hanya --login/--probe di laptop)
        log("antrian browser tidak tersedia:", e)
        return False
    turn = browser_queue.Turn(label)
    waited = []

    def on_wait(behind: str) -> None:
        waited.append(1)
        log(f"antrian browser: menunggu giliran (sedang berjalan: {behind})")
        if protocol:
            emit({"queue": "wait", "behind": behind})

    if not turn.acquire(browser_queue.wait_limit(default_wait), on_wait):
        log("antrian browser: batas waktu menunggu habis")
        return None
    if waited:
        log(f"antrian browser: giliran didapat setelah {turn.waited:.0f} dtk")
        if protocol:
            emit({"queue": "start"})
    return turn


QUEUE_TIMEOUT_MSG = "Antrian browser masih dipakai crawler lain sampai batas waktu menunggu; coba lagi nanti"


def main_comments(sdir: str, posts: list[dict]) -> int:
    names = sorted({(comment_platform_of(str(p.get("url") or "")) or "?") for p in posts})
    turn = take_turn("komentar " + ", ".join({"threads": "Threads", "facebook": "Facebook", "tiktok": "TikTok", "x": "X"}.get(n, n) for n in names), 900)
    if turn is None:
        for p in posts:
            emit({"id": p.get("id"), "status": "deferred", "reason": "queue", "comments": [], "error": QUEUE_TIMEOUT_MSG})
        return 0
    try:
        return asyncio.run(run_comments({"session_dir": sdir, "max_seconds": 780}, posts, turn or None))
    finally:
        if turn:
            turn.release()


def main_search(cfg: dict) -> int:
    turn = take_turn("pencarian ▶ Run", 420)
    if turn is None:
        for j in cfg.get("jobs") or []:
            emit({"id": j.get("id"), "platform": j.get("platform"), "term": j.get("term"), "items": [], "status": "queue_timeout", "error": QUEUE_TIMEOUT_MSG})
        return 0
    try:
        return asyncio.run(run(cfg))
    finally:
        if turn:
            turn.release()


class Browsers:
    """Playwright (Threads/Facebook/X) dan Pydoll (TikTok), masing-masing baru dinyalakan saat pertama dibutuhkan."""

    def __init__(self, session_dir: str, deadline: float):
        self.sdir, self.deadline = session_dir, deadline
        self._pw = self._browser = self._tt = self._fb = None
        self._ctxs: dict = {}

    async def _close_tiktok(self) -> None:
        """Tutup mesin TikTok sebelum Playwright dinyalakan: hanya satu browser pada satu waktu (hemat RAM)."""
        if self._tt is None:
            return
        tt, self._tt = self._tt, None
        try:
            await tt.close()
        except Exception as e:  # noqa: BLE001
            log("gagal menutup browser TikTok:", type(e).__name__)

    async def _close_facebook(self) -> None:
        """Tutup Chrome Facebook (Pydoll) sebelum browser lain dinyalakan: hanya satu browser pada satu waktu."""
        if self._fb is None:
            return
        fb, self._fb = self._fb, None
        try:
            await fb.close()
        except Exception as e:  # noqa: BLE001
            log("gagal menutup browser Facebook:", type(e).__name__)

    async def _close_playwright(self) -> None:
        browser, pw = self._browser, self._pw
        self._browser = self._pw = None
        self._ctxs = {}
        for step in (browser.close if browser else None, pw.stop if pw else None):
            if step:
                try:
                    await step()
                except Exception as e:  # noqa: BLE001
                    log("gagal menutup browser:", type(e).__name__)

    async def context(self, platform: str):
        await self._close_tiktok()
        await self._close_facebook()
        if self._browser is None:
            await settle_desktop()
            from playwright.async_api import async_playwright
            self._pw = await async_playwright().start()
            self._browser = await launch(self._pw)
        if platform not in self._ctxs:
            self._ctxs[platform] = await self._browser.new_context(storage_state=os.path.join(self.sdir, f"{platform}.json"), locale="id-ID", timezone_id="Asia/Jakarta", viewport={"width": 1280, "height": 900}, user_agent=UA)
        return self._ctxs[platform]

    async def facebook(self, engine):
        await self._close_playwright()
        await self._close_tiktok()
        if self._fb is None:
            fb = engine.Facebook(self.sdir, self.deadline)
            try:
                await fb.open()
            except BaseException:
                await fb.close()
                raise
            self._fb = fb
        return self._fb

    async def tiktok(self, engine):
        await self._close_playwright()
        await self._close_facebook()
        if self._tt is None:
            tt = engine.TikTok(self.sdir, self.deadline)
            try:
                await tt.open()
            except BaseException:
                await tt.close()
                raise
            self._tt = tt
        return self._tt

    async def close(self) -> None:
        if self._tt is not None:
            tt, self._tt = self._tt, None
            try:
                await tt.close()
            except Exception as e:  # noqa: BLE001
                log("gagal menutup browser TikTok:", type(e).__name__)
        await self._close_facebook()
        await self._close_playwright()


async def run_comments(cfg: dict, posts: list[dict], turn=None) -> int:
    """Crawl komentar postingan Threads (balasan + lanjutan penulis), Facebook, TikTok (komentar), atau X (balasan). Platform dipilih dari alamat tiap postingan; keluaran per postingan sama dengan crawler komentar Instagram."""
    from playwright.async_api import async_playwright

    sdir = cfg.get("session_dir") or "."
    deadline = time.time() + int(cfg.get("max_seconds") or 600)
    label = {"threads": "Threads", "facebook": "Facebook", "tiktok": "TikTok", "x": "X"}
    browsers = Browsers(sdir, deadline)
    try:
        for n, post in enumerate(posts):
            pid, url = post.get("id"), str(post.get("url") or "")
            pf = comment_platform_of(url)
            if pf is None:
                emit({"id": pid, "status": "error", "comments": [], "error": "Tautan bukan postingan Threads/Facebook/TikTok/X"}); continue
            engine = tiktok_engine() if pf == "tiktok" else None
            if pf == "tiktok" and engine is None and (why := tiktok_comments_blocked()):
                emit({"id": pid, "status": "error", "comments": [], "error": why}); continue
            sess = os.path.join(sdir, f"{pf}.json")
            if not (engine.has_session(sdir) if engine else os.path.isfile(sess)):
                emit({"id": pid, "status": "error", "comments": [], "error": f"Sesi {label[pf]} belum ada ({sess}): buat dengan --login {pf}"}); continue
            if time.time() > deadline:
                if n:   # sudah ada yang dikerjakan: sisanya dikembalikan ke antrian, bukan dianggap gagal
                    emit({"id": pid, "status": "deferred", "reason": "yield", "comments": [], "error": ""}); continue
                emit({"id": pid, "status": "error", "comments": [], "error": "Batas waktu crawl tercapai; coba lagi"}); continue
            if n >= 2 and turn is not None and turn.others_waiting():   # crawler lain menunggu: beri giliran, sisanya menyusul
                emit({"id": pid, "status": "deferred", "reason": "yield", "comments": [], "error": ""}); continue
            if n:
                await asyncio.sleep(random.uniform(*DELAY_BETWEEN))
            try:
                if engine:
                    res = await (await browsers.tiktok(engine)).comments(url)
                else:
                    res = await {"threads": threads_post_comments, "facebook": facebook_post_comments, "tiktok": tiktok_post_comments, "x": x_post_comments}[pf](await browsers.context(pf), url)
            except Exception as e:  # noqa: BLE001  (satu postingan gagal tidak menghentikan yang lain)
                res = ("error", [], f"{type(e).__name__}: {str(e)[:200]}")
            st, cms, err = res[:3]
            stats = res[3] if len(res) > 3 else {}
            log(f"{pf} {url}: {st}, {len(cms)} komentar" + (f", statistik {stats}" if stats else ""))
            out = {"id": pid, "status": st, "comments": cms, "error": err}
            if stats:
                out["stats"] = stats   # jumlah suka & komentar halaman video (TikTok): dipakai PHP untuk memperbarui angka di daftar isu
            emit(out)
    finally:
        await browsers.close()
    return 0


async def run(cfg: dict) -> int:
    jobs = cfg.get("jobs") or []
    sdir = cfg.get("session_dir") or "."
    deadline = time.time() + int(cfg.get("max_seconds") or 600)
    dead: dict[str, tuple[str, str]] = {}   # platform -> (status, pesan): hentikan platform yang sudah ditolak, jangan ditekan terus
    browsers = Browsers(sdir, deadline)
    try:
        first = True
        # TikTok didahulukan dan mendapat jatah waktu sendiri, supaya pencariannya bisa menggulir jauh tanpa menghabiskan waktu platform lain
        jobs = sorted(jobs, key=lambda j: j.get("platform") != "tiktok")
        # selain TikTok, platform bergiliran (Threads, Facebook, X, Threads, ...) supaya bila waktu habis setiap platform tetap kebagian, bukan satu platform menghabiskan semuanya
        first_other = next((i for i, j in enumerate(jobs) if j.get("platform") != "tiktok"), len(jobs))
        groups: dict[str, list] = {}
        for j in jobs[first_other:]:
            groups.setdefault(str(j.get("platform")), []).append(j)
        mixed = [g[i] for i in range(max((len(g) for g in groups.values()), default=0)) for g in groups.values() if i < len(g)]
        jobs = jobs[:first_other] + mixed
        tiktok_jobs = sum(j.get("platform") == "tiktok" for j in jobs)
        tiktok_budget = (deadline - time.time()) * (1.0 if tiktok_jobs == len(jobs) else 0.55)
        for idx, j in enumerate(jobs):
            pf, term, jid = j.get("platform"), str(j.get("term") or ""), j.get("id")
            base = {"id": jid, "platform": pf, "term": term, "items": []}
            if pf not in PLATFORMS or not term:
                emit(base | {"status": "error", "error": "platform/kata kunci tidak valid"}); continue
            if pf in dead:
                emit(base | {"status": dead[pf][0], "error": dead[pf][1]}); continue
            if time.time() > deadline:
                emit(base | {"status": "skipped_time", "error": "Batas waktu crawl tercapai"}); continue
            engine = tiktok_engine() if pf == "tiktok" else facebook_engine() if pf == "facebook" else None
            sess = os.path.join(sdir, f"{pf}.json")
            if not (engine.has_session(sdir) if engine else os.path.isfile(sess)):
                dead[pf] = ("session_missing", f"Berkas sesi {pf}.json belum ada di {sdir}")
                emit(base | {"status": "session_missing", "error": dead[pf][1]}); continue
            if not first:
                await asyncio.sleep(random.uniform(*DELAY_BETWEEN))
            first = False
            limit = int(j.get("limit") or 15)
            try:
                if engine and pf == "facebook":
                    left = max(1, sum(1 for k in jobs[idx:] if k.get("platform") != "tiktok"))
                    share = max(30.0, (deadline - time.time() - 10) / left)
                    fb = await browsers.facebook(engine)
                    st, items, err = await fb.search(term, limit, min(share, engine.num("FACEBOOK_SEARCH_SECONDS", 120, 20, 900)))
                elif engine:
                    tt = await browsers.tiktok(engine)
                    share = max(30.0, tiktok_budget / max(1, tiktok_jobs))
                    st, items, err = await tt.search(term, limit, min(share, engine.num("TIKTOK_SEARCH_SECONDS", 90, 20, 600)))
                else:
                    st, items, err = await search_one(await browsers.context(pf), pf, term, limit)
            except ModuleNotFoundError:
                raise
            except Exception as e:  # noqa: BLE001
                st, items, err = "error", [], f"{type(e).__name__}: {str(e)[:200]}"
            log(f"{pf} '{term}': {st}, {len(items)} item")
            if st in ("login_required", "blocked"):
                dead[pf] = (st, err)
            emit(base | {"status": st, "items": items, "error": err})
    finally:
        await browsers.close()
    return 0


async def login_playwright(platform: str, out: str) -> int:
    from playwright.async_api import async_playwright

    async with async_playwright() as p:
        browser = await launch(p, headless=False)
        ctx = await browser.new_context(locale="id-ID", viewport={"width": 1100, "height": 800}, user_agent=UA)
        page = await ctx.new_page()
        await page.goto(PLATFORMS[platform]["login"])
        print(f"\nBrowser terbuka. Login ke {platform} dengan AKUN KHUSUS crawling (bukan akun utama), selesaikan 2FA bila diminta.")
        input("Setelah halaman beranda terlihat, tekan Enter di sini… ")
        # Uji: buka halaman pencarian di sesi yang sama. Bila masih diminta login, sesi yang disimpan tidak akan berguna di server.
        await page.goto(PLATFORMS[platform]["search"].format(q=quote("indonesia")), wait_until="domcontentloaded", timeout=45000)
        await page.wait_for_timeout(5000)
        w = await wall_status(page, platform)
        if w:
            print(f"\nPERINGATAN: pencarian {platform} masih meminta login ({w}). Sesi BELUM valid. Selesaikan login sampai beranda/pencarian tampil, lalu jalankan ulang perintah ini.")
        else:
            print(f"\nUji pencarian {platform} lolos (tidak diminta login).")
        await ctx.storage_state(path=out)
        await browser.close()
    try:
        os.chmod(out, 0o600)
    except OSError:
        pass
    print(f"Sesi tersimpan: {out}\nUnggah ke server di data/social_session/{platform}.json lalu: chmod 600 data/social_session/{platform}.json")
    return 0


LOGIN_TEST_TIMEOUT = 45000


def find_chrome(explicit: str = "") -> str | None:
    """Google Chrome asli di komputer ini (Windows/macOS/Linux): --chrome-path, COMMENTS_CHROME_PATH, lalu lokasi umum. None bila tidak ada."""
    cands = [explicit, os.environ.get("COMMENTS_CHROME_PATH", "")]
    if sys.platform == "win32":
        for env in ("PROGRAMFILES", "PROGRAMFILES(X86)", "LOCALAPPDATA"):
            if os.environ.get(env):
                cands.append(os.path.join(os.environ[env], "Google", "Chrome", "Application", "chrome.exe"))
    elif sys.platform == "darwin":
        cands.append("/Applications/Google Chrome.app/Contents/MacOS/Google Chrome")
    else:
        cands += [shutil.which(n) or "" for n in ("google-chrome", "google-chrome-stable", "chromium", "chromium-browser")]
    return next((c for c in cands if c and os.path.isfile(c)), None)


async def login_chrome(platform: str, out: str, chrome_path: str = "", port: int = 9222) -> int:
    """Login memakai Google Chrome ASLI yang dibuka biasa (tanpa bendera otomatis; profil terpisah di ./social_login_profile/<platform>), lalu sesi diambil lewat CDP.
    Jauh lebih jarang dibatasi platform daripada Chromium bawaan Playwright. Kembalikan 4 bila Chrome tidak ditemukan."""
    from playwright.async_api import async_playwright

    exe = find_chrome(chrome_path)
    if not exe:
        return 4
    profile = os.path.abspath(os.path.join("social_login_profile", platform))
    os.makedirs(profile, exist_ok=True)
    proc = subprocess.Popen([exe, f"--remote-debugging-port={port}", f"--user-data-dir={profile}", "--no-first-run", "--no-default-browser-check", PLATFORMS[platform]["login"]],
                            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        for _ in range(60):
            try:
                urllib.request.urlopen(f"http://127.0.0.1:{port}/json/version", timeout=1).read()
                break
            except Exception:  # noqa: BLE001
                if proc.poll() is not None:
                    print("Chrome tertutup sebelum siap. Tutup semua jendela Chrome lain yang memakai profil yang sama, lalu ulangi.")
                    return 5
                await asyncio.sleep(0.5)
        else:
            print(f"Chrome tidak merespons di port {port}. Ulangi, atau pakai --port lain.")
            return 5
        print(f"\nChrome asli terbuka (profil terpisah). Login ke {platform} dengan AKUN KHUSUS crawling di jendela itu, selesaikan verifikasi/2FA bila diminta.")
        print("Jangan menutup Chrome sampai selesai.")
        async with async_playwright() as p:
            browser = await p.chromium.connect_over_cdp(f"http://127.0.0.1:{port}")
            ctx = browser.contexts[0] if browser.contexts else await browser.new_context()
            input("Setelah beranda terlihat, tekan Enter di sini… ")
            page = await ctx.new_page()
            try:
                await page.goto(PLATFORMS[platform]["search"].format(q=quote("indonesia")), wait_until="domcontentloaded", timeout=LOGIN_TEST_TIMEOUT)
                await page.wait_for_timeout(min(5000, LOGIN_TEST_TIMEOUT))
                w = await wall_status(page, platform)
                print(f"\nPERINGATAN: pencarian {platform} masih meminta login ({w}). Sesi BELUM valid. Selesaikan login, lalu jalankan ulang perintah ini." if w else f"\nUji pencarian {platform} lolos (tidak diminta login).")
            except Exception as e:  # noqa: BLE001
                print(f"\nUji pencarian {platform} tidak bisa dijalankan ({type(e).__name__}); sesi tetap disimpan, periksa manual.")
            await ctx.storage_state(path=out)
            await browser.close()
    finally:
        try:
            proc.terminate()
        except Exception:  # noqa: BLE001
            pass
    try:
        os.chmod(out, 0o600)
    except OSError:
        pass
    print(f"Sesi tersimpan: {out}\nUnggah ke server di data/social_session/{platform}.json lalu: chmod 600 data/social_session/{platform}.json")
    return 0


async def login(platform: str, out: str, chrome_path: str = "", use_chrome: bool = True, port: int = 9222) -> int:
    """Login: Chrome asli bila ada (disarankan), selain itu Chromium Playwright (lebih sering dibatasi platform)."""
    if use_chrome:
        rc = await login_chrome(platform, out, chrome_path, port)
        if rc != 4:
            return rc
        print("Google Chrome tidak ditemukan; memakai Chromium bawaan Playwright (lebih sering dibatasi). Beri lokasinya dengan --chrome-path bila Chrome terpasang di tempat lain.")
    return await login_playwright(platform, out)



async def probe(platform: str, term: str, sdir: str) -> int:
    """Satu pencarian nyata: cetak hasil ekstraksi, simpan tangkapan layar + kerangka halaman (tanpa isi) ke SOCIAL_CRAWL_DEBUG_DIR atau ./social_debug."""
    global PROBE
    from playwright.async_api import async_playwright

    PROBE = True
    engine = tiktok_engine() if platform == "tiktok" else None
    sess = os.path.join(sdir, f"{platform}.json")
    if not (engine.has_session(sdir) if engine else os.path.isfile(sess)):
        print(f"Sesi {platform} belum ada: {sess}")
        return 1
    if engine:
        browsers = Browsers(sdir, time.time() + 400)
        try:
            st, items, err = await (await browsers.tiktok(engine)).search(term, engine.num("TIKTOK_SEARCH_LIMIT", 200, 15, 1000))
        finally:
            await browsers.close()
    else:
        async with async_playwright() as p:
            browser = await launch(p)
            ctx = await browser.new_context(storage_state=sess, locale="id-ID", timezone_id="Asia/Jakarta", viewport={"width": 1280, "height": 900}, user_agent=UA)
            st, items, err = await search_one(ctx, platform, term, 15)
            await browser.close()
    print(f"status={st} item={len(items)} {err}")
    for it in items[:15]:
        print(" -", it["url"], "|", it["published_at"] or "(tanpa waktu)", "|", it["text"][:80])
    if items:
        print("akun berbeda pada hasil:", len({i["account"] for i in items}), "dari", len(items), "item")
    return 0


async def probe_post(url: str, sdir: str) -> int:
    global PROBE
    PROBE = True
    pf = comment_platform_of(url)
    if pf is None:
        print("Tautan harus postingan Threads, Facebook, TikTok, atau X")
        return 1
    engine = tiktok_engine() if pf == "tiktok" else None
    if pf == "tiktok" and engine is None and (why := tiktok_comments_blocked()):
        print(why)
        return 1
    sess = os.path.join(sdir, f"{pf}.json")
    if not (engine.has_session(sdir) if engine else os.path.isfile(sess)):
        print(f"Sesi {pf} belum ada: {sess}")
        return 1
    browsers = Browsers(sdir, time.time() + 400)
    try:
        if engine:
            res = await (await browsers.tiktok(engine)).comments(url)
        else:
            res = await {"threads": threads_post_comments, "facebook": facebook_post_comments, "tiktok": tiktok_post_comments, "x": x_post_comments}[pf](await browsers.context(pf), url)
        st, cms, err = res[:3]
    finally:
        await browsers.close()
    print(f"status={st} komentar={len(cms)} {err}" + (f" statistik={res[3]}" if len(res) > 3 else ""))
    for c in cms[:6]:
        print(" -", c["username"], "|", c["text"][:80])
    return 0


async def check(sdir: str) -> int:
    from playwright.async_api import async_playwright

    async with async_playwright() as p:
        b = await launch(p)
        print("Playwright + Chromium OK, versi", b.version)
        await b.close()
    for pf in PLATFORMS:
        f = os.path.join(sdir, f"{pf}.json")
        if os.path.isfile(f):
            age = (time.time() - os.path.getmtime(f)) / 86400
            print(f"  sesi {pf}: ada ({age:.0f} hari lalu dibuat)")
        else:
            print(f"  sesi {pf}: belum ada ({f})")
    engine = tiktok_engine()
    if engine:
        engine.check(sdir)
    else:
        print("TikTok: memakai mesin Playwright (Pydoll tidak aktif)")
    return 0


def main() -> int:
    ap = argparse.ArgumentParser(description="Crawler Threads, Facebook, TikTok & X tanpa API (tidak resmi)")
    ap.add_argument("--check", action="store_true")
    ap.add_argument("--session-dir", default=os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "data", "social_session"))
    ap.add_argument("--login", choices=list(PLATFORMS))
    ap.add_argument("--out", default="")
    ap.add_argument("--chrome-path", default="", help="lokasi chrome.exe / Google Chrome bila tidak terdeteksi otomatis (untuk --login)")
    ap.add_argument("--no-chrome", action="store_true", help="--login: pakai Chromium bawaan Playwright, bukan Chrome asli")
    ap.add_argument("--port", type=int, default=9222, help="--login: port debug Chrome")
    ap.add_argument("--probe", choices=list(PLATFORMS), help="uji satu pencarian nyata + simpan kerangka halaman (dengan --term)")
    ap.add_argument("--term", default="")
    ap.add_argument("--comments", action="store_true", help="mode komentar Threads/Facebook/TikTok/X: stdin [{id,url}], keluaran satu baris JSON per postingan")
    ap.add_argument("--probe-post", default="", help="uji satu postingan Threads/Facebook/TikTok/X: cetak komentar terbaca + simpan kerangka halaman")
    a = ap.parse_args()
    try:
        if a.comments:
            return main_comments(a.session_dir, json.loads(sys.stdin.read() or "[]"))
        if a.probe_post or a.probe:
            turn = take_turn("uji manual (--probe)", 600, protocol=False)
            if turn is None:
                print(QUEUE_TIMEOUT_MSG)
                return 1
            try:
                return asyncio.run(probe_post(a.probe_post, a.session_dir) if a.probe_post else probe(a.probe, a.term or "Kemenperin", a.session_dir))
            finally:
                if turn:
                    turn.release()
        if a.login:
            return asyncio.run(login(a.login, a.out or f"{a.login}.json", a.chrome_path, not a.no_chrome, a.port))
        if a.check:
            return asyncio.run(check(a.session_dir))
        cfg = json.loads(sys.stdin.read() or "{}")
        return main_search(cfg)
    except ModuleNotFoundError as e:
        log("Playwright belum terpasang:", e, "\nJalankan: pip install -r tools/requirements.txt && python3 -m playwright install chromium")
        return 3
    except Exception as e:  # noqa: BLE001
        log(f"{type(e).__name__}: {e}")
        return 2


if __name__ == "__main__":
    sys.exit(main())
