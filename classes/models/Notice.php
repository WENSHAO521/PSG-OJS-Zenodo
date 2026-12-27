<?php

/**
 * @file plugins/generic/psgZenodo/classes/models/Notice.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A correction, retraction or other change after publication.
 */


namespace APP\plugins\generic\psgZenodo\classes\models;

use APP\plugins\generic\psgZenodo\classes\state\NoticeType;
use Illuminate\Database\Eloquent\Model;

class Notice extends Model
{
    protected $table = 'psg_zenodo_notices';
    protected $primaryKey = 'notice_id';
    protected $guarded = [];

    protected $casts = [
        'context_id' => 'integer',
        'submission_id' => 'integer',
        'publication_id' => 'integer',
        'notice_submission_id' => 'integer',
        'type' => NoticeType::class,
        'effective_at' => 'datetime',
        'created_by' => 'integer',
    ];
}
