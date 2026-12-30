<?php

/**
 * @file plugins/generic/psgZenodo/classes/sync/Reconciler.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Compares records with OJS from time to time, to catch what no event told about, such as a changed author.
 */

namespace APP\plugins\generic\psgZenodo\classes\sync;

use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\plugins\generic\psgZenodo\classes\doi\RoutingEngine;
use APP\plugins\generic\psgZenodo\classes\files\FileReconciliation;
use APP\plugins\generic\psgZenodo\classes\metadata\MetadataMapper;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\queue\SyncQueue;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\RecordStatus;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use Illuminate\Database\Eloquent\Builder;

class Reconciler
{
    public function __construct(
        private readonly Settings $settings,
        private readonly RoutingEngine $routing,
        private readonly RequestBuilder $bodies,
        private readonly Autopilot $autopilot,
        private readonly SyncQueue $queue,
        private readonly FileReconciliation $files,
        private readonly RecordStore $records
    ) {
    }

    /**
     * Compare the published records that were not looked at for the longest time.
     *
     * @return int How many are out of date
     */
    public function run(int $limit = 25): int
    {
        $found = 0;
        $records = DepositRecord::where('record_status', RecordStatus::Published->value)
            ->where(fn ($query) => $query->whereNotNull('metadata_hash')->orWhereNotNull('files_hash'))
            ->where('ojs_status', 'published')
            ->where(fn ($query) => $query->whereNull('reconciled_at')->orWhere('reconciled_at', '<', now()->subDay()))
            ->orderBy('reconciled_at')
            ->limit($limit)
            ->get();
        foreach ($records as $record) {
            try {
                $found += (int) $this->records->locked($record, function (DepositRecord $record) {
                    $record->fill(['reconciled_at' => now()])->save();
                    if (!$this->settings->mayRunJob($record->context_id, $record->environment)) {
                        return false;
                    }
                    try {
                        $article = Article::of($record);
                    } catch (NeedsReview) {
                        // The local article is no longer available; continue with the next record.
                        return false;
                    }
                    $filesChanged = $this->files->check($record, $article);
                    if ($this->files->hasNewFiles($record, $article)) {
                        // They may be those that Zenodo has
                        $this->queue->add(Operation::Verify, $record);
                    }
                    if ($record->isPrimary() && $article->publication->getDoi() && !DoiIdentifier::same($article->publication->getDoi(), $record->doi)) {
                        // The guard prevents this; a direct database change would show up here
                        $record->fill(['last_error_code' => 'review_doiDiffers', 'last_error' => (string) $article->publication->getDoi()])->save();
                    }
                    if ($record->metadata_hash === null || $record->workflow_status === WorkflowStatus::SyncRequired || $this->isCurrent($record, $article)) {
                        return $filesChanged;
                    }
                    $this->autopilot->needsUpdate($record, $this->routing->mode($article->submission, $article->publication, $record->context_id));
                    return true;
                });
            } catch (RetryLater) {
                // Another worker has the record.
                continue;
            }
        }
        return $found;
    }

    /**
     * Check records whose DOI has not been seen to resolve, and ask communities for their answers.
     */
    public function followUp(int $limit = 50): void
    {
        if ($limit <= 0) {
            return;
        }

        $isDue = fn ($query) => $query->whereNull('updated_at')->orWhere('updated_at', '<', now()->subHours(6));
        $this->enqueueDue(
            DepositRecord::where('workflow_status', WorkflowStatus::VerificationPending->value)->where($isDue),
            Operation::Verify,
            $limit
        );
        $this->enqueueDue(
            // The record shows the state that needs attention most. Another community may still have to answer.
            DepositRecord::where(fn ($query) => $query->whereIn('community_status', ['pending', 'submitted'])
                ->orWhereHas('communities', fn ($rows) => $rows->whereIn('status', ['pending', 'submitted'])))
                ->where('record_status', RecordStatus::Published->value)
                ->where($isDue),
            Operation::Communities,
            $limit
        );
    }

    /**
     * Skip records that cannot run and those already queued; they must not use up the batch.
     * Scan by primary key in bounded pages rather than applying the batch limit before eligibility.
     *
     * @param Builder<DepositRecord> $query
     */
    private function enqueueDue(Builder $query, Operation $operation, int $limit): void
    {
        $allowed = [];
        $queued = 0;
        foreach ($query->lazyById(100, 'record_id') as $record) {
            $scope = "{$record->context_id}:{$record->environment->value}";
            $allowed[$scope] ??= $this->settings->mayRunJob($record->context_id, $record->environment);
            if (!$allowed[$scope] || SyncJob::where('active_key', "{$operation->value}:{$record->getKey()}")->exists()) {
                continue;
            }
            $this->queue->add($operation, $record);
            if (++$queued >= $limit) {
                break;
            }
        }
    }

    private function isCurrent(DepositRecord $record, Article $article): bool
    {
        return MetadataMapper::hash($this->bodies->build($record, $article)) === $record->metadata_hash;
    }
}
