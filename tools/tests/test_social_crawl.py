#!/usr/bin/env python3
"""Tes tools/social_crawl.py: fungsi murni + alur browser pada HALAMAN TIRUAN Threads/Facebook (request diintersep, tanpa internet).
Catatan: yang diuji adalah logika crawler terhadap DOM TIRUAN rancangan sendiri; DOM asli Threads/Facebook belum bisa diuji dari sini.
Jalankan: python3 tools/tests/test_social_crawl.py"""
import asyncio, os, sys, io, json, tempfile, contextlib
sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))
import social_crawl as sc

fail = 0
def t(name, ok, d=""):
    global fail
    print(("  PASS " if ok else "  FAIL ") + name + ("" if ok else f"  -> {d}"))
    fail += 0 if ok else 1

print("[Fungsi murni]")
t("clean_lines membuang akun, waktu, hitungan, tombol", sc.clean_lines(["budi", "2j", "Menperin Sarmuji dukung industri nasional", "12", "Balas", "Kirim ulang", "3 balasan", "Lihat 4 balasan"], "budi") == "Menperin Sarmuji dukung industri nasional")
t("clean_lines mempertahankan @mention dan angka di dalam kalimat", sc.clean_lines(["Terima kasih @menperin, 100 pabrik baru"], "x") == "Terima kasih @menperin, 100 pabrik baru")
t("clean_lines tanpa duplikat baris", sc.clean_lines(["Sama saja teksnya", "sama saja teksnya"]) == "Sama saja teksnya")
t("canon threads: hanya jalur", sc.canon_url("https://www.threads.com/@budi/post/ABC_1?xmt=zzz&slof=1", "threads") == "https://www.threads.net/@budi/post/ABC_1")
t("canon facebook: pelacak dibuang", sc.canon_url("https://web.facebook.com/Page/posts/pfbid0abc?__cft__[0]=x&__tn__=%2CO", "facebook") == "https://www.facebook.com/Page/posts/pfbid0abc")
t("canon facebook: story.php menyimpan story_fbid & id saja", sc.canon_url("https://www.facebook.com/story.php?story_fbid=123&id=456&__cft__=x&ref=y", "facebook") == "https://www.facebook.com/story.php?story_fbid=123&id=456")
t("valid threads", sc.valid_post_url("https://www.threads.net/@budi/post/ABC_1", "threads") and not sc.valid_post_url("https://www.threads.net/@budi", "threads") and not sc.valid_post_url("https://evil.com/@budi/post/ABC", "threads") and not sc.valid_post_url("http://www.threads.net/@b/post/A", "threads"))
t("valid facebook", all(sc.valid_post_url(u, "facebook") for u in ["https://www.facebook.com/P/posts/pfbid1", "https://www.facebook.com/reel/123", "https://www.facebook.com/share/p/abc", "https://www.facebook.com/story.php?story_fbid=1&id=2", "https://www.facebook.com/groups/9/posts/8"]) and not sc.valid_post_url("https://www.facebook.com/P", "facebook") and not sc.valid_post_url("https://www.facebook.com.evil.com/P/posts/1", "facebook"))
r = sc.items_from_raw([{"path": "/@a/post/X1", "account": "a", "published": "2026-11-16T03:00:00Z", "lines": ["a", "1j", "teks postingan pertama yang cukup panjang"]}, {"path": "/@a/post/X1", "account": "a", "lines": ["teks duplikat url yang sama panjang"]}, {"path": "/@b/post/X2", "account": "b", "lines": ["b", "pendek"]}], "threads", 10)
t("items_from_raw: duplikat URL & teks terlalu pendek dibuang", len(r) == 1 and r[0]["url"] == "https://www.threads.net/@a/post/X1" and r[0]["published_at"] == "2026-11-16T03:00:00Z" and r[0]["account"] == "a", str(r))

