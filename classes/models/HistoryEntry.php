<?php

/**
 * @file plugins/generic/psgZenodo/classes/models/HistoryEntry.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A state change or API call of a record.
 */

namespace APP\plugins\generic\psgZenodo\classes\models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $history_id
 * @property int $record_id
 * @property ?int $job_id
 * @property string $kind
 * @property ?string $from_status
 * @property ?string $to_status
 * @property ?string $message
 * @property ?int $http_status
 * @property \Carbon\Carbon $created_at
 *
 * @mixin \Illuminate\Database\Eloquent\Builder<static>
 */
class HistoryEntry extends Model
{
    protected $table = 'psg_zenodo_history';
    protected $primaryKey = 'history_id';
    protected $guarded = [];
    public $timestamps = false;

    protected $casts = [
        'record_id' => 'integer',
        'job_id' => 'integer',
        'http_status' => 'integer',
        'created_at' => 'datetime',
    ];
}
