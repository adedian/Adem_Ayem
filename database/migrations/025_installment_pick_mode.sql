-- 025: pembayaran angsuran boleh memilih cicilan satu per satu.
-- Rincian pembayaran per cicilan sudah tersimpan di installment_payments (transaksi, cicilan, jumlah), jadi TIDAK ada tabel baru.
-- Satu kolom penanda ditambahkan: 1 = cicilannya dipilih sendiri oleh pencatat (diajukan apa adanya, ditolak bila ruangnya
-- berubah), 0 = dibagi otomatis cicilan tertua dulu (perilaku lama; semua transaksi yang sudah ada tetap 0).
-- Tidak ada data lama yang diubah.
ALTER TABLE transactions
    ADD COLUMN alloc_manual TINYINT(1) NOT NULL DEFAULT 0
        COMMENT '1 = cicilan dipilih manual saat mencatat angsuran; 0 = dibagi otomatis cicilan tertua dulu'
        AFTER description;
