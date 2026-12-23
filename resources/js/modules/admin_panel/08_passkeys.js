import { Modal } from 'bootstrap';

const supported = window.isSecureContext && Boolean(window.PublicKeyCredential && navigator.credentials);

const decode = (value) => Uint8Array.from(atob(value.replace(/-/g, '+').replace(/_/g, '/')), (character) => character.charCodeAt(0));
const encode = (buffer) => btoa(Array.from(new Uint8Array(buffer), (byte) => String.fromCharCode(byte)).join('')).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

function prepareOptions(options) {
    options.challenge = decode(options.challenge);
    if (options.user) options.user.id = decode(options.user.id);
    for (const field of ['allowCredentials', 'excludeCredentials']) {
        if (options[field]) options[field].forEach((credential) => { credential.id = decode(credential.id); });
    }
    return options;
}

async function request(root, action, body = {}) {
    if (root.dataset.user && ['passkey-list', 'passkey-delete'].includes(action)) {
        body = { ...body, userId: Number(root.dataset.user) };
        action = action === 'passkey-list' ? 'passkey-admin-list' : 'passkey-admin-delete';
    }
    const response = await fetch(JSON.parse(root.dataset.endpoints)[action], {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': root.dataset.csrf },
        body: JSON.stringify(body),
    });
    const payload = await response.json();
    if (!response.ok || !payload.ok) throw new Error(payload.error?.message || 'Не удалось выполнить запрос.');
    return payload.data;
}

function message(error) {
    if (error.name === 'NotAllowedError' || error.name === 'AbortError') return 'Действие отменено или ключ недоступен.';
    if (error.name === 'InvalidStateError') return 'Ключ для этой учётной записи уже сохранён на устройстве.';
    return error.message;
}

async function run(button, status, action) {
    button.disabled = true;
    status.textContent = '';
    try { await action(); }
    catch (error) { status.textContent = message(error); }
    finally { button.disabled = false; }
}

function renderKeys(root, keys) {
    const list = root.querySelector('[data-passkey-list]');
    list.replaceChildren();
    if (!keys.length) { list.textContent = 'Ключей доступа пока нет.'; return; }
    for (const key of keys) {
        const row = document.createElement('div');
        row.className = 'd-flex align-items-center justify-content-between gap-2 py-2 border-bottom';
        const info = document.createElement('div');
        const name = document.createElement('strong'); name.textContent = key.name;
        const detail = document.createElement('div'); detail.className = 'small text-body-secondary';
        detail.textContent = `Создан ${new Date(key.created_at * 1000).toLocaleDateString('ru-RU')}`;
        if (!key.active) detail.textContent += ' · Ключ отозван';
        if (key.last_used_at) detail.textContent += ` · Вход ${new Date(key.last_used_at * 1000).toLocaleDateString('ru-RU')}`;
        info.append(name, detail);
        const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'md-btn md-btn--danger md-btn--sm'; remove.textContent = 'Удалить';
        remove.addEventListener('click', () => {
            if (!window.confirm(`Удалить ключ «${key.name}»?`)) return;
            run(remove, root.querySelector('[data-passkey-status]'), async () => renderKeys(root, (await request(root, 'passkey-delete', { id: key.id })).keys));
        });
        row.append(info, remove); list.append(row);
    }
}

const login = document.querySelector('[data-md-passkey-login]');
if (login && supported) {
    login.hidden = false;
    const button = login.querySelector('[data-passkey-sign-in]');
    button.addEventListener('click', () => run(button, login.querySelector('[data-passkey-status]'), async () => {
        const options = await request(login, 'passkey-login-options', { origin: window.location.origin });
        const credential = await navigator.credentials.get({ publicKey: prepareOptions(options.publicKey) });
        const result = await request(login, 'passkey-login', {
            credentialId: encode(credential.rawId), clientDataJSON: encode(credential.response.clientDataJSON),
            authenticatorData: encode(credential.response.authenticatorData), signature: encode(credential.response.signature),
            userHandle: encode(credential.response.userHandle),
        });
        window.location.assign(result.redirect);
    }));
}

const mountedManagers = new WeakSet();

function mountManager(manager) {
    if (mountedManagers.has(manager)) return;
    mountedManagers.add(manager);
    const status = manager.querySelector('[data-passkey-status]');
    const button = manager.querySelector('[data-passkey-register]');
    request(manager, 'passkey-list').then(({ keys }) => renderKeys(manager, keys)).catch((error) => {
        manager.querySelector('[data-passkey-list]').textContent = 'Не удалось загрузить ключи.';
        status.textContent = message(error);
    });
    if (!button) return;
    button.disabled = !supported;
    if (!supported) status.textContent = 'Создание ключей недоступно в этом браузере.';
    button.addEventListener('click', () => run(button, status, async () => {
        const options = await request(manager, 'passkey-register-options', { origin: window.location.origin });
        const credential = await navigator.credentials.create({ publicKey: prepareOptions(options.publicKey) });
        const result = await request(manager, 'passkey-register', {
            credentialId: encode(credential.rawId), clientDataJSON: encode(credential.response.clientDataJSON),
            attestationObject: encode(credential.response.attestationObject), name: manager.querySelector('#passkey-name').value.trim(),
        });
        renderKeys(manager, result.keys);
        manager.querySelector('#passkey-name').value = '';
        status.textContent = 'Ключ добавлен.';
    }));
}

function mountManagers() {
    document.querySelectorAll('[data-md-passkeys]').forEach(mountManager);
}

mountManagers();
window.MDJAdminPanel?.addBootTask('passkey-managers', mountManagers);
document.addEventListener('md:part-load', mountManagers);
document.addEventListener('md:drawer-opened', mountManagers);

const offer = document.querySelector('[data-md-passkey-offer]');
if (offer && supported) {
    PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable?.().then(async (available) => {
        if (!available) return;
        const { keys } = await request(offer, 'passkey-list');
        if (!keys.some((key) => key.active)) Modal.getOrCreateInstance(offer).show();
    }).catch(() => { /* Обычный вход уже состоялся. */ });
}
