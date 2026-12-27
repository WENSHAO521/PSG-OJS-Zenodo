<?php

/**
 * @file plugins/generic/psgZenodo/classes/doi/DoiProtectedException.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A DOI that Zenodo reserved or registered was about to be changed outside this plugin.
 */

namespace APP\plugins\generic\psgZenodo\classes\doi;

use RuntimeException;

class DoiProtectedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('plugins.generic.psgZenodo.doi.protected'));
    }
}
