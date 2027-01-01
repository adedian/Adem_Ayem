<?php
/** Saldo tunai dan rekening. Parameter: $canManage, $position (CashPositionService::summary), $rows, $pager, $token, $errors, $old */
use App\Core\View;

$row  = $position['row'];
$when = static fn (string $at): string => date_id(substr($at, 0, 10)) . ', ' . substr($at, 11, 5);
?>
<section class="card" aria-labelledby="posisi-title">
    <h2 class="card__title" id="posisi-title">Kas tersedia <?= e(money($position['book'])) ?></h2>
    <?php if ($row === null): ?>
        <p class="empty">Rincian tunai dan rekening belum pernah diisi.</p>
    <?php else: ?>
        <div class="stats">
            <div class="stat"><span class="stat__label">Saldo tunai</span><strong class="stat__value"><?= e(money((int) $row['cash_amount'])) ?></strong></div>
            <div class="stat"><span class="stat__label">Saldo rekening</span><strong class="stat__value"><?= e(money((int) $row['bank_amount'])) ?></strong></div>
        </div>
        <p class="cash-note">Diisi <?= e($when((string) $row['created_at'])) ?> oleh <?= e($row['author']) ?>. <?= View::include('partials/cash-position-status', ['s' => $position]) ?></p>
    <?php endif; ?>
</section>

<?php if ($canManage): ?>
<section class="card" aria-labelledby="isi-title">
    <h2 class="card__title" id="isi-title">Isi tunai dan rekening</h2>
    <p class="muted">Catatan posisi uang, bukan transaksi: Kas tersedia dan pembukuan tidak berubah.</p>
    <?php if (!empty($errors['_form'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['_form']) ?></div><?php endif; ?>
    <form class="form" method="post" action="<?= e(url('/posisi-kas')) ?>" data-cash-split data-book="<?= (int) $position['book'] ?>" novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="_form_id" value="<?= e($token) ?>">
        <?= View::include('partials/field', ['f' => ['name' => 'cash', 'label' => 'Saldo tunai (Rp)', 'value' => $old['cash'] ?? '', 'error' => $errors['cash'] ?? null, 'required' => true, 'money' => true, 'inputmode' => 'numeric', 'maxlength' => 15]]) ?>
        <?= View::include('partials/field', ['f' => ['name' => 'bank', 'label' => 'Saldo rekening (Rp)', 'value' => $old['bank'] ?? '', 'error' => $errors['bank'] ?? null, 'required' => true, 'money' => true, 'inputmode' => 'numeric', 'maxlength' => 15, 'hint' => 'Isi salah satu, yang lain terisi sisanya dan masih bisa diganti.']]) ?>
        <p class="cash-note" data-cash-total aria-live="polite" hidden></p>
        <?= View::include('partials/field', ['f' => ['name' => 'note', 'label' => 'Catatan (boleh kosong)', 'value' => $old['note'] ?? '', 'error' => $errors['note'] ?? null, 'maxlength' => 255]]) ?>
        <div class="actions">
            <button type="submit" class="btn btn--primary">Simpan</button>
            <a class="btn btn--secondary" href="<?= e(url('/')) ?>">Kembali ke dashboard</a>
        </div>
    </form>
</section>
<?php endif; ?>

<section class="card" aria-labelledby="riwayat-title">
    <h2 class="card__title" id="riwayat-title">Riwayat isian</h2>
    <?php if ($rows === []): ?>
        <p class="empty">Belum ada riwayat.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table table--stack">
                <thead><tr><th>Diisi</th><th>Oleh</th><th class="num">Tunai</th><th class="num">Rekening</th><th class="num">Jumlah</th><th class="num">Kas tersedia saat itu</th><th>Catatan</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <tr>
                        <td data-label="Diisi"><?= e($when((string) $r['created_at'])) ?></td>
                        <td data-label="Oleh"><?= e($r['author']) ?></td>
                        <td data-label="Tunai" class="num"><?= e(money((int) $r['cash_amount'])) ?></td>
                        <td data-label="Rekening" class="num"><?= e(money((int) $r['bank_amount'])) ?></td>
                        <td data-label="Jumlah" class="num"><?= e(money((int) $r['cash_amount'] + (int) $r['bank_amount'])) ?></td>
                        <td data-label="Kas tersedia saat itu" class="num"><?= e(money((int) $r['book_cash'])) ?></td>
                        <td data-label="Catatan"><?= e($r['note'] ?? '-') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= View::include('partials/pagination', ['pager' => $pager, 'basePath' => '/posisi-kas', 'query' => []]) ?>
    <?php endif; ?>
</section>
