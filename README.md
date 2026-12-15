# Neo Apparel

Aplikasi web toko pakaian terintegrasi (PHP + MySQL/MariaDB): **TPS** (transaksi), **OAS** (perkantoran), **KMS** (pengetahuan), **MIS** (analitik), **DSS** (pemilihan supplier), dan **Expert System** (sistem pakar) yang menghubungkan kelimanya.

## Instalasi cepat (XAMPP / Laragon)

1. Salin folder ini ke `htdocs/neo_apparel` dan jalankan Apache + MySQL/MariaDB. **Wajib PHP 8.1+.**
2. Impor dua berkas ini lewat phpMyAdmin (tab *Import*) atau CLI, **urut**:
   ```bash
   mysql -u root < sql/install_kms.sql
   mysql -u root < sql/install_main.sql
   ```
   Keduanya membuat database `db_neo_apparel` dan `db_neo_apparel_kms` beserta data demo.
   **Opsional - EIS (Executive Information System):** `mysql -u root < sql/install_eis.sql`, lalu `php eis_cron.php all --full` (lihat bagian EIS).
3. Sesuaikan koneksi bila perlu: salin `config.local.example.php` menjadi `config.local.php` (default port **3307** seperti proyek asli; XAMPP biasanya **3306**).
4. Buka `http://localhost/neo_apparel/` lalu masuk memakai akun demo.

Tanpa Apache: `php -S localhost:8000` di folder proyek.

### Akun demo (kata sandi semua: `NeoApparel123!`)

| Peran | Email | Yang bisa dicoba |
|---|---|---|
| Administrator | admin@neoapparel.test | token API, audit, semua modul; **DSS hanya lihat** |
| Manager | manager@neoapparel.test | Persetujuan, MIS, basis aturan pakar |
| Staf operasional | staff@neoapparel.test | Pesanan, persediaan, tugas, Pusat Pakar |
| Seller | seller@neoapparel.test | Produk, variasi, atribut gaya |
| Pembeli | budi@neoapparel.test (juga citra/dewa/eka/fajar@) | Katalog, Neo Stylist, keranjang, pesanan |

Matikan kotak akun demo di halaman login dengan `'show_demo_accounts' => false` pada `config.local.php`.

## Navigasi & halaman produk (v2.1)

- **Navigasi atas** menggantikan sidebar: menu bergrup berbentuk dropdown (Toko, Operasional, Pakar, Analitik, Pengadaan, Pengetahuan) dengan ikon + deskripsi, **sub-menu kontekstual** di bawah header untuk modul yang sedang dibuka, pencarian produk, keranjang, notifikasi, dan menu akun. Pembeli mendapat tampilan etalase dengan baris kategori. Di HP menu menjadi laci geser.
- **Halaman detail produk** (`product.php?id=`): galeri per warna, pilihan warna/ukuran/jumlah dengan stok real-time, *Tambah ke keranjang* dan *Beli sekarang*, kartu penjual (jumlah produk, rating toko, terjual), tab Deskripsi/Spesifikasi/Ulasan/Produk serupa, ringkasan & distribusi rating, filter ulasan (bintang, komentar, urutan, halaman), ulasan *pembelian terverifikasi* (pembeli dengan pesanan selesai dapat menulis ulasan), **Produk serupa** (kategori + kemiripan atribut), **Lengkapi gayamu** (padu padan berbasis atribut & harmoni warna), **Lainnya dari toko ini**, **Baru saja Anda lihat**, dan tautan panduan dari KMS. Karyawan melihat tambahan *Insight Expert System* untuk produk tersebut.
- **Halaman toko** (`store.php?seller=`): semua produk penjual dengan pencarian, kategori, dan urutan.

## Yang berubah dari versi awal

