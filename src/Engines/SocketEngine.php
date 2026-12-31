<?php

declare(strict_types=1);

namespace DevRavik\FastSearch\Engines;

use DevRavik\FastSearch\Connections\ProtocolFrame;
use DevRavik\FastSearch\Connections\SocketConnection;
use DevRavik\FastSearch\Contracts\EngineInterface;
use DevRavik\FastSearch\Exceptions\CandidateLimitExceededException;
use DevRavik\FastSearch\Exceptions\EngineUnavailableException;
use DevRavik\FastSearch\Exceptions\FastSearchException;
use DevRavik\FastSearch\Exceptions\ProtocolException;

/**
 * Local daemon engine client communicating over a Unix domain socket.
 */
final class SocketEngine implements EngineInterface
{
    private SocketConnection $connection;

    public function __construct(SocketConnection $connection)
    {
        $this->connection = $connection;
    }

    public function isAvailable(): bool
    {
        if (! $this->connection->isSocketPresent()) {
            return false;
        }

        try {
            $data = $this->ping();

            return ($data['protocol_version'] ?? null) === ProtocolFrame::VERSION;
        } catch (FastSearchException $e) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function ping(): array
    {
        $response = $this->request('ping', null, []);

        return [
            'status' => $response['status'] ?? 'ok',
            'code' => $response['code'] ?? 'OK',
            'protocol_version' => $response['protocol_version'] ?? null,
            'engine_version' => $response['engine_version'] ?? null,
            'data' => is_array($response['data'] ?? null) ? $response['data'] : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(?string $index = null): array
    {
        if ($index !== null) {
            ProtocolFrame::validateIndexName($index);
        }

        $response = $this->request('stats', $index, []);

        return $this->extractData($response);
    }

    /**
     * @param  array<int, string>  $fields
     * @param  array<string, mixed>  $filters
     * @return array{ids: array<int, string>, total_candidates: int, truncated: bool, generation?: int, latency_us?: int}
     */
    public function search(
        string $index,
        string $query,
        string $mode,
        array $fields,
        int $limit,
        array $filters = []
    ): array {
        ProtocolFrame::validateIndexName($index);

        $response = $this->request('search', $index, [
            'query' => $query,
            'mode' => $mode,
            'fields' => array_values($fields),
            'limit' => max(1, $limit),
            'filters' => $filters,
        ]);

        $data = $this->extractData($response);

        if (($data['truncated'] ?? false) === true) {
            throw new CandidateLimitExceededException('FastSearch candidate set exceeded configured limit.');
        }

        $rawIds = $data['ids'] ?? null;
        if (! is_array($rawIds)) {
            throw new ProtocolException('FastSearch search response missing ids array.');
        }

        $ids = [];
        foreach ($rawIds as $id) {
            if (! is_string($id) && ! is_int($id)) {
                throw new ProtocolException('FastSearch search response contained invalid document ID.');
            }
            $ids[] = (string) $id;
        }

        if (count($ids) > $limit) {
            throw new CandidateLimitExceededException('FastSearch returned more candidate IDs than configured limit.');
        }

        $result = [
            'ids' => $ids,
            'total_candidates' => is_int($data['total_candidates'] ?? null) ? $data['total_candidates'] : count($ids),
            'truncated' => false,
        ];

        if (is_int($data['generation'] ?? null)) {
            $result['generation'] = $data['generation'];
        }

        if (is_int($data['latency_us'] ?? null)) {
            $result['latency_us'] = $data['latency_us'];
        }

        return $result;
    }

    /**
     * @param  array<int, array{id: string, fields: array<string, string>}>  $documents
     * @return array<string, mixed>
     */
    public function indexBatch(string $index, array $documents): array
    {
        ProtocolFrame::validateIndexName($index);

        return $this->extractData($this->request('index_batch', $index, [
            'documents' => array_values($documents),
        ]));
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, mixed>
     */
    public function deleteBatch(string $index, array $ids): array
    {
        ProtocolFrame::validateIndexName($index);

        return $this->extractData($this->request('delete_batch', $index, [
            'ids' => array_values($ids),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    public function commit(string $index): array
    {
        ProtocolFrame::validateIndexName($index);

        return $this->extractData($this->request('commit', $index, []));
    }

    /**
     * @return array<string, mixed>
     */
    public function dropIndex(string $index): array
    {
        ProtocolFrame::validateIndexName($index);

        return $this->extractData($this->request('drop_index', $index, []));
    }

    /**
     * @return array<string, mixed>
     */
    public function compact(string $index): array
    {
        ProtocolFrame::validateIndexName($index);

        return $this->extractData($this->request('compact', $index, []));
    }

    /**
     * @return array<string, mixed>
     */
    public function verify(string $index): array
    {
        ProtocolFrame::validateIndexName($index);

        return $this->extractData($this->request('verify', $index, []));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function request(string $op, ?string $index, array $payload): array
    {
        $envelope = [
            'op' => $op,
            'payload' => $payload,
        ];

        if ($index !== null) {
            $envelope['index'] = $index;
        }

        $response = $this->connection->send($envelope);

        if (($response['protocol_version'] ?? null) !== ProtocolFrame::VERSION) {
            throw new ProtocolException('FastSearch engine returned unsupported protocol version.');
        }

        $status = $response['status'] ?? null;
        $code = is_string($response['code'] ?? null) ? $response['code'] : 'INTERNAL_ERROR';

        if ($status === 'error') {
            $message = is_string($response['message'] ?? null)
                ? $response['message']
                : 'FastSearch engine returned an error.';

            if ($code === 'CANDIDATE_LIMIT_EXCEEDED') {
                throw new CandidateLimitExceededException($message);
            }

            if ($code === 'TIMEOUT') {
                throw new EngineUnavailableException($message);
            }

            if ($code === 'UNSUPPORTED_VERSION' || $code === 'BAD_REQUEST' || $code === 'UNKNOWN_OP') {
                throw new ProtocolException($message);
            }

            throw new FastSearchException($message.' (code: '.$code.')');
        }

        if ($status !== 'ok') {
            throw new ProtocolException('Malformed FastSearch response status.');
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    private function extractData(array $response): array
    {
        $data = $response['data'] ?? [];
        if (! is_array($data)) {
            throw new ProtocolException('FastSearch response data must be an object.');
        }

        /** @var array<string, mixed> $data */
        return $data;
    }
}
