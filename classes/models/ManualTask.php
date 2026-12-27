<?php

/**
 * @file plugins/generic/psgZenodo/classes/models/ManualTask.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Work that only a person can do.
 */

namespace APP\plugins\generic\psgZenodo\classes\models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $task_id
 * @property int $context_id
 * @property ?int $record_id
 * @property ?int $submission_id
 * @property string $type
 * @property ?array $params
 * @property string $status
 * @property ?string $open_key
 * @property ?int $closed_by
 * @property ?string $resolution
 * @property ?\Carbon\Carbon $closed_at
 * @property ?\Carbon\Carbon $created_at
 * @property ?\Carbon\Carbon $updated_at
 *
 * @mixin \Illuminate\Database\Eloquent\Builder<static>
 */
class ManualTask extends Model
{
    protected $table = 'psg_zenodo_tasks';
    protected $primaryKey = 'task_id';
    protected $guarded = [];

    protected $casts = [
        'context_id' => 'integer',
        'record_id' => 'integer',
        'submission_id' => 'integer',
        'params' => 'array',
        'closed_by' => 'integer',
        'closed_at' => 'datetime',
    ];

    protected $hidden = ['open_key'];
}