- **Rebrand** menjadi *Neo Apparel*; konfigurasi terpusat di `config.php` (+ `config.local.php`).
- **UI/UX baru**: satu sistem desain (`assets/neo.css`), sidebar berikon, responsif/mobile, notifikasi toast, halaman login baru, ilustrasi produk SVG otomatis (tanpa foto pun katalog tetap menarik).
- **Katalog**: produk dikelompokkan, pilih warna/ukuran di kartu, filter kategori, cari, urut, badge *Terlaris/Baru/Habis*, rating.
- **Keranjang & pesanan**: stepper jumlah, kupon (`NEOHEMAT`, `ONGKIRGRATIS`), timeline status pesanan, pembeli dapat membatalkan pesanan belum dibayar (stok kembali), pembayaran simulasi.
- **Produk**: edit variasi, aktif/nonaktif variasi, mutasi stok otomatis saat stok diubah, validasi unggah gambar (MIME asli), atribut gaya untuk Neo Stylist.
- **Keamanan & kualitas**: cookie sesi `HttpOnly/SameSite`, regenerasi sesi saat login, pembatasan percobaan login, `uploads/` tanpa eksekusi PHP, file pustaka internal diblokir `.htaccess`, indeks tambahan, perbaikan view MIS (omzet tidak lagi terhitung ganda), perbaikan bentrok variabel di layout.
- **Expert System** baru (lihat bawah) beserta seed data lengkap.

## Expert System

Menu: **Sistem Pakar → Pusat Pakar / Basis aturan / Memori fakta / Neo Stylist**.

### Arsitektur

```
 TPS  OAS  KMS  MIS  DSS            ← pengumpul fakta (es_engine.php)
   \   |    |    |   /
    Working memory (entitas + fakta)
            │  forward chaining (aturan derive, berulang sampai stabil)
            ▼
    Aturan inferensi + certainty factor (MYCIN), resolusi konflik by prioritas
            │
            ▼
    Kesimpulan + penjelasan "mengapa" (es_inferences: fakta + jejak aturan)
            │  es_actions.php
            ▼
 OAS tugas/notifikasi · DSS evaluasi SAW · KMS rujukan/permintaan/pembelajaran · TPS pembatalan order
```

| Modul | Fakta yang dibaca | Tindakan yang dikirim balik |
|---|---|---|
| **TPS** | stok, kecepatan jual 7/30 hari, tren, cover hari, keranjang, PO masuk, rating; umur order, SLA | pembatalan order belum bayar (manual), rekomendasi promo/restock |
| **OAS** | tugas terlambat, persetujuan tertunda | tugas otomatis ke staf dengan beban terendah, notifikasi per peran |
| **KMS** | permintaan pengetahuan, artikel usang | tautan SOP terkait; celah → permintaan KMS; penyelesaian → draf artikel *lessons learned* |
| **MIS** | omzet vs target, laju ideal, tren WoW, pembatalan, konsentrasi produk | peringatan manajemen + widget di Ringkasan MIS |
| **DSS** | penawaran aktif, keputusan SAW disetujui, kinerja supplier (on-time, penerimaan) | membuat evaluasi SAW otomatis dari penawaran aktif; menautkan keputusan DSS ke langkah PO |

Contoh rantai lintas modul: `stok kritis` (TPS) + `tidak ada PO` + `keputusan DSS belum ada` + `≥2 penawaran` ⇒ sistem membuat **evaluasi DSS**, **tugas OAS** untuk admin, **notifikasi** manager, dan menautkan **SOP Restock** dari KMS. Bila keputusan DSS sudah disetujui, kesimpulan berubah menjadi "Buat PO ke supplier terpilih".

### Basis pengetahuan

- 59 aturan (derive / inference / recommend) di tabel `es_rules`, dikelola di **Basis aturan** (editor JSON + uji pada data nyata + konsol penalaran ad-hoc).
- 26 parameter ambang (`es_parameters`) dapat diubah tanpa menyunting aturan: `{"param":"critical_cover_days"}`.
- Format kondisi: `{"all":[…]}`, `{"any":[…]}`, `{"not":…}`, daun `{"f":"stock","op":"<=","v":5}`; operator `== != > >= < <= in not_in between contains exists is_null`.
- Templat pesan: `{product_name}`, `{days_of_cover|n1}`, `{price|rp}` (format `rp int n1 n2 pct days`).

### Menjalankan inferensi

