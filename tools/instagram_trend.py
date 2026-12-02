#!/usr/bin/env python3
"""
Trend test Instagram — versi VPS (hasil konversi notebook Google Colab "Trend Test Instagram").

Alur sama dengan notebook, tanpa Colab (%pip, getpass, display, pandas):
  me/accounts -> akun Instagram profesional -> ig_hashtag_search (ID hashtag) -> {hashtag-id}/recent_media
Ditambah: token dari .env / environment, ID akun otomatis, cache ID hashtag, filter periode, keluaran CSV + JSON.

Pasang:     pip install -r requirements.txt
Isi .env:   INSTAGRAM_ACCESS_TOKEN=EAAfAbk1LjjQBSZBcjGQxCqhNL4fxJ3nu24o8ZCzcslYhjWKUmiZBNjU7IPrbrCdkNVtYl5Iy2P4kdVbRZBX7XZBvTvZCSByjk213W7cQNX3WicAKuGw2FwewoPRajiptiC4cQOQc3dIbgPiZB5nHxEIlHNOLa1eI34nFGDVGaqWf1JbEwUiTxt020b6PKjfKtCo            (wajib)
            INSTAGRAM_ACCOUNT_ID=28259451040401552         (opsional; kosong/salah = dicari otomatis lewat me/accounts)
            INSTAGRAM_GRAPH_VERSION=v23.0         (opsional)

Contoh:
  python instagram_trend.py --check
  python instagram_trend.py -t jakarta surabaya
  python instagram_trend.py -t banjir -k "harga beras" --since 2026-11-02 --until 2026-11-03 --limit 300 --out hasil

Batasan Meta (bukan batasan skrip ini):
  * recent_media HANYA memuat postingan publik 24 jam terakhir, jadi --since/--until yang lebih lama dari itu tidak akan menghasilkan data.
  * Maksimal 30 hashtag unik per akun per 7 hari (ID hashtag di-cache di ig_hashtag_cache.json agar pencarian ulang tidak menghabiskan jatah).
  * Tidak ada pencarian teks bebas: kata kunci (-k) diubah menjadi hashtag gabungan ("harga beras" -> #hargaberas).
"""
from __future__ import annotations

import argparse
import csv
import getpass
import json
import os
import re
import sys
import time
from datetime import datetime, timedelta, timezone
from pathlib import Path

import httpx

try:
    from dotenv import load_dotenv
except ImportError:  # python-dotenv opsional bila variabel sudah ada di environment
    load_dotenv = None

WIB = timezone(timedelta(hours=7))
FIELDS = "id,caption,media_type,permalink,timestamp,like_count,comments_count"
CACHE_FILE = Path(__file__).with_name("ig_hashtag_cache.json")
TAG_QUOTA = 30  # hashtag unik per akun per 7 hari
RATE_CODES = {4, 17, 32, 613}  # kode error Graph API untuk pembatasan laju


class InstagramError(RuntimeError):
    def __init__(self, message: str, code: int = 0, status: int = 0):
        super().__init__(message)
        self.code, self.status = code, status


# --------------------------------------------------------------------------- konfigurasi
def load_config() -> dict:
    here = Path(__file__).resolve()
    if load_dotenv:
        for env in (Path.cwd() / ".env", here.parent / ".env", here.parent.parent / ".env"):
            if env.is_file():
                load_dotenv(env)
                break
    token = os.environ.get("INSTAGRAM_ACCESS_TOKEN", "").strip()
    if not token and sys.stdin.isatty():
        token = getpass.getpass("Masukkan Instagram Graph API access token: ").strip()
    if not token:
        sys.exit("INSTAGRAM_ACCESS_TOKEN belum diisi (.env atau environment).")
    return {
        "token": token,
        "account_id": os.environ.get("INSTAGRAM_ACCOUNT_ID", "").strip(),
        "base": "https://graph.facebook.com/" + (os.environ.get("INSTAGRAM_GRAPH_VERSION", "").strip() or "v23.0"),
    }


