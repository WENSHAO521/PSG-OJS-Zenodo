<?php

/**
 * @file plugins/generic/psgZenodo/classes/compat/Ojs35DoiRepository.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief OJS 3.5's DOI repository with the plugin's checks in front. For anything routed to Crossref it does exactly what OJS does.
 */


namespace APP\plugins\generic\psgZenodo\classes\compat;

use APP\doi\Repository;
use APP\plugins\generic\psgZenodo\classes\doi\DoiGuard;
use APP\publication\Publication;
use APP\submission\Submission;
use PKP\context\Context;
use PKP\doi\Doi;
use PKP\doi\exceptions\DoiException;
use PKP\galley\Galley;

class Ojs35DoiRepository extends Repository
{
    /**
     * @copydoc Repository::mintPublicationDoi()
     */
    public function mintPublicationDoi(Publication $publication, Submission $submission, Context $context): int
    {
        $this->refuseUnlessNative($publication, $submission, $context);
        return parent::mintPublicationDoi($publication, $submission, $context);
    }

    /**
     * @copydoc Repository::mintGalleyDoi()
     */
    public function mintGalleyDoi(Galley $galley, Publication $publication, Submission $submission, Context $context): int
    {
        $this->refuseUnlessNative($publication, $submission, $context);
        return parent::mintGalleyDoi($galley, $publication, $submission, $context);
    }

    /**
     * @copydoc \PKP\doi\Repository::edit()
     */
    public function edit(Doi $doi, array $params)
    {
        $this->guard()->assertMayChange($doi, $params);
        return parent::edit($doi, $params);
    }

    /**
     * @copydoc \PKP\doi\Repository::delete()
     */
    public function delete(Doi $doi)
    {
        $this->guard()->assertMayDelete($doi);
        return parent::delete($doi);
    }

    /**
     * The four bulk status changes below belong to the registration agency workflow. A Zenodo DOI
     * marked "stale" or "submitted" would be offered to Crossref, so those DOIs are left out.
     */
    public function markStale(array $doiIds)
    {
        parent::markStale($this->guard()->withoutZenodoDois($doiIds));
    }

    public function markSubmitted(array $doiIds)
    {
        parent::markSubmitted($this->guard()->withoutZenodoDois($doiIds));
    }

    public function markRegistered(int $doiId)
    {
        if ($this->guard()->withoutZenodoDois([$doiId])) {
            parent::markRegistered($doiId);
        }
    }

    public function markUnregistered(int $doiId)
    {
        if ($this->guard()->withoutZenodoDois([$doiId])) {
            parent::markUnregistered($doiId);
        }
    }

    /**
     * OJS reports a DoiException to the editor for each article, and carries on with the others.
     */
    private function refuseUnlessNative(Publication $publication, Submission $submission, Context $context): void
    {
        $refusal = $this->guard()->reasonAgainstNativeDoi($publication, $submission, $context);
        if ($refusal !== null) {
            $title = $publication->getLocalizedFullTitle();
            throw new DoiException($refusal, $title, $title);
        }
    }

    private function guard(): DoiGuard
    {
        return app(DoiGuard::class);
    }
}
