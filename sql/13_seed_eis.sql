-- ============================================================================
-- EIS - seed konfigurasi (bukan data transaksi)
-- Aman diimpor ulang: tabel konfigurasi diganti; fakta & snapshot KPI tidak disentuh
-- (id KPI tetap, sehingga snapshot lama tetap valid).
-- ============================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';
USE `db_neo_apparel_eis`;

-- ---------- Perspektif Balanced Scorecard ----------
REPLACE INTO `eis_perspectives` (`id`,`code`,`name`,`description`,`sort_order`) VALUES
(1,'FIN','Keuangan','Omzet, margin, dan efisiensi biaya',1),
(2,'CUS','Pelanggan','Akuisisi, loyalitas, dan kepuasan pelanggan',2),
(3,'INT','Proses Internal','Pemenuhan pesanan, persediaan, dan pengadaan',3),
(4,'LRN','Pembelajaran & Pertumbuhan','Eksekusi tim, pengetahuan, dan kesiapan organisasi',4);

-- ---------- Anggota "tidak diketahui" agar fakta tidak kehilangan baris ----------
INSERT IGNORE INTO `dim_customer` (`customer_key`,`user_id`,`customer_name`,`segment`) VALUES (0,0,'Tidak diketahui','prospect');
INSERT IGNORE INTO `dim_product` (`product_key`,`variation_id`,`product_id`,`sku`,`product_name`,`category_name`,`is_active`)
VALUES (0,0,0,'UNKNOWN','Produk tidak diketahui','Tanpa kategori',0);

-- ---------- Metode pembayaran ----------
INSERT IGNORE INTO `dim_payment_method` (`method_code`,`method_label`,`method_group`) VALUES
('bank_transfer','Transfer Bank','transfer'),
('virtual_account','Virtual Account','transfer'),
('e_wallet','E-Wallet','digital'),
('credit_card','Kartu Kredit','card'),
('debit_card','Kartu Debit','card'),
('cash_on_delivery','Bayar di Tempat (COD)','cash');

-- ---------- Dimensi tanggal 2025-2028 ----------
SET SESSION max_recursive_iterations = 5000;
INSERT IGNORE INTO `dim_date`
 (`date_key`,`full_date`,`day_of_week`,`day_name`,`day_of_month`,`week_start`,`iso_week`,`month_num`,`month_name`,`month_start`,`quarter_num`,`year_num`,`is_weekend`,`is_month_end`)
WITH RECURSIVE d (dt) AS (
  SELECT DATE('2025-01-01') UNION ALL SELECT dt + INTERVAL 1 DAY FROM d WHERE dt < '2028-12-31'
)
SELECT CAST(DATE_FORMAT(dt,'%Y%m%d') AS UNSIGNED), dt, WEEKDAY(dt)+1,
       ELT(WEEKDAY(dt)+1,'Senin','Selasa','Rabu','Kamis','Jumat','Sabtu','Minggu'),
       DAY(dt), dt - INTERVAL WEEKDAY(dt) DAY, WEEK(dt,3), MONTH(dt),
       ELT(MONTH(dt),'Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'),
       dt - INTERVAL (DAY(dt)-1) DAY, QUARTER(dt), YEAR(dt),
       IF(WEEKDAY(dt)>=5,1,0), IF(dt = LAST_DAY(dt),1,0)
FROM d;

-- ---------- Katalog KPI ----------
-- Parameter compute_sql: :d1 :d2 = date_key awal/akhir periode, :p1 :p2 = tanggal awal/akhir, :days = jumlah hari.
-- Mesin KPI mengganti placeholder dengan nilai literal yang sudah divalidasi, lalu membaca kolom `v`.
REPLACE INTO `eis_kpi_definitions`
 (`id`,`code`,`name`,`description`,`perspective_id`,`source_module`,`unit`,`direction`,`aggregation`,`compute_method`,`compute_sql`,`derived_from`,`default_target`,`green_at_pct`,`amber_at_pct`,`drillable_by`,`owner_role`,`refresh_frequency`,`sort_order`) VALUES