- **Manual**: tombol di Pusat Pakar.
- **Event-driven**: otomatis setelah checkout, pembayaran, pembatalan, perubahan status/stok, dan persetujuan DSS (`es_fire_event`; dapat dimatikan lewat parameter `event_driven_enabled`).
- **Terjadwal**: `php es_cron.php` (contoh cron: `*/30 * * * * php /path/neo_apparel/es_cron.php`).
- **API**: lihat di bawah.

Kesimpulan bersifat idempoten (satu baris per aturan+subjek); kondisi yang sudah tidak berlaku ditutup otomatis, kesimpulan yang diabaikan "tidur" 7 hari.

### Neo Stylist (untuk pembeli)

Jawaban pembeli menjadi fakta; 20 aturan domain `STYLE` memberi bobot pada kategori/atribut produk (`es_product_attributes`). Hasil: skor kecocokan, alasan yang bisa dibaca, pilihan varian (ukuran/warna/anggaran), dan padu padan atasan+celana dengan harmoni warna.

### REST API (`es_api.php`)

Autentikasi: sesi login, atau `Authorization: Bearer <token>` (token dikelola admin di *Basis aturan → Integrasi API*). Token demo: `neo-demo-token-2026` (**hapus di produksi**).

```bash
curl -H "Authorization: Bearer neo-demo-token-2026" "http://localhost/neo_apparel/es_api.php?action=inferences&severity=high"
curl -X POST -H "Authorization: Bearer neo-demo-token-2026" -H "Content-Type: application/json" \
  -d '{"subject":"variation","facts":{"stock":3,"velocity_30d":1.1,"days_of_cover":2.7}}' \
  "http://localhost/neo_apparel/es_api.php?action=consult"
```
Aksi: `health`, `inferences`, `inference`, `rules`, `facts`, `run`, `consult`, `stylist`, `inference_status`.

## EIS (Executive Information System)

Data mart terpisah `db_neo_apparel_eis` (skema bintang `dim_*`/`fact_*` + kerangka KPI Balanced Scorecard, peringatan, ringkasan, inisiatif). Desain lengkap: `docs/EIS_Desain_dan_Rencana.md`.

- **Pemuatan**: `php eis_cron.php all` (ETL inkremental TPS/OAS/KMS/ES -> cek kualitas data -> KPI -> peringatan -> ringkasan). Opsi: `etl | kpi | es`, `--full` (muat ulang penuh), `--force` (hitung ulang periode lama), `--quiet`.
- **Jadwal contoh (cron)**: `*/30 * * * * php /path/eis_cron.php all --quiet` dan `*/10 * * * * php /path/eis_cron.php es --quiet`.
- **Halaman**: `eis_dashboard.php` (staff+; dashboard menurut peran), `eis_kpi.php?code=` (detail, drill-down, catatan), `eis_alerts.php` dan `eis_strategy.php` (manager/admin), `eis_admin.php` (admin: status ETL, kualitas data, jalankan pipeline).
- **Konfigurasi**: nama database lewat `db_eis_name` di `config.local.php` atau env `NEO_DB_EIS_NAME`. Pastikan zona waktu sesi sama dengan aplikasi (Asia/Jakarta) agar tanggal tidak bergeser.
- Target omzet disinkronkan dari `sales_targets`; KPI/dashboard dapat diubah lewat tabel `eis_kpi_definitions` dan `eis_dashboard_widgets` tanpa mengubah kode.

## Foto produk & ulasan (v2.2)

**Galeri produk** (`product_media.php`, seller/manager/admin): banyak foto per produk (maks. 12), dikaitkan ke warna tertentu atau umum, foto sampul, urutan seret-lepas/panah, teks alt, unggah banyak berkas dengan progres. Katalog dan halaman produk otomatis menampilkan foto sesuai warna terpilih, dengan lightbox (zoom, swipe, keyboard).

**Foto ulasan**: pembeli dapat melampirkan hingga 5 foto (dikompres di browser). Ulasan teks tetap tayang langsung; foto tampil setelah disetujui manager/admin di `review_photos.php` (antrean Menunggu/Disetujui/Ditolak, aksi massal, alasan penolakan, notifikasi ke pembeli, audit log). Halaman produk punya strip "Foto dari pembeli" dan filter "Dengan foto". Penulis melihat status foto miliknya dan bisa menghapusnya.

