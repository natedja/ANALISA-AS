# Analisaas — Beta v0.3 (versi PHP)

Dashboard isu trending 38 provinsi + nasional: crawling → approval manual → ringkasan AI → laporan 09:30 / 14:30 WIB.
**PHP 8.1+ · SQLite · tanpa Composer**. Frontend sama dengan versi Python.

## Struktur
```
public/      ← ROOT situs (index.html, project.html, api.php, provinces.json)
src/         logika (config, db, collectors, ai, pipeline, reports, demo)
projects/    satu subfolder = satu project dashboard (project.json)
cron.php     dipanggil cron (CLI)
data/        database SQLite + feeds.json (dibuat otomatis, harus bisa ditulis)
.env         API key (salin dari .env.example)
```
`.env`, `src/`, dan `data/` berada DI LUAR root web, jadi tidak bisa diunduh dari internet.

## Deploy di CloudPanel (situs PHP)
1. **Situs PHP**: di CloudPanel buat/pakai situs bertipe PHP (PHP 8.1+; 8.3 aman). Domain: `analisaas.iotomagz.com` (samakan persis dengan DNS).
2. **Unggah**: ekstrak zip ke folder situs, mis. `/home/mastio/htdocs/analisaas.iotomagz.com/analisaas-php/` (bisa lewat File Manager atau `scp`).
3. **Root Directory**: CloudPanel → situs → **Settings → Root Directory** isi `analisaas-php/public`, simpan.
4. **Env**: `cd .../analisaas-php && cp .env.example .env && nano .env` → isi **`ADMIN_PASSWORD`** (wajib) + API key.
5. **Cek server**: `php tools/check.php` (semua harus OK). Bila `data/` tidak bisa ditulis: `chown -R mastio:mastio data` (sesuaikan user situs).
6. **HTTPS**: CloudPanel → situs → SSL/TLS → Let's Encrypt (bila domain lewat Cloudflare, mode SSL = Full).
7. Buka `https://analisaas.iotomagz.com` → masukkan password. Perubahan `.env` langsung berlaku (tanpa restart).

## Jadwal otomatis (Cron Jobs di CloudPanel)
Zona waktu server harus WIB. Tambahkan 4 cron (sesuaikan versi PHP & path):
```
15 9  * * *  /usr/bin/php8.3 /home/mastio/htdocs/analisaas.iotomagz.com/analisaas-php/cron.php crawl 0930
30 9  * * *  /usr/bin/php8.3 /home/mastio/htdocs/analisaas.iotomagz.com/analisaas-php/cron.php report 0930
15 14 * * *  /usr/bin/php8.3 /home/mastio/htdocs/analisaas.iotomagz.com/analisaas-php/cron.php crawl 1430
30 14 * * *  /usr/bin/php8.3 /home/mastio/htdocs/analisaas.iotomagz.com/analisaas-php/cron.php report 1430
```
Cron hanya bekerja bila **Pengaturan → Penjadwalan otomatis** dinyalakan (default mati). Jam di cron di atas yang berlaku; kolom jam di Pengaturan hanya informasi tampilan.
Uji manual: `php cron.php crawl 0930 force`.

## API key (`.env`)
`AI_PROVIDER` (`auto`/`openai`/`gemini`), `GEMINI_API_KEY` (+ `GEMINI_MODEL_*`, dari aistudio.google.com/apikey) atau `OPENAI_API_KEY` (+ `OPENAI_MODEL_*`), `GNEWS_API_KEY` dan/atau `NEWSAPI_KEY` (keduanya bisa aktif bersamaan), `SERPAPI_KEY`, `FIRECRAWL_API_KEY`, `TELEGRAM_BOT_TOKEN`+`TELEGRAM_CHAT_ID`, `REPORT_WEBHOOK_URL`, `ADMIN_PASSWORD`.
Setelah diisi: **Pengaturan → Koneksi layanan → Uji**.

## Beda dengan versi Python
- Crawling dari tombol web berjalan di belakang layar setelah respons dikirim (butuh PHP-FPM, standar di CloudPanel). Tanpa FPM, tombol akan menunggu sampai selesai.
- Login memakai form password + cookie (bukan Basic Auth).
- Ekspor: **PDF = halaman cetak** (browser → Simpan sebagai PDF), DOCX minimal (judul + teks), dan Markdown.

## Crawling Threads, Facebook, TikTok & X tanpa API (tidak resmi)
Tombol **▶ Run** di dashboard Project ikut mencari kata kunci project di **Threads**, **Facebook**, **TikTok**, dan **X (Twitter)** lewat browser otomatis (`tools/social_crawl.py`), tanpa API resmi. **Tidak resmi dan rapuh**: melanggar ketentuan layanan platform, butuh login, dan bisa berhenti bekerja kapan saja bila tampilan platform berubah. Hasil yang kata kuncinya tidak muncul di isi postingan dibuang; yang cocok langsung terverifikasi seperti hasil Run lainnya.
1. **Siapkan akun khusus** crawling (bukan akun pribadi/utama; akun itu berisiko dibatasi atau diblokir).
2. **Buat sesi login di KOMPUTER Anda** (yang punya layar), bukan di server. Kata sandi tidak pernah dimasukkan ke aplikasi; hanya cookie sesi yang disalin:
   ```
   pip install playwright && python3 -m playwright install chromium
   python3 tools/social_crawl.py --login threads  --out threads.json
   python3 tools/social_crawl.py --login facebook --out facebook.json
   ```
   Browser terbuka, login manual (termasuk 2FA), lalu tekan Enter di terminal.