_n = 1700000000.0
t("guess_published: 3 j = 3 jam, 2 h = 2 hari, Kemarin, tanggal mutlak diabaikan", sc.guess_published(["Page A", "3 j"], _n) == "2023-11-14T19:13:20Z" and sc.guess_published(["x", "2 h"], _n) == "2023-11-12T22:13:20Z" and sc.guess_published(["Kemarin"], _n) == "2023-11-13T22:13:20Z" and sc.guess_published(["5 November"], _n) == "2023-11-05T05:00:00Z")
t("guess_published: tanggal mutlak id/en, jam WIB, tahun lampau bila di masa depan, baris isi tidak dibaca", sc.guess_published(["31 Oktober pada 09.14"], _n) == "2023-10-31T02:14:00Z" and sc.guess_published(["7 Oktobe\u2039"], _n) is None and sc.guess_published(["31 Desember"], _n) == "2022-12-31T05:00:00Z" and sc.guess_published(["October 31 at 9:14 PM"], _n) == "2023-10-31T14:14:00Z" and sc.guess_published(["Page A", "17 Agustus kita rayakan"], _n) is None and sc.guess_published(["5 Nov 2025"], _n) == "2025-11-05T05:00:00Z", str([sc.guess_published(["31 Oktober pada 09.14"], _n), sc.guess_published(["31 Desember"], _n), sc.guess_published(["October 31 at 9:14 PM"], _n)]))
t("guess_published: baris waktu di dalam kartu (tanpa tautan teks) terbaca; kalimat isi berawalan tanggal tidak", sc.guess_published(["", "Kementerian Perindustrian RI", "31 Oktober pada 09.1\u2039", "Menjelang akhir tahun"], _n) == "2023-10-31T05:00:00Z" and sc.guess_published(["", "Aim Subang", "Menperin kunjungi pabrik", "17 Agustus kita rayakan bersama seluruh rakyat Indonesia di seluruh negeri"], _n) is None, str(sc.guess_published(["", "Kementerian", "31 Oktober pada 09.1\u2039"], _n)))
t("tanggal dari tooltip: hari + tahun + 'pukul'; relatif dengan sisa pemisah ('2 hari ·')", sc.guess_published(["Kamis, 31 Oktober 2026 pukul 09.14"], _n) == "2026-10-31T02:14:00Z" and sc.guess_published(["", "2 hari ·"], _n) == "2023-11-12T22:13:20Z" and sc.guess_published(["", "Kemarin pukul 09.14"], _n) == "2023-11-13T22:13:20Z")
print("[Alur browser pada halaman tiruan]")
THREADS = """<html><body><div id=feed>
<div><div><a href="/@budi">budi</a><a href="/@budi/post/AAA111"><time datetime="2026-11-16T03:00:00.000Z">2j</time></a></div><div><span>Menperin Sarmuji dukung industri nasional tumbuh</span></div><div><span>12</span><span>Balas</span><span>Kirim ulang</span></div></div>
<div><div><a href="/@siti">siti</a><a href="/@siti/post/BBB222"><time datetime="2026-11-16T04:00:00.000Z">1j</time></a></div><div><span>Harga bahan baku naik, semoga Kemenperin turun tangan</span></div></div>
<div><div><a href="/@x">x</a><a href="/@x/post/CCC333"><time datetime="2026-11-16T05:00:00.000Z">5m</time></a></div><div><span>ok</span></div></div>
</div></body></html>"""
FACEBOOK = """<html><body>
<div role="article"><h3><a href="/PageA">Page A</a></h3><a href="/PageA/posts/pfbid0aaa?__cft__[0]=zz">3 jam</a><div data-ad-preview="message">Sarmuji resmikan pabrik baru di Cikarang hari ini</div></div>
<div role="article"><h3><a href="/PageB">Page B</a></h3><a href="/PageB/posts/pfbid0bbb">1 hari</a><div data-ad-preview="message">Kemenperin buka lowongan magang industri</div></div>
<div role="article"><h3><a href="/PageC">Page C</a></h3><a href="/PageC">profil saja</a><div>tidak ada tautan postingan</div></div>
</body></html>"""
FB_PLAIN = """<html><body>
<div role="navigation"><div>Hasil pencarian</div><div>Filter</div><div>Semua</div><div>Orang</div></div>
<div role="main"><div>
 <div><div><div><span><a href="/kemenperin.ri">Kementerian Perindustrian RI</a></span><span><a href="/kemenperin.ri/posts/pfbid0AAA1111111?__cft__[0]=zz&__tn__=%2CO">31 Oktober pada 09.14</a></span></div>
   <div><div>Menjelang akhir tahun, masih ada hal seputar regulasi industri yang ingin Sobat konsultasikan?</div><div>Lihat selengkapnya</div></div>
   <div><a href="/kemenperin.ri/posts/pfbid0AAA1111111">1 komentar</a><span>8</span><span>Suka</span><span>Komentari</span></div></div></div>
 <div><div><div><span><a href="/IndustryMadeInIndonesia">Industry Made in Indonesia</a></span><a href="#">Ikuti</a><span><a href="/IndustryMadeInIndonesia/posts/pfbid0BBB2222222">7 Oktober<span style="display:none">xx9</span></a></span></div>
   <div>Menperin Sarmuji Tekankan Penguatan Industri Permesinan Dalam Negeri…</div><div><a href="/photo/?fbid=999999999&set=pcb.123456">foto</a></div>
   <div><span>Tulis komentar...</span></div></div></div>
 <div><div><div><span><a href="/AimSubang">Aim Subang</a></span><a href="/AimSubang/posts/pfbid0CCC3333333">2 hari</a></div>
   <div>Menperin Kunjungi Pabrik BYD Subang, Komitmen Serap Hingga 20.000 Tenaga Kerja…</div></div></div>
</div></div></body></html>"""
FB_ONE = """<html><body><div role="navigation">Filter Semua Orang Reels</div><div><div><div><a href="/Solo">Solo Page</a><a href="/Solo/posts/pfbid0DDD4444444">19 jam</a></div><div>Satu-satunya postingan di halaman hasil pencarian ini</div></div></div></body></html>"""
FB_FEED = """<html><body>
<div role="navigation"><div>Hasil pencarian</div><div>Filter</div></div>
<div role="main"><a href="/search/videos/?q=kemenperin&__rsidv2__=1">Video</a>
<div role="feed"><div><div>
 <div><div><div><a href="/kemenperin.ri">Kementerian Perindustrian RI</a><a class="ts" href="#">31 Oktober pada 09.14</a></div>
   <div>Menjelang akhir tahun, masih ada hal seputar regulasi industri yang ingin Sobat konsultasikan?</div><div>Lihat selengkapnya</div>
   <a href="/photo/?fbid=111111111&set=pcb.900000001&__cft__[0]=zz"><img src="data:,"></a>
   <div><span>8</span><span>1</span></div></div></div>
 <div><div><div><a href="/IndustryMadeInIndonesia">Industry Made in Indonesia</a><a href="#">Ikuti</a><a class="ts" href="#">7 Oktober</a></div>
   <div>Menperin Sarmuji Tekankan Penguatan Industri Permesinan Dalam Negeri…</div></div></div>
 <div><div><div><a href="/AimSubang">Aim Subang</a><a href="/photo/?fbid=222222222&set=pcb.900000002"><img src="data:,"></a><a href="/photo/?fbid=333333333&set=pcb.900000002"><img src="data:,"></a></div>
   <div>Menperin Kunjungi Pabrik BYD Subang, Komitmen Serap Hingga 20.000 Tenaga Kerja…</div><a href="#">2 hari</a></div></div>
 <div><div>Modul lain tanpa tautan postingan sama sekali</div></div>
</div></div></div></div>
<script>document.querySelectorAll("a.ts").forEach((a,i)=>a.addEventListener("mouseover",()=>{a.setAttribute("href", i==0 ? "/kemenperin.ri/posts/pfbid0EEE5555555?__cft__[0]=q" : "/IndustryMadeInIndonesia/posts/pfbid0FFF6666666")}))</script>
</body></html>"""
THREAD_PAGE = """<html><body><div id=feed>
<div><div><a href="/@penulis">penulis</a><a href="/@penulis/post/MAIN01"><time datetime="2026-11-16T03:00:00.000Z">3j</time></a></div><div><span>Postingan utama tentang industri nasional dan Menperin</span></div><div><span>25</span><span>Balas</span></div></div>
<div><div><a href="/@penulis">penulis</a><a href="/@penulis/post/CONT02"><time datetime="2026-11-16T03:01:00.000Z">3j</time></a></div><div><span>Lanjutan thread 2/2 dari penulis yang sama</span></div></div>
<div><div><a href="/@siti">siti</a><a href="/@siti/post/REP003"><time datetime="2026-11-16T04:00:00.000Z">2j</time></a></div><div><span>Setuju, semoga industri makin maju</span></div><div><span>3</span><span>Balas</span></div></div>
<div><div><a href="/@budi">budi</a><a href="/@budi/post/REP004"><time datetime="2026-11-16T05:00:00.000Z">1j</time></a></div><div><span>Harga bahan baku masih mahal, mohon perhatiannya</span></div></div>
<div><div><a href="/@x">x</a><a href="/@x/post/REP005"><time datetime="2026-11-16T05:30:00.000Z">30m</time></a></div><div><span>x</span></div></div>
</div></body></html>"""
FB_TIP = """<html><head><style>a.ts::after{content:"31 Oktober"}</style></head><body>
<div role="main"><div role="feed"><div><div>
 <div><div><a href="/kemenperin.ri">Kementerian Perindustrian RI</a><a class="ts" data-d="Kamis, 31 Oktober 2026 pukul 09.14" data-h="/kemenperin.ri/posts/pfbid0TIP1111111" href="#"></a></div><div>Postingan pertama tentang regulasi industri yang diminati banyak orang</div><div>Suka Komentari</div></div>
 <div><div><a href="/AimSubang">Aim Subang</a><a class="ts" data-d="Selasa, 7 Oktober 2026 pukul 08.00" data-h="/AimSubang/posts/pfbid0TIP2222222" href="#"></a></div><div>Postingan kedua soal pabrik baru di Subang yang menyerap tenaga kerja</div></div>
</div></div></div></div>
<script>document.querySelectorAll("a.ts").forEach(a=>a.addEventListener("mouseover",()=>{a.setAttribute("href",a.dataset.h);document.querySelectorAll("[role=tooltip]").forEach(x=>x.remove());const d=document.createElement("div");d.setAttribute("role","tooltip");d.textContent=a.dataset.d;document.body.appendChild(d)}))</script></body></html>"""
THREADS_CNT = """<html><body><div id=feed>
<div><div><a href="/@a">a</a><a href="/@a/post/CNT001"><time datetime="2026-11-16T03:00:00.000Z">2j</time></a></div><div><span>Menperin Sarmuji dukung industri nasional tumbuh pesat</span></div>
 <div><div role="button"><svg aria-label="Suka"></svg><span>1,2 rb</span></div><div role="button"><svg aria-label="Balas"></svg><span>7</span></div><div role="button"><svg aria-label="Posting ulang"></svg><span>3</span></div></div></div>
<div><div><a href="/@b">b</a><a href="/@b/post/CNT002"><time datetime="2026-11-16T04:00:00.000Z">1j</time></a></div><div><span>Harga bahan baku naik, semoga Kemenperin turun tangan</span></div>
 <div><div role="button"><svg aria-label="Suka"></svg></div><div role="button"><svg aria-label="Balas"></svg></div></div></div>
<div><div><a href="/@c">c</a><a href="/@c/post/CNT003"><time datetime="2026-11-16T05:00:00.000Z">30m</time></a></div><div><span>Postingan tanpa ikon aksi sama sekali di kartunya</span></div></div>
</div></body></html>"""
LOGIN = "<html><body><form><input type='password' name='pass'></form></body></html>"

