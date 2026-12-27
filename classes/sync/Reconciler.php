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
use APP\plugins\generic\psgZenodo\classes\metadata\MetadataMapper;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\queue\SyncQueue;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\RecordStatus;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;

class Reconciler
{
    public function __construct(
        private readonly Settings $settings,
        private readonly RoutingEngine $routing,
        private readonly RequestBuilder $bodies,
        private readonly Autopilot $autopilot,
        private readonly SyncQueue $queue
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
            ->whereNotNull('metadata_hash')
            ->where('ojs_status', 'published')
            ->where(fn ($query) => $query->whereNull('reconciled_at')->orWhere('reconciled_at', '<', now()->subDay()))
            ->orderBy('reconciled_at')
            ->limit($limit)
            ->get();
        foreach ($records as $record) {
            $record->fill(['reconciled_at' => now()])->save();
            if (!$this->settings->isActive($record->context_id)) {
                continue;
            }
            try {
                $article = Article::of($record);
            } catch (NeedsReview) {
                continue;
            }
            if ($record->isPrimary() && $article->publication->getDoi() && !DoiIdentifier::same($article->publication->getDoi(), $record->doi)) {
                // The guard prevents this; a change made directly in the database would show up here
                $record->fill(['last_error_code' => 'review_doiDiffers', 'last_error' => (string) $article->publication->getDoi()])->save();
            }
            if ($record->workflow_status === WorkflowStatus::SyncRequired || $this->isCurrent($record, $article)) {
                continue;
            }
            $found++;
            $this->autopilot->needsUpdate($record, $this->routing->mode($article->submission, $article->publication, $record->context_id));
        }
        return $found;
    }

    /**
     * Check records whose DOI has not been seen to resolve, and ask communities for their answers.
     */
    public function followUp(int $limit = 50): void
    {
        $isDue = fn ($query) => $query->whereNull('updated_at')->orWhere('updated_at', '<', now()->subHours(6));
        DepositRecord::where('workflow_status', WorkflowStatus::VerificationPending->value)
            ->where($isDue)
            ->limit($limit)
            ->get()
            ->each(fn (DepositRecord $record) => $this->queue->add(Operation::Verify, $record));
        DepositRecord::whereIn('community_status', ['pending', 'submitted'])
            ->where('record_status', RecordStatus::Published->value)
            ->where($isDue)
            ->limit($limit)
            ->get()
            ->each(fn (DepositRecord $record) => $this->queue->add(Operation::Communities, $record));
    }

    private function isCurrent(DepositRecord $record, Article $article): bool
    {
        return MetadataMapper::hash($this->bodies->build($record, $article)) === $record->metadata_hash;
    }
}