3. **Unggah** `threads.json` / `facebook.json` ke server di `data/social_session/` (di luar folder publik) lalu `chmod 600 data/social_session/*.json`. Berkas ini setara kunci akun: jangan dibagikan.
4. Pastikan Python + Playwright + Chromium terpasang di server (sama dengan crawler komentar) dan cek: `php cron.php social check`.
5. Klik **▶ Run**. Log Run menampilkan status tiap pencarian (`ok`, `no_results`, `login_required`, `blocked`, ...). Platform tanpa berkas sesi dilewati.
- Pencarian dibatasi (`SOCIAL_CRAWL_MAX_TERMS` default 4 kata kunci per platform, jeda acak antar pencarian) agar akun tidak dibanjiri. Sesi berumur lebih dari 30 hari diberi peringatan di log; bila `login_required`, buat ulang sesinya.
- Bila hasil selalu kosong padahal sesi valid, isi `SOCIAL_CRAWL_DEBUG=1` di `.env`, jalankan Run, lalu lihat `data/social_debug/` (tangkapan layar + HTML) untuk menyesuaikan selektor di `tools/social_crawl.py`.
- **Komentar Threads** (balasan akun lain + lanjutan thread oleh penulis): centang postingan Threads di dashboard Project lalu **💬 Crawl komentar** (antrian yang sama dengan Instagram). Memakai sesi `threads.json`. Uji satu postingan: `python3 tools/social_crawl.py --probe-post https://www.threads.net/@akun/post/ID`. Jumlah komentar dan persentase sentimennya tampil di baris postingan.
- **Komentar Facebook** (komentar + balasannya): centang postingan Facebook lalu **💬 Crawl komentar**; memakai sesi `data/social_session/facebook.json`. Uji satu postingan: `python3 tools/social_crawl.py --probe-post <tautan postingan Facebook>`. **Belum teruji pada Facebook asli.**
- **Suka & komentar di daftar isu**: Threads (suka + balasan) dan Facebook (suka + komentar) dibaca dari kartu hasil pencarian dan ditampilkan seperti Instagram, bila terbaca; angka di postingan lama diperbarui setiap Run.
- **TikTok** (mesin Pydoll, lihat bagian di bawah): sesi dibuat dengan `python3 tools/social_crawl.py --login tiktok --out tiktok.json` (di komputer Anda), lalu unggah ke `data/social_session/tiktok.json`. Pencarian video (teks, akun, tanggal terbit dari ID video) ikut ▶ Run; komentar dan **jumlah suka/komentar** video diambil lewat **💬 Crawl komentar** (TikTok tidak menampilkan angka itu di hasil pencarian). Uji satu video: `--probe-post <tautan video>`; uji pencarian: `--probe tiktok --term <kata>`. TikTok sering menampilkan captcha/verifikasi pada browser otomatis: statusnya `blocked`. **Belum teruji pada TikTok asli.**
- **X (Twitter)**: sesi dibuat dengan `python3 tools/social_crawl.py --login x --out x.json` (di komputer Anda, login manual termasuk verifikasi), lalu unggah ke `data/social_session/x.json` dan `chmod 600`. Pencarian memakai tab *Terbaru* (`f=live`); teks, akun, tanggal terbit (atribut waktu, cadangan dari ID tweet), serta **suka dan balasan** dibaca dari kartu hasil. **💬 Crawl komentar** pada tweet mengambil balasan di bawah tweet (berhenti di bagian rekomendasi "Discover more"; maks. 300). Uji: `--probe x --term <kata>` dan `--probe-post <tautan tweet>`. X sering membatasi akun otomatis (verifikasi, batas permintaan): statusnya `blocked`. **Belum teruji pada X asli.**
- **Login X/TikTok dibatasi** ("Kami membatasi proses masuk Anda sementara waktu"): `--login` kini memakai **Google Chrome asli** di komputer Anda (dibuka biasa, profil terpisah `social_login_profile/<platform>`, sesi diambil lewat CDP) sehingga jauh lebih jarang dibatasi daripada Chromium Playwright. Opsi: `--chrome-path <lokasi chrome>`, `--no-chrome` (Chromium Playwright), `--port <port>`. Tutup jendela Chrome lain bila perintah gagal membuka. Tetap tidak ada jaminan: pembatasan juga dinilai dari IP/akun; tunggu beberapa jam bila sudah terlanjur dibatasi. Cookie sesi bisa tidak berlaku bila dipakai dari IP server yang sangat berbeda.
- Tes: `php tools/tests/test_social_crawl.php .`, `php tools/tests/test_project_run_social.php .`, `python3 tools/tests/test_social_crawl.py` (memakai halaman tiruan; DOM asli Threads/Facebook/TikTok/X belum teruji).

