<?php
if (!isset($startup, $session, $csrf) || !class_exists('MDJUI')) { http_response_code(404); exit; }
use MajorDoMo\Core\Http\Routes;
$theme = ($_COOKIE['theme'] ?? '') === 'dark' ? 'dark' : 'light';
?>
<!doctype html>
<html lang="ru" data-bs-theme="<?= $theme ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="md-csrf-token" content="<?= MDJUI::e($csrf) ?>">
    <title>Запуск системы — MajorDoMo</title>
    <link rel="icon" href="<?= MDJUI::e($rootUrl) ?>favicon.ico" sizes="any">
    <link rel="stylesheet" href="<?= MDJUI::e($rootUrl) ?>assets/admin/admin.css">
    <link rel="stylesheet" href="<?= MDJUI::e($rootUrl) ?>assets/auth/login.css">
</head>
<body class="md-admin-shell md-auth md-startup">
<main class="md-auth__main" data-md-cycle-startup data-status-url="<?= MDJUI::e(Routes::url('panel.startup.status')) ?>">
    <div class="md-auth__brand"><?= MDJUI::logo(array('root' => $rootUrl)) ?></div>
    <h1 class="md-auth__title">Запуск системы</h1>
    <p class="md-auth__subtitle" data-startup-description role="status">Проверяем готовность основного и фоновых циклов…</p>
    <?php ob_start(); ?>
    <div class="md-ui-form-stack">
        <div class="md-startup-progress">
            <div class="d-flex align-items-center justify-content-between gap-2">
                <strong>Циклы</strong>
                <span data-startup-count class="text-body-secondary small"><?= (int)$startup['running'] ?> из <?= (int)$startup['expected'] ?></span>
            </div>
            <?= MDJUI::progress($startup['running'], array('max' => max(1, $startup['expected']), 'tone' => 'success', 'attrs' => array('data-startup-progress' => true, 'aria-label' => 'Готовность циклов'))) ?>
        </div>
        <div class="md-startup-main" data-startup-main-info>
            <i class="ti ti-loader-2" aria-hidden="true"></i><span data-startup-main>Ожидание основного цикла</span>
        </div>
        <div class="md-startup-cycles" data-startup-cycles aria-label="Состояние циклов"></div>
        <p class="small text-body-secondary mb-0" data-startup-note>После завершения запуска панель откроется автоматически.</p>
        <form method="post" action="<?= MDJUI::e(Routes::url('panel.startup.continue')) ?>">
            <input type="hidden" name="_md_csrf" value="<?= MDJUI::e($csrf) ?>">
            <?= MDJUI::button('Перейти в админку сейчас', array('type' => 'submit', 'variant' => 'secondary', 'icon' => 'arrow-right', 'block' => true)) ?>
        </form>
    </div>
    <?php echo MDJUI::card(array(), ob_get_clean()); ?>
</main>
<script src="<?= MDJUI::e($rootUrl) ?>assets/admin/admin.js" defer></script>
</body>
</html>
