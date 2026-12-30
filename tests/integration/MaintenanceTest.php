<?php

/**
 * @file plugins/generic/psgZenodo/tests/integration/MaintenanceTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief What the scheduled task finds and puts right, communities, and DOIs that do not resolve.
 */

namespace APP\plugins\generic\psgZenodo\tests\integration;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\community\CommunityService;
use APP\plugins\generic\psgZenodo\classes\core\Diagnostics;
use APP\plugins\generic\psgZenodo\classes\doi\PolicyScope;
use APP\plugins\generic\psgZenodo\classes\lifecycle\ManualTasks;
use APP\plugins\generic\psgZenodo\classes\migration\SchemaMigration;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\ManualTask;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\posi\PosiFeed;
use APP\plugins\generic\psgZenodo\classes\queue\MaintenanceTask;
use APP\plugins\generic\psgZenodo\classes\security\TokenVault;
use APP\plugins\generic\psgZenodo\classes\state\AutomationMode;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\sync\Reconciler;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(MaintenanceTask::class)]
#[CoversClass(Reconciler::class)]
#[CoversClass(CommunityService::class)]
#[CoversClass(SchemaMigration::class)]
#[CoversClass(Diagnostics::class)]
#[CoversClass(PosiFeed::class)]
class MaintenanceTest extends ZenodoTestCase
{
    private function maintain(): void
    {
        $this->assertTrue((new MaintenanceTask())->execute());
    }

    private function useProduction(): void
    {
        $this->zenodo->prefix = '10.5281';
        $this->settings()->set($this->journal->getId(), 'productionUnlocked', true);
        $this->settings()->set($this->journal->getId(), 'environment', 'production');
        app(TokenVault::class)->store($this->journal->getId(), Environment::Production, $this->zenodo->token);
    }

    public function testAnInterruptedJobIsTakenUpAgain(): void
    {
        $this->routeToZenodo();
        $record = $this->record($this->createArticle());
        $job = app(\APP\plugins\generic\psgZenodo\classes\queue\SyncQueue::class)->add(Operation::Reserve, $record);
        $job->fill(['status' => 'running', 'attempts' => 1, 'lock_token' => 'x', 'locked_until' => now()->subMinute()])->save();
        $this->maintain();
        $this->assertSame('retry_scheduled', $job->refresh()->status->value);
        $this->attempt($job);
        $this->assertSame('succeeded', $job->refresh()->status->value);
        $this->assertNotNull($this->settings()->get(0, 'maintainedAt'));
    }

    public function testAChangeThatNoHookSawIsFound(): void
    {
        [$submission, $record] = $this->depositedArticle();
        // As an import or another plugin would, past OJS's own functions
        DB::table('publication_settings')->where('publication_id', $record->publication_id)->where('setting_name', 'title')->where('locale', 'en')->update(['setting_value' => 'Changed behind our back']);
        $this->assertSame('verified', $record->refresh()->workflow_status->value);
        $this->maintain();
        $this->assertSame('synchronization_required', $record->refresh()->workflow_status->value);
        $this->assertSame(0, SyncJob::where('record_id', $record->getKey())->whereNotNull('active_key')->count(), 'Nothing is sent by itself in manual mode');
    }

    public function testChangedProofWithoutMetadataChangeIsDetectedByMaintenanceAndVerify(): void
    {
        [$submission, $record] = $this->depositedArticle();
        $files = $this->zenodo->published()[0]['files'];
        $this->addGalley($submission, $this->pdf('new local proof'), label: 'PDF2');
        $this->maintain();
        $this->assertSame('changed', $record->refresh()->file_status->value);
        $this->assertSame('manual_review_required', $record->workflow_status->value);
        $this->assertSame([ManualTasks::FILES_CHANGED], ManualTask::where('record_id', $record->getKey())->where('status', 'open')->pluck('type')->all());
        $job = $this->perform(Operation::Verify, $record);
        $this->assertSame('review_localFilesChanged', $job->last_error_code);
        $this->assertSame($files, $this->zenodo->published()[0]['files']);
    }