### TikTok: Pydoll + Chrome Linux + VNC
TikTok kini dikerjakan `tools/tiktok_pydoll.py` (Pydoll + Google Chrome asli di layar virtual Xvfb). Platform lain tetap Playwright.

1. Pasang sekali sebagai root: `bash deploy/install_tiktok.sh` (Xvfb, x11vnc, noVNC, fluxbox, Google Chrome, Pydoll, layanan `analisaas-tiktok`). Isi `COMMENTS_PYTHON` di `.env` dengan python venv.
2. Lihat layar Chrome lewat popup **🖥 Layar VNC** di dashboard (lihat di bawah), atau lewat terowongan SSH: `ssh -L 6099:127.0.0.1:6099 root@IP`, buka `http://127.0.0.1:6099/vnc.html`, kata sandi: `data/tiktok_vnc.pass`. Klien VNC biasa: terowongkan port 5999.
3. Sesi login: login akun khusus langsung di layar VNC **atau** unggah `data/social_session/tiktok.json` (cookie diimpor otomatis).
4. Tandai siap: `sudo -u <user situs> -H <venv>/bin/python tools/tiktok_pydoll.py login-check`.
5. Cek: `php cron.php social check`. Log layanan: `journalctl -u analisaas-tiktok -f`; log Chrome: `data/tiktok_chrome.log`.

- **Hemat RAM**: layanan menjaga layar + VNC tetap hidup, tetapi Chrome hanya dinyalakan saat crawl TikTok, `login-check`, atau layar VNC dibuka; ditutup setelah menganggur `TIKTOK_IDLE_CLOSE` detik (cookie login tetap tersimpan). `TIKTOK_KEEP_CHROME=1` = selalu hidup.
- **Jumlah hasil pencarian TikTok**: hasil dimuat sambil digulir, maks. `TIKTOK_SEARCH_LIMIT` (200) per kata kunci dalam `TIKTOK_SEARCH_SECONDS` (90) detik. Hasil yang teksnya tidak memuat kata kunci project dibuang (jumlahnya tercatat di log Run); `TIKTOK_KEEP_ALL=1` memakai semuanya.
- **Komentar TikTok**: centang video TikTok di dashboard Project lalu **💬 Crawl komentar**. Selalu memakai **Pydoll** (bila Pydoll tidak terbaca oleh `COMMENTS_PYTHON`, job gagal dengan pesan yang jelas). Komentar dan balasan dibaca dari jawaban API halaman video, lalu tampilan halaman, lalu diminta langsung ke API komentar TikTok dari Chrome bila belum lengkap; maks. `TIKTOK_COMMENT_LIMIT` (300) per video. Bila komentar ada tetapi tidak terbaca, statusnya **error** beserta sebabnya. Diagnosa: `sudo -u mastio -H /opt/analisaas-venv/bin/python tools/social_crawl.py --probe-post <tautan video>`. **Belum teruji pada TikTok asli.**
- Komentar tidak terbaca dari dashboard: tangkapan layar kegagalan terakhir tersimpan di `data/social_debug/`.
- **TikTok menolak halaman** (`ERR_HTTP_RESPONSE_CODE_FAILURE`): crawler mampir ke beranda dan mencoba sekali lagi. Bila beranda juga ditolak atau kodenya 403/429, crawl TikTok dijeda `TIKTOK_COOLDOWN` detik (600). Cari sebabnya: `sudo -u mastio -H /opt/analisaas-venv/bin/python tools/tiktok_pydoll.py diagnose <tautan video>` (hasilnya membandingkan profil crawler dengan jendela tamu, lalu memberi kesimpulan).
- **Buat profil TikTok baru** (hanya bila diagnosa menyarankan): `sudo systemctl stop analisaas-tiktok`, lalu di folder situs `mv data/tiktok_profile data/tiktok_profile.lama` dan (bila ada) `mv data/social_session/tiktok.json data/social_session/tiktok.json.lama`, `sudo systemctl start analisaas-tiktok`, login lewat Layar VNC, lalu `... tiktok_pydoll.py login-check`.
- **Muat ulang otomatis**: tab tertutup/crash dibuka lagi, Chrome mati dinyalakan ulang, halaman kosong/galat dimuat ulang.
- **Captcha tidak diselesaikan otomatis**: crawler menunggu `TIKTOK_CAPTCHA_WAIT` detik supaya Anda menyelesaikannya lewat VNC; bila tidak, status `blocked`.
- Tanpa layanan systemd, crawler tetap bisa menyalakan Xvfb + Chrome sendiri (tanpa VNC) lalu menutupnya.
- **Keamanan**: port debug Chrome (9333) hanya di 127.0.0.1, tetapi user lain **di server yang sama** bisa menyambung ke sana. Bila server dipakai situs/user lain, batasi: `iptables -A OUTPUT -o lo -p tcp --dport 9333 -m owner ! --uid-owner <user situs> -j REJECT` (simpan dengan iptables-persistent). Jangan membuka port 5999/6099/9333 di firewall.
- Tes (butuh Chrome + Xvfb): `<venv>/bin/python tools/tests/test_tiktok_pydoll.py`.

