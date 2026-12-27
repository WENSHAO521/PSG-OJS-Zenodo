<?php

/**
 * @file plugins/generic/psgZenodo/classes/sync/NeedsReview.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A person has to decide or correct something. Trying again would change nothing.
 */

namespace APP\plugins\generic\psgZenodo\classes\sync;

use RuntimeException;

class NeedsReview extends RuntimeException
{
    /**
     * @param string $reason Code for the locale keys psgZenodo.review.*
     */
    public function __construct(public readonly string $reason, public readonly array $params = [])
    {
        parent::__construct(__('plugins.generic.psgZenodo.review.' . $reason, array_map(
            fn ($value) => is_array($value) ? implode(', ', $value) : (string) $value,
            $params
        )));
    }
}
