<?php

/**
 * @file plugins/generic/psgZenodo/classes/sync/RequestBuilder.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Builds the body of a request for an article, with its notices and its earlier versions.
 */

namespace APP\plugins\generic\psgZenodo\classes\sync;

use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\plugins\generic\psgZenodo\classes\lifecycle\NoticeService;
use APP\plugins\generic\psgZenodo\classes\metadata\MetadataMapper;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\state\RecordStatus;
use PKP\context\Context;

class RequestBuilder
{
    public function __construct(
        private readonly MetadataMapper $mapper,
        private readonly NoticeService $notices
    ) {
    }

    /**
     * The request body, without the DOI, which depends on the draft.
     */
    public function build(DepositRecord $record, Article $article): array
    {
        // Zenodo links the versions of its own DOIs. Records with another DOI can only name the earlier one.
        $previous = $record->isPrimary() ? null : $this->previousVersion($record, $article)?->doi;
        return $this->mapper->map(
            $article->submission,
            $article->publication,
            $article->context,
            $this->notices->related($article->submission->getId()),
            DoiIdentifier::same($previous, $article->publication->getDoi()) ? null : $previous
        );
    }

    /**
     * The published record of an earlier version of the article, when each version has its own DOI.
     */
    public function previousVersion(DepositRecord $record, Article $article): ?DepositRecord
    {
        if (!$article->context->getData(Context::SETTING_DOI_VERSIONING)) {
            return null;
        }
        return DepositRecord::where('submission_id', $record->submission_id)
            ->where('environment', $record->environment->value)
            ->where('purpose', $record->purpose)
            ->where('publication_id', '<', $record->publication_id)
            ->where('record_status', RecordStatus::Published->value)
            ->orderByDesc('publication_id')
            ->first();
    }
}
