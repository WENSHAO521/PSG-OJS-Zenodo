<?php

/**
 * @file plugins/generic/psgZenodo/classes/models/SyncJob.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A job in the plugin's own queue.
 */


namespace APP\plugins\generic\psgZenodo\classes\models;

use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\JobStatus;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use Illuminate\Database\Eloquent\Model;

class SyncJob extends Model
{
    protected $table = 'psg_zenodo_jobs';
    protected $primaryKey = 'job_id';
    protected $guarded = [];

    protected $casts = [
        'context_id' => 'integer',
        'record_id' => 'integer',
        'environment' => Environment::class,
        'operation' => Operation::class,
        'status' => JobStatus::class,
        'payload' => 'array',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'cancel_requested' => 'boolean',
        'requested_by' => 'integer',
        'available_at' => 'datetime',
        'locked_until' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    protected $hidden = ['lock_token', 'active_key'];
}
