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

/**
 * @property int $job_id
 * @property int $context_id
 * @property ?int $record_id
 * @property Environment $environment
 * @property Operation $operation
 * @property JobStatus $status
 * @property ?string $active_key
 * @property ?string $batch_id
 * @property ?array $payload
 * @property int $attempts
 * @property int $max_attempts
 * @property \Carbon\Carbon $available_at
 * @property ?string $lock_token
 * @property ?\Carbon\Carbon $locked_until
 * @property bool $cancel_requested
 * @property ?int $requested_by
 * @property ?string $last_error_code
 * @property ?string $last_error
 * @property ?\Carbon\Carbon $started_at
 * @property ?\Carbon\Carbon $finished_at
 * @property ?\Carbon\Carbon $created_at
 * @property ?\Carbon\Carbon $updated_at
 *
 * @mixin \Illuminate\Database\Eloquent\Builder<static>
 */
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
