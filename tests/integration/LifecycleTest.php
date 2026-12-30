<?php

/**
 * @file plugins/generic/psgZenodo/tests/integration/LifecycleTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Automation, versions, corrections, retractions and what happens when an article changes after publication.
 */

namespace APP\plugins\generic\psgZenodo\tests\integration;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\lifecycle\ManualTasks;
use APP\plugins\generic\psgZenodo\classes\lifecycle\NoticeService;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\ManualTask;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\state\AutomationMode;
use APP\plugins\generic\psgZenodo\classes\state\NoticeType;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\sync\Autopilot;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use APP\submission\Submission;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(Autopilot::class)]
#[CoversClass(NoticeService::class)]
class LifecycleTest extends ZenodoTestCase
{
    private function records(Submission $submission): array
    {
        return DepositRecord::where('submission_id', $submission->getId())->get()->all();
    }

    private function openTasks(DepositRecord $record): array
    {
        return ManualTask::where('record_id', $record->getKey())->where('status', 'open')->pluck('type')->all();
    }

    //
    // Modes
    //

    public function testAutomaticModeDoesTheWholeWay(): void
    {
        $this->routeToZenodo(AutomationMode::Automatic);
        $this->settings()->set($this->journal->getId(), 'autoReserve', true);
        $this->settings()->set($this->journal->getId(), 'autoPublish', true);
        $submission = $this->createArticle();
        app(Autopilot::class)->onMilestone($submission, 'production');
        $this->drain();
        $doi = $this->article($submission)->getDoi();
        $this->assertStringStartsWith('10.5072/zenodo.', $doi);
        $this->assertCount(0, $this->zenodo->published(), 'Nothing is public before the article is');

        $this->addGalley($submission, $this->pdf($doi));
        $this->publishInOjs($submission);
        $this->drain();
        [$record] = $this->records($submission);
        $this->assertSame('verified', $record->workflow_status->value);
        $this->assertSame([$doi], array_column($this->zenodo->published(), 'doi'));
    }

    public function testAssistedModeStopsBeforePublishing(): void
    {
        $this->routeToZenodo(AutomationMode::Assisted);
        $this->settings()->set($this->journal->getId(), 'autoReserve', true);
        $this->settings()->set($this->journal->getId(), 'autoPublish', true);
        $submission = $this->createArticle();
        app(Autopilot::class)->onMilestone($submission, 'production');
        $this->drain();
        $this->addGalley($submission, $this->pdf($this->article($submission)->getDoi()));
        $this->publishInOjs($submission);
        $this->drain();
        [$record] = $this->records($submission);
        $this->assertSame('ready_to_publish', $record->workflow_status->value);
        $this->assertCount(0, $this->zenodo->published());
    }

    public function testManualModeAndSwitchedOffAutomationDoNothing(): void
    {
        foreach ([[AutomationMode::Manual, true], [AutomationMode::Automatic, false]] as [$mode, $isOn]) {
            $this->routeToZenodo($mode);
            $this->settings()->set($this->journal->getId(), 'autoReserve', $isOn);
            $submission = $this->createArticle();
            app(Autopilot::class)->onMilestone($submission, 'production');
            $this->publishInOjs($submission);
            $this->assertSame([], $this->records($submission));
        }
        $this->assertSame([], $this->zenodo->log);
    }

    public function testTheMilestoneIsTheOneTheJournalChose(): void
    {
        $this->routeToZenodo(AutomationMode::Assisted);
        $this->settings()->set($this->journal->getId(), 'autoReserve', true);
        $submission = $this->createArticle();
        app(Autopilot::class)->onMilestone($submission, 'accept');
        $this->assertSame([], $this->records($submission));
        $this->settings()->set($this->journal->getId(), 'reserveAt', 'accept');
        app(Autopilot::class)->onMilestone($submission, 'accept');
        $this->assertCount(1, $this->records($submission));
    }

    //
    // Changes after publication
    //

    public function testAMetadataCorrectionIsSentAndTheDoiStays(): void
    {
        [$submission, $record] = $this->depositedArticle();
        $doi = $record->doi;
        Repo::publication()->edit($this->article($submission), ['title' => ['en' => 'On the unreliability of tests']]);
        $this->assertSame('synchronization_required', $record->refresh()->workflow_status->value);
        $this->assertSame('succeeded', $this->perform(Operation::Update, $record)->status->value);
        $this->drain();
        $published = $this->zenodo->published();
        $this->assertCount(1, $published);
        $this->assertSame('On the unreliability of tests', $published[0]['body']['metadata']['title']);
        $this->assertSame($doi, $published[0]['doi']);
        $this->assertSame('verified', $record->refresh()->workflow_status->value);
    }