    public function testAClosedFileNoticeStaysClosedUntilTheFilesChangeAgain(): void
    {
        [$submission, $record] = $this->depositedArticle();
        $this->addGalley($submission, $this->pdf('corrected typing error'), label: 'PDF2');
        $this->maintain();
        $open = fn () => ManualTask::where('record_id', $record->getKey())->where('status', 'open')->get();
        $this->assertCount(1, $open());
        app(ManualTasks::class)->close($open()->first(), $this->manager->getId(), null);
        $this->drain();
        $this->assertSame('verified', $record->refresh()->workflow_status->value, 'A person has seen it');
        $this->assertSame('changed', $record->file_status->value, 'The files do differ, and the record says so');

        Carbon::setTestNow(now()->addDays(2));
        $this->maintain();
        $this->drain();
        $this->assertCount(0, $open(), 'Once is enough');
        $this->perform(Operation::Update, $record, ['replace' => true]);
        $this->drain();
        $this->assertCount(0, $open());
        $this->assertSame('verified', $record->refresh()->workflow_status->value);

        $this->addGalley($submission, $this->pdf('and another one'), label: 'PDF3');
        Carbon::setTestNow(now()->addDays(2));
        $this->maintain();
        $this->assertCount(1, $open(), 'This is news');

        // The same while a file can not be read
        $empty = $this->addGalley($submission, '', label: 'PDF4');
        $look = function () {
            Carbon::setTestNow(now()->addDays(2));
            $this->maintain();
        };
        $look();
        app(ManualTasks::class)->close($open()->sole(), $this->manager->getId(), null);
        $look();
        $this->assertCount(0, $open());
        $this->addGalley($submission, $this->pdf('something else'), label: 'PDF5');
        $look();
        $this->assertCount(1, $open(), 'Another file has changed since');
        $this->assertNotNull(Repo::galley()->get($empty));
    }

    public function testAPauseOfThePluginLeavesPublishedRecordsAsTheyAre(): void
    {
        [, $record] = $this->depositedArticle();
        $record->fill(['workflow_status' => 'doi_verification_pending'])->save();
        $job = app(\APP\plugins\generic\psgZenodo\classes\queue\SyncQueue::class)->add(Operation::Verify, $record);
        $this->settings()->set($this->journal->getId(), 'active', false);
        $this->attempt($job);
        $this->assertSame('doi_verification_pending', $record->refresh()->workflow_status->value, 'Nothing is wrong with the record');
        $this->settings()->set($this->journal->getId(), 'active', true);
        foreach ([7, 7] as $hours) {
            Carbon::setTestNow(now()->addHours($hours));
            $this->maintain();
        }
        $this->drain();
        $this->assertSame('verified', $record->refresh()->workflow_status->value, 'The check is made up for');
    }

    public function testADoiThatResolvesIsVerifiedAndOneThatDoesNotIsReported(): void
    {
        $this->useProduction();
        $this->allowWriteback(false);
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $this->perform(Operation::Reserve, $record);
        $doi = $record->refresh()->doi;
        $this->addGalley($submission, $this->pdf($doi));
        $this->publishInOjs($submission);
        $this->perform(Operation::Publish, $record);
        $record->refresh();
        $this->assertSame(['published', 'registered', 'doi_verification_pending'], [$record->record_status->value, $record->doi_status->value, $record->workflow_status->value]);

        $verify = SyncJob::where('record_id', $record->getKey())->where('operation', 'verify')->sole();
        $verify->fill(['available_at' => now()->subSecond()])->save();
        $this->attempt($verify);
        $this->assertSame('unresolved', $record->refresh()->doi_status->value);
        $this->assertSame(0, ManualTask::where('record_id', $record->getKey())->count(), 'A new DOI gets a day');
        Carbon::setTestNow(now()->addHours(25));
        $verify->refresh()->fill(['available_at' => now()->subSecond()])->save();
        $this->attempt($verify);
        $this->assertSame([ManualTasks::DOI_UNRESOLVED], ManualTask::where('record_id', $record->getKey())->where('status', 'open')->pluck('type')->all());

        $this->registeredDois = [$doi => 'DataCite'];
        $this->perform(Operation::Verify, $record);
        $verify->refresh();
        if ($verify->status->isActive()) {
            $verify->fill(['available_at' => now()->subSecond()])->save();
            $this->attempt($verify);
        }
        $record->refresh();
        $this->assertSame(['resolving', 'verified', 'DataCite'], [$record->doi_status->value, $record->workflow_status->value, $record->registration_agency]);
        $this->assertSame(0, ManualTask::where('record_id', $record->getKey())->where('status', 'open')->count());

        // What POSI gets
        $item = app(PosiFeed::class)->item(Repo::submission()->get($submission->getId()), $this->journal);
        $this->assertSame([], array_diff(PosiFeed::FIELDS, array_keys($item)));
        $this->assertSame([$doi, 'zenodo', 'DataCite', 'verified'], [$item['doi'], $item['doi_provider'], $item['doi_registration_agency'], $item['doi_verification_status']]);
        $this->assertSame(hash('sha256', $this->pdf($doi)), $item['repository_file_checksum'][0]['sha256']);
    }