# --------------------------------------------------------------------------- panggilan API
class Graph:
    def __init__(self, cfg: dict, client: httpx.Client | None = None):
        self.cfg = cfg
        self.client = client or httpx.Client(timeout=60)

    def call(self, url: str, params: dict | None = None, retries: int = 3) -> dict:
        """GET ke Graph API. Mengulang bila terkena pembatasan laju; melempar InstagramError berisi pesan Meta."""
        for attempt in range(retries + 1):
            try:
                r = self.client.get(url, params=params)
            except httpx.HTTPError as e:
                if attempt == retries:
                    raise InstagramError(f"koneksi gagal: {e}") from e
                time.sleep(2 * (attempt + 1))
                continue
            try:
                data = r.json()
            except ValueError:
                data = {}
            err = data.get("error") if isinstance(data, dict) else None
            if r.status_code == 200 and not err:
                return data
            code = int((err or {}).get("code") or 0)
            if code in RATE_CODES and attempt < retries:
                time.sleep(30 * (attempt + 1))
                continue
            msg = (err or {}).get("message") or r.text[:200] or "respons tidak valid"
            raise InstagramError(f"{msg} (HTTP {r.status_code}, kode {code})", code, r.status_code)
        raise InstagramError("gagal setelah beberapa percobaan")

    def get(self, path: str, **params) -> dict:
        return self.call(f"{self.cfg['base']}{path}", {**params, "access_token": self.cfg["token"]})


def discover_account(g: Graph) -> str:
    """Akun Instagram profesional pertama yang terhubung ke Halaman Facebook pada token ini (sel 3 notebook)."""
    for page in g.get("/me/accounts", fields="id,name,instagram_business_account").get("data", []):
        acc = (page.get("instagram_business_account") or {}).get("id")
        if acc:
            print(f"Halaman: {page.get('name')} (ID {page.get('id')}) -> akun Instagram {acc}")
            return str(acc)
    raise InstagramError("Tidak ada akun Instagram profesional yang terhubung ke Halaman Facebook pada token ini.")


def resolve_account(g: Graph) -> str:
    """Pakai INSTAGRAM_ACCOUNT_ID bila valid. Bila ditolak Meta (mis. berisi ID Halaman Facebook, bukan ID akun Instagram), cari otomatis."""
    acc = g.cfg["account_id"]
    if acc:
        try:
            info = g.get(f"/{acc}", fields="id,username")
            print(f"Akun Instagram: @{info.get('username')} (ID {info.get('id', acc)})")
            return str(info.get("id", acc))
        except InstagramError as e:
            if e.code == 190:
                raise
            print(f"! INSTAGRAM_ACCOUNT_ID {acc} ditolak Meta ({e}); mencari otomatis lewat me/accounts ...")
    acc = discover_account(g)
    print(f"  Sebaiknya isi INSTAGRAM_ACCOUNT_ID={acc} di .env")
    return acc


# --------------------------------------------------------------------------- hashtag
def clean_tag(text: str) -> str:
    """Hashtag tanpa # dan spasi, huruf kecil (huruf, angka, garis bawah)."""
    return re.sub(r"[^\w]+", "", text.lower(), flags=re.UNICODE)


