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
