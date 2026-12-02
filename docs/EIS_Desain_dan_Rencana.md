# EIS Neo Apparel — Rancangan Basis Data dan Rencana Penerapan

Status: skema, seed, dan ETL contoh **sudah dibuat dan diuji** pada MariaDB 10.11 dengan data demo proyek.
Berkas: `sql/04_schema_eis.sql`, `sql/13_seed_eis.sql`, `sql/install_eis.sql` (gabungan keduanya), `sql/14_etl_eis_full_load.sql`.

## 1. Ringkasan keputusan

| Keputusan | Pilihan | Alasan singkat |
|---|---|---|
| Tempat data | Database baru `db_neo_apparel_eis` | Sama seperti KMS: terpisah dari transaksi, beban dashboard tidak mengganggu toko, hak akses bisa dibatasi sendiri |
| Model | Data mart bintang (`dim_*`, `fact_*`) + kerangka KPI (`eis_*`) | Eksekutif butuh angka ringkas lintas modul dan riwayatnya, bukan data transaksi mentah |
| Kerangka KPI | Balanced Scorecard, 4 perspektif, 25 KPI | Mencakup kelima modul (TPS, OAS, KMS, DSS, Expert System) dalam satu bahasa |
| KPI sebagai data | Rumus tiap KPI disimpan di `eis_kpi_definitions.compute_sql` | KPI baru = tambah baris, bukan ubah kode PHP |
| Relasi lintas database | Hanya angka (`user_id`, `order_id`, ...), **tanpa foreign key** | Konvensi yang sama dengan KMS; FK hanya di dalam database EIS |
| Pengisian data | ETL terjadwal dari sumber ke EIS (satu arah) | EIS tidak pernah menulis ke database sumber |
| Zona waktu | Asia/Jakarta (+07:00), sama dengan `db.php` | Terbukti perlu: ETL dengan UTC menggeser pesanan tengah malam ke hari lain (lihat bagian 7) |

## 2. Arsitektur lapisan

```
 db_neo_apparel (TPS · OAS · DSS · Expert System)     db_neo_apparel_kms (KMS)
                    │  baca saja                                  │
                    ▼                                             ▼
        ┌──────────────────────── ETL (eis_etl.php / cron) ────────────────────────┐
        │  dimensi → fakta → cek kualitas data                                     │
        └──────────────────────────────────┬───────────────────────────────────────┘
                                           ▼
        A. DATA MART      dim_* (7)  ·  fact_* (9)
        B. KERANGKA KPI   eis_perspectives · eis_kpi_definitions · eis_kpi_targets · eis_kpi_snapshots
        C. STRATEGI       eis_objectives · eis_objective_kpis · eis_initiatives
        D. PRESENTASI     eis_dashboards · _roles · _widgets · eis_alerts · eis_briefings · eis_annotations
                          eis_user_prefs · eis_user_favorites · eis_access_logs
        E. TATA KELOLA    eis_etl_jobs · eis_etl_runs · eis_dq_rules · eis_dq_results
                                           ▼
                        Dashboard Eksekutif (PHP)  ←  es_api.php / OAS tugas / KMS tautan
```

Total: **36 tabel dan 4 view**, 35 foreign key (semuanya internal).

## 3. Diagram relasi (ERD)

