<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/RecordStatus.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief State of the record on Zenodo.
 */


namespace APP\plugins\generic\psgZenodo\classes\state;

enum RecordStatus: string
{
    case None = 'none';
    case Draft = 'draft';
    case InReview = 'in_review';
    case Published = 'published';
    case Missing = 'missing';
    case Deleted = 'deleted';
}
