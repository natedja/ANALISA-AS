# Log update Analisaas

Catatan setiap perubahan kode. **Aturan:** setiap update menambah satu entri baru di paling atas, berisi tanggal, ringkasan perubahan, daftar **file berubah** dan **file ditambah**, serta langkah deploy bila ada.

---

## 2026-12-09 (malam 2) — Setujui / Tolak / Hapus terpilih di Media online & Media sosial

### Perbaikan
- **Setujui terpilih** dan **Tolak terpilih** sebelumnya hanya memproses sumber berstatus *Menunggu*, sehingga pada filter *Disetujui* / *Ditolak* tidak terjadi apa-apa (pesan "N sumber ditolak" juga tidak sesuai kenyataan). Sekarang:
  - Setujui: memproses yang *Menunggu* dan yang sebelumnya *Ditolak*; yang sudah disetujui dilewati.
  - Tolak: memproses yang *Menunggu* dan yang sudah *Disetujui* (dilepas dari isunya; isu yang jadi kosong dihapus, sisanya dihitung ulang); yang sudah ditolak dilewati.
  - Pesan hasil menyebut jumlah yang benar-benar diproses dan yang dilewati.

### Fitur baru
- **Hapus terpilih** (khusus administrator): hapus permanen sumber terpilih beserta tautan isu, komentar, antrian crawl komentar, dan keterkaitan project. Ada konfirmasi. Kunci dedupe tetap disimpan, jadi tautan yang sama tidak masuk lagi saat crawling.
- Tombol aksi massal jadi **ikon saja** (✓ setujui, ✕ tolak, ⛓ gabung, 🗑 hapus), nonaktif bila belum ada yang dicentang (gabung butuh minimal 2).
- Aksi per baris & per grup topik: ✓ tampil bila belum disetujui, ✕ tampil bila belum ditolak (sebelumnya hanya untuk yang *Menunggu*).

### Diuji
`php -l` untuk `api.php` & `pipeline.php`; uji fungsi di SQLite sementara: setujui → tolak (tautan isu terlepas) → hapus (isu kosong ikut terhapus). `node --check` untuk skrip dashboard.

### File berubah
| File | Perubahan |
|---|---|
| `public/api.php` | `sources/approve` & `sources/reject` diperluas, endpoint baru `sources/delete` |
| `src/pipeline.php` | fungsi baru `sources_detach()` dan `sources_delete()` |
| `public/index.html` | bar aksi massal ikon, `bulkDelete`, pesan hasil, aksi per baris/grup |
| `CHANGELOG.md` | entri ini |

### File ditambah
Tidak ada.

### Deploy
Unggah `public/api.php`, `src/pipeline.php`, dan `public/index.html`, lalu Ctrl+F5.

---

## 2026-12-09 (malam) — Export laporan memuat semua data, bukan hanya yang sedang dibuka

### Perubahan
- Export PDF/PowerPoint sekarang **tidak bergantung pada tampilan yang sedang dibuka**. Saat Export ditekan, dashboard memotret ulang semua bagian di belakang layar, lalu mengembalikan tampilan pengguna seperti semula:
  - **Tracking Isu** selalu versi semua isu subjek · media sosial (bukan topik/mode yang sedang dipilih).
  - **Jaringan komentar 3D** (halaman baru) dengan semua platform: jumlah komentar, komentator, pengunggah, penghubung, dan daftar 8 akun penghubung / komentator teraktif.
  - **Hashtag cloud, wordcloud judul & komentar** memakai versi "Semua" (bukan Top 10), **peta** memakai mode sentimen dominan.
  - **Rangkuman tiap Top isu** (halaman baru, 1 per isu, maks. 10): apa yang terjadi, dampak, rekomendasi (AI, memakai cache server; isu yang belum pernah dibuka dibuatkan rangkumannya saat export), sentimen media sosial & media massa, sebaran per platform, media massa teratas, akun teratas.
- Tombol Export menampilkan progres "Rangkuman isu i/n…" saat menyiapkan rangkuman.
- Catatan metodologi ditambah keterangan jaringan komentar dan rangkuman AI.

### Diuji
Chrome headless dengan data contoh dan perekam perintah gambar: semua tampilan terpotret, tampilan pengguna kembali seperti semula, laporan berisi halaman per isu dan halaman jaringan komentar, tanpa error JS.

### File berubah
| File | Perubahan |
|---|---|
| `public/export.js` | `expTopics()`, `expSums()`, `expShots()`, halaman "Isu #n" dan "Jaringan komentar" di `expDeck()`, Tracking Isu tetap semua isu, progres tombol |
| `public/index.html` | `pjNet3()` menyimpan ringkasan jaringan di `PJ.netInfo` untuk export |
| `CHANGELOG.md` | entri ini |

### File ditambah
Tidak ada.

### Deploy
Unggah `public/index.html` dan `public/export.js`, lalu Ctrl+F5.

---

## 2026-12-09 (lanjutan) — Jaringan komentar jadi mode 3D di Tracking Isu

### Perubahan
- Bagian "Jaringan komentar" yang terpisah di bawah visual dihapus. Sekarang dibuka lewat **tombol ikon jaringan** di kanan "Semua sumber" (klik lagi, atau klik "Media sosial"/"Semua sumber", untuk kembali ke tracking biasa).
- Dalam mode jaringan muncul **filter platform berbasis ikon**: Instagram, Facebook, TikTok, Threads, X, YouTube, Media online (aktif/nonaktif, minimal satu aktif).
- Visual memakai **gaya 3D Interstellar yang sama** (latar bintang, orbit putus-putus, perspektif, putar otomatis, seret untuk memutar, + / − / Reset): planet = akun pengunggah (warna platform, ukuran = komentar diterima), bulan = komentator yang mengorbit planetnya, **oranye = penghubung** (komen di ≥2 akun) yang terletak di antara planet-planetnya, garis = komentar. Arahkan kursor ke titik untuk menyorot keterkaitannya; klik untuk membuka akunnya.
- Panel kanan di mode jaringan: jumlah komentar, komentator, pengunggah, akun penghubung, yang paling banyak dikomentari, komentator teraktif, dan daftar 10 akun penghubung.

### Diuji
Chrome headless dengan data contoh: mode jaringan, filter platform, zoom, dan kembali ke tracking biasa tanpa error JS.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | tombol `pjOrSrc` data-v="net", `#pjNetF`, `PJ_NETP`/`PJ_NETI` (ikon), `pjNet3()`, aksi `pjNetPl`, `pjOrigin()` beralih mode; `pjNet()` & markup `#pjNetSvg` lama dihapus |
| `CHANGELOG.md` | entri ini |

### File ditambah
Tidak ada.

### Deploy
Unggah `public/index.html`, lalu Ctrl+F5.

---

## 2026-12-09 — Grafik rangkuman isu, daftar post per akun, jaringan komentar

### Perubahan
- **Media sosial · mention & engagement per platform**: bar sentimen diganti **grafik donat** (Sentimen dan Engagement per platform, angka total di tengah, hover untuk detail) + **bar horizontal bergradien** per platform (panjang = jumlah postingan) dengan ringkasan ▲ positif · ● netral · ▼ negatif.
- **Media massa · artikel terbanyak per media**: donat sentimen + **peringkat media** (nomor, bar bergradien). Tampil 8 media teratas, sisanya di "+ N media lainnya".
- Animasi masuk (donat berputar, bar memanjang) hanya saat topik dibuka, tidak berulang saat data diperbarui; mati bila "kurangi gerakan" aktif.
- **Akun media sosial yang terdeteksi…**: lingkaran inisial dihapus (diganti garis warna platform di kiri kartu). **"Postingan terkait : N Post" bisa diklik** untuk membuka daftar postingan akun itu (judul tertaut, waktu, sentimen, engagement); kartu yang dibuka melebar penuh.
- Panel topik: **tabel Judul/Wilayah/Asal/Kategori/Sentimen + tombol Kolom dihapus**; tombol "Tutup daftar" jadi ikon ✕.
- **Tracking Isu → Jaringan komentar** (baru, di bawah visual 3D): grafik jaringan akun pengunggah (lingkaran besar, warna platform) dan akun yang berkomentar (titik kecil), garis = komentar. Akun yang berkomentar di ≥2 akun ditandai **oranye** (penghubung) dan didaftar di bawah grafik. Arahkan kursor/fokus ke titik untuk menyorot keterkaitannya; klik untuk membuka akunnya. Mengikuti pilihan topik & sumber di panel Tracking Isu. Data dari komentar yang sudah dicrawl.

### Diuji
Chrome headless dengan data contoh: donat, bar, buka/tutup daftar post per akun, dan jaringan komentar tampil tanpa error JS.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | CSS `.pj-viz/.pj-dn/.pj-dl/.pj-hr/.pj-akb/.pj-akl/.pj-net`, `pjDonut()`/`pjDnLeg()`/`pjDnFig()`/`pjSnt()`, `pjSumStatHtml()`, kartu akun di `pjAcctHtml()`, aksi `pjAk`, `pjTpList()` tanpa tabel, `pjNet()` + markup `#pjNetSvg` |
| `CHANGELOG.md` | entri ini |

### File ditambah
Tidak ada.

### Deploy
Unggah `public/index.html`, lalu Ctrl+F5.

---

## 2026-12-08 (malam) — "Tracking Isu" 3D yang bisa diputar

### Perubahan
- Judul panel **"Asal-muasal Isu · Interstellar" → "Tracking Isu"**; label kartu **"Akun asal · pertama mengunggah" → "Akun pertama upload"** (juga di tooltip, catatan, dan halaman export).
- Visual menjadi **3D**: tiap akun diletakkan di ruang (jarak dari pusat = selisih waktu terhadap akun pertama upload; arah = sektor platform; ketinggian tetap per akun) dan digambar dengan perspektif (titik dekat lebih besar & terang, urutan depan-belakang benar).
  - **Seret** (mouse/jari) untuk memutar; tombol panah keyboard saat visual difokuskan.
  - Tombol **⟳ Putar** (putar otomatis pelan, bawaan; mati bila pengguna memilih "kurangi gerakan" di sistem), **+ / −** zoom, **Reset**.
  - Klik titik tanpa menyeret tetap membuka postingan pertama akun; selesai menyeret tidak memicu klik.
  - Putar otomatis berhenti saat tab disembunyikan atau pindah halaman.
- Export PDF/PPT memotret sudut pandang 3D saat tombol Export ditekan.

### Diuji
Di Chrome headless dengan data contoh: tampil tanpa error, putar otomatis, seret memutar, zoom, klik titik membuka tautan.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | label, kontrol 3D, `pjOr3*`, penggambaran 3D di `pjOrigin()`, CSS kursor/sentuh |
| `public/export.js` | judul halaman "Tracking Isu", label "AKUN PERTAMA UPLOAD" |
| `CHANGELOG.md` | entri ini |

### Deploy
Unggah `public/index.html` dan `public/export.js`, lalu Ctrl+F5.

---

## 2026-12-08 (sore) — Export project ke PDF / PowerPoint

### Fitur baru
Tombol **Export** (bergradien) di banner, **tepat di kiri "● LIVE | Run terakhir"**, hanya tampil di halaman Project. Menu berisi **Laporan PDF** dan **PowerPoint (.pptx)**.
Isi laporan mengikuti subjek, grup, dan periode yang sedang dipilih (10 halaman, 16:9):
1. Sampul gelap (nama project, subjek, periode, 4 angka kunci)
2. Ikhtisar: 5 kartu KPI + perbandingan periode sebelumnya, sebaran per platform, komposisi sentimen
3. Tren sentimen (grafik dashboard) + total, puncak
4. Peta sebaran wilayah + provinsi teratas
5. Top isu (10 topik, sebaran sentimen)
6. Asal-muasal isu · Interstellar (visual + akun asal + 8 akun berikutnya)
7. Hashtag cloud + hashtag teratas
8. Wordcloud judul (+ komentar bila ada)
9. Postingan media sosial teratas (tautan bisa diklik)
10. Catatan metodologi

### Cara kerja
- Dibuat di browser; grafik diambil dari SVG dashboard (warna tema diubah jadi PNG). Tidak ada endpoint/tabel baru.
- Pustaka **jsPDF 2.5.1** / **PptxGenJS 3.12.0** dimuat dari cdn.jsdelivr.net **hanya saat tombol dipakai** (butuh internet di browser pengguna).
- PDF memakai font standar: karakter di luar Latin (emoji, aksara non-Latin pada nama akun) tidak tampil di PDF; di PowerPoint tetap tampil.
- Perhitungan asal-muasal dipindah ke `pjOrData()` supaya panel dan export memakai hasil yang sama.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | tombol + menu Export di banner, CSS `.exp*`, `<script src="export.js">`, aksi `expMenu`/`expDo`, `expSync()` saat ganti halaman, `pjOrData()` |
| `CHANGELOG.md` | entri ini |

### File ditambah
| File | Isi |
|---|---|
| `public/export.js` | modul export (tata letak laporan, konversi grafik, PDF/PPTX) |

### Deploy
Unggah `public/index.html` dan `public/export.js`, lalu muat ulang dashboard (Ctrl+F5).

---

## 2026-12-08 (siang) — Panel "Asal-muasal Isu · Interstellar" (akun pertama yang mengunggah)

### Fitur baru
Panel baru di dashboard Project, **tepat di bawah Ikhtisar**, untuk mendeteksi akun yang pertama mengunggah sebuah isu dan urutan penyebarannya.
- **Visualisasi Interstellar**: akun asal di pusat; akun lain mengorbit dengan jarak = selisih waktu unggahan pertamanya terhadap akun asal (cincin 1 jam, 6 jam, 1 hari, 3 hari, 7 hari, ...); sektor = platform (warna sama dengan kartu platform); ukuran titik = jumlah postingan + engagement. 12 akun terawal dihubungkan ke pusat; 10 terawal diberi nomor. Klik titik membuka postingan pertama akun itu. Maks. 160 akun paling awal digambar.
- **Kartu akun asal**: nama akun (tautan profil), platform, waktu unggahan pertama (WIB), judul/teks postingan pertama, jumlah postingan, engagement, sentimen dominan, serta catatan bila ada akun lain pada menit yang sama.
- **Ringkasan penyebaran**: jumlah akun yang ikut mengunggah, waktu sampai 10 akun, dan akun dengan engagement terbesar.
- **Daftar 10 akun pertama** beserta selisih waktunya dari akun asal.
- **Filter**: topik isu (Top isu) atau semua isu subjek; sumber *Media sosial* (bawaan) atau *Semua sumber* (termasuk media online). Mengikuti rentang tanggal, subjek, dan grup yang dipilih.

### Cara kerja dan batasan
- Dihitung di browser dari data project yang sudah dimuat (tidak ada endpoint/tabel baru). Akun dibaca dengan `pjAcct()` yang sudah ada (alamat postingan / nama akun).
- "Akun asal" = unggahan paling awal **pada data yang sudah dicrawl**, belum tentu sumber pertama di internet. Postingan tanpa nama akun (mis. hashtag Instagram yang akunnya belum terbaca karena HTTP 429) dan tanpa waktu terbit tidak ikut dihitung; jumlahnya ditampilkan di bawah panel.
- Desain visual mengacu pada konsep, bukan salinan tampilan Drone Emprit.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | panel `pjOrPanel`, CSS `.pj-or*`, fungsi `pjOrigin()` dan pembantunya, aksi `pjOrSrc`, pilihan topik, gambar ulang saat ukuran berubah |
| `CHANGELOG.md` | entri ini |

### File ditambah
Tidak ada.

### Deploy
Unggah `public/index.html`, lalu muat ulang dashboard (Ctrl+F5).

---

## 2026-12-08 — Run browser kehabisan waktu (skipped_time): batas waktu bisa diatur + platform bergiliran

### Temuan dari log Sesi 1430
- Facebook **tidak pernah dijalankan**: semua pencarian Facebook dan X berstatus `skipped_time` ("Batas waktu crawl tercapai"). Waktu habis di TikTok dan Threads dulu. Penyebabnya, seluruh pencarian browser dibatasi **540 detik** (tetap di kode), padahal scroll dan jumlah kata kunci sudah dinaikkan.
- TikTok (8 pencarian) dan Threads (6 dari 8) berjalan baik.

### Perubahan
- **`SOCIAL_CRAWL_SECONDS`** (baru, default 540 = perilaku lama; 300-1700): batas waktu seluruh pencarian browser per Run.
- **Urutan job:** TikTok tetap pertama dan jatah waktunya tidak diubah; sisanya (Threads, Facebook, X) kini **bergiliran** per kata kunci, bukan satu platform dihabiskan dulu. Bila waktu tetap habis, tiap platform sudah dapat bagian.

### File berubah
| File | Perubahan |
|---|---|
| `src/social_crawl.php` | batas waktu dari `SOCIAL_CRAWL_SECONDS` |
| `tools/social_crawl.py` | urutan job bergiliran antar platform |
| `.env.example` | `SOCIAL_CRAWL_SECONDS` |
| `CHANGELOG.md` | entri ini |

### Deploy
Unggah `src/social_crawl.php` dan `tools/social_crawl.py`, lalu isi di `.env` server: `SOCIAL_CRAWL_SECONDS=1300`. Run akan lebih lama (sampai sekitar 22 menit untuk bagian browser).

---

## 2026-12-07 (sore) — Pencarian Facebook lewat Pydoll (Chrome non-headless, layar VNC yang sama dengan TikTok)

### Latar belakang
Pencarian Facebook lewat Playwright (Chromium headless) memberi hasil sedikit. Facebook lebih ketat terhadap browser headless, jadi Facebook kini memakai Chrome asli non-headless di layar virtual (Xvfb) yang sudah ada untuk TikTok.

### Perubahan
- **Mesin baru `tools/facebook_pydoll.py`**: Pydoll + Google Chrome di layar `:99` yang sama dengan TikTok, sehingga **VNC (5999) dan noVNC (6099) yang sama** dipakai: tidak ada port VNC/noVNC baru. Yang terpisah hanya profil Chrome (`data/facebook_profile`), port debug CDP (**9334**; TikTok 9333), kunci (`facebook_browser.lock`) dan log (`data/facebook_chrome.log`).
- **TikTok tidak diubah**: `tiktok_pydoll.py`, layanan `analisaas-tiktok`, port, dan profilnya tidak disentuh. Layanan TikTok tidak perlu di-restart.
- **Bergantian**: Facebook memakai giliran antrian browser yang sama dengan TikTok (satu crawler pada satu waktu). Selama Run, Chrome TikTok diistirahatkan oleh layanan desktop (RAM bebas) kecuali sedang ditonton lewat VNC; dalam satu Run, browser Facebook, TikTok, dan Playwright saling menutup sebelum yang lain dinyalakan.
- **Pencarian**: gulir sampai batas jumlah/waktu/tidak ada hasil baru (`FACEBOOK_SCROLLS`, `FACEBOOK_SEARCH_SECONDS`, `FACEBOOK_STALE_LIMIT`), pembacaan kartu memakai skrip yang sama dengan versi Playwright, tooltip tanggal lewat gerak kursor (CDP), captcha tidak diselesaikan otomatis (menunggu Anda lewat VNC, `FACEBOOK_CAPTCHA_WAIT`).
- **Sesi**: `facebook.json` yang ada tetap dipakai (cookie diimpor ke profil), atau login langsung di profil Chrome lewat VNC.
- **Cadangan**: `FACEBOOK_ENGINE=playwright` mengembalikan cara lama; bila Pydoll tidak terpasang, otomatis Playwright. Komentar Facebook tetap Playwright.
- `src/social_crawl.php`: status sesi Facebook juga siap bila profil Chrome Facebook sudah lolos `login-check` (seperti TikTok).

### Belum diuji
Kode diperiksa sintaksnya dan fungsi murninya diuji, tetapi **belum dijalankan terhadap Chrome/Facebook sungguhan** (Pydoll dan Chrome tidak ada di lingkungan pengembangan). Uji di server: `facebook_pydoll.py check`, login, `login-check`, lalu Run.

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | `facebook_engine()`, `Browsers.facebook()` dan penutupan bergantian, pemilihan mesin di `run()` |
| `src/social_crawl.php` | `social_crawl_facebook_marker()` + status sesi Facebook |
| `.env.example` | Bagian "Crawler Facebook (Pydoll)" |
| `CHANGELOG.md` | Entri ini |

### File ditambah
| File | Isi |
|---|---|
| `tools/facebook_pydoll.py` | Mesin Facebook (perintah `open`, `login-check`, `check`) |

### Deploy (di server, sebagai user situs)
1. Unggah `tools/facebook_pydoll.py`, `tools/social_crawl.py`, `src/social_crawl.php` (dan `.env.example` bila perlu).
2. Tambahkan ke `.env` server (opsional, ini nilai bawaan): `FACEBOOK_ENGINE=pydoll`, `FACEBOOK_CDP_PORT=9334`.
3. Cek: `sudo -u USER -H /opt/analisaas-venv/bin/python tools/facebook_pydoll.py check`
4. Login: jalankan `... facebook_pydoll.py open`, buka noVNC (popup Layar VNC), login Facebook dengan **akun cadangan**, selesaikan 2FA, tekan Enter di terminal.
5. Uji: `... facebook_pydoll.py login-check`. Bila lolos, Facebook siap dipakai ▶ Run.

---

## 2026-12-07 — Crawling Instagram disesuaikan dengan kode Colab (tanpa appsecret_proof di awal)

### Masalah
- Run Instagram gagal: "Invalid appsecret_proof provided in the API argument (HTTP 400, kode 100)". Kode Colab berhasil karena **tidak mengirim appsecret_proof**, sedangkan aplikasi mengirimnya bila `META_APP_SECRET` terisi, dan nilai secret itu tidak cocok dengan aplikasi penerbit token.

### Perubahan
- **Mulai tanpa proof** (sama seperti Colab). Bila Meta menjawab "require an appsecret_proof", proof ditambahkan otomatis (butuh `META_APP_SECRET`) dan panggilan diulang sekali. Bila Meta menjawab "Invalid appsecret_proof", proof dibuang dan diulang; jika tetap gagal, pesan error memberi petunjuk memeriksa `META_APP_SECRET`.
- Batas postingan per hashtag 100 → **1000** (setara `TARGET_POSTS` di Colab); paging `paging.next` seperti sebelumnya.
- Hasil per hashtag **diurutkan menurut engagement** (suka + komentar), seperti kolom `engagement` di Colab.
- Tombol *Uji* Instagram ikut memakai logika proof yang sama.
- Facebook dan oEmbed tidak berubah.

### File berubah
| File | Perubahan |
|---|---|
| `src/instagram.php` | `ig_auth_params`, `ig_fix_proof`, retry di `ig_call`, `IG_POSTS_PER_TAG`=1000, urut engagement, `ig_ping` |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Unggah `src/instagram.php` ke server, lalu jalankan crawling Instagram. Tidak perlu mengubah `.env`.

---

## 2026-12-04 (malam 6) — Instagram akun: hasil uji server, oEmbed tidak lagi menghabiskan jatah, dua varian halaman + contoh HTML