    public function testChangedFilesOfAPublishedRecordAreAPersonsTask(): void
    {
        [$submission, $record] = $this->depositedArticle();
        $files = $this->zenodo->published()[0]['files'];
        $this->addGalley($submission, $this->pdf('a new version of the text'), label: 'PDF2');
        $this->perform(Operation::Update, $record);
        $this->assertContains(ManualTasks::FILES_CHANGED, $this->openTasks($record));
        $this->assertSame('changed', $record->refresh()->file_status->value);
        $this->assertSame($files, $this->zenodo->published()[0]['files'], 'The files that were published stay');
    }

    public function testUnpublishingInOjsLeavesTheRecordAndTellsAPerson(): void
    {
        [$submission, $record] = $this->depositedArticle();
        $this->requestInJournal();
        Repo::publication()->unpublish($this->article($submission));
        $this->drain();
        $this->assertSame([ManualTasks::UNPUBLISHED], $this->openTasks($record));
        $this->assertCount(1, $this->zenodo->published());
        $this->publishInOjs($submission);
        $this->assertSame([], $this->openTasks($record), 'Publishing it again settles the task');
    }

    public function testDeletingInOjsNeverDeletesTheRecord(): void
    {
        [$submission, $record] = $this->depositedArticle();
        Repo::submission()->delete(Repo::submission()->get($submission->getId()));
        $this->drain();
        $record->refresh();
        $this->assertSame('deleted', $record->ojs_status);
        $this->assertContains(ManualTasks::ARTICLE_DELETED, $this->openTasks($record));
        $this->assertCount(1, $this->zenodo->published());
        $this->assertNotContains('DELETE', array_column(array_filter($this->zenodo->log, fn ($call) => str_starts_with($call['path'], 'records/' . $record->zenodo_record_id)), 'method'));
    }

    //
    // Versions
    //

    private function publishNewVersion(Submission $submission, bool $clearsDoi): Submission
    {
        $this->requestInJournal();
        $versionId = Repo::publication()->version($this->article($submission));
        $version = Repo::publication()->get($versionId);
        $this->assertSame($clearsDoi, !$version->getDoi());
        return Repo::submission()->get($submission->getId());
    }

    public function testOneDoiForAllVersions(): void
    {
        [$submission, $record] = $this->depositedArticle();
        $submission = $this->publishNewVersion($submission, false);
        $latest = $submission->getLatestPublication();
        Repo::publication()->edit($latest, ['issueId' => $this->issueId, 'title' => ['en' => 'Second version']]);
        Repo::publication()->publish(Repo::publication()->get($latest->getId()));
        $this->drain();
        $records = $this->records($submission);
        $this->assertCount(1, $records);
        $this->assertSame($latest->getId(), $records[0]->publication_id, 'The record goes with the newest version');
        $this->assertSame('synchronization_required', $records[0]->workflow_status->value);
        $this->perform(Operation::Update, $records[0]);
        $this->assertCount(1, $this->zenodo->published());
        $this->assertSame('Second version', $this->zenodo->published()[0]['body']['metadata']['title']);
    }

    public function testAVersionWithADoiOfItsOwnIsLinkedToTheEarlierOne(): void
    {
        app()->get('context')->edit($this->journal, [\PKP\context\Context::SETTING_DOI_VERSIONING => true], \APP\core\Application::get()->getRequest());
        $this->journal = \APP\core\Application::getContextDAO()->getById($this->journal->getId());
        [$submission, $first] = $this->depositedArticle();
        $submission = $this->publishNewVersion($submission, true);
        $latest = $submission->getLatestPublication();
        $second = app(\APP\plugins\generic\psgZenodo\classes\sync\RecordStore::class)->findOrCreate($submission, $latest, $first->environment, DepositRecord::PURPOSE_PRIMARY);
        $job = $this->perform(Operation::Reserve, $second);
        $this->assertSame('succeeded', $job->status->value, (string) $job->last_error);
        $second->refresh();
        $this->assertNotSame($first->doi, $second->doi);
        $this->assertSame($first->doi, Repo::publication()->get($first->publication_id)->getDoi(), 'The first version keeps its DOI');
        $this->assertSame($second->doi, Repo::publication()->get($latest->getId())->getDoi());
        $drafts = $this->zenodo->drafts();
        $links = array_values(array_filter($drafts[0]['draftBody']['metadata']['related_identifiers'], fn ($entry) => $entry['relation_type']['id'] === 'isnewversionof'));
        $isZenodoVersion = $drafts[0]['parent'] === $this->zenodo->published()[0]['parent'];
        $this->assertTrue($isZenodoVersion || ($links[0]['identifier'] ?? null) === $first->doi);
    }

