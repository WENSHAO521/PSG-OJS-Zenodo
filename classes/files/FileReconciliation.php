<?php

/**
 * @file plugins/generic/psgZenodo/classes/files/FileReconciliation.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Detects local file changes after a Zenodo record was published, without changing that record.
 */

namespace APP\plugins\generic\psgZenodo\classes\files;

use APP\plugins\generic\psgZenodo\classes\lifecycle\ManualTasks;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\state\FileStatus;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\plugins\generic\psgZenodo\classes\sync\Article;
use APP\plugins\generic\psgZenodo\classes\sync\RecordStore;
use Throwable;

class FileReconciliation
{
    public function __construct(
        private readonly FileCollector $collector,
        private readonly ManualTasks $tasks,
        private readonly RecordStore $records
    ) {
    }

    /** Whether the files of an article whose record was connected with other files have changed since they were compared. */
    public function hasNewFiles(DepositRecord $record, Article $article): bool
    {
        if ($record->files_hash !== null || !$article->isPublished()) {
            return false;
        }
        try {
            $files = $this->collector->collect($article->submission, $article->publication, $article->context);
        } catch (Throwable) {
            return false;
        }
        if (!$files || $this->collector->isBlocked()) {
            return false;
        }
        $known = $record->files()->pluck('sha256')->all();
        $now = array_map(fn (LocalFile $file) => $file->sha256, $files);
        // One that was taken away can make the difference too, also one of two that look the same
        sort($known);
        sort($now);
        return $now !== $known;
    }

    /** True if the currently public OJS files differ or cannot be checked, and no person has said that this is fine. */
    public function check(DepositRecord $record, Article $article): bool
    {
        // A historically linked record may not have a known matching file snapshot.
        if (!$article->isPublished() || $record->files_hash === null) {
            return false;
        }

        try {
            $files = $this->collector->collect($article->submission, $article->publication, $article->context);
            $blocked = $this->collector->isBlocked();
            $problems = array_map(fn (FileProblem $problem) => "{$problem->code} {$problem->file}", $this->collector->problems());
        } catch (Throwable) {
            // A missing/unreadable local file cannot be called verified. Do not abort the scan.
            $files = [];
            $blocked = true;
            $problems = ['unreadable'];
        }
        if (!$blocked && FileCollector::hash($files) === $record->files_hash) {
            if ($record->file_status === FileStatus::Changed) {
                $record->fill(['file_status' => FileStatus::Verified])->save();
                $this->tasks->settle($record, ManualTasks::FILES_CHANGED);
            }
            return false;
        }

        // Do not conceal a remote checksum mismatch with a lower-priority local change.
        if ($record->file_status !== FileStatus::Mismatch) {
            $record->fill(['file_status' => FileStatus::Changed])->save();
        }
        // The files of a published record can not be replaced. Whoever closed the task about exactly
        // these files has decided to leave it at that.
        $state = FileCollector::hash($files) . ($blocked ? ' ' . hash('sha256', implode("\n", $problems)) : '');
        if ($this->tasks->isDecided($record, ManualTasks::FILES_CHANGED, $state)) {
            return false;
        }
        if ($record->workflow_status === WorkflowStatus::Verified) {
            $this->records->move($record, WorkflowStatus::ManualReview);
        }
        $names = array_map(fn (LocalFile $file) => $file->key, $files);
        $this->tasks->open($record, ManualTasks::FILES_CHANGED, ['files' => $names ?: ['—']], $state);
        return true;
    }
}