(1,'REV','Omzet bersih','Total pesanan lunas yang tidak dibatalkan (definisi sama dengan MIS), termasuk ongkir.',1,'TPS','rupiah','higher_better','sum','sql',
 'SELECT COALESCE(SUM(net_revenue),0) AS v FROM fact_orders WHERE is_revenue=1 AND date_key BETWEEN :d1 AND :d2',
 NULL,NULL,100,90,'["province","payment_method","category"]','manager','daily',10),
(2,'REV_ACH','Pencapaian target omzet','Omzet bersih dibanding target bulanan (sales_targets).',1,'MIS','percent','higher_better','ratio','derived',
 NULL,'REV/TARGET(REV)*100',100,100,85,NULL,'manager','daily',20),
(3,'GP','Laba kotor (estimasi)','Penjualan barang bersih dikurangi HPP estimasi (biaya PO terakhir / harga supplier termurah).',1,'CROSS','rupiah','higher_better','sum','sql',
 'SELECT COALESCE(SUM(gross_profit),0) AS v FROM fact_sales_item WHERE is_revenue=1 AND gross_profit IS NOT NULL AND date_key BETWEEN :d1 AND :d2',
 NULL,NULL,100,90,'["category","product"]','manager','daily',30),
(4,'GPM','Margin kotor','Laba kotor dibagi penjualan barang bersih, hanya item yang HPP-nya diketahui.',1,'CROSS','percent','higher_better','ratio','sql',
 'SELECT 100*SUM(gross_profit)/NULLIF(SUM(line_net),0) AS v FROM fact_sales_item WHERE is_revenue=1 AND gross_profit IS NOT NULL AND date_key BETWEEN :d1 AND :d2',
 NULL,55,100,90,'["category","product"]','manager','daily',40),
(5,'AOV','Rata-rata nilai pesanan','Omzet bersih dibagi jumlah pesanan lunas.',1,'TPS','rupiah','higher_better','ratio','sql',
 'SELECT SUM(net_revenue)/NULLIF(COUNT(*),0) AS v FROM fact_orders WHERE is_revenue=1 AND date_key BETWEEN :d1 AND :d2',
 NULL,NULL,100,90,'["province","payment_method"]','manager','daily',50),
(6,'DISC_RATIO','Rasio diskon','Total diskon dibagi nilai kotor pesanan lunas.',1,'TPS','percent','lower_better','ratio','sql',
 'SELECT 100*SUM(discount_amount)/NULLIF(SUM(gross_amount),0) AS v FROM fact_orders WHERE is_revenue=1 AND date_key BETWEEN :d1 AND :d2',
 NULL,8,100,90,NULL,'manager','daily',60),
(7,'INV_VALUE','Nilai persediaan (HPP)','Nilai stok akhir periode pada harga pokok estimasi.',1,'TPS','rupiah','lower_better','last','sql',
 'SELECT SUM(stock_value_cost) AS v FROM fact_inventory_daily WHERE date_key=(SELECT MAX(date_key) FROM fact_inventory_daily WHERE date_key<=:d2)',
 NULL,NULL,100,90,'["category","product"]','manager','daily',70),

(8,'ORDERS','Jumlah pesanan lunas','Pesanan lunas yang tidak dibatalkan.',2,'TPS','count','higher_better','sum','sql',
 'SELECT COUNT(*) AS v FROM fact_orders WHERE is_revenue=1 AND date_key BETWEEN :d1 AND :d2',
 NULL,NULL,100,90,'["province","payment_method"]','manager','daily',10),
(9,'NEW_CUST','Pelanggan baru','Pelanggan dengan pesanan lunas pertama pada periode ini.',2,'TPS','count','higher_better','sum','sql',
 'SELECT COUNT(*) AS v FROM dim_customer WHERE customer_key>0 AND first_order_date BETWEEN :p1 AND :p2',
 NULL,NULL,100,90,'["province"]','manager','daily',20),
