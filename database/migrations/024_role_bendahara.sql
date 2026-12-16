-- 024: peran Bendahara (baca saja: melihat semua data dan laporan seperti Superadmin, tanpa hak mengubah apa pun).
-- Hanya MENAMBAH satu baris peran; akun dan peran yang ada tidak disentuh. Aman dijalankan berulang.
INSERT INTO roles (code, name)
SELECT 'BENDAHARA', 'Bendahara' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM roles WHERE code = 'BENDAHARA');
