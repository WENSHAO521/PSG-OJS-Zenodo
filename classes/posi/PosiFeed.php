<?php

/**
 * @file plugins/generic/psgZenodo/classes/posi/PosiFeed.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Repository facts about published articles, for POSI. Optional, read-only, and only what is public anyway.
 */

namespace APP\plugins\generic\psgZenodo\classes\posi;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\FileFingerprint;
use APP\plugins\generic\psgZenodo\classes\models\Notice;
use APP\plugins\generic\psgZenodo\classes\state\DoiStatus;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\submission\Submission;
use PKP\context\Context;
use PKP\doi\Doi;

class PosiFeed
{
    public const FIELDS = [
        'doi', 'doi_provider', 'doi_registration_agency', 'doi_verification_status', 'doi_verified_at',
        'repository_provider', 'repository_record_id', 'repository_record_url', 'repository_status', 'repository_version',
        'repository_concept_doi', 'repository_version_doi', 'repository_verified_at', 'repository_file_checksum',
        'correction_status', 'retraction_status',
    ];

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * Whether a request may read the feed: the journal turned it on, and the key is right when there is one.
     */
    public function isOpenTo(Context $context, ?string $key): bool
    {
        $contextId = $context->getId();
        if (!$context->getEnabled() || !$this->settings->isActive($contextId) || !$this->settings->get($contextId, 'posiEnabled')) {
            return false;
        }
        $hash = $this->settings->get($contextId, 'posiKeyHash');
        return !$hash || ($key && hash_equals($hash, hash('sha256', $key)));
    }

    /**
     * @return array{total: int, items: array<int, array<string, mixed>>}
     */
    public function page(Context $context, int $limit, int $offset, ?string $changedSince = null): array
    {
        $collector = Repo::submission()->getCollector()
            ->filterByContextIds([$context->getId()])
            ->filterByStatus([Submission::STATUS_PUBLISHED])
            ->orderBy('datePublished');
        $query = $collector->getQueryBuilder();
        if ($changedSince) {
            // A record that was checked or a notice that was added changes the entry without changing the article
            $query->where(fn ($where) => $where
                ->where('s.last_modified', '>=', $changedSince)
                ->orWhereIn('s.submission_id', DepositRecord::where('environment', Environment::Production->value)->where('updated_at', '>=', $changedSince)->select('submission_id'))
                ->orWhereIn('s.submission_id', Notice::where('updated_at', '>=', $changedSince)->select('submission_id')));
        }
        $total = $query->getCountForPagination();
        $ids = $query->limit($limit)->offset($offset)->pluck('s.submission_id')->all();
        $items = [];
        foreach ($ids as $id) {
            $submission = Repo::submission()->get((int) $id);
            if ($submission) {
                $items[] = $this->item($submission, $context);
            }
        }
        return ['total' => $total, 'items' => $items];
    }

    /**
     * The fields of one article. Using a Zenodo DOI is a fact here and never a judgement.
     */
    public function item(Submission $submission, Context $context): array
    {
        $publication = $submission->getCurrentPublication();
        // Test records are nobody's business outside this site
        $record = DepositRecord::where('publication_id', $publication->getId())
            ->where('environment', Environment::Production->value)
            ->where('record_status', 'published')
            ->first();
        $doiObject = $publication->getData('doiObject');
        $doi = $doiObject?->getData('doi');
        if (DoiIdentifier::provider($doi)->value === 'zenodo_sandbox') {
            $doi = null;
        }
        $notices = Notice::where('submission_id', $submission->getId())->where('status', 'active')->get();
        $statusOf = fn (array $types) => $notices->filter(fn (Notice $notice) => in_array($notice->type->value, $types, true))
            ->sortBy('effective_at')
            ->last()?->type->value;

        return [
            'submission_id' => $submission->getId(),
            'title' => $publication->getLocalizedFullTitle(),
            'issn' => array_values(array_filter([$context->getData('onlineIssn'), $context->getData('printIssn')])),
            'date_published' => $publication->getData('datePublished'),
            'doi' => $doi,
            'doi_provider' => $doi ? DoiIdentifier::provider($doi, [$context->getData(Context::SETTING_DOI_PREFIX)])->value : null,
            'doi_registration_agency' => $record?->registration_agency ?? DoiIdentifier::provider($doi, [$context->getData(Context::SETTING_DOI_PREFIX)])->registrationAgency(),
            'doi_verification_status' => $doi ? $this->verification($record, $doiObject) : null,
            'doi_verified_at' => $record?->doi_status === DoiStatus::Resolving ? $record->verified_at?->toIso8601String() : null,
            'repository_provider' => $record ? 'zenodo' : null,
            'repository_record_id' => $record?->zenodo_record_id,
            'repository_record_url' => $record?->remoteUrl(),
            'repository_status' => $record?->record_status->value,
            'repository_version' => $record?->versions()->orderByDesc('version_id')->value('version_label'),
            'repository_concept_doi' => $record?->zenodo_concept_doi,
            'repository_version_doi' => $record?->zenodo_version_doi,
            'repository_verified_at' => $record?->verified_at?->toIso8601String(),
            'repository_file_checksum' => $record
                ? $record->files()->get()->map(fn (FileFingerprint $file) => [
                    'file' => $file->remote_key,
                    'sha256' => $file->sha256,
                    'repository' => $file->remote_checksum,
                ])->all()
                : null,
            'correction_status' => $statusOf(['minor_correction', 'major_correction', 'correction_notice']),
            'retraction_status' => $statusOf(['retraction_notice', 'expression_of_concern', 'withdrawal']),
        ];
    }

    /**
     * "verified" only for a DOI that this plugin saw resolve; for any other it says what OJS has on it.
     */
    private function verification(?DepositRecord $record, Doi $doi): string
    {
        return match (true) {
            $record?->doi_status === DoiStatus::Resolving => 'verified',
            $record?->doi_status === DoiStatus::Unresolved => 'unresolved',
            (int) $doi->getData('status') === Doi::STATUS_REGISTERED => 'registered',
            default => 'unverified',
        };
    }
}
