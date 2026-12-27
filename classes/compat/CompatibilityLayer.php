<?php

/**
 * @file plugins/generic/psgZenodo/classes/compat/CompatibilityLayer.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Everything that differs between OJS versions. Business code asks this interface and never checks a version.
 */


namespace APP\plugins\generic\psgZenodo\classes\compat;

use APP\decision\Decision;
use APP\publication\Publication;
use APP\submission\Submission;

interface CompatibilityLayer
{
    /**
     * The OJS branch this layer is written for, such as "3.5".
     */
    public function branch(): string;

    /**
     * Whether the layer covers an OJS version such as "3.5.0.7".
     */
    public function supports(string $version): bool;

    /**
     * Contributors in their order, in a form that does not depend on the version.
     *
     * @return array<int, array{type: string, role: string, givenName: ?string, familyName: ?string, organization: ?string, orcid: ?string, affiliations: array<int, array{name: ?string, ror: ?string}>}>
     */
    public function contributors(Publication $publication, string $locale): array;

    /**
     * References, with the identifiers that OJS stores for them or that are written out in their text.
     *
     * @return array<int, array{text: string, scheme: ?string, identifier: ?string}>
     */
    public function references(Publication $publication): array;

    /**
     * Funders and grants that were entered in OJS.
     *
     * @return array<int, array{name: string, ror: ?string, awards: string[]}>
     */
    public function funding(Submission $submission): array;

    /**
     * The version shown to readers, such as "1" or "1.0".
     */
    public function versionLabel(Publication $publication): ?string;

    /**
     * The article number, when OJS has a field for it.
     */
    public function articleNumber(Publication $publication): ?string;

    /**
     * The production milestone that a decision reaches: accept, production or null.
     */
    public function milestone(Decision $decision): ?string;

    /**
     * Put the plugin's checks in front of OJS's own DOI creation.
     */
    public function extendDoiRepository(): void;

    /**
     * Whether the extension above is really in effect.
     */
    public function isDoiRepositoryExtended(): bool;
}
