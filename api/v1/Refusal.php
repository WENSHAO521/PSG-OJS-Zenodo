<?php

/**
 * @file plugins/generic/psgZenodo/api/v1/Refusal.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A request that is answered with a reason and nothing else.
 */

namespace APP\plugins\generic\psgZenodo\api\v1;

use RuntimeException;

class Refusal extends RuntimeException
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }
}
