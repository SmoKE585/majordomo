<?php

namespace MajorDoMo\Core\Cycles;

use MajorDoMo\Core\Http\{Routes, Session};
use MajorDoMo\Core\Maintenance\MaintenanceMode;

/** Ожидание запуска админки. Ручной обход действует только до следующей готовности. */
final class CycleStartupPage
{
    public function __construct(private string $root) {}

    public function status(Session $session): array
    {
        $status = (new CycleStartupStatus($this->root))->snapshot();
        $maintenance = (new MaintenanceMode($this->root))->status();
        $status['maintenance'] = !empty($maintenance['active']);
        $status['maintenance_failed'] = !empty($maintenance['failed']);
        if ($status['ready'] || !$status['startup_pending']) $session->forget('cycle_startup_bypass');
        $status['should_wait'] = !$status['maintenance'] && $status['startup_pending'] && !$session->get('cycle_startup_bypass', false);
        $status['ready'] = $status['ready'] && !$status['maintenance'];
        $status['return_url'] = $this->returnUrl($session);
        return $status;
    }

    public function enforce(Session $session): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || isset($_GET['auth']) || isset($_GET['part_load'])
            || isset($_GET['ajax_panel']) || isset($_GET['ajax']) || isset($_GET['popup']) || isset($_GET['print'])
            || ($_GET['mode'] ?? '') === 'iframe' || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')
            || strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') return;
        if ($this->status($session)['should_wait']) {
            $session->forget('cycle_startup_return');
            header('Location: ' . Routes::url('panel.startup.index'), true, 302);
            exit;
        }
    }

    public function page(Session $session): never
    {
        $source = $_GET['after_update'] ?? '';
        if (in_array($source, array('system', 'modules'), true)) {
            $session->forget('cycle_startup_bypass');
            $session->set('cycle_startup_return', $source === 'system' ? 'panel.saverestore.index' : 'panel.market.index');
        }
        $csrf = $session->csrfToken();
        $rootUrl = Session::cookiePath();
        $startup = $this->status($session);
        header('Cache-Control: no-store');
        header('Content-Type: text/html; charset=utf-8');
        header('X-Frame-Options: DENY');
        require_once $this->root . '/lib/ui/MDJUI.php';
        require $this->root . '/templates/auth/startup.php';
        exit;
    }

    public function continue(Session $session): never
    {
        if (!$this->status($session)['ready']) $session->set('cycle_startup_bypass', true);
        $target = $this->returnUrl($session);
        $session->forget('cycle_startup_return');
        header('Location: ' . $target, true, 303);
        exit;
    }

    private function returnUrl(Session $session): string
    {
        $name = $session->get('cycle_startup_return', 'panel.index');
        return Routes::url(in_array($name, array('panel.saverestore.index', 'panel.market.index'), true) ? $name : 'panel.index');
    }
}
