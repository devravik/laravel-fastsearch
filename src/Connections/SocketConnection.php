<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Connections;

use DevRavik\FastSearch\Exceptions\EngineUnavailableException;
use DevRavik\FastSearch\Exceptions\ProtocolException;

/**
 * Unix domain socket client for the local FastSearch daemon.
 */
final class SocketConnection
{
    private string $socketPath;

    private int $timeoutMs;

    private int $connectTimeoutMs;

    private int $maxFrameBytes;

    /** @var resource|null */
    private $stream = null;

    private int $nextRequestId = 1;

    public function __construct(
        string $socketPath,
        int $timeoutMs = 100,
        int $maxFrameBytes = ProtocolFrame::MAX_FRAME_BYTES,
        int $connectTimeoutMs = 1000
    ) {
        $this->socketPath = $socketPath;
        $this->timeoutMs = max(1, $timeoutMs);
        $this->connectTimeoutMs = max(1, $connectTimeoutMs);
        $this->maxFrameBytes = min(max(1, $maxFrameBytes), ProtocolFrame::MAX_FRAME_BYTES);
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    public function getSocketPath(): string
    {
        return $this->socketPath;
    }

    public function isSocketPresent(): bool
    {
        return $this->socketPath !== '' && file_exists($this->socketPath);
    }

    public function connect(): void
    {
        if (is_resource($this->stream)) {
            return;
        }

        if ($this->socketPath === '' || ! file_exists($this->socketPath)) {
            throw new EngineUnavailableException('FastSearch Unix socket does not exist.');
        }

        $timeoutSeconds = $this->connectTimeoutMs / 1000.0;
        $errno = 0;
        $errstr = '';

        $stream = @stream_socket_client(
            'unix://'.$this->socketPath,
            $errno,
            $errstr,
            $timeoutSeconds
        );

        if (! is_resource($stream)) {
            throw new EngineUnavailableException('Unable to connect to FastSearch Unix socket.');
        }

        $seconds = intdiv($this->timeoutMs, 1000);
        $microseconds = ($this->timeoutMs % 1000) * 1000;
        stream_set_blocking($stream, true);
        stream_set_timeout($stream, $seconds, $microseconds);

        $this->stream = $stream;
    }

    public function disconnect(): void
    {
        if (is_resource($this->stream)) {
            @fclose($this->stream);
        }

        $this->stream = null;
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public function send(array $request, ?int $timeoutMsOverride = null): array
    {
        $this->connect();

        if ($timeoutMsOverride !== null && is_resource($this->stream)) {
            $effectiveMs = max(1, $timeoutMsOverride);
            stream_set_timeout($this->stream, intdiv($effectiveMs, 1000), ($effectiveMs % 1000) * 1000);
        }

        $requestId = $this->nextRequestId;
        $this->nextRequestId = ($this->nextRequestId >= 0x7FFFFFFF) ? 1 : $this->nextRequestId + 1;

        $frame = ProtocolFrame::encode($requestId, $request, $this->maxFrameBytes);

        try {
            $this->writeAll($frame);
            $headerBytes = $this->readExact(ProtocolFrame::HEADER_BYTES);
            $header = ProtocolFrame::decodeHeader($headerBytes, $this->maxFrameBytes);

            if ($header['request_id'] !== $requestId) {
                throw new ProtocolException('FastSearch response request ID mismatch.');
            }

            $payloadBytes = $this->readExact($header['length']);

            return ProtocolFrame::decodePayload($payloadBytes);
        } finally {
            // Release socket after each request so idle PHP workers never block peers (FS-033).
            $this->disconnect();
        }
    }

    private function writeAll(string $data): void
    {
        if (! is_resource($this->stream)) {
            throw new EngineUnavailableException('FastSearch socket is not connected.');
        }

        $total = strlen($data);
        $written = 0;

        while ($written < $total) {
            $chunk = @fwrite($this->stream, substr($data, $written));
            if ($chunk === false || $chunk === 0) {
                $meta = stream_get_meta_data($this->stream);
                if (! empty($meta['timed_out'])) {
                    throw new EngineUnavailableException('Timed out writing to FastSearch socket.');
                }

                throw new EngineUnavailableException('Failed writing to FastSearch socket.');
            }

            $written += $chunk;
        }
    }

    private function readExact(int $length): string
    {
        if (! is_resource($this->stream)) {
            throw new EngineUnavailableException('FastSearch socket is not connected.');
        }

        $buffer = '';
        $remaining = $length;

        while ($remaining > 0) {
            $chunk = @fread($this->stream, min($remaining, 65536));
            if ($chunk === false) {
                throw new EngineUnavailableException('Failed reading from FastSearch socket.');
            }

            if ($chunk === '') {
                $meta = stream_get_meta_data($this->stream);
                if (! empty($meta['timed_out'])) {
                    throw new EngineUnavailableException('Timed out reading from FastSearch socket.');
                }

                throw new EngineUnavailableException('FastSearch socket closed unexpectedly.');
            }

            $buffer .= $chunk;
            $remaining -= strlen($chunk);
        }

        return $buffer;
    }
}
