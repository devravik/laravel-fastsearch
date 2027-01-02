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
final readonly class SocketEngine implements EngineInterface
{
    private int $searchTimeoutMs;

    private int $writeTimeoutMs;

    private int $maintenanceTimeoutMs;

    private int $jobPollMs;

    /**
     * @param  array{connect_ms?: int, search_ms?: int, write_ms?: int, maintenance_ms?: int, job_poll_ms?: int}  $timeouts
     */
    public function __construct(
        private SocketConnection $connection,
        array $timeouts = []
    ) {
        $this->searchTimeoutMs = max(1, (int) ($timeouts['search_ms'] ?? 100));
        $this->writeTimeoutMs = max(1, (int) ($timeouts['write_ms'] ?? 30000));
        $this->maintenanceTimeoutMs = max(1, (int) ($timeouts['maintenance_ms'] ?? 1800000));
        $this->jobPollMs = max(1, (int) ($timeouts['job_poll_ms'] ?? 10));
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
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];

        return [
            'status' => $response['status'] ?? 'ok',
            'code' => $response['code'] ?? 'OK',
            'protocol_version' => $response['protocol_version'] ?? null,
            'engine_version' => $response['engine_version'] ?? null,
            'package_release' => $data['package_release'] ?? null,
            'git_sha' => $data['git_sha'] ?? null,
            'blood_version' => $data['blood_version'] ?? null,
            'segment_format_version' => $data['segment_format_version'] ?? null,
            'data' => $data,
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
     * @param  array<int, array{field: string, direction: string}>  $sort
     * @param  array<int, string>  $facets
     * @return array{ids: array<int, string>, scores?: array<int, int>, hits?: array<int, array{id: string, document: array<string, mixed>|null}>, facets?: array<string, array<string, int>>, total_candidates: int, truncated: bool, generation?: int, latency_us?: int}
     */
    public function search(
        string $index,
        string $query,
        string $mode,
        array $fields,
        int $limit,
        array $filters = [],
        bool $includeStored = false,
        array $sort = [],
        int $offset = 0,
        bool $paginate = false,
        bool $rank = false,
        array $facets = [],
        string $countMode = 'exact',
        int $countLimit = 1000
    ): array {
        ProtocolFrame::validateIndexName($index);

        $payload = [
            'query' => $query,
            'mode' => $mode,
            'fields' => array_values($fields),
            'limit' => max(1, $limit),
        ];
        if ($filters !== []) {
            $payload['filter'] = $filters;
        }
        if ($includeStored) {
            $payload['include_stored'] = true;
        }
        if ($sort !== []) {
            $payload['sort'] = array_values($sort);
        }
        if ($offset > 0) {
            $payload['offset'] = $offset;
        }
        if ($paginate) {
            $payload['paginate'] = true;
        }
        if ($rank) {
            $payload['rank'] = true;
        }
        if ($facets !== []) {
            $payload['facets'] = array_values($facets);
        }
        if ($countMode !== 'exact') {
            $payload['count_mode'] = $countMode;
            $payload['count_limit'] = max(0, $countLimit);
        }
        $payload['timeout_ms'] = $this->searchTimeoutMs;

        $response = $this->request('search', $index, $payload);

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
            'count_mode' => is_string($data['count_mode'] ?? null) ? $data['count_mode'] : $countMode,
            'total_is_exact' => is_bool($data['total_is_exact'] ?? null) ? $data['total_is_exact'] : ($countMode === 'exact'),
            'has_more' => is_bool($data['has_more'] ?? null) ? $data['has_more'] : false,
            'truncated' => false,
        ];

        if ($rank && is_array($data['scores'] ?? null)) {
            $scores = [];
            foreach ($data['scores'] as $sc) {
                if (is_int($sc)) {
                    $scores[] = $sc;
                }
            }
            $result['scores'] = $scores;
        }

        if ($includeStored && is_array($data['hits'] ?? null)) {
            $hits = [];
            foreach ($data['hits'] as $hit) {
                if (is_array($hit) && (is_string($hit['id'] ?? null) || is_int($hit['id'] ?? null))) {
                    $hits[] = [
                        'id' => (string) $hit['id'],
                        'document' => is_array($hit['document'] ?? null) ? $hit['document'] : null,
                    ];
                }
            }
            $result['hits'] = $hits;
        }

        if ($facets !== [] && is_array($data['facets'] ?? null)) {
            $parsedFacets = [];
            foreach ($data['facets'] as $field => $buckets) {
                if (is_string($field) && is_array($buckets)) {
                    $parsedBuckets = [];
                    foreach ($buckets as $val => $cnt) {
                        if (is_int($cnt)) {
                            $parsedBuckets[(string) $val] = $cnt;
                        }
                    }
                    $parsedFacets[$field] = $parsedBuckets;
                }
            }
            $result['facets'] = $parsedFacets;
        }

        if (is_int($data['generation'] ?? null)) {
            $result['generation'] = $data['generation'];
        }

        if (is_int($data['latency_us'] ?? null)) {
            $result['latency_us'] = $data['latency_us'];
        }

        return $result;
    }

    /**
     * @param  array<int, array{id: string|int, fields: array<string, string>, filters?: array<string, int|float|bool|string|null>, sorts?: array<string, int|float|bool|string|null>, stored?: array<string, mixed>}>  $documents
     * @param  array<string, string>  $filterSchema
     * @param  array<string, string>  $sortSchema
     * @return array<string, mixed>
     */
    public function indexBatch(string $index, array $documents, array $filterSchema = [], array $sortSchema = []): array
    {
        ProtocolFrame::validateIndexName($index);

        $normalizedDocs = [];
        $inferredFilterSchema = $filterSchema;
        $inferredSortSchema = $sortSchema;
        foreach ($documents as $doc) {
            $doc['id'] = ProtocolFrame::normalizeDocumentId($doc['id']);
            if ($this->isFlatDocument($doc)) {
                [$doc, $docFilterTypes, $docSortTypes] = $this->normalizeFlatDocument($doc, $inferredFilterSchema, $inferredSortSchema);
                foreach ($docFilterTypes as $col => $ftype) {
                    if (! isset($inferredFilterSchema[$col])) {
                        $inferredFilterSchema[$col] = $ftype;
                    }
                }
                foreach ($docSortTypes as $col => $stype) {
                    if (! isset($inferredSortSchema[$col])) {
                        $inferredSortSchema[$col] = $stype;
                    }
                }
            }
            $normalizedDocs[] = $doc;
        }

        $payload = [
            'documents' => $normalizedDocs,
        ];
        if ($inferredFilterSchema !== []) {
            $payload['filter_schema'] = $inferredFilterSchema;
        }
        if ($inferredSortSchema !== []) {
            $payload['sort_schema'] = $inferredSortSchema;
        }

        return $this->extractData($this->request('index_batch', $index, $payload));
    }

    /**
     * Detect flat associative arrays (such as Eloquent toSearchableArray()) passed directly to indexBatch().
     *
     * @param  array<string, mixed>  $doc
     */
    private function isFlatDocument(array $doc): bool
    {
        if (array_key_exists('fields', $doc) && is_array($doc['fields'])) {
            return false;
        }
        foreach (['filters', 'sorts', 'stored'] as $reserved) {
            if (array_key_exists($reserved, $doc) && is_array($doc[$reserved])) {
                return false;
            }
        }

        foreach ($doc as $key => $_) {
            if ($key !== 'id') {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalize a flat document array into the canonical engine shape (fields, filters, sorts, stored).
     *
     * @param  array<string, mixed>  $doc
     * @param  array<string, string>  $existingFilterSchema
     * @param  array<string, string>  $existingSortSchema
     * @return array{0: array{id: string, fields: array<string, string>, filters?: array<string, int|float|bool|string|null>, sorts?: array<string, int|float|bool|string|null>, stored: array<string, mixed>}, 1: array<string, string>, 2: array<string, string>}
     */
    private function normalizeFlatDocument(array $doc, array $existingFilterSchema, array $existingSortSchema): array
    {
        $id = (string) $doc['id'];
        $fields = [];
        $filters = [];
        $sorts = [];
        $filterTypes = [];
        $sortTypes = [];

        foreach ($doc as $col => $val) {
            $colName = (string) $col;
            if ($val === null) {
                $fields[$colName] = '';
                $filters[$colName] = null;

                continue;
            }
            if (is_bool($val)) {
                $fields[$colName] = $val ? '1' : '0';
                $filters[$colName] = $val;
                $filterTypes[$colName] = $existingFilterSchema[$colName] ?? 'boolean';

                continue;
            }
            if (is_int($val)) {
                $fields[$colName] = (string) $val;
                $filters[$colName] = $val;
                $sorts[$colName] = $val;
                $filterTypes[$colName] = $existingFilterSchema[$colName] ?? 'integer';
                $sortTypes[$colName] = $existingSortSchema[$colName] ?? 'integer';

                continue;
            }
            if (is_float($val)) {
                $fields[$colName] = (string) $val;
                $filters[$colName] = $val;
                $sorts[$colName] = $val;
                $filterTypes[$colName] = $existingFilterSchema[$colName] ?? 'float';
                $sortTypes[$colName] = $existingSortSchema[$colName] ?? 'float';

                continue;
            }
            if (is_string($val)) {
                $fields[$colName] = $val;
                if (isset($existingFilterSchema[$colName])) {
                    $ftype = $existingFilterSchema[$colName];
                    if ($ftype === 'float' && is_numeric($val)) {
                        $filters[$colName] = (float) $val;
                    } elseif ($ftype === 'integer' && preg_match('/^-?\d+$/', $val) === 1) {
                        $filters[$colName] = (int) $val;
                    } else {
                        $filters[$colName] = $val;
                    }
                    $filterTypes[$colName] = $ftype;
                } elseif ($existingFilterSchema === [] && strlen($val) <= 64 && preg_match('/\s/', $val) !== 1) {
                    $inferred = preg_match('/^-?\d+\.\d+$/', $val) === 1 ? 'float' : 'string';
                    $filters[$colName] = $inferred === 'float' ? (float) $val : $val;
                    $filterTypes[$colName] = $inferred;
                    if ($inferred === 'float') {
                        $sorts[$colName] = (float) $val;
                        $sortTypes[$colName] = $existingSortSchema[$colName] ?? 'float';
                    }
                }
                if (isset($existingSortSchema[$colName]) && ! array_key_exists($colName, $sorts)) {
                    $stype = $existingSortSchema[$colName];
                    if ($stype === 'float' && is_numeric($val)) {
                        $sorts[$colName] = (float) $val;
                        $sortTypes[$colName] = 'float';
                    } elseif ($stype === 'integer' && preg_match('/^-?\d+$/', $val) === 1) {
                        $sorts[$colName] = (int) $val;
                        $sortTypes[$colName] = 'integer';
                    }
                }

                continue;
            }
            if (is_array($val)) {
                $fields[$colName] = implode(' ', array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $val));
            }
        }

        $canonical = [
            'id' => $id,
            'fields' => $fields,
            'stored' => $doc,
        ];
        if ($filters !== []) {
            $canonical['filters'] = $filters;
        }
        if ($sorts !== []) {
            $canonical['sorts'] = $sorts;
        }

        return [$canonical, $filterTypes, $sortTypes];
    }

    /**
     * @param  array<int, string|int>  $ids
     * @return array<string, mixed>
     */
    public function deleteBatch(string $index, array $ids): array
    {
        ProtocolFrame::validateIndexName($index);

        $normalizedIds = [];
        foreach ($ids as $id) {
            $normalizedIds[] = ProtocolFrame::normalizeDocumentId($id);
        }

        return $this->extractData($this->request('delete_batch', $index, [
            'ids' => $normalizedIds,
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
     * @return array{ids: array<int, string>, total: int}
     */
    public function listIds(string $index, int $offset = 0, int $limit = 1000): array
    {
        ProtocolFrame::validateIndexName($index);

        $data = $this->extractData($this->request('list_ids', $index, [
            'offset' => max(0, $offset),
            'limit' => max(1, $limit),
        ]));

        $ids = [];
        if (is_array($data['ids'] ?? null)) {
            foreach ($data['ids'] as $id) {
                if (is_string($id) || is_int($id)) {
                    $ids[] = (string) $id;
                }
            }
        }

        return [
            'ids' => $ids,
            'total' => is_int($data['total'] ?? null) ? $data['total'] : count($ids),
        ];
    }

    /**
     * @return array{job_id: string, status: string}
     */
    public function commitAsync(string $index): array
    {
        ProtocolFrame::validateIndexName($index);

        $data = $this->extractData($this->request('commit', $index, ['async' => true]));

        return [
            'job_id' => (string) ($data['job_id'] ?? ''),
            'status' => (string) ($data['status'] ?? 'queued'),
        ];
    }

    /**
     * @return array{job_id: string, status: string}
     */
    public function compactAsync(string $index): array
    {
        ProtocolFrame::validateIndexName($index);

        $data = $this->extractData($this->request('compact', $index, ['async' => true]));

        return [
            'job_id' => (string) ($data['job_id'] ?? ''),
            'status' => (string) ($data['status'] ?? 'queued'),
        ];
    }

    /**
     * @return array{job_id: string, index: string, op: string, status: string, generation: int, active_docs: int, elapsed_ms: int, error_code: string, error_message: string}
     */
    public function jobStatus(string $index, string $jobId): array
    {
        ProtocolFrame::validateIndexName($index);

        $data = $this->extractData($this->request('job_status', $index, ['job_id' => $jobId]));

        return [
            'job_id' => (string) ($data['job_id'] ?? $jobId),
            'index' => (string) ($data['index'] ?? $index),
            'op' => (string) ($data['op'] ?? ''),
            'status' => (string) ($data['status'] ?? ''),
            'generation' => (int) ($data['generation'] ?? 0),
            'active_docs' => (int) ($data['active_docs'] ?? 0),
            'elapsed_ms' => (int) ($data['elapsed_ms'] ?? 0),
            'error_code' => (string) ($data['error_code'] ?? ''),
            'error_message' => (string) ($data['error_message'] ?? ''),
        ];
    }

    /**
     * Submit an async commit and wait for confirmed generation publication.
     *
     * @return array<string, mixed>
     */
    public function commitAndConfirm(string $index): array
    {
        return $this->runConfirmedMaintenance($index, 'commit');
    }

    /**
     * Submit an async compaction and wait for confirmed generation publication.
     *
     * @return array<string, mixed>
     */
    public function compactAndConfirm(string $index): array
    {
        return $this->runConfirmedMaintenance($index, 'compact');
    }

    /**
     * @return array{job_id: string, index: string, op: string, status: string, generation: int, active_docs: int, elapsed_ms: int, error_code: string, error_message: string}
     */
    public function waitForJob(string $index, string $jobId, int $timeoutSeconds = 600, int $pollIntervalMs = 10): array
    {
        $deadline = microtime(true) + max(1, $timeoutSeconds);
        $maxSleepUs = max(1, $pollIntervalMs) * 1000;
        $sleepUs = min(1000, $maxSleepUs);

        while (true) {
            try {
                $status = $this->jobStatus($index, $jobId);
                if ($status['status'] === 'succeeded') {
                    return $status;
                }
                if ($status['status'] === 'failed') {
                    $msg = $status['error_message'] !== '' ? $status['error_message'] : 'Async FastSearch job failed.';
                    throw new FastSearchException(sprintf('%s (code: %s)', $msg, $status['error_code']));
                }
            } catch (EngineUnavailableException $e) {
                if (microtime(true) >= $deadline) {
                    throw $e;
                }
            }

            if (microtime(true) >= $deadline) {
                throw new EngineUnavailableException(sprintf('Timed out waiting for FastSearch job %s.', $jobId));
            }

            usleep($sleepUs);
            $sleepUs = min($maxSleepUs, $sleepUs * 2);
        }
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
     * @return array<int, string>
     */
    public function suggest(string $index, string $prefix, int $limit = 10): array
    {
        ProtocolFrame::validateIndexName($index);

        $data = $this->extractData($this->request('suggest', $index, [
            'prefix' => $prefix,
            'limit' => max(1, min(100, $limit)),
        ]));

        $rawTerms = $data['terms'] ?? null;
        if (! is_array($rawTerms)) {
            throw new ProtocolException('FastSearch suggest response missing terms array.');
        }

        $terms = [];
        foreach ($rawTerms as $term) {
            if (! is_string($term)) {
                throw new ProtocolException('FastSearch suggest response contained invalid term.');
            }
            $terms[] = $term;
        }

        return $terms;
    }

    /**
     * @param  array<int, string>  $fields
     * @return array{ids: array<int, string>, scores: array<int, int>, total_candidates: int, truncated: bool, diagnostics?: array<string, mixed>}
     */
    public function fuzzy(
        string $index,
        string $query,
        array $fields = [],
        int $maxDistance = 1,
        int $limit = 50
    ): array {
        ProtocolFrame::validateIndexName($index);

        $data = $this->extractData($this->request('fuzzy', $index, [
            'query' => $query,
            'fields' => array_values($fields),
            'max_distance' => max(0, min(2, $maxDistance)),
            'limit' => max(1, $limit),
        ]));

        if (($data['truncated'] ?? false) === true) {
            throw new CandidateLimitExceededException('FastSearch fuzzy candidate set exceeded configured limit.');
        }

        $rawIds = $data['ids'] ?? null;
        $rawScores = $data['scores'] ?? [];
        if (! is_array($rawIds) || ! is_array($rawScores)) {
            throw new ProtocolException('FastSearch fuzzy response missing ids or scores array.');
        }

        $ids = [];
        foreach ($rawIds as $id) {
            if (! is_string($id) && ! is_int($id)) {
                throw new ProtocolException('FastSearch fuzzy response contained invalid document ID.');
            }
            $ids[] = (string) $id;
        }

        $scores = [];
        foreach ($rawScores as $score) {
            if (! is_int($score)) {
                throw new ProtocolException('FastSearch fuzzy response contained invalid score.');
            }
            $scores[] = $score;
        }

        $result = [
            'ids' => $ids,
            'scores' => $scores,
            'total_candidates' => is_int($data['total_candidates'] ?? null) ? $data['total_candidates'] : count($ids),
            'truncated' => false,
        ];
        if (is_array($data['diagnostics'] ?? null)) {
            $result['diagnostics'] = $data['diagnostics'];
        }

        return $result;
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

        $timeoutMs = match ($op) {
            'index_batch', 'delete_batch' => $this->writeTimeoutMs,
            'commit', 'compact', 'drop_index' => $this->maintenanceTimeoutMs,
            default => $this->searchTimeoutMs,
        };

        $response = $this->connection->send($envelope, $timeoutMs);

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

            if ($code === 'TIMEOUT' || $code === 'DEADLINE_EXCEEDED') {
                throw new EngineUnavailableException($message);
            }

            if ($code === 'UNSUPPORTED_VERSION' || $code === 'BAD_REQUEST' || $code === 'UNKNOWN_OP') {
                throw new ProtocolException($message);
            }

            if (in_array($code, ['FIELD_NOT_FILTERABLE', 'FIELD_NOT_SORTABLE', 'FIELD_NOT_SEARCHABLE'], true)) {
                $settingKey = match ($code) {
                    'FIELD_NOT_FILTERABLE' => 'filterableAttributes',
                    'FIELD_NOT_SORTABLE' => 'sortableAttributes',
                    'FIELD_NOT_SEARCHABLE' => 'searchableAttributes',
                };
                $details = is_array($response['details'] ?? null) ? $response['details'] : [];
                $field = is_string($details['field'] ?? null) ? $details['field'] : '';
                $hint = $field !== ''
                    ? " Add '{$field}' to {$settingKey} in config/scout.php and reindex."
                    : " Add the field to {$settingKey} in config/scout.php and reindex.";

                throw new FastSearchException($message.$hint.' (code: '.$code.')');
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

    /**
     * @return array<string, mixed>
     */
    private function runConfirmedMaintenance(string $index, string $op): array
    {
        ProtocolFrame::validateIndexName($index);

        $previousGen = 0;
        try {
            $stats = $this->stats($index);
            $previousGen = is_int($stats['generation'] ?? null) ? $stats['generation'] : 0;
        } catch (FastSearchException) {
            $previousGen = 0;
        }

        $job = $op === 'compact' ? $this->compactAsync($index) : $this->commitAsync($index);
        $timeoutSeconds = max(1, intdiv($this->maintenanceTimeoutMs, 1000));

        try {
            $status = $this->waitForJob($index, $job['job_id'], $timeoutSeconds, $this->jobPollMs);
            if ($status['status'] !== 'succeeded') {
                $message = $status['error_message'] !== '' ? $status['error_message'] : "FastSearch {$op} job did not succeed.";
                throw new FastSearchException($message);
            }

            return $status;
        } catch (FastSearchException $e) {
            if (! str_contains($e->getMessage(), 'JOB_NOT_FOUND')) {
                throw $e;
            }

            $after = $this->stats($index);
            $afterGen = is_int($after['generation'] ?? null) ? $after['generation'] : 0;
            if ($afterGen > $previousGen) {
                return [
                    'status' => 'succeeded',
                    'generation' => $afterGen,
                    'active_docs' => is_int($after['active_docs'] ?? null) ? $after['active_docs'] : 0,
                    'recovered_from_manifest' => true,
                ];
            }

            throw new EngineUnavailableException("FastSearch {$op} job was lost before generation publication could be confirmed.", 0, $e);
        }
    }
}
