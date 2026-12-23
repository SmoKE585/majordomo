<?php
/*
* @version 0.2 (auto-set)
*/

if ($this->owner->name == 'panel') {
    $out['CONTROLPANEL'] = 1;
}
$table_name = 'users';
$rec = SQLSelectOne("SELECT * FROM $table_name WHERE ID='" . (int)$id . "'");
if (!is_array($rec)) $rec = array();
$rec += array('ID' => 0, 'PASSWORD' => '');
if ($this->mode == 'update') {
    $ok = 1;
    $rec['USERNAME'] = gr('username');
    if ($rec['USERNAME'] == '') {
        $out['ERR_USERNAME'] = 1;
        $ok = 0;
    }
    $rec['NAME'] = gr('name');
    if ($rec['NAME'] == '') {
        $out['ERR_NAME'] = 1;
        $ok = 0;
    }
    $rec['EMAIL'] = gr('email');
    $rec['MOBILE'] = gr('mobile');
    $rec['COLOR'] = gr('color');
    $rec['IS_ADMIN'] = (int)gr('is_admin');
    $rec['IS_DEFAULT'] = (int)gr('is_default');
    $newPassword = is_string($_POST['passwordnew'] ?? null) ? $_POST['passwordnew'] : '';
    $repeatPassword = is_string($_POST['passwordrepeat'] ?? null) ? $_POST['passwordrepeat'] : '';
    if ($newPassword !== '' && $newPassword === $repeatPassword) {
        try {
            $rec['PASSWORD'] = \MajorDoMo\Core\Users\Passwords::hash($newPassword);
        } catch (\InvalidArgumentException $error) {
            $out['ERR_PASSWORD'] = 1;
            $ok = 0;
        }
    } else if ($newPassword !== $repeatPassword) {
        $out['ERR_PASSWORD'] = 1;
        $ok = 0;
    } else if ($newPassword === '' && $repeatPassword === '' && !gr('use_password', 'int')) {
        $rec['PASSWORD'] = '';
    }
    $rec['LINKED_OBJECT'] = trim(gr('linked_object'));
    $rec['HOST'] = gr('host');

    if ($rec['IS_ADMIN'] && ($rec['PASSWORD'] === '' || $rec['PASSWORD'] === hash('sha512', ''))) {
        $out['ERR_ADMIN_PASSWORD'] = 1;
        $ok = 0;
    }

    global $avatar;
    global $avatar_name;
    if ($avatar != '') {
        if ($rec['AVATAR'] != '') {
            @unlink(ROOT . 'cms/avatars/' . $rec['AVATAR']);
        }
        $rec['AVATAR'] = $rec['ID'] . '_' . $avatar_name;
        copy($avatar, ROOT . 'cms/avatars/' . $rec['AVATAR']);
    }

    //UPDATING RECORD
    if ($ok) {

        if ($rec['ID']) {
            SQLUpdate($table_name, $rec); // update
        } else {
            $new_rec = 1;
            $rec['ID'] = SQLInsert($table_name, $rec); // adding new record
        }
        if ($rec['IS_DEFAULT']) {
            SQLExec("UPDATE users SET IS_DEFAULT=0 WHERE ID!=" . $rec['ID']);
        }
        $out['OK'] = 1;

        if (!$rec['LINKED_OBJECT']) {
            $user_title = getUserObjectByTitle($rec['ID'], 1);
            $rec['LINKED_OBJECT'] = $user_title;
            SQLUpdate($table_name, $rec); // update
        }


        $this->redirect("?");

    } else {
        $out['ERR'] = 1;
    }
}
if (is_array($rec)) {
    foreach ($rec as $k => $v) {
        if (!is_array($v)) {
            $rec[$k] = htmlspecialchars($v);
        }
    }
}

if ($rec['PASSWORD'] != '' && hash('sha512', '') == $rec['PASSWORD']) {
    $rec['PASSWORD'] = '';
}

outHash($rec, $out);
$out['PASSWORD_SET'] = ($rec['PASSWORD'] != '') ? 1 : 0;
// Password hashes are never rendered; the template only needs the state flag.
unset($out['PASSWORD']);

// Для сохранённого пользователя администратор может посмотреть и отозвать ключи.
$out['USER_PASSKEYS_HTML'] = '';
if ((int)$rec['ID'] > 0) {
    require_once(ROOT . 'lib/ui/MDJUI.php');
    $passkeySession = \MajorDoMo\Core\Core::session();
    $currentUser = $passkeySession->user();
    $canRegister = (int)($currentUser['id'] ?? 0) === (int)$rec['ID'] && $out['PASSWORD_SET'];
    $body = '<div class="md-ui-form-stack"><div data-passkey-list aria-live="polite">Загрузка…</div>';
    if ($canRegister) {
        $body .= MDJUI::input(array('id' => 'passkey-name', 'label' => 'Название нового ключа', 'attrs' => array('maxlength' => 190, 'placeholder' => 'Например, мой телефон')));
        $body .= MDJUI::button('Добавить ключ', array('type' => 'button', 'icon' => 'key', 'attrs' => array('data-passkey-register' => true)));
    }
    $body .= '<p data-passkey-status role="status" class="small mb-0"></p></div>';
    $out['USER_PASSKEYS_HTML'] = MDJUI::card(array('title' => 'Ключи доступа', 'icon' => 'key', 'heading_level' => 2,
        'attrs' => array('data-md-passkeys' => true, 'data-user' => (int)$rec['ID'], 'data-csrf' => $passkeySession->csrfToken(),
            'data-endpoints' => json_encode(\MajorDoMo\Core\Http\Routes::passkeyEndpoints(), JSON_THROW_ON_ERROR)),
    ), $body);
}

