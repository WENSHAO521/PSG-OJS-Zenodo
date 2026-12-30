<?php

/**
 * @file plugins/generic/psgZenodo/classes/lifecycle/ManualTasks.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Opens and closes tasks for people: what the API can not do, or must not do by itself.
 */

namespace APP\plugins\generic\psgZenodo\classes\lifecycle;

use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\ManualTask;
use APP\plugins\generic\psgZenodo\classes\queue\SyncQueue;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use Illuminate\Database\UniqueConstraintViolationException;

class ManualTasks
{
    public const FILES_CHANGED = 'filesChanged';
    /** A record that was there already has other files than OJS. Which are the newer ones is not known. */
    public const FILES_DIFFER = 'filesDiffer';
    public const UNPUBLISHED = 'unpublishedInOjs';
    public const DOI_UNRESOLVED = 'doiUnresolved';
    public const RETRACTION = 'retraction';
    public const ARTICLE_DELETED = 'articleDeleted';
    public const COMMUNITY_DECLINED = 'communityDeclined';

    /**
     * Open a task, unless the same one is open already.
     *
     * @param ?string $state What exactly the task is about, so that the decision of the person who closes it is kept
     */
    public function open(DepositRecord $record, string $type, array $params = [], ?string $state = null): void
    {
        $key = "{$type}:{$record->getKey()}";
        if ($state !== null) {
            $params['state'] = $state;
        }
        if ($task = ManualTask::where('open_key', $key)->first()) {
            if (($task->params['state'] ?? null) !== $state) {
                $task->fill(['params' => $params ?: null])->save();
            }
            return;
        }
        try {
            ManualTask::create([
                'context_id' => $record->context_id,
                'record_id' => $record->getKey(),
                'submission_id' => $record->submission_id,
                'type' => $type,
                'params' => $params ?: null,
                'status' => 'open',
                'open_key' => $key,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another worker opened it a moment ago
        }
    }

    public function close(ManualTask $task, ?int $userId, ?string $resolution): void
    {
        $task->fill([
            'status' => 'done',
            'open_key' => null,
            'closed_by' => $userId,
            'closed_at' => now(),
            'resolution' => $resolution,
        ])->save();
        if ($userId !== null && $task->type === self::FILES_CHANGED) {
            // The task was what kept the record from being verified
            $record = DepositRecord::find($task->record_id);
            if ($record?->isPublished() && $record->workflow_status === WorkflowStatus::ManualReview) {
                app(SyncQueue::class)->add(Operation::Verify, $record, $userId);
            }
        }
    }

    /**
     * Whether the last task of this kind was about the same thing and was closed by a person.
     */
    public function isDecided(DepositRecord $record, string $type, string $state): bool
    {
        $task = ManualTask::where('record_id', $record->getKey())->where('type', $type)->orderByDesc('task_id')->first();
        return $task?->status === 'done' && $task->closed_by !== null && ($task->params['state'] ?? null) === $state;
    }

    /**
     * Close a task whose cause has gone away.
     */
    public function settle(DepositRecord $record, string $type): void
    {
        $task = ManualTask::where('open_key', "{$type}:{$record->getKey()}")->first();
        if ($task) {
            $this->close($task, null, null);
        }
    }
}
