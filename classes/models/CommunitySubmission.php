<?php

/**
 * @file plugins/generic/psgZenodo/classes/models/CommunitySubmission.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The submission of a record to a community.
 */


namespace APP\plugins\generic\psgZenodo\classes\models;

use APP\plugins\generic\psgZenodo\classes\state\CommunityStatus;
use Illuminate\Database\Eloquent\Model;

class CommunitySubmission extends Model
{
    protected $table = 'psg_zenodo_communities';
    protected $primaryKey = 'community_row_id';
    protected $guarded = [];

    protected $casts = [
        'record_id' => 'integer',
        'attempts' => 'integer',
        'status' => CommunityStatus::class,
        'checked_at' => 'datetime',
    ];
}
