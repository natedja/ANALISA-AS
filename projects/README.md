# Folder `projects/`

Satu subfolder = satu project dashboard. Berada DI LUAR root web (seperti `src/` dan `data/`), jadi tidak bisa diunduh.

```
projects/
  kemenperin-sarmudji/
    project.json      ← konfigurasi project (subjek, kata kunci, kueri pencarian)
```

## Format `project.json`
- `slug`: sama dengan nama folder (huruf kecil, angka, strip). Dashboard dibuka di `project.html?p=<slug>`.
- `title`, `subtitle`: judul di bagian atas dashboard. `name`: nama project di menu.
- `subjects`: tab dashboard (kunci bebas, mis. `A`, `B`, ... maksimal 4). Tiap subjek:
  - `label`: nama tab.
  - `keywords`: kata/frasa penanda. Berita/postingan yang memuat salah satunya (judul, cuplikan, atau label klaster) otomatis masuk ke subjek ini, dari sumber crawling mana pun.
  - `search`: kueri pencarian khusus untuk crawling (GNews, NewsAPI.org, Google News RSS tanpa key).
  - `exclude`: frasa yang membatalkan kecocokan (opsional).
  - `instagram.hashtags`: hashtag (tanpa `#`) yang di-crawl lewat Instagram Graph API untuk subjek ini (opsional). Bila kunci `instagram.hashtags` tidak ada, hashtag diturunkan dari `keywords`; bila ditulis eksplisit (termasuk `[]`), daftar itu dipakai apa adanya. Contoh: `"instagram": {"hashtags": ["kemenperin"]}`. Postingan hasilnya langsung ditautkan ke subjek tersebut dan tampil di platform *Instagram* pada dashboard. Perlu `INSTAGRAM_ACCESS_TOKEN` di `.env`.
- `groups` (opsional, di tingkat project, maksimal 4): tombol pemisah di pojok kanan atas dashboard, di samping tombol **Semua**. Tiap kelompok: `key` (huruf kecil/angka/strip), `label` (teks tombol), `keywords` (kata/frasa; berita/postingan yang judul, cuplikan, atau klasternya memuat salah satunya masuk kelompok itu). Satu isu boleh masuk lebih dari satu kelompok. Isu yang tidak memuat kata kunci kelompok mana pun hanya tampil pada **Semua**. Contoh: `"groups": [{"key": "kemenperin", "label": "Kemenperin", "keywords": ["Menperin", "Kemenperin"]}]`.

## Menambah project baru
Salin folder `kemenperin-sarmudji`, ganti nama folder dan isi `project.json`, lalu jalankan crawling. Data lama bisa ditandai ulang dengan `POST api.php?r=projects/<slug>/retag` (atau `php cron.php retag`).

## Mengubah kata kunci & hashtag dari dashboard (khusus administrator)
Buka dashboard project → **⚙ Kata kunci & hashtag**. Tambah / hapus kata kunci (`keywords` + `search`) dan hashtag (`instagram.hashtags` + `#tag` di `keywords`) tanpa mengedit file ini secara manual. Maks. 20 kata kunci dan 20 hashtag per subjek. Setiap perubahan dicatat di *Log perubahan* (tabel `project_changes`) dan data lama langsung ditandai ulang. Folder `projects/` harus bisa ditulis user situs. `exclude` dan `groups` masih diubah lewat file.

## Menghapus link yang tidak relevan (khusus administrator)
Di daftar berita & postingan dashboard project, klik **🗑** pada baris yang tidak relevan (mis. postingan lain yang memakai hashtag sama). Link dikeluarkan dari project itu saja dan tidak kembali walau ter-crawl ulang; sumbernya tetap ada di Analisaas. Pulihkan lewat **⚙ Kata kunci & hashtag → Link dihapus**.

## Crawl komentar Instagram & wordcloud komentar
Di daftar berita & postingan dashboard project, centang postingan Instagram yang ingin diambil komentarnya (maks. 20), lalu klik **💬 Crawl komentar**. Komentar tampil di panel **Komentar Instagram** beserta wordcloud-nya (kata kunci utama project dan kata umum tidak ditampilkan). Komentar melekat pada postingan, jadi postingan yang sama di project lain ikut menampilkannya. Hanya komentar publik; username komentator ikut tersimpan.
