<?php

/**
 * @file plugins/generic/psgZenodo/classes/models/Connection.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A Zenodo account. The token never leaves this row unencrypted; see TokenVault.
 */


namespace APP\plugins\generic\psgZenodo\classes\models;

use APP\plugins\generic\psgZenodo\classes\state\Environment;
use Illuminate\Database\Eloquent\Model;

class Connection extends Model
{
    protected $table = 'psg_zenodo_connections';
    protected $primaryKey = 'connection_id';
    protected $guarded = [];

    protected $casts = [
        'context_id' => 'integer',
        'environment' => Environment::class,
        'capabilities' => 'array',
        'checked_at' => 'datetime',
        'rotated_at' => 'datetime',
    ];

    /** Never part of an array or JSON form of the model */
    protected $hidden = ['token_ciphertext'];
}
