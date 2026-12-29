<?php

/**
 * @file plugins/generic/psgZenodo/tests/unit/SubmissionDatePolicyTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 */

namespace APP\plugins\generic\psgZenodo\tests\unit;

use APP\plugins\generic\psgZenodo\classes\doi\SubmissionDatePolicy;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SubmissionDatePolicy::class)]
class SubmissionDatePolicyTest extends TestCase
{
    public static function transitionCases(): array
    {
        $transition = ['effectiveFrom' => '2027-01-01', 'priorRoute' => 'crossref'];
        return [
            'legacy' => [DoiRoute::Zenodo, $transition, '2026-12-31 23:59:59', DoiRoute::Crossref],
            'inclusive boundary' => [DoiRoute::Zenodo, $transition, '2027-01-01 00:00:00', DoiRoute::Zenodo],
            'later' => [DoiRoute::Zenodo, $transition, '2027-02-01 11:30:00', DoiRoute::Zenodo],
            'recorded calendar' => [DoiRoute::Zenodo, $transition, new DateTimeImmutable('2027-01-01T00:00:00+08:00'), DoiRoute::Zenodo],
            'missing' => [DoiRoute::Zenodo, $transition, null, DoiRoute::Manual],
            'bad day' => [DoiRoute::Zenodo, $transition, '2027-02-30 10:00:00', DoiRoute::Manual],
            'bad time' => [DoiRoute::Zenodo, $transition, '2027-01-01 25:00:00', DoiRoute::Manual],
            'malformed cutoff' => [DoiRoute::Zenodo, ['effectiveFrom' => '2027-02-30', 'priorRoute' => 'crossref'], '2027-02-01', DoiRoute::Manual],
            'malformed old route' => [DoiRoute::Zenodo, ['effectiveFrom' => '2027-01-01', 'priorRoute' => 'bad'], '2026-12-31', DoiRoute::Manual],
            'no prior setting' => [DoiRoute::Zenodo, ['effectiveFrom' => '2027-01-01'], '2026-12-31', DoiRoute::Manual],
            'no gate' => [DoiRoute::Zenodo, [], null, DoiRoute::Zenodo],
            'cleared gate' => [DoiRoute::None, ['effectiveFrom' => '', 'priorRoute' => 'crossref'], null, DoiRoute::None],
            'prior inherit' => [DoiRoute::Zenodo, ['effectiveFrom' => '2027-01-01', 'priorRoute' => 'inherit'], '2026-12-31', DoiRoute::Inherit],
            'reverse transition' => [DoiRoute::Crossref, ['effectiveFrom' => '2027-01-01', 'priorRoute' => 'zenodo'], '2026-12-31', DoiRoute::Zenodo],
        ];
    }

    #[DataProvider('transitionCases')]
    public function testRoute(DoiRoute $configured, array $options, mixed $dateSubmitted, DoiRoute $expected): void
    {
        $this->assertSame($expected, SubmissionDatePolicy::route($configured, $options, $dateSubmitted));
    }

    public function testCalendarDatesAreExact(): void
    {
        $this->assertTrue(SubmissionDatePolicy::validDate('2028-02-29'));
        foreach (['2027-02-29', '2027-1-01', '2027-01-01 ', '', '0000-01-01', null, ['2027-01-01']] as $date) {
            $this->assertFalse(SubmissionDatePolicy::validDate($date));
        }
    }
}
