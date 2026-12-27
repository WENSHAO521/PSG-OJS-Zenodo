<?php

/**
 * @file plugins/generic/psgZenodo/classes/models/RecordVersion.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A published version of a record on Zenodo.
 */

namespace APP\plugins\generic\psgZenodo\classes\models;

use APP\plugins\generic\psgZenodo\classes\state\Environment;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $version_id
 * @property int $record_id
 * @property int $publication_id
 * @property Environment $environment
 * @property string $zenodo_record_id
 * @property ?string $zenodo_concept_id
 * @property ?string $version_doi
 * @property ?string $concept_doi
 * @property ?string $version_label
 * @property ?string $files_hash
 * @property ?\Carbon\Carbon $published_at
 * @property ?\Carbon\Carbon $created_at
 * @property ?\Carbon\Carbon $updated_at
 *
 * @mixin \Illuminate\Database\Eloquent\Builder<static>
 */
class RecordVersion extends Model
{
    protected $table = 'psg_zenodo_versions';
    protected $primaryKey = 'version_id';
    protected $guarded = [];

    protected $casts = [
        'record_id' => 'integer',
        'publication_id' => 'integer',
        'environment' => Environment::class,
        'published_at' => 'datetime',
    ];
}