```mermaid
erDiagram
    dim_date ||--o{ fact_orders : date_key
    dim_customer ||--o{ fact_orders : customer_key
    dim_geography ||--o{ fact_orders : geo_key
    dim_payment_method ||--o{ fact_orders : payment_method_key
    dim_courier ||--o{ fact_orders : courier_key
    fact_orders ||--o{ fact_sales_item : order_id
    dim_product ||--o{ fact_sales_item : product_key
    dim_date ||--o{ fact_sales_item : date_key
    dim_product ||--o{ fact_inventory_daily : product_key
    dim_date ||--o{ fact_inventory_daily : date_key
    dim_supplier ||--o{ fact_procurement : supplier_key
    dim_product ||--o{ fact_procurement : product_key
    dim_date ||--o{ fact_returns : date_key
    dim_date ||--o{ fact_reviews : date_key
    dim_date ||--o{ fact_ops_daily : date_key
    dim_date ||--o{ fact_es_snapshot : date_key
    dim_date ||--o{ fact_kms_daily : date_key
    dim_geography ||--o{ dim_customer : geo_key

    eis_perspectives ||--o{ eis_kpi_definitions : perspective_id
    eis_kpi_definitions ||--o{ eis_kpi_targets : kpi_id
    eis_kpi_definitions ||--o{ eis_kpi_snapshots : kpi_id
    eis_perspectives ||--o{ eis_objectives : perspective_id
    eis_objectives ||--o{ eis_objective_kpis : objective_id
    eis_kpi_definitions ||--o{ eis_objective_kpis : kpi_id
    eis_objectives ||--o{ eis_initiatives : objective_id

    eis_dashboards ||--o{ eis_dashboard_widgets : dashboard_id
    eis_dashboards ||--o{ eis_dashboard_roles : dashboard_id
    eis_kpi_definitions ||--o{ eis_dashboard_widgets : kpi_id
    eis_kpi_definitions ||--o{ eis_alerts : kpi_id
    eis_kpi_definitions ||--o{ eis_annotations : kpi_id
    eis_kpi_definitions ||--o{ eis_user_favorites : kpi_id
    eis_dashboards ||--o{ eis_user_prefs : default_dashboard_id

    eis_etl_jobs ||--o{ eis_etl_runs : job_id
    eis_dq_rules ||--o{ eis_dq_results : rule_id
```

## 4. Isi tiap lapisan

### A. Dimensi

| Tabel | Grain / kunci bisnis | Catatan |
|---|---|---|
| `dim_date` | 1 hari, `date_key` = YYYYMMDD | 2025–2028; minggu mulai Senin, bulan, kuartal, akhir pekan |
| `dim_product` | 1 variasi (SKU), `variation_id` | Termasuk merek, kategori utama, penjual, **estimasi HPP** dan dasarnya (`po_last` / `supplier_offer` / `none`). Baris `product_key = 0` = tidak diketahui |
| `dim_customer` | 1 pengguna, `user_id` | Recency, frekuensi, nilai seumur hidup, segmen (`prospect/new/repeat/loyal/at_risk/lost`). Baris 0 = tidak diketahui |
| `dim_geography` | kota + provinsi | Dari alamat pesanan |
| `dim_supplier` | 1 supplier | Dari `suppliers` |
| `dim_payment_method`, `dim_courier` | pencarian kecil | Metode bayar dikelompokkan transfer/digital/kartu/tunai |

### B. Fakta

| Tabel | Grain | Ukuran utama | Sumber |
|---|---|---|---|
| `fact_orders` | 1 pesanan | omzet, diskon, ongkir, unit, bendera `is_revenue/is_cancelled`, jam ke bayar/kirim, `ship_within_sla` | `orders`, `payments`, `shipments`, `order_addresses` |
| `fact_sales_item` | 1 item pesanan | qty, penjualan bersih, diskon teralokasi, HPP, laba kotor | `order_items` + `dim_product` |
| `fact_inventory_daily` | variasi × hari | stok akhir, masuk/keluar/terjual, nilai stok, bendera habis | `inventory_movements` (direkonstruksi) |
| `fact_procurement` | 1 item PO | qty pesan/datang/diterima, lead time aktual, tepat waktu | `supplier_purchase_orders(+items)` |
| `fact_returns` | 1 retur | unit, unit cacat, nilai refund, hari penyelesaian | `returns`, `return_items`, `refunds` |
| `fact_reviews` | 1 ulasan terbit | rating, terverifikasi | `product_reviews` |
| `fact_ops_daily` | 1 hari | tugas dibuat/selesai/tepat waktu/terbuka/terlambat, persetujuan tertunda | `tasks`, `approvals`, `documents` |
| `fact_es_snapshot` | hari × domain × severity | temuan terbuka/baru/selesai, rata-rata certainty | `es_inferences` |
| `fact_kms_daily` | 1 hari | artikel terbit, celah pengetahuan terbuka, dilihat | tabel `kms_*` |

### C. Kerangka KPI