**Pemrosesan server** (`image_lib.php`): validasi tipe asli (JPEG/PNG/WebP, bukan sekadar ekstensi), batas 12 MB dan 40 megapiksel (ditolak sebelum didekode), orientasi EXIF diterapkan lalu **seluruh metadata/GPS dihapus**, hasil disimpan sebagai WebP 320/800/1600 px (`_sm/_md/_lg`) dengan nama acak, dikirim dengan `srcset` + lazy loading dan cache 1 tahun (`uploads/.htaccess`). Eksekusi PHP di `uploads/` tetap dilarang.

Konfigurasi (`config.local.php`): `review_photo_moderation` (`true` = perlu persetujuan, default; `false` = langsung tayang) dan `review_max_photos` (default 5). Batas harian 20 foto per pembeli.

Pengaturan `php.ini` yang disarankan: `upload_max_filesize = 12M`, `post_max_size = 64M`, `max_file_uploads = 20`, dan ekstensi `gd` (dengan WebP) serta `fileinfo` aktif.

Pemeliharaan: `php media_gc.php` (simulasi) / `php media_gc.php --apply` menghapus berkas foto yang tidak lagi dirujuk basis data; cocok dijadwalkan mingguan. `php seed_demo_media.php [--reviews|--reset]` membuat foto demo (hanya CLI).

Upgrade dari versi sebelumnya: impor `sql/05_migration_product_media.sql`. Instalasi baru memakai `sql/install_main.sql` yang sudah memuatnya.

### Layanan permintaan pengetahuan (KMS)

Alur: pemohon (semua peran) mengisi **Permintaan pengetahuan** → manager/admin melayani di **Antrean permintaan** (`kms_requests.php`): tugaskan ke karyawan, tautkan artikel jawaban, mulai kerjakan, tolak dengan alasan, atau buka kembali → penjawab menulis artikel lewat tombol *Tulis artikel* (`knowledge_create.php?request=ID`, judul terisi otomatis dan artikel tertaut) → saat artikel **terbit**, permintaan otomatis menjadi *Terpenuhi* dan pemohon diberi notifikasi. Pemohon dapat membatalkan permintaannya sendiri dan melihat penjawab, status, alasan penolakan, serta tautan jawaban. Semua perubahan tercatat di audit log; jumlah permintaan terbuka tampil sebagai lencana di menu Pengetahuan dan menjadi KPI di EIS.

Upgrade: impor `sql/06_migration_kms_requests.sql`.

## Operasional kantor / OAS (v2.4)

`office.php` adalah pusat kerja staf, manager, dan admin dengan enam bagian:

- **Ringkasan:** kartu antrean (perlu dikirim, menunggu bayar, stok menipis, tugas saya, persetujuan) dan aktivitas terbaru.
- **Pesanan:** filter status/tanggal, pencarian (no. pesanan, pembeli, resi), paginasi. Detail pesanan (`order_detail.php`) memuat item bergambar, alamat, pembayaran, pengiriman, linimasa, dan surat jalan yang bisa dicetak.
- **Alur status (state machine):** menunggu → diproses (otomatis setelah lunas) → dikirim → selesai. Pengiriman mewajibkan kurir dan nomor resi, yang tampil ke pembeli. Pembatalan wajib beralasan; stok dikembalikan tepat satu kali, dan pesanan lunas yang dibatalkan ditandai *refunded* (pembatalan pesanan yang sudah diproses hanya untuk manager/admin). Pesanan yang sudah selesai atau dibatalkan tidak dapat dibuka kembali. Verifikasi pembayaran manual hanya untuk manager/admin.
- **Stok:** pencarian, filter stok menipis, penyesuaian bertipe (barang masuk, rusak, hilang, stok opname) dengan catatan wajib, serta riwayat pergerakan lengkap.
- **Tugas:** tampilan saya/dibuat/terlambat/semua, ubah detail, tautan ke pesanan, diskusi per tugas, notifikasi dua arah.
- **Dokumen & persetujuan:** file disimpan privat di `storage/documents/` dan hanya dapat dibuka lewat `document_download.php` oleh pemilik, approver, serta manager/admin (validasi MIME asli, maks. 10 MB). Dokumen yang ditolak kembali ke draf dengan catatan agar bisa direvisi dan diajukan ulang; riwayat keputusan tersimpan.
- **Notifikasi:** filter belum dibaca, paginasi, dan tombol *Buka* yang menandai dibaca lalu menuju halaman terkait.

