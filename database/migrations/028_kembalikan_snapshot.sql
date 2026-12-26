-- 028: Superadmin boleh mengembalikan snapshot bagi hasil yang dibatalkan.
-- Sebelumnya catatan pembatalan (profit_share_snapshot_voids) dikunci total oleh trigger. Sekarang DELETE hanya lolos bila
-- koneksi yang sama sudah menyalakan penanda sesi @restore_snapshot = 1, yang hanya diset oleh ProfitReport::restoreSnapshot().
-- Jejak pembatalan (alasan, pelaku, waktu) tetap ada di audit_logs. UPDATE tetap ditolak sepenuhnya.
-- Hanya mengganti satu trigger: tidak ada data yang diubah atau dihapus.
--
-- Hosting gratis tidak punya trigger (lihat catatan 017), jadi tidak ada yang perlu dipasang di sana: aturannya dijaga aplikasi.

-- [LOKAL]
DROP TRIGGER IF EXISTS trg_snapshot_voids_bd;

-- @@

-- [LOKAL]
CREATE TRIGGER trg_snapshot_voids_bd BEFORE DELETE ON profit_share_snapshot_voids FOR EACH ROW
BEGIN
    IF COALESCE(@restore_snapshot, 0) <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Catatan pembatalan snapshot tidak boleh dihapus';
    END IF;
END
