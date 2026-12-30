<?php

/**
 * @file plugins/generic/psgZenodo/tests/mock/FakeZenodo.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A stand-in for Zenodo's records API, for tests. It follows what the InvenioRDM source does, including its refusals, and can be told to fail.
 */

namespace APP\plugins\generic\psgZenodo\tests\mock;

class FakeZenodo
{
    public array $state = ['next' => 1000, 'records' => [], 'requests' => [], 'communities' => []];

    /** @var array<int, array{method: string, path: string}> Every request that arrived */
    public array $log = [];

    /**
     * Failures to come: [method, path pattern, what, how often]. What: a status to answer with
     * instead of doing the work, "lost" to do the work and lose the answer, or an array with
     * status, headers and body.
     */
    public array $faults = [];

    /** Drafts are left out of the search this many times, like an index that is behind */
    public int $searchDelay = 0;

    /** What arrives is not what was sent */
    public bool $corruptsUploads = false;

    /** @var ?\Closure(string $method, string $path): void A concurrent editor/action after a mock response */
    public ?\Closure $afterRequest = null;

    /** Whether the request asked for InvenioRDM's own format */
    private bool $isNative = false;
    public string $token = 'test-token-0123456789abcdef';
    public string $prefix = '10.5072';

    public function fail(string $method, string $pattern, int|string|array $what, int $times = 1): void
    {
        $this->faults[] = [$method, $pattern, $what, $times];
    }

    public function addCommunity(string $slug, string $policy = 'open', bool $isCurator = false): string
    {
        $id = sprintf('%08d-0000-4000-8000-000000000000', count($this->state['communities']) + 1);
        $this->state['communities'][$id] = ['id' => $id, 'slug' => $slug, 'policy' => $policy, 'curator' => $isCurator];
        return $id;
    }

    public function decide(string $requestId, string $status): void
    {
        $request = &$this->state['requests'][$requestId];
        $request['status'] = $status;
        if ($status === 'accepted') {
            $this->state['records'][$request['record']]['communities'][] = $request['community'];
        }
    }

    /** Put a published record there that this plugin did not make */
    public function addPublished(string $doi, string $title, array $files = [], ?string $id = null): string
    {
        $id ??= (string) $this->state['next']++;
        $this->state['records'][$id] = [
            'id' => $id, 'parent' => (string) $this->state['next']++, 'published' => true, 'hasDraft' => false, 'deleted' => false,
            'doi' => $doi, 'provider' => str_starts_with($doi, $this->prefix) ? 'datacite' : 'external', 'version' => 1,
            'body' => ['metadata' => ['title' => $title]], 'draftBody' => null, 'files' => $files, 'communities' => [],
            'created' => '2025-01-02T03:04:05+00:00',
        ];
        return $id;
    }

    /** @return array<int, array> Records that are neither deleted nor drafts */
    public function published(): array
    {
        return array_values(array_filter($this->state['records'], fn (array $record) => $record['published'] && !$record['deleted']));
    }

    public function drafts(): array
    {
        return array_values(array_filter($this->state['records'], fn (array $record) => !$record['published'] && !$record['deleted']));
    }

    /**
     * @return array{int, array<string, string>, string} Status, headers and body; status 0 means that no answer arrives
     */
    public function handle(string $method, string $path, array $query, ?string $authorization, string $body, string $accept = ''): array
    {
        $this->isNative = str_contains($accept, 'application/vnd.inveniordm.v1+json');
        $path = trim(rawurldecode($path), '/');
        $this->log[] = ['method' => $method, 'path' => $path];

        foreach ($this->faults as $index => [$faultMethod, $pattern, $what, $times]) {
            if ($method === $faultMethod && preg_match($pattern, $path)) {
                $this->faults[$index][3]--;
                if ($times <= 1) {
                    unset($this->faults[$index]);
                }
                if ($what === 'lost') {
                    $this->respond($method, $path, $query, $authorization, $body);
                    return [0, [], ''];
                }
                if (is_array($what)) {
                    return [$what['status'], $what['headers'] ?? [], $what['body'] ?? '{"message":"fault"}'];
                }
                return [$what, [], $what ? json_encode(['status' => $what, 'message' => 'fault']) : ''];
            }
        }
        $response = $this->respond($method, $path, $query, $authorization, $body);
        if ($this->afterRequest) {
            ($this->afterRequest)($method, $path);
        }
        return $response;
    }