    public function testMissingLocalArticleDoesNotAbortReconciliation(): void
    {
        $missing = DepositRecord::create([
            'context_id' => $this->journal->getId(),
            'submission_id' => 100000,
            'publication_id' => 100000,
            'environment' => Environment::Sandbox,
            'record_status' => 'published',
            'ojs_status' => 'published',
            'metadata_hash' => str_repeat('0', 64),
        ]);
        [, $record] = $this->depositedArticle();
        // The missing article is due first; the real article still gets reconciled.
        $missing->fill(['reconciled_at' => now()->subDays(3)])->save();
        $record->fill(['reconciled_at' => now()->subDays(2)])->save();
        DB::table('publication_settings')->where('publication_id', $record->publication_id)->where('setting_name', 'title')->where('locale', 'en')->update(['setting_value' => 'Changed after deletion']);
        $this->assertSame(1, app(Reconciler::class)->run());
        $this->assertTrue($missing->refresh()->reconciled_at->isAfter(now()->subMinute()));
        $this->assertSame('synchronization_required', $record->refresh()->workflow_status->value);
    }

    public function testFollowUpSkipsInactiveEnvironmentAndAlreadyQueuedRecords(): void
    {
        // Synthetic due records suffice: this pass just schedules jobs, it does not run them.
        $due = [
            'context_id' => $this->journal->getId(),
            'workflow_status' => 'doi_verification_pending',
            'community_status' => 'pending',
            'record_status' => 'published',
            'ojs_status' => 'published',
            'updated_at' => now()->subHours(7),
        ];
        for ($id = 100000; $id < 100101; ++$id) {
            DepositRecord::create($due + [
                'submission_id' => $id,
                'publication_id' => $id,
                'environment' => Environment::Production,
            ]);
        }
        $first = DepositRecord::create($due + [
            'submission_id' => 100101,
            'publication_id' => 100101,
            'environment' => Environment::Sandbox,
        ]);
        $second = DepositRecord::create($due + [
            'submission_id' => 100102,
            'publication_id' => 100102,
            'environment' => Environment::Sandbox,
        ]);

        $reconciler = app(Reconciler::class);
        $reconciler->followUp(1);
        $this->assertSame(2, SyncJob::where('record_id', $first->getKey())->count());
        $this->assertSame(0, SyncJob::where('record_id', $second->getKey())->count());
        $reconciler->followUp(1);
        foreach ([Operation::Verify, Operation::Communities] as $operation) {
            $this->assertSame(1, SyncJob::where('record_id', $second->getKey())->where('operation', $operation->value)->count());
        }
        $this->assertSame(0, SyncJob::where('context_id', $this->journal->getId())->where('environment', Environment::Production->value)->count());
        $reconciler->followUp(1);
        $this->assertSame(4, SyncJob::where('context_id', $this->journal->getId())->count());
    }

    //
    // Communities
    //

    private function recordInCommunities(string ...$slugs): DepositRecord
    {
        $this->setPolicy(PolicyScope::Journal, $this->journal->getId(), DoiRoute::Inherit, AutomationMode::Inherit, ['communities' => $slugs]);
        return $this->depositedArticle()[1];
    }

