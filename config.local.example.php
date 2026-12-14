<?php
// Salin file ini menjadi config.local.php lalu sesuaikan dengan server Anda.
return [
    'db_host'     => 'localhost',
    'db_port'     => '3307',          // XAMPP default biasanya 3306; sesuaikan
    'db_name'     => 'db_neo_apparel',
    'db_kms_name' => 'db_neo_apparel_kms',
    'db_eis_name' => 'db_neo_apparel_eis',   // EIS: harus berada di server MySQL yang sama dengan dua database lain (ETL lintas database)
    'db_user'     => 'root',
    'db_pass'     => '',
    'timezone'    => 'Asia/Jakarta',
    'debug'       => false,
    // Foto ulasan: true = tampil setelah disetujui manager/admin (disarankan); false = langsung tampil.
    'review_photo_moderation' => true,
    'review_max_photos'       => 5,
    // Email notifikasi (opsional). Memakai fungsi mail() PHP, jadi server harus punya MTA/sendmail yang terkonfigurasi.
    'mail_enabled' => false,
    'mail_from'    => 'no-reply@toko-anda.test',
    'base_url'     => '',   // mis. https://toko-anda.test/neo
];