(10,'REPEAT_RATE','Tingkat pembelian ulang','Pelanggan dengan >=2 pesanan lunas dalam periode dibanding semua pelanggan yang membeli.',2,'TPS','percent','higher_better','ratio','sql',
 'SELECT 100*SUM(c>=2)/NULLIF(COUNT(*),0) AS v FROM (SELECT customer_key, COUNT(*) AS c FROM fact_orders WHERE is_revenue=1 AND date_key BETWEEN :d1 AND :d2 GROUP BY customer_key) x',
 NULL,25,100,90,NULL,'manager','daily',30),
(11,'AVG_RATING','Rating rata-rata produk','Rata-rata bintang ulasan yang diterbitkan.',2,'TPS','rating','higher_better','avg','sql',
 'SELECT AVG(rating) AS v FROM fact_reviews WHERE date_key BETWEEN :d1 AND :d2',
 NULL,4.5,100,90,'["category"]','manager','daily',40),
(12,'RETURN_RATE','Tingkat retur','Permintaan retur dibanding pesanan lunas pada periode yang sama.',2,'TPS','percent','lower_better','ratio','sql',
 'SELECT 100*(SELECT COUNT(*) FROM fact_returns WHERE date_key BETWEEN :d1 AND :d2)/NULLIF((SELECT COUNT(*) FROM fact_orders WHERE is_revenue=1 AND date_key BETWEEN :d1 AND :d2),0) AS v',
 NULL,3,100,90,'["category"]','manager','daily',50),
(13,'CANCEL_RATE','Tingkat pembatalan','Pesanan dibatalkan dibanding semua pesanan yang dibuat pada periode.',2,'TPS','percent','lower_better','ratio','sql',
 'SELECT 100*SUM(is_cancelled)/NULLIF(COUNT(*),0) AS v FROM fact_orders WHERE date_key BETWEEN :d1 AND :d2',
 NULL,5,100,90,'["payment_method"]','manager','daily',60),

(14,'SLA_SHIP','Pengiriman dalam 48 jam','Pesanan lunas yang dikirim <=48 jam sejak pembayaran (SOP Pengemasan).',3,'TPS','percent','higher_better','ratio','sql',
 'SELECT 100*SUM(ship_within_sla)/NULLIF(COUNT(ship_within_sla),0) AS v FROM fact_orders WHERE date_key BETWEEN :d1 AND :d2',
 NULL,95,100,90,NULL,'staff','daily',10),
(15,'STOCKOUT_RATE','Tingkat stok habis','Persentase variasi aktif-hari dengan stok nol.',3,'TPS','percent','lower_better','ratio','sql',
 'SELECT 100*SUM(f.is_stockout)/NULLIF(COUNT(*),0) AS v FROM fact_inventory_daily f JOIN dim_product p ON p.product_key=f.product_key WHERE p.is_active=1 AND f.date_key BETWEEN :d1 AND :d2',
 NULL,5,100,90,'["category","product"]','staff','daily',20),
(16,'DAYS_COVER','Cakupan stok','Stok akhir periode dibagi rata-rata penjualan harian 30 hari terakhir (bukan periode yang dilihat, agar stabil).',3,'TPS','days','higher_better','ratio','sql',
 'SELECT (SELECT SUM(stock_end) FROM fact_inventory_daily WHERE date_key=(SELECT MAX(date_key) FROM fact_inventory_daily WHERE date_key<=:d2))/NULLIF((SELECT SUM(f.units_sold) FROM fact_inventory_daily f JOIN dim_date d ON d.date_key=f.date_key WHERE d.full_date BETWEEN DATE_SUB(:p2, INTERVAL 29 DAY) AND :p2)/30,0) AS v',
 NULL,14,100,80,'["category","product"]','staff','daily',30),