    private function respond(string $method, string $path, array $query, ?string $authorization, string $body): array
    {
        $isAuthorized = $authorization === "Bearer {$this->token}";
        // As the real Zenodo: a token that it does not know counts as no token at all
        $data = str_ends_with($path, '/content') ? [] : (json_decode($body, true) ?? []);
        $parts = explode('/', $path);

        if ($path === 'user/records') {
            return $isAuthorized ? $this->json(200, ['hits' => ['hits' => $this->searchOwn((string) ($query['q'] ?? ''))]]) : $this->error(403, 'Permission denied.');
        }
        if ($parts[0] === 'communities') {
            foreach ($this->state['communities'] as $community) {
                if (in_array($parts[1] ?? '', [$community['id'], $community['slug']], true)) {
                    return $this->json(200, [
                        'id' => $community['id'], 'slug' => $community['slug'],
                        'metadata' => ['title' => ucfirst($community['slug'])],
                        'access' => ['record_submission_policy' => $community['policy']],
                    ]);
                }
            }
            return $this->error(404, 'The persistent identifier does not exist.');
        }
        if ($parts[0] === 'requests') {
            if (!$isAuthorized) {
                return $this->error(403, 'Permission denied.');
            }
            $request = $this->state['requests'][$parts[1] ?? ''] ?? null;
            return $request ? $this->json(200, ['id' => $request['id'], 'status' => $request['status'], 'is_open' => $request['status'] === 'submitted']) : $this->error(404, 'Not found');
        }
        if ($path === 'records' && $method === 'GET') {
            return $this->json(200, ['hits' => ['hits' => $this->searchPublished((string) ($query['q'] ?? ''))]]);
        }
        if (!$isAuthorized && ($method !== 'GET' || ($parts[2] ?? '') === 'draft')) {
            return $this->error(403, 'Permission denied.');
        }
        if ($path === 'records' && $method === 'POST') {
            return $this->create($data);
        }

        $id = $parts[1] ?? '';
        if (!isset($this->state['records'][$id])) {
            return $this->error(404, 'The persistent identifier does not exist.');
        }
        $record = &$this->state['records'][$id];
        if ($record['deleted']) {
            return $record['published'] ? $this->error(410, 'The record has been deleted.') : $this->error(404, 'The persistent identifier does not exist.');
        }
        $action = implode('/', array_slice($parts, 2));
        return $this->onRecord($record, $method, $action, $data, $body);
    }

    private function create(array $data): array
    {
        $id = (string) $this->state['next']++;
        $this->state['records'][$id] = [
            'id' => $id, 'parent' => (string) $this->state['next']++, 'published' => false, 'hasDraft' => true, 'deleted' => false,
            'doi' => null, 'provider' => null, 'version' => 1, 'body' => null, 'draftBody' => $data, 'files' => [], 'communities' => [],
            'created' => date('c'),
        ];
        $record = &$this->state['records'][$id];
        if ($problem = $this->setPids($record, $data)) {
            unset($this->state['records'][$id]);
            return $problem;
        }
        return $this->json(201, $this->show($record, true));
    }

