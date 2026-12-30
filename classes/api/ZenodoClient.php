<?php

/**
 * @file plugins/generic/psgZenodo/classes/api/ZenodoClient.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Client for the InvenioRDM records API of Zenodo. It knows the protocol and nothing about OJS.
 */

namespace APP\plugins\generic\psgZenodo\classes\api;

use APP\plugins\generic\psgZenodo\classes\security\Redactor;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

class ZenodoClient
{
    /**
     * InvenioRDM's own format. With application/json alone, Zenodo describes a record as its old API did,
     * without "pids" and "parent". Not every endpoint has the first one, so both are named.
     */
    private const ACCEPT = 'application/vnd.inveniordm.v1+json, application/json;q=0.9';
    private const OWN_RECORDS = 'user/records';
    private const TIMEOUT = 45;
    private const CONNECT_TIMEOUT = 10;
    private const UPLOAD_TIMEOUT = 600;
    /** Answers larger than this are not a record */
    private const MAX_BODY = 20_000_000;

    /** @var ?Closure(string $method, string $path, ?int $status): void */
    private ?Closure $observer = null;

    /** @var ?Closure(string[] $ids): void */
    private ?Closure $rorFallbackObserver = null;

    /** @var ?Closure(string $method, string $path): void */
    private ?Closure $writeGuard = null;

    public function __construct(
        private readonly ClientInterface $http,
        public readonly Environment $environment,
        #[\SensitiveParameter] private readonly ?string $token
    ) {
    }

    /**
     * Be told of every call, for the record's history.
     *
     * @param ?callable(string $method, string $path, ?int $status): void $observer
     */
    public function observe(?callable $observer): void
    {
        $this->observer = $observer ? $observer(...) : null;
    }

    /** @param ?callable(string[] $ids): void $observer */
    public function observeRorFallback(?callable $observer): void
    {
        $this->rorFallbackObserver = $observer ? $observer(...) : null;
    }

    /** @param callable(string $method, string $path): void $guard */
    public function guardWrites(callable $guard): void
    {
        $this->writeGuard = $guard(...);
    }

    //
    // Drafts
    //

    /**
     * Create a draft. Zenodo saves a draft whose metadata is incomplete, and lists what is wrong under "errors".
     */
    public function createDraft(array $record): array
    {
        return $this->writeMetadata('POST', 'records', $record);
    }

    public function getDraft(string $id): array
    {
        return $this->json('GET', $this->recordPath($id, '/draft'));
    }

    public function updateDraft(string $id, array $record): array
    {
        return $this->writeMetadata('PUT', $this->recordPath($id, '/draft'), $record);
    }

    /**
     * Zenodo may reject a ROR absent from its own vocabulary. Retry only after a definite 400,
     * with the named institution in the original request. Bound the number of writes even when
     * Zenodo reports unknown IDs one at a time.
     */
    private function writeMetadata(string $method, string $path, array $record): array
    {
        $remaining = 5;
        while (true) {
            try {
                return $this->json($method, $path, $record);
            } catch (ApiException $exception) {
                if ($remaining-- <= 0 || !($ids = RorFallback::apply($record, $exception))) {
                    throw $exception;
                }
                if ($this->rorFallbackObserver) {
                    ($this->rorFallbackObserver)($ids);
                }
            }
        }
    }

    /**
     * Delete an unpublished draft. There is deliberately no method that deletes a published record.
     */
    public function deleteDraft(string $id): void
    {
        $this->json('DELETE', $this->recordPath($id, '/draft'));
    }

    /**
     * Reserve a DOI for a draft. It is registered only when the record is published.
     */
    public function reserveDoi(string $id): array
    {
        return $this->json('POST', $this->recordPath($id, '/draft/pids/doi'));
    }

    /**
     * Publish a draft. This registers the DOI and can not be undone.
     */
    public function publish(string $id): array
    {
        return $this->json('POST', $this->recordPath($id, '/draft/actions/publish'));
    }

    //
    // Published records
    //

    public function getRecord(string $id): array
    {
        return $this->json('GET', $this->recordPath($id));
    }

    /**
     * Open a published record for editing. Returns the open draft when there already is one.
     */
    public function editRecord(string $id): array
    {
        return $this->json('POST', $this->recordPath($id, '/draft'));
    }

    /**
     * Start a new version. Returns the draft of the next version when there already is one.
     */
    public function newVersion(string $id): array
    {
        return $this->json('POST', $this->recordPath($id, '/versions'));
    }

    public function listVersions(string $id): array
    {
        return $this->json('GET', $this->recordPath($id, '/versions'))['hits']['hits'] ?? [];
    }