- `eis_kpi_definitions`: kode, perspektif, modul sumber, satuan, arah (`higher_better/lower_better`), `compute_sql`, target bawaan, ambang hijau/kuning (`green_at_pct`, `amber_at_pct`), dimensi drill-down (JSON), pemilik, frekuensi.
- `eis_kpi_targets`: target per periode yang menimpa target bawaan (mis. disalin dari `sales_targets`).
- `eis_kpi_snapshots`: **satu baris = KPI × periode × irisan**. `slice_type='all'` untuk angka perusahaan; irisan lain (`category`, `province`, `supplier`) untuk drill-down. Menyimpan nilai aktual, target, pencapaian, status warna, nilai periode sebelumnya, dan YoY, sehingga dashboard tidak menghitung ulang dari fakta.
- Aturan status: pencapaian = aktual/target (kebalikannya untuk `lower_better`); hijau bila ≥ `green_at_pct`, kuning bila ≥ `amber_at_pct`, selain itu merah; tanpa target = `none`.

### D. Strategi, presentasi, tata kelola

- **Strategi**: `eis_objectives` (sasaran per perspektif) → `eis_objective_kpis` (KPI penopang berbobot) → `eis_initiatives` (inisiatif, dapat ditautkan ke tugas OAS, artikel KMS, atau temuan Expert System lewat `oas_task_id`, `kms_knowledge_id`, `es_inference_id`).
- **Presentasi**: 4 dashboard (`EXEC`, `SALES`, `OPS`, `STRATEGY`) berisi 20 widget deklaratif; akses per peran lewat `eis_dashboard_roles` (nama peran sama dengan `roles.name`). `eis_alerts` menggabungkan pelanggaran KPI, temuan Expert System, dan masalah kualitas data dalam satu daftar "perlu perhatian" dengan sidik jari idempoten. `eis_briefings` untuk ringkasan berkala, `eis_annotations` untuk catatan eksekutif pada tren, `eis_access_logs` untuk jejak siapa melihat/mengunduh apa.
- **Tata kelola**: `eis_etl_jobs` (19 job beserta urutan dan jadwal), `eis_etl_runs` (riwayat tiap eksekusi), `eis_dq_rules` (9 aturan) dan `eis_dq_results`.

View siap pakai: `v_eis_scorecard`, `v_eis_daily_revenue`, `v_eis_category_monthly`, `v_eis_open_alerts`.

## 5. Katalog KPI (25)

| Perspektif | Kode | Arah | Target bawaan | Sumber |
|---|---|---|---|---|
| Keuangan | `REV` omzet bersih | naik | dari `sales_targets` | TPS |
| | `REV_ACH` pencapaian target omzet (turunan REV/target) | naik | 100% | MIS |
| | `GP` laba kotor estimasi | naik | – | TPS+DSS |
| | `GPM` margin kotor | naik | 55% | TPS+DSS |
| | `AOV` nilai pesanan rata-rata | naik | – | TPS |
| | `DISC_RATIO` rasio diskon | turun | 8% | TPS |
| | `INV_VALUE` nilai persediaan (HPP) | turun | – | TPS |
| Pelanggan | `ORDERS` pesanan lunas | naik | – | TPS |
| | `NEW_CUST` pelanggan baru | naik | – | TPS |
| | `REPEAT_RATE` pembelian ulang | naik | 25% | TPS |
| | `AVG_RATING` rating produk | naik | 4,5 | TPS |
| | `RETURN_RATE` tingkat retur | turun | 3% | TPS |
| | `CANCEL_RATE` tingkat pembatalan | turun | 5% | TPS |
| Proses internal | `SLA_SHIP` kirim ≤ 48 jam | naik | 95% | TPS (SOP KMS) |
| | `STOCKOUT_RATE` stok habis | turun | 5% | TPS |
| | `DAYS_COVER` cakupan stok (hari) | naik | 14 | TPS |
| | `SUP_ONTIME` ketepatan waktu supplier | naik | 90% | DSS |
| | `SUP_ACCEPT` tingkat penerimaan barang | naik | 97% | DSS |
| | `PO_LEADTIME` lead time PO (hari) | turun | 7 | DSS |
| Pembelajaran & pertumbuhan | `TASK_ONTIME` tugas tepat waktu | naik | 90% | OAS |
| | `TASK_OVERDUE` tugas terlambat terbuka | turun | 3 | OAS |
| | `APPROVAL_PENDING` persetujuan tertunda | turun | 3 | OAS |
| | `KMS_PUBLISHED` artikel terbit | naik | 15 | KMS |
| | `KMS_GAP` celah pengetahuan terbuka | turun | 3 | KMS |
| | `ES_HIGH_OPEN` temuan pakar high/critical terbuka | turun | 5 | Expert System |

