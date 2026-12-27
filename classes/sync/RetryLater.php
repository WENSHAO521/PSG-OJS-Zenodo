<?php

/**
 * @file plugins/generic/psgZenodo/classes/sync/RetryLater.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The work can not be finished now and is to be tried again. Not an error by itself.
 */

namespace APP\plugins\generic\psgZenodo\classes\sync;

use RuntimeException;

class RetryLater extends RuntimeException
{
    /**
     * @param bool $countsAsAttempt False when nothing was tried, such as when another worker has the record
     */
    public function __construct(
        public readonly int $seconds,
        string $message,
        public readonly bool $countsAsAttempt = true
    ) {
        parent::__construct($message);
    }
}