(17,'SUP_ONTIME','Ketepatan waktu supplier','Item PO yang diterima tidak lewat tanggal estimasi.',3,'DSS','percent','higher_better','ratio','sql',
 'SELECT 100*SUM(is_on_time)/NULLIF(COUNT(is_on_time),0) AS v FROM fact_procurement WHERE received_date_key BETWEEN :d1 AND :d2',
 NULL,90,100,85,'["supplier"]','manager','daily',40),
(18,'SUP_ACCEPT','Tingkat penerimaan barang','Jumlah diterima baik dibanding jumlah datang.',3,'DSS','percent','higher_better','ratio','sql',
 'SELECT 100*SUM(qty_accepted)/NULLIF(SUM(qty_received),0) AS v FROM fact_procurement WHERE received_date_key BETWEEN :d1 AND :d2',
 NULL,97,100,95,'["supplier"]','manager','daily',50),
(19,'PO_LEADTIME','Lead time PO','Rata-rata hari dari tanggal pesan hingga barang diterima.',3,'DSS','days','lower_better','avg','sql',
 'SELECT AVG(lead_time_days) AS v FROM fact_procurement WHERE received_date_key BETWEEN :d1 AND :d2',
 NULL,7,100,85,'["supplier"]','manager','daily',60),

(20,'TASK_ONTIME','Tugas selesai tepat waktu','Tugas OAS yang selesai sebelum tenggat.',4,'OAS','percent','higher_better','ratio','sql',
 'SELECT 100*SUM(tasks_completed_ontime)/NULLIF(SUM(tasks_completed),0) AS v FROM fact_ops_daily WHERE date_key BETWEEN :d1 AND :d2',
 NULL,90,100,85,NULL,'manager','daily',10),
(21,'TASK_OVERDUE','Tugas terlambat (terbuka)','Tugas belum selesai yang melewati tenggat pada akhir periode.',4,'OAS','count','lower_better','last','sql',
 'SELECT tasks_overdue_open AS v FROM fact_ops_daily WHERE date_key=(SELECT MAX(date_key) FROM fact_ops_daily WHERE date_key<=:d2)',
 NULL,3,100,70,NULL,'manager','daily',20),
(22,'APPROVAL_PENDING','Persetujuan tertunda','Dokumen menunggu persetujuan pada akhir periode.',4,'OAS','count','lower_better','last','sql',
 'SELECT approvals_pending AS v FROM fact_ops_daily WHERE date_key=(SELECT MAX(date_key) FROM fact_ops_daily WHERE date_key<=:d2)',
 NULL,3,100,70,NULL,'manager','daily',30),
(23,'KMS_PUBLISHED','Artikel pengetahuan terbit','Jumlah artikel KMS berstatus terbit (kumulatif).',4,'KMS','count','higher_better','last','sql',
 'SELECT articles_published_total AS v FROM fact_kms_daily WHERE date_key=(SELECT MAX(date_key) FROM fact_kms_daily WHERE date_key<=:d2)',
 NULL,15,100,80,NULL,'manager','daily',40),
(24,'KMS_GAP','Celah pengetahuan terbuka','Permintaan pengetahuan yang belum dipenuhi.',4,'KMS','count','lower_better','last','sql',
 'SELECT requests_open AS v FROM fact_kms_daily WHERE date_key=(SELECT MAX(date_key) FROM fact_kms_daily WHERE date_key<=:d2)',
 NULL,3,100,70,NULL,'manager','daily',50),
(25,'ES_HIGH_OPEN','Temuan pakar prioritas tinggi','Kesimpulan Expert System berseverity high/critical yang masih terbuka.',4,'ES','count','lower_better','last','sql',
 'SELECT SUM(open_count) AS v FROM fact_es_snapshot WHERE severity IN (''high'',''critical'') AND date_key=(SELECT MAX(date_key) FROM fact_es_snapshot WHERE date_key<=:d2)',
 NULL,5,100,70,'["domain"]','manager','hourly',60);

