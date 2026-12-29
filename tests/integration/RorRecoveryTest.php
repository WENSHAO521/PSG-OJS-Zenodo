<?php

/**
 * @file plugins/generic/psgZenodo/tests/integration/RorRecoveryTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 */

namespace APP\plugins\generic\psgZenodo\tests\integration;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\metadata\MetadataMapper;
use APP\plugins\generic\psgZenodo\classes\models\HistoryEntry;
use APP\plugins\generic\psgZenodo\classes\state\JobStatus;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use APP\submission\Submission;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
class RorRecoveryTest extends ZenodoTestCase
{
    // The OJS fixture already imports real RORs; use an isolated synthetic identity here.
    private const ROR = '0zzzzzz02';
    private const NAME = 'Test Research Institute';

    private function articleWithRor(): Submission
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $author = Repo::author()->getCollector()->filterByPublicationIds([$submission->getCurrentPublication()->getId()])->getMany()->first();
        Repo::ror()->add(Repo::ror()->newDataObject([
            'ror' => 'https://ror.org/' . self::ROR,
            'displayLocale' => 'en',
            'isActive' => true,
            'searchPhrase' => 'test research institute',
            'name' => ['en' => self::NAME],
        ]));
        Repo::affiliation()->add(Repo::affiliation()->newDataObject([
            'authorId' => $author->getId(),
            'ror' => 'https://ror.org/' . self::ROR,
        ]));
        return $submission;
    }

    private function rejectRor(string $method, string $path): void
    {
        $this->zenodo->fail($method, $path, [
            'status' => 400,
            'body' => json_encode(['status' => 400, 'message' => 'Invalid value ' . self::ROR . '.']),
        ]);
    }

    public function testReserveAndPrepareDowngradeRejectedRorWithoutChangingOjs(): void
    {
        $submission = $this->articleWithRor();
        $record = $this->record($submission);
        $this->rejectRor('POST', '#^records$#');
        $job = $this->perform(Operation::Reserve, $record);
        $this->assertSame(JobStatus::Succeeded, $job->status, (string) $job->last_error);
        $doi = $record->refresh()->doi;
        $this->assertNotEmpty($doi);
        $this->assertCount(1, $this->zenodo->drafts());
        $this->assertSame([['name' => self::NAME]], $this->zenodo->drafts()[0]['draftBody']['metadata']['creators'][0]['affiliations']);

        $this->rejectRor('PUT', '#^records/\d+/draft$#');
        $job = $this->perform(Operation::Prepare, $record);
        $this->assertSame(JobStatus::Succeeded, $job->status, (string) $job->last_error);
        $this->assertCount(1, $this->zenodo->drafts());
        $this->assertSame($doi, $record->refresh()->doi);
        $this->assertSame([['name' => self::NAME]], $this->zenodo->drafts()[0]['draftBody']['metadata']['creators'][0]['affiliations']);
        $this->assertSame(2, HistoryEntry::where('record_id', $record->getKey())->where('kind', 'rorFallback')->count());
        $fresh = Repo::submission()->get($submission->getId());
        $body = app(MetadataMapper::class)->map($fresh, $fresh->getCurrentPublication(), $this->journal);
        $this->assertSame([['id' => self::ROR, 'name' => self::NAME]], $body['metadata']['creators'][0]['affiliations']);
    }

    public function testAcceptedRorRemainsStructured(): void
    {
        $record = $this->record($this->articleWithRor());
        $job = $this->perform(Operation::Reserve, $record);
        $this->assertSame(JobStatus::Succeeded, $job->status, (string) $job->last_error);
        $this->assertSame([['id' => self::ROR, 'name' => self::NAME]], $this->zenodo->drafts()[0]['draftBody']['metadata']['creators'][0]['affiliations']);
        $this->assertSame(0, HistoryEntry::where('record_id', $record->getKey())->where('kind', 'rorFallback')->count());
    }

    public function testDefiniteRefusalDoesNotPretendTheAnswerWasLost(): void
    {
        $this->routeToZenodo();
        $record = $this->record($this->createArticle());
        $this->zenodo->fail('POST', '#^records$#', 400);
        $job = $this->perform(Operation::Reserve, $record);
        $this->assertSame(JobStatus::Failed, $job->status);
        $this->assertNull($record->refresh()->create_attempted_at);
        $this->assertCount(0, $this->zenodo->drafts());
        $job = $this->perform(Operation::Reserve, $record);
        $this->assertSame(JobStatus::Succeeded, $job->status, (string) $job->last_error);
        $this->assertCount(1, $this->zenodo->drafts());
        $this->assertEmpty(array_filter($this->zenodo->log, fn (array $call) => $call['path'] === 'user/records'));
    }

    public function testLostFallbackResponseStillAdoptsTheOriginalDraft(): void
    {
        $submission = $this->articleWithRor();
        $record = $this->record($submission);
        $this->rejectRor('POST', '#^records$#');
        $this->zenodo->fail('POST', '#^records$#', 'lost');
        $this->zenodo->searchDelay = 1;
        $job = $this->perform(Operation::Reserve, $record);
        $this->assertSame(JobStatus::RetryScheduled, $job->status);
        $this->assertNotNull($record->refresh()->create_attempted_at);
        $this->drain();
        $this->assertSame(JobStatus::Succeeded, $job->refresh()->status, (string) $job->last_error);
        $this->assertCount(1, $this->zenodo->drafts());
        $this->assertNotEmpty($record->refresh()->doi);
    }
}
