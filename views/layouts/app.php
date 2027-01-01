<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="<?= e($viewport ?? 'width=device-width, initial-scale=1') ?>">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e(($title ?? '') !== '' ? $title . ' · ' . config('app.short') : config('app.name')) ?></title>
    <?= \App\Core\View::include('partials/head-icons', []) ?>
    <script src="<?= e(asset('js/splash.js')) ?>"></script>
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
    <?php /* app.js lebih dulu: ia mencatat HTML asli wilayah live sebelum grafik menggambar ke canvas */ ?>
    <script src="<?= e(asset('js/app.js')) ?>" defer></script>
    <script src="<?= e(asset('js/member-picker.js')) ?>" defer></script>
    <script src="<?= e(asset('js/revisi.js')) ?>" defer></script>
    <script src="<?= e(asset('js/money-input.js')) ?>" defer></script>
    <script src="<?= e(asset('js/cash-position.js')) ?>" defer></script>
    <script src="<?= e(asset('js/expense-lines.js')) ?>" defer></script>
    <script src="<?= e(asset('js/period-add.js')) ?>" defer></script>
    <?php foreach ((array) ($scripts ?? []) as $extraScript): ?>
        <script src="<?= e(asset($extraScript)) ?>" defer></script>
    <?php endforeach; ?>
    <?php if (!empty($charts)): ?>
        <script src="<?= e(asset('vendor/chart.umd.min.js')) ?>" defer></script>
        <script src="<?= e(asset('js/charts.js')) ?>" defer></script>
    <?php endif; ?>
</head>
<body<?= !empty($user) ? ' data-live-tick="' . e(url('/live/tick')) . '"' : '' ?>>
<?= \App\Core\View::include('partials/splash', []) ?>
<div class="app">
    <?= \App\Core\View::include('partials/sidebar', ['nav' => $nav, 'badges' => $badges ?? []]) ?>
    <div class="scrim" data-drawer-close></div>

    <div class="main">
        <header class="topbar">
            <button type="button" class="icon-btn topbar__menu" data-drawer-open aria-controls="sidebar" aria-label="Buka menu"><?= icon('menu') ?></button>
            <?php if (!empty($backLink)): ?>
                <a class="topbar__back" href="<?= e(url($backLink['path'])) ?>"<?= $backLink['parent'] ? '' : ' data-back' ?> aria-label="Kembali" title="Kembali"><?= icon('arrow-left', 18) ?><span>Kembali</span></a>
            <?php endif; ?>
            <h1 class="topbar__title"><?= e($title ?? '') ?></h1>
            <?php if (!empty($user)): $unreadN = (int) ($badges['notifikasi'] ?? 0); ?>
                <?php /* Penanda sambungan realtime + lonceng berisi daftar (seperti sistem Cashflow). Angka dan isi diperbarui oleh app.js. */ ?>
                <span class="live-dot is-off" data-live-dot role="status" title="Menyambung ke sinkronisasi data otomatis…"><i aria-hidden="true"></i><span class="live-dot__text">Realtime</span></span>
                <div class="bell" data-bell data-bell-feed="<?= e(url('/notifikasi/ringkas')) ?>">
                    <button type="button" class="icon-btn topbar__bell" data-bell-toggle aria-haspopup="true" aria-expanded="false" aria-controls="bell-panel" aria-label="Notifikasi" title="Notifikasi">
                        <?= icon('bell') ?>
                        <b class="bell__badge" data-badge="notifikasi" data-badge-new="Ada notifikasi atau pengingat baru." data-badge-href="<?= e(url('/notifikasi')) ?>"<?= $unreadN > 0 ? '' : ' hidden' ?>><bdi data-badge-n><?= (int) $unreadN ?></bdi><bdi class="sr-only"> notifikasi belum dibaca</bdi></b>
                    </button>
                    <div class="bell__panel" id="bell-panel" role="dialog" aria-label="Notifikasi" hidden>
                        <div class="bell__head"><strong>Notifikasi</strong><a data-bell-all href="<?= e(url('/notifikasi')) ?>">Lihat semua</a></div>
                        <ul class="bell__list" data-bell-list><li class="bell__empty">Memuat…</li></ul>
                    </div>
                </div>
            <?php endif; ?>
            <?php if (!empty($user)): ?>
                <div class="userchip">
                    <span class="userchip__avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string) $user['name'], 0, 1))) ?></span>
                    <span class="userchip__text">
                        <strong><?= e($user['name']) ?></strong>
                        <small><?= e($roleLabel) ?></small>
                    </span>
                </div>
                <form class="topbar__logout" method="post" action="<?= e(url('/logout')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="icon-btn" aria-label="Keluar" title="Keluar"><?= icon('logout') ?></button>
                </form>
            <?php endif; ?>
        </header>

        <main class="content<?= !empty($wide) ? ' content--wide' : '' ?>">
            <?= \App\Core\View::include('partials/flash', ['flash' => $flash ?? []]) ?>
            <?php if (($liveVersion ?? null) !== null): ?>
                <div data-live-region data-live-version="<?= (int) $liveVersion ?>" data-live-tick="<?= e(url('/live/tick')) ?>"><?= $content ?></div>
            <?php else: ?>
                <?= $content ?>
            <?php endif; ?>
        </main>
    </div>
</div>
<?php if (!empty($user)): $bar = \App\Services\Navigation::mobileBar($nav, $user); ?>
<?php /* Navigasi bawah khusus ponsel (CSS menyembunyikannya di layar lebar). "Lainnya" membuka laci berisi seluruh menu. */ ?>
<nav class="tabbar" aria-label="Menu cepat">
    <?php foreach ($bar as $b): ?>
        <a class="tabbar__item<?= $b['active'] ? ' is-active' : '' ?>" href="<?= e(url($b['path'])) ?>"<?= $b['active'] ? ' aria-current="page"' : '' ?>>
            <?= icon($b['icon'], 22) ?><span><?= e($b['label']) ?></span>
            <?php if (!empty($b['badge'])): $bc = (int) ($badges[$b['badge']] ?? 0); ?>
                <b class="tabbar__badge" data-badge="<?= e($b['badge']) ?>"<?= $bc > 0 ? '' : ' hidden' ?>><bdi data-badge-n><?= (int) $bc ?></bdi></b>
            <?php endif; ?>
        </a>
    <?php endforeach; ?>
    <button type="button" class="tabbar__item" data-drawer-open aria-controls="sidebar"><?= icon('more', 22) ?><span>Lainnya</span></button>
</nav>
<?php endif; ?>
</body>
</html>