Pembatalan otomatis pesanan belum dibayar > 24 jam: tombol di tab Pesanan (manager/admin) atau `php oas_cron.php` (cron, mis. `15 * * * *`). Pastikan `post_max_size` ≥ 12M agar unggahan dokumen 10 MB diterima. Di Apache, folder `storage/` dan `oas/` dilindungi `.htaccess`; pada server dev PHP bawaan `.htaccess` tidak berlaku, jadi jangan dipakai untuk produksi.

Upgrade dari versi sebelumnya: impor `sql/07_migration_oas.sql`; dokumen lama di `uploads/` tetap dapat diunduh lewat halaman yang sama.

## Laporan bulanan (MIS, v2.5)

- **Laporan bulanan** (`mis_monthly.php`, manager/admin): pilih bulan (atau pintasan *bulan ini / bulan lalu / 2 bulan lalu*) untuk melihat ringkasan otomatis, KPI beserta perbandingan bulan sebelumnya, tren harian, 10 produk teratas, status pesanan dan pembatalan, metode pembayaran, kinerja pengiriman, persediaan, dan operasional kantor. Tombol *Cetak / Simpan PDF* memakai fitur cetak browser (tampilan cetak sudah disiapkan) dan *Unduh CSV* mengekspor seluruh isi laporan.
- **Arsip snapshot:** *Simpan ke arsip* menyimpan salinan laporan pada saat itu (angka tidak berubah walau data berubah). Hanya admin yang dapat menghapus snapshot.
- **Permintaan laporan** (`mis_report_requests.php`): staf dan seller mengajukan permintaan (bulan + keperluan). Manager/admin menyetujui (laporan langsung dibuat sebagai snapshot dan dikirim ke pemohon) atau menolak dengan alasan. Pemohon hanya dapat membuka snapshot miliknya yang disetujui; pemohon tidak dapat memutuskan permintaannya sendiri.
- **Otomatis:** `php mis_cron.php [YYYY-MM]` membuat snapshot bulan lalu (sekali per bulan) dan memberi tahu manager/admin. Contoh cron: `10 6 1 * * php /path/mis_cron.php`.

Upgrade: impor `sql/08_migration_monthly_reports.sql`.

## OAS v2.6 — komunikasi, kalender, alur kerja, dokumen

Semua ada di `office.php` (tab baru di samping Pesanan/Stok/Tugas/Dokumen):

- **Kalender** — tampilan bulan + agenda harian + 14 hari ke depan. Menggabungkan acara (rapat, pengingat, tenggat, lainnya) dan tenggat tugas Anda. Acara bisa multi-hari/sepanjang hari, punya peserta (undangan + RSVP hadir/tidak), pengingat (15 menit/1 jam/1 hari), dan visibilitas *tim* atau *pribadi*.
- **Pesan** — percakapan antarpegawai (langsung atau grup, ada subjek opsional). Penanda belum dibaca per pengguna, satu notifikasi belum-dibaca per percakapan.
- **Pengumuman** — dibuat manager/admin, bisa disematkan dan diberi masa berlaku. Semua pegawai diberi notifikasi; pembuat melihat jumlah pembaca.
- **Persetujuan bertingkat** — dokumen diajukan ke 1–3 approver berurutan (maks. 4 di backend). Langkah berikutnya aktif hanya setelah langkah sebelumnya disetujui; penolakan di langkah mana pun mengembalikan dokumen ke draf dan membatalkan langkah yang tersisa.
- **Delegasi** — manager/admin menunjuk pengganti untuk periode tertentu (maks. 90 hari). Persetujuan yang sedang menunggu ikut dialihkan, pengajuan baru langsung ke pengganti.
- **Eskalasi & pengingat** — batas keputusan 48 jam per langkah; lewat itu approver diingatkan, 24 jam kemudian persetujuan dieskalasi ke admin (admin dapat memutuskan; dicatat di audit). Dijalankan oleh cron.
- **Dokumen** — kategori (Umum, Keuangan, Operasional, Pemasaran, SDM, Pemasok, Hukum), pencarian + filter kategori, dan **versi**: unggah versi baru menyimpan versi lama (dapat dibuka/diunduh dari riwayat versi). Dokumen yang disetujui yang diberi versi baru kembali ke draf.
- **Tugas berulang** — harian/mingguan/bulanan dengan batas akhir opsional. Saat tugas selesai, kemunculan berikutnya dibuat otomatis (sekali; tanggal akhir bulan disesuaikan).
- **Audit** (khusus admin) — seluruh `audit_logs` dengan filter pengguna/aksi/tabel/tanggal/pencarian, detail sebelum-sesudah, dan ekspor CSV (sel dilindungi dari injeksi rumus; ekspor tercatat).

