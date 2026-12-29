<?php

/**
 * @file plugins/generic/psgZenodo/classes/metadata/MetadataMapper.php
 *
 * Copyright (c) 2025-2026 Simon Fraser University
 * Copyright (c) 2025-2026 John Willinsky
 * Modifications copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Maps an article to an InvenioRDM record. Fields that Zenodo does not have are left out, and nothing is made up.
 */

namespace APP\plugins\generic\psgZenodo\classes\metadata;

use APP\core\Application;
use APP\facades\Repo;
use APP\issue\Issue;
use APP\journal\Journal;
use APP\plugins\generic\psgZenodo\classes\compat\CompatibilityLayer;
use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\publication\Publication;
use APP\submission\Submission;
use Carbon\Carbon;
use PKP\context\Context;
use PKP\core\PKPString;
use PKP\galley\Galley;
use PKP\i18n\LocaleConversion;

class MetadataMapper
{
    /** InvenioRDM's fixtures: fixtures/data/vocabularies/resource_types.yaml */
    private const ARTICLE = 'publication-article';
    private const JOURNAL = 'publication-journal';

    public function __construct(private readonly CompatibilityLayer $compat)
    {
    }

    /**
     * The record as the API takes it, without DOI: the caller adds what the draft already has.
     *
     * @param RelatedNotice[] $notices Corrections and retractions to tell readers about
     */
    public function map(Submission $submission, Publication $publication, Context $context, array $notices = [], ?string $previousVersionDoi = null): array
    {
        $locale = (string) $publication->getData('locale') ?: $context->getPrimaryLocale();
        $issueId = $publication->getData('issueId');
        $issue = $issueId ? Repo::issue()->get($issueId, $context->getId()) : null;
        $embargo = $this->embargo($publication, $issue, $context);
        [$creators, $contributors] = $this->people($publication, $locale);
        $references = $this->compat->references($publication);

        $metadata = [
            'resource_type' => ['id' => self::ARTICLE],
            'title' => trim((string) $publication->getLocalizedTitle($locale)),
            'additional_titles' => $this->additionalTitles($publication, $locale),
            'creators' => $creators,
            'contributors' => $contributors,
            'description' => PKPString::stripUnsafeHtml((string) $publication->getData('abstract', $locale)),
            'additional_descriptions' => [...$this->translatedAbstracts($publication, $locale), ...$this->statements($notices, $locale)],
            'publication_date' => $this->publicationDate($publication, $issue),
            'publisher' => $context->getData('publisherInstitution') ?: $context->getLocalizedName($locale),
            'subjects' => $this->subjects($publication, $locale),
            'languages' => $this->languages($publication, $locale),
            'version' => $this->compat->versionLabel($publication),
            'copyright' => $this->copyright($publication, $locale),
            'rights' => $this->rights((string) ($publication->getData('licenseUrl') ?: $context->getData('licenseUrl'))),
            'references' => array_map(fn (array $reference) => array_filter([
                'reference' => $reference['text'],
                'scheme' => $reference['scheme'],
                'identifier' => $reference['identifier'],
            ]), $references),
            'funding' => $this->funding($submission),
            'related_identifiers' => $this->relatedIdentifiers($submission, $publication, $issue, $context, $references, $notices, $previousVersionDoi),
            'dates' => $this->dates($submission, $embargo),
        ];

        return [
            'access' => $this->access($embargo),
            'files' => ['enabled' => true],
            'custom_fields' => ['journal:journal' => $this->journal($publication, $issue, $context, $locale)],
            'metadata' => array_filter($metadata, fn ($value) => $value !== null && $value !== '' && $value !== []),
        ];
    }

