<?php

/**
 * @file plugins/generic/psgZenodo/classes/models/Policy.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A DOI routing policy.
 */

namespace APP\plugins\generic\psgZenodo\classes\models;

use APP\plugins\generic\psgZenodo\classes\state\AutomationMode;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $policy_id
 * @property string $scope
 * @property int $scope_id
 * @property int $context_id
 * @property DoiRoute $doi_route
 * @property AutomationMode $automation_mode
 * @property ?array $options
 * @property ?int $authorized_by
 * @property ?string $reason
 * @property ?\Carbon\Carbon $created_at
 * @property ?\Carbon\Carbon $updated_at
 *
 * @mixin \Illuminate\Database\Eloquent\Builder<static>
 */
class Policy extends Model
{
    protected $table = 'psg_zenodo_policies';
    protected $primaryKey = 'policy_id';
    protected $guarded = [];

    protected $casts = [
        'scope_id' => 'integer',
        'context_id' => 'integer',
        'doi_route' => DoiRoute::class,
        'automation_mode' => AutomationMode::class,
        'options' => 'array',
        'authorized_by' => 'integer',
    ];
}
