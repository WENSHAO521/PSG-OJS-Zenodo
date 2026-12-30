<?php

/**
 * @file plugins/generic/psgZenodo/classes/queue/JobExecutor.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Runs a job: claims it, carries out its operation, and decides what a failure means.
 */

namespace APP\plugins\generic\psgZenodo\classes\queue;

use APP\plugins\generic\psgZenodo\classes\api\ApiException;
use APP\plugins\generic\psgZenodo\classes\api\ErrorKind;
use APP\plugins\generic\psgZenodo\classes\audit\AuditLogger;
use APP\plugins\generic\psgZenodo\classes\core\ActingUser;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\models\Connection;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\security\Redactor;
use APP\plugins\generic\psgZenodo\classes\state\JobStatus;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\plugins\generic\psgZenodo\classes\sync\NeedsReview;
use APP\plugins\generic\psgZenodo\classes\sync\RecordStore;
use APP\plugins\generic\psgZenodo\classes\sync\RetryLater;
use APP\plugins\generic\psgZenodo\classes\sync\Synchronizer;
use Throwable;

class JobExecutor
{
    private const LOCK_SECONDS = 1800;
    private const FIRST_DELAY = 60;
    private const LONGEST_DELAY = 21600;

    public function __construct(
        private readonly Synchronizer $synchronizer,
        private readonly RecordStore $records,
        private readonly SyncQueue $queue,
        private readonly Settings $settings,
        private readonly AuditLogger $audit
    ) {
    }

    /**
     * Run a job if it is due and nobody else is running it.
     */
    public function run(int $jobId): void
    {
        $job = $this->claim($jobId);
        if (!$job) {
            return;
        }
        $record = DepositRecord::find($job->record_id);
        if (!$record) {
            $this->finish($job, JobStatus::Failed, 'no_record', 'The record of this job no longer exists');
            return;
        }
        if ($job->context_id !== $record->context_id || $job->environment !== $record->environment) {
            $this->finish($job, JobStatus::Failed, 'job_record_mismatch', __('plugins.generic.psgZenodo.review.environmentChanged'));
            return;
        }

        $this->records->forJob($job->getKey());
        try {
            ActingUser::run($job->requested_by, fn () => $this->records->locked(
                $record,
                fn (DepositRecord $locked) => $this->synchronizer->run($job->operation, $locked, $job->payload ?? [])
            ));
            $record->refresh()->fill(['last_error_code' => null, 'last_error' => null])->save();
            $this->finish($job, JobStatus::Succeeded);
            if ($job->operation !== Operation::Verify && $job->operation !== Operation::Communities) {
                ActingUser::run($job->requested_by, fn () => $this->audit->log(
                    $job->context_id,
                    'job.' . $job->operation->value,
                    'record',
                    $record->getKey(),
                    ['job' => $job->getKey(), 'doi' => $record->doi, 'environment' => $record->environment->value]
                ));
            }
        } catch (Throwable $exception) {
            $this->fail($job, $record->refresh(), $exception);
        } finally {
            $this->records->forJob(null);
        }
    }

    /**
     * Seconds until the next attempt: twice as long each time, with some chance in it so that jobs
     * that failed together do not come back together.
     */
    public static function backoff(int $attempt): int
    {
        $delay = min(self::LONGEST_DELAY, self::FIRST_DELAY * 2 ** max(0, $attempt - 1));
        return (int) round($delay * (0.8 + mt_rand(0, 40) / 100));
    }

    /**
     * Take the job in one statement, so that two workers can not both have it.
     */
    private function claim(int $jobId): ?SyncJob
    {
        $token = bin2hex(random_bytes(16));
        $isClaimed = SyncJob::whereKey($jobId)
            ->whereIn('status', [JobStatus::Queued->value, JobStatus::RetryScheduled->value])
            ->where('available_at', '<=', now())
            ->update([
                'status' => JobStatus::Running->value,
                'lock_token' => $token,
                'locked_until' => now()->addSeconds(self::LOCK_SECONDS),
                'started_at' => now(),
            ]);
        if (!$isClaimed) {
            return null;
        }
        SyncJob::whereKey($jobId)->increment('attempts');
        return SyncJob::find($jobId);
    }

