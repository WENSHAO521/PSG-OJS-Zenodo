<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/AutomationMode.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief How much of the workflow runs without a person.
 */


namespace APP\plugins\generic\psgZenodo\classes\state;

enum AutomationMode: string
{
    case Inherit = 'inherit';
    case Manual = 'manual';
    /** Reserve, map and upload automatically; a person confirms publication */
    case Assisted = 'assisted';
    /** Publish as well, once OJS has published the article */
    case Automatic = 'automatic';
}
