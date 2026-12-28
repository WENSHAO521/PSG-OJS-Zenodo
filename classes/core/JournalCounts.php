<?php

/**
 * @file plugins/generic/psgZenodo/classes/core/JournalCounts.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief How many records of a journal are in which state, and what waits for a person.
 */

namespace APP\plugins\generic\psgZenodo\classes\core;

use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\ManualTask;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;

class JournalCounts
{
    /**
     * @return array<string, int>
     */
    public function of(int $contextId, Environment $environment): array
    {
        $records = fn () => DepositRecord::where('context_id', $contextId)->where('environment', $environment->value);
        $jobs = fn (string ...$statuses) => SyncJob::where('context_id', $contextId)
            ->where('environment', $environment->value)
            ->whereIn('status', $statuses)
            ->count();
        return [
            'published' => $records()->where('record_status', 'published')->count(),
            'reserved' => $records()->whereIn('doi_status', ['reserved', 'assigned'])->where('record_status', 'draft')->count(),
            'waiting' => $jobs('queued', 'running', 'retry_scheduled'),
            'failed' => $jobs('failed', 'dead'),
            'review' => $records()->where('workflow_status', WorkflowStatus::ManualReview->value)->count(),
            'unresolved' => $records()->where('doi_status', 'unresolved')->count(),
            'files' => $records()->whereIn('file_status', ['mismatch', 'changed', 'blocked'])->count(),
            'outdated' => $records()->where('workflow_status', WorkflowStatus::SyncRequired->value)->count(),
            'tasks' => ManualTask::where('context_id', $contextId)->where('status', 'open')->count(),
        ];
    }
}