async def main():
    from playwright.async_api import async_playwright
    async with async_playwright() as p:
        b = await sc.launch(p)
        ctx = await b.new_context(locale="id-ID")
        pages = {}
        async def handler(route):
            url = route.request.url
            if "/redir" in url:
                await route.fulfill(status=302, headers={"location": "https://www.threads.com/login"}); return
            body = pages.get(("t" if "threads" in url else "f"), "<html><body></body></html>")
            await route.fulfill(status=200, content_type="text/html", body=body)
        await ctx.route("**/*", handler)
        sc.PAGE_WAIT_MS = 200; sc.SCROLL_WAIT_MS = 100; sc.SCROLLS = 1
        pages["t"] = THREADS
        st, items, err = await sc.search_one(ctx, "threads", "menperin sarmuji", 15)
        t("threads: status ok, 2 postingan (yang teksnya pendek dibuang)", st == "ok" and len(items) == 2, f"{st} {items} {err}")
        t("threads: akun, URL, waktu, dan isi bersih", items and items[0]["account"] == "budi" and items[0]["url"] == "https://www.threads.net/@budi/post/AAA111" and items[0]["published_at"] == "2026-11-16T03:00:00.000Z" and items[0]["text"] == "Menperin Sarmuji dukung industri nasional tumbuh", str(items[:1]))
        pages["f"] = FACEBOOK
        st, items, err = await sc.search_one(ctx, "facebook", "sarmuji", 15)
        t("facebook: 2 postingan bertautan postingan (artikel tanpa tautan dilewati)", st == "ok" and len(items) == 2, f"{st} {items} {err}")
        t("facebook: waktu diperkirakan dari teks relatif (tidak kosong)", items and items[0]["published_at"] is not None and items[0]["published_at"].endswith("Z"), str(items[:1]))
        t("facebook: URL bersih, akun, isi dari penanda pesan", items and items[0]["url"] == "https://www.facebook.com/PageA/posts/pfbid0aaa" and items[0]["account"] == "Page A" and items[0]["text"].startswith("Sarmuji resmikan"), str(items[:1]))
        pages["f"] = FB_PLAIN
        st, items, err = await sc.search_one(ctx, "facebook", "kemenperin", 15)
        t("facebook TANPA role=article: 3 postingan terbaca (tautan waktu, bukan tautan foto/komentar)", st == "ok" and len(items) == 3, f"{st} {len(items)} {err} {items}")
        u = {i["url"].split("/")[-1]: i for i in items}
        t("facebook polos: batas postingan benar, tidak bocor teks sidebar/postingan lain", items and all("Hasil pencarian" not in i["text"] and "Filter" not in i["text"] for i in items) and "Penguatan Industri Permesinan" in u.get("pfbid0BBB2222222", {}).get("text", "") and "BYD" not in u.get("pfbid0BBB2222222", {}).get("text", "") and "Lihat selengkapnya" not in u.get("pfbid0AAA1111111", {}).get("text", ""), str(items))
        t("facebook polos: akun terbaca, tanggal mutlak diperkirakan, teks tersembunyi di tautan waktu diabaikan", u.get("pfbid0AAA1111111", {}).get("account") == "Kementerian Perindustrian RI" and (u.get("pfbid0AAA1111111", {}).get("published_at") or "").startswith(("20")) and (u.get("pfbid0BBB2222222", {}).get("published_at") or "").endswith("Z") and u.get("pfbid0CCC3333333", {}).get("published_at"), str(items))
        pages["f"] = FB_FEED
        st, items, err = await sc.search_one(ctx, "facebook", "kemenperin", 15)
        t("facebook feed (mirip halaman asli): 3 postingan; hover mengisi alamat tautan waktu, foto jadi cadangan", st == "ok" and len(items) == 3, f"{st} {len(items)} {err} {items}")
        u = {i["url"].split("/")[-1].split("?")[0]: i for i in items}
        t("facebook feed: alamat postingan (/posts/) diutamakan atas foto; tanpa foto bila hanya tautan waktu", "pfbid0EEE5555555" in u and "pfbid0FFF6666666" in u and any("/photo/?fbid=222222222" in i["url"] for i in items), str([i["url"] for i in items]))
        t("facebook feed: tautan /search/videos dan modul tanpa postingan diabaikan; teks bersih per kartu", all("/search/" not in i["url"] for i in items) and all("Modul lain" not in i["text"] and "Hasil pencarian" not in i["text"] for i in items) and "Penguatan Industri Permesinan" in u.get("pfbid0FFF6666666", {}).get("text", "") and "BYD" not in u.get("pfbid0FFF6666666", {}).get("text", ""), str(items))
        t("facebook feed: waktu terbaca dari teks tautan waktu (mutlak & relatif)", all(i["published_at"] for i in items), str([(i["url"][-12:], i["published_at"]) for i in items]))
        pages["f"] = FB_TIP
        st, items, err = await sc.search_one(ctx, "facebook", "kemenperin", 15)
        u = {i["url"].split("/")[-1]: i for i in items}
        t("facebook: tautan waktu tanpa teks & alamat '#': hover mengisi alamat + tanggal dari tooltip (31 Okt 2026 09.14 WIB = 02.14 UTC)", st == "ok" and len(items) == 2 and u.get("pfbid0TIP1111111", {}).get("published_at") == "2026-10-31T02:14:00Z" and u.get("pfbid0TIP2222222", {}).get("published_at") == "2026-10-07T01:00:00Z", f"{st} {err} {items}")
        import tempfile as _tf
        os.environ["SOCIAL_CRAWL_DEBUG_DIR"] = _tf.mkdtemp()
        pg = await ctx.new_page(); await pg.goto("https://www.facebook.com/search/posts/?q=x", wait_until="domcontentloaded")
        await sc.debug_dump(pg, "facebook", "uji", force=True)
        sf = [f for f in os.listdir(os.environ["SOCIAL_CRAWL_DEBUG_DIR"]) if f.endswith(".struct.json")]
        dj = json.load(open(os.path.join(os.environ["SOCIAL_CRAWL_DEBUG_DIR"], sf[0]))) if sf else {}
        await pg.close()
        t("struct.json: kerangka kartu (anchors + baris teks bertopeng, tanpa isi asli)", bool(sf) and dj.get("unit_debug") and "Postingan pertama" not in json.dumps(dj, ensure_ascii=False) and any("aaaa" in ln or "Aaaa" in ln for ln in dj["unit_debug"][0]["lines_masked"]), json.dumps(dj, ensure_ascii=False)[:400])
        pages["t"] = THREADS_CNT
        st, items, err = await sc.search_one(ctx, "threads", "menperin", 15)
        u = {i["url"].split("/")[-1]: i for i in items}
        t("threads: jumlah suka & balasan dari ikon aksi ('1,2 rb' = 1200; ikon tanpa angka = 0; tanpa ikon = tidak diketahui)", st == "ok" and u["CNT001"].get("replies") == 7 and u["CNT001"].get("likes") == 1200 and u["CNT002"].get("replies") == 0 and u["CNT002"].get("likes") == 0 and "replies" not in u["CNT003"] and "likes" not in u["CNT003"], f"{st} {err} {items}")
        pages["f"] = FB_ONE
        st, items, err = await sc.search_one(ctx, "facebook", "solo", 15)
        t("facebook: satu postingan saja tidak menyeret sidebar", st == "ok" and len(items) == 1 and "Filter" not in items[0]["text"] and items[0]["text"] == "Satu-satunya postingan di halaman hasil pencarian ini", str(items))
        pages["t"] = "<html><body><div role='dialog'><h1>Katakan lebih banyak dengan Threads</h1><button>Lanjutkan dengan Instagram</button></div><div>Tidak ada hasil.</div></body></html>"
        st, items, err = await sc.search_one(ctx, "threads", "menperin", 15)
        t("Threads dengan modal 'Lanjutkan dengan Instagram' → login_required (bukan no_results)", st == "login_required", f"{st} {err}")
        pages["t"] = "<html><body><div>tidak ada hasil</div></body></html>"
        st, items, err = await sc.search_one(ctx, "threads", "zzzz", 15)
        t("halaman tanpa hasil → no_results", st == "no_results" and items == [])
        pages["t"] = LOGIN
        st, items, err = await sc.search_one(ctx, "threads", "x", 15)
        t("formulir login → login_required dengan pesan tindakan", st == "login_required" and "--login" in err, f"{st} {err}")
        pages["t"] = "<html><body>Akun Anda diblokir sementara karena aktivitas tidak biasa</body></html>"
        st, items, err = await sc.search_one(ctx, "threads", "x", 15)
        t("pesan pembatasan → blocked", st == "blocked", f"{st} {err}")
        await b.close()
