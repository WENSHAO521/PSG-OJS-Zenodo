<?php

/**
 * @file plugins/generic/psgZenodo/tests/integration/WorkflowTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The whole way of an article through reservation, publication and verification.
 */

namespace APP\plugins\generic\psgZenodo\tests\integration;

use APP\plugins\generic\psgZenodo\classes\state\DoiStatus;
use APP\plugins\generic\psgZenodo\classes\state\FileStatus;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\RecordStatus;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PKP\doi\Doi;

#[CoversNothing]
class WorkflowTest extends ZenodoTestCase
{
    /** Cases 2 and 3 of the specification */
    public function testReservesADoiAndWritesItToOjs(): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);

        $job = $this->perform(Operation::Reserve, $record);

        $this->assertSame('succeeded', $job->status->value, (string) $job->last_error);
        $record->refresh();
        $this->assertSame(WorkflowStatus::DoiAssigned, $record->workflow_status);
        $this->assertSame(DoiStatus::Assigned, $record->doi_status);
        $this->assertSame(RecordStatus::Draft, $record->record_status);
        $this->assertSame("10.5072/zenodo.{$record->zenodo_draft_id}", $record->doi);
        $this->assertNull($record->zenodo_record_id);

        $doi = $this->article($submission)->getData('doiObject');
        $this->assertSame($record->doi, $doi->getData('doi'));
        // Reserved must never look registered
        $this->assertSame(Doi::STATUS_UNREGISTERED, $doi->getData('status'));
        $this->assertCount(1, $this->zenodo->drafts());
        $this->assertCount(0, $this->zenodo->published());
    }

    public function testPublishesAndRegisters(): void
    {
        [$submission, $record] = $this->depositedArticle();

        $this->assertSame(WorkflowStatus::Verified, $record->workflow_status);
        $this->assertSame(DoiStatus::Registered, $record->doi_status);
        $this->assertSame(RecordStatus::Published, $record->record_status);
        $this->assertSame(FileStatus::Verified, $record->file_status);
        $this->assertSame($record->doi, $record->zenodo_version_doi);
        $this->assertNotNull($record->zenodo_concept_doi);
        $this->assertNotSame($record->zenodo_concept_doi, $record->zenodo_version_doi);
        $this->assertSame('found', $record->doi_check);

        $doi = $this->article($submission)->getData('doiObject');
        $this->assertSame(Doi::STATUS_REGISTERED, $doi->getData('status'));
        $this->assertCount(1, $this->zenodo->published());
        $this->assertCount(1, $this->zenodo->published()[0]['files']);
    }
}
