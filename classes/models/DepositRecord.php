<?php

/**
 * @file plugins/generic/psgZenodo/classes/models/DepositRecord.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The Zenodo record of an article version.
 */

namespace APP\plugins\generic\psgZenodo\classes\models;

use APP\plugins\generic\psgZenodo\classes\state\CommunityStatus;
use APP\plugins\generic\psgZenodo\classes\state\DoiProvider;
use APP\plugins\generic\psgZenodo\classes\state\DoiStatus;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\FileStatus;
use APP\plugins\generic\psgZenodo\classes\state\LifecycleStatus;
use APP\plugins\generic\psgZenodo\classes\state\RecordStatus;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $record_id
 * @property int $context_id
 * @property int $submission_id
 * @property int $publication_id
 * @property ?int $section_id
 * @property Environment $environment
 * @property string $purpose
 * @property ?string $doi
 * @property DoiProvider $doi_provider
 * @property ?string $registration_agency
 * @property ?string $zenodo_record_id
 * @property ?string $zenodo_draft_id
 * @property ?string $zenodo_concept_id
 * @property ?string $zenodo_concept_doi
 * @property ?string $zenodo_version_doi
 * @property ?string $repository_url
 * @property WorkflowStatus $workflow_status
 * @property DoiStatus $doi_status
 * @property FileStatus $file_status
 * @property RecordStatus $record_status
 * @property CommunityStatus $community_status
 * @property string $ojs_status
 * @property LifecycleStatus $lifecycle_status
 * @property ?string $metadata_hash
 * @property ?string $files_hash
 * @property ?string $doi_check
 * @property ?\Carbon\Carbon $doi_checked_at
 * @property ?int $doi_checked_by
 * @property ?string $create_marker
 * @property ?\Carbon\Carbon $create_attempted_at
 * @property ?string $last_error_code
 * @property ?string $last_error
 * @property ?string $lock_token
 * @property ?\Carbon\Carbon $locked_until
 * @property ?\Carbon\Carbon $reserved_at
 * @property ?\Carbon\Carbon $assigned_at
 * @property ?\Carbon\Carbon $published_at
 * @property ?\Carbon\Carbon $verified_at
 * @property ?\Carbon\Carbon $reconciled_at
 * @property ?\Carbon\Carbon $created_at
 * @property ?\Carbon\Carbon $updated_at
 *
 * @mixin \Illuminate\Database\Eloquent\Builder<static>
 */
class DepositRecord extends Model
{
    protected $table = 'psg_zenodo_records';
    protected $primaryKey = 'record_id';
    protected $guarded = [];

    protected $casts = [
        'context_id' => 'integer',
        'submission_id' => 'integer',
        'publication_id' => 'integer',
        'section_id' => 'integer',
        'environment' => Environment::class,
        'doi_provider' => DoiProvider::class,
        'workflow_status' => WorkflowStatus::class,
        'doi_status' => DoiStatus::class,
        'file_status' => FileStatus::class,
        'record_status' => RecordStatus::class,
        'community_status' => CommunityStatus::class,
        'lifecycle_status' => LifecycleStatus::class,
        'doi_checked_at' => 'datetime',
        'doi_checked_by' => 'integer',
        'create_attempted_at' => 'datetime',
        'locked_until' => 'datetime',
        'reserved_at' => 'datetime',
        'assigned_at' => 'datetime',
        'published_at' => 'datetime',
        'verified_at' => 'datetime',
        'reconciled_at' => 'datetime',
    ];

    public const PURPOSE_PRIMARY = 'primary';
    public const PURPOSE_SUPPLEMENTARY = 'supplementary';

    protected $hidden = ['lock_token'];

    public function files(): HasMany
    {
        return $this->hasMany(FileFingerprint::class, 'record_id', 'record_id');
    }

    public function communities(): HasMany
    {
        return $this->hasMany(CommunitySubmission::class, 'record_id', 'record_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(RecordVersion::class, 'record_id', 'record_id');
    }

    /**
     * Whether Zenodo supplies the article's DOI.
     */
    public function isPrimary(): bool
    {
        return $this->purpose === self::PURPOSE_PRIMARY;
    }

    /** The create request may have completed, but its remote identifier is not known yet. */
    public function hasUncertainCreation(): bool
    {
        return !$this->remoteId() && $this->create_attempted_at !== null;
    }

    public function isPublished(): bool
    {
        return $this->record_status === RecordStatus::Published;
    }

    /**
     * The id to use in API paths: the published record's, or the draft's before that.
     */
    public function remoteId(): ?string
    {
        return $this->zenodo_record_id ?: $this->zenodo_draft_id;
    }

    /**
     * The web page of the record. The uploads address opens a draft for its owner.
     */
    public function remoteUrl(): ?string
    {
        $id = $this->remoteId();
        return $id
            ? $this->environment->siteBase() . ($this->isPublished() ? 'records/' : 'uploads/') . rawurlencode($id)
            : null;
    }
}
