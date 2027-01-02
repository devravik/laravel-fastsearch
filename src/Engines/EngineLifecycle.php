<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Engines;

use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Exceptions\EngineUnavailableException;
use DevRavik\FastSearch\Exceptions\FastSearchException;

/**
 * Manages the local FastSearch daemon process, PID file, and socket hygiene.
 */
final class EngineLifecycle
{
    private string $binaryPath;

    private string $socketPath;

    private string $indexPath;

    private string $pidFile;

    private string $logFile;

    private int $timeoutMs;

    private int $memoryBudgetMb;

    private int $mergeFanIn;

    private int $maxTempMb;

    public function __construct(
        string $binaryPath,
        string $socketPath,
        string $indexPath,
        ?string $pidFile = null,
        ?string $logFile = null,
        int $timeoutMs = 100,
        int $memoryBudgetMb = 128,
        int $mergeFanIn = 16,
        int $maxTempMb = 0
    ) {
        $this->binaryPath = $binaryPath;
        $this->socketPath = $socketPath;
        $this->indexPath = $indexPath;
        $baseDir = dirname($socketPath);
        $this->pidFile = $pidFile ?? $baseDir.'/fastsearchd.pid';
        $this->logFile = $logFile ?? dirname($indexPath).'/logs/engine.log';
        $this->timeoutMs = max(1, $timeoutMs);
        $this->memoryBudgetMb = max(1, $memoryBudgetMb);
        $this->mergeFanIn = max(2, min(64, $mergeFanIn));
        $this->maxTempMb = max(0, $maxTempMb);
    }

    public function getBinaryPath(): string
    {
        return $this->binaryPath;
    }

    public function getSocketPath(): string
    {
        return $this->socketPath;
    }

    public function getPidFile(): string
    {
        return $this->pidFile;
    }

    public function getLogFile(): string
    {
        return $this->logFile;
    }

    public function isBinaryInstalled(): bool
    {
        return $this->binaryPath !== '' && is_file($this->binaryPath) && is_executable($this->binaryPath);
    }

    public function isRunning(): bool
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, $this->timeoutMs));

        return $engine->isAvailable();
    }

    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        $engine = new SocketEngine(new SocketConnection($this->socketPath, $this->timeoutMs));

        try {
            $ping = $engine->ping();
            $pid = $this->readPid();
            $exeInfo = $this->runningExecutableInfo($pid);

            return [
                'running' => true,
                'socket' => $this->socketPath,
                'binary_installed' => $this->isBinaryInstalled(),
                'protocol_version' => $ping['protocol_version'] ?? null,
                'engine_version' => $ping['engine_version'] ?? null,
                'package_release' => $ping['package_release'] ?? null,
                'git_sha' => $ping['git_sha'] ?? null,
                'blood_version' => $ping['blood_version'] ?? null,
                'segment_format_version' => $ping['segment_format_version'] ?? null,
                'pid' => $pid,
                'running_exe' => $exeInfo['exe'],
                'running_exe_deleted' => $exeInfo['deleted'],
            ];
        } catch (FastSearchException $e) {
            return [
                'running' => false,
                'socket' => $this->socketPath,
                'binary_installed' => $this->isBinaryInstalled(),
                'pid' => $this->readPid(),
                'error' => $e->getMessage(),
            ];
        }
    }

    public function removeStaleSocket(): bool
    {
        if (! file_exists($this->socketPath)) {
            return false;
        }

        if ($this->isRunning()) {
            return false;
        }

        return @unlink($this->socketPath);
    }

    public function ensureDirectories(): void
    {
        $dirs = [
            dirname($this->socketPath),
            $this->indexPath,
            dirname($this->pidFile),
            dirname($this->logFile),
        ];

        foreach ($dirs as $dir) {
            if (! is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
        }
    }

    public function start(): void
    {
        if ($this->isRunning()) {
            return;
        }

        if (! $this->isBinaryInstalled()) {
            throw new EngineUnavailableException('FastSearch native engine binary is not installed or not executable.');
        }

        $this->ensureDirectories();
        $this->removeStaleSocket();

        $command = sprintf(
            'nohup %s --socket %s --index-path %s --memory-budget-mb %d --merge-fan-in %d --max-temp-mb %d >> %s 2>&1 & echo $!',
            escapeshellarg($this->binaryPath),
            escapeshellarg($this->socketPath),
            escapeshellarg($this->indexPath),
            $this->memoryBudgetMb,
            $this->mergeFanIn,
            $this->maxTempMb,
            escapeshellarg($this->logFile)
        );

        $output = [];
        $exitCode = 0;
        exec($command, $output, $exitCode);

        if ($exitCode !== 0 || $output === []) {
            throw new EngineUnavailableException('Failed to start FastSearch native engine process.');
        }

        $pid = (int) trim((string) end($output));
        if ($pid > 0) {
            @file_put_contents($this->pidFile, (string) $pid, LOCK_EX);
            @chmod($this->pidFile, 0600);
        }
    }

    public function stop(int $waitMs = 3000): bool
    {
        $pid = $this->readPid();
        $stopped = false;

        if ($pid !== null && function_exists('posix_kill')) {
            $stopped = @posix_kill($pid, 15);
            if ($stopped) {
                $deadline = microtime(true) + (max(0, $waitMs) / 1000.0);
                while (microtime(true) < $deadline) {
                    if (! @posix_kill($pid, 0)) {
                        break;
                    }
                    usleep(25_000);
                }
                @unlink($this->pidFile);
            }
        }

        if (! $this->isRunning() && file_exists($this->socketPath)) {
            @unlink($this->socketPath);
        }

        return $stopped;
    }

    public function restart(int $waitMs = 3000): void
    {
        $this->stop($waitMs);
        $this->start();
    }

    /**
     * Inspect the running daemon's executable path on Linux to detect replaced-on-disk binaries.
     *
     * @return array{exe: ?string, deleted: bool}
     */
    public function runningExecutableInfo(?int $pid = null): array
    {
        $resolvedPid = $pid ?? $this->readPid();
        if ($resolvedPid === null || $resolvedPid <= 0) {
            return ['exe' => null, 'deleted' => false];
        }

        $procExe = "/proc/{$resolvedPid}/exe";
        if (! is_link($procExe)) {
            return ['exe' => null, 'deleted' => false];
        }

        $target = @readlink($procExe);
        if ($target === false) {
            return ['exe' => null, 'deleted' => false];
        }

        $deleted = str_ends_with($target, ' (deleted)');

        return [
            'exe' => $deleted ? substr($target, 0, -strlen(' (deleted)')) : $target,
            'deleted' => $deleted,
        ];
    }

    public function readPid(): ?int
    {
        if (! is_file($this->pidFile)) {
            return null;
        }

        $raw = @file_get_contents($this->pidFile);
        if (! is_string($raw)) {
            return null;
        }

        $pid = (int) trim($raw);

        return $pid > 0 ? $pid : null;
    }
}