    public function testCommunitiesAnswerForThemselvesAndTheDoiStays(): void
    {
        $this->zenodo->addCommunity('psg-group', 'open', true);
        $this->zenodo->addCommunity('psg-journal', 'review');
        $record = $this->recordInCommunities('psg-group', 'psg-journal', 'no-such-community');
        $states = fn () => $record->communities()->get()->mapWithKeys(fn ($row) => [$row->slug => $row->status->value])->all();
        $this->assertSame(['psg-group' => 'accepted', 'psg-journal' => 'submitted', 'no-such-community' => 'failed'], $states());
        $this->assertSame('verified', $record->refresh()->workflow_status->value);

        $request = $record->communities()->where('slug', 'psg-journal')->sole();
        $this->zenodo->decide($request->request_id, 'declined');
        $doi = $record->doi;
        $this->perform(Operation::Communities, $record);
        $this->assertSame('declined', $states()['psg-journal']);
        $this->assertSame([ManualTasks::COMMUNITY_DECLINED], ManualTask::where('record_id', $record->getKey())->pluck('type')->all());
        $record->refresh();
        $this->assertSame([$doi, 'registered', 'verified'], [$record->doi, $record->doi_status->value, $record->workflow_status->value]);

        app(CommunityService::class)->resubmit($record, $request->refresh());
        $this->perform(Operation::Communities, $record);
        $request->refresh();
        $this->assertSame('submitted', $request->status->value);
        $this->zenodo->decide($request->request_id, 'accepted');
        $this->perform(Operation::Communities, $record);
        $this->assertSame('accepted', $states()['psg-journal']);
    }

    /** Zenodo took the offer and its answer was lost. The community's own answer must still arrive. */
    public function testAnOfferWhoseAnswerWasLostIsFollowed(): void
    {
        $this->zenodo->addCommunity('psg-journal', 'review');
        $this->zenodo->fail('POST', '#/communities$#', 'lost');
        $record = $this->recordInCommunities('psg-journal');
        $row = $record->communities()->sole();
        $this->assertSame('submitted', $row->status->value);
        $this->assertNotNull($row->request_id);
        $this->zenodo->decide($row->request_id, 'declined');
        // As an earlier version left it
        $row->fill(['request_id' => null])->save();
        $this->perform(Operation::Communities, $record);
        $this->assertSame('declined', $row->refresh()->status->value);

        $row->fill(['status' => 'submitted', 'request_id' => null])->save();
        $this->zenodo->state['requests'] = [];
        $this->perform(Operation::Communities, $record);
        $this->assertSame('failed', $row->refresh()->status->value, 'So that a person can offer it again');
        $this->assertNotSame('', (string) $row->last_error);
    }

    public function testOneCommunityThatFailsDoesNotHideTheAnswerOfAnother(): void
    {
        $this->zenodo->addCommunity('psg-journal', 'review');
        $record = $this->recordInCommunities('psg-journal', 'no-such-community');
        $this->assertSame('failed', $record->refresh()->community_status->value);
        $row = $record->communities()->where('slug', 'psg-journal')->sole();
        $this->zenodo->decide($row->request_id, 'accepted');
        foreach ([7, 7] as $hours) {
            Carbon::setTestNow(now()->addHours($hours));
            $this->maintain();
        }
        $this->drain();
        $this->assertSame('accepted', $row->refresh()->status->value);
    }

    public function testATemporaryErrorOfACommunityIsTriedAgain(): void
    {
        $this->zenodo->addCommunity('psg-group', 'open', true);
        $this->zenodo->fail('POST', '#/communities$#', 503);
        $record = $this->recordInCommunities('psg-group');
        $this->assertSame('accepted', $record->communities()->sole()->status->value);
    }

    //
    // Database and diagnostics
    //

    public function testTheUpgradePutsWronglyMarkedRecordsBackInLine(): void
    {
        [, $record] = $this->depositedArticle();
        $mark = function (string $code, ?string $filesHash) use ($record) {
            DB::table('psg_zenodo_records')->where('record_id', $record->getKey())->update([
                'workflow_status' => 'manual_review_required', 'last_error_code' => $code, 'last_error' => 'x', 'files_hash' => $filesHash,
            ]);
            DB::table(SchemaMigration::VERSION_TABLE)->where('version', 2)->delete();
            (new SchemaMigration())->up();
            return $record->refresh()->workflow_status->value;
        };
        $hash = $record->files_hash;
        $this->assertSame('doi_verification_pending', $mark('review_environmentChanged', $hash));
        $this->assertNull($record->last_error_code);
        $this->assertSame('doi_verification_pending', $mark('review_filesDiffer', null), 'Connected with another file');
        $this->assertSame('manual_review_required', $mark('review_filesDiffer', $hash), 'Something is wrong here');
        $this->assertSame('manual_review_required', $mark('review_doiDiffers', null));

        // OJS had published the article before its record was made
        $published = $this->record($this->publishInOjs($this->createArticle()));
        $this->assertSame('published', $published->ojs_status);
        $draft = $this->record($this->createArticle());
        $this->assertSame('unpublished', $draft->ojs_status);
        $published->fill(['ojs_status' => 'unpublished'])->save();
        $mark('review_doiDiffers', null);
        $this->assertSame(['published', 'unpublished'], [$published->refresh()->ojs_status, $draft->refresh()->ojs_status]);
    }

