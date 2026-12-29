<?php

/**
 * @file plugins/generic/psgZenodo/tests/integration/SecurityTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Tokens, the separation of the sandbox and production, and the conditions for production.
 */

namespace APP\plugins\generic\psgZenodo\tests\integration;

use APP\plugins\generic\psgZenodo\classes\audit\AuditLogger;
use APP\plugins\generic\psgZenodo\classes\models\AuditEntry;
use APP\plugins\generic\psgZenodo\classes\models\Connection;
use APP\plugins\generic\psgZenodo\classes\models\HistoryEntry;
use APP\plugins\generic\psgZenodo\classes\queue\SyncQueue;
use APP\plugins\generic\psgZenodo\classes\security\ConnectionTester;
use APP\plugins\generic\psgZenodo\classes\security\ProductionGate;
use APP\plugins\generic\psgZenodo\classes\security\Redactor;
use APP\plugins\generic\psgZenodo\classes\security\TokenVault;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\config\Config;

#[CoversClass(TokenVault::class)]
#[CoversClass(Redactor::class)]
#[CoversClass(ProductionGate::class)]
#[CoversClass(ConnectionTester::class)]
class SecurityTest extends ZenodoTestCase
{
    private const TOKEN = 'secret0secret0secret0secret0';

    protected function tearDown(): void
    {
        foreach (['PSG_ZENODO_SANDBOX_TOKEN', 'PSG_ZENODO_PRODUCTION_TOKEN'] as $name) {
            putenv($name);
        }
        $config = &Config::getData();
        unset($config['psgzenodo']['sandbox_token'], $config['psgzenodo']['sandbox_api_base']);
        parent::tearDown();
    }

    public function testTokensAreEncryptedAndBelongToOneEnvironment(): void
    {
        $vault = app(TokenVault::class);
        $id = $this->journal->getId();
        $connection = $vault->store($id, Environment::Production, self::TOKEN);
        $this->assertStringNotContainsString(self::TOKEN, json_encode($connection->getAttributes()));
        $this->assertStringNotContainsString(self::TOKEN, json_encode($connection));
        $this->assertSame(self::TOKEN, $vault->token($id, Environment::Production));
        $this->assertNotSame(self::TOKEN, $vault->token($id, Environment::Sandbox));
        $vault->forget($id, Environment::Production);
        $this->assertNull($vault->token($id, Environment::Production));
        $this->assertNotNull($vault->token($id, Environment::Sandbox));
    }

    public function testJournalsHaveTheirOwnTokenOrTheGroups(): void
    {
        $vault = app(TokenVault::class);
        $other = $this->createJournal();
        $this->assertNull($vault->token($other->getId(), Environment::Sandbox), 'A journal never uses the token of another');
        $vault->store(0, Environment::Sandbox, self::TOKEN);
        $this->assertSame(self::TOKEN, $vault->token($other->getId(), Environment::Sandbox));
        $this->assertSame($this->zenodo->token, $vault->token($this->journal->getId(), Environment::Sandbox));
    }

    public function testTheServersSecretsComeFirst(): void
    {
        $vault = app(TokenVault::class);
        $other = $this->createJournal()->getId();
        $config = &Config::getData();
        $config['psgzenodo']['sandbox_token'] = 'from-config-from-config';
        $this->assertSame(['config', 'from-config-from-config'], [$vault->describe($other, Environment::Sandbox)['source'], $vault->token($other, Environment::Sandbox)]);
        putenv('PSG_ZENODO_SANDBOX_TOKEN=from-env-from-env-from-env');
        $this->assertSame(['environment', 'from-env-from-env-from-env'], [$vault->describe($other, Environment::Sandbox)['source'], $vault->token($other, Environment::Sandbox)]);
        $this->assertNull($vault->token($other, Environment::Production));
    }

    public static function texts(): array
    {
        return [
            ['Authorization: Bearer abc.def-123 failed', 'abc.def-123'],
            ['https://zenodo.org/api/records?access_token=abc123&x=1', 'abc123'],
            ['{"token": "abc123"}', 'abc123'],
            ['<b>oops</b>' . self::TOKEN, self::TOKEN],
        ];
    }

