<?php

/**
 * @file plugins/generic/psgZenodo/tests/sandbox/SandboxTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The same way as WorkflowTest, but with the real sandbox.zenodo.org. Needs PSG_ZENODO_SANDBOX_TOKEN. It leaves one published test record there.
 */

namespace APP\plugins\generic\psgZenodo\tests\sandbox;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\api\ClientFactory;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\security\ConnectionTester;
use APP\plugins\generic\psgZenodo\classes\security\TokenVault;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
class SandboxTest extends ZenodoTestCase
{
    protected function setUp(): void
    {
        if (!getenv('PSG_ZENODO_SANDBOX_TOKEN')) {
            $this->markTestSkipped('PSG_ZENODO_SANDBOX_TOKEN is not set');
        }
        parent::setUp();
        // The journal has a token of its own for the other tests, and that one comes before the environment's
        (new TokenVault())->forget($this->journal->getId(), Environment::Sandbox);
        app()->instance(ClientFactory::class, new ClientFactory(new TokenVault()));
        $this->assertSame('https://sandbox.zenodo.org/api/', Environment::Sandbox->apiBase());
    }

    /** Run an operation, and wait and run it again as the queue would after a temporary error */
    private function finish(Operation $operation, DepositRecord $record): void
    {
        $job = $this->perform($operation, $record);
        for ($count = 0; $count < 5 && $job->status->value === 'retry_scheduled'; $count++) {
            sleep(min(30, max(1, (int) now()->diffInSeconds($job->available_at)) + 1));
            $job->fill(['available_at' => now()->subSecond()])->save();
            $job = $this->attempt($job);
        }
        $this->assertSame('succeeded', $job->status->value, "{$operation->value}: {$job->last_error}");
        $record->refresh();
    }

    public function testTheToken(): void
    {
        $result = app(ConnectionTester::class)->test($this->journal->getId(), Environment::Sandbox);
        // Says at which step Zenodo refused, never the token
        $this->assertSame('ok', $result['status'], json_encode($result));
        $this->assertSame('yes', $result['capabilities']['write']);
    }

    /** What the real Zenodo answers to a token that it does not know */
    public function testAnUnknownTokenIsReportedAsInvalid(): void
    {
        $token = getenv('PSG_ZENODO_SANDBOX_TOKEN');
        putenv('PSG_ZENODO_SANDBOX_TOKEN=' . str_repeat('x', 60));
        try {
            $result = app(ConnectionTester::class)->test($this->journal->getId(), Environment::Sandbox);
        } finally {
            putenv("PSG_ZENODO_SANDBOX_TOKEN={$token}");
        }
        $this->assertSame(['invalid', 'no'], [$result['status'], $result['capabilities']['read']], json_encode($result));
    }

    public function testAReservationCanBeGivenUp(): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $this->finish(Operation::Reserve, $record);
        $this->assertMatchesRegularExpression('#^10\.5072/zenodo\.\d+$#', $record->doi);
        $this->assertSame($record->doi, $this->article($submission)->getDoi());
        $this->finish(Operation::Cancel, $record);
        $this->assertSame('cancelled', $record->workflow_status->value);
        $this->assertNull($this->article($submission)->getDoi());
    }

    public function testTheWholeWay(): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle(data: ['title' => ['en' => 'PSG-OJS-Zenodo automated test record', 'zh_Hans' => '自动化测试记录']]);
        $record = $this->record($submission);
        $this->finish(Operation::Reserve, $record);
        $doi = $record->doi;
        $this->finish(Operation::Reserve, $record);
        $this->assertSame($doi, $record->doi, 'Asking twice gives the same DOI');

        $this->addGalley($submission, $this->pdf("https://doi.org/{$doi}"));
        $submission = $this->publishInOjs($submission);
        $this->finish(Operation::Publish, $record);
        $this->assertSame(['published', 'registered', 'verified'], [$record->record_status->value, $record->doi_status->value, $record->file_status->value]);
        $this->assertSame($doi, $record->doi);
        $this->assertSame($doi, $record->zenodo_version_doi);
        $this->assertNotEmpty($record->zenodo_concept_doi);

        $this->finish(Operation::Verify, $record);
        $this->assertSame('verified', $record->workflow_status->value);
        Repo::publication()->edit($this->article($submission), ['title' => ['en' => 'PSG-OJS-Zenodo automated test record (updated)']]);
        $this->finish(Operation::Update, $record);
        $this->assertSame($doi, $record->doi);

        // As after a lost database: only the DOI in OJS is left
        fwrite(STDERR, "\nPublished in the sandbox: https://sandbox.zenodo.org/records/{$record->zenodo_record_id}\n");
    }
}
