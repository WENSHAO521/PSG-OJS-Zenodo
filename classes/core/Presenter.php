<?php

/**
 * @file plugins/generic/psgZenodo/classes/core/Presenter.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Turns the plugin's rows into what the pages show. Nothing secret passes through here.
 */

namespace APP\plugins\generic\psgZenodo\classes\core;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\lifecycle\NoticeService;
use APP\plugins\generic\psgZenodo\classes\models\AuditEntry;
use APP\plugins\generic\psgZenodo\classes\models\CommunitySubmission;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\FileFingerprint;
use APP\plugins\generic\psgZenodo\classes\models\HistoryEntry;
use APP\plugins\generic\psgZenodo\classes\models\ManualTask;
use APP\plugins\generic\psgZenodo\classes\models\Notice;
use APP\plugins\generic\psgZenodo\classes\models\RecordVersion;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use Carbon\Carbon;

class Presenter
{
    /** @var array<int, string> */
    private array $titles = [];

    /** @var array<int, string> */
    private array $sections = [];

    public function __construct(private readonly NoticeService $notices)
    {
    }

    public function record(DepositRecord $record): array
    {
        return [
            'id' => $record->getKey(),
            'submissionId' => $record->submission_id,
            'publicationId' => $record->publication_id,
            'title' => $this->title($record->submission_id),
            'section' => $this->section($record->section_id),
            'environment' => $record->environment->value,
            'purpose' => $record->purpose,
            'doi' => $record->doi,
            'provider' => $record->doi_provider->value,
            'agency' => $record->registration_agency,
            'recordId' => $record->zenodo_record_id,
            'draftId' => $record->zenodo_draft_id,
            'conceptDoi' => $record->zenodo_concept_doi,
            'versionDoi' => $record->zenodo_version_doi,
            'url' => $record->remoteUrl(),
            'status' => $record->workflow_status->value,
            'doiStatus' => $record->doi_status->value,
            'fileStatus' => $record->file_status->value,
            'recordStatus' => $record->record_status->value,
            'communityStatus' => $record->community_status->value,
            'ojsStatus' => $record->ojs_status,
            'lifecycle' => $record->lifecycle_status->value,
            'doiCheck' => $record->doi_check,
            'errorCode' => $record->last_error_code,
            'error' => $record->last_error,
            'uncertainDraftAt' => $record->hasUncertainCreation() ? $this->date($record->create_attempted_at) : null,
            'reservedAt' => $this->date($record->reserved_at),
            'publishedAt' => $this->date($record->published_at),
            'verifiedAt' => $this->date($record->verified_at),
            'updatedAt' => $this->date($record->updated_at),
            'actions' => $this->actions($record),
        ];
    }

    public function recordWithDetails(DepositRecord $record): array
    {
        return $this->record($record) + [
            'files' => $record->files()->orderBy('remote_key')->get()->map(fn (FileFingerprint $file) => [
                'name' => $file->remote_key,
                'type' => $file->mimetype,
                'size' => $file->size,
                'sha256' => $file->sha256,
                'remoteChecksum' => $file->remote_checksum,
                'status' => $file->status->value,
                'verifiedAt' => $this->date($file->verified_at),
            ])->all(),
            'versions' => $record->versions()->orderByDesc('version_id')->get()->map(fn (RecordVersion $version) => [
                'recordId' => $version->zenodo_record_id,
                'versionDoi' => $version->version_doi,
                'conceptDoi' => $version->concept_doi,
                'label' => $version->version_label,
                'publishedAt' => $this->date($version->published_at),
            ])->all(),
            'communities' => $record->communities()->orderBy('slug')->get()->map(fn (CommunitySubmission $community) => [
                'id' => $community->getKey(),
                'slug' => $community->slug,
                'status' => $community->status->value,
                'error' => $community->last_error,
                'checkedAt' => $this->date($community->checked_at),
            ])->all(),
            'history' => HistoryEntry::where('record_id', $record->getKey())->orderByDesc('history_id')->limit(100)->get()->map(fn (HistoryEntry $entry) => [
                'id' => $entry->getKey(),
                'kind' => $entry->kind,
                'from' => $entry->from_status,
                'to' => $entry->to_status,
                'message' => $entry->message,
                'httpStatus' => $entry->http_status,
                'at' => $this->date($entry->created_at),
            ])->all(),
            'notices' => Notice::where('submission_id', $record->submission_id)->orderByDesc('effective_at')->get()->map($this->notice(...))->all(),
        ];
    }

