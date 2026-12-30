<?php

/**
 * @file plugins/generic/psgZenodo/classes/lifecycle/NoticeService.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Records corrections, retractions and other notices, and hands them to the metadata mapping.
 */

namespace APP\plugins\generic\psgZenodo\classes\lifecycle;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\audit\AuditLogger;
use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\plugins\generic\psgZenodo\classes\metadata\RelatedNotice;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\Notice;
use APP\plugins\generic\psgZenodo\classes\state\LifecycleStatus;
use APP\plugins\generic\psgZenodo\classes\state\NoticeType;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\plugins\generic\psgZenodo\classes\sync\RecordStore;
use APP\submission\Submission;
use Carbon\Carbon;
use InvalidArgumentException;

class NoticeService
{
    public function __construct(
        private readonly ManualTasks $tasks,
        private readonly AuditLogger $audit
    ) {
    }

    /**
     * Record a notice about an article. Notices are never deleted; a wrong one is withdrawn and stays visible.
     *
     * @param ?int $noticeSubmissionId The notice as an article of its own, when it is one
     *
     * @throws InvalidArgumentException With a code for the locale keys psgZenodo.notice.error.*
     */
    public function create(
        Submission $submission,
        NoticeType $type,
        string $statement,
        string $effectiveAt,
        ?int $noticeSubmissionId,
        ?string $noticeDoi,
        ?int $userId
    ): Notice {
        $contextId = (int) $submission->getData('contextId');
        if ($type->needsStatement() && trim($statement) === '') {
            throw new InvalidArgumentException('statement');
        }
        if ($noticeSubmissionId) {
            $noticeArticle = Repo::submission()->get($noticeSubmissionId, $contextId);
            if (!$noticeArticle || $noticeSubmissionId === $submission->getId()) {
                throw new InvalidArgumentException('noticeArticle');
            }
            $noticeDoi = null;
        } elseif ($noticeDoi) {
            $noticeDoi = DoiIdentifier::normalize($noticeDoi) ?? throw new InvalidArgumentException('doi');
        }

        $notice = Notice::create([
            'context_id' => $contextId,
            'submission_id' => $submission->getId(),
            'publication_id' => $submission->getData('currentPublicationId'),
            'type' => $type,
            'statement' => trim($statement),
            'notice_submission_id' => $noticeSubmissionId,
            'notice_doi' => $noticeDoi,
            'status' => 'active',
            'effective_at' => Carbon::parse($effectiveAt),
            'created_by' => $userId,
        ]);
        $this->audit->log($contextId, 'notice.create', 'submission', $submission->getId(), ['type' => $type->value, 'notice' => $notice->getKey()]);
        $this->apply($submission->getId());
        return $notice;
    }

    /**
     * Take back a notice that was a mistake. It stays in the history.
     */
    public function withdraw(Notice $notice, string $reason): void
    {
        $notice->fill(['status' => 'withdrawn'])->save();
        $this->audit->log($notice->context_id, 'notice.withdraw', 'submission', $notice->submission_id, [
            'type' => $notice->type->value,
            'notice' => $notice->getKey(),
            'reason' => $reason,
        ]);
        $this->apply($notice->submission_id);
    }

    /**
     * The article's state after all its notices: the most serious one counts.
     */
    public function lifecycle(int $submissionId): LifecycleStatus
    {
        $states = Notice::where('submission_id', $submissionId)
            ->where('status', 'active')
            ->get()
            ->map(fn (Notice $notice) => $notice->type->lifecycle())
            ->filter()
            ->all();
        foreach ([LifecycleStatus::Retracted, LifecycleStatus::Withdrawn, LifecycleStatus::Concern, LifecycleStatus::Corrected] as $state) {
            if (in_array($state, $states, true)) {
                return $state;
            }
        }
        return LifecycleStatus::Current;
    }

    /**
     * What the Zenodo record of an article has to say: the notices about it, and, when the article
     * is itself a notice, the articles it is about.
     *
     * @return RelatedNotice[]
     */
    public function related(int $submissionId): array
    {
        $related = [];
        foreach (Notice::where('submission_id', $submissionId)->where('status', 'active')->orderBy('effective_at')->get() as $notice) {
            $related[] = new RelatedNotice(
                $notice->type,
                $notice->effective_at->format('Y-m-d'),
                (string) $notice->statement,
                $this->doiOf($notice)
            );
        }
        foreach (Notice::where('notice_submission_id', $submissionId)->where('status', 'active')->get() as $notice) {
            $doi = $this->submissionDoi($notice->submission_id);
            if ($doi) {
                $related[] = new RelatedNotice($notice->type, $notice->effective_at->format('Y-m-d'), '', $doi, false);
            }
        }
        // The statement belongs on the article, not on the notice's own record
        return array_values(array_filter($related, fn (RelatedNotice $notice) => $notice->isAboutThisArticle || $notice->doi));
    }

    public function doiOf(Notice $notice): ?string
    {
        return $notice->notice_doi ?: ($notice->notice_submission_id ? $this->submissionDoi($notice->notice_submission_id) : null);
    }

    private function submissionDoi(int $submissionId): ?string
    {
        return Repo::submission()->get($submissionId)?->getCurrentPublication()?->getDoi();
    }

    /**
     * Bring the records of the article in line, in every environment.
     */
    private function apply(int $submissionId): void
    {
        $state = $this->lifecycle($submissionId);
        foreach (DepositRecord::where('submission_id', $submissionId)->get() as $record) {
            $record->fill(['lifecycle_status' => $state])->save();
            if ($record->isPublished() && $state === LifecycleStatus::Retracted) {
                // Zenodo has no retracted state and its support staff handle tombstones
                $this->tasks->open($record, ManualTasks::RETRACTION);
            } elseif ($state !== LifecycleStatus::Retracted) {
                // The retraction was a mistake and was taken back: nobody must ask Zenodo for a tombstone now
                $this->tasks->settle($record, ManualTasks::RETRACTION);
                if ($record->workflow_status === WorkflowStatus::Retracted && $state !== LifecycleStatus::Withdrawn) {
                    // Zenodo still says that the article is retracted
                    app(RecordStore::class)->move($record, WorkflowStatus::SyncRequired);
                }
            }
        }
    }
}