### Popup "Layar VNC" (khusus administrator utama)
Tombol hanya tampil untuk akun `admin` + `ADMIN_PASSWORD`; akun lain (termasuk administrator tambahan) ditolak server.

1. CloudPanel → situs → **Vhost**: tempel isi `deploy/nginx-tiktok-vnc.conf` ke blok `server` HTTPS, di atas `location /` (sesuaikan alamat `127.0.0.1:8080` dengan Vhost Anda), lalu simpan.
2. Muat ulang dashboard (Ctrl+F5), klik **🖥 Layar VNC**. Kata sandi VNC terisi otomatis.
3. Tutup popup bila selesai. Selama terbuka, Chrome TikTok tetap hidup dan sambungan tetap ada walau Anda keluar akun di tab lain.

Jangan meneruskan port 6099 di Nginx tanpa baris `auth_request`.

### Antrian browser
Crawler Playwright (Threads, Facebook, X, Instagram) dan Pydoll (TikTok) bergantian: hanya satu yang memakai browser pada satu waktu, sesuai urutan kedatangan.
- Crawl komentar memberi giliran setiap ≥2 postingan bila ada yang menunggu; postingan yang belum dikerjakan kembali ke antrian.
- ▶ Run menunggu maks. `BROWSER_QUEUE_WAIT` (bawaan 420 detik), komentar 900 detik. Lewat batas itu pencarian dilewati; komentar tetap menunggu (tombol Lanjutkan atau cron).
- Matikan dengan `BROWSER_QUEUE=0`. Tes: `python3 tools/tests/test_browser_queue.py` dan `php tools/tests/test_browser_queue.php .`

## Pemulihan otomatis & kecepatan
- **Model AI**: timeout, server sibuk, dan batas laju dicoba ulang; model yang tidak tersedia diganti model cadangan (`AI_RETRIES`, `*_MODEL_FALLBACK`). Cek: `php cron.php ai status`, segarkan: `php cron.php ai refresh`. Kuota/saldo habis dan key salah tidak diulang.
- **Dashboard**: data dimuat bersamaan, respons API dikompres gzip, permintaan baca yang gagal diulang otomatis, dan halaman disegarkan saat Anda kembali ke tab (tidak saat sedang mengisi sesuatu).

## Perubahan terbaru
Log lengkap setiap update (termasuk daftar file berubah / ditambah): **`CHANGELOG.md`**.
- **Crawl komentar Instagram + wordcloud komentar (di dashboard Project)**: centang kotak di kiri judul postingan Instagram pada daftar berita & postingan (maks. 20 sekali crawl), lalu klik **💬 Crawl komentar** pada bar yang muncul di bawah. Postingan masuk antrian dan dikerjakan satu per satu di server oleh `tools/instagram_comments.py` (Playwright + Chromium headless, membaca komentar publik halaman postingan). Hasil tampil di sebelah kanan **Hashtag cloud isu**: wordcloud komentar berwarna sesuai sentimen (klik kata untuk membuka & memfilter daftar komentar), lalu dua bagian yang bisa diminimalkan: status crawl per postingan (selesai / kosong / gagal + persentase komentar positif/netral/negatif) dan daftar komentar. Sentimen komentar = perkiraan berbasis kamus kata (bukan AI) dan bisa dikoreksi manual lewat kolom Sentimen di daftar komentar (tersimpan; `POST projects/{slug}/comments` dengan `{sentiment_of, value}`). Komentar disimpan per postingan (tabel `comment_jobs`, `source_comments`), crawl ulang tidak menggandakan. Postingan yang dihapus dari project (🗑) tidak ikut tampil. API: `GET projects/{slug}/comments`, `POST projects/{slug}/comments` dengan body `{ids:[...]}` (atau `{resume:true}` untuk melanjutkan antrian macet). Tes: `php tools/tests/test_project_comments.php .`
  **Pasang di server** (sekali): `pip install -r tools/requirements.txt`, `python3 -m playwright install chromium`, `python3 -m playwright install-deps chromium` (sebagai root), isi `COMMENTS_PYTHON` / `COMMENTS_BROWSERS_PATH` di `.env` bila perlu (lihat `.env.example`), lalu cek: `php cron.php comments check`. Tambahkan cron agar antrian macet tetap berjalan: `*/10 * * * * /usr/bin/php8.3 .../cron.php comments`. Instagram dapat menolak/menahan akses tanpa login; hasil pada situs nyata belum bisa diuji dari lingkungan pengembangan.