### Hasil uji di server Anda
- **oEmbed Meta ditolak**: "(#10) To use 'Meta oEmbed Read', your use of this endpoint must be reviewed and approved" (app access token) dan "Invalid appsecret_proof" (token pengguna). Jadi jalur resmi memang tidak bisa dipakai tanpa review Meta.
- **Halaman embed dibalas HTTP 200 tetapi akun tidak terbaca**: pembaca saya belum cocok dengan isi halaman yang dikirim Instagram ke server Anda.
- Run uji menghabiskan 200 panggilan oEmbed yang pasti gagal dan menyimpannya sebagai gagal 3 hari.

### Perbaikan
- **oEmbed berhenti setelah 3 kegagalan berturut-turut** (bukan 200 panggilan), dan kegagalan oEmbed **tidak lagi disimpan di cache** (entri gagal lama otomatis dicoba lagi lewat halaman). Kegagalan terkonfirmasi lewat halaman (postingan dihapus) memakai penanda `-`.
- **Dua varian halaman** per postingan: (1) embed `/p/KODE/embed/captioned/`; bila akun belum terbaca, (2) halaman postingan dengan User-Agent pratinjau tautan, yang memuat `canonical`/`og:url` berbentuk `instagram.com/<username>/p/KODE`.
- **Pola pembacaan baru:** tautan profil berpenanda `utm_source=ig_embed`, `og:url`/`canonical`, `alternateName` JSON-LD (di samping pola sebelumnya).
- **Diagnostik contoh HTML:** `php8.3 cron.php ig-authors` menyimpan contoh HTML kedua varian ke `data/ig_embed_sample_v1.html` dan `..._v2.html` serta mencetak potongan baris yang memuat `username`/`utm_source`/`canonical`/`login`, supaya pembaca bisa disesuaikan dengan isi nyata.

### Perlu diketahui (jujur)
- Belum ada jaminan akun terbaca: bila Instagram menyajikan halaman login/tembok ke IP server, halaman tidak memuat akun, dan satu-satunya jalan resmi adalah review "oEmbed Read" di Meta (atau membaca lewat browser Playwright dengan sesi login Instagram).
- File contoh HTML bisa memuat data sesi/cookie halaman; jangan dibagikan utuh (cukup baris yang dicetak perintah).

### File berubah
| File | Perubahan |
|---|---|
| `src/instagram.php` | Logika oEmbed/cache, dua varian halaman, pola baru, diagnostik |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada. (Saat uji dibuat `data/ig_embed_sample_v1.html` dan `_v2.html`.)

### Deploy
Timpa `src/instagram.php`, lalu `cd /home/mastio/htdocs/analisaas.iotomagz.com && sudo -u mastio php8.3 cron.php ig-authors` dan kirim keluarannya.

---

## 2026-12-04 (malam 5) — Akun Instagram pada daftar akun terdeteksi: jalur cadangan halaman embed + pelengkapan massal; Pengguna & peran pindah

### Penyebab (dari data di salinan database Anda)
- Semua postingan Instagram di database (9.525 pada salinan 1 Des) hanya punya alamat `instagram.com/p/KODE` **tanpa username**, dan kolom media-nya masih "Instagram". API hashtag Meta memang tidak memberi akun pemilik. Satu-satunya jalur sebelumnya adalah oEmbed Meta, yang butuh fitur **"oEmbed Read"** disetujui di aplikasi Meta; bila ditolak, proses berhenti pada panggilan pertama dan **tidak ada** akun yang terisi (tabel `ig_authors` bahkan belum ada di salinan itu). Pelengkapan postingan lama juga hanya 200 tautan per Run.

### Ringkasan
- **Jalur cadangan tanpa izin khusus:** bila oEmbed gagal/ditolak atau tidak ada token, username dibaca dari **halaman embed publik** `instagram.com/p/KODE/embed/captioned/` (beberapa pola pembacaan: `UsernameText`, `owner.username` di JSON halaman, `og:description`, dll.), diambil **paralel 6 tautan sekaligus** dengan jeda antar kelompok. Hasil di-cache di `ig_authors`; postingan yang sudah dihapus (404) ditandai agar tidak diulang.
- **Lebih banyak per Run:** bawaan **300 tautan baru per Run** (`IG_OEMBED_MAX`, maks. 5000); postingan lama diurut dari yang terbaru (sampai 3.000 dipertimbangkan). Log Run: "Instagram akun pemilik: N lewat oEmbed, M lewat halaman embed, K akun baru ditemukan … X tautan menunggu Run berikutnya".
- **Pelengkapan massal:** `php8.3 cron.php ig-authors fill 2000` mengisi akun untuk 2.000 postingan lama sekaligus (bawaan 1.000).
- **Perlindungan:** berhenti otomatis bila Instagram membalas 403/429 (IP server dibatasi) atau bila 12 halaman berturut-turut tidak memuat akun; kegagalan tidak di-cache bila pembaca belum pernah berhasil pada Run itu (supaya bisa dicoba lagi).
- **Uji mandiri** `php8.3 cron.php ig-authors` kini juga menampilkan hasil halaman embed (HTTP + akun) untuk 3 postingan terbaru, dan tetap berjalan tanpa token Instagram.
- `src/http.php`: User-Agent yang diberikan pemanggil kini menggantikan User-Agent bawaan (sebelumnya terkirim dua).
- **"Pengguna & peran" dipindah** ke bawah "Project Setting" (kolom kiri Pengaturan).

### Perlu diketahui (jujur)
- **Belum bisa diuji ke Instagram sungguhan** (lingkungan ini tidak punya akses ke Instagram, dan tidak ada PHP). Pola pembacaan hanya diuji pada contoh HTML buatan sendiri. Instagram bisa mengubah halaman embed atau memblokir IP server (datacenter) sewaktu-waktu; bila itu terjadi log Run akan menyebut sebabnya.
- Akun baru muncul di panel "Akun media sosial yang terdeteksi mengunggah konten terkait isu" **setelah** pelengkapan berjalan (Run berikutnya atau perintah `fill`), lalu muat ulang dashboard.
- Mengambil halaman Instagram otomatis melanggar ketentuan layanan Instagram; jalurnya dibuat hemat (paralel kecil, jeda, berhenti saat diblokir). Alternatif resmi tetap oEmbed Read.
- Bila `ig-authors` menunjukkan halaman embed tidak terbaca, kirim keluarannya; cadangan berikutnya adalah membaca lewat browser (Playwright).

### File berubah
| File | Perubahan |
|---|---|
| `src/instagram.php` | `ig_shortcode()`, `ig_author_from_html()`, `ig_embed_fetch()` baru; `ig_fill_authors()` ditulis ulang (oEmbed → halaman embed, jatah, perlindungan); diagnostik `ig_authors_check()` |
| `src/http.php` | User-Agent kiriman pemanggil menggantikan bawaan |
| `cron.php` | `ig-authors fill [N]` |
| `.env.example` | `IG_OEMBED_MAX` bawaan 300 |
| `public/index.html` | Panel Pengguna & peran dipindah ke bawah Project Setting |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Timpa lima file di atas, lalu di server: `sudo -u mastio php8.3 cron.php ig-authors` (lihat apakah akun terbaca), kemudian `sudo -u mastio php8.3 cron.php ig-authors fill 2000` (ulangi sampai "menunggu" habis), dan Ctrl+F5 di dashboard.

---

## 2026-12-04 (malam 4) — Warna sentimen cloud lebih peka + klasifikasi komentar oleh AI, tes koneksi singkat, Log crawling ke sidebar, Project Setting di bawah Pipeline

### Ringkasan
- **Hashtag Cloud Isu, Wordcloud Isu, Wordcloud Komentar SocMed lebih peka sentimen.** Sebelumnya sebuah kata/hashtag baru berwarna hijau/merah bila jumlah positif/negatifnya melebihi jumlah netral, sehingga hampir semua berwarna biru (netral). Kini warna ditentukan oleh sisi yang unggul antara positif dan negatif, asalkan minimal 15% dari isu/komentar yang memuat kata itu; netral hanya bila keduanya tidak menonjol atau seimbang. Tooltip tetap memuat rincian positif/netral/negatif. Berlaku juga pada daftar semua hashtag.
- **Komentar dinilai AI.** Sentimen komentar tidak lagi hanya kamus kata: komentar yang belum dikoreksi manual dikirim ke AI (Gemini/OpenAI sesuai pengaturan, model "fast", 25 komentar per permintaan; memahami bahasa gaul, sindiran, negasi, emoji) dan hasilnya disimpan di kolom baru `source_comments.ai_sentiment`. Prioritas: koreksi manual → penilaian AI → perkiraan kamus (bila AI belum aktif/gagal). Lencana di daftar komentar menandai "AI" / "auto" (kamus) / manual. Dijalankan otomatis (a) setelah crawl komentar selesai (maks. 120 komentar per putaran pekerja/cron) dan (b) saat dashboard Project dibuka bila ada komentar yang belum dinilai (maks. 90 per permintaan, dashboard menyegarkan diri beberapa saat kemudian).
- **Tes koneksi diringkas:** hasil di samping nama key hanya "Terhubung" (hijau) atau "Error: <pesan asli dari layanan>" (merah).
- **Log crawling terakhir pindah ke sidebar:** item baru "Log crawling" di grup System (hanya administrator) membuka log dalam jendela; tombol Muat/Hapus data contoh ikut di jendela itu. Panel log di Pengaturan dihapus.
- **Pengaturan:** "Project Setting" kini tepat di bawah "Pipeline pengumpulan" (kolom kiri). "Pipeline pengumpulan" punya ikon mata untuk sembunyikan/tampilkan (bawaan: tampil, karena pengguna biasa memakainya untuk memilih sumber aktif).

### Perlu diketahui (jujur)
- Sentimen **isu** (dasar warna Hashtag Cloud dan Wordcloud Isu) sudah dinilai AI saat isu masuk; yang diubah di sini hanya cara warna kata dipilih dari sentimen isu-isu itu. Tidak ada penilaian ulang isu lama.
- Penilaian AI memakai kuota/biaya API (komentar dalam jumlah besar = banyak permintaan; 25 komentar per permintaan). Komentar lama dinilai bertahap, 90 per kali dashboard dibuka.
- **Belum dicoba**: kode PHP tidak bisa dijalankan/di-lint di lingkungan ini (tidak ada PHP), dan tampilan belum dicoba di browser; pemeriksaan sintaks JavaScript lulus. Cek log PHP bila klasifikasi tidak jalan.
- Kolom `ai_sentiment` dibuat otomatis saat pertama dipakai. Cadangkan `data/` sebelum deploy.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | Aturan dominan sentimen baru, pemakaian sentimen AI komentar, tes koneksi singkat, item sidebar Log crawling, tata letak Pengaturan |
| `src/comments.php` | Kolom `ai_sentiment`, `comments_ai_classify()`, data `a` dan `ai` pada `project_comments()`, klasifikasi setelah crawl |
| `public/api.php` | `POST projects/{slug}/comments {classify:true}` |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada. (Saat berjalan, dibuat berkas kunci `data/comments_ai.lock`.)

### Deploy
Timpa tiga file kode di atas, lalu Ctrl+F5. Tanpa migrasi manual.

---

## 2026-12-04 (malam 3) — Pengaturan: warna tema pindah ke Tampilan aplikasi, "Project Setting" bisa disembunyikan, API key & tes koneksi jadi satu

### Ringkasan
- **Tampilan aplikasi:** daftar username (tabel tampilan khusus per pengguna) dihapus dari panel. **Pilihan warna tema** (8 warna, warna bebas, tombol kembali ke bawaan) dipindah ke panel ini; ikon palet di bar atas dihapus. Tombol terang/gelap tetap di bar atas.
- **"Jadwal crawling project & komentar" → "Project Setting"**, dengan ikon mata untuk tampilkan/sembunyikan (bawaan: tersembunyi; tetap terbuka/tertutup sesuai pilihan saat data disegarkan).
- **API key & model jadi satu panel** (chip koneksi terpisah dihapus). Tiap baris key: nama + ikon gembok (**merah = belum diisi, hijau = sudah terisi dan tersimpan**) + hasil tes di samping nama (mis. "✓ OpenAI API: HTTP 200"), lalu kolom isian dengan ikon **colokan (tes koneksi)**, **disket (simpan key itu saja)**, dan **tempat sampah (hapus dari .env)**. Bila kolom diisi lalu colokan ditekan, key disimpan dulu baru dites. Ikon colokan di judul panel = tes semua koneksi. Pengaturan non-key (scroll, sumber data, nama model) memakai ikon simpan yang sama.

### Perlu diketahui (jujur)
- Warna tema kini hanya bisa diubah dari Pengaturan oleh administrator utama (panelnya khusus administrator utama); pengguna lain tidak lagi punya tombol palet, hanya terang/gelap. Pilihan tetap tersimpan per browser.
- Pengaturan tampilan khusus per pengguna tidak lagi bisa diubah dari web (tampilan bawaan tetap bisa); nilai yang sudah tersimpan tetap berlaku.
- Tombol "Simpan ke .env" global dihapus; simpan dilakukan per baris.
- Pemeriksaan sintaks JavaScript lulus, tetapi **belum dicoba di browser**.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | Panel Tampilan aplikasi, Project Setting, panel API key & model, ikon baru |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Timpa `public/index.html`, lalu Ctrl+F5. Tanpa perubahan server/database.

---

## 2026-12-04 (malam 2) — Pengaturan lebih ringkas: tampilan aplikasi bisa disembunyikan, hapus project digabung ke Pengajuan, koneksi digabung ke API key, tombol berupa ikon

### Ringkasan
- **Tampilan aplikasi:** panel kini **tersembunyi secara bawaan**; ikon 👁 (mata) di pojok kanan judul untuk menampilkan, ikon mata-coret untuk menyembunyikan lagi. Pilihan tidak disimpan (setiap membuka Pengaturan kembali tersembunyi).
- **Hapus project digabung ke "Pengajuan project":** panel "Hapus project" dihapus. Tabel Pengajuan project sekarang memuat pengajuan **dan** semua project yang sudah aktif (yang tidak berasal dari pengajuan tampil dengan status Aktif). Di kolom **Aksi** ada ikon 🗑 hapus project (hanya administrator utama; dialog pertahankan/hapus data tetap sama), di samping ikon ✓ setujui dan ✕ tolak untuk pengajuan yang menunggu.
- **"Koneksi layanan" digabung ke "API key, model & koneksi":** satu panel. Status koneksi tampil sebagai deretan chip kecil (titik hijau = terhubung); klik chip untuk menguji satu layanan, hasilnya muncul satu baris di bawahnya. Ikon ⚡ di judul panel = uji semua, ikon 💾 = simpan ke .env.
- **Tombol berupa ikon saja** (nama muncul saat kursor diarahkan / sebagai label aksesibilitas): Hapus nilai key (✕), Ubah pengguna (✎), Aktifkan/Nonaktifkan pengguna (⏻), Hapus pengguna (🗑), Tambah pengguna (+), serta tombol di atas.

### Perlu diketahui (jujur)
- Perubahan hanya di tampilan (`public/index.html`); pemeriksaan sintaks JavaScript lulus, tetapi **belum dicoba di browser** (tidak ada Playwright di lingkungan ini). Mohon cek Pengaturan setelah Ctrl+F5.
- Tidak ada perubahan server/database.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | Panel Tampilan aplikasi hide/show, penggabungan Hapus project → Pengajuan project, penggabungan Koneksi layanan → API key, ikon SVG untuk tombol aksi |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Timpa `public/index.html` di server, lalu muat ulang keras (Ctrl+F5).

---

## 2026-12-04 (malam) — Threads & Facebook kembali ke browser, opsi scroll crawling, hapus project pindah ke Pengaturan

### Ringkasan
- **Threads dan Facebook kembali memakai crawler browser (Playwright)** untuk Run project dan crawl komentar. Jalur API Threads/Facebook tetap ada tetapi **mati secara bawaan**; hidupkan dari Pengaturan → "Crawling browser" (Threads/Facebook: sumber data → API resmi, atau `THREADS_USE_API=1` / `FACEBOOK_USE_API=1` di `.env`). Token tetap tersimpan dan tombol uji koneksi tetap bekerja.
- **Pengaturan crawling baru** (panel "API key & model" → grup *Crawling browser*): jumlah scroll per pencarian (`SOCIAL_SCROLLS`, bawaan 4), jeda tiap scroll (`SOCIAL_SCROLL_WAIT_MS`, 1800 ms), jarak sekali scroll (`SOCIAL_SCROLL_PX`, 2200 px) dan jumlah scroll untuk komentar (`SOCIAL_COMMENT_SCROLLS`, 8). Nilai dibatasi di crawler (mis. jeda 300–15000 ms) dan berlaku mulai Run/crawl berikutnya tanpa restart. Berlaku untuk Threads, Facebook, TikTok dan X.
- **Hapus project dipindah dari dashboard ke Pengaturan** (panel "Hapus project", hanya administrator utama): daftar semua project, tombol **🗑 Hapus…** membuka dialog yang sama (pertahankan data / hapus data, konfirmasi mengetik nama folder). Tombol di header dashboard dihapus. Backend tidak berubah.

### Perlu diketahui (jujur)
- Saya **tidak bisa menjalankan browser/Threads/Facebook sungguhan dari sini**; yang diuji: pembacaan opsi scroll (termasuk pembatasan nilai), penerusan env ke crawler, dan seluruh tes lama. Kelengkapan data di dunia nyata tetap bergantung pada sesi login yang masih valid (cek `php8.3 cron.php social check`) dan pada struktur halaman Threads/Facebook yang bisa berubah.
- Bila hasil masih kurang lengkap: naikkan **jumlah scroll** dan **jeda scroll** (mis. 8 scroll, 3000 ms), turunkan **jarak scroll** (mis. 1500 px). Konsekuensinya Run lebih lama dan lebih besar kemungkinan platform membatasi akun.
- Facebook lewat browser tetap membaca hasil pencarian umum (bukan hanya Halaman terdaftar); daftar Halaman di `project.json` hanya dipakai saat jalur API dinyalakan.
- Aplikasi berjalan lagi tanpa API Threads → pencarian kata kunci Threads kembali bergantung pada sesi browser, bukan pada App Review.

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | `SCROLLS`, `SCROLL_WAIT_MS`, `SCROLL_PX`, `COMMENT_SCROLLS` dibaca dari env (dibatasi); semua `mouse.wheel` memakai jarak yang bisa diatur |
| `src/threads.php`, `src/facebook.php` | `th_api_on()` / `fb_api_on()`; `th_ready()` / `fb_ready()` kini butuh token **dan** `*_USE_API=1`; panggilan API/ping/refresh token tetap memakai token saja |
| `src/scheduler.php` | perpanjangan token Threads tidak lagi bergantung pada `th_ready()` |
| `src/comments.php` | `comments_proc_env()` meneruskan opsi scroll ke crawler |
| `src/config.php` | `ENV_MANAGED` + 6 variabel grup `crawl` |
| `src/projects.php` | pesan langkah API dilewati menjelaskan bahwa Run memakai browser |
| `public/index.html` | grup "Crawling browser" di panel API key; panel "Hapus project" di Pengaturan; tombol di dashboard dihapus; dialog hapus menerima slug dari tombol |
| `tools/tests/test_features.php` | env tes mengaktifkan `*_USE_API=1`; tes opsi scroll |
| `.env.example`, `README.md`, `CHANGELOG.md` | dokumentasi |

### File ditambah
Tidak ada.

### Deploy
1. Unggah file di atas (unggah ke nama sementara lalu `mv`, agar tidak terbaca setengah jadi).
2. `php8.3 -l src/*.php` lalu muat ulang halaman (Ctrl+F5).
3. Pengaturan → "Crawling browser": atur scroll bila perlu → **Simpan ke .env**.
4. `php8.3 cron.php social check` memastikan sesi Threads/Facebook/X masih valid; lalu ▶ Run.

---

## 2026-12-04 — Daftar akun media sosial pada Rangkuman isu

### Revisi (sore 3): platform di atas kartu, oEmbed dengan app token, hapus project
- **Kartu akun:** nama **platform dipindah ke baris paling atas** (di atas nama akun). Bila nama tampilan sama dengan username, hanya satu baris yang tampil.
- **Perbaikan deteksi akun Instagram:** Meta menganjurkan **app access token** (`APP_ID|APP_SECRET`) untuk oEmbed; token pengguna sering ditolak. Kini oEmbed mencoba app token lebih dulu (bila `META_APP_SECRET` terisi; ID aplikasi dibaca otomatis lewat `GET /app` atau isi `META_APP_ID`), lalu jatuh ke token pengguna. Field `META_APP_ID` (opsional) ditambahkan di Pengaturan.
- **Uji mandiri:** `php8.3 cron.php ig-authors` menampilkan token yang dicoba, hasil mentah oEmbed untuk 3 postingan terbaru (akun atau pesan error Meta), lalu mengisi akun seperti saat Run. Dipakai untuk melihat penyebab bila akun Instagram masih kosong.
- **Hapus project (khusus administrator utama):** tombol **🗑 Hapus project** di header dashboard project, dengan dua pilihan dan konfirmasi mengetik nama project:
  - **Pertahankan data:** folder project dipindah ke `projects/_arsip/<slug>-<waktu>` (hilang dari dashboard & jadwal); berita/postingan/komentar tetap di database. Pulihkan dengan memindahkan folder arsip kembali ke `projects/<slug>`.
  - **Hapus data:** konfigurasi + berita/postingan yang hanya milik project ini + komentar, antrian komentar, tautan isu, ringkasan isu, dan log jadwalnya dihapus permanen. Data yang juga dipakai project lain dipertahankan (hanya tautan ke project ini dilepas).
  - Server menolak selain administrator utama (HTTP 403); semua langkah database berjalan dalam satu transaksi dan folder dikembalikan bila gagal.

### Perlu diketahui (jujur) untuk revisi ini
- **Penyebab akun Instagram masih kosong belum bisa saya pastikan dari sini** (tidak bisa melihat log/Meta Anda). Dugaan terkuat: Run belum berjalan setelah unggahan terbaru, atau Meta menolak oEmbed dengan token pengguna. Jalankan `php8.3 cron.php ig-authors` dan kirim hasilnya.
- Tes oEmbed memakai HTTP palsu; belum diuji ke Meta sungguhan.
- "Pertahankan data": membuat project baru dengan slug yang sama akan memunculkan lagi data lama itu.
- "Hapus data" tidak bisa dibatalkan; foldernya juga dihapus (tidak diarsipkan).

