<?php

/**
 * @file plugins/generic/psgZenodo/classes/sync/Autopilot.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Decides what happens by itself when an article moves on in OJS. Everything is off until a manager turns it on.
 */

namespace APP\plugins\generic\psgZenodo\classes\sync;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\plugins\generic\psgZenodo\classes\doi\RoutingEngine;
use APP\plugins\generic\psgZenodo\classes\lifecycle\ManualTasks;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\queue\SyncQueue;
use APP\plugins\generic\psgZenodo\classes\state\AutomationMode;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\publication\Publication;
use APP\submission\Submission;
use PKP\submission\PKPSubmission;

class Autopilot
{
    public function __construct(
        private readonly Settings $settings,
        private readonly RoutingEngine $routing,
        private readonly RecordStore $records,
        private readonly SyncQueue $queue,
        private readonly ManualTasks $tasks
    ) {
    }

    /**
     * The article was accepted or went to production.
     */
    public function onMilestone(Submission $submission, string $milestone): void
    {
        $contextId = (int) $submission->getData('contextId');
        if (!$this->settings->isActive($contextId) || !$this->settings->get($contextId, 'autoReserve')) {
            return;
        }
        // An article that skips a step still gets its DOI at the later one
        if ($milestone === 'accept' && $this->settings->get($contextId, 'reserveAt') !== 'accept') {
            return;
        }
        $this->reserve($submission, $submission->getCurrentPublication(), $contextId);
    }

    /**
     * The article became public in OJS.
     */
    public function onPublished(Submission $submission, Publication $publication): void
    {
        $contextId = (int) $submission->getData('contextId');
        if (!$this->settings->isActive($contextId) || (int) $publication->getData('status') !== PKPSubmission::STATUS_PUBLISHED) {
            return;
        }
        $this->routing->freeze($submission, $publication, $contextId);

        $environment = $this->settings->environment($contextId);
        $record = $this->records->find($publication->getId(), $environment)
            ?? $this->followVersion($submission, $publication);
        $mode = $this->routing->mode($submission, $publication, $contextId);

        if (!$record && $this->settings->get($contextId, 'autoReserve') && $mode !== AutomationMode::Manual) {
            $record = $this->reserve($submission, $publication, $contextId, false);
        }
        if (!$record) {
            return;
        }
        $record->fill(['ojs_status' => 'published'])->save();
        $this->tasks->settle($record, ManualTasks::UNPUBLISHED);
        if ($record->workflow_status === WorkflowStatus::Cancelled) {
            return;
        }

        if ($record->isPublished()) {
            $this->needsUpdate($record, $mode);
        } elseif ($mode === AutomationMode::Automatic && $this->settings->get($contextId, 'autoPublish')) {
            $this->queue->add(Operation::Publish, $record);
        } elseif ($mode !== AutomationMode::Manual) {
            $this->queue->add(Operation::Prepare, $record);
        }
    }

    /**
     * The article was taken back in OJS. The Zenodo record is public for good, so a person has to know.
     */
    public function onUnpublished(Publication $publication): void
    {
        foreach (DepositRecord::where('publication_id', $publication->getId())->get() as $record) {
            $record->fill(['ojs_status' => 'unpublished'])->save();
            $this->stop($record, Operation::Publish);
            if ($record->isPublished()) {
                $this->tasks->open($record, ManualTasks::UNPUBLISHED);
            }
        }
    }

    /**
     * Something of a published article was changed in OJS.
     */
    public function onEdited(Publication $publication): void
    {
        $submissionId = (int) $publication->getData('submissionId');
        foreach (DepositRecord::where('publication_id', $publication->getId())->get() as $record) {
            if ($record->isPublished()) {
                $submission = Repo::submission()->get($submissionId);
                $this->needsUpdate($record, $this->routing->mode($submission, $publication, $record->context_id));
            }
        }
    }

    /**
     * The article is being deleted in OJS. Its record on Zenodo is left alone.
     */
    public function onDeleted(int $publicationId): void
    {
        foreach (DepositRecord::where('publication_id', $publicationId)->get() as $record) {
            $this->queue->cancelAll($record);
            $record->fill(['ojs_status' => 'deleted'])->save();
            if ($record->remoteId()) {
                $this->tasks->open($record, ManualTasks::ARTICLE_DELETED, ['doi' => (string) $record->doi]);
            }
        }
    }

    /**
     * Mark a published record as out of date, and update it when the journal lets that happen by itself.
     */
    public function needsUpdate(DepositRecord $record, AutomationMode $mode): void
    {
        if ($record->workflow_status->canBecome(WorkflowStatus::SyncRequired)) {
            $this->records->move($record, WorkflowStatus::SyncRequired);
        }
        if ($mode === AutomationMode::Automatic && $this->settings->get($record->context_id, 'autoPublish')) {
            // Several changes in a row become one update
            $this->queue->add(Operation::Update, $record, delay: 120);
        }
    }

    private function reserve(Submission $submission, Publication $publication, int $contextId, bool $start = true): ?DepositRecord
    {
        $context = app()->get('context')->get($contextId);
        $decision = $this->routing->resolve($submission, $publication, $context);
        if (!$decision->wantsZenodoDoi() || $decision->mode === AutomationMode::Manual) {
            return null;
        }
        $record = $this->records->findOrCreate(
            $submission,
            $publication,
            $this->settings->environment($contextId),
            DepositRecord::PURPOSE_PRIMARY
        );
        if ($start && $record->workflow_status !== WorkflowStatus::Cancelled) {
            $this->queue->add(Operation::Reserve, $record);
        }
        return $record;
    }

    /**
     * When a journal gives all versions of an article one DOI, the record goes with the newest version.
     */
    private function followVersion(Submission $submission, Publication $publication): ?DepositRecord
    {
        $doi = $publication->getDoi();
        if (!$doi) {
            return null;
        }
        /** @var ?DepositRecord $record */
        $record = DepositRecord::where('submission_id', $submission->getId())
            ->where('environment', $this->settings->environment((int) $submission->getData('contextId'))->value)
            ->orderByDesc('publication_id')
            ->get()
            ->first(fn (DepositRecord $record) => DoiIdentifier::same($record->doi, $doi));
        $record?->fill(['publication_id' => $publication->getId(), 'section_id' => $publication->getData('sectionId')])->save();
        return $record;
    }

    private function stop(DepositRecord $record, Operation $operation): void
    {
        $job = SyncJob::where('active_key', "{$operation->value}:{$record->getKey()}")->first();
        if ($job) {
            $this->queue->cancel($job);
        }
    }
}
