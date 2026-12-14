-- 018: Master Kode. Kode anggota (members.member_no, sudah ada), kode regu, dan kode ketua regu bisa diatur sendiri.
--
-- Hanya MENAMBAH dua kolom di team_leaders; tidak ada data yang diubah atau dihapus selain mengisi kode awal yang
-- belum ada (RG-nn / KR-nn menurut nomor regu). Kode anggota yang ada (AGT-001, ...) tidak disentuh.
ALTER TABLE team_leaders
    ADD COLUMN team_code   VARCHAR(12) NULL COMMENT 'Kode regu (diatur di Master Kode)' AFTER name,
    ADD COLUMN leader_code VARCHAR(12) NULL COMMENT 'Kode ketua regu (diatur di Master Kode)' AFTER team_code,
    ADD UNIQUE KEY uq_team_code (team_code),
    ADD UNIQUE KEY uq_leader_code (leader_code);

-- @@

UPDATE team_leaders SET team_code = CONCAT('RG-', LPAD(id, 2, '0')) WHERE team_code IS NULL;

-- @@

UPDATE team_leaders SET leader_code = CONCAT('KR-', LPAD(id, 2, '0')) WHERE leader_code IS NULL;