    private function onRecord(array &$record, string $method, string $action, array $data, string $body): array
    {
        $id = $record['id'];
        if ($action === '' && $method === 'GET') {
            return $record['published'] ? $this->json(200, $this->show($record, false)) : $this->error(404, 'The persistent identifier is not registered.');
        }
        if ($action === 'files' && $method === 'GET') {
            return $record['published'] ? $this->json(200, ['entries' => array_values($record['files'])]) : $this->error(404, 'Not found');
        }
        if ($action === 'versions' && $method === 'GET') {
            $versions = array_filter($this->state['records'], fn (array $other) => $other['parent'] === $record['parent'] && $other['published']);
            return $this->json(200, ['hits' => ['hits' => array_map(fn (array $other) => $this->show($other, false), array_values($versions))]]);
        }
        if ($action === 'versions' && $method === 'POST') {
            if ($record['provider'] === 'external') {
                return $this->error(400, 'Records with an external DOI cannot be versioned.');
            }
            foreach ($this->state['records'] as $other) {
                if ($other['parent'] === $record['parent'] && !$other['published'] && !$other['deleted']) {
                    return $this->json(201, $this->show($other, true));
                }
            }
            $newId = (string) $this->state['next']++;
            $draft = $record['body'];
            unset($draft['metadata']['publication_date'], $draft['metadata']['version'], $draft['pids']);
            $this->state['records'][$newId] = [
                'id' => $newId, 'published' => false, 'hasDraft' => true, 'doi' => null, 'provider' => null, 'version' => $record['version'] + 1,
                'body' => null, 'draftBody' => $draft, 'files' => [], 'created' => date('c'),
            ] + $record;
            return $this->json(201, $this->show($this->state['records'][$newId], true));
        }
        if ($action === 'requests' && $method === 'GET') {
            $requests = array_filter($this->state['requests'], fn (array $request) => $request['record'] === $record['id']);
            return $this->json(200, ['hits' => ['hits' => array_map(fn (array $request) => [
                'id' => $request['id'], 'status' => $request['status'], 'is_open' => $request['status'] === 'submitted',
                'receiver' => ['community' => $request['community']], 'topic' => ['record' => $request['record']],
            ], array_reverse(array_values($requests)))]]);
        }
        if ($action === 'communities' && $method === 'POST') {
            return $this->offer($record, $data['communities'] ?? []);
        }

        if ($action === 'draft' && $method === 'POST') {
            if (!$record['published']) {
                return $this->json(201, $this->show($record, true));
            }
            if (!$record['hasDraft']) {
                $record['hasDraft'] = true;
                $record['draftBody'] = $record['body'];
            }
            return $this->json(201, $this->show($record, true));
        }
        if (!$record['hasDraft']) {
            return $this->error(404, 'The draft does not exist.');
        }
        if ($action === 'draft') {
            if ($method === 'GET') {
                return $this->json(200, $this->show($record, true));
            }
            if ($method === 'PUT') {
                if ($problem = $this->setPids($record, $data)) {
                    return $problem;
                }
                $record['draftBody'] = $data;
                return $this->json(200, $this->show($record, true));
            }
            if ($method === 'DELETE') {
                $record['hasDraft'] = false;
                $record['deleted'] = !$record['published'];
                return [204, [], ''];
            }
        }
        if ($action === 'draft/pids/doi' && $method === 'POST') {
            if ($record['doi']) {
                return $this->error(400, 'A validation error occurred.', [['field' => 'pids.doi', 'messages' => ['A PID already exists for type doi.']]]);
            }
            $record['doi'] = "{$this->prefix}/zenodo.{$id}";
            $record['provider'] = 'datacite';
            return $this->json(201, $this->show($record, true));
        }
        if ($action === 'draft/actions/publish' && $method === 'POST') {
            return $this->publish($record);
        }
        if (str_starts_with($action, 'draft/files')) {
            return $this->files($record, $method, substr($action, strlen('draft/files')), $data, $body);
        }
        return $this->error(405, 'Method not allowed');
    }

    private function publish(array &$record): array
    {
        $errors = $this->problems($record['draftBody'], $record);
        if ($errors) {
            return $this->error(400, 'A validation error occurred.', $errors);
        }
        $record['published'] = true;
        $record['hasDraft'] = false;
        $record['body'] = $record['draftBody'];
        // Without a reservation a DOI is made on publication
        if (!$record['doi']) {
            $record['doi'] = "{$this->prefix}/zenodo.{$record['id']}";
            $record['provider'] = 'datacite';
        }
        return $this->json(202, $this->show($record, false));
    }

    private function files(array &$record, string $method, string $action, array $data, string $body): array
    {
        if ($record['published']) {
            return $method === 'GET'
                ? $this->json(200, ['entries' => array_values($record['files'])])
                : $this->error(403, 'Bucket is locked for modifications.');
        }
        if ($action === '') {
            if ($method === 'POST') {
                foreach ($data as $file) {
                    if (isset($record['files'][$file['key']])) {
                        return $this->error(400, "File with key {$file['key']} already exists.");
                    }
                    $record['files'][$file['key']] = ['key' => $file['key'], 'status' => 'pending'];
                }
                return $this->json(201, ['entries' => array_values($record['files'])]);
            }
            return $this->json(200, ['enabled' => true, 'entries' => array_values($record['files'])]);
        }
        $action = ltrim($action, '/');
        $operation = '';
        if (preg_match('#^(.*)/(content|commit)$#', $action, $match)) {
            [, $action, $operation] = $match;
        }
        if (!isset($record['files'][$action])) {
            return $this->error(404, "Record '{$record['id']}' has no file '{$action}'.");
        }
        $file = &$record['files'][$action];
        if ($method === 'DELETE') {
            unset($file, $record['files'][$action]);
            return [204, [], ''];
        }
        if ($operation === 'content' && $method === 'PUT') {
            $body .= $this->corruptsUploads ? '?' : '';
            $file['checksum'] = 'md5:' . md5($body);
            $file['size'] = strlen($body);
            return $this->json(200, $file);
        }
        if ($operation === 'commit' && $method === 'POST') {
            if (!isset($file['size'])) {
                return $this->error(400, 'File upload is not complete.');
            }
            if ($file['size'] === 0) {
                return $this->error(400, 'Empty files are not accepted.');
            }
            $file['status'] = 'completed';
            return $this->json(200, $file);
        }
        return $this->error(405, 'Method not allowed');
    }

