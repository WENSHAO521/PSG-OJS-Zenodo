<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/WorkflowStatus.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The overall position of a record. The DOI, file, record and community states are kept separately.
 */

namespace APP\plugins\generic\psgZenodo\classes\state;

enum WorkflowStatus: string
{
    case NotConfigured = 'not_configured';
    case NotEligible = 'not_eligible';
    case Pending = 'pending';
    case DraftCreated = 'draft_created';
    case DoiReserved = 'doi_reserved';
    case DoiAssigned = 'doi_assigned';
    case MetadataReady = 'metadata_ready';
    case FilesReady = 'files_ready';
    case ReadyToPublish = 'ready_to_publish';
    case Publishing = 'publishing';
    case Published = 'published';
    case VerificationPending = 'doi_verification_pending';
    case Verified = 'verified';
    case SyncRequired = 'synchronization_required';
    case RetryScheduled = 'retry_scheduled';
    case Failed = 'failed';
    case ManualReview = 'manual_review_required';
    case Cancelled = 'cancelled';
    case Retracted = 'retracted';

    /**
     * The states that can follow this one.
     *
     * Interruptions (retry, failure, manual review) are reachable from every state that has work in
     * progress, and lead back to whichever state the remote record turns out to be in.
     *
     * @return self[]
     */
    public function next(): array
    {
        $interrupted = [self::RetryScheduled, self::Failed, self::ManualReview];
        $beforePublication = [
            self::DraftCreated, self::DoiReserved, self::DoiAssigned, self::MetadataReady,
            self::FilesReady, self::ReadyToPublish,
        ];
        // A publish call whose answer was lost is found published on the next look
        $foundPublished = [self::Published, self::VerificationPending, self::Verified];

        return match ($this) {
            self::NotConfigured, self::NotEligible => [self::Pending, self::NotEligible, self::NotConfigured, self::Cancelled],
            self::Pending => [...$beforePublication, ...$foundPublished, ...$interrupted, self::Cancelled, self::NotEligible, self::NotConfigured],
            self::DraftCreated, self::DoiReserved, self::DoiAssigned, self::MetadataReady,
            self::FilesReady, self::ReadyToPublish => [
                ...$beforePublication, self::Publishing, ...$foundPublished, ...$interrupted, self::Cancelled, self::Pending,
            ],
            self::Publishing => [...$foundPublished, ...$interrupted, self::ReadyToPublish],
            self::Published, self::VerificationPending, self::Verified, self::SyncRequired => [
                ...$foundPublished, self::SyncRequired, self::Publishing, ...$interrupted, self::Retracted,
            ],
            self::RetryScheduled, self::Failed, self::ManualReview => [
                self::Pending, ...$beforePublication, self::Publishing, ...$foundPublished, self::SyncRequired,
                ...$interrupted, self::Cancelled, self::Retracted,
            ],
            self::Cancelled => [self::Pending],
            // Retraction is never hidden: an update leads back here for as long as the article is retracted
            self::Retracted => [self::Retracted, self::SyncRequired],
        };
    }

    public function canBecome(self $next): bool
    {
        return $this === $next || in_array($next, $this->next(), true);
    }
}