    public function listRecordFiles(string $id): array
    {
        return $this->json('GET', $this->recordPath($id, '/files'))['entries'] ?? [];
    }

    /**
     * Search published records.
     */
    public function searchRecords(string $query, int $size = 10): array
    {
        return $this->json('GET', 'records', query: ['q' => $query, 'size' => $size, 'allversions' => 'true'])['hits']['hits'] ?? [];
    }

    /**
     * Search the account's own records, drafts included.
     */
    public function searchOwnRecords(string $query, int $size = 10): array
    {
        return $this->json('GET', self::OWN_RECORDS, query: ['q' => $query, 'size' => $size, 'allversions' => 'true'])['hits']['hits'] ?? [];
    }

    /**
     * A read that only a valid token can do.
     */
    public function checkToken(): void
    {
        $this->json('GET', self::OWN_RECORDS, query: ['size' => 1]);
    }

    //
    // Files of a draft
    //

    public function listDraftFiles(string $id): array
    {
        return $this->json('GET', $this->recordPath($id, '/draft/files'))['entries'] ?? [];
    }

    public function deleteDraftFile(string $id, string $key): void
    {
        $this->json('DELETE', $this->filePath($id, $key));
    }

    /**
     * Upload a file in the three steps of the API: announce, send, commit.
     *
     * @param resource $stream
     *
     * @return array The file entry, with its checksum and size
     */
    public function uploadFile(string $id, string $key, $stream, int $size): array
    {
        $this->json('POST', $this->recordPath($id, '/draft/files'), [['key' => $key]]);
        $this->send('PUT', $this->filePath($id, $key, '/content'), [
            'headers' => ['Content-Type' => 'application/octet-stream', 'Content-Length' => (string) $size],
            'body' => $stream,
            'timeout' => self::UPLOAD_TIMEOUT,
        ]);
        return $this->json('POST', $this->filePath($id, $key, '/commit'));
    }

    //
    // Communities
    //

    public function getCommunity(string $slugOrId): array
    {
        return $this->json('GET', 'communities/' . rawurlencode($slugOrId));
    }

    /**
     * Ask for a published record to be included in communities.
     */
    public function addToCommunity(string $id, string $communityId): array
    {
        return $this->json('POST', $this->recordPath($id, '/communities'), [
            'communities' => [['id' => $communityId]],
        ]);
    }

    /**
     * The newest requests about a record, such as those to include it in a community.
     *
     * @return array[]
     */
    public function listRecordRequests(string $id): array
    {
        return $this->json('GET', $this->recordPath($id, '/requests'), query: ['size' => 50, 'sort' => 'newest'])['hits']['hits'] ?? [];
    }

    public function getRequest(string $requestId): array
    {
        return $this->json('GET', 'requests/' . $this->id($requestId));
    }

    //
    // Requests
    //

    private function recordPath(string $id, string $suffix = ''): string
    {
        return 'records/' . $this->id($id) . $suffix;
    }

    private function filePath(string $id, string $key, string $suffix = ''): string
    {
        return $this->recordPath($id, '/draft/files/') . rawurlencode($key) . $suffix;
    }

    /**
     * Ids come from Zenodo and end up in paths, so anything that is not one is refused.
     */
    private function id(string $id): string
    {
        if (!preg_match('/^[A-Za-z0-9-]{1,64}$/', $id)) {
            throw new ApiException(ErrorKind::Invalid, 'Not a Zenodo id: ' . Redactor::clean($id, 80));
        }
        return $id;
    }