def load_cache() -> dict:
    try:
        return json.loads(CACHE_FILE.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {}


def save_cache(cache: dict) -> None:
    CACHE_FILE.write_text(json.dumps(cache, indent=2, ensure_ascii=False), encoding="utf-8")


def quota_used(cache: dict) -> int:
    cut = time.time() - 7 * 86400
    return sum(1 for v in cache.values() if v.get("t", 0) >= cut)


def hashtag_id(g: Graph, acc: str, tag: str, cache: dict) -> str | None:
    """ID hashtag (sel 6 notebook), di-cache supaya pencarian ulang tidak memakai jatah 30 hashtag / 7 hari."""
    if tag in cache:
        return cache[tag]["id"]
    if quota_used(cache) >= TAG_QUOTA:
        raise InstagramError(f"kuota {TAG_QUOTA} hashtag unik / 7 hari habis; hashtag baru akan ditolak Meta")
    data = g.get("/ig_hashtag_search", user_id=acc, q=tag).get("data", [])
    if not data:
        return None
    cache[tag] = {"id": str(data[0]["id"]), "t": time.time()}
    save_cache(cache)
    return cache[tag]["id"]


# --------------------------------------------------------------------------- postingan
def parse_ts(value: str | None) -> datetime | None:
    if not value:
        return None
    try:  # Meta memakai format +0000 tanpa titik dua
        return datetime.strptime(value, "%Y-%m-%dT%H:%M:%S%z")
    except ValueError:
        try:
            return datetime.fromisoformat(value.replace("Z", "+00:00"))
        except ValueError:
            return None


def recent_media(g: Graph, acc: str, hid: str, limit: int, page_size: int,
                 since: datetime | None, until: datetime | None) -> tuple[list[dict], dict]:
    """recent_media (sel 7 notebook) dengan paging + filter periode. Urutan dari terbaru, jadi paging berhenti begitu lebih tua dari --since."""
    posts: list[dict] = []
    seen: set[str] = set()
    stat = {"raw": 0, "outside": 0}
    url = f"{g.cfg['base']}/{hid}/recent_media"
    params: dict | None = {"user_id": acc, "fields": FIELDS, "limit": min(page_size, limit), "access_token": g.cfg["token"]}
    while url and len(posts) < limit:
        payload = g.call(url, params)
        params = None  # paging.next sudah memuat semua parameter
        data = payload.get("data", [])
        stop = False
        for post in data:
            pid = str(post.get("id", ""))
            if not pid or pid in seen:
                continue
            seen.add(pid)
            stat["raw"] += 1
            ts = parse_ts(post.get("timestamp"))
            if ts and since and ts < since:
                stat["outside"] += 1
                stop = True
                continue
            if ts and until and ts > until:
                stat["outside"] += 1
                continue
            posts.append(post)
            if len(posts) >= limit:
                break
        if not data or stop:
            break
        url = payload.get("paging", {}).get("next")
        if url:
            time.sleep(0.3)
    return posts, stat


def to_rows(tag: str, posts: list[dict]) -> list[dict]:
    rows = []
    for p in posts:
        likes = int(p.get("like_count") or 0)
        comments = int(p.get("comments_count") or 0)
        ts = parse_ts(p.get("timestamp"))
        rows.append({
            "hashtag": tag,
            "timestamp": ts.astimezone(WIB).strftime("%Y-%m-%d %H:%M:%S") if ts else "",
            "like_count": likes,
            "comments_count": comments,
            "engagement": likes + comments,
            "media_type": p.get("media_type", ""),
            "caption": re.sub(r"\s+", " ", p.get("caption") or "").strip(),
            "permalink": p.get("permalink", ""),
            "id": p.get("id", ""),
        })
    rows.sort(key=lambda r: r["engagement"], reverse=True)
    for i, r in enumerate(rows, 1):
        r["rank"] = i
    return rows


# --------------------------------------------------------------------------- utama
def day_bounds(since: str | None, until: str | None) -> tuple[datetime | None, datetime | None]:
    """--since/--until (YYYY-MM-DD, hari kalender WIB) -> batas waktu."""
    def d(v: str) -> datetime:
        try:
            return datetime.strptime(v, "%Y-%m-%d").replace(tzinfo=WIB)
        except ValueError:
            sys.exit(f"Format tanggal harus YYYY-MM-DD: {v}")
    s = d(since) if since else None
    u = d(until).replace(hour=23, minute=59, second=59) if until else None
    if s and u and s > u:
        sys.exit("--since tidak boleh setelah --until")
    return s, u


def write_outputs(rows: list[dict], out: str) -> None:
    cols = ["rank", "hashtag", "timestamp", "like_count", "comments_count", "engagement", "media_type", "caption", "permalink", "id"]
    with open(f"{out}.csv", "w", newline="", encoding="utf-8-sig") as f:
        w = csv.DictWriter(f, fieldnames=cols)
        w.writeheader()
        w.writerows({c: r.get(c, "") for c in cols} for r in rows)
    Path(f"{out}.json").write_text(json.dumps(rows, indent=2, ensure_ascii=False), encoding="utf-8")
    print(f"\nTersimpan: {out}.csv dan {out}.json ({len(rows)} postingan)")


def run(args: argparse.Namespace, client: httpx.Client | None = None) -> int:
    cfg = load_config()
    g = Graph(cfg, client)
    try:
        acc = resolve_account(g)
        if args.check:
            cache = load_cache()
            print(f"Kuota hashtag terpakai (7 hari): {quota_used(cache)}/{TAG_QUOTA}")
            return 0
        tags = [clean_tag(t) for t in args.hashtag]
        for kw in args.keyword:  # Instagram tidak punya pencarian teks bebas: kata kunci -> hashtag gabungan
            if len(kw.split()) <= 3:
                tags.append(clean_tag(kw))
            else:
                print(f"! Kata kunci '{kw}' terlalu panjang untuk dijadikan hashtag (maks. 3 kata), dilewati")
        tags = list(dict.fromkeys(t for t in tags if t))
        if not tags:
            print("Isi minimal satu --hashtag atau --keyword.")
            return 2
        since, until = day_bounds(args.since, args.until)
        if since and until and until < datetime.now(WIB) - timedelta(hours=24):
            print("! Periode berakhir lebih dari 24 jam lalu: recent_media Meta hanya memuat 24 jam terakhir, hasil kemungkinan kosong.")
        cache = load_cache()
        print(f"Kuota hashtag terpakai (7 hari): {quota_used(cache)}/{TAG_QUOTA}")
        all_rows: list[dict] = []
        failed = 0
        for tag in tags:
            print("\n" + "=" * 60 + f"\nMengumpulkan postingan terbaru #{tag}\n" + "=" * 60)
            try:
                hid = hashtag_id(g, acc, tag, cache)
                if hid is None:
                    print(f"Hashtag #{tag} tidak ditemukan")
                    continue
                posts, stat = recent_media(g, acc, hid, args.limit, args.page_size, since, until)
            except InstagramError as e:
                if e.code == 190:
                    print("Token tidak valid/kedaluwarsa (kode 190). Buat access token baru.")
                    return 1
                failed += 1
                print(f"Gagal #{tag}: {e}")
                continue
            rows = to_rows(tag, posts)
            all_rows.extend(rows)
            note = f", {stat['outside']} di luar periode" if stat["outside"] else ""
            print(f"#{tag}: {stat['raw']} postingan diambil{note} -> {len(rows)} dipakai")
            for r in rows[: args.top]:
                print(f"  {r['rank']:>3}. {r['timestamp']}  suka {r['like_count']:>6}  komentar {r['comments_count']:>5}  {r['caption'][:70]}")
        if failed == len(tags):
            print("Semua hashtag gagal (cek token / izin instagram_basic & Instagram Public Content Access).")
            return 1
        print(f"\nTotal: {len(all_rows)} postingan dari {len(tags)} hashtag")
        if args.out and all_rows:
            write_outputs(all_rows, args.out)
        return 0
    except InstagramError as e:
        print(f"Instagram API: {e}")
        return 1


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description="Trend test Instagram (hashtag / kata kunci) lewat Instagram Graph API.")
    ap.add_argument("-t", "--hashtag", nargs="*", default=[], help="hashtag tanpa # (boleh banyak)")
    ap.add_argument("-k", "--keyword", nargs="*", default=[], help='kata kunci (maks. 3 kata), dijadikan hashtag gabungan, mis. "harga beras"')
    ap.add_argument("--since", help="mulai tanggal YYYY-MM-DD (WIB)")
    ap.add_argument("--until", help="sampai tanggal YYYY-MM-DD (WIB)")
    ap.add_argument("--limit", type=int, default=1000, help="maks. postingan per hashtag (default 1000)")
    ap.add_argument("--page-size", type=int, default=50, help="postingan per halaman API, maks. 50 (default 50)")
    ap.add_argument("--top", type=int, default=20, help="jumlah teratas yang dicetak per hashtag (default 20)")
    ap.add_argument("--out", help="awalan nama file keluaran (membuat <out>.csv dan <out>.json)")
    ap.add_argument("--check", action="store_true", help="hanya cek token & akun Instagram, tanpa mengambil postingan")
    args = ap.parse_args(argv)
    args.page_size = max(1, min(args.page_size, 50))
    return run(args)


if __name__ == "__main__":
    sys.exit(main())