### Revisi (sore 2): akun Instagram lewat oEmbed, tombol Kolom di atas tabel, warna YouTube
- **Akun Instagram via oEmbed:** setelah hashtag dibaca, tiap tautan postingan dicari username-nya lewat **Instagram oEmbed** (`/instagram_oembed`, fitur Meta "oEmbed Read"), lalu `media` diisi `@username`. Hasil dicache di tabel `ig_authors` (gagal dicoba lagi setelah 3 hari). Postingan Instagram **lama** yang masih bernama "Instagram" ikut dilengkapi, maks. `IG_OEMBED_MAX` panggilan per Run (bawaan 200, `0` = matikan); sisanya dikerjakan Run berikutnya. Bila Meta menolak (izin/batas laju/token), proses berhenti dan log menyebut alasannya.
- **Perbaikan:** panggilan `recent_media` Instagram kini juga membawa `appsecret_proof` bila `META_APP_SECRET` diisi (sebelumnya terlewat).
- **Tombol Kolom dipindah** dari kepala panel ke **tepat di atas tabel** Berita & postingan (di bawah daftar akun), dan kini mencakup **Judul / Media** selain Wilayah, Asal, Kategori, Sentimen. Menyembunyikan Judul juga menyembunyikan kotak centang pilih-pilih di kolom itu.
- **Warna YouTube** diganti dari merah ke **ungu** (bar engagement, kartu akun, daftar platform) supaya tidak terbaca sebagai sentimen negatif.
- Nama akun X/Threads/TikTok/Instagram yang tersimpan sebagai `@akun` pada kolom media kini juga membuat tautan profil di kartu akun.

### Perlu diketahui (jujur) untuk revisi ini
- oEmbed **belum dicoba dengan API Meta asli**; tes memakai HTTP palsu. Bentuk jawaban (`author_name`) mengikuti dokumentasi Meta. Tiap Run menambah panggilan ke Meta (hingga `IG_OEMBED_MAX`); batas Meta sekitar 5.000 panggilan/jam, jauh di atas ini.
- Hanya postingan publik yang bisa diambil akunnya; postingan terhapus/privat tetap tanpa akun.
- Tabel baru `ig_authors` dibuat otomatis.

### Revisi (sore): kolom bisa disembunyikan, teks kartu, penjelasan akun tanpa nama
- **Tampil/sembunyikan kolom:** setiap daftar *Berita & postingan* (daftar platform/sentimen, provinsi, Top Isu, kata, hashtag) punya tombol **Kolom: Wilayah · Asal · Kategori · Sentimen**. Tombol menyala = kolom tampil; klik untuk menyembunyikan supaya ringkas. Pilihan berlaku untuk semua daftar dan diingat di peramban (localStorage). Menyembunyikan kolom Sentimen juga menyembunyikan ikon keranjang di judul kolom itu; tombol "🗑 Hapus (n)" pada bar pilihan tetap ada.
- Kartu akun: tulisan "Sentimen :" dihapus; yang tampil hanya "Positif x% Netral y% Negatif z%".
- Keterangan di atas daftar akun kini merinci **postingan tanpa akun per platform** (mis. "Instagram 203, X 4") beserta alasannya, supaya jelas kenapa sebuah platform tidak muncul.
- Jawaban "kenapa Instagram/X tidak terdeteksi akunnya": Instagram dari hashtag Graph API Meta memang tidak menyertakan username (hanya tautan `/p/…`); X hanya terbaca bila alamat postingannya `x.com/username/status/…` atau crawler browser menyimpan akunnya. Akun Instagram baru bisa didapat lewat fitur Meta tambahan (oEmbed, butuh persetujuan) atau dari crawler browser; belum dikerjakan.

### Revisi (siang): tampilan kartu akun & tanpa scroll
- Daftar akun diubah menjadi **kartu** sesuai desain: lingkaran foto akun di kiri; di kanan nama akun (tebal) dan platform (kanan atas), `@username`, "Postingan terkait : N Post", dan "Sentimen : Positif x% Netral y% Negatif z%" berwarna. Foto profil tidak diberikan API, jadi lingkaran memuat **inisial** akun (warna sesuai platform).
- **Tanpa bar scroll:** daftar *Media massa · artikel terbanyak per media* dan daftar akun tidak lagi dibatasi tinggi; daftar menyesuaikan jumlah data (sedikit tampil apa adanya, banyak tampil semuanya). Bagian *Media sosial · mention & engagement per platform* memang tidak ber-scroll.
- Kartu tidak lagi menampilkan engagement per akun (tidak ada pada desain). Nama tampilan diambil dari nama media/Halaman/kanal bila ada; bila tidak, nama = username.

### Ringkasan
- Saat sebuah Top Isu diklik, panel **Rangkuman isu** kini punya bagian baru: **"Akun media sosial yang terdeteksi mengunggah konten terkait isu"**. Daftarnya per akun: nama akun, platform, jumlah postingan, total engagement (suka + komentar), bar sentimen, dan rincian positif/netral/negatif. Urut dari akun yang paling banyak mengunggah. Nama akun bisa diklik (membuka profil akun, atau postingan ber-engagement tertinggi bila profilnya tidak diketahui).
- Akun dibaca dari alamat postingan: Threads `/@akun`, X `/akun/status`, TikTok `/@akun`, Instagram `/akun/p|reel/…`, Facebook `/halaman/posts|videos|…`; untuk YouTube dari nama kanal. Dihitung di browser dari daftar isu yang sama (rentang waktu terpilih), tanpa panggilan server baru.

### Perlu diketahui (jujur)
- **Postingan Instagram dari hashtag Meta tidak menyertakan nama akun** (batasan Graph API). Postingan itu tidak masuk daftar akun; jumlahnya ditulis di bawah judul ("N postingan tidak menampilkan akunnya"). Postingan Instagram dari browser/AI search yang alamatnya memuat nama akun tetap terdeteksi.
- Untuk Facebook, nama yang tampil adalah nama pada alamat Halaman (mis. `kemenperin.ri`), bukan nama tampilan.
- Bagian ini hanya muncul setelah sebuah isu diklik (sama seperti rangkuman isu).
- Diuji dengan data contoh lewat node (pengenalan akun per platform, postingan tanpa akun, daftar kosong); tampilan di browser sungguhan belum saya lihat.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | `pjAcct()` dan `pjAcctHtml()`; bagian baru di panel Rangkuman isu; gaya `.pj-ac` |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Unggah `public/index.html`, lalu Ctrl+F5 di peramban. Tidak perlu migrasi.

---

## 2026-12-03 (malam) — Facebook lewat Graph API (Halaman) + appsecret_proof

### Ringkasan
- **Facebook via API resmi:** langkah baru *Project: Facebook Halaman (Graph API)* pada Run project. Membaca postingan Halaman yang didaftarkan di `projects/<slug>/project.json` (`"facebook": {"pages": ["username", "https://www.facebook.com/nama", "123456"]}`, maks. 20). Postingan yang teksnya memuat kata kunci subjek masuk sebagai platform Facebook (suka = total reaksi, komentar = jumlah komentar), sama seperti kanal YouTube.
- **Komentar Facebook via API:** crawl komentar memakai `/{post-id}/comments` untuk postingan yang ID-nya dicatat saat pembacaan Halaman (tabel `fb_posts`). Postingan lain (hasil browser/AI) tetap dikerjakan crawler browser.
- **Browser Facebook tidak diubah:** pencarian kata kunci Facebook lewat browser tetap berjalan (API tidak punya pencarian kata kunci).
- **appsecret_proof:** isi `META_APP_SECRET` di `.env` (atau Pengaturan → API key) → semua panggilan Instagram dan Facebook membawa `appsecret_proof`. Memperbaiki error Run "API calls from the server require an appsecret_proof argument (kode 100)". Threads API tidak memakainya.
- **Pengaturan:** field `FACEBOOK_ACCESS_TOKEN` dan `META_APP_SECRET`; baris *Facebook Graph API (Halaman)* di Koneksi layanan dengan tombol *Uji* (ikut *Uji semua*).

### Perlu diketahui (jujur)
- **Belum dicoba dengan token asli.** Bentuk jawaban Meta ditiru dari dokumentasi; tes memakai HTTP palsu.
- **Halaman publik orang lain butuh Page Public Content Access** (App Review). Tanpa itu Meta menolak dengan kode 10 dan Halaman tersebut dicatat gagal di log (Run tidak berhenti). Halaman yang Anda kelola bisa dibaca dengan token yang punya `pages_read_engagement` / `pages_show_list`.
- **Token harus token pengguna/Halaman Facebook**, bukan token Threads. `INSTAGRAM_ACCESS_TOKEN` hanya cocok bila dibuat lewat Facebook Login dengan izin Halaman.
- Facebook tidak punya pencarian kata kunci lewat API: yang dibaca hanya Halaman yang Anda daftarkan, lalu disaring dengan kata kunci project.
- Nama Halaman di `project.json` harus diisi manual di server (belum ada kolom di layar project).
- Tabel baru `fb_posts` dibuat otomatis.

### File berubah
| File | Perubahan |
|---|---|
| `src/instagram.php` | `meta_proof_params()`; `appsecret_proof` pada `ig_get` dan `ig_ping` |
| `src/comments.php` | memuat `facebook.php`; komentar Facebook memakai API dulu, sisanya browser |
| `src/projects.php` | membaca `facebook.pages`; langkah antrian `pj_fb` |
| `src/config.php` | `FACEBOOK_ACCESS_TOKEN`, `META_APP_SECRET`; baris koneksi Facebook |
| `public/api.php` | uji koneksi `facebook` |
| `public/index.html` | field `FACEBOOK_ACCESS_TOKEN` dan `META_APP_SECRET` di Pengaturan |
| `tools/tests/test_features.php` | bagian tes Facebook API |
| `.env.example`, `README.md`, `CHANGELOG.md` | dokumentasi |

### File ditambah
| File | Isi |
|---|---|
| `src/facebook.php` | klien Graph API Halaman: postingan, komentar, uji koneksi, `col_facebook`, `fb_run_group` |

### Deploy
1. Unggah semua file di atas (termasuk `src/facebook.php` yang baru, **jangan lupa**; tanpa itu muncul "Gagal memuat").
2. Isi token di Pengaturan (atau `.env`): `FACEBOOK_ACCESS_TOKEN`, dan `META_APP_SECRET` bila Meta mewajibkan appsecret_proof.
3. Tambahkan Halaman di `projects/<slug>/project.json`, lalu jalankan Run project.

---

## 2026-12-03 (sore) — Threads: otomatis pakai browser bila izin API ditolak Meta

### Ringkasan
- Bila pencarian Threads API ditolak Meta karena izin `threads_keyword_search` belum disetujui (HTTP 403, kode 10/200/283), Run project kini **memasang penanda** dan langkah *Threads, Facebook, TikTok & X via browser* **tetap mengerjakan Threads pada Run itu juga**. Tidak perlu lagi mengisi `THREADS_SCRAPE_ALSO=1`.
- Penanda dihapus otomatis begitu satu pencarian API berhasil (izin sudah disetujui), sehingga browser Threads berhenti dipakai kembali tanpa perubahan apa pun.
- Pesan log menjelaskan keadaan: "izin ... belum disetujui (Run ini memakai browser untuk Threads)".

### Perlu diketahui (jujur)
- Browser tetap butuh sesi login Threads terpasang; tanpa sesi, Threads dilewati dan dicatat di log.
- Karena pencarian API dicoba dulu di tiap Run, satu kueri (dari kuota mingguan) terpakai per Run selama izin belum disetujui.
- Crawl komentar Threads sudah otomatis jatuh ke browser bila API menolak (tidak berubah).
- Penanda disimpan di tabel `settings` (kunci `th_perm_denied`), tanpa migrasi.

### File berubah
| File | Perubahan |
|---|---|
| `src/threads.php` | Fungsi `th_perm_denied()`; `col_threads` memasang/menghapus penanda; pesan log |
| `src/social_crawl.php` | Threads tidak dilewati bila penanda terpasang; catatan log cadangan browser |
| `tools/tests/test_features.php` | Tes penanda izin ditolak / dihapus |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Unggah 3 file kode di atas (tidak perlu migrasi dan tidak perlu restart).

---

## 2026-12-03 — Threads lewat Threads API resmi (pencarian + balasan), cadangan browser

### Ringkasan
- **Pencarian Threads via API:** Run project dan jadwal project kini mencari postingan Threads lewat `keyword_search` (kata kunci dan topic tag subjek) memakai token Threads. Postingan masuk sebagai platform Threads seperti biasa (ikut grafik, daftar, Top isu, rangkuman).
- **Balasan (komentar) via API:** crawl komentar Threads memakai `/{id}/conversation`. ID postingan dicatat saat pencarian; postingan yang ID-nya tidak diketahui (mis. hasil AI search/browser) atau yang ditolak API otomatis dikerjakan crawler browser lama.
- **Browser Threads dilewati** bila token terisi (agar tidak dobel dan tidak memakai sesi login); `THREADS_SCRAPE_ALSO=1` untuk tetap memakainya.
- **Token:** `THREADS_ACCESS_TOKEN` (field baru di Pengaturan → API key, tombol *Uji*). Berlaku 60 hari, diperpanjang otomatis seminggu sekali oleh `cron.php tick`.
- **Kuota:** ± 500 kueri pencarian per 7 hari (angka dari sumber pihak ketiga); dicatat dan dibatasi `THREADS_WEEKLY_QUERIES` (450). Per Run project: sampai 6 kata kunci + 2 tag per subjek × 2 halaman.

- **Revisi (siang): uji koneksi & hak akses.** Baris **Instagram Graph API** ditambahkan ke "Koneksi layanan" (tombol *Uji*); hasil uji kini menampilkan nama akun bila berhasil dan pesan error dari Meta/Google bila gagal. Tombol **Uji semua** menguji semua API/token yang terisi (OpenAI, Gemini, GNews, NewsAPI, SerpApi, Instagram, Threads, YouTube, Firecrawl, Telegram, ING Studio). `INSTAGRAM_ACCESS_TOKEN` dan `INSTAGRAM_ACCOUNT_ID` kini terdaftar sehingga bisa disimpan dari Pengaturan (sebelumnya hanya lewat `.env`). Panel **API key & model** dan **Koneksi layanan** serta rutenya (`/keys`, `/connections/*/test`) kini **hanya untuk administrator utama** (ditolak server 403 untuk admin lain/user); tanpa `ADMIN_PASSWORD` (tanpa login) tetap terbuka seperti sebelumnya.

Diuji dengan HTTP palsu (`tools/tests/test_features.php`, bagian Threads API) dan semua tes lama.

### Perlu diketahui (jujur)
- **Belum dicoba dengan token asli.** Bentuk jawaban Meta ditiru dari dokumentasi; kolom suka/balasan pada hasil pencarian belum pasti disediakan (jika Meta menolak, kode otomatis mengulang tanpa kolom itu dan angka suka tidak tampil).
- **Token Instagram tidak bisa dipakai di Threads.** Perlu token Threads dari aplikasi Meta yang sama (use case "Access the Threads API", akun Threads sebagai tester).
- **Izin `threads_keyword_search` dan `threads_read_replies` butuh App Review** untuk membaca postingan publik orang lain. Sebelum disetujui pencarian hanya menjangkau postingan akun tester sendiri, dan balasan mungkin hanya untuk postingan milik sendiri; postingan lain tetap jatuh ke crawler browser.
- Kata kunci yang dianggap sensitif oleh Meta mengembalikan hasil kosong.
- Tabel baru `th_posts`, `th_calls` dibuat otomatis; cadangkan `data/` sebelum deploy.

### File berubah
| File | Perubahan |
|---|---|
| `src/comments.php` | Crawl balasan Threads lewat API dulu, sisanya ke browser |
| `src/projects.php` | Langkah antrian `pj_th` |
| `src/social_crawl.php` | Browser Threads dilewati bila API aktif |
| `src/scheduler.php` | Perpanjang token Threads mingguan |
| `src/config.php` | Koneksi Threads & Instagram, `THREADS_ACCESS_TOKEN`/`INSTAGRAM_*` bisa diatur dari Pengaturan |
| `public/api.php` | Uji koneksi Threads, detail hasil uji, API key & koneksi khusus administrator utama |
| `public/index.html` | Field token Threads, tombol Uji semua, panel API key & koneksi khusus administrator utama |
| `tools/tests/test_features.php` | Tes Threads API |
| `.env.example`, `README.md`, `CHANGELOG.md` | Variabel, catatan, entri ini |

### File ditambah
| File | Isi |
|---|---|
| `src/threads.php` | Klien Threads API: pencarian, balasan, kuota, perpanjang token |

### Langkah deploy
1. Cadangkan `data/`, unggah file di atas.
2. Meta for Developers (aplikasi yang sama dengan Instagram): tambah use case Threads, izin `threads_basic`, `threads_keyword_search`, `threads_read_replies`; tambahkan akun Threads sebagai Threads tester dan terima undangannya di Threads; Generate token.
3. Isi token di Pengaturan → API key → "Threads API access token", tekan *Uji*.
4. Pastikan cron `tick` berjalan (perpanjang token otomatis).

---

## 2026-12-02 — YouTube API v3, hapus massal, rangkuman isu, jadwal crawling project & komentar

### Ringkasan
- **YouTube sebagai sumber crawling (Data API v3):** Run project kini mencari video YouTube dari kata kunci project (opsional daftar kanal di `project.json` → `youtube.channels`). Video masuk sebagai platform "YouTube" (suka + komentar di cuplikan), ikut grafik, kartu platform (kini 7), daftar, dan Top isu. Komentar YouTube bisa di-crawl dari antrian komentar yang sama lewat API (tanpa browser). Kunci diisi di Pengaturan → API key → "YouTube Data API v3 key". Kuota harian dihitung dan dibatasi (`YOUTUBE_DAILY_UNITS`, bawaan 9000 dari 10.000).
- **Hapus massal berita & postingan:** kotak centang pada tiap baris dan ikon keranjang di samping judul kolom "Sentimen" (administrator). Konfirmasi dulu; link dihapus bisa dipulihkan di ⚙ Kata kunci & hashtag → Link dihapus (sama seperti hapus satu per satu).
- **Rangkuman isu:** klik isu di Top Isu → panel di atas daftar Berita & postingan berisi *apa yang terjadi*, *dampak*, *rekomendasi penanganan/mitigasi* (AI Gemini/OpenAI, disimpan agar tidak memanggil AI berulang; tombol "Buat ulang rangkuman"), bar total engagement + persen per platform (Instagram, Facebook, Threads, X, TikTok, YouTube) dan persen sentimennya, serta daftar media online dengan jumlah artikel dan sentimen positif/netral/negatif.
- **Jadwal crawling:** Pengaturan → "Jadwal crawling project & komentar". (1) Jadwal Run project: sampai 3 jam per hari, rentang hari, pilih project. (2) Jadwal crawl komentar dari hasil crawling media sosial: jam, postingan terbit N hari terakhir, maks. postingan per project, jeda crawl ulang, platform, project. Dijalankan oleh satu cron `php cron.php tick` tiap 5 menit; slot tidak dobel, yang terlambat sampai 3 jam dikejar, status & jadwal berikutnya tampil di halaman Pengaturan.
- **Revisi (sore hari):** batas 20 postingan untuk crawl komentar dihapus: bisa centang semua (tombol "Pilih semua di daftar" memilih semua halaman) dan diantrikan sekaligus (batas teknis 500 per kiriman, antrian maks. 3000). Kotak centang kini **satu saja**: dipakai untuk **Crawl komentar** (hanya postingan media sosial yang tercentang yang diproses) atau **Hapus** (ikon keranjang di header "Sentimen" atau tombol Hapus di bilah pilihan, khusus admin).

Diuji: `tools/tests/test_features.php` (YouTube dengan HTTP palsu, hapus massal, rangkuman tanpa AI, penjadwal) + semua tes lama lulus; browser otomatis (Chromium) pada data contoh: Top isu → rangkuman, centang + keranjang, panel jadwal.

### Perlu diketahui (jujur)
- **YouTube belum dicoba dengan API key asli** (tidak ada internet/key di lingkungan uji): jalur panggilan diuji dengan jawaban palsu. Cek dulu lewat tombol *Uji* di Pengaturan.
- **Kuota YouTube:** satu Run project ≈ 800+ unit (4 kata kunci × 2 halaman × 100). Jadwal project 3×/hari dengan beberapa project bisa menghabiskan 10.000 unit/hari; app berhenti di batas `YOUTUBE_DAILY_UNITS`. Kurangi `YOUTUBE_MAX_TERMS`/`YOUTUBE_SEARCH_PAGES` bila perlu. Video dengan komentar dimatikan dicatat "kosong".
- **Rangkuman isu** memakai AI: bisa meleset dan hanya berdasar judul/cuplikan; rekomendasi berupa saran analitik, bukan pernyataan resmi. Tanpa API key AI hanya muncul versi sederhana. Rangkuman baru dibuat otomatis tiap isu dibuka pertama kali (1 panggilan AI).
- **Jadwal membutuhkan cron:** tanpa baris cron `tick` di server, jadwal tidak berjalan (panel menampilkan peringatan "Cron belum berjalan"). Jadwal komentar Instagram/Threads/Facebook/TikTok/X tetap lewat crawler browser, jadi lambat bila postingan banyak.
- Jadwal lama "Jadwal crawling (WIB) pagi/siang" (crawling umum Overview) tidak berubah; jadwal baru ini khusus project dan komentar.
- Tabel baru dibuat otomatis (`project_topic_summaries`, `sched_log`); cadangkan `data/` sebelum deploy. Peta provinsi tidak diuji (berkasnya tidak ada di salinan uji).

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | YouTube (platform ke-7, pilihan, API key), centang + keranjang hapus massal, panel Rangkuman Isu + bar engagement/sentimen, panel jadwal di Pengaturan |
| `public/api.php` | Rute `topic`, `schedule`, hapus massal (`exclude {ids}`), uji koneksi YouTube, bersihkan nilai jadwal |
| `src/projects.php` | Platform YouTube, langkah antrian `pj_yt`, `project_links_exclude` |
| `src/comments.php` | Crawl komentar YouTube via API, status "empty" bila komentar dimatikan; batas per kiriman 500 dan antrian 3000 (sebelumnya 20 dan 100) |
| `src/config.php` | Platform sosial & koneksi YouTube, `YOUTUBE_API_KEY` bisa diatur dari Pengaturan |
| `src/ai.php` | Pengenalan tautan YouTube |
| `src/db.php` | Setelan baru `project_schedule`, `comment_schedule` |
| `cron.php` | Perintah `tick` |
| `tools/tests/test_project_comments.php` | Teks pesan disesuaikan (YouTube) |
| `.env.example`, `README.md`, `CHANGELOG.md` | Variabel YouTube, catatan fitur, entri ini |

### File ditambah
| File | Isi |
|---|---|
| `src/youtube.php` | Klien YouTube Data API v3: pencarian, kanal, statistik, komentar, kuota |
| `src/topics.php` | Rangkuman isu (AI + cadangan sederhana, cache) |
| `src/scheduler.php` | Penjadwal project & komentar (`tick`, slot, status) |
| `tools/tests/test_features.php` | Tes fitur-fitur di atas |

### Langkah deploy
1. Cadangkan folder `data/`, lalu unggah/timpa file di atas.
2. Aktifkan **YouTube Data API v3** di Google Cloud, buat API key, isi di Pengaturan → API key (atau `YOUTUBE_API_KEY` di `.env`); tekan *Uji*.
3. Pasang cron (crontab -e): `*/5 * * * * php8.3 /path/ke/cron.php tick >> /path/ke/data/cron.log 2>&1`
4. Pengaturan → "Jadwal crawling project & komentar": isi jam, centang project, Simpan jadwal.
5. (Opsional) `php tools/tests/test_features.php .`