asyncio.run(main())

print("[Komentar Threads (balasan + lanjutan penulis)]")
t("thread_nav_url: hanya postingan Threads yang valid", sc.thread_nav_url("https://www.threads.net/@budi/post/AB_1?xmt=z") == "https://www.threads.com/@budi/post/AB_1" and sc.thread_nav_url("https://www.threads.net/@budi/post/AB_1") == "https://www.threads.com/@budi/post/AB_1" and sc.thread_nav_url("https://threads.com/@b.c/post/Z/") == "https://www.threads.com/@b.c/post/Z" and sc.thread_nav_url("https://evil.com/@b/post/Z") is None and sc.thread_nav_url("http://www.threads.com/@b/post/Z") is None and sc.thread_nav_url("https://www.threads.com/@b") is None)
cr = sc.comments_from_raw([{"path": "/@p/post/MAIN01", "account": "p", "lines": ["p", "Utama"]}, {"path": "/@p/post/C2", "account": "p", "lines": ["p", "Lanjutan thread dari penulis"]}, {"path": "/@s/post/R3", "account": "s", "lines": ["s", "1j", "Setuju sekali", "4", "Balas"]}, {"path": "/@s/post/R3", "account": "s", "lines": ["s", "Setuju sekali"]}, {"path": "/@q/post/R4", "account": "q", "lines": ["q", "5"]}], "MAIN01")
t("comments_from_raw: postingan utama, duplikat, dan baris kosong (hanya hitungan) dibuang; lanjutan penulis ikut", [c["comment_id"] for c in cr] == ["C2", "R3"] and cr[1]["text"] == "Setuju sekali" and cr[1]["username"] == "s" and cr[1]["permalink"] == "https://www.threads.net/@s/post/R3", str(cr))
async def thread_case():
    from playwright.async_api import async_playwright
    async with async_playwright() as p:
        b = await sc.launch(p)
        ctx = await b.new_context(locale="id-ID")
        cur = {"body": THREAD_PAGE}
        async def handler(route):
            await route.fulfill(status=200, content_type="text/html", body=cur["body"])
        await ctx.route("**/*", handler)
        sc.PAGE_WAIT_MS = 200; sc.SCROLL_WAIT_MS = 100; sc.COMMENT_SCROLLS = 1; sc.RESULT_WAIT_MS = 1500
        r1 = await sc.threads_post_comments(ctx, "https://www.threads.net/@penulis/post/MAIN01")
        cur["body"] = "<html><body><div role='dialog'>Lanjutkan dengan Instagram</div><div>Tidak ada hasil.</div></body></html>"
        r2 = await sc.threads_post_comments(ctx, "https://www.threads.net/@penulis/post/MAIN01")
        cur["body"] = "<html><body><div>halaman kosong tanpa postingan</div></body></html>"
        r3 = await sc.threads_post_comments(ctx, "https://www.threads.net/@penulis/post/MAIN01")
        cur["body"] = "<html><body><div><a href='/@penulis/post/MAIN01'><time datetime='2026-11-16T03:00:00Z'>3j</time></a><span>Postingan utama tanpa balasan sama sekali</span></div></body></html>"
        r4 = await sc.threads_post_comments(ctx, "https://www.threads.net/@penulis/post/MAIN01")
        r5 = await sc.threads_post_comments(ctx, "https://www.instagram.com/p/AbC/")
        await b.close()
    return r1, r2, r3, r4, r5
r1, r2, r3, r4, r5 = asyncio.run(thread_case())
t("halaman postingan: 3 komentar (lanjutan penulis + 2 balasan), postingan utama & teks terlalu pendek dibuang", r1[0] == "success" and [c["comment_id"] for c in r1[1]] == ["CONT02", "REP003", "REP004"] and r1[1][0]["username"] == "penulis" and r1[1][1]["text"] == "Setuju, semoga industri makin maju", str(r1))
t("Threads belum login → error 'Sesi Threads…' (bukan 'tanpa komentar')", r2[0] == "error" and "Sesi Threads" in r2[2], str(r2))
t("halaman tidak termuat → error jelas; postingan utama tanpa balasan → success kosong", r3[0] == "error" and "tidak termuat" in r3[2] and r4 == ("success", [], ""), str([r3, r4]))
t("tautan bukan Threads ditolak", r5[0] == "error" and "bukan tautan" in r5[2], str(r5))
async def rc_case():
    d = tempfile.mkdtemp()
    buf = io.StringIO()
    with contextlib.redirect_stdout(buf):
        await sc.run_comments({"session_dir": d}, [{"id": 7, "url": "https://www.threads.net/@a/post/X1"}])
    return [json.loads(x) for x in buf.getvalue().splitlines()]
rc = asyncio.run(rc_case())
t("run_comments tanpa berkas sesi → error per postingan dengan petunjuk --login", len(rc) == 1 and rc[0]["id"] == 7 and rc[0]["status"] == "error" and "--login threads" in rc[0]["error"], str(rc))

print("[Facebook: jumlah suka & komentar di kartu, crawl komentar postingan]")
FB_COUNTS = """<html><body><div role="main"><div role="feed"><div><div>
 <div><div><a href="/PageA">Page A</a><a href="/PageA/posts/pfbid0AAA1">31 Oktober pada 09.14</a>
   <div>Kemenperin resmikan pabrik baru di Cikarang hari ini</div><div><span>1,2 rb</span><span>34 komentar</span><span>5 kali dibagikan</span></div><div><span>Suka</span><span>Komentar</span><span>Bagikan</span></div></div></div>
 <div><div><a href="/PageB">Page B</a><a href="/PageB/posts/pfbid0BBB2">2 hari</a>
   <div>Menperin tinjau kawasan industri hijau terbaru di Jawa</div><div><span>Suka</span><span>Komentar</span><span>Bagikan</span></div></div></div>
 <div><div><a href="/PageC">Page C</a><a href="/PageC/posts/pfbid0CCC3">3 hari</a>
   <div>Kemenperin bahas insentif untuk industri padat karya</div></div></div>
</div></div></div></body></html>"""
FB_POST = """<html><body><div role="main"><div role="article"><a href="/PageA">Page A</a><div>Kemenperin resmikan pabrik baru di Cikarang</div></div>
<div role="article" aria-label="Komentar oleh Budi Santoso 3 jam yang lalu"><a href="/budi.s">Budi Santoso</a><div>Semoga membuka lapangan kerja luas</div><a href="/PageA/posts/pfbid0AAA1?comment_id=555001">3 j</a><span>Suka</span><span>Balas</span>
  <div role="article" aria-label="Balasan oleh Siti 2 jam yang lalu"><a href="/siti.a">Siti</a><div>Aamiin, semoga cepat terwujud</div><a href="/PageA/posts/pfbid0AAA1?reply_comment_id=555002&comment_id=555001">2 j</a><span>Suka</span></div></div>
<div role="article" aria-label="Comment by Andi 1 day ago"><a href="/andi">Andi</a><div>Mantap pak menteri, lanjutkan program ini</div><span>Suka</span><span>Balas</span></div>
<div role="article" aria-label="Komentar oleh Pendek 1 jam yang lalu"><a href="/p">Pendek</a><span>1</span></div></div></body></html>"""
async def fb_case():
    from playwright.async_api import async_playwright
    async with async_playwright() as p:
        b = await sc.launch(p)
        ctx = await b.new_context(locale="id-ID")
        cur = {"body": FB_COUNTS}
        async def handler(route):
            await route.fulfill(status=200, content_type="text/html", body=cur["body"])
        await ctx.route("**/*", handler)
        sc.PAGE_WAIT_MS = 200; sc.SCROLL_WAIT_MS = 100; sc.SCROLLS = 1; sc.COMMENT_SCROLLS = 1; sc.RESULT_WAIT_MS = 1500
        s1 = await sc.search_one(ctx, "facebook", "kemenperin", 15)
        cur["body"] = FB_POST
        c1 = await sc.facebook_post_comments(ctx, "https://www.facebook.com/PageA/posts/pfbid0AAA1")
        c2 = await sc.facebook_post_comments(ctx, "https://www.threads.net/@a/post/X1")
        cur["body"] = "<html><body><div role='main'><div role='article'>Postingan tanpa komentar sama sekali</div></div></body></html>"
        c3 = await sc.facebook_post_comments(ctx, "https://www.facebook.com/PageA/posts/pfbid0AAA1")
        cur["body"] = "<html><body><form><input type='password'></form></body></html>"
        c4 = await sc.facebook_post_comments(ctx, "https://www.facebook.com/PageA/posts/pfbid0AAA1")
        cur["body"] = "<html><body><div>kosong</div></body></html>"
        c5 = await sc.facebook_post_comments(ctx, "https://www.facebook.com/PageA/posts/pfbid0AAA1")
        await b.close()
    return s1, c1, c2, c3, c4, c5
