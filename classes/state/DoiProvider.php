<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/DoiProvider.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Who a DOI belongs to. An unknown prefix is "other", never invalid.
 */


namespace APP\plugins\generic\psgZenodo\classes\state;

enum DoiProvider: string
{
    case Crossref = 'crossref';
    case Zenodo = 'zenodo';
    case ZenodoSandbox = 'zenodo_sandbox';
    case Other = 'other';
    case None = 'none';

    /**
     * The registration agency that is certain from the provider alone, or null when it has to be looked up.
     */
    public function registrationAgency(): ?string
    {
        return match ($this) {
            self::Crossref => 'Crossref',
            self::Zenodo => 'DataCite',
            default => null,
        };
    }
}
