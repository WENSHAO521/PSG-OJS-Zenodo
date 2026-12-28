<?php

/**
 * @file plugins/generic/psgZenodo/tests/integration/MetadataTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief What an article's metadata becomes in a Zenodo record.
 */

namespace APP\plugins\generic\psgZenodo\tests\integration;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\plugins\generic\psgZenodo\classes\metadata\MetadataMapper;
use APP\plugins\generic\psgZenodo\classes\metadata\RelatedNotice;
use APP\plugins\generic\psgZenodo\classes\state\NoticeType;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use APP\submission\Submission;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\facades\Locale;

#[CoversClass(MetadataMapper::class)]
class MetadataTest extends ZenodoTestCase
{
    private function map(Submission $submission, array $notices = []): array
    {
        $submission = Repo::submission()->get($submission->getId());
        return app(MetadataMapper::class)->map($submission, $submission->getCurrentPublication(), $this->journal, $notices);
    }

    public function testTitlesAbstractsAndKeywordsInTwoLanguages(): void
    {
        $submission = $this->createArticle(data: [
            'subtitle' => ['en' => 'A report'],
            'keywords' => ['en' => ['tests', 'reliability', 'tests']],
        ]);
        $metadata = $this->map($submission)['metadata'];
        $this->assertSame('On the reliability of tests', $metadata['title']);
        $this->assertSame([
            ['title' => 'A report', 'type' => ['id' => 'subtitle'], 'lang' => ['id' => 'eng']],
            ['title' => '论测试的可靠性', 'type' => ['id' => 'translated-title'], 'lang' => ['id' => 'zho']],
        ], $metadata['additional_titles']);
        $this->assertSame('<p>We test <em>tests</em>.</p>', $metadata['description']);
        $this->assertSame([['description' => '<p>我们测试了测试。</p>', 'type' => ['id' => 'abstract'], 'lang' => ['id' => 'zho']]], $metadata['additional_descriptions']);
        $this->assertSame([['subject' => 'tests'], ['subject' => 'reliability']], $metadata['subjects']);
        $this->assertSame([['id' => 'eng']], $metadata['languages']);
        $this->assertSame('publication-article', $metadata['resource_type']['id']);
    }

    public function testAuthorsKeepTheirOrderAndNames(): void
    {
        $submission = $this->createArticle();
        $publicationId = $submission->getCurrentPublication()->getId();
        // Added last, but first in the order; and one with a single name
        $this->addAuthor($publicationId, $this->journal, 'Mina', 'Kim', ['seq' => 0, 'orcid' => 'https://orcid.org/0000-0002-1825-0097', 'orcidIsVerified' => true]);
        $this->addAuthor($publicationId, $this->journal, 'Sukarno', '', ['seq' => 2, 'orcid' => 'https://orcid.org/0000-0001-5109-3700']);
        $creators = $this->map($submission)['metadata']['creators'];
        $this->assertSame([
            ['person_or_org' => ['type' => 'personal', 'family_name' => 'Kim', 'given_name' => 'Mina', 'identifiers' => [['scheme' => 'orcid', 'identifier' => '0000-0002-1825-0097']]]],
            ['person_or_org' => ['type' => 'personal', 'family_name' => 'Li', 'given_name' => 'Yan']],
            // Not confirmed by its owner, so it is not passed on
            ['person_or_org' => ['type' => 'personal', 'family_name' => 'Sukarno']],
        ], $creators);
        $check = app(MetadataMapper::class)->check($this->map($submission), $this->article($submission));
        $this->assertContains('orcidUnverified', $check['warnings']);
        $this->assertSame([], $check['errors']);
    }

    public function testAffiliationsWithAndWithoutRor(): void
    {
        $submission = $this->createArticle();
        $author = Repo::author()->getCollector()->filterByPublicationIds([$submission->getCurrentPublication()->getId()])->getMany()->first();
        $affiliation = Repo::affiliation()->newDataObject(['authorId' => $author->getId(), 'name' => ['en' => 'Sejong Institute']]);
        Repo::affiliation()->add($affiliation);
        $rorId = Repo::ror()->add(Repo::ror()->newDataObject(['ror' => 'https://ror.org/0testid99', 'displayLocale' => 'en', 'isActive' => true, 'searchPhrase' => 'x', 'name' => ['en' => 'An institute that does not exist']]));
        $this->assertGreaterThan(0, $rorId);
        Repo::affiliation()->add(Repo::affiliation()->newDataObject(['authorId' => $author->getId(), 'ror' => 'https://ror.org/0testid99']));
        $this->assertSame([
            ['name' => 'Sejong Institute'],
            ['id' => '0testid99', 'name' => 'An institute that does not exist'],
        ], $this->map($submission)['metadata']['creators'][0]['affiliations']);
    }

    public function testJournalIssueAndPages(): void
    {
        $submission = $this->publishInOjs($this->createArticle());
        $record = $this->map($submission);
        $this->assertSame([
            'title' => 'Journal of Tests', 'issn' => '2049-3630', 'volume' => '3', 'issue' => '2', 'pages' => '12-34',
        ], $record['custom_fields']['journal:journal']);
        $this->assertSame('Panorama Scholarly Group', $record['metadata']['publisher']);
        $this->assertSame($this->article($submission)->getData('datePublished'), $record['metadata']['publication_date']);
        $this->assertSame(['record' => 'public', 'files' => 'public'], $record['access']);
        $related = $record['metadata']['related_identifiers'];
        $this->assertStringEndsWith("/{$this->journal->getPath()}/article/view/{$submission->getId()}", $related[0]['identifier']);
        $this->assertSame('2049-3630', $related[1]['identifier']);
    }

