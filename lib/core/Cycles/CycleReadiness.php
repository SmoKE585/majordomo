<?php

namespace MajorDoMo\Core\Cycles;

/**
 * Готовность конкретного процесса main, а не оставшийся от прошлого запуска heartbeat.
 * 2026-11-11 — зависимые циклы ожидают завершения инициализации без расходования повторов.
 * 2026-12-23 — этапы инициализации main доступны странице ожидания.
 */
final class CycleReadiness
{
    public function __construct(private string $root) {}

    public function reset(): void
    {
        $path = $this->path();
        if (is_file($path) && !unlink($path)) throw new \RuntimeException('Не удалось сбросить готовность main');
    }

    public function markReady(): void
    {
        $this->write('ready', time());
    }

    public function markProgress(string $stage): void
    {
        $this->write($stage, 0);
    }

    private function write(string $stage, int $readyAt): void
    {
        $path = $this->path();
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Не удалось создать каталог состояния циклов');
        }
        $temporary = $path . '.' . getmypid() . '.tmp';
        try {
            if (file_put_contents($temporary, json_encode(array('pid' => getmypid(), 'stage' => $stage, 'ready_at' => $readyAt), JSON_THROW_ON_ERROR), LOCK_EX) === false
                || !chmod($temporary, 0666) || !rename($temporary, $path)) {
                throw new \RuntimeException('Не удалось записать готовность main');
            }
        } finally {
            if (is_file($temporary)) unlink($temporary);
        }
    }

    public function ready(int $pid): bool
    {
        return $this->stage($pid) === 'ready';
    }

    public function stage(int $pid): string
    {
        if ($pid < 1 || !is_file($this->path())) return '';
        $data = json_decode((string)@file_get_contents($this->path()), true);
        if (!is_array($data) || (int)($data['pid'] ?? 0) !== $pid) return '';
        if ((int)($data['ready_at'] ?? 0) > 0) return 'ready';
        $stage = (string)($data['stage'] ?? '');
        return $stage === 'ready' ? '' : $stage;
    }

    private function path(): string { return rtrim($this->root, '/\\') . '/cms/cycles/main.ready.json'; }
}
