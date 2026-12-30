<?php

/**
 * @file plugins/generic/psgZenodo/tests/integration/FilesTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Which files may leave the site, and how their copies are checked.
 */

namespace APP\plugins\generic\psgZenodo\tests\integration;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\files\DoiTextCheck;
use APP\plugins\generic\psgZenodo\classes\files\FileCollector;
use APP\plugins\generic\psgZenodo\classes\files\FileProblem;
use APP\plugins\generic\psgZenodo\classes\files\FileSync;
use APP\plugins\generic\psgZenodo\classes\files\LocalFile;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\submissionFile\SubmissionFile;

#[CoversClass(FileCollector::class)]
#[CoversClass(FileSync::class)]
#[CoversClass(DoiTextCheck::class)]
class FilesTest extends ZenodoTestCase
{
    /** @return array{LocalFile[], string[]} The files, and the codes of the problems */
    private function collect(Submission $submission): array
    {
        $collector = app(FileCollector::class);
        $submission = Repo::submission()->get($submission->getId());
        $files = $collector->collect($submission, $submission->getCurrentPublication(), $this->journal);
        return [$files, array_map(fn (FileProblem $problem) => $problem->code, $collector->problems())];
    }

    public function testNothingOfAnUnpublishedArticleIsTaken(): void
    {
        $submission = $this->createArticle();
        $this->addGalley($submission, $this->pdf('x'));
        $this->assertSame([[], ['notPublished']], $this->collect($submission));
    }

    public function testReviewAndEditingFilesAreNeverTaken(): void
    {
        $submission = $this->createArticle();
        foreach ([
            SubmissionFile::SUBMISSION_FILE_SUBMISSION, SubmissionFile::SUBMISSION_FILE_NOTE, SubmissionFile::SUBMISSION_FILE_REVIEW_FILE,
            SubmissionFile::SUBMISSION_FILE_REVIEW_ATTACHMENT, SubmissionFile::SUBMISSION_FILE_REVIEW_REVISION, SubmissionFile::SUBMISSION_FILE_FINAL,
            SubmissionFile::SUBMISSION_FILE_COPYEDIT, SubmissionFile::SUBMISSION_FILE_PRODUCTION_READY, SubmissionFile::SUBMISSION_FILE_ATTACHMENT, SubmissionFile::SUBMISSION_FILE_QUERY,
        ] as $stage) {
            // Even when such a file is wrongly attached to a galley
            $galley = Repo::galley()->get($this->addGalley($submission, $this->pdf("secret {$stage}")));
            DB::table('submission_files')->where('submission_file_id', $galley->getData('submissionFileId'))->update(['file_stage' => $stage]);
        }
        $submission = $this->publishInOjs($submission);
        $this->assertSame([[], ['none']], $this->collect($submission));
        $this->addGalley($submission, $this->pdf('public'));
        [$files] = $this->collect($submission);
        $this->assertSame([hash('sha256', $this->pdf('public'))], array_column($files, 'sha256'));
    }

    public function testBadFilesStopTheDeposit(): void
    {
        $submission = $this->publishInOjs($this->createArticle());
        $this->addGalley($submission, '<html>This is no PDF</html>');
        $this->assertSame([[], ['contentMismatch']], $this->collect($submission));

        $submission = $this->publishInOjs($this->createArticle());
        $galley = Repo::galley()->get($this->addGalley($submission, $this->pdf('x')));
        app()->get('file')->fs->delete(Repo::submissionFile()->get($galley->getData('submissionFileId'))->getData('path'));
        $this->assertSame([[], ['missing']], $this->collect($submission));
    }

    public function testNamesAreSafeAndTheSameContentIsTakenOnce(): void
    {
        $submission = $this->publishInOjs($this->createArticle());
        $this->addGalley($submission, $this->pdf('one'), label: 'PDF (한국어)');
        $this->addGalley($submission, $this->pdf('one'), label: '../../etc');
        $this->addGalley($submission, $this->pdf('two'), label: 'PDF (한국어)');
        [$files, $problems] = $this->collect($submission);
        $this->assertSame(['duplicate'], $problems);
        $this->assertCount(2, array_unique(array_column($files, 'key')));
        foreach ($files as $file) {
            $this->assertMatchesRegularExpression('/^[\p{L}\p{N}._-]+\.pdf$/u', $file->key);
            $this->assertStringNotContainsString('..', $file->key);
        }
    }

