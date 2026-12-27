<?php

/**
 * @file plugins/generic/psgZenodo/tests/unit/RulesTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The rules that need no OJS: telling DOIs apart, waiting times, and which state can follow which.
 */

namespace APP\plugins\generic\psgZenodo\tests\unit;

use APP\plugins\generic\psgZenodo\classes\api\ErrorKind;
use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\plugins\generic\psgZenodo\classes\queue\JobExecutor;
use APP\plugins\generic\psgZenodo\classes\state\DoiProvider;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(DoiIdentifier::class)]
#[CoversClass(WorkflowStatus::class)]
#[CoversClass(JobExecutor::class)]
class RulesTest extends TestCase
{
    public static function dois(): array
    {
        return [
            ['10.63802/jt.v1i1.1', DoiProvider::Crossref],
            ['https://doi.org/10.5281/zenodo.123', DoiProvider::Zenodo],
            ['10.5072/zenodo.123', DoiProvider::ZenodoSandbox],
            ['10.1234/abc', DoiProvider::Other],
            // Looks like one, but is somebody else's
            ['10.1234/zenodo.123', DoiProvider::Other],
            [null, DoiProvider::None],
            ['', DoiProvider::None],
        ];
    }

    #[DataProvider('dois')]
    public function testWhoseDoiItIs(?string $doi, DoiProvider $provider): void
    {
        $this->assertSame($provider, DoiIdentifier::provider($doi, ['10.63802']));
    }

    public function testADoiIsTheSameInEveryNotation(): void
    {
        foreach (['doi:10.5281/ZENODO.5', ' https://doi.org/10.5281/zenodo.5 ', 'http://dx.doi.org/10.5281/zenodo.5'] as $notation) {
            $this->assertTrue(DoiIdentifier::same($notation, '10.5281/zenodo.5'), $notation);
        }
        $this->assertFalse(DoiIdentifier::same('10.5281/zenodo.5', '10.5281/zenodo.55'));
        $this->assertFalse(DoiIdentifier::same(null, null));
        $this->assertNull(DoiIdentifier::normalize('zenodo.5'));
        $this->assertSame('10.1234/a.b', DoiIdentifier::findInText('See https://doi.org/10.1234/a.b.'));
        $this->assertSame('5', DoiIdentifier::zenodoRecordId('10.5281/zenodo.5'));
        $this->assertNull(DoiIdentifier::zenodoRecordId('10.63802/zenodo.5'));
    }

    public function testWaitingGrowsAndHasALimit(): void
    {
        $longest = 0;
        foreach (range(1, 12) as $attempt) {
            $wait = JobExecutor::backoff($attempt);
            $this->assertGreaterThan(0, $wait);
            $longest = max($longest, $wait);
        }
        $this->assertGreaterThan(JobExecutor::backoff(1) * 4, JobExecutor::backoff(6));
        $this->assertLessThanOrEqual(6 * 3600 * 1.5, $longest);
    }

    public function testEveryStateHasAWayOnOrIsAnEnd(): void
    {
        $this->assertCount(19, WorkflowStatus::cases());
        foreach (WorkflowStatus::cases() as $status) {
            $next = array_filter(WorkflowStatus::cases(), $status->canBecome(...));
            $this->assertNotSame([], $next, $status->value);
        }
        // What is public can not go back to being a reservation
        foreach ([WorkflowStatus::Published, WorkflowStatus::Verified, WorkflowStatus::Retracted] as $status) {
            foreach ([WorkflowStatus::DoiReserved, WorkflowStatus::DoiAssigned, WorkflowStatus::DraftCreated, WorkflowStatus::Cancelled] as $earlier) {
                $this->assertFalse($status->canBecome($earlier), "{$status->value} to {$earlier->value}");
            }
        }
    }

    public function testOnlyTemporaryErrorsAreRetried(): void
    {
        foreach (ErrorKind::cases() as $kind) {
            $this->assertIsBool($kind->isRetryable());
        }
        $this->assertFalse(ErrorKind::Unauthorized->isRetryable());
        $this->assertFalse(ErrorKind::Invalid->isRetryable());
    }
}