    private function offer(array &$record, array $communities): array
    {
        $processed = $errors = [];
        foreach ($communities as $wanted) {
            $community = $this->state['communities'][$wanted['id']] ?? null;
            $open = array_filter($this->state['requests'], fn (array $request) => $request['record'] === $record['id'] && $request['community'] === $wanted['id'] && $request['status'] === 'submitted');
            if (!$community) {
                $errors[] = ['community_id' => $wanted['id'], 'message' => 'Community not found.'];
            } elseif (in_array($wanted['id'], $record['communities'], true)) {
                $errors[] = ['community_id' => $wanted['id'], 'message' => 'The record is already included in this community.'];
            } elseif ($open) {
                $errors[] = ['community_id' => $wanted['id'], 'message' => 'There is already an open inclusion request for this community.'];
            } elseif ($community['policy'] === 'closed' && !$community['curator']) {
                $errors[] = ['community_id' => $wanted['id'], 'message' => 'Submission to this community is only allowed to members.'];
            } else {
                $requestId = sprintf('%08d-1111-4000-8000-000000000000', count($this->state['requests']) + 1);
                $status = $community['curator'] ? 'accepted' : 'submitted';
                $this->state['requests'][$requestId] = ['id' => $requestId, 'record' => $record['id'], 'community' => $wanted['id'], 'status' => $status];
                if ($community['curator']) {
                    $record['communities'][] = $wanted['id'];
                }
                $processed[] = ['community_id' => $wanted['id'], 'request_id' => $requestId, 'request' => ['id' => $requestId, 'status' => $status]];
            }
        }
        return $this->json($processed ? 200 : 400, array_filter(['processed' => $processed, 'errors' => $errors]));
    }

    private function setPids(array &$record, array $data): ?array
    {
        $doi = $data['pids']['doi'] ?? null;
        if (!$doi) {
            // A draft that is saved without its DOI loses the reservation
            if (!$record['published']) {
                $record['doi'] = $record['provider'] = null;
            }
            return null;
        }
        if (($doi['provider'] ?? '') === 'external' && str_starts_with($doi['identifier'], $this->prefix . '/')) {
            return $this->error(400, 'A validation error occurred.', [['field' => 'pids.doi', 'messages' => ['The prefix is managed by Zenodo.']]]);
        }
        $record['doi'] = $doi['identifier'];
        $record['provider'] = $doi['provider'];
        return null;
    }

    private function problems(?array $body, array $record): array
    {
        $metadata = $body['metadata'] ?? [];
        $errors = [];
        foreach (['title', 'creators', 'publication_date', 'resource_type'] as $field) {
            if (empty($metadata[$field])) {
                $errors[] = ['field' => "metadata.{$field}", 'messages' => ['Missing data for required field.']];
            }
        }
        if (isset($metadata['title']) && mb_strlen($metadata['title']) < 3) {
            $errors[] = ['field' => 'metadata.title', 'messages' => ['Shorter than minimum length 3.']];
        }
        if ($record['provider'] === 'datacite' && empty($metadata['publisher'])) {
            $errors[] = ['field' => 'metadata.publisher', 'messages' => ['Missing publisher field required for DOI registration.']];
        }
        foreach ($metadata['contributors'] ?? [] as $index => $contributor) {
            if (empty($contributor['role']['id'])) {
                $errors[] = ['field' => "metadata.contributors.{$index}.role", 'messages' => ['Missing data for required field.']];
            }
        }
        $isEnabled = $body['files']['enabled'] ?? true;
        $completed = array_filter($record['files'], fn (array $file) => $file['status'] === 'completed');
        if ($isEnabled && !$completed) {
            $errors[] = ['field' => 'files.enabled', 'messages' => ['Missing uploaded files. To disable files for this record please mark it as metadata-only.']];
        }
        return $errors;
    }

