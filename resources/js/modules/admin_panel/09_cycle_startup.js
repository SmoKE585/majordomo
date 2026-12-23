const stages = {
    loader: 'Загрузка ядра и подключение к базе данных',
    settings: 'Загрузка настроек и модулей',
    startup: 'Запуск служебных задач',
    timers: 'Подготовка таймеров',
    ready: 'Инициализация основного цикла завершена',
};

const cycleStates = {
    running: ['Работает', 'success'],
    starting: ['Запускается', 'info'],
    waiting: ['Ожидает запуска', 'neutral'],
    stopping: ['Перезапуск', 'warning'],
    stopped: ['Остановлен', 'neutral'],
    disabled: ['Отключён', 'neutral'],
    failed: ['Ошибка запуска', 'danger'],
};

async function loadStatus(url) {
    const controller = new AbortController();
    const timeout = window.setTimeout(() => controller.abort(), 8000);
    try {
        const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: controller.signal, headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error('Status unavailable');
        const payload = await response.json();
        if (!payload.ok) throw new Error('Status unavailable');
        return payload.data;
    } finally { window.clearTimeout(timeout); }
}

function setText(node, text) {
    if (node.textContent !== text) node.textContent = text;
}

function renderCycles(list, cycles) {
    const signature = JSON.stringify(cycles.map(({ name, status }) => [name, status]));
    if (list.dataset.signature === signature) return;
    list.dataset.signature = signature;
    list.replaceChildren();
    for (const cycle of cycles) {
        const row = document.createElement('div'); row.className = 'md-startup-cycle';
        const name = document.createElement('span'); name.textContent = cycle.name;
        const badge = document.createElement('span');
        const [label, tone] = cycleStates[cycle.status] || cycleStates.waiting;
        badge.className = `md-badge md-badge--${tone}`; badge.textContent = label;
        row.append(name, badge); list.append(row);
    }
}

function renderStartup(root, status) {
    const title = root.querySelector('[data-startup-description]');
    const main = root.querySelector('[data-startup-main]');
    const note = root.querySelector('[data-startup-note]');
    const progress = root.querySelector('[data-startup-progress]');
    const icon = root.querySelector('[data-startup-main-info] i');
    const failed = status.held || status.maintenance_failed || status.cycles.some((cycle) => cycle.status === 'failed');
    const mainStatus = status.cycles.find((cycle) => cycle.name === 'cycle_main')?.status;
    let description = 'Запускаем фоновые циклы…';
    if (status.maintenance_failed) description = 'Обновление прервано, требуется внимание администратора.';
    else if (status.maintenance) description = 'Обновление системы ещё выполняется.';
    else if (status.ready) description = 'Система готова. Открываем панель управления…';
    else if (status.restarting) description = 'Ожидаем перезапуск циклов…';
    else if (!status.supervisor_online) description = 'Ожидаем запуска супервизора циклов.';
    else if (!status.main_ready) description = 'Основной цикл ещё не готов.';

    setText(title, description);
    setText(main, status.main_ready ? 'Основной цикл готов' : mainStatus === 'failed' ? 'Основной цикл не запустился' : stages[status.main_stage] || 'Ожидание основного цикла');
    icon.className = status.main_ready ? 'ti ti-circle-check' : failed ? 'ti ti-alert-circle' : 'ti ti-loader-2';
    setText(root.querySelector('[data-startup-count]'), `${status.running} из ${status.expected}`);
    progress.setAttribute('aria-valuemax', String(Math.max(1, status.expected)));
    progress.setAttribute('aria-valuenow', String(status.running));
    progress.querySelector('.md-progress__bar').style.width = `${status.expected ? status.running / status.expected * 100 : 0}%`;
    renderCycles(root.querySelector('[data-startup-cycles]'), status.cycles);
    setText(note, failed || mainStatus === 'stopped' || mainStatus === 'disabled'
        ? 'Для диагностики можно перейти в админку сейчас.'
        : 'После завершения запуска панель откроется автоматически.');
}

function pollStartupPage(root) {
    const poll = async () => {
        try {
            const status = await loadStatus(root.dataset.statusUrl);
            renderStartup(root, status);
            if (status.ready) { window.location.replace(status.return_url); return; }
        } catch {
            setText(root.querySelector('[data-startup-description]'), 'Не удалось получить состояние. Повторяем подключение…');
        }
        window.setTimeout(poll, 2500);
    };
    poll();
}

function watchAdmin(body) {
    const poll = async () => {
        // Модуль обновления должен самостоятельно закончить загрузку и показать результат.
        if (document.visibilityState === 'visible' && !document.querySelector('[data-saverestore-update-modal].show, #marketUpdateModal.show')) {
            try {
                const status = await loadStatus(body.dataset.cycleStartupStatus);
                if (status.should_wait) { window.location.assign(body.dataset.cycleStartupUrl); return; }
            } catch { /* Временный сбой HTTP сам по себе не означает остановку цикла. */ }
        }
        window.setTimeout(poll, 7000);
    };
    poll();
}

function init() {
    const startup = document.querySelector('[data-md-cycle-startup]');
    if (startup) { pollStartupPage(startup); return; }
    const body = document.body;
    if (body?.dataset.cycleStartupStatus && !body.classList.contains('md-admin-print')) watchAdmin(body);
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
else init();