Target bawaan di atas adalah usulan awal untuk dikonfirmasi pemilik bisnis; ubah di `eis_kpi_definitions.default_target` atau isi `eis_kpi_targets`.

## 6. Hasil uji pada data demo

- **Rekonsiliasi lulus**: omzet fakta = view MIS (selisih Rp 0, per bulan juga cocok: Okt Rp 36.349.600, Nov Rp 89.486.600), 380 pesanan, 494 item, dan stok akhir semua variasi sama dengan stok TPS saat ini.
- **Semua 25 rumus KPI berjalan** untuk Oktober, November, dan Desember 2026.
- **Aturan kualitas data `DQ_COST_COVERAGE` gagal dengan benar**: 4 variasi aktif (Jaket Bomber Olive) belum punya harga supplier maupun PO, sehingga margin produk itu tidak terhitung.
- Lintas modul terlihat: setelah `es_cron.php` dijalankan, `ES_HIGH_OPEN` = 13, `TASK_OVERDUE` naik ke 6, dan `KMS_GAP` ke 4, karena Expert System membuat tugas dan permintaan pengetahuan otomatis.
- Waktu muat penuh seluruh data demo: sekitar 0,3 detik.

## 7. Aturan bisnis, asumsi, dan keterbatasan yang perlu Anda ketahui

1. **Definisi omzet = MIS**: pesanan `paid` dan tidak `cancelled`, memakai `total_price` (sudah termasuk ongkir). Margin dihitung dari penjualan barang bersih (tanpa ongkir), jadi `GP` tidak sama dengan `REV` minus HPP.
2. **HPP adalah estimasi**: biaya item PO terbaru, atau harga supplier termurah bila belum pernah dipesan. Skema TPS tidak menyimpan HPP per penjualan. Margin demo ±58–60% terlihat tinggi karena harga beli seed rendah; pastikan data nyata.
3. **Zona waktu**: `date_key` memakai WIB. ETL awal saya memakai UTC dan menghasilkan omzet November Rp 90,8 juta (253 pesanan) dibanding yang benar Rp 89,5 juta (250 pesanan). Sudah diperbaiki; pertahankan `SET time_zone` sama dengan aplikasi.
4. **Riwayat Expert System tidak bisa direkonstruksi mundur**: `fact_es_snapshot` hanya tumbuh dari hari ETL pertama. Grafik tren `ES_HIGH_OPEN` baru berarti setelah beberapa minggu.
5. **Posisi akhir hari untuk tugas/persetujuan/KMS adalah pendekatan** dari `created_at`, `completed_at`, `updated_at` (tugas dibatalkan tidak dihitung; tidak ada log perubahan status).
6. **Retur dan refund kosong** di seed, jadi `RETURN_RATE` = 0. Strukturnya sudah siap.
7. **`DAYS_COVER` bersifat dua sisi** (terlalu rendah = risiko habis, terlalu tinggi = overstock; demo 134–320 hari). Dengan satu target minimum, kelebihan stok tidak terdeteksi oleh KPI ini. Usulan: tambahkan `target_max` pada Fase 2, atau pantau overstock lewat aturan Expert System yang sudah ada.
8. **Ulasan dirujuk per produk, bukan variasi**, jadi `fact_reviews` bergabung ke `dim_product` lewat `product_id` (tidak unik).
9. **`dim_product` memakai SCD tipe 1** (nilai terbaru menimpa). Harga historis tetap benar karena harga jual disimpan di fakta (`unit_price`). Ubah ke tipe 2 hanya bila riwayat atribut produk dibutuhkan.
10. **`compute_sql` dieksekusi oleh mesin KPI**: mesin harus mengganti placeholder (`:d1`, `:d2`, `:p1`, `:p2`, `:days`) dengan nilai literal yang divalidasi sendiri, tidak pernah dari masukan pengguna, dan hanya admin yang boleh mengubah definisi KPI.

## 8. Keamanan dan privasi