    #[DataProvider('texts')]
    public function testSecretsAreMasked(string $text, string $secret): void
    {
        $clean = Redactor::clean($text, secrets: [self::TOKEN]);
        $this->assertStringNotContainsString($secret, $clean);
        $this->assertStringNotContainsString('<b>', $clean);
    }

    public function testAuditEntriesCarryNoSecrets(): void
    {
        app(AuditLogger::class)->log($this->journal->getId(), 'test', 'x', 1, ['token' => self::TOKEN, 'deep' => ['apiKey' => self::TOKEN, 'ok' => 'Bearer ' . self::TOKEN]]);
        $this->assertStringNotContainsString(self::TOKEN, json_encode(AuditEntry::orderByDesc('audit_id')->first()));
    }

    public function testErrorsFromZenodoDoNotLeakTheToken(): void
    {
        $this->routeToZenodo();
        $record = $this->record($this->createArticle());
        $this->zenodo->fail('POST', '#^records$#', ['status' => 400, 'body' => json_encode(['message' => 'Bad header Bearer ' . $this->zenodo->token])]);
        $this->perform(Operation::Reserve, $record);
        $stored = json_encode($record->refresh()) . json_encode(HistoryEntry::where('record_id', $record->getKey())->get()) . json_encode(\Illuminate\Support\Facades\DB::table('psg_zenodo_jobs')->get());
        $this->assertStringContainsString('Bad header', $stored);
        $this->assertStringNotContainsString($this->zenodo->token, $stored);
    }

    public function testOnlyTheSandboxAddressCanBePointedElsewhere(): void
    {
        $config = &Config::getData();
        $config['psgzenodo']['sandbox_api_base'] = 'http://127.0.0.1:1/api';
        $config['psgzenodo']['production_api_base'] = 'http://127.0.0.1:1/api';
        $this->assertSame('http://127.0.0.1:1/api/', Environment::Sandbox->apiBase());
        $this->assertSame('https://zenodo.org/api/', Environment::Production->apiBase());
    }

    public function testTheConnectionTestLeavesNothingBehind(): void
    {
        $result = app(ConnectionTester::class)->test($this->journal->getId(), Environment::Sandbox);
        $this->assertSame(['ok', ['read' => 'yes', 'write' => 'yes', 'publish' => 'unknown']], [$result['status'], $result['capabilities']]);
        $this->assertCount(0, $this->zenodo->drafts());
        $this->zenodo->fail('POST', '#^records$#', 403);
        $this->assertSame('limited', app(ConnectionTester::class)->test($this->journal->getId(), Environment::Sandbox)['status']);
        $this->zenodo->token = 'another';
        $this->assertSame('invalid', app(ConnectionTester::class)->test($this->journal->getId(), Environment::Sandbox)['status']);
        $this->assertSame('missing', app(ConnectionTester::class)->test($this->journal->getId(), Environment::Production)['status']);
    }

    //
    // Production
    //

    public function testProductionOpensOnlyWhenEveryConditionIsMet(): void
    {
        $gate = app(ProductionGate::class);
        $id = $this->journal->getId();
        $this->settings()->set($id, 'autoPublish', true);
        $this->assertFalse($gate->unlock($id));
        $this->depositedArticle();
        app(TokenVault::class)->store($id, Environment::Production, $this->zenodo->token);
        app(ConnectionTester::class)->test($id, Environment::Production);
        $this->assertSame(['sandboxAccepted'], array_keys(array_filter($gate->conditions($id), fn ($isMet) => !$isMet)));
        $this->assertFalse($gate->unlock($id));
        $this->assertSame(Environment::Sandbox, $this->settings()->environment($id));

        $gate->acceptSandbox($id, 1);
        $this->assertTrue($gate->unlock($id));
        $this->assertSame(Environment::Production, $this->settings()->environment($id));
        $this->assertFalse($this->settings()->get($id, 'autoPublish'), 'Automation has to be turned on again');
        $gate->lock($id);
        $this->assertSame(Environment::Sandbox, $this->settings()->environment($id));
    }

    public function testTheEnvironmentSettingAloneDoesNotOpenProduction(): void
    {
        $this->settings()->set($this->journal->getId(), 'environment', 'production');
        $this->assertSame(Environment::Sandbox, $this->settings()->environment($this->journal->getId()));
    }

