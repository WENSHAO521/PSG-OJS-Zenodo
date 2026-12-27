<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/CommunityStatus.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Community review state. It never says anything about the DOI.
 */


namespace APP\plugins\generic\psgZenodo\classes\state;

enum CommunityStatus: string
{
    case None = 'none';
    case Pending = 'pending';
    case Submitted = 'submitted';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Failed = 'failed';

    /**
     * Map the status of an InvenioRDM request.
     */
    public static function fromRequest(string $status): self
    {
        return match ($status) {
            'accepted' => self::Accepted,
            'declined' => self::Declined,
            'cancelled' => self::Cancelled,
            'expired' => self::Expired,
            default => self::Submitted,
        };
    }
}