---

## 2026-11-27 (5) — Pilihan warna, tampilan kedua "Sidebar Neon", izin kata kunci per user, grafik pas layar HP/tablet, logo & favicon

### Ringkasan
- **Grafik di HP & tablet:** grafik tren, peta, dan tiga wordcloud (judul isu, hashtag, komentar) digambar mengikuti lebar layar, termasuk saat layar diputar. Tidak perlu geser kanan/kiri. Di layar sempit angka pada peta yang saling menimpa disembunyikan (yang terbesar diutamakan; ketuk provinsi untuk rinciannya).
- **Tabel di tablet** (lebar 761–1199 piksel) kini berbentuk kartu seperti di HP. Judul panjang di tabel juga membungkus di layar 1200–1600 piksel. Label kolom pada baris grup (topik sama) yang keliru sudah diperbaiki.
- **Warna tema:** tombol palet di sebelah tombol terang/gelap, untuk semua pengguna. 8 pilihan (Jingga, Merah, Merah muda, Ungu, Biru, Toska, Hijau, Emas), warna bebas, dan tombol kembali ke warna bawaan. Latar, tombol, peta, dan favicon ikut berubah. Pilihan tersimpan per browser. Warna yang terlalu gelap/terang disesuaikan agar terbaca.
- **Tampilan kedua "Sidebar Neon"** (mengambil gaya contoh Zem: menu samping, bar atas, kartu rata, aksen bercahaya, breadcrumb; dibuat sendiri, tidak memakai kode atau aset template). Di desktop menu bisa disembunyikan; di HP/tablet menu menjadi laci dari tombol ☰.
- **Pengaturan tampilan (khusus administrator utama):** panel "Tampilan aplikasi" untuk memilih tampilan bawaan dan tampilan khusus tiap pengguna. Administrator lain tidak bisa mengubahnya (ditolak server).
- **Izin kata kunci & hashtag:** administrator bisa memberi izin ke user tertentu (centang di tabel Pengguna atau di form pengguna). User berizin bisa menambah dan menghapus kata kunci/hashtag project. Hapus/pulihkan link tetap khusus administrator, dan riwayat penghapusan link tidak ditampilkan kepada user.
- **Logo:** huruf "AS" terakhir mengikuti warna tema, sisanya putih. Di mode terang logo diberi latar gelap agar tulisan putih terbaca. Logo kini juga tampil di HP.
- **Favicon** baru sesuai logo (SVG, ICO, dan ikon layar utama iPhone).

Diuji dengan browser otomatis (Chromium) pada salinan database di arsip: lebar 320–1440 piksel, kedua tampilan, tema gelap dan terang. Hak akses: 31 uji langsung ke server lulus (administrator utama, administrator biasa, user dengan/tanpa izin). Semua tes PHP di `tools/tests` lulus. `test_api.py` masih memiliki 6 kegagalan yang sama dengan sebelum update ini.

### Perlu diketahui (jujur)
- Belum dicoba di perangkat asli maupun di Safari/iPhone dan Firefox. Warna turunan memakai `color-mix`, jadi butuh browser keluaran 2023 atau lebih baru.
- "Sidebar Neon" mirip gaya contoh, bukan salinan persis: grafik dan widget khusus template Zem tidak ditambahkan.
- Panel tampilan hanya muncul bila login sebagai `admin` dengan `ADMIN_PASSWORD` dari file `.env`.
- Perubahan tampilan/izin berlaku bagi user saat halaman dimuat ulang atau data disegarkan (izin diperiksa server seketika).
- Warna tema tidak ikut akun; di perangkat lain perlu dipilih lagi.
- Warna positif/netral/negatif pada grafik sengaja tidak ikut warna tema.
- Pada tampilan Sidebar Neon, font Poppins diambil dari Google Fonts; bila gagal dimuat, dipakai font sistem.
- Database mendapat dua kolom baru (`users.layout`, `users.can_terms`) otomatis saat pertama dibuka. Cadangkan folder `data/` sebelum deploy.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | Warna tema, tampilan Sidebar Neon, panel pengaturan tampilan, izin kata kunci, logo, grafik dan tabel responsif |
| `public/api.php` | Izin kata kunci & hashtag, pengaturan tampilan khusus administrator utama |
| `src/db.php` | Kolom baru `users.layout` dan `users.can_terms`, simpan tampilan bawaan |
| `CHANGELOG.md` | Entri ini |

### File ditambah
| File | Isi |
|---|---|
| `public/favicon.svg` | Ikon logo (vektor) |
| `public/favicon.ico` | Ikon logo 16/32/48 piksel |
| `public/apple-touch-icon.png` | Ikon layar utama iPhone/iPad 180 piksel |

### Deploy
Unggah `analisaas-update-2026-11-27-v9.zip` ke `/home/mastio/tmp/`, lalu:
```
cd /home/mastio/htdocs/analisaas.iotomagz.com
sudo -u mastio cp -a data /home/mastio/tmp/data-cadangan-sebelum-v9
sudo -u mastio unzip -o /home/mastio/tmp/analisaas-update-2026-11-27-v9.zip
systemctl restart analisaas-tiktok
```
Setelah itu muat ulang halaman dengan Ctrl+F5. Zip bersifat kumulatif.

---

## 2026-11-27 (4) — Tampilan baru "Liquid Glass" (desktop, tablet, HP) dan daftar hashtag bisa dibuka/tutup

### Ringkasan
- **Hashtag Cloud:** tombol "Semua N hashtag ▾" ada di kanan, sejajar dengan legenda Dominan positif/netral/negatif (di HP turun satu baris, tetap rata kanan). Daftar **tertutup secara bawaan** dan baru muncul bila diklik; klik lagi untuk menutup. Angka N mengikuti rentang waktu, subjek, dan grup yang dipilih.
- **Gaya kaca:** kartu dan panel tembus pandang, latar gelap hangat, aksen jingga, tombol dan menu berbentuk pil (mengacu pada contoh Dribbble "Liquid Glass Effect"; hanya gayanya, tata letak tetap milik Analisaas).
- **Menu:** di desktop dan tablet, sidebar kiri menjadi menu atas yang menempel saat digulir. "Sumber Data" dan "Project" menjadi menu turun (tutup dengan klik di luar atau Esc). Di HP menu tetap bisa digeser ke samping, berbentuk pil kaca.
- **Kartu statistik:** ikon dalam kotak, tombol panah di pojok; desktop 4 + 3, tablet 2 kolom.
- **Peta** berwarna hangat (sebelumnya biru neon).
- **Tema bawaan sekarang gelap.** Mode terang (krem hangat) tetap ada lewat tombol matahari/bulan; pilihan yang sudah tersimpan di browser tidak diubah.
- **Perbaikan HP:** halaman Overview dan Media Sosial tidak lagi melebar ke samping; kolom pencarian hashtag di HP tidak lagi gepeng.

Diuji dengan browser otomatis (Chromium) pada salinan database di arsip: lebar 320, 390, 820, 1180, dan 1440 piksel, tema gelap dan terang, semua halaman utama; menu turun, tombol hashtag, kalender, dan jendela kata kunci. Tidak ada error JavaScript.

### Perlu diketahui (jujur)
- Belum dicoba di perangkat asli maupun di Safari/iPhone dan Firefox.
- Efek blur kaca bisa terasa berat pada HP atau laptop lama (di HP blur sudah dikurangi). Browser tanpa dukungan blur otomatis memakai warna padat.
- Tes PHP dan Python tidak dijalankan ulang karena hanya tampilan (`public/index.html`) yang berubah.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | Gaya Liquid Glass, menu atas, responsif HP/tablet, tombol daftar hashtag |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Unggah `analisaas-update-2026-11-27-v8.zip` ke `/home/mastio/tmp/`, lalu:
```
cd /home/mastio/htdocs/analisaas.iotomagz.com
sudo -u mastio unzip -o /home/mastio/tmp/analisaas-update-2026-11-27-v8.zip
systemctl restart analisaas-tiktok
```
Setelah itu tekan Ctrl+F5 di browser. Paket ini kumulatif (sudah berisi v7). Bila v7 belum dipasang, cadangkan database di folder `data/` lebih dulu.

---

## 2026-11-27 (3) — Hashtag Cloud: tanpa potongan kata, semua hashtag dari semua platform tampil

### Ringkasan
Laporan: cloud memuat potongan seperti `#vir`, `#vira`, `#menp`, `#39`.

- **Penyebab:** hashtag dibaca dari judul (dipotong 140 huruf) dan cuplikan (dipotong 380–400 huruf). `#39` berasal dari kode HTML `&#39;` (tanda petik).
- **Sumber hashtag:** untuk Instagram, TikTok, Facebook, Threads, dan X kini dibaca dari **teks lengkap postingan** sebelum dipotong, lalu disimpan di kolom baru `sources.hashtags`.
- **Data lama:** potongan di ujung judul/cuplikan, kode HTML, angka saja, dan bagian alamat web tidak lagi dihitung. Bila postingan lama muncul lagi saat crawl, hashtag lengkapnya ditambahkan.
- **Semua hashtag tampil:** hashtag yang sama dengan kata kunci/nama subjek (mis. `#menperin`) tidak lagi disembunyikan. Di bawah cloud ada daftar **semua** hashtag beserta jumlah isunya (bisa diklik); cloud memuat yang terbanyak. "Top 10" membatasi keduanya.
- **Facebook:** tombol "Lihat selengkapnya" pada hasil pencarian dibuka. **TikTok:** caption lengkap pada gambar kartu ikut dibaca. **Threads:** tag topik satu kata yang tampil tanpa `#` ikut dihitung.
- Hashtag lebih dari 40 huruf tidak lagi terpotong.

Diuji pada salinan database yang ada di arsip (data s.d. ±22 Nov): contoh Kemenperin 303 → 243 hashtag, potongan seperti `vir`, `menp`, `men`, `menpe`, `39` hilang.

### Perlu diketahui (jujur)
- Hashtag yang sudah terpotong pada data lama tidak bisa dipulihkan kecuali postingannya ter-crawl lagi. Beberapa kata mirip potongan bisa masih tersisa pada data lama (sulit dibedakan dari hashtag asli).
- Pembacaan Facebook, Threads, dan TikTok yang baru diuji pada halaman tiruan, belum pada situs asli.
- X: tweet panjang yang dipotong ("Tampilkan lebih banyak") di hasil pencarian belum dibuka, jadi hashtag di bagian tersembunyi bisa terlewat.
- Hasil "AI web search" berupa ringkasan buatan AI, bukan teks asli: hashtagnya bisa tidak ada atau tidak persis.
- Hanya hashtag dari postingan/berita; hashtag di dalam komentar tidak dihitung.
- Cakupan mengikuti rentang waktu, subjek, dan grup yang dipilih, serta postingan yang lolos filter kata kunci project. Link yang dihapus/ditolak tidak dihitung.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | Daftar semua hashtag, kata kunci tidak disembunyikan, hashtag panjang diperkecil |
| `src/projects.php` | Aturan baca hashtag, pembersihan data lama, penyimpanan |
| `src/db.php` | Kolom `sources.hashtags` (dibuat otomatis) |
| `src/pipeline.php` | Menyimpan/melengkapi hashtag setelah crawl |
| `src/social_crawl.php` | Hashtag TikTok/Facebook/Threads/X dari teks lengkap |
| `src/instagram.php` | Hashtag dari caption lengkap |
| `tools/social_crawl.py` | Mengirim hashtag, buka "Lihat selengkapnya", tag Threads |
| `tools/tiktok_pydoll.py` | Membawa caption lengkap kartu TikTok |
| `tools/tests/test_social_crawl.py` | Tes tambahan |
| `CHANGELOG.md` | Entri ini |

### File ditambah
| File | Isi |
|---|---|
| `tools/tests/test_hashtags.php` | Tes hashtag cloud |

### Deploy
1. (Disarankan) cadangkan database: `cp /home/mastio/htdocs/analisaas.iotomagz.com/data/analisaas.db /home/mastio/tmp/analisaas.db.bak`
2. Unggah `analisaas-update-2026-11-27-v7.zip` (kumulatif) ke `/home/mastio/tmp/`, lalu sebagai root:
   `cd /home/mastio/htdocs/analisaas.iotomagz.com && sudo -u mastio unzip -o /home/mastio/tmp/analisaas-update-2026-11-27-v7.zip && systemctl restart analisaas-tiktok`
3. Muat ulang dashboard (Ctrl+F5), lalu klik ▶ Run pada project untuk melengkapi hashtag.

---

## 2026-11-27 (2) — Komentar TikTok: tab "Komentar" tidak lagi terpindah, balasan lebih lengkap

### Ringkasan
Hasil server: setelah profil TikTok dibuat ulang, uji manual membaca 43 dari 54 komentar, tetapi crawl dari dashboard masih "Komentar tidak terbaca" (0 komentar).

- **Penyebab yang terlihat:** tangkapan layar uji pukul 12.52 menunjukkan panel kanan berada di tab **"Anda mungkin suka"**. Kode mengklik ikon komentar (sifatnya buka-tutup) saat komentar belum sempat tampil. Sangat mungkin ini juga penyebab gagal di dashboard (tidak ada tangkapan layarnya).
- **Perbaikan:** komentar ditunggu muncul sendiri dulu; lalu tab "Komentar" yang terlihat diklik (ikon hanya dipakai bila tab tidak ada); bila masih kosong, halaman dimuat ulang sekali.
- **Balasan lebih lengkap:** semua tombol "Lihat N balasan / Lihat N lagi" dibuka tanpa klik ganda, diberi waktu muat lebih lama, dan crawler baru berhenti setelah 5 putaran tanpa komentar baru (sebelumnya 3).
- **Bukti saat gagal:** tangkapan layar kegagalan komentar otomatis disimpan di `data/social_debug/` (hanya beberapa yang terakhir).

### Perlu diketahui (jujur)
- Diuji pada halaman tiruan yang meniru perpindahan tab dan balasan lambat; belum pada TikTok asli.
- Jumlah komentar bisa tetap di bawah angka TikTok (mis. komentar yang dihitung tetapi tidak ditampilkan, atau batas `TIKTOK_COMMENT_LIMIT` / waktu per video).
- Tiap video bisa memakan waktu lebih lama.
- `data/social_debug/` bisa memuat tampilan akun yang login: jangan dibagikan sembarangan.

### File berubah
| File | Perubahan |
|---|---|
| `tools/tiktok_pydoll.py` | Pembukaan tab Komentar, kesabaran menggulir, debug otomatis saat gagal |
| `tools/social_crawl.py` | Pembukaan tombol balasan |
| `tools/tests/test_tiktok_pydoll.py` | Tes tab, balasan lambat, debug; perbaikan tes layanan yang kadang gagal |
| `.env.example` | `TIKTOK_COMMENT_WAIT`, `TIKTOK_COMMENT_STALE` |
| `README.md` | Lokasi tangkapan layar kegagalan |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada. (Saat berjalan, aplikasi bisa membuat folder `data/social_debug/`.)

### Deploy
1. Unggah `analisaas-update-2026-11-27-v6.zip` (kumulatif) ke `/home/mastio/tmp/`, lalu sebagai root:
   `cd /home/mastio/htdocs/analisaas.iotomagz.com && sudo -u mastio unzip -o /home/mastio/tmp/analisaas-update-2026-11-27-v6.zip && systemctl restart analisaas-tiktok`
2. Crawl ulang komentar dari dashboard (mulai dari sedikit postingan).

---

## 2026-11-27 — Penolakan TikTok saat crawl komentar: pesan jelas, jeda otomatis, perintah diagnosa

### Ringkasan
Laporan: crawl komentar TikTok masih gagal (`net::ERR_HTTP_RESPONSE_CODE_FAILURE` pada halaman video; sehari sebelumnya daftar komentar dijawab kosong).

- **Arti galat:** TikTok membalas halaman dengan kode galat HTTP tanpa isi. Ini penolakan dari sisi TikTok; sebab pastinya (IP server, sesi akun, atau videonya) **belum diketahui**.
- **Coba sekali lagi secara wajar:** crawler mampir ke beranda TikTok, lalu membuka video sekali lagi. Sebelumnya halaman yang sama diulang 3 kali.
- **Pesan jelas** berisi kode HTTP, dan keterangan apakah beranda ikut ditolak.
- **Jeda otomatis** `TIKTOK_COOLDOWN` (600 dtk) bila beranda ikut ditolak atau kodenya 403/429: pencarian dan komentar TikTok berikutnya tidak menghubungi TikTok. `login-check`, `--probe`, `--probe-post`, dan `diagnose` tetap jalan.
- **Perintah baru** `tiktok_pydoll.py diagnose <tautan video>`: membandingkan profil crawler dengan jendela tamu (tanpa login): beranda, video, status login, jawaban API komentar, lalu memberi kesimpulan.

### Perlu diketahui (jujur)
- **Update ini belum tentu membuat komentar muncul.** Bila TikTok menolak IP atau akun, kode tidak bisa memperbaikinya. Captcha tidak diselesaikan otomatis.
- Kenaikan jumlah pencarian TikTok pada entri (4) **mungkin** ikut memicu pembatasan (belum terbukti). Selama diagnosa, disarankan `TIKTOK_SEARCH_LIMIT=50`.
- Belum teruji pada TikTok asli maupun server Anda; diuji dengan Chromium sungguhan pada halaman tiruan yang membalas 403/404/429.
- Selama jeda, postingan yang di-crawl komentarnya langsung berstatus gagal; crawl ulang setelah jam yang disebut di pesan.

### File berubah
| File | Perubahan |
|---|---|
| `tools/tiktok_pydoll.py` | Tangani penolakan HTTP, jeda otomatis, perintah `diagnose` |
| `tools/tests/test_tiktok_pydoll.py` | Tes penolakan 403/404/429, jeda, diagnosa |
| `.env.example` | `TIKTOK_COOLDOWN` |
| `README.md` | Penjelasan penolakan, diagnosa, buat profil baru |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada. (Saat berjalan, aplikasi bisa membuat `data/tiktok_cooldown` sementara.)

### Deploy
1. Unggah `analisaas-update-2026-11-27-v5.zip` (kumulatif) ke `/tmp/`, lalu sebagai root:
   `cd /home/mastio/htdocs/analisaas.iotomagz.com && sudo -u mastio unzip -o /tmp/analisaas-update-2026-11-27-v5.zip && systemctl restart analisaas-tiktok`
2. Diagnosa: `sudo -u mastio -H /opt/analisaas-venv/bin/python tools/tiktok_pydoll.py diagnose "<tautan video>"`
3. Ikuti kesimpulannya; bila diminta profil baru, lihat README.

---

## 2026-11-26 (4) — Pencarian TikTok mengambil jauh lebih banyak hasil

### Ringkasan
Laporan: data TikTok hanya sedikit padahal pencarian manual menampilkan banyak. Dibandingkan dengan skrip Colab Pydoll yang Anda kirim.

- **Penyebab di kode:** tiap pencarian dibatasi 15 hasil (maks. 40), gulir berhenti setelah 3 kali tanpa hasil baru, dan hasil yang teksnya tidak memuat kata kunci dibuang tanpa dicatat.
- **Batas khusus TikTok** `TIKTOK_SEARCH_LIMIT` (bawaan 200, maks. 1000). Threads/Facebook/X tetap memakai `SOCIAL_CRAWL_LIMIT`.
- **Gulir mengikuti pola skrip Anda** (kontainer `#grid-main`, ditunggu lebih lama): maks. 80 guliran, berhenti setelah 6 kali tanpa hasil baru (`TIKTOK_STALE_LIMIT`) atau waktu habis (`TIKTOK_SEARCH_SECONDS`, 90 dtk per kata kunci). Hasil dikumpulkan sepanjang gulir.
- **TikTok dikerjakan lebih dulu** pada ▶ Run dengan jatah maks. 55% waktu bila ada platform lain.
- **Log lebih jelas:** jumlah kartu terbaca, jumlah guliran, alasan berhenti, dan jumlah yang dibuang karena tanpa kata kunci.
- **Pilihan baru `TIKTOK_KEEP_ALL=1`** (bawaan 0): pakai semua hasil pencarian TikTok, ditautkan ke subjek pemilik kata kunci. Kata pengecualian tetap berlaku.

### Perlu diketahui (jujur)
- **Belum teruji pada TikTok asli maupun server Anda.** Pada halaman tiruan berisi 150 kartu, semuanya terbaca (±83 dtk).
- Jumlah nyata bergantung pada TikTok, sesi login, dan waktu. Dengan 4 kata kunci dan platform lain aktif, tiap kata kunci mendapat sekitar 70 detik pada Run bawaan.
- Filter rentang tanggal Run tetap berlaku: video di luar periode dibuang.
- `TIKTOK_KEEP_ALL=1` bisa memasukkan video yang tidak relevan (hapus dengan 🗑).
- Data lebih banyak berarti Run lebih lama dan pemakaian AI (analisis sentimen/ringkasan) bisa naik. Akun juga lebih berisiko dibatasi TikTok.
- Masalah komentar TikTok kosong (entri 3) **belum diselesaikan** oleh update ini.

### File berubah
| File | Perubahan |
|---|---|
| `tools/tiktok_pydoll.py` | Gulir lebih sabar, batas waktu per pencarian, log hasil |
| `tools/social_crawl.py` | TikTok didahulukan dengan jatah waktu; `--probe tiktok` memakai batas baru |
| `src/social_crawl.php` | Batas TikTok terpisah, `TIKTOK_KEEP_ALL`, log yang dibuang |
| `.env.example` | `TIKTOK_SEARCH_LIMIT`, `TIKTOK_SEARCH_SECONDS`, `TIKTOK_SCROLLS`, `TIKTOK_STALE_LIMIT`, `TIKTOK_KEEP_ALL` |
| `README.md` | Keterangan jumlah hasil TikTok |
| `tools/tests/test_tiktok_pydoll.py` | Tes 150 hasil, batas waktu; perbaikan tes yang bergantung waktu |
| `tools/tests/test_social_crawl.php` | Tes batas TikTok, log, `TIKTOK_KEEP_ALL` |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
1. Unggah `analisaas-update-2026-11-26-v4.zip` (kumulatif) ke `/tmp/`, lalu sebagai root:
   `cd /home/mastio/htdocs/analisaas.iotomagz.com && sudo -u mastio unzip -o /tmp/analisaas-update-2026-11-26-v4.zip && systemctl restart analisaas-tiktok`
2. Di `.env`: bila ada `TIKTOK_SCROLLS=30`, ganti menjadi `80` atau hapus barisnya.
3. Uji: `sudo -u mastio -H /opt/analisaas-venv/bin/python tools/social_crawl.py --probe tiktok --term "Kemenperin"`

---

## 2026-11-26 (3) — Komentar TikTok selalu lewat Pydoll, ditambah jalur pengambilan langsung

