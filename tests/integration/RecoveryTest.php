<?php

/**
 * @file plugins/generic/psgZenodo/tests/integration/RecoveryTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Lost answers, refusals and repeated requests must never lead to a second record or a second DOI.
 */

namespace APP\plugins\generic\psgZenodo\tests\integration;

use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\queue\MaintenanceTask;
use APP\plugins\generic\psgZenodo\classes\queue\SyncQueue;
use APP\plugins\generic\psgZenodo\classes\state\JobStatus;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\RecordStatus;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\plugins\generic\psgZenodo\classes\sync\RecordStore;
use APP\plugins\generic\psgZenodo\classes\sync\RetryLater;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use APP\submission\Submission;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\submission\PKPSubmission;

#[CoversNothing]
class RecoveryTest extends ZenodoTestCase
{
    /**
     * An article that is published in OJS and has a reserved DOI.
     *
     * @return array{Submission, DepositRecord}
     */
    private function readyArticle(): array
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $this->perform(Operation::Reserve, $record);
        $this->addGalley($submission, $this->pdf($record->refresh()->doi));
        return [$this->publishInOjs($submission), $record->refresh()];
    }

    public static function everyWrite(): array
    {
        return [
            'draft created' => ['POST', '#^records$#'],
            'DOI reserved' => ['POST', '#/draft/pids/doi$#'],
            'metadata saved' => ['PUT', '#^records/\d+/draft$#'],
            'file announced' => ['POST', '#/draft/files$#'],
            'file sent' => ['PUT', '#/content$#'],
            'file committed' => ['POST', '#/commit$#'],
            'record published' => ['POST', '#/actions/publish$#'],
        ];
    }

    /** Case 10: the work was done on Zenodo, but the answer never came */
    #[DataProvider('everyWrite')]
    public function testLostAnswerNeverMakesASecondRecord(string $method, string $pattern): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $this->addGalley($submission, $this->pdf('no doi yet'));
        $submission = $this->publishInOjs($submission);
        $this->settings()->set($this->journal->getId(), 'requireDoiCheck', false);
        $this->zenodo->fail($method, $pattern, 'lost');
        // The search is behind when the first retry looks
        $this->zenodo->searchDelay = 1;

        $record = $this->record($submission);
        $job = $this->perform(Operation::Publish, $record);
        $this->assertSame(JobStatus::RetryScheduled, $job->status, (string) $job->last_error);
        $this->drain();

        $record->refresh();
        $this->assertSame(WorkflowStatus::Verified, $record->workflow_status, (string) $record->last_error);
        $this->assertCount(1, $this->zenodo->state['records']);
        $this->assertCount(1, $this->zenodo->published());
        $this->assertSame($this->zenodo->published()[0]['doi'], $this->article($submission)->getDoi());
    }

    public static function temporaryErrors(): array
    {
        return array_map(fn (int $status) => [$status], [500, 502, 503, 504, 408, 429]);
    }

    #[DataProvider('temporaryErrors')]
    public function testTemporaryErrorsAreTriedAgain(int $status): void
    {
        [, $record] = $this->readyArticle();
        $this->zenodo->fail('POST', '#/actions/publish$#', $status);

        $job = $this->perform(Operation::Publish, $record);

        $this->assertSame(JobStatus::RetryScheduled, $job->status);
        $this->assertSame("http_{$status}", $job->last_error_code);
        $this->assertSame(WorkflowStatus::RetryScheduled, $record->refresh()->workflow_status);
        $this->drain();
        $this->assertSame(WorkflowStatus::Verified, $record->refresh()->workflow_status);
        $this->assertNull($record->last_error);
        $this->assertCount(1, $this->zenodo->published());
    }

    public function testRetryAfterIsObeyed(): void
    {
        [, $record] = $this->readyArticle();
        $this->zenodo->fail('POST', '#/actions/publish$#', ['status' => 429, 'headers' => ['Retry-After' => '7200']]);

        $job = $this->perform(Operation::Publish, $record);

        $this->assertGreaterThanOrEqual(7190, now()->diffInSeconds($job->available_at));
        // Asking again before that time does nothing
        $calls = count($this->zenodo->log);
        $this->attempt($job);
        $this->assertCount($calls, $this->zenodo->log);
    }

    public static function permanentErrors(): array
    {
        return [
            400 => [400, JobStatus::Failed, WorkflowStatus::ManualReview],
            403 => [403, JobStatus::Failed, WorkflowStatus::Failed],
            404 => [404, JobStatus::Failed, WorkflowStatus::Failed],
            409 => [409, JobStatus::Failed, WorkflowStatus::ManualReview],
            422 => [422, JobStatus::Failed, WorkflowStatus::ManualReview],
        ];
    }

    #[DataProvider('permanentErrors')]
    public function testRefusalsAreNotRepeated(int $status, JobStatus $jobStatus, WorkflowStatus $workflowStatus): void
    {
        [, $record] = $this->readyArticle();
        $this->zenodo->fail('POST', '#/actions/publish$#', $status);

        $job = $this->perform(Operation::Publish, $record);

        $this->assertSame($jobStatus, $job->status);
        $this->assertSame($workflowStatus, $record->refresh()->workflow_status);
        $this->assertNull($job->active_key);
        $this->assertNotEmpty($record->last_error);
        $this->assertCount(0, $this->zenodo->published());
    }

    public function testStopsAfterTheAllowedNumberOfAttempts(): void
    {
        [, $record] = $this->readyArticle();
        $this->settings()->set($this->journal->getId(), 'maxAttempts', 3);
        $this->zenodo->fail('POST', '#/actions/publish$#', 503, 100);

        $job = app(SyncQueue::class)->add(Operation::Publish, $record);
        $this->drain();

        $job->refresh();
        $this->assertSame(JobStatus::Dead, $job->status);
        $this->assertSame(3, $job->attempts);
        // A gateway error can hide a publication, so a person has to look
        $this->assertSame(WorkflowStatus::ManualReview, $record->refresh()->workflow_status);

        // And a person can start it again
        $this->zenodo->faults = [];
        $this->assertTrue(app(SyncQueue::class)->retry($job, $this->manager->getId()));
        $this->drain();
        $this->assertSame(WorkflowStatus::Verified, $record->refresh()->workflow_status);
    }

    public function testNoRetryWhenTheJournalTurnedItOff(): void
    {
        [, $record] = $this->readyArticle();
        $this->settings()->set($this->journal->getId(), 'autoRetry', false);
        $this->zenodo->fail('POST', '#/actions/publish$#', 500);
        $this->assertSame(JobStatus::Dead, $this->perform(Operation::Publish, $record)->status);
    }

    /** Case 9 */
    public function testAskingTwiceQueuesOnce(): void
    {
        [, $record] = $this->readyArticle();
        $queue = app(SyncQueue::class);
        $first = $queue->add(Operation::Publish, $record);
        $second = $queue->add(Operation::Publish, $record);
        $this->assertSame($first->getKey(), $second->getKey());

        $this->drain();
        $queue->add(Operation::Publish, $record);
        $this->drain();
        $this->assertCount(1, $this->zenodo->published());
        $this->assertCount(1, array_filter($this->zenodo->log, fn (array $call) => str_ends_with($call['path'], 'actions/publish')));
    }

    /** Zenodo published, and then something went wrong on this side */
    public function testPublishedOnZenodoButNotRecordedHere(): void
    {
        [$submission, $record] = $this->readyArticle();
        $this->perform(Operation::Publish, $record);
        // As if everything after the publish call had been rolled back
        $record->refresh()->fill([
            'workflow_status' => WorkflowStatus::Publishing,
            'record_status' => RecordStatus::Draft,
            'zenodo_record_id' => null,
            'published_at' => null,
        ])->save();
        SyncJob::where('record_id', $record->getKey())->delete();

        $job = $this->perform(Operation::Publish, $record);

        $this->assertSame(JobStatus::Succeeded, $job->status, (string) $job->last_error);
        $this->assertSame(RecordStatus::Published, $record->refresh()->record_status);
        $this->assertCount(1, $this->zenodo->state['records']);
        $this->assertSame($record->doi, $this->article($submission)->getDoi());
    }

    public function testADeletedDraftWithADoiIsNotReplaced(): void
    {
        [, $record] = $this->readyArticle();
        $this->zenodo->state['records'][$record->zenodo_draft_id]['deleted'] = true;

        $job = $this->perform(Operation::Publish, $record);

        $this->assertSame('review_draftGone', $job->last_error_code);
        $this->assertSame(WorkflowStatus::ManualReview, $record->refresh()->workflow_status);
        $this->assertCount(1, $this->zenodo->state['records']);
    }

    /** Case 11 */
    public function testInvalidTokenIsReported(): void
    {
        [, $record] = $this->readyArticle();
        $this->zenodo->token = 'another-token-0123456789';

        $job = $this->perform(Operation::Publish, $record);

        $this->assertSame(JobStatus::Failed, $job->status);
        $this->assertSame('http_403', $job->last_error_code);
        $connection = \APP\plugins\generic\psgZenodo\classes\models\Connection::where('context_id', $this->journal->getId())->first();
        $this->assertSame('invalid', $connection->status);
        $this->assertStringNotContainsString('test-token', json_encode([$job->toArray(), $connection->toArray(), $record->refresh()->toArray()]));
    }

    public function testAnotherWorkerIsNotDisturbed(): void
    {
        [, $record] = $this->readyArticle();
        app(RecordStore::class)->locked($record, function () use ($record) {
            $job = $this->perform(Operation::Publish, DepositRecord::find($record->getKey()));
            $this->assertSame(JobStatus::RetryScheduled, $job->status);
            // Waiting is not an attempt
            $this->assertSame(0, $job->attempts);
            $this->expectException(RetryLater::class);
            app(RecordStore::class)->locked(DepositRecord::find($record->getKey()), fn () => $this->fail('Two workers had the same record'));
        });
    }

    public function testAnInterruptedWorkerIsReplaced(): void
    {
        [, $record] = $this->readyArticle();
        $job = app(SyncQueue::class)->add(Operation::Publish, $record);
        // The worker took the job and was killed
        $job->fill(['status' => JobStatus::Running, 'attempts' => 1, 'locked_until' => now()->subMinute(), 'lock_token' => 'gone'])->save();
        $record->fill(['lock_token' => 'gone', 'locked_until' => now()->subMinute()])->save();

        (new MaintenanceTask())->execute();

        $this->assertSame(JobStatus::RetryScheduled, $job->refresh()->status);
        $this->drain();
        $this->assertSame(WorkflowStatus::Verified, $record->refresh()->workflow_status);
    }

    /** The worker was killed after it had said that it publishes and before Zenodo heard of it */
    public function testAWorkerThatStopsJustBeforePublishingIsReplaced(): void
    {
        [, $record] = $this->readyArticle();
        $this->perform(Operation::Prepare, $record);
        $job = app(SyncQueue::class)->add(Operation::Publish, $record);
        $job->fill(['status' => JobStatus::Running, 'attempts' => 1, 'locked_until' => now()->subMinute(), 'lock_token' => 'gone'])->save();
        $record->refresh()->fill(['workflow_status' => WorkflowStatus::Publishing, 'lock_token' => 'gone', 'locked_until' => now()->subMinute()])->save();

        (new MaintenanceTask())->execute();
        $this->drain();

        $this->assertSame(JobStatus::Succeeded, $job->refresh()->status, (string) $job->last_error);
        $this->assertSame(WorkflowStatus::Verified, $record->refresh()->workflow_status);
        $this->assertCount(1, $this->zenodo->published());
    }

    public function testUnpublishDuringUploadStopsZenodoPublication(): void
    {
        [, $record] = $this->readyArticle();
        $this->zenodo->afterRequest = function (string $method, string $path) use ($record) {
            if ($method === 'POST' && str_ends_with($path, '/commit')) {
                // A concurrent OJS request changes the authoritative publication row.
                DB::table('publications')->where('publication_id', $record->publication_id)->update(['status' => PKPSubmission::STATUS_QUEUED]);
            }
        };
        $job = $this->perform(Operation::Publish, $record);
        $this->assertSame('review_notPublishedInOjs', $job->last_error_code);
        $this->assertCount(0, $this->zenodo->published());
    }

    public function testCancellingARunningJobStopsTheNextWrite(): void
    {
        [, $record] = $this->readyArticle();
        $job = app(SyncQueue::class)->add(Operation::Publish, $record);
        $this->zenodo->afterRequest = function (string $method, string $path) use ($job) {
            if ($method === 'POST' && str_ends_with($path, '/commit')) {
                app(SyncQueue::class)->cancel($job->refresh());
            }
        };
        $this->attempt($job);
        $this->assertSame(JobStatus::Cancelled, $job->refresh()->status);
        $this->assertSame('review_jobCancelled', $job->last_error_code);
        $this->assertCount(0, $this->zenodo->published());
    }

    public function testInterruptedCancelledJobDoesNotRestart(): void
    {
        [, $record] = $this->readyArticle();
        $job = app(SyncQueue::class)->add(Operation::Publish, $record);
        $job->fill(['status' => JobStatus::Running, 'attempts' => 1, 'locked_until' => now()->subMinute(), 'lock_token' => 'gone', 'cancel_requested' => true])->save();
        (new MaintenanceTask())->execute();
        $this->assertSame(JobStatus::Cancelled, $job->refresh()->status);
        $this->assertNull($job->active_key);
        $this->drain();
        $this->assertCount(0, $this->zenodo->published());
    }

    public function testCancellingAWaitingJob(): void
    {
        [, $record] = $this->readyArticle();
        $job = app(SyncQueue::class)->add(Operation::Publish, $record);
        $this->assertTrue(app(SyncQueue::class)->cancel($job));
        Carbon::setTestNow(now()->addHour());
        $this->attempt($job);
        $this->assertSame(JobStatus::Cancelled, $job->refresh()->status);
        $this->assertCount(0, $this->zenodo->published());
    }

    public function testCancellingAReservation(): void
    {
        [$submission, $record] = $this->readyArticle();
        $doi = $record->doi;

        $job = $this->perform(Operation::Cancel, $record);

        $this->assertSame(JobStatus::Succeeded, $job->status, (string) $job->last_error);
        $this->assertSame(WorkflowStatus::Cancelled, $record->refresh()->workflow_status);
        $this->assertNull($record->doi);
        $this->assertNull($this->article($submission)->getDoi());
        $this->assertCount(0, $this->zenodo->drafts());
        $this->assertDatabaseLacksDoi($doi);
    }

    public function testAPublishedRecordCanNotBeCancelled(): void
    {
        [, $record] = $this->depositedArticle();
        $job = $this->perform(Operation::Cancel, $record);
        $this->assertSame('review_alreadyPublished', $job->last_error_code);
        $this->assertCount(1, $this->zenodo->published());
        $this->assertEmpty(array_filter($this->zenodo->log, fn (array $call) => $call['method'] === 'DELETE' && preg_match('#^records/\d+(/draft)?$#', $call['path'])));
    }

    private function assertDatabaseLacksDoi(string $doi): void
    {
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('dois')->where('doi', $doi)->count());
    }
}