-- ---------- Sasaran strategis (contoh) ----------
REPLACE INTO `eis_objectives` (`id`,`code`,`perspective_id`,`title`,`description`,`owner_user_id`,`start_date`,`end_date`,`status`) VALUES
(1,'OBJ-FIN-01',1,'Capai target omzet bulanan dengan margin sehat','Omzet sesuai target tanpa mengorbankan margin kotor.',2,'2026-01-01','2026-12-31','active'),
(2,'OBJ-CUS-01',2,'Tingkatkan loyalitas dan kepuasan pelanggan','Perbanyak pembelian ulang, jaga rating, tekan retur.',2,'2026-01-01','2026-12-31','active'),
(3,'OBJ-INT-01',3,'Pemenuhan pesanan cepat dan rantai pasok andal','Pengiriman tepat waktu, stok tersedia, supplier tepercaya.',1,'2026-01-01','2026-12-31','active'),
(4,'OBJ-LRN-01',4,'Eksekusi tim dan budaya pengetahuan','Tugas selesai tepat waktu, celah pengetahuan tertutup, temuan pakar ditindaklanjuti.',1,'2026-01-01','2026-12-31','active');

REPLACE INTO `eis_objective_kpis` (`objective_id`,`kpi_id`,`weight_pct`) VALUES
(1,2,60),(1,4,40),
(2,10,40),(2,11,30),(2,12,30),
(3,14,40),(3,15,30),(3,17,30),
(4,20,40),(4,24,30),(4,25,30);

REPLACE INTO `eis_initiatives` (`id`,`objective_id`,`title`,`description`,`owner_user_id`,`status`,`progress_pct`,`start_date`,`due_date`) VALUES
(1,1,'Program promo bertahap untuk dead stock','Terapkan strategi promo bertahap (KMS: Strategi Promo untuk Dead Stock).',2,'in_progress',40,'2026-11-01','2026-12-31'),
(2,3,'Dua supplier aktif untuk produk laris','Pelajaran dari lonjakan permintaan hoodie (KMS).',1,'planned',0,'2026-12-01','2027-01-31'),
(3,4,'Tutup celah pengetahuan: prosedur paket hilang','Menindaklanjuti permintaan pengetahuan KMS.',3,'planned',0,'2026-12-01','2026-12-31');

-- ---------- Dashboard & widget ----------
REPLACE INTO `eis_dashboards` (`id`,`code`,`title`,`description`,`is_default`,`sort_order`) VALUES
(1,'EXEC','Ringkasan Eksekutif','Scorecard 4 perspektif, tren omzet, peringatan, dan ringkasan periode.',1,10),
(2,'SALES','Penjualan & Pelanggan','Omzet, margin, kategori, wilayah, dan perilaku pelanggan.',0,20),
(3,'OPS','Operasi & Rantai Pasok','Pemenuhan pesanan, persediaan, dan kinerja supplier.',0,30),
(4,'STRATEGY','Sasaran Strategis','Sasaran, KPI penopang, dan progres inisiatif.',0,40);

REPLACE INTO `eis_dashboard_roles` (`dashboard_id`,`role_name`) VALUES
(1,'admin'),(1,'manager'),(2,'admin'),(2,'manager'),(3,'admin'),(3,'manager'),(3,'staff'),(4,'admin'),(4,'manager');