- Buat pengguna database khusus: `eis_etl` (SELECT pada kedua database sumber, tulis pada EIS) dan `eis_app` (SELECT pada EIS, tulis hanya pada `eis_alerts`, `eis_annotations`, `eis_user_*`, `eis_access_logs`, `eis_initiatives`, `eis_objectives`). Aplikasi toko tidak perlu hak atas database EIS.
- EIS hanya menyimpan nama pelanggan; email, telepon, dan alamat lengkap tidak dibawa. Bila nama pun tidak diperlukan, ganti dengan kode pelanggan.
- Akses dashboard per peran lewat `eis_dashboard_roles`; setiap tampilan, drill-down, dan ekspor dicatat di `eis_access_logs`.
- Token API demo Expert System (`neo-demo-token-2026`) harus dihapus di produksi, termasuk bila EIS nanti memakai `es_api.php`.

## 9. Rencana penerapan

Fase 0 selesai di paket ini. Ukuran usaha dinyatakan relatif (S = beberapa jam sampai 1 hari, M = 2–4 hari, L = 1 minggu atau lebih) karena bergantung pada kapasitas tim.

| Fase | Isi | Hasil yang bisa diperiksa | Usaha |
|---|---|---|---|
| **0. Desain & fondasi data** (selesai) | Skema 36 tabel, seed KPI/dashboard/ETL/DQ, ETL contoh, uji rekonsiliasi | `install_eis.sql` dan `14_etl_eis_full_load.sql` berjalan; 8 dari 9 aturan DQ lulus, 1 temuan data nyata | – |
| **1. ETL produksi** | Tambah `db_eis_name` di `config.php` dan `db_eis.php` (pola `db_kms.php`); buat `eis_etl.php` (CLI + cron) yang **inkremental**: dimensi di-upsert, fakta di-upsert per kunci sumber dengan jendela ulang 3 hari dan watermark `updated_at`, inventori hanya 2 hari terakhir; catat ke `eis_etl_runs`; jalankan `eis_dq_rules` ke `eis_dq_results`; pengguna DB terpisah | Cron harian sukses 7 hari berturut-turut; `DQ_FRESHNESS` lulus; muat ulang penuh dan inkremental menghasilkan angka identik | M |
| **2. Mesin KPI & peringatan** | `eis_engine.php`: hitung snapshot hari/minggu/bulan/kuartal (tutup periode lama sekali saja, periode berjalan dihitung ulang), isi target dari `sales_targets`, hitung `REV_ACH`, status warna, prev/YoY, irisan drill-down, evaluasi peringatan (KPI merah → `eis_alerts`; temuan Expert System high/critical → `eis_alerts`; DQ gagal → `eis_alerts`); tambahkan `target_max` untuk KPI dua sisi | `v_eis_scorecard` terisi 25 KPI; angka `REV` per bulan sama dengan halaman MIS; peringatan tidak terduplikasi saat dijalankan ulang | M |
| **3. Antarmuka eksekutif** | Halaman `eis_dashboard.php` yang membaca `eis_dashboards`/`widgets`; kartu KPI, tren, scorecard 4 perspektif, daftar peringatan, drill-down (KPI → kategori/provinsi/supplier → daftar pesanan di MIS/TPS); menu **Eksekutif** di navbar untuk `manager`/`admin`; ekspor CSV/PDF; catatan eksekutif | Manager membuka dashboard < 2 detik dengan 90 hari data; hak akses per peran terbukti (staf tidak melihat dashboard strategi) | L |
| **4. Strategi, ringkasan, dan integrasi** | Halaman sasaran & inisiatif; inisiatif membuat tugas OAS dan menautkan artikel KMS; generator ringkasan mingguan/bulanan (`eis_briefings`) dan notifikasi ke manager; widget insight Expert System; jadikan EIS sumber `fact_*` baru bagi aturan pakar bila perlu | Ringkasan mingguan terbit otomatis; satu inisiatif ujung-ke-ujung (sasaran → tugas OAS → selesai → KPI membaik) | M |
| **5. Pengerasan & go-live** | Uji beban dengan data ≥ 1 tahun (indeks, pertimbangkan partisi `fact_inventory_daily` per bulan bila > 10 juta baris), cadangan terjadwal, UAT dengan pemilik bisnis untuk menetapkan target KPI, **dua minggu paralel** dengan halaman MIS lalu putuskan MIS dipertahankan atau dilebur, dokumentasi operasional | Selisih EIS vs MIS = 0 selama masa paralel; target KPI disetujui tertulis; prosedur pemulihan diuji | M |

