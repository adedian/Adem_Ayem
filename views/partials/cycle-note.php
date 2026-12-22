<?php /** Catatan siklus bulan setoran (tutup bulan) di formulir pencatatan. Variabel: $cycleNote (teks; kosong = tidak tampil). */ ?>
<?php if (!empty($cycleNote)): ?><div class="alert alert--info" role="note"><?= e($cycleNote) ?></div><?php endif; ?>