s1, c1, c2, c3, c4, c5 = asyncio.run(fb_case())
u = {i["url"].split("/")[-1]: i for i in s1[1]}
t("facebook kartu: 'N komentar' dan angka suka di atasnya terbaca (1,2 rb = 1200)", u.get("pfbid0AAA1", {}).get("likes") == 1200 and u["pfbid0AAA1"].get("replies") == 34, str(u))
t("facebook kartu: bilah aksi tanpa baris komentar = 0 komentar; kartu tanpa bilah aksi = tidak diisi (bukan 0 palsu)", u.get("pfbid0BBB2", {}).get("replies") == 0 and "likes" not in u["pfbid0BBB2"] and "replies" not in u.get("pfbid0CCC3", {}) and "likes" not in u["pfbid0CCC3"], str(u))
t("facebook kartu: angka bukan bagian teks postingan", "1,2" not in u["pfbid0AAA1"]["text"] and "34" not in u["pfbid0AAA1"]["text"], u["pfbid0AAA1"]["text"])
t("komentar Facebook: komentar + balasan terbaca (3), yang terlalu pendek dibuang", c1[0] == "success" and [c["comment_id"] for c in c1[1]][:2] == ["555001", "555002"] and len(c1[1]) == 3, str(c1))
t("komentar Facebook: penulis, isi bersih (tanpa nama/waktu/tombol), tidak bercampur dengan balasan di dalamnya", c1[1][0]["username"] == "Budi Santoso" and c1[1][0]["text"] == "Semoga membuka lapangan kerja luas" and c1[1][1]["text"] == "Aamiin, semoga cepat terwujud" and c1[1][1]["username"] == "Siti" and c1[1][2]["username"] == "Andi", str(c1[1]))
t("komentar Facebook: komentar tanpa id tautan memakai id turunan stabil", c1[1][2]["comment_id"].startswith("h") and len(c1[1][2]["comment_id"]) == 21, c1[1][2]["comment_id"])
t("tautan bukan Facebook ditolak; halaman tanpa komentar = success kosong; belum login & halaman tidak termuat = error jelas", c2[0] == "error" and "bukan tautan" in c2[2] and c3 == ("success", [], "") and c4[0] == "error" and "Sesi Facebook" in c4[2] and c5[0] == "error" and "tidak termuat" in c5[2], str([c2, c3, c4, c5]))
t("comment_platform_of mengenali Threads / Facebook / lainnya", sc.comment_platform_of("https://www.facebook.com/x/posts/1") == "facebook" and sc.comment_platform_of("https://www.threads.net/@a/post/B") == "threads" and sc.comment_platform_of("https://evil.com/x") is None)
async def rc2_case():
    d = tempfile.mkdtemp()
    buf = io.StringIO()
    with contextlib.redirect_stdout(buf):
        await sc.run_comments({"session_dir": d}, [{"id": 8, "url": "https://www.facebook.com/PageA/posts/pfbid0AAA1"}, {"id": 9, "url": "https://evil.com/x"}])
    return [json.loads(x) for x in buf.getvalue().splitlines()]
rc2 = asyncio.run(rc2_case())
t("run_comments: Facebook tanpa sesi → petunjuk --login facebook; tautan asing ditolak", rc2[0]["id"] == 8 and "--login facebook" in rc2[0]["error"] and rc2[1]["status"] == "error", str(rc2))

print("[TikTok: pencarian, tanggal dari ID video, komentar + statistik]")
TS1, TS2 = 1794700000, 1794000000
V1, V2 = (TS1 << 32) + 12345, (TS2 << 32) + 777
TT_SEARCH = f"""<html><body><div data-e2e="search_video-item-list">
 <div data-e2e="search_video-item"><div><a href="/@budi/video/{V1}?lang=id&q=x"><img src="data:,"></a></div>
   <div data-e2e="search-card-desc"><span>Kemenperin resmikan pabrik baru di Cikarang</span> <a href="/tag/industri">#industri</a></div><a href="/@budi">budi</a><span>1.2M</span></div>
 <div data-e2e="search_video-item"><div><a href="/@siti.a/video/{V2}"><img src="data:,"></a></div>
   <div data-e2e="search-card-desc"><span>Sarmuji bicara soal hilirisasi industri nasional</span></div><a href="/@siti.a">siti.a</a></div>
 <div data-e2e="search_video-item"><div><a href="/@x/video/12345"><img src="data:,"></a></div><div data-e2e="search-card-desc">id terlalu pendek bukan video</div></div>
</div></body></html>"""
TT_VIDEO = """<html><body><div data-e2e="browse-video-desc">Kemenperin resmikan pabrik baru</div>
<strong data-e2e="like-count">1.2K</strong><strong data-e2e="comment-count">34</strong><strong data-e2e="share-count">5</strong>
<div class="item"><span data-e2e="comment-username-1">Siti</span><p data-e2e="comment-level-1"><span>Setuju sekali dengan program ini</span></p></div>
<div class="item"><span data-e2e="comment-username-1">Budi</span><p data-e2e="comment-level-1">Mantap bro lanjutkan terus</p><div><span data-e2e="comment-username-2">Andi</span><p data-e2e="comment-level-2">Balasan untuk Budi, setuju banget</p></div></div>
<div class="item"><span data-e2e="comment-username-1">Siti</span><p data-e2e="comment-level-1"><span>Setuju sekali dengan program ini</span></p></div>
<div class="item"><span data-e2e="comment-username-1">Pendek</span><p data-e2e="comment-level-1">1</p></div></body></html>"""
t("tiktok: valid_post_url / canon_url / tanggal dari ID video", sc.valid_post_url("https://www.tiktok.com/@budi/video/7437000000000000000", "tiktok") and sc.valid_post_url("https://www.tiktok.com/@budi/photo/7437000000000000000", "tiktok") and not sc.valid_post_url("https://www.tiktok.com/@budi", "tiktok") and not sc.valid_post_url("https://www.tiktok.com/@budi/video/123", "tiktok") and not sc.valid_post_url("http://www.tiktok.com/@b/video/7437000000000000000", "tiktok") and not sc.valid_post_url("https://evil.com/@b/video/7437000000000000000", "tiktok")
  and sc.canon_url("https://www.tiktok.com/@budi/video/7437000000000000000?lang=id&q=x", "tiktok") == "https://www.tiktok.com/@budi/video/7437000000000000000" and sc.tiktok_published(str(V1)) == "2026-11-14T23:46:40Z" and sc.tiktok_published("123") is None, str(sc.tiktok_published(str(V1))))
