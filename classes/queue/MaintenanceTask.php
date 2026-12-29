<?php

/**
 * @file plugins/generic/psgZenodo/classes/queue/MaintenanceTask.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Scheduled task: picks up interrupted and waiting jobs, follows up on checks, and compares records with OJS.
 */

namespace APP\plugins\generic\psgZenodo\classes\queue;

use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\lifecycle\Reminders;
use APP\plugins\generic\psgZenodo\classes\migration\SchemaMigration;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\HistoryEntry;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\state\JobStatus;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\plugins\generic\psgZenodo\classes\sync\Reconciler;
use PKP\scheduledTask\ScheduledTask;

class MaintenanceTask extends ScheduledTask
{
    public function getName(): string
    {
        return __('plugins.generic.psgZenodo.maintenance.name');
    }

    protected function executeActions(): bool
    {
        if (SchemaMigration::currentVersion() === 0) {
            return true;
        }
        $reclaimed = $this->reclaim();
        $dispatched = $this->dispatchDue();
        $reconciler = app(Reconciler::class);
        $outdated = $reconciler->run();
        $reconciler->followUp();
        $mails = app(Reminders::class)->send();
        $this->prune();
        app(Settings::class)->set(0, 'maintainedAt', now()->toIso8601String());
        $this->addExecutionLogEntry("Reclaimed: {$reclaimed}; dispatched: {$dispatched}; out of date: {$outdated}; reminders: {$mails}");
        return true;
    }

    /**
     * Jobs whose worker was killed. What they did on Zenodo is found out when they run again.
     */
    private function reclaim(): int
    {
        $jobs = SyncJob::where('status', JobStatus::Running->value)->where('locked_until', '<', now())->get();
        foreach ($jobs as $job) {
            $expired = fn () => SyncJob::whereKey($job->getKey())
                ->where('status', JobStatus::Running->value)->where('locked_until', '<', now());
            $cancelled = $expired()->where('cancel_requested', true)->update([
                'status' => JobStatus::Cancelled->value,
                'active_key' => null,
                'lock_token' => null,
                'locked_until' => null,
                'last_error_code' => 'cancelled_interrupted',
                'last_error' => __('plugins.generic.psgZenodo.review.jobCancelled'),
                'finished_at' => now(),
            ]);
            if ($cancelled) {
                $record = DepositRecord::find($job->record_id);
                if ($record && !$record->isPublished() && $record->workflow_status->canBecome(WorkflowStatus::ManualReview)) {
                    $record->fill([
                        'workflow_status' => WorkflowStatus::ManualReview,
                        'last_error_code' => 'cancelled_interrupted',
                        'last_error' => __('plugins.generic.psgZenodo.review.jobCancelled'),
                    ])->save();
                }
                continue;
            }
            $isExhausted = $job->attempts >= $job->max_attempts;
            // Re-check the cancellation flag atomically; a manager may have cancelled since
            // the jobs were read. A cancelled interrupted job never returns to the queue.
            $expired()->where('cancel_requested', false)->update([
                'status' => $isExhausted ? JobStatus::Dead->value : JobStatus::RetryScheduled->value,
                'active_key' => $isExhausted ? null : $job->active_key,
                'available_at' => now(),
                'lock_token' => null,
                'locked_until' => null,
                'last_error_code' => 'interrupted',
                'last_error' => __('plugins.generic.psgZenodo.maintenance.interrupted'),
                'finished_at' => $isExhausted ? now() : null,
            ]);
        }
        return $jobs->count();
    }

    /**
     * Jobs that are due but were lost by OJS's queue, or whose delay the queue does not support.
     */
    private function dispatchDue(): int
    {
        $jobs = SyncJob::whereIn('status', [JobStatus::Queued->value, JobStatus::RetryScheduled->value])
            ->where('available_at', '<', now()->subMinutes(5))
            ->limit(200)
            ->get();
        foreach ($jobs as $job) {
            app(SyncQueue::class)->dispatch($job);
        }
        return $jobs->count();
    }

    /**
     * Old API calls are of no more use. State changes, errors and the audit log are kept.
     */
    private function prune(): void
    {
        $days = max(30, app(Settings::class)->get(0, 'historyRetentionDays'));
        HistoryEntry::where('kind', 'api')->where('created_at', '<', now()->subDays($days))->limit(5000)->delete();
    }
}