Urutan wajib: 1 → 2 → 3. Fase 4 dapat berjalan paralel sebagian dengan Fase 3.

### Strategi muat inkremental (Fase 1)

| Data | Perilaku sumber | Cara muat |
|---|---|---|
| Pesanan, pembayaran, pengiriman | Berubah status berkali-kali setelah dibuat | Ambil semua pesanan dengan `updated_at` > watermark **atau** dibuat dalam 3 hari terakhir; upsert `fact_orders` dan ganti baris `fact_sales_item` pesanan itu |
| Mutasi stok | Hanya bertambah | Hitung ulang `fact_inventory_daily` 2 hari terakhir; stok awal dari baris hari sebelumnya |
| PO supplier | Item bisa diperbarui saat barang tiba | Upsert PO dengan `updated_at` > watermark |
| Tugas/persetujuan/KMS | Berubah di tempat tanpa log | Hitung ulang 7 hari terakhir; hari lebih lama dianggap final |
| Expert System | Berubah tiap inferensi | Foto per 30 menit (job `FACT_ES_SNAPSHOT`), timpa baris hari ini |
| Dimensi | Jarang berubah | Upsert penuh tiap malam (data kecil) |

## 10. Risiko dan mitigasi

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Definisi KPI berbeda dari anggapan manajemen | Dashboard tidak dipercaya | Sahkan katalog KPI dan target di UAT Fase 5 (bahkan lebih awal di Fase 2); rekonsiliasi otomatis dengan MIS |
| Perubahan skema di database sumber | ETL gagal diam-diam | ETL berhenti dengan status `failed`, aturan `DQ_FRESHNESS` dan `DQ_*_COUNT` memicu peringatan |
| HPP salah/tidak lengkap | Margin menyesatkan | Tampilkan `cost_basis` dan cakupan HPP di dashboard; sebaiknya TPS menyimpan HPP pada `order_items` (perubahan terpisah) |
| `compute_sql` disalahgunakan | Eksekusi SQL sembarang | Hak edit KPI hanya admin, pengguna DB `eis_app` hanya SELECT, placeholder diganti literal tervalidasi |
| Data Expert System belum ada riwayat | Tren pakar kosong di awal | Jalankan snapshot sejak Fase 1; beri catatan di dashboard |
| Angka EIS vs MIS berbeda | Kebingungan | Definisi sama (bagian 7 poin 1), masa paralel Fase 5 |

## 11. Cara memasang dan menguji

```bash
mysql -u root < sql/install_kms.sql
mysql -u root < sql/install_main.sql
mysql -u root < sql/install_eis.sql              # skema + seed konfigurasi (aman diulang)
mysql -u root < sql/14_etl_eis_full_load.sql     # muat dimensi + fakta, tampilkan ringkasan baris
```

Cek rekonsiliasi cepat:

```sql
SELECT ABS((SELECT SUM(revenue) FROM db_neo_apparel.v_mis_daily_sales)
         - (SELECT SUM(net_revenue) FROM db_neo_apparel_eis.fact_orders WHERE is_revenue = 1)) AS selisih_omzet;  -- harus 0
```

Kata sandi XAMPP biasanya kosong dan port 3306 (proyek asli memakai 3307); sesuaikan `-P`.

## 12. Hal yang perlu keputusan pemilik bisnis

1. Apakah target bawaan KPI di bagian 5 sesuai, terutama margin kotor, SLA pengiriman, dan rasio diskon?
2. Apakah omzet eksekutif tetap termasuk ongkir (konsisten dengan MIS), atau dipisah menjadi omzet barang?
3. Siapa pemilik (`owner_role`) tiap KPI dan siapa yang berhak mengubah target?
4. Apakah TPS akan diubah agar menyimpan HPP per item pesanan (jauh lebih akurat daripada estimasi)?
5. Setelah EIS berjalan, apakah halaman MIS dipertahankan sebagai laporan operasional atau dilebur ke EIS?