### Ringkasan
Laporan: komentar TikTok tidak muncul padahal postingannya punya komentar.

- **Selalu Pydoll.** Sebelumnya, bila Pydoll tidak terbaca oleh Python di server, crawl komentar diam-diam memakai Playwright. Kini job gagal dengan pesan `[Pydoll] tidak bisa dipakai …`. Playwright hanya dipakai bila `TIKTOK_ENGINE=playwright` diisi sengaja. Pencarian video tidak berubah.
- **Jalur pengambilan langsung (baru).** Bila komentar belum terbaca atau belum lengkap, daftar komentar dan balasan diminta ke API komentar TikTok dari dalam halaman video di Chrome Pydoll (memakai sesi login Chrome itu), per 20 komentar dengan jeda, maks. 30 utas balasan.
- Halaman video dimuat utuh (media tidak diblokir), panel/tab komentar dibuka dengan lebih banyak cara, dan ada cadangan pembacaan tampilan lewat nama kelas.
- **Status jujur.** Komentar yang ada tetapi tidak terbaca tidak lagi dilaporkan "kosong", melainkan **error** berisi diagnosa (jawaban API, jumlah di tampilan, status login).

### Perlu diketahui (jujur)
- **Belum teruji pada TikTok asli maupun server Anda** (sandbox tidak bisa mengakses TikTok); diuji dengan halaman tiruan. Penyebab pasti di server Anda belum diketahui.
- TikTok bisa tetap menolak (captcha, belum login, IP server dibatasi). Captcha tidak diselesaikan otomatis.
- Bila masih gagal: kirim pesan error di dashboard dan keluaran `--probe-post`.
- Postingan yang sebelumnya berstatus "kosong" perlu di-crawl komentarnya lagi.

### File berubah
| File | Perubahan |
|---|---|
| `tools/tiktok_pydoll.py` | Pengambilan langsung dari API, tanpa blokir media, buka panel komentar, status/diagnosa |
| `tools/social_crawl.py` | Komentar TikTok wajib Pydoll; cadangan selektor komentar |
| `tools/tests/test_tiktok_pydoll.py` | Tes jalur langsung, status error, selektor cadangan |
| `tools/tests/test_social_crawl.py` | Tes Pydoll tidak aktif |
| `README.md` | Keterangan komentar TikTok |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
1. Unggah `analisaas-update-2026-11-26-v3.zip` (kumulatif, mencakup v2) ke `/tmp/`, lalu sebagai root:
   `cd /home/mastio/htdocs/analisaas.iotomagz.com && sudo -u mastio unzip -o /tmp/analisaas-update-2026-11-26-v3.zip` (`.env` dan `data/` tidak ditimpa). Bila Nginx popup VNC belum dipasang, ikuti langkah di entri (2).
2. Bila belum pernah: `bash deploy/install_tiktok.sh`, lalu pastikan `.env` berisi `COMMENTS_PYTHON=/opt/analisaas-venv/bin/python`.
3. `sudo systemctl restart analisaas-tiktok`.
4. Login TikTok lewat **Layar VNC** bila belum, lalu uji: `sudo -u mastio -H /opt/analisaas-venv/bin/python tools/social_crawl.py --probe-post "<tautan video>"`.

---

## 2026-11-26 (2) — Antrian browser, popup Layar VNC (administrator utama), komentar TikTok diperkuat

### Ringkasan
**1. Antrian browser (Playwright dan Pydoll tidak berjalan bersamaan)**
- ▶ Run, crawl komentar (termasuk Instagram), `probe`, dan `login-check` TikTok antre sesuai urutan kedatangan. Sebelum berganti mesin, browser sebelumnya ditutup.
- Crawl komentar memberi giliran setiap ≥2 postingan bila ada yang menunggu. Postingan yang belum dikerjakan kembali ke antrian, bukan "gagal".
- Layanan `analisaas-tiktok` kini hanya menyalakan Chrome saat dipakai atau saat layar VNC dibuka (sebelumnya selalu hidup). Layar virtual dan VNC tetap hidup.
- Dashboard dan log Run menampilkan bahwa crawler sedang menunggu giliran.

**2. Popup "Layar VNC"**
- Tombol **🖥 Layar VNC** di bar atas, hanya untuk administrator utama (`admin` + `ADMIN_PASSWORD`), tampil sebagai popup. Diperiksa di server (`vnc/auth`, `vnc/status`) dan oleh Nginx (`auth_request`), termasuk sambungan WebSocket; asal situs lain ditolak.

**3. Komentar TikTok**
- Fitur ini **sudah ada sebelumnya** (tombol 💬 Crawl komentar). Kini diperkuat: komentar dan balasan dibaca dari jawaban API halaman video (cadangan: tampilan halaman), batas 300 per video, nama akun memakai @handle. Komentar lama yang tersimpan dengan nama tampilan diperbarui di tempat (koreksi sentimen tetap).

**4. Perbaikan saat pengujian**
- Cookie login TikTok terbaru bisa hilang saat Chrome dihentikan; Chrome kini ditutup lewat perintah `Browser.close`, dan layanan memakai `KillMode=mixed`.

### Perlu diketahui (jujur)
- **Belum teruji pada TikTok asli maupun server Anda.** Diuji di sandbox dengan Chromium, Xvfb, x11vnc, noVNC, dan Nginx 1.24 sungguhan pada halaman tiruan.
- Potongan Nginx mengasumsikan template PHP CloudPanel (PHP di `127.0.0.1:8080`). Cek Vhost Anda; ada varian FastCGI (belum diuji).
- Popup yang terbuka menahan Chrome tetap hidup. Bila Chrome sudah hidup karena ditonton lalu crawler Playwright mulai, keduanya **bisa berjalan bersamaan**. Tutup popup bila selesai.
- ▶ Run menunggu giliran maks. 420 detik lalu melewati pencarian sosial. Run yang berjalan lebih dari 20 menit bisa dianggap macet oleh aplikasi.
- Kata sandi VNC dikirim ke browser administrator utama dan diisikan lewat bagian `#` alamat bingkai (tidak terkirim ke server/log).
- Sambungan VNC yang sudah terbuka tidak diputus saat logout di tab lain; putus setelah popup ditutup.
- Captcha tetap diselesaikan manual (lewat popup).
- `tools/tests/test_api.py` masih gagal 6 butir, sama seperti sebelum perubahan ini.

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | Antrian browser, tutup mesin lain sebelum berganti, komentar TikTok dari API |
| `tools/instagram_comments.py` | Ikut antrian browser |
| `tools/tiktok_pydoll.py` | Chrome sesuai kebutuhan, komentar dari jawaban API, tutup Chrome dengan baik |
| `src/comments.php` | Postingan ditunda kembali ke antrian, status antrian, komentar tanpa duplikat |
| `src/social_crawl.php` | Batas waktu Run memperhitungkan waktu menunggu |
| `public/api.php` | `vnc/auth`, `vnc/status`, penanda tombol di `meta` |
| `public/index.html` | Tombol dan popup Layar VNC, teks menunggu giliran |
| `deploy/analisaas-tiktok.service` | `KillMode=mixed` |
| `deploy/install_tiktok.sh` | Petunjuk Nginx |
| `.env.example` | `BROWSER_QUEUE*`, `TIKTOK_KEEP_CHROME`, `TIKTOK_IDLE_CLOSE`, `TIKTOK_COMMENT_LIMIT` |
| `README.md` | Panduan popup VNC, antrian, komentar TikTok |
| `tools/tests/test_tiktok_pydoll.py` | Tes Chrome sesuai kebutuhan, komentar API, cookie |
| `tools/tests/test_project_comments.php` | Status antrian browser |
| `CHANGELOG.md` | Entri ini |

### File ditambah
| File | Isi |
|---|---|
| `tools/browser_queue.py` | Antrian giliran browser |
| `deploy/nginx-tiktok-vnc.conf` | Potongan Vhost Nginx untuk popup VNC |
| `tools/tests/test_browser_queue.py` | Tes antrian |
| `tools/tests/test_browser_queue.php` | Tes sisi PHP dan akses VNC |

### Deploy
Zip `analisaas-update-2026-11-26-v2.zip` sudah **mencakup update pertama hari ini**; cukup pasang zip ini.
1. Cadangkan folder situs. Unggah zip ke `/tmp/`, lalu sebagai root:
   `cd /home/mastio/htdocs/analisaas.iotomagz.com && sudo -u mastio unzip -o /tmp/analisaas-update-2026-11-26-v2.zip`
2. `bash deploy/install_tiktok.sh` (wajib dijalankan ulang karena berkas layanan berubah), lalu `systemctl restart analisaas-tiktok`.
3. Di `.env` pastikan `COMMENTS_PYTHON=/opt/analisaas-venv/bin/python` dan `ADMIN_PASSWORD` terisi.
4. CloudPanel → Vhost: tempel `deploy/nginx-tiktok-vnc.conf`.
5. Ctrl+F5, klik **🖥 Layar VNC**, login akun TikTok cadangan bila belum, tutup popup, lalu:
   `sudo -u mastio -H /opt/analisaas-venv/bin/python tools/tiktok_pydoll.py login-check`
6. Cek: `sudo -u mastio php8.3 cron.php social check`, lalu ▶ Run.

---

## 2026-11-26 — TikTok pakai Pydoll + Chrome Linux + VNC, muat ulang otomatis (tab & model AI), dashboard lebih cepat

### Ringkasan

**1. Crawl TikTok (mengikuti pendekatan `Pydoll_Tiktok.ipynb`)**
- Pencarian dan komentar TikTok kini memakai **Pydoll + Google Chrome Linux** di **layar virtual Xvfb**, bisa dilihat dan dikendalikan lewat **VNC / noVNC**. Threads, Facebook, dan X tetap Playwright. Format hasil ke aplikasi tidak berubah.
- Layanan systemd `analisaas-tiktok` menjaga Xvfb, fluxbox, Chrome, x11vnc, dan noVNC tetap hidup. Tanpa layanan, crawler menyalakan Chrome sendiri (tanpa VNC) lalu menutupnya.
- Sesi: login langsung di layar VNC lalu `tiktok_pydoll.py login-check`, atau tetap unggah `data/social_session/tiktok.json` (cookie diimpor otomatis).
- Seperti notebook: pencarian `tiktok.com/search?q=`, menggulir `#grid-main`, kartu `grid-item-container-`, caption dari teks `alt` gambar. Hasil dikumpulkan lintas gulir.
- Beda dari notebook (sengaja): VNC **wajib kata sandi** dan hanya di 127.0.0.1; **proxy SOCKS5 publik tidak dipakai** (cookie login akan lewat server orang lain; isi `TIKTOK_PROXY` hanya dengan proxy tepercaya); jeda tetap `sleep(10)` diganti menunggu sampai isi muncul.
- Cadangan: `TIKTOK_ENGINE=playwright` = cara lama. Bila Pydoll belum terpasang, otomatis memakai cara lama.

**2. Muat ulang otomatis: tab/halaman tertutup**
- Tab crawler tertutup/crash → tab baru dibuka dan pencarian diulang. Chrome mati/macet → dinyalakan ulang. Halaman kosong atau "Something went wrong" → dimuat ulang (`TIKTOK_PAGE_RETRIES`).
- Layanan VNC: tab utama ditutup → dibuka lagi; Chrome, VNC, atau layar mati → dinyalakan lagi.
- Dashboard: data disegarkan saat kembali ke tab (ditinggal lebih dari 1 menit), saat halaman dipulihkan, dan saat internet tersambung lagi. Tidak menyegarkan halaman saat jendela terbuka, ada yang dicentang/diisi, atau di Pengaturan. Project terakhir diingat.

**3. Muat ulang otomatis: model AI**
- Timeout, server sibuk (5xx), dan batas laju → dicoba ulang dengan jeda (`AI_RETRIES`, bawaan 2; timeout maks. 2 kali menunggu).
- Model tidak tersedia atau terus sibuk → otomatis ganti model cadangan; daftar model Gemini diambil ulang; model bermasalah dihindari sementara (`data/ai_health.json`).
- Jawaban AI kosong / bukan JSON → diminta sekali lagi. Bila `AI_PROVIDER=auto` dan OpenAI tetap gagal → pindah ke Gemini.
- Ringkasan isu yang gagal dicoba ulang otomatis saat dibuka (kegagalan sudah lebih dari 5 menit, sekali per sesi).
- Perintah baru: `php cron.php ai status` dan `php cron.php ai refresh`.

**4. Halaman lebih cepat**
- Halaman tampil lebih dulu; data diminta bersamaan; peta dan font Google tidak lagi menahan tampilan.
- Halaman selain Project tidak lagi mengunduh seluruh data project (±772 KB). Di halaman Project, data tampil dulu, komentar menyusul.
- Respons API dikompres gzip (data project uji: 772 KB → 239 KB).
- Permintaan baca yang gagal (jaringan putus, 502/503/504) diulang otomatis; muat awal yang gagal dicoba lagi sendiri.

Waktu sampai isi halaman tampil, simulasi Chrome 5 Mbps / latensi 80 ms, data salinan Anda, nilai tengah 3 kali:

| Halaman | Sebelum → sesudah (font Google lambat 1 dtk) | Sebelum → sesudah (font cepat) |
|---|---|---|
| Overview | 1,97 → 0,96 dtk | 1,27 → 0,95 dtk |
| Project | 3,56 → 1,55 dtk | 2,89 → 1,51 dtk |
| Media Online | 1,93 → 0,72 dtk | 1,25 → 0,71 dtk |
| Isu Terverifikasi | 2,40 → 0,94 dtk | 1,73 → 0,96 dtk |

### Perlu diketahui (jujur)
- **Belum teruji pada TikTok asli** (tidak bisa dibuka dari sandbox). Diuji dengan Google Chrome + Xvfb + x11vnc sungguhan pada halaman tiruan: gulir, tab ditutup, browser dimatikan, halaman kosong, captcha, login, komentar, layanan VNC.
- **Captcha tidak diselesaikan otomatis.** Crawler menunggu `TIKTOK_CAPTCHA_WAIT` (60 dtk) supaya Anda menyelesaikannya lewat VNC. Dari IP datacenter, TikTok bisa terus menampilkan captcha atau memblokir. Tetap melanggar ketentuan layanan TikTok: pakai akun cadangan.
- "Muat halaman lambat" saya tangani untuk dashboard dan crawler TikTok. Angka di atas hasil simulasi; **bila Nginx server Anda sudah mengompres JSON, selisih di server asli lebih kecil**.
- Chrome yang terus hidup memakai memori ratusan MB; layanan dibatasi 2 GB dan 2 inti CPU supaya situs lain di server tidak terganggu.
- Port debug Chrome (9333) hanya di 127.0.0.1, tetapi user lain di server yang sama bisa menyambung ke sana. Lihat aturan `iptables` di README.
- Skrip pemasang dan berkas systemd **belum dijalankan di server sungguhan** (hanya cek sintaks).
- Ganti model otomatis bisa memakai model cadangan yang tarifnya berbeda (mis. gpt-4o-mini ↔ gpt-4o). Pemulihan AI diuji dengan server tiruan, bukan API asli.
- `tools/tests/test_api.py` gagal 6 butir, sama persis pada kode sebelum perubahan ini (belum diperbaiki).
- `CHANGELOG.md` di zip yang Anda kirim hanya sampai 19 Nov (4); entri (5)–(8) dari log di Project disatukan kembali.

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | TikTok diarahkan ke mesin Pydoll; aturan captcha/login TikTok dipakai bersama |
| `src/social_crawl.php` | Login lewat VNC dikenali sebagai sesi TikTok |
| `src/ai.php` | Coba ulang, ganti model, minta ulang jawaban rusak |
| `public/api.php` | Kompresi gzip, daftar project + label subjek, penyegaran catatan model saat key diubah |
| `public/index.html` | Muat paralel, coba ulang, segarkan otomatis, project terakhir diingat, font tidak menahan |
| `cron.php` | `ai status` / `ai refresh` |
| `tools/requirements.txt` | `pydoll-python` |
| `.env.example` | Pengaturan `TIKTOK_*`, `AI_RETRIES`, `*_MODEL_FALLBACK` |
| `README.md` | Panduan TikTok VNC, pemulihan AI dan kecepatan |
| `CHANGELOG.md` | Entri ini |

### File ditambah
| File | Isi |
|---|---|
| `tools/tiktok_pydoll.py` | Mesin TikTok Pydoll + layanan desktop VNC |
| `deploy/install_tiktok.sh` | Pemasang paket, Chrome, Pydoll, layanan |
| `deploy/analisaas-tiktok.service` | Layanan systemd |
| `tools/tests/test_tiktok_pydoll.py` | Tes mesin TikTok dan VNC |
| `tools/tests/test_ai_retry.php` | Tes pemulihan model AI |

### Deploy
1. Cadangkan folder situs. Unggah zip ke `/tmp/`, lalu sebagai root:
   `cd /home/mastio/htdocs/analisaas.iotomagz.com && sudo -u mastio unzip -o /tmp/analisaas-update-2026-11-26.zip`
   (`.env`, `data/`, dan `projects/` tidak tersentuh.)
2. Pasang TikTok: `bash deploy/install_tiktok.sh`
3. Di `.env` pastikan `COMMENTS_PYTHON=/opt/analisaas-venv/bin/python`.
4. Kata sandi VNC: `cat data/tiktok_vnc.pass`. Di komputer Anda: `ssh -L 6099:127.0.0.1:6099 root@198.44.31.92`, buka `http://127.0.0.1:6099/vnc.html`.
5. Login akun TikTok cadangan di layar VNC (atau pakai `tiktok.json` yang ada), lalu:
   `sudo -u mastio -H /opt/analisaas-venv/bin/python tools/tiktok_pydoll.py login-check`
6. Cek: `sudo -u mastio php8.3 cron.php social check`, lalu ▶ Run. Muat ulang dashboard dengan Ctrl+F5.
7. Bila TikTok bermasalah: `journalctl -u analisaas-tiktok -n 50`, atau sementara isi `TIKTOK_ENGINE=playwright`.

---

## 2026-11-19 (8) — Nomor halaman di semua daftar link + filter Top 10 untuk wordcloud/hashtag cloud

### Ringkasan
- **Nomor halaman** (« 1 2 3 4 5 6 7 … 122 ») menggantikan tombol "Tampilkan 25 lagi" di semua daftar: daftar isu per sentimen/platform (Instagram, Facebook, Threads, X, TikTok, media online), daftar per provinsi, Top isu, kata wordcloud, hashtag, **Status crawl per postingan**, dan **Daftar komentar**. 25 baris per halaman; halaman aktif ditandai warna tema, « » untuk sebelum/berikutnya, "…" untuk lompatan. Halaman otomatis kembali ke 1 saat pilihan daftar/filter berganti, dan tampilan bergeser ke daftar bila perlu. Teks hitungan kini "Menampilkan 26–50 dari 120 isu".
- **Filter Top 10** (tombol *Top 10* / *Semua*) di panel **Wordcloud Isu**, **Hashtag Cloud Isu**, dan **Wordcloud Komentar SocMed**. Bawaan tetap *Semua* (perilaku lama).
- **Status crawl per postingan:** "Pilih semua" kini memilih **semua postingan di semua halaman** (mis. 80), tidak hanya yang tampil, dengan penanda "N dipilih dari 80". **Crawl ulang terpilih** dikirim bertahap 20 per permintaan (batas server); antrian server maks. 100 postingan, kelebihannya ditolak server dengan pesan.
- Kotak "pilih semua" di header daftar isu tetap memilih baris di halaman yang sedang tampil (maks. 20).

### Perlu diketahui
- Diuji di Chromium (desktop 1280 px dan HP 375 px) dengan data contoh diperbanyak (±135 isu, 80 status): ganti halaman, halaman terakhir, pilih semua lintas halaman, Top 10 (kata 23→10, hashtag 37→10), tanpa galat JS dan tanpa luapan ke samping. Pola "…" diuji untuk 122 halaman (awal, tengah, akhir).
- Pilihan Top 10 tidak disimpan setelah halaman dimuat ulang.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | Komponen nomor halaman (HTML/CSS/JS) di 7 daftar, tombol Top 10 pada 3 wordcloud, pilih semua lintas halaman di Status crawl |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Timpa `public/index.html`, lalu muat ulang keras (Ctrl+F5). Tanpa perubahan server/database.

---

## 2026-11-19 (7) — Status crawl per postingan: pilih semua, crawl ulang, hapus; rapikan teks panel komentar

### Pemeriksaan file `index.html` yang Anda unggah
- Dibandingkan dengan versi sebelumnya (v22): **tidak ada fungsi/JS yang berubah**. Hanya 9 baris HTML berubah, semuanya teks: deskripsi di bawah judul panel dikosongkan (Persebaran Isu Indonesia, Tren sentimen, Daftar isu, Sebaran Isu per Provinsi, Wordcloud Isu, Top Isu, Ikhtisar, Hashtag Cloud Isu), catatan "Interaksi = suka + komentar…" di Ikhtisar dihapus, judul memakai huruf kapital awal kata, dan lencana hashtag menjadi "# HASHTAG". Perubahan itu **dipertahankan** dan perubahan di bawah ini dibuat di atas file Anda.

### Ringkasan
- Judul panel menjadi **"Wordcloud Komentar SocMed"**.
- Dihapus: kalimat "N komentar dari N postingan … pada rentang waktu terpilih", petunjuk "Centang kotak di kiri judul postingan …" (keterangan sesi login dll.), keterangan di bawah wordcloud komentar ("Makin besar kata … dikoreksi manual"), dan keterangan di bawah hashtag cloud ("Makin besar hashtag …"). Legenda warna sentimen tetap ada.
- **Status crawl per postingan:**
  - Kotak centang di tiap baris, tombol **Pilih semua** dan **Batal pilih semua**.
  - Di samping **Lihat**: tombol **🔄 Crawl ulang komentar** (postingan itu) dan **🗑 Hapus** (administrator saja; sama seperti 🗑 di daftar isu: link dikeluarkan dari project, bisa dipulihkan lewat ⚙ Kata kunci & hashtag → Link dihapus).
  - Bila ada yang dicentang muncul **🔄 Crawl ulang terpilih** (maks. 20 sekali crawl, sisanya diabaikan dengan pemberitahuan) dan **🗑 Hapus terpilih** (administrator, dengan konfirmasi).
  - Crawl ulang memakai antrian komentar yang sudah ada; komentar tidak digandakan.

### Perlu diketahui
- Panel Status menampilkan maks. 30 postingan; "Pilih semua" memilih yang tampil.
- "Hapus" saya artikan menghapus **link postingan dari project** (bukan menghapus komentarnya saja). Bila yang dimaksud menghapus komentar tersimpan saja, kabari saya.
- Diuji di Chromium (desktop 1280 px dan HP 375 px, data contoh): pilih/batal semua, crawl ulang satu postingan mengirim permintaan yang benar, tanpa galat JS dan tanpa luapan ke samping. Hapus tidak dijalankan pada uji (memakai fungsi 🗑 yang sudah ada).

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | Judul/teks panel komentar, tombol pada Status crawl per postingan, CSS dan JS-nya (berbasis file yang Anda unggah) |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Timpa `public/index.html`, lalu muat ulang keras (Ctrl+F5). Tanpa perubahan server/database.

