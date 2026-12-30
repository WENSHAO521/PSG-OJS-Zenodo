<?php

/**
 * @file plugins/generic/psgZenodo/classes/sync/RecordStore.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Finds, creates and locks records, and moves them through the workflow states with a history of each step.
 */

namespace APP\plugins\generic\psgZenodo\classes\sync;

use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\HistoryEntry;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\security\Redactor;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use PKP\submission\PKPSubmission;

class RecordStore
{
    /** Longer than any single operation takes, so that a crashed worker's lock runs out by itself */
    private const LOCK_SECONDS = 1800;

    /** The job that is running, for the history */
    private ?int $jobId = null;

    public function forJob(?int $jobId): void
    {
        $this->jobId = $jobId;
    }

    /** Stop before the next irreversible step, using the current job rather than a cached flag. */
    public function assertJobNotCancelled(): void
    {
        if ($this->jobId !== null && SyncJob::whereKey($this->jobId)->value('cancel_requested')) {
            throw new NeedsReview('jobCancelled');
        }
    }

    public function find(int $publicationId, Environment $environment): ?DepositRecord
    {
        return DepositRecord::where('publication_id', $publicationId)
            ->where('environment', $environment->value)
            ->first();
    }

    /**
     * The one record of a publication in an environment. The unique index settles a race.
     */
    public function findOrCreate(Submission $submission, Publication $publication, Environment $environment, string $purpose): DepositRecord
    {
        if ($record = $this->find($publication->getId(), $environment)) {
            return $record;
        }
        try {
            $record = DepositRecord::create([
                'context_id' => (int) $submission->getData('contextId'),
                'submission_id' => $submission->getId(),
                'publication_id' => $publication->getId(),
                'section_id' => $publication->getData('sectionId'),
                'environment' => $environment,
                'purpose' => $purpose,
                'workflow_status' => WorkflowStatus::Pending,
                'ojs_status' => (int) $publication->getData('status') === PKPSubmission::STATUS_PUBLISHED ? 'published' : 'unpublished',
            ])->refresh();
        } catch (UniqueConstraintViolationException) {
            return $this->find($publication->getId(), $environment);
        }
        $this->history($record, 'state', null, WorkflowStatus::Pending);
        return $record;
    }

    /**
     * Run work on a record that no other worker is working on, on any server.
     *
     * @template T
     *
     * @param callable(DepositRecord): T $work
     *
     * @throws RetryLater When another worker has the record
     *
     * @return T
     */
    public function locked(DepositRecord $record, callable $work): mixed
    {
        $token = bin2hex(random_bytes(16));
        $taken = DepositRecord::whereKey($record->getKey())
            ->where(fn ($query) => $query->whereNull('locked_until')->orWhere('locked_until', '<', now()))
            ->update(['lock_token' => $token, 'locked_until' => now()->addSeconds(self::LOCK_SECONDS)]);
        if (!$taken) {
            throw new RetryLater(30, 'Another worker is working on this record', false);
        }
        try {
            // Read again: the row may have changed while waiting for the lock
            return $work($record->refresh());
        } finally {
            DepositRecord::whereKey($record->getKey())
                ->where('lock_token', $token)
                ->update(['lock_token' => null, 'locked_until' => null]);
        }
    }

    /**
     * Move a record to another state, saving any other changes with it.
     *
     * @throws LogicException When the states do not follow each other, which is a fault in the plugin
     */
    public function move(DepositRecord $record, WorkflowStatus $status, ?string $message = null, array $changes = []): void
    {
        $from = $record->workflow_status;
        if (!$from->canBecome($status)) {
            throw new LogicException("A record can not go from {$from->value} to {$status->value}");
        }
        $record->fill($changes + ['workflow_status' => $status])->save();
        if ($from !== $status || $message !== null) {
            $this->history($record, 'state', $from, $status, $message);
        }
    }

    public function history(
        DepositRecord $record,
        string $kind,
        ?WorkflowStatus $from = null,
        ?WorkflowStatus $to = null,
        ?string $message = null,
        ?int $httpStatus = null
    ): void {
        HistoryEntry::create([
            'record_id' => $record->getKey(),
            'job_id' => $this->jobId,
            'kind' => $kind,
            'from_status' => $from?->value,
            'to_status' => $to?->value,
            'message' => $message === null ? null : Redactor::clean($message, 900),
            'http_status' => $httpStatus,
            'created_at' => now(),
        ]);
    }
}
