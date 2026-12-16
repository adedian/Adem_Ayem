<?php /** Jadwal pertemuan satu periode. Parameter: $period, $months, $locations (nilai => label, hanya yang aktif), $errors, $old. */
$open = $period['status'] === 'AKTIF';
$canEdit = $open && can('option.manage');   // Bendahara hanya melihat jadwal
$oldMeeting = is_array($old['meeting'] ?? null) ? $old['meeting'] : [];
?>
<section class="card">
    <div class="card__head">
        <h2 class="card__title"><?= e($period['name']) ?> <span class="badge badge--<?= $open ? 'disetujui' : 'draft' ?>"><?= $open ? 'Aktif' : 'Ditutup' ?></span></h2>
        <a class="btn btn--secondary" href="<?= e(url('/master/periode')) ?>">Semua periode</a>
    </div>
    <p class="muted">Jadwal pertemuan tiap bulan: tanggal (harus di bulan itu) dan lokasi dari master <a href="<?= e(url('/master/pilihan?jenis=LOKASI')) ?>">Lokasi Pertemuan</a>.
        Lokasi yang belum ada bisa ditambah langsung dari dropdown. Tanggal pertemuan dipakai sebagai tanggal kolom di lembar tabungan anggota; bila kosong dipakai tanggal 1 bulan itu.
        <?= $open ? '' : 'Periode ini sudah ditutup, jadi jadwalnya tidak bisa diubah.' ?></p>

    <?php if (!empty($errors['_form'])): ?><div class="alert alert--danger" role="alert"><?= e($errors['_form']) ?></div><?php endif; ?>

    <form class="form form--wide" method="post" action="<?= e(url('/master/periode/' . (int) $period['id'] . '/pertemuan')) ?>" novalidate>
        <?= csrf_field() ?>
        <?php foreach ($months as $m):
            $id    = (int) $m['id'];
            $label = month_label((string) $m['month_date']);
            $first = (string) $m['month_date'];
            $last  = date('Y-m-t', strtotime($first));
            $date  = (string) ($oldMeeting[$id]['date'] ?? ($m['meeting_date'] ?? ''));
            $loc   = (string) ($oldMeeting[$id]['location'] ?? ($m['location'] ?? ''));
            $opts  = ['' => 'Belum ditentukan'] + $locations;
            if ($loc !== '' && !isset($opts[$loc])) {
                $opts[$loc] = $loc;   // lokasi lama yang tidak (lagi) ada di master tetap tampil agar tidak hilang diam-diam
            }
        ?>
        <div class="form__row">
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => "meeting[$id][date]", 'label' => $label . ': tanggal pertemuan', 'type' => 'date', 'value' => $date, 'min' => $first, 'max' => $last,
                'error' => $errors["meeting_{$id}_date"] ?? null, 'disabled' => !$canEdit]]) ?>
            <?= \App\Core\View::include('partials/field', ['f' => ['name' => "meeting[$id][location]", 'label' => $label . ': lokasi', 'type' => 'select', 'options' => $opts, 'value' => $loc,
                'quick' => $canEdit ? ['url' => url('/api/pilihan'), 'label' => 'lokasi pertemuan', 'kind' => 'LOKASI', 'max' => 60] : null,
                'error' => $errors["meeting_{$id}_location"] ?? null, 'disabled' => !$canEdit]]) ?>
        </div>
        <?php endforeach; ?>
        <?php if ($canEdit): ?><div class="actions"><button type="submit" class="btn btn--primary">Simpan jadwal</button></div><?php endif; ?>
    </form>
</section>
