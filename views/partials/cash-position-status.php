<?php
/** Keadaan rincian tunai/rekening dibanding pembukuan. Parameter: $s = CashPositionService::summary() dengan row terisi. */
$gap   = (int) $s['gap'];
$moved = (int) $s['moved'];
?>
<?php if ($gap === 0 && $moved === 0): ?><span class="badge badge--disetujui">Cocok dengan Kas tersedia</span><?php endif; ?>
<?php if ($gap !== 0): ?><span class="badge badge--ditolak">Selisih <?= e(money(abs($gap))) ?></span> <span>Tunai + rekening <?= $gap > 0 ? 'lebih besar' : 'lebih kecil' ?> dari Kas tersedia saat diisi.</span><?php endif; ?>
<?php if ($moved !== 0): ?><span class="badge badge--menunggu-validasi">Perlu diperbarui</span> <span>Kas berubah <?= $moved > 0 ? '+' : '−' ?><?= e(money(abs($moved))) ?> sejak diisi.</span><?php endif; ?>