    /** The real Zenodo adds the names of what was sent as an id, and puts names together */
    private function expand(array $metadata): array
    {
        $titled = fn (array $entry) => isset($entry['id']) ? $entry + ['title' => ['en' => 'Title of ' . $entry['id'], 'de' => 'x']] : $entry;
        foreach (['creators', 'contributors'] as $field) {
            foreach ($metadata[$field] ?? [] as $index => $person) {
                $name = $person['person_or_org'];
                $person['person_or_org'] += ['name' => implode(', ', array_filter([$name['family_name'] ?? null, $name['given_name'] ?? null]))];
                if (isset($person['affiliations'])) {
                    $person['affiliations'] = array_map(fn (array $affiliation) => $affiliation + ['name' => 'Name of ' . ($affiliation['id'] ?? '')], $person['affiliations']);
                }
                $metadata[$field][$index] = $person;
            }
        }
        foreach (['languages', 'rights'] as $field) {
            if (isset($metadata[$field])) {
                $metadata[$field] = array_map($titled, $metadata[$field]);
            }
        }
        if (isset($metadata['resource_type'])) {
            $metadata['resource_type'] = $titled($metadata['resource_type']);
        }
        foreach ($metadata['related_identifiers'] ?? [] as $index => $related) {
            $metadata['related_identifiers'][$index]['relation_type'] = $titled($related['relation_type']);
        }
        return $metadata;
    }

    private function show(array $record, bool $isDraft): array
    {
        $body = ($isDraft ? $record['draftBody'] : $record['body']) ?? [];
        $site = 'https://sandbox.zenodo.org/';
        $shown = [
            'id' => $record['id'],
            'created' => $record['created'],
            'parent' => ['id' => $record['parent'], 'communities' => $record['communities'] ? ['ids' => $record['communities']] : new \stdClass()],
            'pids' => $record['doi'] ? ['doi' => ['identifier' => $record['doi'], 'provider' => $record['provider']] + ($record['provider'] === 'datacite' ? ['client' => 'datacite'] : [])] : new \stdClass(),
            'metadata' => $this->expand($body['metadata'] ?? []) ?: new \stdClass(),
            'custom_fields' => $body['custom_fields'] ?? new \stdClass(),
            'access' => $body['access'] ?? ['record' => 'public', 'files' => 'public'],
            'files' => ['enabled' => $body['files']['enabled'] ?? true],
            'versions' => ['index' => $record['version'], 'is_latest' => !array_filter($this->published(), fn (array $other) => $other['parent'] === $record['parent'] && $other['version'] > $record['version'])],
            'is_published' => $record['published'],
            'is_draft' => $isDraft,
            'links' => ['self_html' => $site . ($isDraft ? 'uploads/' : 'records/') . $record['id']],
        ];
        if ($record['published'] && $record['provider'] === 'datacite') {
            $shown['parent']['pids'] = ['doi' => ['identifier' => "{$this->prefix}/zenodo.{$record['parent']}", 'provider' => 'datacite']];
        }
        if ($isDraft && ($errors = $this->problems($body, $record))) {
            $shown['errors'] = $errors;
        }
        if (!$this->isNative) {
            // Zenodo's old format, see ZenodoJSONSerializer in zenodo-rdm
            return [
                'id' => (int) $record['id'], 'recid' => $record['id'], 'conceptrecid' => $record['parent'], 'doi' => $record['doi'],
                'created' => $record['created'], 'title' => $body['metadata']['title'] ?? null, 'metadata' => ['title' => $body['metadata']['title'] ?? null],
                'state' => $record['published'] ? 'done' : 'unsubmitted', 'submitted' => $record['published'], 'links' => $shown['links'],
            ];
        }
        return $shown;
    }

    private function searchOwn(string $query): array
    {
        if ($this->searchDelay > 0) {
            $this->searchDelay--;
            return [];
        }
        $found = [];
        foreach ($this->state['records'] as $record) {
            $body = $record['published'] ? $record['body'] : $record['draftBody'];
            $identifiers = array_column($body['metadata']['identifiers'] ?? [], 'identifier');
            $matches = $query === '' || array_filter($identifiers, fn (string $identifier) => str_contains($query, "\"{$identifier}\""));
            if (!$record['deleted'] && $matches) {
                $found[] = $this->show($record, !$record['published']);
            }
        }
        return $found;
    }

    private function searchPublished(string $query): array
    {
        return array_values(array_map(
            fn (array $record) => $this->show($record, false),
            array_filter($this->published(), fn (array $record) => $record['doi'] && str_contains($query, "\"{$record['doi']}\""))
        ));
    }

    private function json(int $status, array $data): array
    {
        return [$status, ['Content-Type' => 'application/json'], json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
    }

    private function error(int $status, string $message, array $errors = []): array
    {
        return $this->json($status, ['status' => $status, 'message' => $message] + ($errors ? ['errors' => $errors] : []));
    }
}
