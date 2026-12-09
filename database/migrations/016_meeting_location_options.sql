-- 016: Lokasi Pertemuan sebagai pilihan master (jenis LOKASI di master_options; tanpa perubahan skema).
--
-- Lokasi pertemuan bulanan tersimpan sebagai TEKS di period_months.location (hasil impor Excel). Isi awal daftar pilihan dari
-- lokasi yang sudah ada supaya langsung muncul di dropdown jadwal pertemuan. Lokasi lebih dari 60 karakter dilewati
-- (batas nama pilihan); datanya tetap utuh di period_months.

INSERT INTO master_options (kind, name)
SELECT 'LOKASI', MIN(TRIM(location)) FROM period_months
WHERE location IS NOT NULL AND TRIM(location) <> '' AND CHAR_LENGTH(TRIM(location)) <= 60
GROUP BY TRIM(location);