    /**
     * Send a request and decode the answer.
     */
    private function json(string $method, string $path, ?array $body = null, array $query = []): array
    {
        $options = [];
        if ($body !== null) {
            $options['json'] = $body;
        }
        if ($query) {
            $options['query'] = $query;
        }
        $response = $this->send($method, $path, $options);
        if ($response->getStatusCode() === 204) {
            return [];
        }

        $content = $response->getBody()->read(self::MAX_BODY);
        while (!$response->getBody()->eof() && strlen($content) < self::MAX_BODY) {
            $content .= $response->getBody()->read(self::MAX_BODY - strlen($content));
        }
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            // A proxy's or maintenance page with status 200. A write may still have gone through.
            throw new ApiException(
                ErrorKind::Transient,
                'Zenodo answered with something that is not JSON',
                $response->getStatusCode(),
                outcomeUnknown: $method !== 'GET'
            );
        }
        return $decoded;
    }

    private function send(string $method, string $path, array $options = []): ResponseInterface
    {
        if ($method !== 'GET' && $this->writeGuard) {
            ($this->writeGuard)($method, $path);
        }
        $options += [
            'timeout' => self::TIMEOUT,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            // The token must never follow a redirect to another host
            'allow_redirects' => false,
            'http_errors' => false,
        ];
        $options['headers'] = ($options['headers'] ?? []) + ['Accept' => self::ACCEPT];
        if ($this->token) {
            $options['headers']['Authorization'] = 'Bearer ' . $this->token;
        }

        try {
            $response = $this->http->request($method, $this->environment->apiBase() . $path, $options);
        } catch (GuzzleException $exception) {
            $this->report($method, $path, null);
            throw new ApiException(
                ErrorKind::Transient,
                'No answer from Zenodo: ' . $this->clean($exception->getMessage()),
                // When the connection was never made, nothing can have happened on the other side
                outcomeUnknown: $method !== 'GET' && !$this->neverConnected($exception)
            );
        }

        $status = $response->getStatusCode();
        $this->report($method, $path, $status);
        if ($status >= 200 && $status < 300) {
            return $response;
        }
        $failure = $this->failure($method, $response);
        if ($status === 403 && $this->token && !$this->isTokenKnown($path)) {
            // Zenodo treats a token that it does not know as no token at all, and answers 403 and not 401
            $failure = new ApiException(ErrorKind::Unauthorized, $failure->getMessage() . ' Zenodo does not know this token.', $status);
        }
        throw $failure;
    }

    /**
     * Whether the token belongs to an account, after a request to $path was refused with 403.
     */
    private function isTokenKnown(string $path): bool
    {
        if ($path === self::OWN_RECORDS) {
            return false;
        }
        try {
            $this->checkToken();
        } catch (ApiException $exception) {
            // Anything else, such as no answer, says nothing about the token
            return $exception->kind !== ErrorKind::Unauthorized;
        }
        return true;
    }

    /**
     * Guzzle uses ConnectException for timeouts during the transfer as well, so the cURL error decides.
     */
    private function neverConnected(GuzzleException $exception): bool
    {
        if (!$exception instanceof ConnectException) {
            return false;
        }
        // 5 and 6: name resolution; 7: connection refused
        return in_array($exception->getHandlerContext()['errno'] ?? null, [5, 6, 7], true);
    }

    private function failure(string $method, ResponseInterface $response): ApiException
    {
        $status = $response->getStatusCode();
        $content = $response->getBody()->read(200_000);
        $decoded = json_decode($content, true);
        $decoded = is_array($decoded) ? $decoded : [];
        $message = is_string($decoded['message'] ?? null) ? $decoded['message'] : $response->getReasonPhrase();

        $kind = ErrorKind::fromStatus($status);
        return new ApiException(
            $kind,
            "Zenodo answered {$status}: " . $this->clean($message),
            $status,
            $this->fieldErrors($decoded),
            $this->retryAfter($response),
            // A gateway error says nothing about what happened behind the gateway
            outcomeUnknown: $method !== 'GET' && $kind === ErrorKind::Transient
        );
    }

    /**
     * @return array<int, array{field: string, messages: string[]}>
     */
    private function fieldErrors(array $body): array
    {
        $errors = [];
        foreach (array_slice(is_array($body['errors'] ?? null) ? $body['errors'] : [], 0, 50) as $error) {
            if (!is_array($error)) {
                continue;
            }
            // Community errors have one "message" and name the community instead of a field
            $messages = (array) ($error['messages'] ?? $error['message'] ?? '');
            $errors[] = [
                'field' => $this->clean((string) ($error['field'] ?? $error['community_id'] ?? '')),
                'messages' => array_map(
                    fn ($message) => $this->clean(is_string($message) ? $message : json_encode($message)),
                    array_values($messages)
                ),
            ];
        }
        return $errors;
    }

    /**
     * Seconds to wait, from Retry-After or, when the limit is used up, X-RateLimit-Reset.
     */
    private function retryAfter(ResponseInterface $response): ?int
    {
        $value = $response->getHeaderLine('Retry-After');
        if ($value === '' && $response->getHeaderLine('X-RateLimit-Remaining') === '0') {
            $reset = (int) $response->getHeaderLine('X-RateLimit-Reset');
            return $reset ? max(1, $reset - time()) : null;
        }
        if ($value === '') {
            return null;
        }
        $seconds = ctype_digit($value) ? (int) $value : (strtotime($value) ?: time()) - time();
        return max(1, $seconds);
    }

    private function clean(string $message): string
    {
        return Redactor::clean($message, secrets: [$this->token]);
    }

    private function report(string $method, string $path, ?int $status): void
    {
        if ($this->observer) {
            ($this->observer)($method, $path, $status);
        }
    }
}
