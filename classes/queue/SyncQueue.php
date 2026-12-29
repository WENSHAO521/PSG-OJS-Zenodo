<?php

/**
 * @file plugins/generic/psgZenodo/classes/queue/SyncQueue.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The plugin's own list of jobs. OJS's queue runs them; this table keeps their retries, failures and history.
 */

namespace APP\plugins\generic\psgZenodo\classes\queue;

use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\state\JobStatus;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\plugins\generic\psgZenodo\jobs\RunSyncJob;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

class SyncQueue
{
    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * Queue an operation on a record. The same operation is queued once: asking again while it
     * waits or runs gives back the job there already is.
     */
    public function add(
        Operation $operation,
        DepositRecord $record,
        ?int $userId = null,
        array $payload = [],
        ?string $batchId = null,
        int $delay = 0
    ): SyncJob {
        $key = "{$operation->value}:{$record->getKey()}";
        $existing = SyncJob::where('active_key', $key)->first();
        if ($existing) {
            return $existing;
        }
        try {
            $job = SyncJob::create([
                'context_id' => $record->context_id,
                'record_id' => $record->getKey(),
                'environment' => $record->environment,
                'operation' => $operation,
                'status' => JobStatus::Queued,
                'active_key' => $key,
                'batch_id' => $batchId,
                'payload' => $payload ?: null,
                'max_attempts' => max(1, $this->settings->get($record->context_id, 'maxAttempts')),
                'available_at' => now()->addSeconds($delay),
                'requested_by' => $userId,
            ])->refresh();
        } catch (UniqueConstraintViolationException) {
            return SyncJob::where('active_key', $key)->first() ?? $this->add($operation, $record, $userId, $payload, $batchId, $delay);
        }
        $this->dispatch($job, $delay);
        return $job;
    }

    /** Marks the jobs that were started together */
    public static function newBatchId(): string
    {
        return date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    }

    /**
     * Hand a job to OJS's queue. When that fails, the scheduled task hands it over later.
     */
    public function dispatch(SyncJob $job, int $delay = 0): void
    {
        try {
            $run = new RunSyncJob($job->getKey());
            dispatch($delay > 0 ? $run->delay($delay) : $run);
        } catch (Throwable $exception) {
            error_log('PSG Zenodo: a job could not be handed to the queue: ' . $exception->getMessage());
        }
    }

    /**
     * Try a job again that failed or ran out of attempts.
     */
    public function retry(SyncJob $job, ?int $userId): bool
    {
        $key = "{$job->operation->value}:{$job->record_id}";
        if ($job->status->isActive() || !$this->settings->mayRunJob($job->context_id, $job->environment) || SyncJob::where('active_key', $key)->exists()) {
            return false;
        }
        $job->fill([
            'status' => JobStatus::Queued,
            'active_key' => $key,
            'attempts' => 0,
            'cancel_requested' => false,
            'available_at' => now(),
            'finished_at' => null,
            'requested_by' => $userId,
        ])->save();
        $this->dispatch($job);
        return true;
    }

    /**
     * Cancel a job. One that is running stops before its next step that can be stopped.
     */
    public function cancel(SyncJob $job): bool
    {
        $isCancelled = SyncJob::whereKey($job->getKey())
            ->whereIn('status', [JobStatus::Queued->value, JobStatus::RetryScheduled->value])
            ->update([
                'status' => JobStatus::Cancelled->value,
                'active_key' => null,
                'finished_at' => now(),
            ]);
        if ($isCancelled) {
            DepositRecord::whereKey($job->record_id)
                ->where('workflow_status', WorkflowStatus::RetryScheduled->value)
                ->update(['workflow_status' => WorkflowStatus::ManualReview->value]);
            return true;
        }
        return (bool) SyncJob::whereKey($job->getKey())
            ->where('status', JobStatus::Running->value)
            ->update(['cancel_requested' => true]);
    }

    /**
     * Cancel everything that waits for a record.
     */
    public function cancelAll(DepositRecord $record): void
    {
        SyncJob::where('record_id', $record->getKey())
            ->whereNotNull('active_key')
            ->get()
            ->each(fn (SyncJob $job) => $this->cancel($job));
    }
}
