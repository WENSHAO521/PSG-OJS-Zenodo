<?php

/**
 * @file plugins/generic/psgZenodo/classes/history/HistoryPlan.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief What would be done with an article, decided without asking Zenodo and without changing anything: the dry run.
 */

namespace APP\plugins\generic\psgZenodo\classes\history;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\doi\RoutingEngine;
use APP\plugins\generic\psgZenodo\classes\files\FileCollector;
use APP\plugins\generic\psgZenodo\classes\files\FileProblem;
use APP\plugins\generic\psgZenodo\classes\metadata\MetadataMapper;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\state\DoiProvider;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\plugins\generic\psgZenodo\classes\sync\RecordStore;
use APP\submission\Submission;
use PKP\context\Context;

class HistoryPlan
{
    public function __construct(
        private readonly Settings $settings,
        private readonly RoutingEngine $routing,
        private readonly RecordStore $records,
        private readonly FileCollector $files,
        private readonly MetadataMapper $mapper
    ) {
    }

    /**
     * @return array{submissionId: int, title: string, doi: ?string, provider: string, operation: ?string, purpose: ?string, reason: string, recordId: ?int, errors: string[], warnings: string[], files: int, size: int}
     */
    public function forArticle(Submission $submission, Context $context): array
    {
        $publication = $submission->getCurrentPublication();
        $record = $this->records->find($publication->getId(), $this->settings->environment($context->getId()));
        $decision = $this->routing->resolve($submission, $publication, $context);
        [$operation, $purpose, $reason] = $this->decide($record, $decision->provider, $decision->route, $decision->doi);

        $plan = [
            'submissionId' => $submission->getId(),
            'title' => (string) $publication->getLocalizedFullTitle(),
            'doi' => $decision->doi,
            'provider' => $decision->provider->value,
            'operation' => $operation?->value,
            'purpose' => $purpose,
            // Locale key psgZenodo.plan.*
            'reason' => $reason,
            'recordId' => $record?->getKey(),
            'errors' => [],
            'warnings' => [],
            'files' => 0,
            'size' => 0,
        ];
        if ($operation !== Operation::Prepare) {
            return $plan;
        }

        $check = $this->mapper->check($this->mapper->map($submission, $publication, $context), $publication);
        $files = $this->files->collect($submission, $publication, $context);
        $problems = $this->files->problems();
        $plan['files'] = count($files);
        $plan['size'] = array_sum(array_column($files, 'size'));
        $plan['errors'] = [
            ...array_map(fn (string $code) => "metadata.{$code}", $check['errors']),
            ...array_map(fn (FileProblem $problem) => "file.{$problem->code}", array_values(array_filter($problems, fn ($problem) => $problem->isBlocking))),
        ];
        $plan['warnings'] = [
            ...array_map(fn (string $code) => "metadata.{$code}", $check['warnings']),
            ...array_map(fn (FileProblem $problem) => "file.{$problem->code}", array_values(array_filter($problems, fn ($problem) => !$problem->isBlocking))),
        ];
        return $plan;
    }

    /**
     * @param int[] $submissionIds
     *
     * @return array<int, array>
     */
    public function forArticles(array $submissionIds, Context $context): array
    {
        $plans = [];
        foreach (array_unique(array_map(intval(...), $submissionIds)) as $id) {
            $submission = Repo::submission()->get($id, $context->getId());
            if ($submission) {
                $plans[] = $this->forArticle($submission, $context);
            }
        }
        return $plans;
    }

    /**
     * @return array{?Operation, ?string, string}
     */
    private function decide(?DepositRecord $record, DoiProvider $provider, DoiRoute $route, ?string $doi): array
    {
        if ($record && $record->workflow_status !== WorkflowStatus::Cancelled && ($record->remoteId() || $record->doi)) {
            if (!$record->isPublished()) {
                return [Operation::Prepare, $record->purpose, 'continue'];
            }
            return $record->workflow_status === WorkflowStatus::SyncRequired
                ? [Operation::Update, $record->purpose, 'update']
                : [Operation::Verify, $record->purpose, 'verify'];
        }
        return match (true) {
            // The record is there already. Its DOI names it, so it is never made again.
            $provider === DoiProvider::Zenodo => [Operation::Match, DepositRecord::PURPOSE_PRIMARY, 'match'],
            $provider === DoiProvider::ZenodoSandbox => [null, null, 'sandboxDoi'],
            $doi !== null => [Operation::Prepare, DepositRecord::PURPOSE_SUPPLEMENTARY, 'supplementary'],
            $route === DoiRoute::Zenodo => [Operation::Prepare, DepositRecord::PURPOSE_PRIMARY, 'newDoi'],
            default => [null, null, 'noDoi'],
        };
    }
}