---

## 2026-11-19 (6) — "Pilih semua" jadi satu kotak di header kolom "Judul / Media"

### Ringkasan
- Teks "Pilih semua postingan media sosial di daftar ini untuk crawl komentar" dihapus. Sekarang hanya **satu kotak centang di header kolom "Judul / Media"**, sejajar dengan kotak di tiap baris.
- Centang = pilih semua postingan media sosial di daftar itu; hilangkan centang = batalkan semuanya. Setengah terisi bila hanya sebagian terpilih. Batas 20 per sekali crawl dan pemberitahuannya tidak berubah. Bilah crawl tetap tersembunyi saat 0 dipilih.
- Di HP (tabel berubah jadi kartu) header disembunyikan, jadi untuk daftar ini header diperlihatkan sebagai satu baris berisi kotak tersebut.
- Diuji di Chromium (desktop 1280 px dan HP 375 px, data contoh): pilih semua 5/5, batal 0, tanpa galat JS dan tanpa luapan ke samping.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | Kotak pindah ke header tabel di 5 daftar isu, CSS dan JS penyesuaian, aturan tampilan HP |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Timpa `public/index.html`, lalu muat ulang keras (Ctrl+F5).

---

## 2026-11-19 (5) — Kotak "Pilih semua" untuk crawl komentar + bilah pilihan tersembunyi saat 0 dipilih

### Ringkasan
- Setiap **daftar isu** di dashboard Project (daftar per sentimen/platform, provinsi, Top isu, kata wordcloud, hashtag) kini punya kotak centang **"Pilih semua postingan media sosial di daftar ini untuk crawl komentar"** di atas tabel. Mencentangnya memilih semua postingan Instagram/Facebook/Threads/X/TikTok yang tampil di daftar itu (berita media online tidak ikut karena tidak bisa di-crawl komentarnya); membatalkannya melepas pilihan daftar itu. Tampil setengah terisi bila hanya sebagian yang dipilih, dan tersembunyi bila daftar tidak memuat postingan media sosial.
- Batas per sekali crawl tetap berlaku (20): bila daftar lebih banyak, yang dipilih 20 pertama dan muncul pemberitahuan.
- **Bilah "N postingan dipilih / 💬 Crawl komentar / Kosongkan" kini otomatis tersembunyi saat 0 postingan dipilih**; muncul begitu ada yang dipilih dan hilang lagi setelah Kosongkan atau setelah crawl dimulai. (Sebelumnya tampil terus selama ada kotak centang di layar.)
- Tombol "Pilih semua yang tampil" di bilah tetap ada (memilih dari semua daftar yang sedang terbuka).

### Perlu diketahui
- Karena bilah baru muncul setelah ada yang dipilih, pemilihan pertama dilakukan lewat kotak centang di baris atau kotak "Pilih semua" di atas daftar.
- Diuji di browser (Chromium, desktop 1280 px dan HP 375 px) dengan data contoh: bilah tersembunyi pada 0 dipilih, pilih semua → 5 dari 5 + bilah muncul, batal → bilah hilang, satu dipilih → kotak "semua" setengah terisi, Kosongkan → bilah hilang; tanpa galat JS dan tanpa luapan ke samping. Batas 20 postingan tidak teruji dengan data contoh (hanya 5 postingan).

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | Kotak "Pilih semua" di 5 daftar isu, bilah pilihan tersembunyi saat 0 dipilih, gaya CSS-nya |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Unggah `public/index.html` (timpa) lalu muat ulang keras (Ctrl+F5) bila masih tampil lama. Tanpa perubahan server/database.

---

## 2026-11-19 (4) — Sinkron RSS: ulangi yang gagal, feed kategori tidak diganti feed umum, hapus feed

### Latar belakang
- Hasil `feeds sync` di server: 34 feed baru aktif (Antara, CNN Indonesia, CNBC, Detik, Tempo Bisnis, Viva, Kumparan, BBC Indonesia, dll.), 15 sudah ada, 9 gagal.
- Dua kekurangan alat ditemukan: (1) **Antara - Top News** sempat aktif pada uji `dry` (30 item) tetapi gagal pada jalan sungguhan (kegagalan sesaat/pembatasan banyak permintaan ke satu host), lalu **diganti `antaranews.com/feed`**, feed umum yang bukan "Top News"; (2) tidak ada cara menghapus feed yang salah dari daftar.
- Gagal bukan karena tautan: **Tempo Dunia/Metro/Olahraga/Gaya, Media Indonesia, Tirto → HTTP 403** (situs menolak permintaan dari server/UA ini), **Mojok → HTTP 200 tetapi tak ada item terbaca** (kemungkinan halaman penghalang/bukan RSS), **Beritasatu dan Antara Megapolitan → 404** (tautan tidak ada).

### Ringkasan
- Feed yang gagal kini **diulang sekali** (jeda, 4 sekaligus) sebelum dianggap mati; alasan gagal menyebut "tidak ada item terbaca" bila HTTP 200 tetapi isinya bukan feed.
- **Feed kategori** (tautan bernama kategori, mis. `/rss/top-news.xml`, `/politik/rss`) hanya diganti feed yang **jalurnya memuat nama kategori** atau pola `/feed` di bawah jalur yang sama; **tidak lagi diganti feed umum situs**. Feed induk (mis. `/rss`) tetap boleh diganti feed umum. Bila tidak ada pengganti yang cocok, dilaporkan `✕`.
- `php cron.php feeds remove <url>` menghapus feed berdasarkan alamat (abaikan http/https, www, slash akhir), dengan cadangan `feeds.json.bak`.

### Perlu diketahui (jujur)
- **403 tidak bisa diperbaiki dengan mengganti tautan.** Penyebabnya biasanya pemblokiran berdasarkan User-Agent atau IP datacenter. Untuk membedakannya, uji di server: `curl -s -o /dev/null -w "%{http_code}\n" https://rss.tempo.co/dunia` (UA bawaan curl) lalu `curl -s -o /dev/null -w "%{http_code}\n" -A "Mozilla/5.0" https://rss.tempo.co/dunia`. Bila hanya yang kedua 200, masalahnya UA; bila keduanya 403, masalahnya IP server dan feed itu praktis tidak bisa dipakai dari VPS ini. **Tempo Nasional yang sudah ada sebelumnya juga bisa terkena hal yang sama** (cek dengan `feeds check`).
- Teruji pada server RSS tiruan (kasus kategori diganti feed kategori, kategori tidak diganti feed umum, induk diganti feed umum, pola `/feed`, mati total, hapus feed, jalan ulang); belum pada situs asli.

### File berubah
| File | Perubahan |
|---|---|
| `src/collectors.php` | Ulang sekali yang gagal, aturan pengganti feed kategori, alasan gagal lebih jelas, `feeds_remove()` |
| `cron.php` | `feeds remove <url>` |
| `tools/tests/test_feeds_sync.php` | Tes aturan baru dan hapus feed |
| `README.md` | Catatan `feeds remove` |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
1. Unggah file di atas (timpa).
2. Buang feed pengganti yang salah, lalu sinkron ulang:
   `cd /home/mastio/htdocs/analisaas.iotomagz.com && sudo -u mastio php8.3 cron.php feeds remove https://www.antaranews.com/feed && sudo -u mastio php8.3 cron.php feeds sync`
   (Top News akan dicoba lagi dengan tautan aslinya; Megapolitan tetap gagal 404, itu wajar.)
3. `sudo -u mastio php8.3 cron.php feeds check` untuk melihat feed yang masih mati (termasuk yang sudah ada sebelumnya).

---

## 2026-11-19 (3) — Tambah 58 feed RSS media online + alat sinkron (uji aktif, cari pengganti)

### Latar belakang
- Permintaan: menambah 58 tautan RSS (Antara, CNN Indonesia, CNBC Indonesia, Detik, Tempo, dll.) ke daftar RSS media online, memastikan aktif, dan mengganti dengan tautan aktif bila ada yang mati.
- Daftar RSS tersimpan di `data/feeds.json` (di server, tidak ikut diunggah), dan sandbox saya tidak bisa membuka situs berita, jadi **keaktifan tiap feed tidak bisa saya uji dari sini**. Alat sinkron ini dijalankan di server Anda dan mengujinya dengan cara yang sama seperti crawler (`http_multi` + `parse_feed`).

### Ringkasan
- **`php cron.php feeds sync`**: membaca `tools/feeds_import.json` (58 feed, sudah diberi nama), lalu untuk tiap feed: sudah ada → dilewati; baru dan aktif (HTTP 2xx + minimal 1 item terbaca) → ditambahkan; mati → dicari **pengganti aktif** (tautan `<link rel="alternate">` di beranda situs yang jalurnya paling mirip, lalu pola `/feed`, `/rss`, `/rss.xml`, `/feed.xml`), dan bila tidak ada yang aktif → dilaporkan sebagai gagal dan **tidak** ditambahkan.
- `data/feeds.json` dicadangkan ke `feeds.json.bak` sebelum ditulis. `php cron.php feeds sync dry` = uji tanpa menyimpan. Berkas lain: `feeds sync berkas.json`.
- **`php cron.php feeds check`**: menguji semua feed yang terpasang dan menampilkan yang mati.
- Daftar dikenali per tautan (tanpa memedulikan http/https, www, slash akhir), jadi tidak ada duplikat; menjalankan ulang aman. Nama feed sudah diberi format "Media - Kategori" (mis. "Detik - Finance").

### Perlu diketahui (jujur)
- Dari 58 tautan, sebagian sudah ada di daftar Anda (contoh di salinan saya: 15 sudah ada, mis. Antara Terkini, Detik, CNN Indonesia, Tempo Nasional, Republika). Sisanya baru.
- **Sebagian tautan yang Anda berikan mungkin sudah tidak aktif** (beberapa media menutup/memindahkan RSS atau menolak User-Agent non-browser). Alat ini menanganinya dengan mencari pengganti; hasil akhir tampil di keluaran (`+` ditambah, `↻` pengganti, `=` sudah ada, `✕` gagal). Pengganti dipilih otomatis dari beranda situs: **periksa daftarnya** sebelum menganggap benar, terutama bila pengganti berupa feed umum untuk sebuah feed kategori.
- Banyak feed berkategori saling tumpang tindih (mis. Detik News ⊂ Detik). Artikel yang sama otomatis dibuang oleh cek silang, tetapi crawling RSS akan memakai waktu lebih lama (±110 feed, dijalankan paralel, batas 15 dtk per feed).
- Teruji pada server RSS tiruan lokal (feed baik, Atom, mati dengan pengganti dari beranda, mati dengan pengganti pola `/feed`, mati total, duplikat, dry-run, jalan ulang); tidak diuji pada situs berita asli.

### File berubah
| File | Perubahan |
|---|---|
| `src/collectors.php` | Fungsi `feed_valid()`, `feed_abs()`, `feed_candidates()`, `feeds_sync()` |
| `cron.php` | Perintah `feeds check` dan `feeds sync [berkas] [dry]` |
| `README.md` | Catatan fitur sinkron feed |
| `CHANGELOG.md` | Entri ini |

### File ditambah
| File | Isi |
|---|---|
| `tools/feeds_import.json` | 58 feed yang diminta (nama + URL) |
| `tools/tests/test_feeds_sync.php` | Tes sinkron feed dengan server RSS tiruan |

### Deploy
1. Unggah file di atas (timpa/tambah). Tanpa migrasi database.
2. Uji dulu tanpa menyimpan, sebagai user situs: `cd /home/mastio/htdocs/analisaas.iotomagz.com && sudo -u mastio php8.3 cron.php feeds sync dry` (sesuaikan nama php dengan cron Anda).
3. Bila hasilnya wajar, simpan: `sudo -u mastio php8.3 cron.php feeds sync`
4. Cek hasil akhir: `sudo -u mastio php8.3 cron.php feeds check`. Tombol uji RSS di Pengaturan juga memakai daftar yang sama.
5. Kirim keluaran langkah 2/3 bila ada baris `✕` atau pengganti yang meragukan; daftar bisa saya perbaiki.

---

## 2026-11-19 (2) — TikTok: captcha puzzle berbahasa Indonesia dikenali sebagai `blocked`

### Latar belakang
- Hasil `--probe tiktok --term Menperin` (struct + tangkapan layar): halaman pencarian TikTok menampilkan **captcha puzzle** ("Tarik penggeser agar sesuai dengan puzzle") di atas kartu hasil yang masih berupa kerangka abu-abu. Struct: `desc_cards: 0`, `video_links: 1` (hanya tautan panel Notifikasi).
- **Itulah penyebab data TikTok tidak ada:** TikTok menahan sesi dengan captcha sehingga hasil pencarian tidak pernah dimuat. Ini bukan masalah pembaca kartu.

### Ringkasan
- Deteksi captcha TikTok diperluas: frasa Indonesia ("tarik penggeser", "sesuai dengan puzzle", "pilih 2 objek") dan Inggris tambahan, serta elemen berid/berkelas `captcha`. Hasilnya kini `blocked` dengan pesan jelas (bukan `no_results`), dan Run tidak menekan TikTok lagi pada pencarian berikutnya.
- Tidak ada perubahan lain.

### Perlu diketahui (jujur)
- **Kode tidak bisa menyelesaikan captcha** (dan tidak seharusnya mencoba mengakalinya). Agar TikTok bisa dipakai, captcha harus lolos secara manual: buka TikTok di Chrome biasa dengan akun itu, cari kata kunci dan selesaikan puzzle, lalu buat ulang sesi (`--login tiktok`). Tidak ada jaminan: sesi dari IP server (datacenter) berbeda dengan IP laptop sering langsung kena captcha lagi. Bila itu terjadi, TikTok praktis tidak layak untuk crawling otomatis dari VPS ini; pertimbangkan membiarkannya nonaktif (hapus `data/social_session/tiktok.json`).
- Item sampah panel Notifikasi yang sudah masuk bisa dihapus dengan 🗑.
- Teruji pada halaman tiruan yang meniru tangkapan layar; belum pada TikTok asli.

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | `wall_status` TikTok: frasa & elemen captcha tambahan |
| `tools/tests/test_social_crawl.py` | Tes captcha puzzle Indonesia + kartu kerangka → `blocked` |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Ganti `tools/social_crawl.py` di server. Kosongkan `SOCIAL_CRAWL_DEBUG=` di `.env` dan hapus isi `data/social_debug/` setelah selesai.

---

## 2026-11-19 — TikTok: panel Notifikasi terbaca sebagai hasil pencarian

### Latar belakang
- Setelah login TikTok berhasil, satu-satunya yang ter-crawl adalah entri berjudul "TikTok Menperin Unggah Notifikasi Semua aktivitas Sebutan dan tanda Pengikut Baru Notifikasi Sistem Pembaruan Akun…" dengan tautan `@7709359174450775041/video/…`. Itu **bukan video hasil pencarian**, melainkan **panel Notifikasi TikTok** (akun berupa ID angka, teks berisi menu notifikasi) yang terbuka di halaman pencarian.

### Penyebab
- Hasil pencarian asli TikTok **tidak terbaca** (tidak ada kartu hasil yang dikenali). Karena tidak ada teks keterangan kartu, pembaca cadangan mengambil seluruh teks wadah tautan terdekat, yaitu panel Notifikasi.

### Ringkasan
- Tautan di panel Notifikasi/menu/dialog/header/navigasi **tidak lagi dianggap hasil pencarian**.
- Tautan dengan "akun" berupa **ID angka** ditolak.
- Tanpa teks keterangan kartu, teks wadah hanya dipakai bila berada di **area hasil pencarian**.
- Akibatnya, bila hasil pencarian tidak terbaca, hasilnya kini jujur `no_results` (bukan satu entri sampah). Postingan sampah yang sudah terlanjur masuk bisa dihapus dari project dengan tombol 🗑.

### Perlu diketahui (jujur)
- Ini **menghentikan data salah, belum membuat data TikTok benar**. Penyebab hasil pencarian TikTok tidak terbaca belum diketahui (struktur halaman TikTok asli belum terlihat; kemungkinan TikTok membatasi pencarian untuk sesi ini, atau penanda kartu berbeda). Untuk memperbaikinya dibutuhkan keluaran `--probe tiktok --term Menperin` + `.png` + `.struct.json` (tanpa HTML) dari server dengan v16 atau lebih baru.

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | Pembaca TikTok mengabaikan panel Notifikasi/menu, akun ID angka, dan teks di luar area pencarian |
| `tools/tests/test_social_crawl.py` | 2 tes: panel Notifikasi saja → `no_results`; panel + hasil sungguhan → hanya hasil sungguhan |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Ganti `tools/social_crawl.py` di server, lalu `rm -f social_debug/*` dan jalankan `--probe tiktok --term Menperin` (perintah lengkap di entri 2026-11-18 (4)). Kirim keluaran terminal, `.png`, dan `.struct.json`.

---

## 2026-11-18 (4) — Diagnosis TikTok: pencarian hanya menampilkan postingan akun sendiri

### Latar belakang
- Login TikTok dengan Chrome asli berhasil, tetapi pencarian kata kunci (Menperin, keMenperin, sarmuji) hanya mengembalikan tautan postingan akun TikTok milik sendiri, bukan video orang lain.
- Penyebabnya belum bisa dipastikan dari sini (TikTok asli tidak bisa dibuka dari sandbox). Dugaan: halaman hasil tidak termuat penuh / dialihkan, TikTok membatasi hasil pencarian akun baru atau sesi otomatis, atau tampilan tab bukan "Video". Perubahan ini hanya menambah diagnosis, bukan perbaikan.

### Ringkasan
- `*.struct.json` hasil `--probe` kini memuat bagian **`tiktok`**: jumlah tautan video, **jumlah akun berbeda**, jumlah kartu `search-card-desc`, daftar atribut `data-e2e` yang ada (nama saja), tab yang terpilih, judul/heading dan awal teks halaman (huruf/angka disamarkan), serta parameter alamat halaman.
- `--probe` mencetak sampai 15 item (sebelumnya 5) dan baris "akun berbeda pada hasil: N dari M item".
- Tidak ada perubahan perilaku crawler.

### Perlu diketahui
- Bila semua item berasal dari satu akun (akun sendiri), TikTok kemungkinan memberi halaman pencarian terbatas pada sesi itu; datanya dari `struct.json` + tangkapan layar yang menentukan perbaikan berikutnya.

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | Struct debug khusus TikTok; keluaran `--probe` lebih lengkap |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Ganti `tools/social_crawl.py` di server, lalu: `cd /home/mastio/htdocs/analisaas.iotomagz.com && rm -f social_debug/* && sudo -u mastio PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright /opt/analisaas-venv/bin/python tools/social_crawl.py --probe tiktok --term Menperin`. Kirim keluaran terminal, file `.png`, dan isi `.struct.json` di `social_debug/`.

---

## 2026-11-18 (3) — Login X/TikTok memakai Google Chrome asli (menghindari pembatasan login)

### Latar belakang
- Saat membuat sesi X/TikTok dengan `--login`, platform menampilkan "Kami membatasi proses masuk Anda sementara waktu. Coba lagi nanti" walau baru pertama kali. Penyebab paling mungkin: browser yang dibuka `--login` adalah Chromium otomatis Playwright yang mudah dikenali platform.

### Ringkasan
- `--login` kini **membuka Google Chrome asli** di komputer Anda seperti biasa (tanpa bendera otomatis, profil terpisah `social_login_profile/<platform>`), lalu mengambil sesi lewat CDP setelah Anda login dan menekan Enter. Berlaku untuk semua platform (Threads, Facebook, TikTok, X).
- Chrome dicari otomatis (Windows/macOS/Linux). Manual: `--chrome-path`. `--no-chrome` = cara lama (Chromium Playwright). `--port` bila 9222 terpakai. Bila Chrome tidak ditemukan, otomatis memakai cara lama dengan pemberitahuan.
- Uji pencarian setelah login tetap dijalankan (peringatan bila sesi belum valid); berkas sesi `chmod 600`.

### Perlu diketahui (jujur)
- **Tidak ada jaminan lolos**: pembatasan juga dinilai dari IP, akun, dan riwayat percobaan. Bila sudah terlanjur dibatasi, tunggu beberapa jam (jangan mengulang beruntun), ganti jaringan (hotspot HP, tanpa VPN), dan login dulu di Chrome biasa agar akun "dikenal".
- Diuji dengan Chrome/Chromium sungguhan di sandbox (buka biasa → sambung CDP → simpan sesi), tetapi **tidak** terhadap X/TikTok asli.
- Sesi dari laptop dipakai dari IP server; sebagian platform bisa menolak cookie dari IP yang sangat berbeda (akan terlihat sebagai `login_required`).
- Tutup jendela Chrome lain yang memakai profil yang sama bila perintah gagal membuka Chrome. Folder `social_login_profile/` berisi data login: jangan dibagikan/diunggah.

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | `login_chrome()`, `find_chrome()`, opsi `--chrome-path/--no-chrome/--port`; cara lama jadi cadangan |
| `tools/tests/test_social_crawl.py` | Tes login Chrome asli (CDP), pencarian Chrome, cadangan |
| `README.md` | Catatan login X/TikTok dibatasi |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Hanya di komputer Anda (laptop), bukan server: ganti `tools/social_crawl.py`, tunggu beberapa jam sejak pembatasan terakhir, lalu `python3 tools/social_crawl.py --login x --out x.json` (satu platform dulu). Login di jendela Chrome yang terbuka, tekan Enter di terminal setelah beranda terlihat. Unggah hasilnya ke `data/social_session/` dan `chmod 600`.

---

## 2026-11-18 (2) — Crawling X (Twitter) tanpa API (tidak resmi)

### Latar belakang
- TikTok dilewati sementara (akun belum bisa login karena pembatasan); file TikTok sudah terpasang di server dan tetap aktif begitu sesinya ada. Lanjut ke platform X.

### Ringkasan
- **▶ Run** kini juga mencari kata kunci/hashtag project di **X** (`x.com/search?q=…&f=live`, tab *Terbaru*) bila sesi `data/social_session/x.json` ada. Tanpa sesi, langkah X dilewati dengan catatan di log (Threads/Facebook/TikTok tidak terpengaruh).
- Yang dibaca per tweet: **teks**, **akun** (@akun), **tanggal terbit** (atribut waktu tweet; cadangan dari ID tweet yang memuat waktu unggah), serta **suka dan balasan** dari bilah aksi kartu. Hanya tweet yang isinya memuat kata kunci project (dan tidak kena frasa *exclude*) yang dipakai. Daftar isu menampilkan "suka N · balasan M".
- **💬 Crawl komentar untuk tweet X:** centang tweet X lalu Crawl komentar. Balasan di bawah tweet utama diambil (termasuk lanjutan penulis), berhenti sebelum bagian rekomendasi ("Discover more"), maks. 300; X membuang tweet yang keluar layar sehingga hasil dikumpulkan lintas gulir. Jumlah suka dan balasan tweet utama dari halaman tweet juga memperbarui angka di daftar isu (berguna untuk tweet dari AI web search yang tidak punya angka).
- Tampilan: tweet X punya kotak centang komentar, "suka · balasan", dan ikut urutan "Top post" (suka + balasan); teks panel menyebut X.
- Sesi: `python3 tools/social_crawl.py --login x --out x.json` di komputer Anda (login manual, selesaikan verifikasi), unggah ke `data/social_session/x.json`, `chmod 600`.

