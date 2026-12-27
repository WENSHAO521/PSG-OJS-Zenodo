<?php

/**
 * @file plugins/generic/psgZenodo/classes/models/AuditEntry.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief An entry of the audit log.
 */


namespace APP\plugins\generic\psgZenodo\classes\models;

use Illuminate\Database\Eloquent\Model;

class AuditEntry extends Model
{
    protected $table = 'psg_zenodo_audit';
    protected $primaryKey = 'audit_id';
    protected $guarded = [];
    public $timestamps = false;

    protected $casts = [
        'context_id' => 'integer',
        'user_id' => 'integer',
        'detail' => 'array',
        'created_at' => 'datetime',
    ];
}