async def tt_case():
    from playwright.async_api import async_playwright
    async with async_playwright() as p:
        b = await sc.launch(p)
        ctx = await b.new_context(locale="id-ID")
        cur = {"body": TT_SEARCH}
        async def handler(route):
            await route.fulfill(status=200, content_type="text/html", body=cur["body"])
        await ctx.route("**/*", handler)
        sc.PAGE_WAIT_MS = 200; sc.SCROLL_WAIT_MS = 100; sc.SCROLLS = 1; sc.COMMENT_SCROLLS = 1; sc.RESULT_WAIT_MS = 1500
        r1 = await sc.search_one(ctx, "tiktok", "kemenperin", 15)
        cur["body"] = TT_VIDEO
        v1 = await sc.tiktok_post_comments(ctx, f"https://www.tiktok.com/@budi/video/{V1}")
        v2 = await sc.tiktok_post_comments(ctx, "https://www.facebook.com/x/posts/1")
        cur["body"] = "<html><body><div>Verify to continue. Drag the slider to fit the puzzle piece</div></body></html>"
        v3 = await sc.tiktok_post_comments(ctx, f"https://www.tiktok.com/@budi/video/{V1}")
        w3 = await sc.search_one(ctx, "tiktok", "kemenperin", 15)
        cur["body"] = "<html><body><div role='dialog'>Log in to TikTok</div><div>Tidak ada hasil</div></body></html>"
        w4 = await sc.search_one(ctx, "tiktok", "kemenperin", 15)
        cur["body"] = "<html><body><div>kosong</div></body></html>"
        v5 = await sc.tiktok_post_comments(ctx, f"https://www.tiktok.com/@budi/video/{V1}")
        await b.close()
    return r1, v1, v2, v3, w3, w4, v5
r1, v1, v2, v3, w3, w4, v5 = asyncio.run(tt_case())
tu = {i["url"].rsplit("/", 1)[-1]: i for i in r1[1]}
t("tiktok pencarian: 2 video terbaca (ID pendek dibuang), akun, teks bersih tanpa pelacak", r1[0] == "ok" and len(r1[1]) == 2 and tu[str(V1)]["account"] == "budi" and tu[str(V1)]["url"] == f"https://www.tiktok.com/@budi/video/{V1}" and "Kemenperin resmikan pabrik baru" in tu[str(V1)]["text"] and "1.2M" not in tu[str(V1)]["text"], str(r1))
t("tiktok pencarian: tanggal terbit pasti dari ID video", tu[str(V1)]["published_at"] == "2026-11-14T23:46:40Z" and tu[str(V2)]["published_at"] == "2026-11-06T21:20:00Z", str([(k, i["published_at"]) for k, i in tu.items()]))
t("tiktok komentar: komentar + balasan terbaca, duplikat dan terlalu pendek dibuang", v1[0] == "success" and [(c["username"], c["text"]) for c in v1[1]] == [("Siti", "Setuju sekali dengan program ini"), ("Budi", "Mantap bro lanjutkan terus"), ("Andi", "Balasan untuk Budi, setuju banget")], str(v1))
t("tiktok statistik: suka 1.2K = 1200, komentar 34 (dari halaman video)", v1[3] == {"likes": 1200, "comments": 34} and all(c["comment_id"].startswith("t") and len(c["comment_id"]) == 21 for c in v1[1]), str(v1[3]))
t("tiktok: tautan bukan TikTok ditolak; captcha = blocked; belum login = login_required; halaman kosong = error jelas", v2[0] == "error" and "bukan tautan" in v2[2] and v3[0] == "error" and "captcha" in v3[2] and w3[0] == "blocked" and w4[0] == "login_required" and v5[0] == "error" and "tidak termuat" in v5[2], str([v2, v3, w3, w4, v5]))
TT_INBOX = f"""<html><body><header><div data-e2e="inbox-list"><div>TikTok Menperin Unggah Notifikasi Semua aktivitas Sebutan dan tanda Pengikut Baru Notifikasi Sistem Pembaruan Akun: Your account logged in</div>
  <a href="/@7709359174450775041/video/7709371171216559378">notif</a></div></header>
 <div data-e2e="search_video-item-list"><div>Tidak ada hasil</div></div></body></html>"""
async def tt_inbox_case():
    from playwright.async_api import async_playwright
    async with async_playwright() as p:
        b = await sc.launch(p); ctx = await b.new_context(locale="id-ID"); cur = {"body": TT_INBOX}
        async def handler(route):
            await route.fulfill(status=200, content_type="text/html", body=cur["body"])
        await ctx.route("**/*", handler)
        r = await sc.search_one(ctx, "tiktok", "menperin", 15)
        cur["body"] = TT_INBOX.replace('<div data-e2e="search_video-item-list"><div>Tidak ada hasil</div></div>', TT_SEARCH.split("<body>")[1].split("</body>")[0])
        r2 = await sc.search_one(ctx, "tiktok", "menperin", 15)
        await b.close()
    return r, r2
ri, ri2 = asyncio.run(tt_inbox_case())
t("tiktok: panel Notifikasi (tautan akun ID angka) bukan hasil pencarian → no_results, bukan item sampah", ri[0] == "no_results" and ri[1] == [], str(ri))
t("tiktok: panel Notifikasi + hasil sungguhan → hanya hasil sungguhan yang dipakai", ri2[0] == "ok" and len(ri2[1]) == 2 and all(not i["account"].isdigit() for i in ri2[1]), str(ri2))
TT_CAP = """<html><body><div data-e2e="search_video-item-list"><div class="skeleton"></div><div class="skeleton"></div></div>
 <div role="dialog" id="captcha_container"><div>Tarik penggeser agar sesuai dengan puzzle</div></div></body></html>"""
async def tt_cap_case():
    from playwright.async_api import async_playwright
    async with async_playwright() as p:
        b = await sc.launch(p); ctx = await b.new_context(locale="id-ID")
        async def handler(route):
            await route.fulfill(status=200, content_type="text/html", body=TT_CAP)
        await ctx.route("**/*", handler)
        r = await sc.search_one(ctx, "tiktok", "menperin", 15)
        await b.close()
    return r
rcap = asyncio.run(tt_cap_case())
t("tiktok: captcha puzzle berbahasa Indonesia ('Tarik penggeser...') + kartu kerangka -> blocked", rcap[0] == "blocked" and rcap[1] == [], str(rcap))
async def rc3_case():
    d = tempfile.mkdtemp()
    buf = io.StringIO()
    with contextlib.redirect_stdout(buf):
        await sc.run_comments({"session_dir": d}, [{"id": 11, "url": f"https://www.tiktok.com/@budi/video/{V1}"}])
    return [json.loads(x) for x in buf.getvalue().splitlines()]
rc3 = asyncio.run(rc3_case())
t("run_comments: TikTok tanpa sesi → petunjuk --login tiktok; comment_platform_of mengenali TikTok", rc3[0]["id"] == 11 and "--login tiktok" in rc3[0]["error"] and sc.comment_platform_of(f"https://www.tiktok.com/@budi/video/{V1}") == "tiktok")

orig_engine, sc.tiktok_engine = sc.tiktok_engine, lambda: None   # Pydoll tidak terbaca Python
prev_env = os.environ.pop("TIKTOK_ENGINE", None)
try:
    rc4 = asyncio.run(rc3_case())
    os.environ["TIKTOK_ENGINE"] = "playwright"
    rc5 = asyncio.run(rc3_case())