### Perlu diketahui (jujur)
- **Belum teruji pada X asli** (sandbox tidak bisa membuka X). Teruji pada halaman tiruan yang memakai penanda yang dikenal dari X (`article[data-testid="tweet"]`, `tweetText`, `cellInnerDiv`, `aria-label` bilah aksi). Bila hasil kosong, jalankan `--probe x --term <kata>` dan/atau `--probe-post <tautan tweet>` lalu kirim isi `*.struct.json` (tanpa HTML).
- X agresif terhadap akun otomatis: verifikasi, kunci akun, atau batas permintaan dilaporkan `blocked`; belum login → `login_required`. Pakai akun cadangan; melanggar ketentuan layanan X.
- Hasil pencarian X tab *Terbaru* hanya memuat sebagian tweet per pencarian (gulir terbatas); jumlah ditentukan `SOCIAL_CRAWL_LIMIT`.
- Balasan yang disembunyikan X (dianggap spam/ofensif) tidak ikut; tombol "Tampilkan balasan lainnya" diklik otomatis, namun "tampilkan balasan yang mungkin spam" tidak.

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | Platform X: pencarian, tanggal, suka/balasan, balasan tweet, deteksi login/blokir, `--login/--probe/--probe-post` untuk X |
| `src/social_crawl.php` | X di daftar platform Run, akun `@`, akhiran "(suka N, balasan M)", pembaruan angka |
| `src/comments.php` | Tautan tweet X valid, antrian menerima X, angka tweet dari halaman tweet memperbarui cuplikan |
| `src/projects.php` | `project_engagement()` untuk X, label langkah Run |
| `public/index.html` | Centang komentar & suka/balasan untuk X, urutan Top post, teks panel |
| `tools/tests/test_social_crawl.py` | Tes X (pencarian, tanggal, angka, balasan, login/blokir) |
| `tools/tests/test_social_crawl.php` | Tes X sisi PHP; daftar sesi |
| `tools/tests/test_project_comments.php` | Tes tautan, antrian, angka X |
| `tools/tests/test_project_run_social.php` | Penyesuaian label |
| `README.md` | Bagian X |
| `cron.php` | Hanya komentar (teks cek crawler) |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
1. Unggah file di atas (timpa). Tanpa migrasi database.
2. Buat sesi X di komputer Anda: `python3 tools/social_crawl.py --login x --out x.json` (login manual sampai beranda tampil, Enter; pastikan "Uji pencarian x lolos"). Unggah ke `data/social_session/x.json`, `chmod 600`, lalu `php cron.php social check`.
3. Uji di server: `sudo -u mastio PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright /opt/analisaas-venv/bin/python tools/social_crawl.py --probe x --term Kemenperin`
4. ▶ Run, lalu centang tweet X → 💬 Crawl komentar (uji satu tweet: `--probe-post "<tautan tweet>"`).

---

## 2026-11-18 — Tampilan responsif (HP/tablet/desktop) + crawling TikTok

### Latar belakang
- Data hasil crawl masih sedikit: itu mengikuti **kata kunci/hashtag** project (hanya postingan yang isinya memuat kata kunci yang dipakai). Menambah variasi kata kunci/hashtag lewat ⚙ Kata kunci & hashtag akan menambah hasil; log Run menunjukkan berapa yang dibuang karena di luar periode.
- Tampilan mobile berantakan: halaman Project melebar ke samping, tabel terpotong, form Pengaturan meluber, navigasi atas tanpa penanda.

### Ringkasan — tampilan responsif
- Diuji pada lebar **320, 375, 768, 1024, 1280 px**: tidak ada lagi elemen yang meluber ke samping di semua halaman (Overview, Media Online, Media Sosial, Terverifikasi, Laporan, Project, Pengaturan).
- **Tabel menjadi kartu per baris di layar ≤760 px** (judul penuh, kolom lain berlabel di bawahnya; label terisi otomatis dari kepala tabel) sehingga tidak perlu geser samping.
- **Halaman Project:** grafik dan kartu sentimen tidak lagi melebihi layar (kartu 4 → 2 kolom di HP), grafik bisa digeser; grid dua kolom menumpuk di tablet/HP.
- **Navigasi atas di HP** menempel di atas, halaman aktif ditandai, dan **tiap Project punya tombol sendiri** (sebelumnya tidak bisa ganti project di HP).
- Tombol aksi atas (crawling, akun) selebar layar; jendela (⚙ kata kunci dst.) muncul dari bawah dan muat di layar; bilah "Crawl komentar" tidak keluar layar; sasaran ketuk ≥ 40 px pada layar sentuh; dropdown Pengaturan tidak meluber.
- Layar desktop tidak berubah (aturan baru hanya berlaku di bawah breakpoint, kecuali pengaman `min-width:0`).

### Ringkasan — crawling TikTok (tanpa API, tidak resmi)
- **Pencarian di ▶ Run:** langkah Threads/Facebook kini juga mencari di TikTok (`/search/video?q=`) bila sesi `tiktok.json` ada. Teks (caption + hashtag), akun, dan **tanggal terbit pasti dari ID video** (ID TikTok memuat waktu unggah). Hanya video yang captionnya memuat kata kunci project yang dipakai.
- **Crawl komentar TikTok:** centang video TikTok → 💬 Crawl komentar: komentar + balasannya, dan **jumlah suka & komentar** dibaca dari halaman video lalu tampil di daftar isu ("suka N · komentar N"). (Hasil pencarian TikTok tidak memuat angka itu.)
- Captcha/verifikasi TikTok dilaporkan `blocked`; belum login dilaporkan `login_required`.
- Sesi: `python3 tools/social_crawl.py --login tiktok --out tiktok.json` di komputer Anda → unggah ke `data/social_session/tiktok.json`, `chmod 600`.

### Perlu diketahui (jujur)
- **Belum teruji pada TikTok asli** (sandbox tidak bisa membuka TikTok). Teruji pada halaman tiruan yang memakai penanda `data-e2e` yang umum di TikTok (`search-card-desc`, `comment-level-1`, `like-count`, `comment-count`). TikTok agresif terhadap browser otomatis (captcha); hasil bisa sering `blocked`. Bila kosong/gagal, jalankan `--probe tiktok --term Kemenperin` atau `--probe-post <tautan video>` dan kirim `*.struct.json` (tanpa HTML).
- Melanggar ketentuan layanan TikTok; pakai akun cadangan.
- Tampilan responsif diuji di browser Chromium (emulasi HP) dengan data contoh; belum di perangkat fisik.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | CSS responsif, navigasi mobile (aktif + daftar project), tabel→kartu, centang komentar & angka untuk TikTok, teks panel |
| `tools/social_crawl.py` | Platform TikTok (pencarian, tanggal dari ID, komentar, statistik, deteksi captcha/login), `--login/--probe/--probe-post` untuk TikTok |
| `src/social_crawl.php` | TikTok di daftar platform Run, akun `@`, pembaruan angka |
| `src/comments.php` | Tautan TikTok valid, antrian menerima TikTok, statistik video → cuplikan |
| `src/projects.php` | `project_engagement()` untuk TikTok, label langkah Run |
| `tools/tests/test_social_crawl.py` | Tes TikTok (pencarian, ID→tanggal, komentar, statistik, captcha/login) |
| `tools/tests/test_social_crawl.php` | Tes TikTok sisi PHP; daftar sesi |
| `tools/tests/test_project_comments.php` | Tes tautan, antrian, statistik TikTok |
| `tools/tests/test_project_run_social.php` | Penyesuaian label |
| `README.md` | Bagian TikTok |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
1. Unggah file di atas (timpa). Tanpa migrasi database.
2. Tampilan: buka dashboard di HP (muat ulang keras / hapus cache bila masih tampilan lama).
3. TikTok: buat sesi di komputer Anda (`--login tiktok --out tiktok.json`, login manual sampai beranda tampil, Enter), unggah ke `data/social_session/tiktok.json`, `chmod 600`, lalu `php cron.php social check`.
4. Uji: `sudo -u mastio PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright /opt/analisaas-venv/bin/python tools/social_crawl.py --probe tiktok --term Kemenperin`
5. ▶ Run, lalu centang video TikTok → 💬 Crawl komentar.

---

## 2026-11-17 (7) — Facebook: crawl komentar + jumlah suka/komentar di daftar isu (Facebook & Threads)

### Latar belakang
- Hasil `--probe facebook` di server: **13 postingan dengan tanggal terbaca** (perbaikan v11 berhasil). Facebook kini muncul di dashboard.
- Permintaan: crawl komentar Facebook, dan tampilkan jumlah suka + komentar di Facebook/Threads seperti Instagram.

### Ringkasan
- **Crawl komentar Facebook.** Postingan Facebook kini punya kotak centang seperti Instagram/Threads; **💬 Crawl komentar** membuka halaman postingan dengan sesi `facebook.json`, membuka "Lihat komentar lainnya / balasan", menggulir, lalu membaca komentar dan balasannya (elemen komentar berlabel "Komentar oleh …"). Maks. 300 komentar per postingan. Jumlah, sentimen otomatis/manual, wordcloud, dan daftar komentar berlaku sama seperti Instagram/Threads. Nama penulis komentar Facebook ditampilkan tanpa "@".
- **Suka & komentar di daftar isu** untuk Facebook (dan Threads): dibaca dari baris bawah kartu hasil pencarian ("1,2 rb", "34 komentar", bilah Suka/Komentar/Bagikan, aria-label reaksi). Ditulis di akhir cuplikan `(suka N, komentar M)`; ditampilkan "suka N · komentar M" (Threads: "balasan"). Hanya angka yang yakin terbaca yang diisi: bila kartu tidak menampilkan angka, tidak ditulis 0 palsu. Postingan yang sudah ada diperbarui saat Run berikutnya.
- Tautan Facebook yang bisa di-crawl komentarnya: `/<halaman>/posts/…`, `/videos/…`, `/reel/…`, `/share/p|v|r/…`, `/photo/?fbid=…`, `permalink.php?story_fbid=…`.
- `--probe-post <tautan>` kini juga untuk Facebook; `*.struct.json` memuat `article_labels` dan `comment_articles` (label elemen komentar, huruf/angka disamarkan) untuk diagnosis.

### Perlu diketahui (jujur)
- **Belum teruji pada Facebook asli** (sandbox tidak bisa membuka Facebook). Teruji pada halaman tiruan yang mengikuti pola yang umum (`role="article"` berlabel "Komentar oleh/Comment by", tautan `comment_id`). Jika hasil komentar kosong/salah, jalankan `--probe-post` dan kirim isi `*.struct.json` (tanpa HTML).
- Facebook sering **membatasi komentar yang tampil** (urutan "paling relevan", sebagian disembunyikan, sebagian butuh klik); hasil bisa lebih sedikit dari angka di postingan.
- Angka suka/komentar di kartu pencarian bergantung pada tampilan Facebook; bila tidak terbaca, baris isu tampil tanpa angka (seperti sebelumnya).
- Sesi Facebook yang tidak berlaku dilaporkan jelas ("buat ulang dengan --login facebook").

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | Crawl komentar Facebook, `--comments`/`--probe-post` memilih platform dari alamat, suka/komentar kartu Facebook, struct debug |
| `src/comments.php` | Tautan Facebook valid, antrian menerima Facebook, pekerja memakai crawler sosial |
| `src/social_crawl.php` | Akhiran suka/komentar untuk Threads & Facebook, pembaruan baris lama |
| `src/projects.php` | `project_engagement()` mengenali Facebook (dan suka/komentar saja) |
| `public/index.html` | Centang & tag komentar untuk Facebook, suka/komentar di baris, teks panel |
| `tools/tests/test_social_crawl.py` | Tes angka kartu Facebook, komentar Facebook, `run_comments` |
| `tools/tests/test_social_crawl.php` | Tes akhiran & `project_engagement` |
| `tools/tests/test_project_comments.php` | Tes tautan & antrian Facebook |
| `README.md` | Catatan komentar Facebook |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
1. Unggah file di atas (timpa). Tanpa migrasi database.
2. ▶ Run ulang: angka suka/komentar Facebook & Threads terisi.
3. Uji satu postingan Facebook (ambil tautan dari daftar isu):
   `cd /home/mastio/htdocs/analisaas.iotomagz.com && sudo -u mastio PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright /opt/analisaas-venv/bin/python tools/social_crawl.py --probe-post "<tautan postingan Facebook>"`
4. Di dashboard: centang postingan Facebook → **💬 Crawl komentar**.

---

## 2026-11-17 (6) — Threads: jumlah suka/balasan di daftar isu; Facebook: perbaikan pembacaan tanggal

### Latar belakang
- Daftar isu Threads tidak menampilkan jumlah komentar sebelum di-crawl (Instagram sudah: "suka N · komentar N").
- Facebook terbaca (22 postingan) tetapi **semua tanpa tanggal terbit**, sehingga dibuang oleh filter periode Run.

### Ringkasan
- **Threads:** crawler kini membaca jumlah suka & balasan dari kartu hasil pencarian. Angka ditulis di akhir cuplikan `(suka N, balasan M)` dan dibaca `project_engagement()`; daftar isu menampilkan "suka N · balasan M" (+ sentimen komentar bila sudah di-crawl). Postingan Threads yang sudah ada diperbarui angkanya saat Run berikutnya (log: "jumlah balasan … diperbarui").
- **Facebook:** tanggal kini dicari dengan (1) mengarahkan kursor ke tautan waktu lalu mengambil tooltip tanggal lengkap, (2) membaca baris teks kartu (termasuk "Senin pukul 09.30", "5 jam", "Kemarin pukul ..."), (3) akumulasi hasil di setiap scroll. `*.struct.json` mode `--probe` kini memuat `unit_debug` (baris teks/tautan tersamar per kartu).
- UI: baris isu Instagram & Threads memakai komponen yang sama; "suka" tampil hanya bila angkanya ada.

### Perlu diketahui
- Perbaikan tanggal Facebook **baru diuji pada halaman tiruan**, belum pada Facebook asli. Jika di log masih ada "tanpa tanggal terbit", jalankan `--probe facebook --term Kemenperin` dan kirim isi `unit_debug` dari `*.struct.json` (tanpa HTML).
- Angka balasan Threads muncul setelah ▶ Run berikutnya.

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | Tooltip/teks tanggal Facebook, suka & balasan Threads, struct debug |
| `src/social_crawl.php` | Suffix suka/balasan pada cuplikan Threads + pembaruan baris lama |
| `src/projects.php` | `project_engagement()` mengenali Threads |
| `public/index.html` | Daftar isu Threads: suka/balasan, urut interaksi |
| `tools/tests/test_social_crawl.py` | Tes tanggal Facebook & hitungan Threads |
| `tools/tests/test_social_crawl.php` | Tes suffix & engagement Threads |
| `CHANGELOG.md` | Entri ini |

---

## 2026-11-17 (5) — Log Run: rincian tanggal Threads/Facebook per platform

### Latar belakang
- Log Run menunjukkan pencarian Threads dan Facebook **sudah terbaca** (49 postingan mentah → 31 cocok kata kunci), tetapi hanya **7 yang baru** masuk; **21 dibuang** dengan alasan gabungan *"di luar periode / tanpa tanggal terbit / tidak valid"*, sehingga tidak terlihat platform mana dan karena apa.

### Ringkasan
- Setelah baris *"Threads/Facebook: … cocok dengan kata kunci project"*, log kini merinci **per platform** berapa postingan yang **dalam periode**, **di luar periode**, dan **tanpa tanggal terbit** (hanya bila Run memakai rentang tanggal). Contoh: `Facebook: 4 tanpa tanggal terbit, 1 di luar periode`.
- Tidak ada perubahan perilaku penyaringan; hanya pencatatan.

### Perlu diketahui
- Facebook yang masih **tanpa tanggal terbit** berarti `tools/social_crawl.py` di server belum versi v9 (waktu dibaca dari baris kartu).
- Postingan yang tanggalnya di luar periode Run memang dibuang (mis. periode 4–17 Nov, postingan 31 Okt / 7 Okt).

### File berubah
| File | Perubahan |
|---|---|
| `src/social_crawl.php` | Log rincian tanggal per platform |
| `tools/tests/test_social_crawl.php` | Tes log rincian |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Unggah dua file kode di atas (timpa), lalu ▶ Run ulang dan baca baris rincian per platform.

---

## 2026-11-17 (4) — Crawl komentar & thread Threads + perbaikan waktu/jumlah postingan Facebook

### Hasil probe Facebook (dari server)
- `--probe facebook` kini **berhasil membaca 4 postingan** (`status=ok`): pembaca berbasis `feed` bekerja pada Facebook asli.
- Dua kekurangan yang tersisa: **tanpa waktu terbit** (Run dengan rentang tanggal akan membuang postingan tanpa tanggal) dan **hanya 4 postingan** (feed Facebook membuang kartu yang keluar layar, sedangkan hasil hanya diambil dari layar terakhir).

### Ringkasan
- **Threads: crawl komentar.** Centang postingan **Threads** di daftar berita & postingan (sama seperti Instagram) lalu **💬 Crawl komentar**. Yang diambil: **balasan akun lain** dan **lanjutan thread oleh penulis yang sama** (keduanya jadi komentar). Masuk ke antrian komentar yang sama (Instagram dan Threads boleh bercampur), memakai sesi login Threads.
- **Jumlah dan sentimen komentar** tampil di baris postingan ("💬 N komentar · Positif a% · Netral b% · Negatif c%") dan di *Status crawl per postingan*; wordcloud, daftar komentar, dan ubah sentimen manual berlaku juga untuk Threads. Panel diberi nama *Wordcloud komentar Instagram & Threads*.
- **Facebook: waktu terbit** kini dibaca dari baris waktu di dalam kartu ("31 Oktober pada 09.14", "2 hari") walau tautannya tidak bertuliskan waktu. Baris isi yang kebetulan diawali tanggal tidak salah dibaca.
- **Facebook: lebih banyak postingan.** Hasil dikumpulkan lintas gulir (bukan hanya layar terakhir), jadi kartu yang sudah dibuang feed tidak hilang.
- Uji satu postingan Threads: `python3 tools/social_crawl.py --probe-post <tautan postingan>` (mencetak komentar terbaca dan menyimpan tangkapan layar + kerangka halaman di `social_debug/`).

### Perlu diketahui (jujur)
- **Pembaca halaman postingan Threads belum teruji pada Threads asli** (sandbox tidak bisa membuka situs itu); ia memakai penanda yang sama dengan pencarian Threads. Teruji pada halaman tiruan (postingan utama + lanjutan penulis + balasan, sesi tidak login, halaman kosong). Bila hasilnya kosong, jalankan `--probe-post` dan kirim `*.struct.json`.
- Balasan **bertingkat** (balasan atas balasan) ikut terbaca bila tampil di halaman; balasan yang belum dimuat Threads (perlu klik "lihat balasan") tidak ikut. Maksimal 300 komentar per postingan.
- Waktu terbit Facebook tetap **perkiraan**; tanpa jam, dianggap 12.00 WIB.
- Postingan Facebook tanpa foto dan tanpa tautan postingan yang terbaca belum bisa diambil.

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | Mode `--comments` & `--probe-post` (Threads), waktu dari baris kartu, hasil dikumpulkan lintas gulir |
| `src/comments.php` | Tautan Threads valid (`comments_platform()`), antrian menerima Instagram + Threads, pekerja memilih crawler per platform |
| `public/index.html` | Centang & tag komentar untuk Threads, jumlah + persentase sentimen di baris postingan, teks panel |
| `tools/tests/test_project_comments.php` | Tes Threads (tautan, antrian campuran, pekerja, status, sentimen, crawler mati) — 55 tes |
| `tools/tests/test_social_crawl.py` | Tes halaman postingan Threads, waktu Facebook dari baris kartu |
| `README.md` | Catatan komentar Threads |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
1. Unggah file di atas (timpa). Tidak ada migrasi database.
2. Uji satu postingan Threads di server:
   `cd /home/mastio/htdocs/analisaas.iotomagz.com && rm -f social_debug/* && sudo -u mastio PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright /opt/analisaas-venv/bin/python tools/social_crawl.py --probe-post https://www.threads.net/@AKUN/post/ID` (ganti dengan tautan postingan Threads yang punya balasan).
3. Di dashboard: centang postingan Threads → **💬 Crawl komentar**.

---

## 2026-11-17 (3) — Facebook: baca postingan dari `role="feed"` + hover tautan waktu

### Penyebab (dari hasil `--probe` di server)
- Halaman hasil Facebook hanya punya **10 tautan bertipe postingan, semuanya tautan foto tanpa teks** (`/photo/?fbid=…`). Tautan waktu ("31 Oktober…") tidak berpola postingan: Facebook biasanya mengisi alamat aslinya hanya saat kursor diarahkan ke sana (sementara `#`). Tidak ada `role="article"`, tetapi ada `role="feed"`.

### Ringkasan
- Tiap anak langsung `[role="feed"]` kini dibaca sebagai **satu postingan**. Tautan: utamakan `/posts/`, `/reel/`, `/videos/`, `/share/`; bila hanya ada foto, tautan foto dipakai sebagai alamat postingan. Waktu dibaca dari teks tautan waktu.
- Sebelum membaca, crawler **mengarahkan kursor ke tiap tautan waktu** supaya alamat aslinya terisi (maks. 40 per putaran gulir).
- Tautan `/search/…` dan `/hashtag/…` tidak lagi dianggap postingan.
- Cara lama (tautan waktu / `role="article"`) tetap jadi cadangan bila halaman tidak punya `feed`.
- `*.struct.json` kini juga memuat info `feed` (jumlah kartu, tautan per kartu) dan bentuk tautan waktu, untuk diagnosis bila masih kosong.

### Perlu diketahui (jujur)
- Diuji pada halaman tiruan yang mengikuti hasil probe (feed, kartu hanya-foto, tautan waktu `#` yang terisi saat hover). **Facebook asli belum bisa diuji dari sini.**

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | Strategi feed, hover tautan waktu, abaikan `/search/`, struct lebih lengkap |
| `tools/tests/test_social_crawl.py` | 4 tes baru (feed, hover, foto cadangan, waktu) |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
Ganti `tools/social_crawl.py`, lalu ulangi perintah `--probe facebook --term Kemenperin` (hapus dulu `social_debug/*` lama).

---

## 2026-11-17 (2) — Perbaikan crawler Facebook & deteksi sesi Threads