- **Hapus link tidak relevan dari project (khusus administrator)**: tombol **🗑** di tiap baris daftar berita & postingan dashboard Project, untuk artikel/postingan yang ikut ter-crawl karena hashtag / kata kunci yang sama tetapi tidak relevan. Link itu tidak lagi dihitung di project tersebut dan tidak muncul lagi walau ter-crawl ulang atau ditandai ulang (tabel `project_excluded`, per project). Sumbernya tidak dihapus dari Analisaas (*Isu Terverifikasi* dan laporan tidak berubah). Pulihkan lewat **⚙ Kata kunci & hashtag → Link dihapus**. Tercatat di *Log perubahan*. API: `POST projects/{slug}/exclude` dengan body `{id}` atau `{id, restore: true}`. Tes: `php tools/tests/test_project_exclude.php .`
- **Kelola kata kunci & hashtag project (khusus administrator)**: tombol **⚙ Kata kunci & hashtag** di dashboard Project (samping ▶ Run). Tambah / hapus kata kunci (maks. 20 per subjek, 2–40 karakter) dan hashtag (maks. 20) langsung dari web; tersimpan ke `projects/<slug>/project.json`, data lama project langsung ditandai ulang, dan dipakai mulai Run / crawling berikutnya. Kata kunci masuk ke `keywords` + `search`; hashtag masuk ke `instagram.hashtags` + `keywords` (`#tag`). Setiap perubahan tercatat (siapa, kapan, apa) di tabel `project_changes` dan tampil sebagai *Log perubahan* di jendela yang sama. Peran User ditolak server (HTTP 403); tidak bisa diubah saat crawling berjalan (HTTP 409). API: `GET projects/{slug}/terms`, `POST projects/{slug}/terms` dengan body `{action: add|remove, subject, type: keyword|hashtag, value}`. Tes: `php tools/tests/test_project_terms.php .`
- **Tombol ▶ Run di dashboard Project**: crawling khusus project yang sedang dibuka, memakai kata kunci + hashtag terbaru di `projects/<slug>/project.json`. Media online = kueri `search` (Google News RSS + GNews + NewsAPI.org); media sosial = hashtag Instagram (Graph API) + AI web search (X, Facebook, Threads, TikTok, Instagram). Crawling mengikuti **Rentang waktu** yang dipilih di dashboard (hari kalender WIB, maks. 31 hari per Run): hanya berita/postingan yang terbit di dalam rentang itu yang diambil; Instagram dilewati bila rentang berakhir lebih dari 24 jam lalu (Meta hanya menyediakan 24 jam terakhir). Run ini tidak mengikuti toggle sumber di Pengaturan (cukup key-nya tersedia) dan tidak memakai / memulai jeda kuota. **Hasilnya langsung terverifikasi**: sumber baru berstatus `approved` dan menjadi isu di *Isu Terverifikasi* (kolom *Terverifikasi oleh*: `Otomatis (Run project)`), tanpa antrian approval. Sumber lama yang masih pending tidak disentuh. API: `POST projects/{slug}/run` dengan body `{from, to}` (YYYY-MM-DD). Tes: `php tools/tests/test_project_run.php .`
- **Sortir *Daftar isu · Instagram***: tombol **Recent** (waktu posting terbaru) dan **Top post** (suka + komentar, tertinggi ke terendah); angka suka/komentar tampil di tiap baris. Angka postingan yang sudah tersimpan diperbarui setiap crawling selama postingan masih muncul di `recent_media` Meta (24 jam pertama), setelah itu angkanya tetap.
- **Pengguna & peran**: dua peran. **Administrator** = semua fitur + Pengaturan + kelola pengguna (Pengaturan → *Pengguna & peran*: tambah, ubah, ganti password, nonaktifkan, hapus). **User** = memakai aplikasi (lihat, crawling, approval, laporan) dan di menu *Sumber Aktif* **hanya** boleh memilih sumber data yang diaktifkan; API key, koneksi, jadwal, data contoh, dan kelola pengguna ditolak server (HTTP 403), bukan hanya disembunyikan. Akun tersimpan di tabel `users` (password di-hash, dibuat otomatis). Login: isi username + password; **kosongkan username** untuk administrator utama (`ADMIN_PASSWORD` di `.env`, cara lama tetap berlaku). Menonaktifkan akun atau mengganti password langsung mengakhiri sesinya. Username `admin` dicadangkan untuk administrator utama.
- **Project (folder `projects/`)**: dashboard per project dengan tampilan persis `Dashboard_Analisis.html` (tab subjek, grafik sentimen, kartu, daftar isu, peta, mode terang/gelap), tetapi datanya dari Analisaas. Project pertama: `projects/kemenperin-sarmudji` (tab *Kemenperindustrian* dan *Sarmudji*). Buka `https://analisaas.iotomagz.com/project.html?p=kemenperin-sarmudji` atau menu **Project** di sidebar (login sama dengan Analisaas).
  - **Sumber data**: crawling, dedupe, klasifikasi AI (provinsi, kategori, sentimen), dan database SQLite yang sama. Berita/postingan yang memuat kata kunci subjek (`keywords` di `project.json`) otomatis ditandai ke subjek itu (tabel `source_subjects`), dari sumber mana pun. Sumber yang *ditolak* di Analisaas tidak tampil.
  - **Crawling khusus kata kunci**: langkah antrian baru *Project: kata kunci subjek* memakai Google News RSS (tanpa key) + GNews + NewsAPI.org bila key ada, dengan kueri `search` per subjek. Hasilnya selalu masuk (tidak dibuang ambang skor). Bisa dimatikan lewat setting `src_project` (default aktif). Tautan Google News adalah tautan pengalih ke artikel asli.
  - **Beda kecil dari file HTML**: kolom *Asal* dan modal titik grafik memakai 6 kelompok (**Berita online** + Instagram, Facebook, Threads, X, TikTok) karena mayoritas data berasal dari berita; peta HTML hanya punya 34 provinsi, jadi 3 provinsi Papua baru ditampilkan pada area *Papua* dan Papua Barat Daya pada *Papua Barat* (nama aslinya tetap tampil di daftar); isu bersifat *Nasional* tidak punya wilayah di peta, tetap dihitung di kartu dan grafik (ada catatan di bawah peta).
  - **Sentimen** berasal dari klasifikasi AI (berita secara umum, bukan khusus terhadap subjek). Klik sentimen pada daftar lalu ✓ untuk mengoreksi; tersimpan ke database lewat `PATCH sources/{id}` dan sentimen isu terkait dihitung ulang.
  - **Crawling Instagram (hashtag)**: langkah antrian *Instagram: hashtag subjek project* (`src/instagram.php`, setting `src_instagram`, default aktif bila token ada) memakai Instagram Graph API: `me/accounts` → `ig_hashtag_search` → `{hashtag-id}/recent_media`, mengikuti alur notebook *Trend Test Instagram*. Hashtag default project ini: `#kemenperin` (tab Menperin) dan `#sarmuji` (tab Sarmuji), diatur di `projects/<slug>/project.json` (`subjects.X.instagram.hashtags`). Isi `.env`: `INSTAGRAM_ACCESS_TOKEN` (wajib), `INSTAGRAM_ACCOUNT_ID` (opsional; kosong = dicari otomatis), `INSTAGRAM_GRAPH_VERSION` (default `v23.0`). Postingan masuk sebagai origin `Instagram` (antrian approval *media sosial*), maks. 100 per hashtag per crawling, caption jadi judul, jumlah suka/komentar ikut di cuplikan. Batasan Meta: hanya postingan publik 24 jam terakhir, maks. 30 hashtag unik per akun per 7 hari (ID hashtag di-cache di tabel `ig_hashtags`). Cek koneksi tanpa menyimpan data: `php cron.php instagram`, atau tombol *Uji* pada Pengaturan > Instagram.
  - **API**: `GET projects`, `GET projects/{slug}?hours=720`, `POST projects/{slug}/retag`. Tandai ulang data lama setelah mengubah kata kunci: `php cron.php retag`. Detail format: `projects/README.md`.
  - Tes: `php tools/tests/test_project.php .`
