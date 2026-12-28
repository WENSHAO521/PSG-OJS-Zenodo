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
     */
    public function open(DepositRecord $record, string $type, array $params = []): void
    {
        $key = "{$type}:{$record->getKey()}";
        if (ManualTask::where('open_key', $key)->exists()) {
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
