<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/DoiRoute.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The DOI channels a policy can choose.
 */


namespace APP\plugins\generic\psgZenodo\classes\state;

enum DoiRoute: string
{
    /** Take the next level's policy */
    case Inherit = 'inherit';
    /** OJS mints and registers the DOI the way it does without this plugin */
    case Crossref = 'crossref';
    case Zenodo = 'zenodo';
    /** Keep a DOI the article already has; never create one */
    case Existing = 'existing';
    /** An editor types the DOI in by hand; never create one */
    case Manual = 'manual';
    /** The content gets no DOI */
    case None = 'none';

    /**
     * Whether OJS may create a DOI with the journal's own prefix.
     */
    public function allowsNativeMinting(): bool
    {
        return $this === self::Crossref;
    }
}
