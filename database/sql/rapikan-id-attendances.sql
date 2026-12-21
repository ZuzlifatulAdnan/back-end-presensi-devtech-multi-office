-- Menomori ulang attendances.id menjadi 1..N tanpa lubang.
--
-- Aman karena tidak ada tabel lain yang menunjuk ke attendances.id
-- (sudah dicek di information_schema.KEY_COLUMN_USAGE: nol referensi).
--
-- Urutan diambil menaik berdasarkan id lama, sehingga nomor baru selalu
-- lebih kecil dari nomor lama pada setiap langkah dan tidak pernah
-- bertabrakan dengan baris yang belum sempat diperbarui.
--
-- Jalankan SETELAH file presensi-susulan-2026.sql.

START TRANSACTION;

SET @baris := 0;

UPDATE `attendances`
SET `id` = (@baris := @baris + 1)
ORDER BY `id` ASC;

COMMIT;

-- Kembalikan penghitung auto increment tepat setelah id terakhir.
ALTER TABLE `attendances` AUTO_INCREMENT = 1;

-- Verifikasi: ketiganya harus menghasilkan angka yang sama, dan lubang = 0.
SELECT
    COUNT(*)                    AS jumlah_baris,
    MIN(id)                     AS id_terkecil,
    MAX(id)                     AS id_terbesar,
    MAX(id) - COUNT(*)          AS lubang
FROM `attendances`;