REPLACE INTO `eis_dashboard_widgets` (`id`,`dashboard_id`,`widget_type`,`title`,`kpi_id`,`config`,`row_no`,`col_no`,`col_span`,`sort_order`) VALUES
(1,1,'kpi_card','Omzet bersih',1,'{"compare":"prev"}',1,1,3,10),
(2,1,'kpi_card','Pencapaian target',2,'{"gauge":true}',1,4,3,20),
(3,1,'kpi_card','Margin kotor',4,'{"compare":"prev"}',1,7,3,30),
(4,1,'kpi_card','Pesanan lunas',8,'{"compare":"prev"}',1,10,3,40),
(5,1,'trend_line','Omzet harian + rata-rata 7 hari',1,'{"view":"v_eis_daily_revenue","days":60}',2,1,8,50),
(6,1,'alert_list','Perlu perhatian',NULL,'{"limit":5}',2,9,4,60),
(7,1,'scorecard','Scorecard 4 perspektif',NULL,'{"view":"v_eis_scorecard"}',3,1,8,70),
(8,1,'briefing','Ringkasan periode',NULL,'{"period":"week"}',3,9,4,80),
(9,2,'trend_line','Omzet harian',1,'{"view":"v_eis_daily_revenue","days":90}',1,1,8,10),
(10,2,'bar','Margin per kategori',4,'{"view":"v_eis_category_monthly","x":"category_name","y":"gross_margin_pct"}',1,9,4,20),
(11,2,'donut','Metode pembayaran',1,'{"slice":"payment_method"}',2,1,4,30),
(12,2,'bar','Omzet per provinsi',1,'{"slice":"province"}',2,5,4,40),
(13,2,'kpi_card','Pembelian ulang',10,NULL,2,9,4,50),
(14,3,'kpi_card','Pengiriman <=48 jam',14,'{"gauge":true}',1,1,4,10),
(15,3,'kpi_card','Stok habis',15,NULL,1,5,4,20),
(16,3,'kpi_card','Cakupan stok',16,NULL,1,9,4,30),
(17,3,'bar','Ketepatan waktu per supplier',17,'{"slice":"supplier"}',2,1,6,40),
(18,3,'table','Tugas & persetujuan tertunda',21,'{"extra":[22]}',2,7,6,50),
(19,4,'scorecard','Sasaran & KPI penopang',NULL,'{"group":"objective"}',1,1,8,10),
(20,4,'initiative_list','Inisiatif berjalan',NULL,'{"status":["planned","in_progress","blocked"]}',1,9,4,20);

-- ---------- Registri ETL ----------
REPLACE INTO `eis_etl_jobs` (`id`,`job_code`,`description`,`source_module`,`target_table`,`load_type`,`run_order`,`schedule_cron`,`is_active`) VALUES
(1,'DIM_DATE','Kalender 2025-2028','SYSTEM','dim_date','full',10,NULL,1),
(2,'DIM_PRODUCT','Variasi + produk + merek + kategori + estimasi HPP','TPS','dim_product','incremental',20,'15 1 * * *',1),
(3,'DIM_GEOGRAPHY','Kota/provinsi dari alamat pesanan','TPS','dim_geography','incremental',21,'15 1 * * *',1),
(4,'DIM_CUSTOMER','Pelanggan + RFM + segmen','TPS','dim_customer','full',22,'20 1 * * *',1),
(5,'DIM_SUPPLIER','Supplier','DSS','dim_supplier','incremental',23,'15 1 * * *',1),
(6,'DIM_COURIER','Kurir dari pengiriman','TPS','dim_courier','incremental',25,'15 1 * * *',1),
(7,'FACT_ORDERS','Pesanan + SLA','TPS','fact_orders','incremental',30,'30 1 * * *',1),
(8,'FACT_SALES_ITEM','Item pesanan + HPP + laba kotor','TPS','fact_sales_item','incremental',31,'35 1 * * *',1),
(9,'FACT_INVENTORY_DAILY','Stok akhir hari dari mutasi stok','TPS','fact_inventory_daily','incremental',32,'40 1 * * *',1),
(10,'FACT_PROCUREMENT','Item PO supplier','DSS','fact_procurement','incremental',33,'40 1 * * *',1),
(11,'FACT_RETURNS','Retur & refund','TPS','fact_returns','incremental',34,'40 1 * * *',1),
(12,'FACT_REVIEWS','Ulasan produk terbit','TPS','fact_reviews','incremental',35,'40 1 * * *',1),
(13,'FACT_OPS_DAILY','Tugas & persetujuan OAS','OAS','fact_ops_daily','incremental',40,'45 1 * * *',1),
(14,'FACT_ES_SNAPSHOT','Foto temuan Expert System','ES','fact_es_snapshot','snapshot',41,'*/30 * * * *',1),
(15,'FACT_KMS_DAILY','Statistik KMS','KMS','fact_kms_daily','incremental',42,'45 1 * * *',1),
(16,'KPI_SNAPSHOT','Hitung semua KPI (hari, minggu, bulan, kuartal)','SYSTEM','eis_kpi_snapshots','incremental',80,'55 1 * * *',1),
(17,'ALERT_EVAL','Evaluasi pelanggaran KPI + gabung temuan pakar','SYSTEM','eis_alerts','incremental',90,'58 1 * * *',1),
(18,'BRIEFING','Susun ringkasan eksekutif','SYSTEM','eis_briefings','incremental',95,'0 2 * * *',1),
(19,'DQ_CHECK','Jalankan aturan kualitas data','SYSTEM','eis_dq_results','incremental',99,'5 2 * * *',1);