    public function testWhatIsSentDoesNotDependOnTheLanguageOfTheReader(): void
    {
        $submission = $this->publishInOjs($this->createArticle());
        $notice = [new RelatedNotice(NoticeType::CorrectionNotice, '2026-03-01', 'Table 2 was wrong', null)];
        $before = Locale::getLocale();
        $english = $this->map($submission, $notice);
        $this->assertMatchesRegularExpression('/^Copyright \(c\) \d{4} /', $english['metadata']['copyright']);
        try {
            foreach (['zh_Hant', 'ko'] as $locale) {
                Locale::setLocale($locale);
                $this->assertSame($english, $this->map($submission, $notice), $locale);
            }
        } finally {
            Locale::setLocale($before);
        }
    }

    public function testReferencesGiveOnlyTheDoisTheySpellOut(): void
    {
        $submission = $this->createArticle();
        Repo::publication()->edit($submission->getCurrentPublication(), ['citationsRaw' => "Li, Y. (2020). A paper. https://doi.org/10.1234/abc.5\nKim, M. (2019). A book without a DOI."]);
        $metadata = $this->map($submission)['metadata'];
        $this->assertSame([
            ['reference' => 'Li, Y. (2020). A paper. https://doi.org/10.1234/abc.5', 'scheme' => 'doi', 'identifier' => '10.1234/abc.5'],
            ['reference' => 'Kim, M. (2019). A book without a DOI.'],
        ], $metadata['references']);
        $cited = array_values(array_filter($metadata['related_identifiers'], fn ($entry) => $entry['relation_type']['id'] === 'cites'));
        $this->assertSame(['10.1234/abc.5'], array_column($cited, 'identifier'));
    }

    public static function licenses(): array
    {
        return [
            ['https://creativecommons.org/licenses/by/4.0', [['id' => 'cc-by-4.0']]],
            ['http://creativecommons.org/licenses/by-nc-nd/3.0/deed.ko', [['id' => 'cc-by-nc-nd-3.0']]],
            ['https://creativecommons.org/publicdomain/zero/1.0/', [['id' => 'cc0-1.0']]],
            ['https://journal.example.org/license', [['title' => ['en' => 'https://journal.example.org/license'], 'link' => 'https://journal.example.org/license']]],
        ];
    }

    #[DataProvider('licenses')]
    public function testLicenses(string $url, array $rights): void
    {
        $submission = $this->createArticle(data: ['licenseUrl' => $url]);
        $this->assertSame($rights, $this->map($submission)['metadata']['rights']);
    }

    public function testAnEmbargoedIssueKeepsItsFilesClosed(): void
    {
        app()->get('context')->edit($this->journal, ['publishingMode' => \APP\journal\Journal::PUBLISHING_MODE_SUBSCRIPTION], \APP\core\Application::get()->getRequest());
        $this->journal = \APP\core\Application::getContextDAO()->getById($this->journal->getId());
        $open = Carbon::now()->addMonths(6)->startOfDay();
        $issueId = $this->createIssue($this->journal, true, ['accessStatus' => \APP\issue\Issue::ISSUE_ACCESS_SUBSCRIPTION, 'openAccessDate' => $open->format('Y-m-d')]);
        $submission = $this->publishInOjs($this->createArticle(), $issueId);
        $access = $this->map($submission)['access'];
        $this->assertSame('restricted', $access['files']);
        $this->assertSame(['active' => true, 'until' => $open->format('Y-m-d')], $access['embargo']);
    }

    public function testNoticesAreTextAndCarryNoMarkup(): void
    {
        $submission = $this->createArticle();
        $metadata = $this->map($submission, [new RelatedNotice(NoticeType::RetractionNotice, '2026-03-01', 'Wrong <script>alert(1)</script> data', '10.5281/zenodo.77')])['metadata'];
        $note = end($metadata['additional_descriptions']);
        $this->assertSame('notes', $note['type']['id']);
        $this->assertStringContainsString('RETRACTED: this article was retracted on 2026-03-01', $note['description']);
        $this->assertStringNotContainsString('<script>', $note['description']);
        $this->assertContains('10.5281/zenodo.77', array_column($metadata['related_identifiers'], 'identifier'));
    }

    public function testNothingIsMadeUp(): void
    {
        $submission = $this->createArticle(data: ['pages' => null, 'abstract' => [], 'title' => ['en' => 'Hi']]);
        $record = $this->map($submission);
        foreach (['funding', 'references', 'contributors', 'subjects', 'copyright', 'description'] as $field) {
            $this->assertArrayNotHasKey($field, $record['metadata']);
        }
        $this->assertArrayNotHasKey('affiliations', $record['metadata']['creators'][0]);
        $this->assertSame(['title'], app(MetadataMapper::class)->check($record, $this->article($submission))['errors']);
    }

    public function testTheFingerprintFollowsTheContent(): void
    {
        $submission = $this->createArticle();
        $before = MetadataMapper::hash($this->map($submission));
        $this->assertSame($before, MetadataMapper::hash($this->map($submission)));
        Repo::publication()->edit($this->article($submission), ['title' => ['en' => 'Another title altogether']]);
        $this->assertNotSame($before, MetadataMapper::hash($this->map($submission)));
        $this->assertTrue(DoiIdentifier::same('https://doi.org/10.5281/Zenodo.1', '10.5281/zenodo.1'));
    }
}