    //
    // Notices
    //

    public function testARetractionStaysVisibleEverywhere(): void
    {
        [$submission, $record] = $this->depositedArticle();
        $notice = app(NoticeService::class)->create($submission, NoticeType::RetractionNotice, 'The data were wrong.', '2026-03-01', null, null, 1);
        $record->refresh();
        $this->assertSame('retracted', $record->lifecycle_status->value);
        $this->assertContains(ManualTasks::RETRACTION, $this->openTasks($record));
        $job = $this->perform(Operation::Update, $record);
        $this->assertSame('succeeded', $job->status->value, (string) $job->last_error);
        $published = $this->zenodo->published();
        $this->assertCount(1, $published, 'The record is not deleted');
        $this->assertStringContainsString('RETRACTED', json_encode($published[0]['body']['metadata']['additional_descriptions']));
        $this->assertSame('retracted', $record->refresh()->workflow_status->value);
        $this->assertSame($record->doi, $this->article($submission)->getDoi());

        Repo::publication()->edit($this->article($submission), ['title' => ['en' => 'Retracted: On the reliability of tests']]);
        $this->assertSame('synchronization_required', $record->refresh()->workflow_status->value, 'A retracted article can still be changed');
        $this->perform(Operation::Update, $record);
        $this->assertSame('retracted', $record->refresh()->workflow_status->value);

        app(NoticeService::class)->withdraw($notice, 'It was the wrong article');
        $this->assertSame('withdrawn', $notice->refresh()->status);
        $this->assertSame('current', $record->refresh()->lifecycle_status->value);
        $this->assertSame('synchronization_required', $record->workflow_status->value, 'Zenodo still says that it is retracted');
        $this->assertNotContains(ManualTasks::RETRACTION, $this->openTasks($record), 'Nobody asks Zenodo for a tombstone any more');
        $this->perform(Operation::Update, $record);
        $this->assertStringNotContainsString('RETRACTED', json_encode($this->zenodo->published()[0]['body']['metadata']));
        $this->assertSame('doi_verification_pending', $record->refresh()->workflow_status->value);
    }

    public function testACorrectionWithADoiOfItsOwnIsLinkedBothWays(): void
    {
        [$submission, $record] = $this->depositedArticle();
        [$correction, $correctionRecord] = $this->depositedArticle(['title' => ['en' => 'Correction to: On the reliability of tests']]);
        app(NoticeService::class)->create($submission, NoticeType::CorrectionNotice, 'Table 2 was wrong.', '2026-03-01', $correction->getId(), null, 1);
        $this->perform(Operation::Update, $record);
        $this->perform(Operation::Update, $correctionRecord);
        $relations = [];
        foreach ($this->zenodo->published() as $published) {
            foreach ($published['body']['metadata']['related_identifiers'] as $entry) {
                $relations[$published['doi']][$entry['identifier']] = $entry['relation_type']['id'];
            }
        }
        $this->assertSame('isreferencedby', $relations[$record->doi][$correctionRecord->doi]);
        $this->assertSame('references', $relations[$correctionRecord->doi][$record->doi]);
        $this->assertSame('corrected', $record->refresh()->lifecycle_status->value);
        $this->assertSame('current', $correctionRecord->refresh()->lifecycle_status->value);
    }

    public function testNoticesThatSayTooLittleAreRefused(): void
    {
        $submission = $this->createArticle();
        $foreign = $this->createArticle($other = $this->createJournal(), $this->createSection($other, 'X'));
        foreach ([['', null, null, 'statement'], ['Text', $submission->getId(), null, 'noticeArticle'], ['Text', $foreign->getId(), null, 'noticeArticle'], ['Text', null, 'nonsense', 'doi']] as [$statement, $article, $doi, $code]) {
            try {
                app(NoticeService::class)->create($submission, NoticeType::RetractionNotice, $statement, '2026-03-01', $article, $doi, 1);
                $this->fail("{$code} was accepted");
            } catch (InvalidArgumentException $exception) {
                $this->assertSame($code, $exception->getMessage());
            }
        }
        $this->assertSame(0, SyncJob::where('context_id', $this->journal->getId())->count());
    }
}
