<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/JobStatus.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief State of a job in the plugin's own queue.
 */


namespace APP\plugins\generic\psgZenodo\classes\state;

enum JobStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case RetryScheduled = 'retry_scheduled';
    case Succeeded = 'succeeded';
    /** Refused for a reason that a retry can not change */
    case Failed = 'failed';
    /** Out of attempts: the dead letter queue */
    case Dead = 'dead';
    case Cancelled = 'cancelled';

    public function isActive(): bool
    {
        return in_array($this, [self::Queued, self::Running, self::RetryScheduled], true);
    }
}