    /**
     * What is missing or doubtful, as codes for the locale keys psgZenodo.metadata.*
     *
     * @return array{errors: string[], warnings: string[]}
     */
    public function check(array $record, Publication $publication): array
    {
        $metadata = $record['metadata'];
        $errors = [];
        if (!$this->isUsable($metadata['title'] ?? null)) {
            $errors[] = 'title';
        }
        if (empty($metadata['creators'])) {
            $errors[] = 'creators';
        }
        if (empty($metadata['publication_date'])) {
            $errors[] = 'publicationDate';
        }
        if (empty($metadata['publisher'])) {
            $errors[] = 'publisher';
        }

        $warnings = [];
        if (empty($metadata['description'])) {
            $warnings[] = 'description';
        }
        if (empty($metadata['rights'])) {
            $warnings[] = 'license';
        }
        if (empty($record['custom_fields']['journal:journal']['issn'])) {
            $warnings[] = 'issn';
        }
        foreach ($publication->getData('authors') ?? [] as $author) {
            if ($author->getOrcid() && !$author->hasVerifiedOrcid()) {
                $warnings[] = 'orcidUnverified';
                break;
            }
        }
        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * A fingerprint that changes when anything that is sent changes.
     */
    public static function hash(array $record): string
    {
        return hash('sha256', json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    //
    // Access
    //

    /**
     * @return ?array{until: ?Carbon} Null when the files are open
     */
    private function embargo(Publication $publication, ?Issue $issue, Context $context): ?array
    {
        $isRestricted = $issue
            && $context->getData('publishingMode') == Journal::PUBLISHING_MODE_SUBSCRIPTION
            && $issue->getAccessStatus() == Issue::ISSUE_ACCESS_SUBSCRIPTION
            && $publication->getData('accessStatus') != Submission::ARTICLE_ACCESS_OPEN;
        if (!$isRestricted) {
            return null;
        }
        $openFrom = $issue->getOpenAccessDate() ? Carbon::parse($issue->getOpenAccessDate()) : null;
        // Zenodo requires a date in the future; a past one means that the issue has been opened
        return $openFrom && !$openFrom->isFuture() ? null : ['until' => $openFrom];
    }

    private function access(?array $embargo): array
    {
        $access = ['record' => 'public', 'files' => $embargo ? 'restricted' : 'public'];
        if ($embargo && $embargo['until']) {
            $access['embargo'] = ['active' => true, 'until' => $embargo['until']->format('Y-m-d')];
        }
        return $access;
    }

    //
    // Description
    //

    private function additionalTitles(Publication $publication, string $locale): array
    {
        $titles = [];
        $subtitles = $publication->getSubTitles();
        if ($this->isUsable($subtitles[$locale] ?? null)) {
            $titles[] = $this->withLanguage(['title' => $subtitles[$locale], 'type' => ['id' => 'subtitle']], $locale);
        }
        foreach ($publication->getTitles() as $titleLocale => $title) {
            if ($titleLocale === $locale) {
                continue;
            }
            $full = empty($subtitles[$titleLocale]) ? $title : PKPString::concatTitleFields([$title, $subtitles[$titleLocale]]);
            if ($this->isUsable($full)) {
                $titles[] = $this->withLanguage(['title' => $full, 'type' => ['id' => 'translated-title']], $titleLocale);
            }
        }
        return $titles;
    }

    private function translatedAbstracts(Publication $publication, string $locale): array
    {
        $descriptions = [];
        foreach ($publication->getData('abstract') ?? [] as $abstractLocale => $abstract) {
            if ($abstractLocale !== $locale && $this->isUsable($abstract)) {
                $descriptions[] = $this->withLanguage([
                    'description' => PKPString::stripUnsafeHtml($abstract),
                    'type' => ['id' => 'abstract'],
                ], $abstractLocale);
            }
        }
        return $descriptions;
    }

    /**
     * Zenodo has no retracted state, so the statement goes where readers see it: in a note.
     *
     * @param RelatedNotice[] $notices
     */
    private function statements(array $notices, string $locale): array
    {
        return array_map(fn (RelatedNotice $notice) => $this->withLanguage([
            'description' => $notice->text($locale),
            'type' => ['id' => 'notes'],
        ], $locale), array_values(array_filter(
            $notices,
            fn (RelatedNotice $notice) => $notice->isAboutThisArticle && $notice->type->needsStatement()
        )));
    }

    private function subjects(Publication $publication, string $locale): array
    {
        $names = [];
        foreach (['keywords', 'subjects'] as $field) {
            foreach ($publication->getData($field, $locale) ?? [] as $entry) {
                $names[] = trim((string) (is_array($entry) ? $entry['name'] ?? '' : $entry));
            }
        }
        return array_map(fn (string $name) => ['subject' => $name], array_values(array_unique(array_filter($names))));
    }

    /**
     * The article's language first, then those of its galleys.
     */
    private function languages(Publication $publication, string $locale): array
    {
        $codes = [LocaleConversion::getIso3FromLocale($locale)];
        foreach ($publication->getData('galleys') ?? [] as $galley) { /** @var Galley $galley */
            $codes[] = LocaleConversion::getIso3FromLocale((string) $galley->getLocale());
        }
        return array_map(fn (string $code) => ['id' => $code], array_values(array_unique(array_filter($codes))));
    }

    private function publicationDate(Publication $publication, ?Issue $issue): string
    {
        $date = $publication->getData('datePublished') ?: $issue?->getDatePublished();
        // Zenodo wants a date in every draft. Before publication it is today, and it is sent again on publication.
        return Carbon::parse($date ?: 'now')->format('Y-m-d');
    }

    private function dates(Submission $submission, ?array $embargo): array
    {
        $dates = [];
        if ($submission->getData('dateSubmitted')) {
            $dates[] = [
                'date' => Carbon::parse($submission->getData('dateSubmitted'))->format('Y-m-d'),
                'type' => ['id' => 'submitted'],
            ];
        }
        if ($embargo && $embargo['until']) {
            $dates[] = ['date' => $embargo['until']->format('Y-m-d'), 'type' => ['id' => 'available']];
        }
        return $dates;
    }

    //
    // People
    //

    /**
     * Authors become creators in their order. A translator is a contributor: Zenodo's roles have no translator.
     *
     * @return array{array, array}
     */
    private function people(Publication $publication, string $locale): array
    {
        $creators = [];
        $contributors = [];
        foreach ($this->compat->contributors($publication, $locale) as $person) {
            $entry = $this->person($person);
            if (!$entry) {
                continue;
            }
            if ($person['role'] === 'author') {
                $creators[] = $entry;
            } else {
                $contributors[] = $entry + ['role' => ['id' => $person['role'] === 'editor' ? 'editor' : 'other']];
            }
        }
        return [$creators, $contributors];
    }

    private function person(array $person): ?array
    {
        if ($person['type'] !== 'person') {
            return $person['organization']
                ? ['person_or_org' => ['type' => 'organizational', 'name' => $person['organization']]]
                : null;
        }
        // Zenodo requires a family name; someone with one name only has it there
        $family = $person['familyName'] ?: $person['givenName'];
        if (!$family) {
            return null;
        }
        $entry = ['type' => 'personal', 'family_name' => $family];
        if ($person['familyName'] && $person['givenName']) {
            $entry['given_name'] = $person['givenName'];
        }
        if ($person['orcid']) {
            $entry['identifiers'] = [['scheme' => 'orcid', 'identifier' => basename(parse_url($person['orcid'], PHP_URL_PATH))]];
        }

        $affiliations = [];
        foreach ($person['affiliations'] as $affiliation) {
            $data = array_filter([
                'id' => $affiliation['ror'] ? $this->rorId($affiliation['ror']) : null,
                'name' => $affiliation['name'],
            ]);
            if ($data) {
                $affiliations[] = $data;
            }
        }
        return ['person_or_org' => $entry] + ($affiliations ? ['affiliations' => $affiliations] : []);
    }

    //
    // Journal, rights, funding
    //

    /**
     * The ISSN also lets search services that look journals up by ISSN find the article.
     */
    private function journal(Publication $publication, ?Issue $issue, Context $context, string $locale): array
    {
        $start = (string) $publication->getStartingPage();
        $end = (string) $publication->getEndingPage();
        $pages = $start !== '' && $end !== '' && $end !== $start ? "{$start}-{$end}" : $start;
        return array_filter([
            'title' => $context->getName($locale) ?: $context->getLocalizedName(),
            'issn' => $context->getData('onlineIssn') ?: $context->getData('printIssn'),
            'volume' => (string) $issue?->getVolume(),
            'issue' => (string) $issue?->getNumber(),
            'pages' => $pages !== '' ? $pages : (string) $this->compat->articleNumber($publication),
        ], fn ($value) => $value !== null && $value !== '' && $value !== '0');
    }

    private function copyright(Publication $publication, string $locale): ?string
    {
        $holder = $publication->getLocalizedData('copyrightHolder', $locale);
        $year = $publication->getData('copyrightYear');
        return $holder && $year
            // In English for every article: OJS has this text in all its releases there, and what is sent may not
            // depend on the language of whoever starts the job
            ? __('submission.copyrightStatement', ['copyrightYear' => $year, 'copyrightHolder' => $holder], 'en')
            : null;
    }

    /**
     * Creative Commons licenses are in Zenodo's vocabulary; any other is given by its address.
     */
    private function rights(string $url): array
    {
        $url = trim($url);
        $pattern = '#^https?://(?:www\.)?creativecommons\.org/(?:licenses/([a-z-]+)|publicdomain/(zero|mark))/(\d\.\d)/?(?:(?:deed|legalcode)(?:\.[a-z_-]+)?)?$#i';
        if (preg_match($pattern, $url, $match)) {
            return [['id' => match (strtolower($match[2])) {
                'zero' => 'cc0-' . $match[3],
                'mark' => 'cc-pdm-' . $match[3],
                default => 'cc-' . strtolower($match[1]) . '-' . $match[3],
            }]];
        }
        return filter_var($url, FILTER_VALIDATE_URL) ? [['title' => ['en' => $url], 'link' => $url]] : [];
    }

    private function funding(Submission $submission): array
    {
        $funding = [];
        foreach ($this->compat->funding($submission) as $funder) {
            $field = ($funder['ror'] ? ['id' => $this->rorId($funder['ror'])] : []) + ['name' => $funder['name']];
            if (!$funder['awards']) {
                $funding[] = ['funder' => $field];
            }
            foreach ($funder['awards'] as $number) {
                $funding[] = ['funder' => $field, 'award' => [
                    'number' => (string) $number,
                    // A number alone is refused for an award that is not in Zenodo's own list
                    'title' => ['en' => (string) $number],
                ]];
            }
        }
        return $funding;
    }

    //
    // Relations
    //

    /**
     * @param RelatedNotice[] $notices
     */
    private function relatedIdentifiers(
        Submission $submission,
        Publication $publication,
        ?Issue $issue,
        Context $context,
        array $references,
        array $notices,
        ?string $previousVersionDoi
    ): array {
        $related = [];
        $add = function (string $identifier, string $scheme, string $relation, ?string $type = null) use (&$related) {
            // Zenodo refuses the same relation twice
            $related[strtolower("{$relation}|{$identifier}")] = array_filter([
                'identifier' => $identifier,
                'scheme' => $scheme,
                'relation_type' => ['id' => $relation],
                'resource_type' => $type ? ['id' => $type] : null,
            ]);
        };

        $add($this->landingPage($submission, $publication, $context), 'url', 'isidenticalto', self::ARTICLE);
        foreach (['onlineIssn', 'printIssn'] as $field) {
            if ($context->getData($field)) {
                $add($context->getData($field), 'issn', 'ispublishedin', self::JOURNAL);
            }
        }
        if ($issue?->getDoi()) {
            $add($issue->getDoi(), 'doi', 'ispartof', self::JOURNAL);
        }
        if ($previousVersionDoi) {
            $add($previousVersionDoi, 'doi', 'isnewversionof', self::ARTICLE);
        }
        foreach ($notices as $notice) {
            if ($notice->doi) {
                // DataCite's IsCorrectedBy and similar are not in Zenodo's list, so the plain relation is used
                $add($notice->doi, 'doi', $notice->isAboutThisArticle ? 'isreferencedby' : 'references', self::ARTICLE);
            }
        }
        $own = $publication->getDoi();
        foreach ($references as $reference) {
            if ($reference['identifier'] && !DoiIdentifier::same($reference['identifier'], $own)) {
                $add($reference['identifier'], $reference['scheme'], 'cites');
            }
        }
        return array_values($related);
    }

    private function landingPage(Submission $submission, Publication $publication, Context $context): string
    {
        $request = Application::get()->getRequest();
        $path = [$publication->getData('urlPath') ?: $submission->getId()];
        if ($context->getData(Context::SETTING_DOI_VERSIONING) && $submission->getData('currentPublicationId') !== $publication->getId()) {
            $path = [...$path, 'version', $publication->getId()];
        }
        return $request->getDispatcher()->url(
            $request,
            Application::ROUTE_PAGE,
            $context->getPath(),
            'article',
            'view',
            $path,
            urlLocaleForPage: ''
        );
    }

    //
    // Helpers
    //

    private function rorId(string $ror): string
    {
        return basename((string) parse_url($ror, PHP_URL_PATH));
    }

    private function withLanguage(array $entry, string $locale): array
    {
        $code = LocaleConversion::getIso3FromLocale($locale);
        return $code ? $entry + ['lang' => ['id' => $code]] : $entry;
    }

    /**
     * Zenodo refuses titles and descriptions of fewer than three characters.
     */
    private function isUsable(?string $text): bool
    {
        return mb_strlen(trim(strip_tags((string) $text))) >= 3;
    }
}