    public function testAPublishedRecordIsNotMadeWhenZenodosCopyDiffers(): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $this->perform(Operation::Reserve, $record);
        $this->addGalley($submission, $this->pdf($record->refresh()->doi));
        $this->publishInOjs($submission);
        $this->zenodo->corruptsUploads = true;
        $job = $this->perform(Operation::Publish, $record);
        $this->assertNotSame('succeeded', $job->status->value);
        $this->drain();
        $record->refresh();
        $this->assertCount(0, $this->zenodo->published());
        $this->assertSame('mismatch', $record->file_status->value);
        $this->assertSame('manual_review_required', $record->workflow_status->value);

        $this->zenodo->corruptsUploads = false;
        $this->assertSame('succeeded', $this->perform(Operation::Publish, $record)->status->value);
        $this->assertCount(1, $this->zenodo->published());
        $this->assertSame('verified', $record->refresh()->file_status->value);
    }

    public function testAnUploadThatBreaksOffIsFinishedLater(): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $this->perform(Operation::Reserve, $record);
        $this->addGalley($submission, $this->pdf('one ' . $record->refresh()->doi));
        $this->addGalley($submission, $this->pdf('two ' . $record->doi), label: 'Two');
        $this->publishInOjs($submission);
        $this->zenodo->fail('PUT', '#/content$#', 502);
        $this->perform(Operation::Publish, $record);
        $this->assertCount(0, $this->zenodo->published());
        $this->drain();
        $this->assertCount(2, $this->zenodo->published()[0]['files']);
    }

    public function testManuallyUploadedSameNameFileIsNotOverwritten(): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $this->perform(Operation::Reserve, $record);
        $this->addGalley($submission, $this->pdf($record->refresh()->doi));
        $submission = $this->publishInOjs($submission);
        [$files] = $this->collect($submission);
        $foreign = ['key' => $files[0]->key, 'status' => 'completed', 'size' => 6, 'checksum' => 'md5:' . md5('manual')];
        $this->zenodo->state['records'][$record->zenodo_draft_id]['files'][$files[0]->key] = $foreign;
        $job = $this->perform(Operation::Publish, $record);
        $this->assertSame('review_foreignFiles', $job->last_error_code);
        $this->assertSame($foreign, $this->zenodo->drafts()[0]['files'][$files[0]->key]);
        $this->assertCount(0, $this->zenodo->published());
        $this->assertEmpty(array_filter($this->zenodo->log, fn ($call) => $call['method'] === 'DELETE'));
    }

    public function testPreviouslyOwnedFileManuallyReplacedIsNotOverwritten(): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $this->perform(Operation::Reserve, $record);
        $this->addGalley($submission, $this->pdf($record->refresh()->doi));
        $submission = $this->publishInOjs($submission);
        $this->assertSame('succeeded', $this->perform(Operation::Prepare, $record)->status->value);
        [$files] = $this->collect($submission);
        $manual = ['key' => $files[0]->key, 'status' => 'completed', 'size' => 6, 'checksum' => 'md5:' . md5('manual')];
        $this->zenodo->state['records'][$record->zenodo_draft_id]['files'][$files[0]->key] = $manual;
        $job = $this->perform(Operation::Publish, $record);
        $this->assertSame('review_foreignFiles', $job->last_error_code);
        $this->assertSame($manual, $this->zenodo->drafts()[0]['files'][$files[0]->key]);
        $this->assertCount(0, $this->zenodo->published());
    }

    public function testExtraRemoteFilesAndDuplicatesAreAccountedFor(): void
    {
        [$submission, $record] = $this->depositedArticle();
        [$files] = $this->collect($submission);
        $remote = &$this->zenodo->state['records'][$record->zenodo_record_id]['files'];
        $remote['extra.pdf'] = ['key' => 'extra.pdf', 'status' => 'completed', 'size' => 5, 'checksum' => 'md5:' . md5('extra')];
        $this->assertSame(['extra.pdf'], app(FileSync::class)->compare($record, array_values($remote), $files));
        $job = $this->perform(Operation::Verify, $record);
        $this->assertSame('review_filesDiffer', $job->last_error_code);
        $this->assertSame('mismatch', $record->refresh()->file_status->value);
        $this->assertArrayHasKey('extra.pdf', $remote);
    }

    public function testFileAddedAfterUploadBlocksPublication(): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $this->perform(Operation::Reserve, $record);
        $this->addGalley($submission, $this->pdf($record->refresh()->doi));
        $this->publishInOjs($submission);
        $this->zenodo->afterRequest = function (string $method, string $path) use ($record) {
            if ($method === 'POST' && str_ends_with($path, '/commit')) {
                $this->zenodo->state['records'][$record->zenodo_draft_id]['files']['extra.pdf'] = ['key' => 'extra.pdf', 'status' => 'completed', 'size' => 5, 'checksum' => 'md5:' . md5('extra')];
            }
        };
        $job = $this->perform(Operation::Publish, $record);
        $this->assertSame('review_filesDiffer', $job->last_error_code);
        $this->assertCount(0, $this->zenodo->published());
    }

    public function testThePdfMustShowTheReservedDoi(): void
    {
        $this->routeToZenodo();
        foreach (['nothing' => 'unknown', '10.5072/zenodo.1' => 'other'] as $text => $result) {
            $submission = $this->createArticle();
            $record = $this->record($submission);
            $this->perform(Operation::Reserve, $record);
            $this->addGalley($submission, $this->pdf($text));
            $this->publishInOjs($submission);
            $job = $this->perform(Operation::Publish, $record);
            $this->assertSame('failed', $job->status->value);
            $this->assertSame(["review_doiCheck_{$result}", $result], [$record->refresh()->last_error_code, $record->doi_check]);
            $record->fill(['doi_check' => 'confirmed'])->save();
            $this->assertSame('succeeded', $this->perform(Operation::Publish, $record)->status->value, 'A person can confirm it');
        }
    }

    public function testADoiIsFoundInTypesetText(): void
    {
        $submission = $this->publishInOjs($this->createArticle());
        $doi = '10.5281/zenodo.1234';
        foreach ([
            "%PDF-1.4\n1 0 obj\n<<>>\nstream\n" . gzcompress('/URI (https://doi.org/10.5281/zenodo.1234)') . "\nendstream\n%%EOF" => 'found',
            $this->pdf("https://doi.org/10.5281/\nzenodo.1234") => 'found',
            $this->pdf('https://doi.org/10.5281/zenodo.12345') => 'other',
            // Read piece by piece: across the end of a piece, and behind a large image
            '%PDF-1.4' . str_repeat('.', 999_980) . 'https://doi.org/10.5281/zenodo.1234 ' . str_repeat('.', 1_500_000) => 'found',
            '%PDF-1.4' . str_repeat('.', 999_957) . 'https://doi.org/10.5281/zenodo.12345 ' . str_repeat('.', 1_500_000) => 'other',
            "%PDF-1.4\nstream\n" . str_repeat('x', 7_000_000) . "\nendstream\nstream\r\n" . gzcompress('/URI (https://doi.org/10.5281/zenodo.1234)') . "\r\nendstream\n" => 'found',
        ] as $content => $expected) {
            $galley = Repo::galley()->get($this->addGalley($submission, $content));
            [$files] = $this->collect($submission);
            $this->assertSame($expected, app(DoiTextCheck::class)->check($files, $doi));
            Repo::galley()->delete($galley);
        }
    }

    private function addDependent(Submission $submission, int $htmlId, string $name): void
    {
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $temporary = tempnam(sys_get_temp_dir(), 'psg');
        file_put_contents($temporary, $image);
        $path = Repo::submissionFile()->getSubmissionDir($this->journal->getId(), $submission->getId()) . '/' . uniqid() . '.png';
        $fileId = app()->get('file')->add($temporary, $path);
        unlink($temporary);
        Repo::submissionFile()->add(Repo::submissionFile()->newDataObject([
            'fileId' => $fileId, 'fileStage' => SubmissionFile::SUBMISSION_FILE_DEPENDENT, 'name' => ['en' => $name], 'submissionId' => $submission->getId(),
            'uploaderUserId' => 1, 'assocType' => Application::ASSOC_TYPE_SUBMISSION_FILE, 'assocId' => $htmlId,
        ]));
    }

    public function testAPageGetsEachImageUnderTheNameItUses(): void
    {
        $this->routeToZenodo();
        $submission = $this->publishInOjs($this->createArticle());
        foreach (['HTML', 'HTML 2'] as $label) {
            $galleyId = $this->addGalley($submission, "<html><body>{$label}<img src=\"logo.png\"><img src=\"header.png\"></body></html>", 'html', label: $label);
            $htmlId = Repo::galley()->get($galleyId)->getData('submissionFileId');
            $this->addDependent($submission, $htmlId, 'logo.png');
            $this->addDependent($submission, $htmlId, 'header.png');
        }
        [$files, $problems] = $this->collect($submission);
        $names = array_map(fn ($file) => $file->key, $files);
        $this->assertCount(4, $files, implode(', ', $names));
        $this->assertContains('logo.png', $names);
        $this->assertContains('header.png', $names, 'It looks like the other one, and the page still needs it');
        $this->assertSame(['duplicate', 'duplicate'], $problems, 'The second page finds both');
        $this->perform(Operation::Prepare, $this->record($submission));
        $this->assertCount(4, $this->zenodo->drafts()[0]['files'], 'Zenodo gets all of them');
    }

    public function testAGalleyThatBecameALinkIsLeftOut(): void
    {
        $submission = $this->publishInOjs($this->createArticle());
        $this->addGalley($submission, $this->pdf('new'));
        $galleyId = $this->addGalley($submission, $this->pdf('old'), label: 'Old');
        Repo::galley()->edit(Repo::galley()->get($galleyId), ['urlRemote' => 'https://example.org/article.pdf']);
        [$files] = $this->collect($submission);
        $this->assertCount(1, $files, 'Readers are sent to the other site and never see the earlier file');
    }

    public function testImagesOfAnHtmlGalleyComeAlongAndSupplementaryFilesOnlyWhenChosen(): void
    {
        $submission = $this->publishInOjs($this->createArticle());
        $galleyId = $this->addGalley($submission, '<html><body><img src="figure 1.png"></body></html>', 'html', label: 'HTML');
        $htmlId = Repo::galley()->get($galleyId)->getData('submissionFileId');
        $this->addDependent($submission, $htmlId, 'figure1.png');
        /** @var \PKP\submission\GenreDAO $genres */
        $genres = \PKP\db\DAORegistry::getDAO('GenreDAO');
        $data = Repo::galley()->get($this->addGalley($submission, $this->pdf('data'), label: 'Data'));
        $supplementary = null;
        $all = $genres->getByContextId($this->journal->getId());
        while ($genre = $all->next()) {
            $supplementary = $genre->getSupplementary() ? $genre : $supplementary;
        }
        Repo::submissionFile()->edit(Repo::submissionFile()->get($data->getData('submissionFileId')), ['genreId' => $supplementary->getId()]);

        [$files, $problems] = $this->collect($submission);
        $this->assertCount(2, $files);
        $this->assertSame('figure1.png', $files[1]->key);
        $this->assertSame(['supplementarySkipped'], $problems);
        $this->settings()->set($this->journal->getId(), 'includeSupplementary', true);
        [$files, $problems] = $this->collect($submission);
        $this->assertCount(3, $files);
        $this->assertSame([], $problems);
    }
}