finally:
    sc.tiktok_engine = orig_engine
    os.environ.pop("TIKTOK_ENGINE", None)
    if prev_env is not None: os.environ["TIKTOK_ENGINE"] = prev_env
t("run_comments: Pydoll tidak aktif -> error yang jelas (tidak diam-diam pindah ke Playwright)", rc4[0]["status"] == "error" and "[Pydoll] tidak bisa dipakai" in rc4[0]["error"] and "COMMENTS_PYTHON" in rc4[0]["error"] and len(rc4[0]["error"]) <= 300, str(rc4))
t("run_comments: TIKTOK_ENGINE=playwright yang diisi sengaja tetap memakai jalur Playwright", "--login tiktok" in rc5[0]["error"], str(rc5))

print("[X (Twitter): pencarian, tanggal, suka/balasan, balasan tweet]")
def xid(ts): return str(((ts * 1000 - 1288834974657) << 22) + 4242)
X1, X2, XP, XR1, XR2, XR3, XREC = xid(1794700000), xid(1794000000), xid(1794690000), xid(1794700100), xid(1794700200), xid(1794700300), xid(1794700400)
def xtweet(acct, tid, text, aria, dt):
    return (f'<div data-testid="cellInnerDiv"><article data-testid="tweet"><div data-testid="User-Name"><a href="/{acct}"><span>{acct}</span></a><a href="/{acct}"><span>@{acct}</span></a></div>'
            f'<a href="/{acct}/status/{tid}"><time datetime="{dt}">2j</time></a><div data-testid="tweetText"><span>{text}</span></div>'
            f'<div role="group" aria-label="{aria}"><button data-testid="reply">5</button></div></article></div>')
X_SEARCH = ('<html><body><main>' + xtweet("budi", X1, "Menperin resmikan pabrik baru, <a href='/hashtag/industri'>#industri</a> nasional naik", "34 replies, 12 reposts, 1.2K likes, 3 bookmarks, 9000 views", "2026-11-14T23:46:40.000Z")
    + xtweet("siti_a", X2, "Sarmuji bicara hilirisasi industri nasional", "5 balasan, 2 repost, 1,2 rb suka, 10 tayangan", "") + xtweet("tanpa", "123", "id terlalu pendek bukan tweet", "", "")
    + '</main></body></html>')
X_POST = ('<html><body><main>' + xtweet("induk", XP, "Tweet induk sebelum tweet utama percakapan", "1 reply, 0 likes", "2026-11-14T20:00:00.000Z")
    + xtweet("budi", X1, "Tweet utama Menperin resmikan pabrik", "34 replies, 12 reposts, 1.2K likes, 3 bookmarks", "2026-11-14T23:46:40.000Z")
    + xtweet("siti_a", XR1, "Setuju sekali dengan program ini", "0 replies, 0 likes", "2026-11-14T23:48:20.000Z")
    + xtweet("andi", XR2, "Balasan kedua: mantap lanjutkan terus", "0 replies, 1 like", "2026-11-14T23:50:00.000Z")
    + xtweet("siti_a", XR1, "Setuju sekali dengan program ini", "0 replies, 0 likes", "2026-11-14T23:48:20.000Z")
    + xtweet("pendek", XR3, "1", "", "2026-11-14T23:51:40.000Z")
    + '<div data-testid="cellInnerDiv"><h2><span>Discover more</span></h2></div>' + xtweet("rekomendasi", XREC, "Tweet rekomendasi di luar percakapan ini", "0 replies, 0 likes", "2026-11-14T23:53:20.000Z")
    + '</main></body></html>')
t("x: valid_post_url / canon_url / waktu dari ID tweet & atribut datetime", sc.valid_post_url("https://x.com/budi/status/1234567890123456789", "x") and sc.valid_post_url("https://twitter.com/budi_1/status/1234567890123456789", "x") and not sc.valid_post_url("https://x.com/budi", "x") and not sc.valid_post_url("http://x.com/b/status/1234567890123456789", "x") and not sc.valid_post_url("https://evil.com/b/status/1234567890123456789", "x")
  and sc.canon_url("https://twitter.com/budi/status/1234567890123456789?s=20&t=x", "x") == "https://x.com/budi/status/1234567890123456789" and sc.x_published(X1) == "2026-11-14T23:46:40Z" and sc.x_published("123") is None and sc.x_iso("2026-11-14T23:46:40.000Z") == "2026-11-14T23:46:40Z" and sc.x_iso("kemarin") is None, str(sc.x_published(X1)))
t("x_counts: Inggris/Indonesia, 1.2K / 1,2 rb, 'reply' tunggal; kosong bila tidak ada", sc.x_counts("34 replies, 12 reposts, 1.2K likes, 3 bookmarks") == {"likes": 1200, "replies": 34} and sc.x_counts("5 balasan, 2 repost, 1,2 rb suka") == {"likes": 1200, "replies": 5} and sc.x_counts("1 reply, 1 like") == {"likes": 1, "replies": 1} and sc.x_counts("") == {} and sc.x_counts("1,234 likes") == {"likes": 1234})
async def x_case():
    from playwright.async_api import async_playwright
    async with async_playwright() as p:
        b = await sc.launch(p)
        ctx = await b.new_context(locale="id-ID")
        cur = {"body": X_SEARCH}
        async def handler(route):
            await route.fulfill(status=200, content_type="text/html", body=cur["body"])
        await ctx.route("**/*", handler)
        sc.PAGE_WAIT_MS = 200; sc.SCROLL_WAIT_MS = 100; sc.SCROLLS = 1; sc.COMMENT_SCROLLS = 1; sc.RESULT_WAIT_MS = 1500
        r1 = await sc.search_one(ctx, "x", "kemenperin", 15)
        cur["body"] = X_POST
        v1 = await sc.x_post_comments(ctx, f"https://x.com/budi/status/{X1}")
        v2 = await sc.x_post_comments(ctx, "https://www.facebook.com/x/posts/1")
        cur["body"] = "<html><body><div>Jangan lewatkan apa yang sedang terjadi</div><a>Masuk</a></body></html>"
        w1 = await sc.search_one(ctx, "x", "kemenperin", 15)
        v3 = await sc.x_post_comments(ctx, f"https://x.com/budi/status/{X1}")
        cur["body"] = "<html><body><div>Your account is suspended</div></body></html>"
        w2 = await sc.search_one(ctx, "x", "kemenperin", 15)
        cur["body"] = "<html><body><div>kosong</div></body></html>"
        v5 = await sc.x_post_comments(ctx, f"https://x.com/budi/status/{X1}")
        await b.close()
    return r1, v1, v2, w1, v3, w2, v5
