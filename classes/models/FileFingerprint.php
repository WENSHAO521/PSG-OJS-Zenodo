<?php

/**
 * @file plugins/generic/psgZenodo/classes/models/FileFingerprint.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The fingerprint of a file of a record.
 */


namespace APP\plugins\generic\psgZenodo\classes\models;

use APP\plugins\generic\psgZenodo\classes\state\FileStatus;
use Illuminate\Database\Eloquent\Model;

class FileFingerprint extends Model
{
    protected $table = 'psg_zenodo_files';
    protected $primaryKey = 'file_row_id';
    protected $guarded = [];

    protected $casts = [
        'record_id' => 'integer',
        'submission_file_id' => 'integer',
        'galley_id' => 'integer',
        'size' => 'integer',
        'remote_size' => 'integer',
        'status' => FileStatus::class,
        'uploaded_at' => 'datetime',
        'verified_at' => 'datetime',
    ];
}