-- ---------- Aturan kualitas data ----------
-- check_sql: satu SELECT yang mengembalikan jumlah pelanggaran. Token {SRC}/{KMS} diganti nama database dari config oleh eis_dq_run().
REPLACE INTO `eis_dq_rules` (`id`,`rule_code`,`description`,`target_table`,`check_sql`,`tolerance`,`severity`) VALUES
(1,'DQ_REV_RECON','Omzet fakta = omzet view MIS di TPS (selisih rupiah)','fact_orders',
 'SELECT ABS(COALESCE((SELECT SUM(revenue) FROM {SRC}.v_mis_daily_sales),0)-COALESCE((SELECT SUM(net_revenue) FROM fact_orders WHERE is_revenue=1),0))',1,'critical'),
(2,'DQ_ORDER_COUNT','Jumlah pesanan fakta = jumlah pesanan di TPS','fact_orders',
 'SELECT ABS((SELECT COUNT(*) FROM {SRC}.orders)-(SELECT COUNT(*) FROM fact_orders))',0,'critical'),
(3,'DQ_ITEM_COUNT','Jumlah item fakta = jumlah item pesanan di TPS','fact_sales_item',
 'SELECT ABS((SELECT COUNT(*) FROM {SRC}.order_items)-(SELECT COUNT(*) FROM fact_sales_item))',0,'high'),
(4,'DQ_STOCK_RECON','Stok akhir fakta (hari terakhir) = stok saat ini di TPS','fact_inventory_daily',
 'SELECT COUNT(*) FROM fact_inventory_daily f JOIN dim_product p ON p.product_key=f.product_key JOIN {SRC}.product_variations v ON v.id=p.variation_id WHERE f.date_key=(SELECT MAX(date_key) FROM fact_inventory_daily) AND f.stock_end<>v.stock',0,'high'),
(5,'DQ_NEGATIVE_STOCK','Tidak ada stok akhir hari negatif','fact_inventory_daily',
 'SELECT COUNT(*) FROM fact_inventory_daily WHERE stock_end<0',0,'high'),
(6,'DQ_UNKNOWN_PRODUCT','Item penjualan tanpa dimensi produk','fact_sales_item',
 'SELECT COUNT(*) FROM fact_sales_item WHERE product_key=0',0,'warning'),
(7,'DQ_UNKNOWN_CUSTOMER','Pesanan tanpa dimensi pelanggan','fact_orders',
 'SELECT COUNT(*) FROM fact_orders WHERE customer_key=0',0,'warning'),
(8,'DQ_COST_COVERAGE','Variasi aktif tanpa estimasi HPP (margin tidak terhitung)','dim_product',
 'SELECT COUNT(*) FROM dim_product WHERE product_key>0 AND is_active=1 AND cost_basis=''none''',0,'warning'),
(9,'DQ_FRESHNESS','ETL sukses terakhir tidak lebih lama dari 26 jam (1 = basi)','eis_etl_runs',
 'SELECT CASE WHEN COALESCE((SELECT MAX(finished_at) FROM eis_etl_runs WHERE status=''success''),''1970-01-01'') < NOW() - INTERVAL 26 HOUR THEN 1 ELSE 0 END',0,'high');

SET FOREIGN_KEY_CHECKS = 1;