    public function testOpenStepsAreAppliedWithoutTheInstaller(): void
    {
        [, $record] = $this->depositedArticle();
        $steps = fn () => DB::table(SchemaMigration::VERSION_TABLE)->orderBy('version')->pluck('version')->all();
        $all = $steps();
        // As after an upgrade on the plugins page, which replaces the files and nothing else
        DB::table(SchemaMigration::VERSION_TABLE)->where('version', '>', 1)->delete();
        $record->fill(['workflow_status' => 'manual_review_required', 'last_error_code' => 'review_environmentChanged'])->save();
        SchemaMigration::bringUpToDate();
        $this->assertSame($all, $steps());
        $this->assertSame('doi_verification_pending', $record->refresh()->workflow_status->value);

        // Once is enough
        $record->fill(['workflow_status' => 'manual_review_required', 'last_error_code' => 'review_environmentChanged'])->save();
        SchemaMigration::bringUpToDate();
        $this->assertSame('manual_review_required', $record->refresh()->workflow_status->value);
    }

    public function testAStepThatFailsDoesNotStopTheSite(): void
    {
        $migration = new class () extends SchemaMigration {
            public static int $tries = 0;

            protected function steps(): array
            {
                return parent::steps() + [999 => function () {
                    self::$tries++;
                    throw new \RuntimeException('This step can not be done');
                }];
            }
        };
        $log = ini_set('error_log', '/dev/null');
        try {
            $migration::bringUpToDate();
            $migration::bringUpToDate();
        } finally {
            ini_set('error_log', $log);
        }
        $this->assertSame(2, $migration::$tries, 'It is tried again');
        $this->assertSame(SchemaMigration::latestVersion(), SchemaMigration::currentVersion());
    }

    public function testUpgradingTwiceKeepsTheData(): void
    {
        [, $record] = $this->depositedArticle();
        (new SchemaMigration())->up();
        (new SchemaMigration())->down();
        $this->assertNotNull(DepositRecord::find($record->getKey()));
        foreach (SchemaMigration::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertSame(SchemaMigration::latestVersion(), SchemaMigration::currentVersion());
    }

    public function testTheDatabaseRefusesTwoRecordsForOneArticleVersion(): void
    {
        $this->routeToZenodo();
        $record = $this->record($this->createArticle());
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('psg_zenodo_records')->insert(collect($record->getAttributes())->except('record_id')->all());
    }

    public function testDiagnosticsNameEveryProblem(): void
    {
        $checks = array_column(app(Diagnostics::class)->run($this->journal->getId()), 'result', 'check');
        $this->assertSame('ok', $checks['ojsVersion']);
        $this->assertSame('ok', $checks['schema']);
        $this->assertSame('ok', $checks['crossrefGuard']);
        $this->assertSame('warning', $checks['sandboxWriteback']);
        app(TokenVault::class)->forget($this->journal->getId(), Environment::Sandbox);
        $checks = array_column(app(Diagnostics::class)->run($this->journal->getId()), 'result', 'check');
        $this->assertSame('warning', $checks['token']);
        $this->assertSame('ok', $checks['deadJobs']);

        $dead = fn (string $environment) => DB::table('psg_zenodo_jobs')->insert([
            'context_id' => $this->journal->getId(), 'record_id' => 0, 'environment' => $environment, 'operation' => 'verify', 'status' => 'dead', 'batch_id' => $environment, 'available_at' => now(),
        ]);
        $result = fn () => app(Diagnostics::class)->run($this->journal->getId(), ['deadJobs'])[0]['result'];
        $dead('production');
        $this->assertSame('ok', $result(), 'The list does not show it, so nobody could do anything about it');
        $dead('sandbox');
        $this->assertSame('warning', $result());
    }
}
