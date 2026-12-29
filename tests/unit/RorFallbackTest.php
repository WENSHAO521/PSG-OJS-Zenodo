<?php

/**
 * @file plugins/generic/psgZenodo/tests/unit/RorFallbackTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 */

namespace APP\plugins\generic\psgZenodo\tests\unit;

use APP\plugins\generic\psgZenodo\classes\api\ApiException;
use APP\plugins\generic\psgZenodo\classes\api\ErrorKind;
use APP\plugins\generic\psgZenodo\classes\api\RorFallback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RorFallback::class)]
class RorFallbackTest extends TestCase
{
    private function record(): array
    {
        return [
            'metadata' => [
                'creators' => [[
                    'person_or_org' => ['identifiers' => [['scheme' => 'orcid', 'identifier' => '0000-0002-1825-0097']]],
                    'affiliations' => [
                        ['id' => '01x7hvy53', 'name' => 'Panorama Scholarly Group Limited'],
                        ['id' => '03yrm5c26', 'name' => 'Other institution'],
                    ],
                ]],
                'contributors' => [['affiliations' => [['id' => '01x7hvy53', 'name' => 'Panorama Scholarly Group Limited']]]],
                'funding' => [[
                    'funder' => ['id' => '01x7hvy53', 'name' => 'Panorama Scholarly Group Limited'],
                    'award' => ['number' => 'A-12', 'title' => ['en' => 'A-12']],
                ]],
                'identifiers' => [['scheme' => 'urn', 'identifier' => 'urn:psg-ojs:local:pub-123']],
            ],
            'pids' => ['doi' => ['identifier' => '10.5072/zenodo.123']],
        ];
    }

    public function testOnlyRejectedRorIsReplacedWithItsExistingName(): void
    {
        $record = $this->record();
        $record['metadata']['funding'][0]['funder']['id'] = '03yrm5c26';
        $expected = $record;
        unset($expected['metadata']['creators'][0]['affiliations'][0]['id']);
        unset($expected['metadata']['contributors'][0]['affiliations'][0]['id']);
        $error = new ApiException(ErrorKind::Invalid, 'Zenodo answered 400: Invalid value 01x7hvy53.', 400);
        $this->assertSame(['01x7hvy53'], RorFallback::apply($record, $error));
        $this->assertSame($expected, $record);
        $this->assertSame([], RorFallback::apply($record, $error));
    }

    public function testFieldErrorWithExactRor(): void
    {
        $record = $this->record();
        $error = new ApiException(ErrorKind::Invalid, 'Validation error', 400, [[
            'field' => 'metadata.creators.0.affiliations.1.id',
            'messages' => ['Invalid value 03yrm5c26.'],
        ]]);
        $this->assertSame(['03yrm5c26'], RorFallback::apply($record, $error));
        $this->assertSame(['name' => 'Other institution'], $record['metadata']['creators'][0]['affiliations'][1]);
        $this->assertSame('01x7hvy53', $record['metadata']['creators'][0]['affiliations'][0]['id']);
    }

    public function testPreciseFieldErrorPreservesSameIdElsewhere(): void
    {
        $record = $this->record();
        $error = new ApiException(ErrorKind::Invalid, 'Zenodo answered 400: Invalid value 01x7hvy53.', 400, [[
            'field' => 'metadata.creators.0.affiliations.0.id',
            'messages' => ['Invalid value 01x7hvy53.'],
        ]]);
        $this->assertSame(['01x7hvy53'], RorFallback::apply($record, $error));
        $expected = $this->record();
        unset($expected['metadata']['creators'][0]['affiliations'][0]['id']);
        $this->assertSame($expected, $record);
    }

    public function testPreciseFundingErrorPreservesAffiliations(): void
    {
        $record = $this->record();
        $error = new ApiException(ErrorKind::Invalid, 'Validation error', 400, [[
            'field' => 'metadata.funding[0].funder.id',
            'messages' => ['Invalid value 01x7hvy53.'],
        ]]);
        $this->assertSame(['01x7hvy53'], RorFallback::apply($record, $error));
        $expected = $this->record();
        unset($expected['metadata']['funding'][0]['funder']['id']);
        $this->assertSame($expected, $record);
    }

    public function testUnscopedErrorForTwoVocabulariesDoesNotGuess(): void
    {
        $record = $this->record();
        $error = new ApiException(ErrorKind::Invalid, 'Zenodo answered 400: Invalid value 01x7hvy53.', 400);
        $this->assertSame([], RorFallback::apply($record, $error));
        $this->assertSame($this->record(), $record);
    }

    public function testUnrelatedOrUncertainErrorsDoNotChangeMetadata(): void
    {
        $record = $this->record();
        foreach ([
            new ApiException(ErrorKind::Invalid, 'Zenodo answered 400: Invalid title.', 400),
            new ApiException(ErrorKind::Invalid, 'Zenodo answered 400: Invalid value 01x7hvy54.', 400),
            new ApiException(ErrorKind::Transient, 'Invalid value 01x7hvy53.', 503, outcomeUnknown: true),
            new ApiException(ErrorKind::Invalid, 'Invalid value 01x7hvy53.', 400, outcomeUnknown: true),
            new ApiException(ErrorKind::Invalid, 'Validation error', 400, [['field' => 'metadata.title', 'messages' => ['Invalid value 01x7hvy53.']]]),
        ] as $error) {
            $this->assertSame([], RorFallback::apply($record, $error));
            $this->assertSame($this->record(), $record);
        }
    }

    public function testNoNameMeansNoFallback(): void
    {
        $record = ['metadata' => ['creators' => [['affiliations' => [['id' => '01x7hvy53', 'name' => ' ']]]]]];
        $before = $record;
        $error = new ApiException(ErrorKind::Invalid, 'Zenodo answered 400: Invalid value 01x7hvy53.', 400);
        $this->assertSame([], RorFallback::apply($record, $error));
        $this->assertSame($before, $record);
    }
}