    private function fail(SyncJob $job, DepositRecord $record, Throwable $exception): void
    {
        [$code, $message] = match (true) {
            $exception instanceof ApiException => [$exception->errorCode(), $this->describe($exception)],
            $exception instanceof NeedsReview => ['review_' . $exception->reason, $exception->getMessage()],
            $exception instanceof RetryLater => ['later', $exception->getMessage()],
            default => ['internal', get_class($exception) . ': ' . $exception->getMessage()],
        };
        $message = Redactor::clean($message, 2000);
        if ($code === 'internal') {
            error_log('PSG Zenodo: job ' . $job->getKey() . ' failed: ' . Redactor::clean($exception->getMessage()) . "\n" . $exception->getTraceAsString());
        }

        $delay = $this->retryDelay($job, $exception);
        $isWaiting = $exception instanceof RetryLater && !$exception->countsAsAttempt;
        $isAllowed = $isWaiting || ($this->settings->get($job->context_id, 'autoRetry') && $job->attempts < $job->max_attempts);
        $isCancelled = (bool) SyncJob::whereKey($job->getKey())->value('cancel_requested');

        if ($delay !== null && $isAllowed && !$isCancelled) {
            $job->fill([
                'status' => JobStatus::RetryScheduled,
                'available_at' => now()->addSeconds($delay),
                'attempts' => $isWaiting ? $job->attempts - 1 : $job->attempts,
                'lock_token' => null,
                'locked_until' => null,
                'last_error_code' => $code,
                'last_error' => $message,
            ])->save();
            $this->queue->dispatch($job, $delay);
            if (!$isWaiting) {
                $this->interrupt($record, WorkflowStatus::RetryScheduled, $code, $message, $job->operation);
            }
            return;
        }

        $status = match (true) {
            $isCancelled => JobStatus::Cancelled,
            $delay !== null => JobStatus::Dead,
            default => JobStatus::Failed,
        };
        $this->finish($job, $status, $code, $message);
        $needsPerson = $exception instanceof NeedsReview
            || $record->hasUncertainCreation()
            || $isCancelled
            || ($exception instanceof ApiException && $exception->outcomeUnknown);
        $this->interrupt($record, $needsPerson ? WorkflowStatus::ManualReview : WorkflowStatus::Failed, $code, $message, $job->operation);

        ActingUser::run($job->requested_by, fn () => $this->audit->log(
            $job->context_id,
            'job.' . $job->operation->value,
            'record',
            $record->getKey(),
            ['job' => $job->getKey(), 'code' => $code, 'message' => $message, 'attempts' => $job->attempts],
            AuditLogger::FAILURE
        ));
        if ($exception instanceof ApiException && $exception->kind === ErrorKind::Unauthorized) {
            $this->reportToken($job, $message);
        }
    }

    /**
     * When to try again, or null when trying again can not help.
     */
    private function retryDelay(SyncJob $job, Throwable $exception): ?int
    {
        return match (true) {
            $exception instanceof RetryLater => $exception->seconds,
            $exception instanceof ApiException => $exception->kind->isRetryable()
                ? max($exception->retryAfter ?? 0, self::backoff($job->attempts))
                : null,
            // Another worker changed the same row, or the database went away for a moment
            $exception instanceof \Illuminate\Database\QueryException => self::backoff($job->attempts),
            default => null,
        };
    }

    /**
     * Show the problem on the record. Checks that run after publication do not change the state of
     * a record that is published: the DOI is registered whatever they find.
     */
    private function interrupt(DepositRecord $record, WorkflowStatus $status, string $code, string $message, Operation $operation): void
    {
        $changes = ['last_error_code' => $code, 'last_error' => $message];
        if ($record->isPublished() && $record->workflow_status !== WorkflowStatus::RetryScheduled && in_array($code, ['review_environmentChanged', 'review_jobCancelled'], true)) {
            // The job was stopped, by a person or because the journal was paused. Nothing is wrong with the
            // record: what is due stays due, and the daily comparison finds an update that was not finished.
            $this->records->history($record, 'error', message: $message);
            return;
        }
        $isCheck = $operation === Operation::Communities
            || ($operation === Operation::Verify && $status !== WorkflowStatus::ManualReview);
        if (($record->isPublished() && $isCheck) || !$record->workflow_status->canBecome($status)) {
            $record->fill($changes)->save();
            $this->records->history($record, 'error', message: $message);
            return;
        }
        $this->records->move($record, $status, $message, $changes);
    }

    private function finish(SyncJob $job, JobStatus $status, ?string $code = null, ?string $message = null): void
    {
        $job->fill([
            'status' => $status,
            'active_key' => null,
            'lock_token' => null,
            'locked_until' => null,
            'last_error_code' => $code,
            'last_error' => $message,
            'finished_at' => now(),
        ])->save();
    }

    private function describe(ApiException $exception): string
    {
        $fields = array_map(
            fn (array $error) => trim($error['field'] . ': ' . implode(' ', $error['messages']), ': '),
            $exception->errors
        );
        return implode(' | ', [$exception->getMessage(), ...$fields]);
    }

    /**
     * Mark the connection, so that every page of the plugin can say that the token has to be replaced.
     */
    private function reportToken(SyncJob $job, string $message): void
    {
        Connection::whereIn('context_id', [$job->context_id, 0])
            ->where('environment', $job->environment->value)
            ->whereNotNull('token_ciphertext')
            ->orderByDesc('context_id')
            ->limit(1)
            ->get()
            ->each(fn (Connection $connection) => $connection->fill(['status' => 'invalid', 'last_error' => mb_substr($message, 0, 900)])->save());
    }
}