- **Send proses → ING Studio Ai**: di detail isu ada tombol **🚀 Send proses** (aktif setelah ringkasan selesai). Server mengirim judul, ringkasan, wilayah, kategori, sentimen, skor, dan maks. 8 sumber ke `{ING_STUDIO_URL}/api/inbox.php?a=receive` (header `X-Inbox-Token`), lalu membuka tab ING Studio di **Buat Konten Baru → Prompt & Tema** dengan form terisi. Setup: isi `ING_STUDIO_URL` dan `ING_STUDIO_TOKEN` (min. 32 karakter; sama persis dengan `inbox_token` di `app/config.php` ING Studio), lalu **Pengaturan → Koneksi layanan → ING Studio Ai → Uji**. API: `POST /issues/{id}/send-ing`. Tes: `php tools/tests/test_ing.php .`
- **Akun user (hanya lihat)**: isi `USER_PASSWORD` di `.env` (harus beda dari `ADMIN_PASSWORD`; kosong = dimatikan). Login memakai form yang sama; password menentukan peran. User hanya melihat Overview, Isu Terverifikasi, dan Laporan (boleh unduh). Menu Sumber Data, Pengaturan, tombol crawling, approval, buat ulang ringkasan, batalkan verifikasi, dan buat laporan disembunyikan **dan** ditolak server (HTTP 403) untuk user. Tombol *Keluar* di pojok kanan atas untuk ganti akun.
- **Pilih tanggal** (Isu Terverifikasi): kolom tanggal + tombol ◀ ▶ dan *Hari ini* untuk melihat isu pada hari kalender WIB tertentu (peta ikut). API: `/issues?date=YYYY-MM-DD` dan `/map?date=YYYY-MM-DD`. Saat tanggal dipilih, filter rentang jam dinonaktifkan.
- **Cek silang antar sumber (anti duplikat)**: setiap batch hasil sebuah sumber dibandingkan dengan (a) semua tautan yang sudah ada di database atau pernah diproses crawling sebelumnya (tabel `seen`, termasuk item yang dibuang karena skor rendah) dan (b) item yang sudah dibawa sumber lain pada crawling yang sama. Dua lapis kunci: **tautan** (abaikan http/https, `www`/`m`/`amp`, fragmen, parameter pelacak, `page=all`, slash akhir; berlaku selamanya) dan **situs + judul** (menangkap artikel sama dengan URL berbeda, mis. Antara nasional vs Antara daerah; berlaku 3 hari, `TITLE_DUP_DAYS`, agar judul rutin seperti "Prakiraan cuaca hari ini" tidak terblokir selamanya). Judul sama di **media berbeda** tetap dihitung terpisah (itu sinyal "ramai"). Bila duplikat berasal dari Google Trends, sinyal tren digabung ke item yang sudah ada, sehingga skor tidak turun. Item skor-rendah boleh masuk lagi hanya bila kini membawa sinyal tren. Log crawling mencatat per sumber: `N item mentah → X baru, Y duplikat (… di database, … dari sumber lain)`. Migrasi otomatis saat pertama dibuka: kunci dihitung dari semua sumber yang sudah ada.
- **Antrian & jeda hanya dari sumber yang diaktifkan**: nomor urut di Pengaturan mengikuti sumber yang dicentang + pratinjau antrian langsung. Sumber dianggap **sukses** bila mengembalikan minimal 1 item; error (key salah / kuota habis / semua permintaan gagal) kini **tidak** memulai jeda, jadi sumber itu dicoba lagi di crawling berikutnya.
- **AI untuk ringkasan isu per provinsi**: Pengaturan punya tombol aktivasi **Gemini** dan **OpenAI**. Provider terdeteksi otomatis: dipakai bila tombolnya menyala **dan** API key-nya terisi. Bila keduanya aktif, urutan mengikuti `AI_PROVIDER` (`gemini` mendahulukan Gemini; selain itu OpenAI dulu) dan provider kedua jadi cadangan bila yang pertama error. Tidak ada provider aktif = ringkasan sederhana tanpa AI. Provider pembuat ringkasan tampil di detail isu (kolom `issues.summary_by`). Klasifikasi & web search tetap memakai logika `AI_PROVIDER` lama.
- Tes baru: `php tools/tests/test_dedupe.php .` (memakai salinan sementara, database asli tidak tersentuh).
- **Google Trends**: kolom *Sumber* kini berisi **tautan berita asli** (SerpApi `google_trends_news`), bukan halaman Google Trends. Tren tanpa tautan berita dilewati. Biaya: 1 panggilan SerpApi per tren, `TRENDS_PER_GEO` = 10 tren teratas per wilayah (`src/collectors.php`).
- **Filter waktu** (Isu Terverifikasi, Sumber Data, Media Sosial): 12 jam, 24 jam, 3 / 7 / 14 / 30 hari, Semua. Waktu isu = terbitan berita terbarunya (bukan saat disetujui). Peta ikut filter.
- **Provinsi tidak bocor**: nama provinsi yang memuat provinsi lain ("Kepulauan Riau" vs "Riau", Papua*, Maluku Utara) dicocokkan terpanjang dulu; hint dari query per provinsi tidak mengalahkan teks berita; satu isu = satu provinsi (sumber lintas provinsi tidak digabung).
- **Tambah banyak feed RSS sekaligus**: `php cron.php feeds sync` membaca `tools/feeds_import.json` (atau berkas JSON lain: `feeds sync berkas.json`), menguji tiap feed, menambah yang aktif ke `data/feeds.json` (cadangan `feeds.json.bak`), melewati yang sudah ada, dan mencari pengganti aktif bila sebuah feed mati. Tambahkan `dry` untuk uji tanpa menyimpan. `php cron.php feeds check` menguji semua feed yang terpasang. `php cron.php feeds remove <url>` menghapus sebuah feed (cadangan `feeds.json.bak`). Jalankan sebagai user situs. Tes: `php tools/tests/test_feeds_sync.php .`
- **Antrian crawling**: sumber yang diaktifkan dijalankan berurutan dari jatah gratis terbesar ke terkecil (RSS → Firecrawl → NewsAPI.org → GNews → Google Trends → GNews per provinsi → Trends per provinsi → AI Web Search → media sosial AI). Sumber berkuota yang baru sukses di-crawl dilewati selama jeda (Pengaturan, default 120 menit; RSS 15 menit); Shift+klik "Jalankan crawling" mengabaikan jeda. Tautan yang sudah ada tidak diproses ulang (lihat *Cek silang* di atas).
- **Isu gabungan**: tautan bertopik sama (satu cluster) menjadi satu isu dengan daftar tautan; tautan baru dengan topik sama ditambahkan ke isu 3 hari terakhir. Isu lintas provinsi muncul di tiap provinsi terkait, dan saat difilter provinsi hanya tautan provinsi itu yang tampil.
- **API key dari web**: panel "API key & model" di Pengaturan menulis langsung ke `.env` (nilai key tidak pernah ditampilkan kembali). Di hosting wajib mengisi `ADMIN_PASSWORD` dulu.
- **Model Gemini**: default `gemini-3.5-flash-lite` / `gemini-3.8-flash`. Bila model 404 (dipensiunkan / tidak tersedia untuk key), sistem otomatis memilih model flash stabil yang tersedia lewat ListModels.
- **Pencarian media sosial via AI** (opsional, Pengaturan > `src_social`): OpenAI (`web_search`, dibatasi ke domain platform) atau Gemini (Google Search) mencari postingan *publik* yang terindeks. Ini bukan crawler: akun privat atau konten di balik login tidak terjangkau, dan hasilnya perlu diverifikasi lewat approval seperti biasa.
- **Media Sosial** (Facebook, Instagram, Threads, TikTok, X): menu terpisah dari Sumber Data, tetapi isu hasil approval masuk ke Isu Terverifikasi dan laporan yang sama. Platform dicatat di kolom `sources.origin` (daftar `SOCIAL` di `src/config.php`). **Collector pengambil datanya belum ada** (menunggu pilihan penyedia data).
- **NewsAPI.org** jadi sumber tersendiri (`NEWSAPI_KEY`, toggle di Pengaturan), tidak lagi sekadar pengganti GNews. NewsAPI tidak mendukung `language=id`, maka dipakai `country=id` (headline) + `domains=` media Indonesia (`NEWSAPI_DOMAINS`).
- Kartu di Overview bisa diklik ke halaman terkait; ditambah kartu *Isu media sosial tertangkap*.

