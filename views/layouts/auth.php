<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e(($title ?? '') !== '' ? $title . ' · ' . config('app.short') : config('app.name')) ?></title>
    <?= \App\Core\View::include('partials/head-icons', []) ?>
    <script src="<?= e(asset('js/splash.js')) ?>"></script>
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
    <script src="<?= e(asset('js/app.js')) ?>" defer></script>
</head>
<body class="auth-page">
<?= \App\Core\View::include('partials/splash', []) ?>
<?= $content ?>
</body>
</html>
