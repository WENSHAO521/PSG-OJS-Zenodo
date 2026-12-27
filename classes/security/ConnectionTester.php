<?php

/**
 * @file plugins/generic/psgZenodo/classes/security/ConnectionTester.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Tests a Zenodo account: whether the token is valid and what it may do.
 */

namespace APP\plugins\generic\psgZenodo\classes\security;

use APP\plugins\generic\psgZenodo\classes\api\ApiException;
use APP\plugins\generic\psgZenodo\classes\api\ClientFactory;
use APP\plugins\generic\psgZenodo\classes\api\ErrorKind;
use APP\plugins\generic\psgZenodo\classes\models\Connection;
use APP\plugins\generic\psgZenodo\classes\state\Environment;

class ConnectionTester
{
    public function __construct(
        private readonly ClientFactory $clients,
        private readonly TokenVault $vault
    ) {
    }

    /**
     * Test the token that a journal uses.
     *
     * Zenodo has no way to ask what a token may do. Reading the account proves the token; making an
     * empty draft and deleting it again proves that it may write. Whether it may publish can not be
     * found out without publishing something, so that stays "unknown".
     *
     * @return array{status: string, capabilities: array<string, string>, error: ?string}
     */
    public function test(int $contextId, Environment $environment): array
    {
        $capabilities = ['read' => 'unknown', 'write' => 'unknown', 'publish' => 'unknown'];
        $status = 'ok';
        $error = null;
        try {
            $client = $this->clients->forContext($contextId, $environment);
            $capabilities['read'] = 'no';
            $client->checkToken();
            $capabilities['read'] = 'yes';
            $capabilities['write'] = 'no';
            $draft = $client->createDraft([
                'access' => ['record' => 'public', 'files' => 'public'],
                'files' => ['enabled' => false],
                'metadata' => ['title' => 'Connection test, safe to delete', 'resource_type' => ['id' => 'publication-article']],
            ]);
            $client->deleteDraft((string) $draft['id']);
            $capabilities['write'] = 'yes';
        } catch (ApiException $exception) {
            $status = match ($exception->kind) {
                ErrorKind::Unauthorized => $exception->status ? 'invalid' : 'missing',
                ErrorKind::Forbidden => 'limited',
                default => 'unreachable',
            };
            $error = $exception->getMessage();
        }

        $owner = $this->vault->describe($contextId, $environment)['contextId'] ?? $contextId;
        Connection::updateOrCreate(
            ['context_id' => $owner, 'environment' => $environment->value],
            ['status' => $status, 'capabilities' => $capabilities, 'checked_at' => now(), 'last_error' => $error]
        );
        return ['status' => $status, 'capabilities' => $capabilities, 'error' => $error];
    }
}