### Penyebab (dari tangkapan layar `data/social_debug/`)
- **Facebook:** Anda sudah login dan hasil postingan tampil, tetapi pembaca saya hanya mengenali elemen `role="article"`; halaman hasil pencarian tidak memakainya → semua pencarian `no_results`.
- **Threads:** halaman menampilkan modal *"Lanjutkan dengan Instagram"* + *"Tidak ada hasil"*: **sesi Threads tidak login** di server. Sebelumnya terbaca `no_results`, padahal sebenarnya `login_required`.

### Ringkasan
- **Facebook:** pembaca baru tidak bergantung pada `role="article"`. Ia mencari **tautan waktu** tiap postingan (mis. "31 Oktober pada 09.14", "2 hari"), lalu naik ke wadah terbesar yang hanya memuat satu postingan (sidebar/navigasi tidak ikut). Cara lama tetap jadi cadangan. Teks tersembunyi (penyamaran Facebook) diabaikan.
- **Tanggal mutlak** ("31 Oktober pada 09.14", "7 Oktober", "5 Nov 2025", "October 31 at 9:14 AM") kini terbaca (WIB; tanpa jam = 12.00), jadi postingan Facebook tidak lagi dibuang karena "tanpa tanggal".
- **Menunggu hasil sungguhan:** setelah halaman dimuat, crawler menunggu (maks. 12 dtk) sampai tautan postingan muncul, bukan menebak lama tunggu.
- **Threads belum login** kini dilaporkan jelas sebagai `login_required` (bukan `no_results`) dan menghentikan pencarian Threads berikutnya di Run itu.
- `--login` kini **menguji pencarian** sebelum menyimpan sesi dan memberi peringatan bila masih diminta login.
- **Perintah uji cepat:** `python3 tools/social_crawl.py --probe facebook --term Kemenperin` menjalankan satu pencarian nyata, mencetak hasil, dan menyimpan tangkapan layar + **kerangka halaman** (`*.struct.json`: hanya jumlah elemen dan bentuk tautan, tanpa teks/ID) → aman dibagikan bila masih gagal.
- **Privasi debug:** `SOCIAL_CRAWL_DEBUG=1` kini hanya menyimpan PNG + kerangka. HTML penuh hanya bila `SOCIAL_CRAWL_DEBUG=html`.

### Perlu diketahui (jujur)
- Perbaikan Facebook diuji pada halaman tiruan yang meniru tangkapan layar Anda (tanpa `role="article"`, sidebar, tautan foto/komentar). **DOM asli Facebook belum bisa diuji dari sini**; bila masih kosong, kirim `*.struct.json` dari `--probe`.
- Threads tidak bisa diperbaiki dari kode: sesinya harus dibuat ulang (lihat langkah deploy).

### File berubah
| File | Perubahan |
|---|---|
| `tools/social_crawl.py` | Pembaca Facebook baru, tanggal mutlak, tunggu hasil, deteksi Threads belum login, `--probe`, uji di `--login`, debug aman |
| `tools/tests/test_social_crawl.py` | Tes: Facebook tanpa `role="article"`, satu postingan, tanggal mutlak, modal Threads |
| `CHANGELOG.md` | Entri ini |

### File ditambah
Tidak ada.

### Deploy
1. Ganti `tools/social_crawl.py` di server.
2. **Buat ulang sesi Threads** di komputer Anda: `python3 tools/social_crawl.py --login threads --out threads.json`. Login (Instagram), **tunggu sampai beranda Threads tampil**, tekan Enter, dan pastikan muncul "Uji pencarian threads lolos". Unggah ke `data/social_session/threads.json`, `chmod 600`.
3. Uji Facebook di server (tanpa Run penuh):
   `cd /home/mastio/htdocs/analisaas.iotomagz.com && sudo -u mastio PLAYWRIGHT_BROWSERS_PATH=/opt/ms-playwright /opt/analisaas-venv/bin/python tools/social_crawl.py --probe facebook --term Kemenperin`
4. Bila sudah jalan: kosongkan `SOCIAL_CRAWL_DEBUG=` di `.env` dan hapus isi `data/social_debug/`.

---

## 2026-11-17 — Crawling Threads & Facebook tanpa API (tidak resmi)

### Ringkasan
- **▶ Run** di dashboard Project kini punya langkah baru **"Threads & Facebook via browser (tanpa API, tidak resmi)"**: mencari kata kunci project di pencarian Threads dan Facebook memakai Chromium (Playwright), seperti crawler komentar Instagram.
- Memakai **sesi login akun khusus**. Sesi dibuat dengan `python3 tools/social_crawl.py --login threads|facebook` di **komputer Anda** (login manual, termasuk 2FA); kata sandi tidak pernah masuk ke aplikasi, hanya cookie sesi yang diunggah ke `data/social_session/`.
- Hanya postingan yang **isinya memuat kata kunci project** (dan tidak kena frasa *exclude*) yang dipakai, lalu ditautkan ke subjeknya, langsung terverifikasi, dan tampil di dashboard sebagai platform Threads / Facebook. Tanpa berkas sesi, langkah dilewati dengan catatan di log.
- Pengaman: batas kata kunci per platform per Run (`SOCIAL_CRAWL_MAX_TERMS`, default 4), jeda acak antar pencarian, platform yang menolak (login/blokir) tidak ditekan terus, satu crawler berjalan pada satu waktu, peringatan sesi berumur >30 hari.
- Perintah cek lingkungan: `php cron.php social check`.

### Perlu diketahui (jujur)
- **Belum teruji pada Threads/Facebook sungguhan** (sandbox tidak bisa membuka situs itu). Teruji: seluruh logika, alur Run sampai database/dashboard, dan crawler terhadap **halaman tiruan** dengan DOM rancangan sendiri. Selektor ekstraksi kemungkinan perlu disesuaikan setelah dicoba; fitur `SOCIAL_CRAWL_DEBUG=1` menyimpan tangkapan layar + HTML untuk itu.
- **Melanggar ketentuan layanan platform**; akun yang dipakai bisa dibatasi atau diblokir (gunakan akun cadangan). Facebook dan Threads juga bisa menampilkan captcha/checkpoint; statusnya dicatat `blocked`.
- Facebook tidak menampilkan tanggal terbit yang jelas: waktu **diperkirakan** dari teks relatif ("3 j", "2 h", "Kemarin"); tanggal mutlak tidak terbaca (dianggap tanpa tanggal, sehingga dibuang bila Run memakai rentang tanggal).
- Berkas sesi setara kunci akun: simpan di `data/` (di luar folder publik), `chmod 600`, jangan dibagikan.
- **TikTok belum dibuat** (sesuai pilihan: Threads dan Facebook dulu). Crawling Overview (bukan Run project) tidak berubah.

### File berubah
| File | Perubahan |
|---|---|
| `src/projects.php` | Langkah `pj_scrape` ditambahkan di antrian Run project. |
| `public/api.php` | Memuat `src/social_crawl.php`. |
| `cron.php` | Memuat `src/social_crawl.php`; perintah baru `php cron.php social check`. |
| `.env.example` | `SOCIAL_CRAWL_MAX_TERMS`, `SOCIAL_CRAWL_LIMIT`, `SOCIAL_CRAWL_DEBUG`. |
| `README.md` | Bagian *Crawling Threads & Facebook tanpa API*. |
| `CHANGELOG.md` | Entri ini. |

### File ditambah
| File | Isi |
|---|---|
| `src/social_crawl.php` | Daftar pencarian, menjalankan crawler, mengubah hasil menjadi sumber project, kunci, cek lingkungan. |
| `tools/social_crawl.py` | Crawler Playwright (Threads & Facebook) + perintah `--login` / `--check`. |
| `tools/tests/test_social_crawl.php` | 24 tes sisi PHP (crawler Python palsu). |
| `tools/tests/test_social_crawl.py` | Tes crawler pada halaman tiruan. |
| `tools/tests/test_project_run_social.php` | Tes terpadu ▶ Run → database → data dashboard. |

### Deploy
1. Unggah file di atas (timpa).
2. Pastikan Python + Playwright + Chromium terpasang (sama dengan crawler komentar).
3. Buat dan unggah sesi login (lihat README), `chmod 600`, lalu `php cron.php social check`.
4. Klik ▶ Run pada sebuah project dan baca log Run.

---

## 2026-11-16 (5) — Ubah sentimen komentar di Daftar komentar

### Ringkasan
- Daftar komentar punya kolom **Sentimen**. Klik lencana (mis. *Positif ✎*) → pilih Positif / Netral / Negatif → **✓** untuk menyimpan, **✕** untuk batal.
- Koreksi **tersimpan di server** (kolom baru `sentiment` pada tabel `source_comments`), tetap ada setelah halaman dimuat ulang atau komentar di-crawl ulang, dan langsung dipakai untuk **warna wordcloud komentar** dan **persentase Positif/Netral/Negatif per postingan**.
- Lencana bertanda kecil **auto** = masih perkiraan otomatis; tanpa tanda = hasil koreksi manual. Pilihan **Otomatis (kembalikan)** muncul pada komentar yang sudah dikoreksi untuk membatalkan koreksi.
- Koreksi hanya berlaku pada komentar postingan milik project yang dibuka; komentar project lain / tidak ada ditolak server (HTTP 422).

### Perlu diketahui
- Seperti pengubahan sentimen isu yang sudah ada, fitur ini terbuka untuk semua pengguna yang login (bukan hanya administrator). Bisa dibatasi admin saja bila diinginkan.
- Koreksi melekat pada komentar, jadi terlihat juga di project lain yang memuat postingan yang sama.

### File berubah
| File | Perubahan |
|---|---|
| `src/comments.php` | Kolom `sentiment` (ditambahkan otomatis ke tabel lama), fungsi baru `comments_set_sentiment()`, `project_comments()` mengirim `s` (0 negatif, 1 netral, 2 positif, null = otomatis). |
| `public/api.php` | `POST projects/{slug}/comments` menerima `{sentiment_of: id komentar, value: positif\|netral\|negatif\|null}`. |
| `public/index.html` | Kolom Sentimen + kontrol ubah, koreksi manual mengalahkan perkiraan otomatis untuk cloud dan persentase. |
| `tools/tests/test_project_comments.php` | Tes koreksi sentimen (total sekarang 48 tes). |
| `CHANGELOG.md` | Entri ini. |

### File ditambah
- Tidak ada.

### Deploy
Unggah file di atas (timpa). Kolom `sentiment` dibuat otomatis saat dashboard project pertama dibuka; tidak ada migrasi manual.

---

## 2026-11-16 (4) — Tata letak & sentimen wordcloud komentar

### Ringkasan
- **Hashtag cloud isu** (kiri) dan **Wordcloud komentar Instagram** (kanan) kini sejajar berdampingan; pada layar sempit (di bawah 1000 px) menumpuk ke bawah.
- **Warna kata mengikuti sentimen dominan** (hijau positif, biru netral, merah negatif), sama seperti hashtag cloud. Legendanya ditambahkan.
- **Status crawl per postingan** dan **Daftar komentar** (Akun / Komentar / Postingan) kini **diminimalkan** (bisa dibuka-tutup) dan tertutup secara bawaan.
- **Klik kata** di wordcloud komentar hanya membuka **Daftar komentar** yang sudah terfilter; *Status crawl per postingan* tetap tertutup. Tombol *Lihat* pada status juga hanya membuka daftar komentar postingan itu.
- Di tiap baris **Status crawl per postingan** tampil persentase komentar **Positif / Netral / Negatif** sejajar dengan "N komentar tersimpan · tanggal WIB" (total selalu 100%). Tiap komentar di daftar juga diberi titik warna sentimen.

### Perlu diketahui
- Sentimen komentar adalah **perkiraan otomatis berbasis kamus kata Indonesia + emoji** di browser (negasi seperti "tidak/gak" membalik kata berikutnya), **bukan analisis AI**. Sindiran, bahasa gaul, dan campuran bahasa bisa salah; komentar tanpa kata di kamus dihitung netral. Sentimen isu/berita di bagian lain tetap hasil AI seperti sebelumnya. Kamus (`PJ_CMPOS`, `PJ_CMNEG` di `public/index.html`) bisa diperluas.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | Tata letak dua kolom, panel lipat, warna & persentase sentimen komentar, perilaku klik kata. |
| `README.md` | Catatan fitur komentar diperbarui. |
| `CHANGELOG.md` | Entri ini. |

### File ditambah
- Tidak ada.

### Deploy
Unggah tiga file di atas (timpa). Tidak ada perubahan server/database.

---

## 2026-11-16 (3) — Crawl komentar Instagram per project + wordcloud komentar

### Ringkasan
- Di dashboard Project, **centang kotak** di kiri judul postingan Instagram (daftar berita & postingan), lalu klik **💬 Crawl komentar** (maks. 20 postingan sekali crawl). Tersedia juga *Pilih semua yang tampil* dan *Kosongkan*.
- Panel baru **Komentar Instagram**: **wordcloud komentar** (klik kata → komentar yang memuatnya; kata kunci project, kata umum, @mention, tautan, dan tawa tidak dihitung), status crawl per postingan (selesai / kosong / gagal + sebab), tabel komentar dengan pencarian per kata, dan penunjuk antrian yang diperbarui otomatis.
- Komentar diambil dari halaman publik postingan memakai Playwright + Chromium headless (berdasar notebook `Crawler_comments.ipynb`), dikerjakan di antrian server satu per satu. Crawl ulang tidak menggandakan komentar. Link yang dihapus dari project (🗑) tidak ikut tampil / tidak bisa di-crawl.

### Perlu diketahui (jujur)
- **Backend komentar sudah ada di folder saat sesi ini mulai** — `src/comments.php`, `tools/instagram_comments.py`, route `comments` di `public/api.php`, dan job `comments` di `cron.php` **tidak saya tulis di sesi ini**. Saya periksa, uji, dan membangun UI di atasnya. Perubahan saya pada file itu hanya (`cron.php` dan `public/api.php` tetap harus diunggah ke server): perbaikan bug di `src/comments.php` (lihat bawah) dan perbaikan ekstraksi teks di `tools/instagram_comments.py`.
- **Belum teruji di Instagram sungguhan** (sandbox tanpa akses internet bebas). Teruji: seluruh alur antrian→pekerja→penyimpanan→UI dengan scraper palsu, dan scraper dengan halaman tiruan. Instagram bisa meminta login / memblokir akses anonim dan mengubah struktur halaman sewaktu-waktu; selektor perlu disesuaikan bila itu terjadi.
- Endpoint komentar **bisa dipakai semua pengguna login** (seperti ▶ Run), bukan hanya admin. Bisa dibatasi admin saja bila diinginkan.
- Username komentator ikut tersimpan. Komentar melekat pada postingan, jadi terlihat di semua project yang memuat postingan itu.

### Perbaikan bug
- `src/comments.php`: bila interpreter Python tidak bisa dijalankan (`COMMENTS_PYTHON` salah), job pada batch yang sedang diproses tertinggal berstatus *running* selamanya; kini ditandai *error* dengan pesan penyebab.
- `tools/instagram_comments.py`: teks komentar kini diambil per baris (TreeWalker) sehingga username/waktu/tombol tidak menyatu dengan isi; ID komentar dari `/c/<id>/`.

### File berubah
| File | Perubahan |
|---|---|
| `public/index.html` | Kotak centang + bar *Crawl komentar*, panel Komentar Instagram (wordcloud, status per postingan, tabel, filter kata), polling antrian, penanda ✓ komentar di baris. |
| `src/comments.php` | Perbaikan job menggantung saat Python tidak bisa dijalankan. |
| `cron.php` | Job `php cron.php comments [check]` (antrian komentar + cek lingkungan). **Wajib ikut diunggah.** |
| `public/api.php` | Route `GET/POST projects/{slug}/comments`. **Wajib ikut diunggah.** |
| `tools/instagram_comments.py` | Ekstraksi teks komentar per baris + ID komentar. |
| `tools/requirements.txt` | Menambah `playwright>=1.40`. |
| `.env.example` | Bagian *Crawler komentar Instagram* (`COMMENTS_PYTHON`, `COMMENTS_BROWSERS_PATH`, `COMMENTS_CHROME_PATH`). |
| `README.md` | Fitur + langkah pasang. |
| `projects/README.md` | Penjelasan fitur. |
| `CHANGELOG.md` | Entri ini. |

### File ditambah
| File | Isi |
|---|---|
| `tools/tests/test_project_comments.php` | 39 tes antrian, pekerja, penyimpanan, status, kegagalan. `php tools/tests/test_project_comments.php .` |

### Deploy
1. Unggah file di atas (timpa yang lama). `.env`, `data/`, `projects/*/project.json` tidak perlu.
2. Di server: `pip install -r tools/requirements.txt`, `python3 -m playwright install chromium`, `python3 -m playwright install-deps chromium` (root).
3. Cek: `php cron.php comments check`. Pastikan `proc_open` tidak dimatikan di PHP.
4. (Disarankan) cron: `*/10 * * * * /usr/bin/php8.3 <path>/cron.php comments`.
5. Tabel `comment_jobs` dan `source_comments` dibuat otomatis.

---

## 2026-11-16 (2) — Hapus link tidak relevan dari project (khusus administrator)

### Ringkasan
- Tombol **🗑** di setiap baris daftar berita & postingan dashboard Project (daftar isu per sentimen/platform, Top isu, wordcloud, hashtag cloud, peta). Hanya tampil untuk administrator.
- Dipakai untuk mengeluarkan artikel/postingan yang **tidak relevan tetapi ikut ter-crawl karena hashtag / kata kunci yang sama**.
- Link yang dihapus tidak lagi dihitung di grafik, kartu, peta, wordcloud, hashtag cloud, dan Top isu project itu.
- **Permanen per project**: tidak muncul lagi walau ter-crawl ulang, ditandai ulang, atau kata kunci/hashtag diubah (tabel baru `project_excluded`).
- **Bisa dipulihkan**: ⚙ Kata kunci & hashtag → bagian **Link dihapus** → ↩ Pulihkan.
- Hapus dan pulihkan tercatat di **Log perubahan** project (siapa, kapan, judul link).
- Peran **User** ditolak server (HTTP 403).

### Yang tidak berubah
- Sumbernya **tidak** dihapus dari Analisaas: tetap ada di *Isu Terverifikasi* dan laporan. Untuk mengeluarkannya dari sana, pakai *Batalkan verifikasi* seperti biasa.
- Project lain yang memuat link yang sama tidak terpengaruh.

### File berubah
| File | Perubahan |
|---|---|
| `src/projects.php` | Fungsi baru `project_link_exclude()`, `project_excluded()`, tabel `project_excluded`. `project_data()` melewati link yang dihapus; `project_terms()` ikut mengembalikan daftar link dihapus. |
| `public/api.php` | Endpoint baru `POST projects/{slug}/exclude` (`{id}` = hapus, `{id, restore:true}` = pulihkan) + penolakan untuk peran user. |
| `public/index.html` | Tombol 🗑 di baris daftar, bagian *Link dihapus* + ↩ Pulihkan di jendela ⚙, log perubahan menampilkan hapus/pulihkan link. |
| `README.md` | Catatan fitur di *Perubahan terbaru*. |
| `projects/README.md` | Penjelasan hapus link dari dashboard. |
| `CHANGELOG.md` | Entri ini. |

### File ditambah
| File | Isi |
|---|---|
| `tools/tests/test_project_exclude.php` | 17 tes fitur ini. Jalankan: `php tools/tests/test_project_exclude.php .` |

### Deploy
1. Unggah file-file di atas ke folder situs (timpa yang lama). `.env`, `data/`, dan `projects/*/project.json` tidak perlu diunggah.
2. Tidak ada migrasi manual: tabel `project_excluded` dibuat otomatis saat dashboard project pertama dibuka.

---

## 2026-11-16 — Kelola kata kunci & hashtag project (khusus administrator)

### Ringkasan
- Tombol baru **⚙ Kata kunci & hashtag** di dashboard Project (di samping ▶ Run), hanya tampil untuk administrator.
- Administrator bisa **menambah / menghapus kata kunci dan hashtag** project langsung dari web, tanpa mengedit `project.json` lewat server.
- Perubahan tersimpan ke `projects/<slug>/project.json`, data lama project itu langsung ditandai ulang, dan daftar baru dipakai mulai ▶ Run / crawling berikutnya.
- **Log perubahan** di dalam aplikasi: siapa, kapan, menambah/menghapus apa (tabel baru `project_changes`, tampil di bagian bawah jendela kelola).
- Peran **User** ditolak server (HTTP 403), bukan hanya disembunyikan tombolnya.

### Aturan yang berlaku
- Kata kunci: 2–40 karakter, maks. 20 per subjek. Masuk ke `keywords` (penanda) dan `search` (kueri crawling media online).
- Hashtag: huruf/angka/garis bawah, otomatis huruf kecil tanpa `#`, maks. 20 per subjek. Masuk ke `instagram.hashtags` (crawling Instagram + AI web search) dan ke `keywords` sebagai `#tag` (penanda).
- Duplikat ditolak (tidak peka huruf besar/kecil). Kata kunci terakhir sebuah subjek tidak bisa dihapus.
- Tidak bisa diubah saat crawling sedang berjalan (HTTP 409).
- Menghapus kata kunci melepas berita/postingan lama yang hanya cocok lewat kata itu; yang dulu ditemukan lewat kueri pencarian project tetap tersimpan.
- Begitu sebuah subjek diubah dari dashboard, daftar hashtag-nya ditulis eksplisit ke `instagram.hashtags`. Sejak itu kata kunci baru **tidak** otomatis menjadi hashtag Instagram (menghemat jatah Meta 30 hashtag unik / 7 hari).

### File berubah
| File | Perubahan |
|---|---|
| `src/projects.php` | Fungsi baru `project_terms()`, `project_term_change()`, `project_term_log()`, `project_subject_terms()`, tabel `project_changes`. `projects()` bisa memuat ulang cache; `project_tag_new()` bisa per project. |
| `src/instagram.php` | `ig_subject_tags()`: daftar hashtag eksplisit (termasuk kosong) dipakai apa adanya, tidak lagi diturunkan dari kata kunci. |
| `public/api.php` | Endpoint baru `GET` / `POST projects/{slug}/terms` + penolakan untuk peran user. |
| `public/index.html` | Tombol ⚙ Kata kunci & hashtag, jendela kelola (chip, tambah, hapus, log perubahan), gaya CSS-nya. |
| `README.md` | Catatan fitur di *Perubahan terbaru*. |
| `projects/README.md` | Penjelasan kelola dari dashboard + perilaku `instagram.hashtags`. |

### File ditambah
| File | Isi |
|---|---|
| `CHANGELOG.md` | File ini (log update). |
| `tools/tests/test_project_terms.php` | 32 tes fitur ini. Jalankan: `php tools/tests/test_project_terms.php .` |

### Deploy
1. Unggah file-file di atas ke folder situs (timpa yang lama). `.env`, `data/`, dan `projects/*/project.json` **tidak** perlu diunggah.
2. Pastikan folder `projects/` dan isinya bisa ditulis user situs (sama seperti syarat fitur *Project baru*): `chown -R <user-situs>: projects`.
3. Tidak ada migrasi manual: tabel `project_changes` dibuat otomatis saat pertama dipakai.