    public function testRecordsOfTheSandboxAreNotUsedInProduction(): void
    {
        $this->allowWriteback(false);
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $test = $this->record($submission);
        $this->perform(Operation::Reserve, $test);
        $this->assertNull($this->article($submission)->getDoi());
        $this->assertStringStartsWith('10.5072/', $test->refresh()->doi);

        $this->settings()->set($this->journal->getId(), 'productionUnlocked', true);
        $this->settings()->set($this->journal->getId(), 'environment', 'production');
        app(TokenVault::class)->store($this->journal->getId(), Environment::Production, $this->zenodo->token);
        $this->zenodo->prefix = '10.5281';
        $real = $this->record($submission);
        $this->assertNotSame($test->getKey(), $real->getKey());
        $this->assertSame([null, null], [$real->doi, $real->remoteId()]);
        $this->perform(Operation::Reserve, $real);
        $this->assertStringStartsWith('10.5281/zenodo.', $this->article($submission)->getDoi());
        $this->assertNotSame($test->remoteId(), $real->refresh()->remoteId());
        $this->assertSame(WorkflowStatus::DoiReserved, $test->refresh()->workflow_status);
        $this->assertSame(2, Connection::where('context_id', $this->journal->getId())->count());
    }

    public function testQueuedProductionJobCannotWriteAfterProductionIsLocked(): void
    {
        $id = $this->journal->getId();
        $this->settings()->set($id, 'productionUnlocked', true);
        $this->settings()->set($id, 'environment', 'production');
        app(TokenVault::class)->store($id, Environment::Production, $this->zenodo->token);
        $this->zenodo->prefix = '10.5281';
        $this->routeToZenodo();
        $record = $this->record($this->createArticle());
        $job = app(SyncQueue::class)->add(Operation::Reserve, $record);
        app(ProductionGate::class)->lock($id);
        $this->attempt($job);
        $this->assertSame('review_environmentChanged', $job->refresh()->last_error_code);
        $this->assertSame([], $this->zenodo->log);
        $this->assertFalse(app(SyncQueue::class)->retry($job, $this->manager->getId()));
    }

    public function testLockingProductionDuringUploadStopsTheNextWrite(): void
    {
        $id = $this->journal->getId();
        $this->settings()->set($id, 'productionUnlocked', true);
        $this->settings()->set($id, 'environment', 'production');
        app(TokenVault::class)->store($id, Environment::Production, $this->zenodo->token);
        $this->zenodo->prefix = '10.5281';
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $this->perform(Operation::Reserve, $record);
        $this->addGalley($submission, $this->pdf($record->refresh()->doi));
        $this->publishInOjs($submission);
        $this->zenodo->afterRequest = function (string $method, string $path) use ($id) {
            if ($method === 'POST' && str_ends_with($path, '/commit')) {
                app(ProductionGate::class)->lock($id);
            }
        };
        $job = $this->perform(Operation::Publish, $record);
        $this->assertSame('review_environmentChanged', $job->last_error_code);
        $this->assertCount(0, $this->zenodo->published());
    }

    public function testSandboxRejectsRealDoiEvenWithoutWriteback(): void
    {
        $this->allowWriteback(false);
        $this->zenodo->prefix = '10.5281';
        $this->routeToZenodo();
        $record = $this->record($this->createArticle());
        $job = $this->perform(Operation::Reserve, $record);
        $this->assertSame('review_unexpectedDoi', $job->last_error_code);
        $this->assertNull($record->refresh()->doi);
        $this->assertCount(1, $this->zenodo->drafts());
    }

    public function testAProductionServerThatGivesATestDoiIsNotBelieved(): void
    {
        $this->settings()->set($this->journal->getId(), 'productionUnlocked', true);
        $this->settings()->set($this->journal->getId(), 'environment', 'production');
        app(TokenVault::class)->store($this->journal->getId(), Environment::Production, $this->zenodo->token);
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $job = $this->perform(Operation::Reserve, $record);
        $this->assertSame('failed', $job->status->value);
        $this->assertSame('review_unexpectedDoi', $record->refresh()->last_error_code);
        $this->assertNull($this->article($submission)->getDoi());
    }
}