    public function job(SyncJob $job): array
    {
        $record = DepositRecord::find($job->record_id);
        return [
            'id' => $job->getKey(),
            'recordId' => $job->record_id,
            'submissionId' => $record?->submission_id,
            'title' => $record ? $this->title($record->submission_id) : null,
            'environment' => $job->environment->value,
            'operation' => $job->operation->value,
            'status' => $job->status->value,
            'batchId' => $job->batch_id,
            'attempts' => $job->attempts,
            'maxAttempts' => $job->max_attempts,
            'nextAttemptAt' => $job->status->isActive() ? $this->date($job->available_at) : null,
            'errorCode' => $job->last_error_code,
            'error' => $job->last_error,
            'createdAt' => $this->date($job->created_at),
            'finishedAt' => $this->date($job->finished_at),
            'canRetry' => !$job->status->isActive() && $job->status->value !== 'succeeded',
            'canCancel' => $job->status->isActive(),
        ];
    }

    public function notice(Notice $notice): array
    {
        return [
            'id' => $notice->getKey(),
            'submissionId' => $notice->submission_id,
            'title' => $this->title($notice->submission_id),
            'type' => $notice->type->value,
            'statement' => $notice->statement,
            'noticeSubmissionId' => $notice->notice_submission_id,
            'doi' => $this->notices->doiOf($notice),
            'status' => $notice->status,
            'effectiveAt' => $notice->effective_at?->format('Y-m-d'),
        ];
    }

    public function task(ManualTask $task): array
    {
        $params = array_map(fn ($value) => is_array($value) ? implode(', ', $value) : (string) $value, $task->params ?? []);
        return [
            'id' => $task->getKey(),
            'type' => $task->type,
            'text' => __('plugins.generic.psgZenodo.task.' . $task->type, $params),
            'recordId' => $task->record_id,
            'submissionId' => $task->submission_id,
            'title' => $task->submission_id ? $this->title($task->submission_id) : null,
            'status' => $task->status,
            'resolution' => $task->resolution,
            'createdAt' => $this->date($task->created_at),
            'closedAt' => $this->date($task->closed_at),
        ];
    }

    public function auditEntry(AuditEntry $entry): array
    {
        return [
            'id' => $entry->getKey(),
            'at' => $this->date($entry->created_at),
            'user' => $entry->username,
            'action' => $entry->action,
            'object' => trim($entry->object_type . ' ' . $entry->object_id),
            'outcome' => $entry->outcome,
            'detail' => $entry->detail,
        ];
    }

    /**
     * What a manager can do with a record in its state.
     *
     * @return string[]
     */
    private function actions(DepositRecord $record): array
    {
        if ($record->ojs_status === 'deleted') {
            return $record->isPublished() ? [] : ['cancel'];
        }
        if ($record->workflow_status === WorkflowStatus::Cancelled) {
            return ['reserve'];
        }
        if ($record->isPublished()) {
            return ['update', 'verify', 'communities'];
        }
        $needsCheck = $record->doi_check && !in_array($record->doi_check, ['found', 'confirmed'], true);
        return array_values(array_filter([
            $record->doi ? null : 'reserve',
            'prepare',
            $needsCheck ? 'confirmDoi' : null,
            // The record follows the article: Zenodo does not make public what OJS has not published
            $record->ojs_status === 'published' ? 'publish' : null,
            'cancel',
        ]));
    }

    private function title(int $submissionId): string
    {
        return $this->titles[$submissionId] ??= (string) (Repo::submission()->get($submissionId)?->getCurrentPublication()?->getLocalizedFullTitle() ?? '');
    }

    private function section(?int $sectionId): string
    {
        return $sectionId ? $this->sections[$sectionId] ??= (string) Repo::section()->get($sectionId)?->getLocalizedTitle() : '';
    }

    private function date(?Carbon $date): ?string
    {
        return $date?->toIso8601String();
    }
}
