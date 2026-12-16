<?php /** Penjelasan dan peringatan di formulir "Ubah transaksi tervalidasi" (Superadmin). Variabel: $warnings (array<string>). */ ?>
<div class="alert alert--warning" role="note">
    <strong>Transaksi ini sudah divalidasi dan sudah dihitung dalam saldo.</strong>
    Perubahan langsung memengaruhi saldo, pinjaman, simpanan, bunga, dan laporan. Status tetap <strong>Disetujui</strong>, riwayat validasi tidak berubah,
    dan isi sebelum dan sesudah, alasan, serta waktu perubahan tersimpan permanen. Bila hasilnya membuat saldo atau cicilan tidak wajar, perubahan ditolak dan tidak ada yang tersimpan.
    <?php foreach (($warnings ?? []) as $w): ?><br>• <?= e($w) ?><?php endforeach; ?>
</div>
