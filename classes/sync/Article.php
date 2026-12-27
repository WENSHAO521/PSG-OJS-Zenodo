<?php

/**
 * @file plugins/generic/psgZenodo/classes/sync/Article.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The OJS side of a record: submission, publication and journal, loaded without relying on the current request.
 */

namespace APP\plugins\generic\psgZenodo\classes\sync;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\publication\Publication;
use APP\submission\Submission;
use PKP\context\Context;
use PKP\submission\PKPSubmission;

final class Article
{
    public function __construct(
        public readonly Submission $submission,
        public readonly Publication $publication,
        public readonly Context $context
    ) {
    }

    /**
     * @throws NeedsReview When the article was deleted in OJS
     */
    public static function of(DepositRecord $record): self
    {
        $submission = Repo::submission()->get($record->submission_id, $record->context_id);
        $publication = $submission ? Repo::publication()->get($record->publication_id, $submission->getId()) : null;
        $context = app()->get('context')->get($record->context_id);
        if (!$publication || !$context) {
            throw new NeedsReview('articleDeleted');
        }
        return new self($submission, $publication, $context);
    }

    public function isPublished(): bool
    {
        return (int) $this->publication->getData('status') === PKPSubmission::STATUS_PUBLISHED;
    }

    /**
     * The same article with the publication read again.
     */
    public function refreshed(): self
    {
        $submission = Repo::submission()->get($this->submission->getId());
        return new self($submission, Repo::publication()->get($this->publication->getId()), $this->context);
    }
}
