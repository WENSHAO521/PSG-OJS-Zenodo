<?php

/**
 * @file plugins/generic/psgZenodo/classes/compat/Ojs35.php
 *
 * Copyright (c) 2025-2026 Simon Fraser University
 * Copyright (c) 2025-2026 John Willinsky
 * Modifications copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Compatibility layer for OJS 3.5.
 */


namespace APP\plugins\generic\psgZenodo\classes\compat;

use APP\author\Author;
use APP\core\Request;
use APP\decision\Decision;
use APP\doi\Repository as DoiRepository;
use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\publication\Publication;
use APP\submission\Submission;
use PKP\citation\Citation;
use PKP\db\DAORegistry;
use PKP\plugins\PluginSettingsDAO;
use PKP\services\PKPSchemaService;

class Ojs35 implements CompatibilityLayer
{
    public function branch(): string
    {
        return '3.5';
    }

    public function supports(string $version): bool
    {
        return (bool) preg_match('/^3\.5\.0(\.|$)/', $version);
    }

    /**
     * OJS 3.5 knows people only, and tells them apart by their user group. The name key of the
     * default groups is stable; a group a journal made itself counts as an author.
     */
    public function contributors(Publication $publication, string $locale): array
    {
        $contributors = [];
        foreach ($publication->getData('authors') ?? [] as $author) { /** @var Author $author */
            $affiliations = [];
            foreach ($author->getAffiliations() as $affiliation) {
                $affiliations[] = [
                    'name' => $affiliation->getAffiliationName($locale) ?: $affiliation->getLocalizedName($locale),
                    'ror' => $affiliation->getRor(),
                ];
            }
            $contributors[] = [
                'type' => 'person',
                'role' => $this->contributorRole($author),
                'givenName' => $author->getGivenName($locale) ?: $author->getLocalizedGivenName(),
                'familyName' => $author->getFamilyName($locale) ?: $author->getLocalizedFamilyName(),
                'organization' => null,
                // An ORCID iD that its owner did not confirm is not passed on as fact
                'orcid' => $author->getOrcid() && $author->hasVerifiedOrcid() ? $author->getOrcid() : null,
                'affiliations' => $affiliations,
            ];
        }
        return $contributors;
    }

    private function contributorRole(Author $author): string
    {
        $nameKey = (string) $author->getUserGroup()?->nameLocaleKey;
        return $nameKey === 'default.groups.name.translator' ? 'translator' : 'author';
    }

    /**
     * OJS 3.5 stores references as plain text. A DOI is used only when the text spells it out.
     */
    public function references(Publication $publication): array
    {
        $references = [];
        foreach ($publication->getData('citations') ?? [] as $citation) { /** @var Citation $citation */
            $text = trim(strip_tags((string) $citation->getRawCitation()));
            if ($text === '') {
                continue;
            }
            $doi = DoiIdentifier::findInText($text);
            $references[] = [
                'text' => $text,
                'scheme' => $doi ? 'doi' : null,
                'identifier' => $doi,
            ];
        }
        return $references;
    }

    /**
     * OJS 3.5 has no funder data of its own. The Funding plugin (ajnyga/funding) keeps it.
     *
     * Its classes are used directly rather than through the DAO registry: jobs run without a
     * journal in the request, where that plugin does not register its DAOs.
     */
    public function funding(Submission $submission): array
    {
        /** @var PluginSettingsDAO $pluginSettings */
        $pluginSettings = DAORegistry::getDAO('PluginSettingsDAO');
        $funderDaoClass = 'APP\\plugins\\generic\\funding\\classes\\FunderDAO';
        $awardDaoClass = 'APP\\plugins\\generic\\funding\\classes\\FunderAwardDAO';
        if (
            !$pluginSettings->getSetting($submission->getData('contextId'), 'fundingplugin', 'enabled') ||
            !class_exists($funderDaoClass) ||
            !class_exists($awardDaoClass)
        ) {
            return [];
        }
        $funderDao = new $funderDaoClass();
        $awardDao = new $awardDaoClass();

        $funding = [];
        $funders = $funderDao->getBySubmissionId($submission->getId());
        while ($funder = $funders->next()) {
            $name = trim((string) $funder->getFunderName());
            if ($name === '') {
                continue;
            }
            $identification = (string) $funder->getFunderIdentification();
            $funding[] = [
                'name' => $name,
                // The plugin stores Crossref funder DOIs or ROR addresses; only a ROR id is usable as an id in Zenodo
                'ror' => str_contains($identification, 'ror.org/') ? $identification : null,
                'awards' => array_values(array_filter(
                    (array) $awardDao->getFunderAwardNumbersByFunderId($funder->getId())
                )),
            ];
        }
        return $funding;
    }

    public function versionLabel(Publication $publication): ?string
    {
        $version = $publication->getData('version');
        return $version ? (string) $version : null;
    }

    public function articleNumber(Publication $publication): ?string
    {
        return null;
    }

    public function milestone(Decision $decision): ?string
    {
        return match ((int) $decision->getData('decision')) {
            Decision::ACCEPT, Decision::SKIP_EXTERNAL_REVIEW => 'accept',
            Decision::SEND_TO_PRODUCTION => 'production',
            default => null,
        };
    }

    public function extendDoiRepository(): void
    {
        app()->extend(DoiRepository::class, fn (DoiRepository $repository) => $repository instanceof Ojs35DoiRepository
            ? $repository
            : new Ojs35DoiRepository(
                new Ojs35DoiDao(app(PKPSchemaService::class)),
                app(Request::class),
                app(PKPSchemaService::class)
            ));
    }

    public function isDoiRepositoryExtended(): bool
    {
        return Repo::doi() instanceof Ojs35DoiRepository;
    }
}
