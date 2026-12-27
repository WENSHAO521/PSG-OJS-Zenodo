<?php

/**
 * @file plugins/generic/psgZenodo/classes/compat/Ojs35DoiDao.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief OJS 3.5's DOI DAO, leaving Zenodo DOIs out of the list that "deposit all" sends to the registration agency.
 */


namespace APP\plugins\generic\psgZenodo\classes\compat;

use APP\doi\DAO;
use APP\plugins\generic\psgZenodo\classes\doi\DoiGuard;
use Illuminate\Support\Collection;
use PKP\context\Context;

class Ojs35DoiDao extends DAO
{
    /**
     * @copydoc DAO::getAllDepositableSubmissionIds()
     */
    public function getAllDepositableSubmissionIds(Context $context): Collection
    {
        $rows = parent::getAllDepositableSubmissionIds($context);
        $allowed = app(DoiGuard::class)->withoutZenodoDois($rows->pluck('doi_id')->unique()->all());
        return $rows->filter(fn (object $row) => in_array($row->doi_id, $allowed))->values();
    }
}