**Cron** (satu pekerjaan untuk semuanya; aman dijalankan sering):
`*/5 * * * * php /path/oas_cron.php` — membatalkan pesanan kedaluwarsa, mengirim pengingat/eskalasi persetujuan, pengingat acara, dan pengingat tenggat tugas.

Upgrade database yang sudah ada: impor `sql/09_migration_oas_v26.sql` (aman dijalankan ulang).

## OAS v2.7 — notifikasi, dokumen, Kanban, SDM

- **Pengaturan notifikasi** (`notifications.php`, bagian bawah) — setiap pengguna memilih per jenis (pesanan, tugas, persetujuan, pesan, pengumuman, kalender, cuti, dll.) apakah tampil di aplikasi dan/atau dikirim lewat email. Jenis yang tidak dapat diatur (mis. peringatan sistem) selalu tampil di aplikasi.
- **Email** — nonaktif secara default. Aktifkan di `config.local.php`: `'mail_enabled' => true`, `'mail_from' => 'no-reply@domain-anda'`, `'base_url' => 'https://domain-anda/neo'`. Email masuk antrean `email_outbox` dan dikirim oleh `oas_cron.php` memakai fungsi `mail()` PHP (server harus punya MTA/sendmail). Maksimal 3 percobaan per surat; alamat/subjek disaring dari injeksi header.
- **Tag & masa simpan dokumen** — tag bebas (maks. 6, otomatis dinormalkan), awan tag + filter, serta tanggal *simpan sampai*. Manager/admin dapat memfilter dokumen yang masa simpannya lewat/segera berakhir; pemilik dan manager diingatkan sekali oleh cron. Sistem **tidak menghapus** dokumen otomatis.
- **Papan Kanban** (Tugas → *Papan Kanban*) — kolom Menunggu / Dikerjakan / Selesai (14 hari). Kartu dapat diseret antar kolom, atau dipindah dengan tombol ◀ ▶ (untuk layar sentuh).
- **Absensi & cuti** (tab *Absensi & cuti*):
  - Absen masuk/pulang sekali per hari; terlambat bila lewat jam masuk + toleransi (`OAS_WORK_START`, `OAS_LATE_GRACE_MIN` di `oas_more_functions.php`). Manager/admin melihat kehadiran hari ini dan rekap bulanan.
  - Pengajuan cuti (tahunan/sakit/lainnya): hanya hari kerja (Sen–Jum) yang dihitung, jatah tahunan 12 hari (`OAS_LEAVE_QUOTA`), tidak boleh bertabrakan atau melewati pergantian tahun; izin sakit boleh mundur 7 hari. Manager/admin menyetujui atau menolak (alasan wajib), tidak dapat memutuskan cutinya sendiri. Cuti disetujui tampil di kalender tim dan menggantikan kewajiban absen.

Upgrade database: impor `sql/10_migration_oas_v27.sql` (aman dijalankan ulang). Cron yang sama (`*/5 * * * * php /path/oas_cron.php`) kini juga mengirim email dan pengingat retensi.

Belum ada: tanda tangan digital tersertifikasi (membutuhkan penyedia tanda tangan elektronik resmi) dan pengiriman email lewat SMTP langsung (saat ini memakai `mail()`).

