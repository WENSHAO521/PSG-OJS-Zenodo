<?php

/**
 * @file plugins/generic/psgZenodo/tests/integration/HistoryTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Articles that were published before: finding them, previewing, matching existing records and depositing copies.
 */

namespace APP\plugins\generic\psgZenodo\tests\integration;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\doi\PolicyScope;
use APP\plugins\generic\psgZenodo\classes\doi\RoutingEngine;
use APP\plugins\generic\psgZenodo\classes\files\FileCollector;
use APP\plugins\generic\psgZenodo\classes\history\CsvFile;
use APP\plugins\generic\psgZenodo\classes\history\HistoryCenter;
use APP\plugins\generic\psgZenodo\classes\history\HistoryPlan;
use APP\plugins\generic\psgZenodo\classes\history\HistoryQuery;
use APP\plugins\generic\psgZenodo\classes\lifecycle\ManualTasks;
use APP\plugins\generic\psgZenodo\classes\lifecycle\NoticeService;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\ManualTask;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\NoticeType;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\sync\Reconciler;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use APP\submission\Submission;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\doi\Doi;

#[CoversClass(HistoryQuery::class)]
#[CoversClass(HistoryPlan::class)]
#[CoversClass(HistoryCenter::class)]
#[CoversClass(CsvFile::class)]
class HistoryTest extends ZenodoTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // OJS gives no DOIs here by itself, so each article has the one that the test gives it
        app()->get('context')->edit($this->journal, [\PKP\context\Context::SETTING_DOI_CREATION_TIME => Repo::doi()::CREATION_TIME_NEVER], \APP\core\Application::get()->getRequest());
        $this->journal = \APP\core\Application::getContextDAO()->getById($this->journal->getId());
    }

    /** An article that was published with a DOI before this plugin was there */
    private function olderArticle(?string $doi, array $data = [], bool $hasFile = true): Submission
    {
        $submission = $this->createArticle(data: $data);
        $this->settings()->set($this->journal->getId(), 'active', false);
        if ($doi) {
            $doiId = Repo::doi()->add(Repo::doi()->newDataObject(['doi' => $doi, 'contextId' => $this->journal->getId()]));
            Repo::publication()->edit($submission->getCurrentPublication(), ['doiId' => $doiId]);
            $submission = Repo::submission()->get($submission->getId());
        }
        if ($hasFile) {
            $this->addGalley($submission, $this->pdf('The text of ' . $submission->getId()));
        }
        $submission = $this->publishInOjs($submission);
        if (!$doi && $submission->getCurrentPublication()->getData('doiId')) {
            // The first releases of OJS 3.5 give a DOI at publication even when the journal says "never"
            Repo::publication()->edit($submission->getCurrentPublication(), ['doiId' => null]);
            $submission = Repo::submission()->get($submission->getId());
        }
        if ($doi) {
            // After publishing, because OJS marks a DOI as out of date when its article changes
            Repo::doi()->edit(Repo::doi()->get($doiId), ['status' => Doi::STATUS_REGISTERED]);
        }
        $this->settings()->set($this->journal->getId(), 'active', true);
        return $submission;
    }

    private function useProduction(): void
    {
        $this->zenodo->prefix = '10.5281';
        $this->settings()->set($this->journal->getId(), 'productionUnlocked', true);
        $this->settings()->set($this->journal->getId(), 'environment', 'production');
        app(\APP\plugins\generic\psgZenodo\classes\security\TokenVault::class)->store($this->journal->getId(), Environment::Production, $this->zenodo->token);
    }

    private function find(array $filters): array
    {
        $environment = $this->settings()->environment($this->journal->getId());
        $found = app(HistoryQuery::class)->find($this->journal->getId(), $environment, '10.63802', $filters);
        $this->assertCount($found['total'], $found['ids']);
        sort($found['ids']);
        return $found['ids'];
    }

    public function testFilters(): void
    {
        $crossref = $this->olderArticle('10.63802/jt.v1i1.1')->getId();
        $zenodo = $this->olderArticle('10.5281/zenodo.123')->getId();
        $other = $this->olderArticle('10.9999/old.1', ['title' => ['en' => 'An UNUSUAL title 100%']])->getId();
        $retracted = $this->olderArticle(null);
        app(NoticeService::class)->create($retracted, NoticeType::RetractionNotice, 'Wrong data', '2026-03-01', null, null, 1);
        $none = $retracted->getId();
        $this->createArticle();

        $this->assertSame([$crossref, $zenodo, $other, $none], $this->find([]), 'Only published articles are listed');
        $this->assertSame([$crossref], $this->find(['provider' => 'crossref']));
        $this->assertSame([$zenodo], $this->find(['provider' => 'zenodo']));
        $this->assertSame([$other], $this->find(['provider' => 'other']));
        $this->assertSame([$none], $this->find(['provider' => 'none']));
        $this->assertSame([$crossref, $zenodo, $other], $this->find(['doiRegistered' => 'yes']));
        $this->assertSame([$none], $this->find(['lifecycle' => 'retracted']));
        $this->assertSame([], $this->find(['lifecycle' => 'corrected']));
        $this->assertSame([$other], $this->find(['search' => 'unusual title']));
        $this->assertSame([$other], $this->find(['search' => '100%']));
        $this->assertSame([], $this->find(['search' => '%unusual%']), 'Wildcards are taken as they are');
        $this->assertSame([$zenodo], $this->find(['search' => 'zenodo.123']));
        $this->assertSame([$crossref], $this->find(['search' => (string) $crossref]));
        $this->assertCount(4, $this->find(['year' => date('Y')]));
        $this->assertSame([], $this->find(['year' => '1999']));
        $this->assertSame([], $this->find(['year' => 'x']));
        $this->assertCount(4, $this->find(['volume' => '3', 'issueId' => (string) $this->issueId, 'sectionId' => (string) $this->sectionId, 'versions' => 'one', 'deposit' => 'none']));
        $this->assertSame([], $this->find(['versions' => 'many']));
        $this->assertSame([], $this->find(['deposit' => 'published']));
    }

    public function testThePreviewSaysWhatEachArticleNeedsAndChangesNothing(): void
    {
        $this->useProduction();
        $crossref = $this->olderArticle('10.63802/jt.v1i1.1')->getId();
        $zenodo = $this->olderArticle('10.5281/zenodo.123')->getId();
        $test = $this->olderArticle('10.5072/zenodo.9')->getId();
        $none = $this->olderArticle(null)->getId();
        $noFile = $this->olderArticle('10.63802/jt.v1i1.2', hasFile: false)->getId();
        $plans = array_column(app(HistoryPlan::class)->forArticles([$crossref, $zenodo, $test, $none, $noFile, 999999], $this->journal), null, 'submissionId');
        $this->assertCount(5, $plans);
        $this->assertSame(['prepare', 'supplementary'], [$plans[$crossref]['operation'], $plans[$crossref]['reason']]);
        $this->assertSame(['match', 'match'], [$plans[$zenodo]['operation'], $plans[$zenodo]['reason']]);
        $this->assertSame([null, 'sandboxDoi'], [$plans[$test]['operation'], $plans[$test]['reason']]);
        $this->assertSame([null, 'noDoi'], [$plans[$none]['operation'], $plans[$none]['reason']]);
        $this->assertSame(['file.none'], $plans[$noFile]['errors']);
        $this->assertSame([], $plans[$crossref]['errors']);
        $this->assertSame([], $this->zenodo->log);
        $this->assertSame(0, DepositRecord::count());
        $this->assertSame(0, SyncJob::count());
    }

    public function testAnArticleWithAZenodoDoiIsConnectedToItsRecord(): void
    {
        $this->useProduction();
        $id = $this->zenodo->addPublished('10.5281/zenodo.123', 'On the reliability of tests', ['by hand.pdf' => ['key' => 'by hand.pdf', 'status' => 'completed', 'size' => 3, 'checksum' => 'md5:' . md5('old')]], id: '123');
        $submission = $this->olderArticle('10.5281/zenodo.123');
        $this->registeredDois = ['10.5281/zenodo.123' => 'DataCite'];
        $conflicts = fn () => app(RoutingEngine::class)->resolve($submission, $submission->getCurrentPublication(), $this->journal)->conflicts;
        $this->assertSame([], $conflicts(), 'Nobody chose another channel for it');
        $result = app(HistoryCenter::class)->run([$submission->getId()], $this->journal, false, 1);
        $this->assertSame(1, $result['queued']);
        $this->drain();
        $this->assertSame([], $conflicts());
        $this->setPolicy(PolicyScope::Article, $submission->getId(), DoiRoute::Crossref);
        $this->assertSame(['zenodoDoiInCrossrefSection'], $conflicts(), 'Now somebody did');
        $record = DepositRecord::where('submission_id', $submission->getId())->sole();
        $this->assertSame($id, $record->zenodo_record_id);
        $this->assertSame('10.5281/zenodo.123', $record->doi);
        $this->assertSame('published', $record->record_status->value);
        $this->assertSame('resolving', $record->doi_status->value);
        $this->assertCount(1, $this->zenodo->published(), 'No second record');
        $this->assertCount(0, $this->zenodo->drafts());
        $this->assertSame([], array_filter($this->zenodo->log, fn ($call) => $call['method'] !== 'GET'), 'Nothing is changed on Zenodo');

        // The record has another file than OJS. Nobody knows which is newer, and it is said once.
        $types = fn () => ManualTask::where('record_id', $record->getKey())->pluck('type')->all();
        $this->assertSame([ManualTasks::FILES_DIFFER], $types());
        $this->assertSame(['by hand.pdf (0.0 KB)'], ManualTask::where('record_id', $record->getKey())->value('params')['remote'], 'So that a person can compare');
        $this->assertSame('succeeded', $this->perform(Operation::Update, $record)->status->value);
        $this->assertSame([ManualTasks::FILES_DIFFER], $types());
        $this->drain();
        $record->refresh();
        $this->assertSame(['verified', null], [$record->workflow_status->value, $record->last_error_code], 'The other file is known and has its task. It is not an error each time the record is looked at.');

        // Somebody puts the file into OJS that Zenodo has
        $this->addGalley($submission, 'other', 'txt', label: 'Text');
        DepositRecord::whereKey($record->getKey())->update(['reconciled_at' => null]);
        app(Reconciler::class)->run();
        $this->drain();
        $this->assertNull($record->refresh()->files_hash, 'Still another one');
        $this->zenodo->state['records'][$id]['files'] = [];
        foreach (app(FileCollector::class)->collect($submission, $this->article($submission), $this->journal) as $number => $file) {
            $this->zenodo->state['records'][$id]['files']["name {$number}"] = ['key' => "name {$number}", 'status' => 'completed', 'size' => $file->size, 'checksum' => 'md5:' . $file->md5];
        }
        $this->perform(Operation::Verify, $record);
        $record->refresh();
        $this->assertSame(['verified', 'verified'], [$record->workflow_status->value, $record->file_status->value]);
        $this->assertNotNull($record->files_hash);
        $this->assertSame('done', ManualTask::where('record_id', $record->getKey())->value('status'));

        // The same when the article had a file too many, which is taken away
        $record->fill(['files_hash' => null, 'file_status' => 'changed'])->save();
        $extra = $this->addGalley($submission, 'one too many', 'txt', label: 'Extra');
        $look = function () use ($record) {
            DepositRecord::whereKey($record->getKey())->update(['reconciled_at' => null]);
            app(Reconciler::class)->run();
            $queued = SyncJob::where('record_id', $record->getKey())->whereNotNull('active_key')->count();
            $this->drain();
            $record->refresh();
            return $queued;
        };
        $this->assertSame(1, $look());
        $this->assertNull($record->files_hash);
        $this->assertSame(0, $look(), 'Nothing new to look at');
        Repo::galley()->delete(Repo::galley()->get($extra));
        $this->assertSame(1, $look());
        $this->assertNotNull($record->files_hash);

        // And when one of two files that look the same is taken away
        $record->fill(['files_hash' => null, 'file_status' => 'changed'])->save();
        $twin = $record->files()->first()->replicate();
        $twin->fill(['status' => 'mismatch', 'remote_key' => 'twin', 'remote_key_hash' => hash('sha256', 'twin')])->save();
        $this->assertSame(1, $look());
        $this->assertNotNull($record->files_hash);
    }

    public function testNoRecordIsMadeForAZenodoDoiWithoutOne(): void
    {
        $this->useProduction();
        $submission = $this->olderArticle('10.5281/zenodo.555');
        app(HistoryCenter::class)->run([$submission->getId()], $this->journal, true, 1);
        $this->drain();
        $record = DepositRecord::where('submission_id', $submission->getId())->sole();
        $this->assertSame('manual_review_required', $record->workflow_status->value);
        $this->assertCount(0, $this->zenodo->state['records']);
        $this->assertSame('10.5281/zenodo.555', $this->article($submission)->getDoi());
    }

    public function testARecordNumberGivenByHandIsCheckedAgainstTheDoi(): void
    {
        $this->useProduction();
        $wrong = $this->zenodo->addPublished('10.5281/zenodo.777', 'Another article');
        $submission = $this->olderArticle('10.63802/jt.v1i1.1');
        app(HistoryCenter::class)->run([$submission->getId()], $this->journal, false, 1, [$submission->getId() => $wrong]);
        $this->drain();
        $record = DepositRecord::where('submission_id', $submission->getId())->sole();
        $this->assertSame('manual_review_required', $record->workflow_status->value);
        $this->assertSame('review_matchHasOtherDoi', $record->last_error_code);
        $this->assertNull($record->zenodo_record_id);

        $right = $this->zenodo->addPublished('10.63802/jt.v1i1.2', 'An article deposited by hand');
        $submission = $this->olderArticle('10.63802/jt.v1i1.2');
        app(HistoryCenter::class)->run([$submission->getId()], $this->journal, false, 1, [$submission->getId() => $right]);
        $this->drain();
        $this->assertSame($right, DepositRecord::where('submission_id', $submission->getId())->sole()->zenodo_record_id);
    }

    public function testACopyOfACrossrefArticleKeepsItsDoi(): void
    {
        $this->useProduction();
        $submission = $this->olderArticle('10.63802/jt.v1i1.1');
        app(HistoryCenter::class)->run([$submission->getId()], $this->journal, false, 1);
        $this->drain();
        $this->assertCount(0, $this->zenodo->published(), 'Prepared, and not published');
        $this->assertCount(1, $this->zenodo->drafts(), (string) DepositRecord::where('submission_id', $submission->getId())->sole()->last_error);

        $this->registeredDois = ['10.63802/jt.v1i1.1' => 'Crossref'];
        app(HistoryCenter::class)->run([$submission->getId()], $this->journal, true, 1);
        $this->drain();
        $published = $this->zenodo->published();
        $this->assertCount(1, $published);
        $this->assertSame(['10.63802/jt.v1i1.1', 'external'], [$published[0]['doi'], $published[0]['provider']]);
        $this->assertSame('10.63802/jt.v1i1.1', $this->article($submission)->getDoi());
        $record = DepositRecord::where('submission_id', $submission->getId())->sole();
        $this->assertSame(DepositRecord::PURPOSE_SUPPLEMENTARY, $record->purpose);
        // The article's DOI object is still Crossref's
        $this->assertSame(Doi::STATUS_REGISTERED, (int) $this->article($submission)->getData('doiObject')->getData('status'));
    }

    public function testCsvFilesCarryNoFormulasAndReadBack(): void
    {
        $csv = CsvFile::write(['a', 'b'], [['a' => '=HYPERLINK("x")', 'b' => '+cmd'], ['a' => '论测试', 'b' => "say \"hi\",\nthere"], ['a' => '-2', 'b' => '@x']]);
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, substr($csv, 3));
        rewind($handle);
        $rows = [];
        while ($row = fgetcsv($handle, escape: '')) {
            $rows[] = $row;
        }
        $this->assertSame(["'=HYPERLINK(\"x\")", "'+cmd"], $rows[1]);
        $this->assertSame(['论测试', "say \"hi\",\nthere"], $rows[2]);
        $this->assertStringStartsWith("'", $rows[3][1]);
        $this->assertSame([12 => '34'], CsvFile::readAssignments("\xEF\xBB\xBFtitle,Submission_ID,zenodo_record_id\r\nx,12,34\r\ny,13,\r\n"));
        foreach (["submission_id\n1" => 'columns', "submission_id,zenodo_record_id\n1,abc" => 'values', "submission_id,zenodo_record_id\n\xFF,1" => 'encoding'] as $content => $code) {
            try {
                CsvFile::readAssignments($content);
                $this->fail($code);
            } catch (InvalidArgumentException $exception) {
                $this->assertSame($code, $exception->getMessage());
            }
        }
    }
}
