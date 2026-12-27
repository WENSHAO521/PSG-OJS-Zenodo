<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/DoiStatus.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Reserved, assigned, registered and resolving are different facts about a DOI.
 */


namespace APP\plugins\generic\psgZenodo\classes\state;

enum DoiStatus: string
{
    case None = 'none';
    /** Zenodo holds the DOI for the draft. It is not registered and does not resolve. */
    case Reserved = 'reserved';
    /** Reserved, and written to the OJS publication */
    case Assigned = 'assigned';
    /** Zenodo published the record, which registers the DOI */
    case Registered = 'registered';
    /** The DOI was seen to resolve */
    case Resolving = 'resolving';
    /** The DOI did not resolve when last checked */
    case Unresolved = 'unresolved';

    public function isRegistered(): bool
    {
        return in_array($this, [self::Registered, self::Resolving, self::Unresolved], true);
    }
}
