<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/LifecycleStatus.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Correction and retraction state of the article itself.
 */


namespace APP\plugins\generic\psgZenodo\classes\state;

enum LifecycleStatus: string
{
    case Current = 'current';
    case Corrected = 'corrected';
    case Concern = 'expression_of_concern';
    case Retracted = 'retracted';
    case Withdrawn = 'withdrawn';
}
