<?php

/**
 * @file plugins/generic/psgZenodo/classes/history/HistoryCenter.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Carries out work on many published articles, always from a plan, and publishing only when a manager says so.
 */

namespace APP\plugins\generic\psgZenodo\classes\history;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\audit\AuditLogger;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\queue\SyncQueue;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\plugins\generic\psgZenodo\classes\sync\RecordStore;
use PKP\context\Context;

class HistoryCenter
{
    public const MAX_ARTICLES = 200;

    public function __construct(
        private readonly HistoryPlan $plan,
        private readonly RecordStore $records,
        private readonly SyncQueue $queue,
        private readonly Settings $settings,
        private readonly AuditLogger $audit
    ) {
    }

    /**
     * Queue what the plan says for each article.
     *
     * The plan is made again here: what the page showed may be out of date. Articles with errors
     * are left out. Drafts are prepared, and published only with $publish.
     *
     * @param int[] $submissionIds
     * @param array<int, string> $recordIds Zenodo record ids given by hand, by submission id
     *
     * @return array{batchId: string, queued: int, skipped: int}
     */
    public function run(array $submissionIds, Context $context, bool $publish, ?int $userId, array $recordIds = []): array
    {
        $batchId = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $queued = $skipped = 0;
        foreach ($this->plan->forArticles(array_slice($submissionIds, 0, self::MAX_ARTICLES), $context) as $plan) {
            $operation = isset($recordIds[$plan['submissionId']]) && $plan['doi'] !== null && $plan['recordId'] === null
                ? Operation::Match
                : Operation::tryFrom((string) $plan['operation']);
            if (!$operation || $plan['errors']) {
                $skipped++;
                continue;
            }
            if ($operation === Operation::Prepare && $publish) {
                $operation = Operation::Publish;
            }
            $submission = Repo::submission()->get($plan['submissionId']);
            $purpose = $plan['purpose'] ?? DepositRecord::PURPOSE_SUPPLEMENTARY;
            $record = $this->records->findOrCreate(
                $submission,
                $submission->getCurrentPublication(),
                $this->settings->environment($context->getId()),
                $purpose
            );
            if ($record->workflow_status === WorkflowStatus::Cancelled || (!$record->remoteId() && $record->purpose !== $purpose)) {
                $record->fill(['purpose' => $purpose]);
                $this->records->move($record, WorkflowStatus::Pending);
            }
            $payload = isset($recordIds[$plan['submissionId']]) ? ['recordId' => $recordIds[$plan['submissionId']]] : [];
            $this->queue->add($operation, $record, $userId, $payload, $batchId);
            $queued++;
        }
        $this->audit->log($context->getId(), 'history.run', 'batch', $batchId, [
            'articles' => $submissionIds,
            'queued' => $queued,
            'skipped' => $skipped,
            'publish' => $publish,
        ]);
        return ['batchId' => $batchId, 'queued' => $queued, 'skipped' => $skipped];
    }
}
