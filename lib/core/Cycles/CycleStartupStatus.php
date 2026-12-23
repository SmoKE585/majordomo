<?php

namespace MajorDoMo\Core\Cycles;

/** Состояние запуска из снимка супервизора; не требует кэша циклов или WebSocket. */
final class CycleStartupStatus
{
    public function __construct(private string $root) { $this->root = rtrim($root, '/\\'); }

    public function snapshot(): array
    {
        $store = new CycleStateStore($this->root);
        $state = $store->snapshot();
        $heartbeat = (int)($state['supervisor_heartbeat'] ?? 0);
        $supervisor = (int)($state['supervisor_pid'] ?? 0);
        $now = time();
        $online = $heartbeat > 0 && $heartbeat <= $now + 5 && $now - $heartbeat < 30 && $this->processExists($supervisor);
        $runtime = $online ? ($state['runtime'] ?? array()) : array();
        $restarting = is_file($this->root . '/reboot') || !empty($runtime['updating']);
        $held = $store->isHeld();
        $readiness = new CycleReadiness($this->root);
        $rows = array(); $expected = 0; $running = 0; $mainReady = false; $mainStage = '';
        $names = (new CycleManager($this->root, $store))->names();
        $names = array_merge(array_intersect(array('cycle_main'), $names), array_diff($names, array('cycle_main')));
        foreach ($names as $name) {
            $entry = $state['cycles'][$name] ?? array();
            $desired = $entry['desired'] ?? CycleStateStore::RUNNING;
            $process = $runtime['cycles'][$name] ?? array();
            $pid = (int)($process['pid'] ?? 0);
            $alive = $this->processExists($pid);
            if ($name === 'cycle_main' && $alive) $mainStage = $readiness->stage($pid);
            $status = match (true) {
                $desired === CycleStateStore::DISABLED => 'disabled',
                $desired === CycleStateStore::STOPPED => 'stopped',
                $held || !empty($entry['failure']) => 'failed',
                $restarting || !empty($process['stopping']) => 'stopping',
                !$alive => 'waiting',
                empty($process['online']) || ($name === 'cycle_main' && $mainStage !== 'ready') => 'starting',
                default => 'running',
            };
            if ($desired === CycleStateStore::RUNNING) {
                $expected++;
                if ($status === 'running') $running++;
            }
            if ($name === 'cycle_main') $mainReady = $status === 'running';
            $rows[] = array('name' => $name, 'status' => $status, 'pid' => $alive ? $pid : null,
                'heartbeat_at' => $alive ? (int)($process['heartbeat_at'] ?? 0) : 0);
        }
        return array('supervisor_online' => $online, 'supervisor_pid' => $online ? $supervisor : null,
            'restarting' => $restarting, 'held' => $held, 'main_ready' => $mainReady, 'main_stage' => $mainStage,
            'startup_pending' => !$mainReady || !empty($runtime['startup_pending']),
            'ready' => $mainReady && $expected === $running, 'expected' => $expected, 'running' => $running,
            'cycles' => $rows, 'updated_at' => $heartbeat);
    }

    private function processExists(int $pid): bool
    {
        if ($pid < 1) return false;
        if (!function_exists('posix_kill')) return true;
        // EPERM означает, что процесс существует, но PHP-пул не может послать ему сигнал.
        return @posix_kill($pid, 0) || posix_get_last_error() === 1;
    }
}