## Data demo (seed)

Dibuat relatif terhadap waktu impor sehingga dashboard selalu "segar": 10 pengguna, 14 produk / 90 variasi, 380 pesanan 60 hari terakhir (semua status), mutasi stok konsisten, 5 supplier + penawaran, 9 PO historis, 2 evaluasi DSS, tugas, dokumen & persetujuan, 13 artikel KMS. Skenario sengaja ditanam agar sistem pakar punya sesuatu untuk disimpulkan: stok kritis dengan/tanpa keputusan DSS, lonjakan permintaan, PO dalam perjalanan, dead stock, overstock, margin tipis, keluhan kualitas, pesanan belum dibayar, SLA pengiriman terlewat, paket tertahan, persetujuan tertunda, dan supplier berisiko.

Regenerasi seed: lihat `sql/README_SQL.txt`.

## Struktur penting

```
config.php · db.php · functions.php · layout_top/bottom.php · sidebar.php
es_engine.php  es_actions.php  es_stylist_engine.php   ← inti Expert System
es_dashboard.php  es_inference.php  es_rules.php  es_facts.php  es_stylist.php  es_api.php  es_cron.php
catalog.php cart.php payment.php my_orders.php products.php office.php …   ← TPS/OAS
image_lib.php  product_media.php  review_photos.php  assets/media.js  media_gc.php   ← foto produk & ulasan
mis_*.php  dss_*.php  kms_*.php  knowledge*.php                              ← MIS/DSS/KMS
eis_functions/etl/engine/widgets.php  db_eis.php  eis_cron.php  eis_*.php (halaman)   ← EIS
sql/  assets/neo.css  uploads/
```

## Catatan produksi

Ganti semua kata sandi demo, hapus token API demo, set `show_demo_accounts` ke `false`, aktifkan HTTPS, dan arahkan web root hanya ke folder aplikasi. Pembayaran masih **simulasi** (tidak ada gateway nyata).


## DSS pemilihan supplier — v2.8
**Kepemilikan: Manager** (pengambil keputusan pengadaan). Pembagian peran:

| Peran | Hak di modul DSS |
|---|---|
| Manager | Penuh: evaluasi, **menyetujui keputusan**, **menerbitkan/membatalkan PO**, data supplier & penawaran, penerimaan barang |
| Staf | Menyiapkan: membuat/menghitung/membatalkan evaluasi, data supplier & penawaran, mencatat penerimaan. Tidak boleh menyetujui atau menerbitkan PO |
| Administrator | Hanya lihat (pengawasan; audit tetap di OAS → Audit) |

Alur: stok menipis (panel di dashboard DSS) → evaluasi → Staf/Manager menghitung SAW (Manager dinotifikasi) → **analisis sensitivitas** (bobot ±10 poin) → Manager menyetujui → **Buat PO dari supplier terpilih** (supplier terkunci pada pemenang) → terbitkan → Staf mencatat penerimaan (kumulatif; jumlah lolos kualitas menambah **stok** + mutasi persediaan) → **berita acara** cetak (`dss_report.php?id=`).
PO multi-item; transisi status: draf → dipesan → (otomatis) diterima sebagian/penuh; draf/dipesan → dibatalkan. Upgrade database: impor `sql/11_migration_dss_v28.sql` (aman dijalankan ulang).

### DSS v2.9 — multi-metode & ringkasan kalimat
- Metode: **SAW**, **TOPSIS**, **WP** (dipilih saat membuat evaluasi, dapat diganti pada evaluasi yang belum disetujui; mengganti metode menghapus hasil lama). Versi algoritma disimpan per hasil (`SAW-1.0`, `TOPSIS-1.0`, `WP-1.0`).
- Setelah dihitung, halaman evaluasi dan berita acara menampilkan **ringkasan hasil dalam kalimat** (pemenang, selisih, keunggulan & kelemahan relatif, stabilitas sensitivitas, kesepakatan antar-metode, kesimpulan) dan **tabel perbandingan** ketiga metode pada data yang sama (tidak disimpan).
- Tidak ada perubahan skema database.