xr1, xv1, xv2, xw1, xv3, xw2, xv5 = asyncio.run(x_case())
xu = {i["url"].rsplit("/", 1)[-1]: i for i in xr1[1]}
t("x pencarian: 2 tweet terbaca (ID pendek dibuang), akun, teks bersih, hashtag ikut", xr1[0] == "ok" and len(xr1[1]) == 2 and xu[X1]["account"] == "budi" and xu[X1]["url"] == f"https://x.com/budi/status/{X1}" and "Menperin resmikan pabrik baru" in xu[X1]["text"] and "#industri" in xu[X1]["text"], str(xr1))
t("x pencarian: tanggal dari atribut waktu, cadangan dari ID tweet bila atribut kosong", xu[X1]["published_at"] == "2026-11-14T23:46:40Z" and xu[X2]["published_at"] == "2026-11-06T21:20:00Z", str([(k, i["published_at"]) for k, i in xu.items()]))
t("x pencarian: suka & balasan dari bilah aksi (Inggris dan Indonesia)", xu[X1].get("likes") == 1200 and xu[X1].get("replies") == 34 and xu[X2].get("likes") == 1200 and xu[X2].get("replies") == 5, str(xu))
t("x balasan: hanya setelah tweet utama dan sebelum 'Discover more'; duplikat dan terlalu pendek dibuang", xv1[0] == "success" and [(c["username"], c["text"]) for c in xv1[1]] == [("siti_a", "Setuju sekali dengan program ini"), ("andi", "Balasan kedua: mantap lanjutkan terus")], str(xv1))
t("x balasan: id komentar = id tweet, permalink kanonik; statistik tweet utama (suka 1200, komentar 34)", [c["comment_id"] for c in xv1[1]] == [XR1, XR2] and xv1[1][0]["permalink"] == f"https://x.com/siti_a/status/{XR1}" and xv1[3] == {"likes": 1200, "comments": 34}, str(xv1))
t("x: tautan bukan X ditolak; belum login = login_required; akun ditangguhkan = blocked; halaman kosong = error jelas", xv2[0] == "error" and "bukan tautan" in xv2[2] and xw1[0] == "login_required" and xv3[0] == "error" and "--login x" in xv3[2] and xw2[0] == "blocked" and xv5[0] == "error" and "tidak termuat" in xv5[2], str([xv2, xw1, xv3, xw2, xv5]))
async def rcx_case():
    d = tempfile.mkdtemp()
    buf = io.StringIO()
    with contextlib.redirect_stdout(buf):
        await sc.run_comments({"session_dir": d}, [{"id": 21, "url": f"https://x.com/budi/status/{X1}"}])
    return [json.loads(x) for x in buf.getvalue().splitlines()]
rcx = asyncio.run(rcx_case())
t("run_comments: X tanpa sesi → petunjuk --login x; comment_platform_of mengenali X dan twitter.com", rcx[0]["id"] == 21 and "--login x" in rcx[0]["error"] and sc.comment_platform_of(f"https://x.com/budi/status/{X1}") == "x" and sc.comment_platform_of(f"https://twitter.com/budi/status/{X1}") == "x")

print("[Login lewat Chrome asli (CDP)]")
import builtins, stat, subprocess as _sp
async def chrome_login_case():
    from playwright.async_api import async_playwright
    async with async_playwright() as p:
        exe = p.chromium.executable_path
    d = tempfile.mkdtemp(); wrap = os.path.join(d, "fakechrome.sh")
    open(wrap, "w").write(f'#!/bin/sh\nexec "{exe}" --headless=new --no-sandbox --disable-dev-shm-usage "$@"\n'); os.chmod(wrap, os.stat(wrap).st_mode | stat.S_IEXEC)
    out = os.path.join(d, "x.json"); old_in, old_cwd = builtins.input, os.getcwd()
    builtins.input = lambda *_: ""; os.chdir(d); sc.LOGIN_TEST_TIMEOUT = 3000
    buf = io.StringIO()
    try:
        with contextlib.redirect_stdout(buf):
            rc = await sc.login("x", out, wrap, True, 19222)
    finally:
        builtins.input = old_in; os.chdir(old_cwd)
    return rc, out, buf.getvalue(), os.path.isdir(os.path.join(d, "social_login_profile", "x"))
rc, out, txt, prof = asyncio.run(chrome_login_case())
sess = json.load(open(out)) if os.path.isfile(out) else {}
t("login Chrome asli: Chrome dibuka biasa lalu disambungkan lewat CDP; sesi (cookies/origins) tersimpan, profil terpisah dibuat", rc == 0 and "cookies" in sess and prof and "Sesi tersimpan" in txt, f"{rc} {txt}")
t("find_chrome: path eksplisit dipakai; path tidak ada → tidak dikembalikan", sc.find_chrome(sys.executable) == sys.executable and sc.find_chrome("/tidak/ada/chrome") != "/tidak/ada/chrome")
async def nochrome_case():
    old = sc.find_chrome; sc.find_chrome = lambda *_: None
    try:
        return await sc.login_chrome("x", "/tmp/x_nochrome.json", "", 19223)
    finally:
        sc.find_chrome = old
t("login Chrome asli: Chrome tidak ditemukan → kode 4 (menjadi cadangan ke Chromium Playwright)", asyncio.run(nochrome_case()) == 4)

print("[run(): sesi, platform yang ditolak tidak ditekan terus, batas waktu]")
import io, json, tempfile, contextlib
async def run_case():
    d = tempfile.mkdtemp()
    cfg = {"session_dir": d, "max_seconds": 600, "jobs": [{"id": 1, "platform": "threads", "term": "a"}, {"id": 2, "platform": "threads", "term": "b"}, {"id": 3, "platform": "myspace", "term": "c"}, {"id": 4, "platform": "facebook", "term": ""}]}
    buf = io.StringIO()
    with contextlib.redirect_stdout(buf):
        await sc.run(cfg)
    return [json.loads(x) for x in buf.getvalue().splitlines()]
res = asyncio.run(run_case())
t("tanpa berkas sesi → session_missing, job berikutnya platform sama tidak diproses lagi", res[0]["status"] == "session_missing" and res[1]["status"] == "session_missing" and "threads.json" in res[0]["error"], str(res[:2]))
t("platform tidak dikenal / kata kunci kosong → error", res[2]["status"] == "error" and res[3]["status"] == "error")
print("[hashtag: dari teks lengkap, tag Threads tanpa #, Facebook \"Lihat selengkapnya\"]")
t("hashtags_in: potongan, angka, URL, tag menempel", sc.hashtags_in("a #Viral#fyp #39 &#39; https://x.id/#bag #vir… ") == ["viral", "fyp"], str(sc.hashtags_in("a #Viral#fyp #39 &#39; https://x.id/#bag #vir… ")))
it = sc.items_from_raw([{"path": "/@a/video/7000000000000000001", "account": "a", "id": "7000000000000000001", "lines": ["x " * 800 + "#ujung"], "full": "isi #lengkap", "tags": ["Topik"]}], "tiktok", 5)
t("items_from_raw: hashtag di luar batas 1200 huruf, dari caption lengkap, dan dari tag topik", it and sorted(it[0]["hashtags"]) == ["lengkap", "topik", "ujung"] and len(it[0]["text"]) == 1200, str(it[:1])[-300:])
async def hashtag_pages():
    from playwright.async_api import async_playwright
    async with async_playwright() as p:
        b = await p.chromium.launch(args=["--no-sandbox"]); pg = await b.new_page()
        await pg.set_content("""<div role="feed"><div><span id=c>potong… </span><div role="button" onclick="document.getElementById('c').textContent='penuh #akhir'">Lihat selengkapnya</div>
          <a href="/lain"><div role="button" onclick="window.pindah=1">Lihat selengkapnya</div></a></div></div>""")
        n = await pg.evaluate(sc.JS_FB_SEE_MORE); txt = await pg.inner_text("#c"); moved = await pg.evaluate("window.pindah || 0")
        await pg.set_content("""<div><div><a href="/@a/post/AAA1"><time datetime="2026-11-27T00:00:00Z">1 j</time></a><span>isi postingan uji</span>
          <a href="/search?q=Hilirisasi&serp_type=tags&tag_id=1">Hilirisasi</a><a href="/search?q=Harga%20Beras&serp_type=tags">Harga Beras</a></div></div>""")
        raw = await pg.evaluate(sc.JS_THREADS)
        await b.close()
    return n, txt, moved, raw
n, txt, moved, raw = asyncio.run(hashtag_pages())
t("Facebook: teks tersembunyi dibuka, tautan sungguhan tidak diklik", n == 1 and "#akhir" in txt and moved == 0, f"{n} {txt} {moved}")
t("Threads: tag topik satu kata terbaca", raw and raw[0]["tags"] == ["Hilirisasi"], str(raw)[:300])
print("\n" + (f"{fail} GAGAL" if fail else "Semua lulus")); sys.exit(1 if fail else 0)
