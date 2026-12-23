<?php
if (!isset($session, $csrf) || !class_exists('MDJUI')) { http_response_code(404); exit; }
$theme = ($_COOKIE['theme'] ?? '') === 'dark' ? 'dark' : 'light';
?>
<!doctype html>
<html lang="ru" data-bs-theme="<?= $theme ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ключи доступа — MajorDoMo</title>
    <link rel="stylesheet" href="<?= MDJUI::e($rootUrl) ?>assets/admin/admin.css">
    <link rel="stylesheet" href="<?= MDJUI::e($rootUrl) ?>assets/auth/login.css">
</head>
<body class="md-admin-shell md-auth">
<main class="md-auth__main">
    <h1 class="md-auth__title">Ключи доступа</h1>
    <p class="md-auth__subtitle">Вход с лицом, отпечатком пальца или PIN устройства.</p>
    <?php ob_start(); ?>
    <section class="md-ui-form-stack" data-md-passkeys data-endpoints="<?= MDJUI::e(json_encode(\MajorDoMo\Core\Http\Routes::passkeyEndpoints(), JSON_THROW_ON_ERROR)) ?>" data-csrf="<?= MDJUI::e($csrf) ?>">
        <div data-passkey-list aria-live="polite">Загрузка…</div>
        <?= MDJUI::input(array('id' => 'passkey-name', 'label' => 'Название ключа', 'attrs' => array('maxlength' => 190, 'placeholder' => 'Например, мой телефон'))) ?>
        <?= MDJUI::button('Добавить ключ', array('type' => 'button', 'icon' => 'key', 'attrs' => array('data-passkey-register' => true))) ?>
        <p data-passkey-status role="status" class="small mb-0"></p>
        <a href="<?= MDJUI::e($rootUrl . 'panel/') ?>" class="md-btn md-btn--secondary">Вернуться в панель</a>
    </section>
    <?php echo MDJUI::card(array(), ob_get_clean()); ?>
</main>
<script src="<?= MDJUI::e($rootUrl) ?>assets/admin/admin.js" defer></script>
</body>
</html>