## Yang belum terbukti (tidak bisa diuji tanpa internet/key)
RSS (URL kandidat; uji lewat Pengaturan), field SerpApi Trends, nama model OpenAI, GPT web search. Detail sama seperti README versi Python. Ambang skor default 35.

## Batasan beta
SQLite (bukan MySQL/Postgres), satu admin, klaster isu via label GPT/kemiripan judul, hanya satu crawling berjalan pada satu waktu.

## Tambahan 2026-12-02: YouTube, hapus massal, rangkuman isu, penjadwal

- **YouTube (API v3)** `src/youtube.php`: langkah antrian *YouTube* pada Run project mencari video lewat `search.list` (kata kunci project), plus daftar video kanal bila `youtube.channels` diisi di `projects/<slug>/project.json`. Komentar diambil lewat `commentThreads.list` di antrian komentar yang sama (tanpa Playwright). Isi `YOUTUBE_API_KEY` (lihat `.env.example`). Kuota dihitung per hari (zona Pasifik, sama seperti Google) dan dibatasi `YOUTUBE_DAILY_UNITS`.
- **Hapus massal**: kotak centang + ikon keranjang di kolom *Sentimen* (administrator). API: `POST /projects/{slug}/exclude {"ids":[...]}`.
- **Rangkuman isu**: klik Top Isu -> `POST /projects/{slug}/topic` membuat rangkuman (apa yang terjadi, dampak, rekomendasi) dengan AI Gemini/OpenAI yang aktif; tersimpan di tabel `project_topic_summaries`. Tanpa API key AI dipakai versi sederhana.
- **Penjadwal**: satu baris cron untuk jadwal crawling project dan crawl komentar: `*/5 * * * * php8.3 /path/cron.php tick >> /path/data/cron.log 2>&1`. Atur di Pengaturan > *Jadwal crawling project & komentar*. Cek manual: `php cron.php tick`.
- Uji: `php tools/tests/test_features.php .`

## Tambahan 2026-12-03: Threads lewat API resmi

- `src/threads.php`: langkah antrian *Threads (Threads API)* pada Run project mencari postingan publik per kata kunci dan topic tag subjek (`GET graph.threads.net/v1.0/keyword_search`), balasan postingan lewat `/{id}/conversation`. Isi `THREADS_ACCESS_TOKEN` (token Threads, **bukan** token Instagram). Bila token terisi, pencarian Threads lewat browser dilewati (kecuali `THREADS_SCRAPE_ALSO=1`); balasan postingan yang ID-nya tidak dikenal API otomatis dikerjakan crawler browser.
- `src/facebook.php`: langkah antrian *Facebook Halaman (Graph API)* membaca postingan Halaman yang didaftarkan di `projects/<slug>/project.json` (`"facebook": {"pages": ["username", "https://facebook.com/nama", "ID"]}`); yang memuat kata kunci subjek masuk sebagai Facebook. Komentar lewat `/{post-id}/comments`. Token: `FACEBOOK_ACCESS_TOKEN` (cadangan `INSTAGRAM_ACCESS_TOKEN`). Facebook tidak punya pencarian kata kunci lewat API; pencarian kata kunci lewat browser tetap berjalan. `META_APP_SECRET` (opsional) menambahkan `appsecret_proof` ke panggilan Instagram dan Facebook.
- Kuota pencarian Meta ± 500 kueri/7 hari dicatat di tabel `th_calls` dan dibatasi `THREADS_WEEKLY_QUERIES` (bawaan 450). Token 60 hari diperpanjang otomatis oleh `php cron.php tick`.


## Crawling browser: sumber & kecepatan scroll
Threads dan Facebook memakai crawler browser (Playwright) secara bawaan; API resmi aktif hanya bila `THREADS_USE_API=1` / `FACEBOOK_USE_API=1`. Opsi `SOCIAL_SCROLLS`, `SOCIAL_SCROLL_WAIT_MS`, `SOCIAL_SCROLL_PX`, `SOCIAL_COMMENT_SCROLLS` (Pengaturan → Crawling browser) mengatur seberapa dalam dan pelan halaman di-scroll. Hapus project ada di Pengaturan → Hapus project (administrator utama).
