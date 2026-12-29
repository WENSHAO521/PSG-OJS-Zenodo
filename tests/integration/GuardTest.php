<?php

/**
 * @file plugins/generic/psgZenodo/tests/integration/GuardTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Crossref and Zenodo side by side: neither may get the other's DOIs.
 */

namespace APP\plugins\generic\psgZenodo\tests\integration;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\compat\Ojs35DoiDao;
use APP\plugins\generic\psgZenodo\classes\compat\Ojs35DoiRepository;
use APP\plugins\generic\psgZenodo\classes\doi\AssignmentService;
use APP\plugins\generic\psgZenodo\classes\doi\DoiProtectedException;
use APP\plugins\generic\psgZenodo\classes\doi\PolicyScope;
use APP\plugins\generic\psgZenodo\classes\doi\RoutingEngine;
use APP\plugins\generic\psgZenodo\classes\models\AuditEntry;
use APP\plugins\generic\psgZenodo\classes\state\AutomationMode;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\plugins\generic\psgZenodo\classes\state\DoiStatus;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\sync\Article;
use APP\plugins\generic\psgZenodo\classes\sync\NeedsReview;
use APP\plugins\generic\psgZenodo\tests\support\RecordingAgency;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use PKP\doi\Doi;
use PKP\jobs\doi\DepositSubmission;
use PKP\plugins\PluginRegistry;

#[CoversNothing]
class GuardTest extends ZenodoTestCase
{
    private int $crossrefSection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->crossrefSection = $this->createSection($this->journal, 'Research');
        $this->routeToZenodo();
        RecordingAgency::$deposited = [];
    }

    /** Case 1: a Crossref section works as it does without the plugin */
    public function testCrossrefSectionGetsTheJournalsDoi(): void
    {
        $submission = $this->publishInOjs($this->createArticle(sectionId: $this->crossrefSection));
        $doi = $this->article($submission)->getData('doiObject');
        $this->assertStringStartsWith('10.63802/', $doi->getData('doi'));
        $this->assertSame(Doi::STATUS_UNREGISTERED, $doi->getData('status'));

        // The registration agency's bulk states still work for it
        Repo::doi()->markSubmitted([$doi->getId()]);
        $this->assertSame(Doi::STATUS_SUBMITTED, Repo::doi()->get($doi->getId())->getData('status'));
        Repo::doi()->markRegistered($doi->getId());
        $this->assertSame(Doi::STATUS_REGISTERED, Repo::doi()->get($doi->getId())->getData('status'));
        Repo::doi()->markStale([$doi->getId()]);
        $this->assertSame(Doi::STATUS_STALE, Repo::doi()->get($doi->getId())->getData('status'));
    }

    /** Cases 6 and 7 */
    public function testOjsMakesNoDoiInAZenodoSection(): void
    {
        $submission = $this->publishInOjs($this->createArticle());
        $this->assertNull($this->article($submission)->getDoi());
        $failures = Repo::submission()->createDois($submission);
        $this->assertCount(1, $failures);
        $this->assertNull($this->article($submission)->getDoi());
    }

    public function testAJournalThatDoesNotUseThePluginIsNotTouched(): void
    {
        $this->settings()->set($this->journal->getId(), 'active', false);
        $submission = $this->publishInOjs($this->createArticle());
        $this->assertStringStartsWith('10.63802/', $this->article($submission)->getDoi());
    }

    public function testNoDoiPolicy(): void
    {
        $this->setPolicy(PolicyScope::Section, $this->sectionId, DoiRoute::None);
        $this->assertNull($this->article($this->publishInOjs($this->createArticle()))->getDoi());
    }

    /** Case 4 */
    public function testAnArticleWithADoiGetsNoOther(): void
    {
        $submission = $this->createArticle();
        $doiId = Repo::doi()->add(Repo::doi()->newDataObject(['doi' => '10.1234/old.article', 'contextId' => $this->journal->getId()]));
        Repo::publication()->edit($submission->getCurrentPublication(), ['doiId' => $doiId]);
        $submission = Repo::submission()->get($submission->getId());

        $job = $this->perform(Operation::Reserve, $this->record($submission));

        $this->assertSame('review_hasDoi', $job->last_error_code);
        $this->assertCount(0, $this->zenodo->state['records']);
        $this->assertSame('10.1234/old.article', $this->article($submission)->getDoi());
    }

    /** Case 5: "deposit all" */
    public function testZenodoDoisAreNotInTheDepositList(): void
    {
        [$zenodoArticle] = $this->depositedArticle();
        $crossrefArticle = $this->publishInOjs($this->createArticle(sectionId: $this->crossrefSection));
        $zenodoDoi = $this->article($zenodoArticle)->getData('doiObject');
        // Even when something made its state look unfinished
        DB::table('dois')->where('doi_id', $zenodoDoi->getId())->update(['status' => Doi::STATUS_STALE]);

        $ids = Repo::doi()->dao->getAllDepositableSubmissionIds($this->journal)->pluck('submission_id')->all();

        $this->assertSame([$crossrefArticle->getId()], $ids);
    }

    /** Case 5: articles selected one by one, whose jobs OJS queues without asking */
    public function testAQueuedDepositOfAZenodoDoiIsRemoved(): void
    {
        [$zenodoArticle] = $this->depositedArticle();
        $crossrefArticle = $this->publishInOjs($this->createArticle(sectionId: $this->crossrefSection));
        $agency = $this->agency();
        foreach ([$zenodoArticle, $crossrefArticle] as $submission) {
            $this->deposit($submission, $agency);
            Repo::doi()->markSubmitted(Repo::doi()->getDoisForSubmission($submission->getId()));
        }

        $this->runOjsQueue();

        $this->assertSame([$crossrefArticle->getId()], RecordingAgency::$deposited);
        $this->assertSame(Doi::STATUS_REGISTERED, $this->article($zenodoArticle)->getData('doiObject')->getData('status'));
        $blocked = AuditEntry::where('action', 'crossref.blocked')->get();
        $this->assertCount(1, $blocked);
        $this->assertSame((string) $zenodoArticle->getId(), $blocked[0]->object_id);
        $this->assertSame($this->journal->getId(), $blocked[0]->context_id);
    }

    /** A Zenodo DOI from before the plugin, with no record of it here */
    public function testAnUnknownZenodoDoiIsKeptFromCrossrefToo(): void
    {
        $submission = $this->createArticle(sectionId: $this->crossrefSection);
        $doiId = Repo::doi()->add(Repo::doi()->newDataObject(['doi' => '10.5281/zenodo.7654321', 'contextId' => $this->journal->getId()]));
        Repo::publication()->edit($submission->getCurrentPublication(), ['doiId' => $doiId]);
        $submission = $this->publishInOjs(Repo::submission()->get($submission->getId()));

        $this->deposit($submission, $this->agency());
        $this->runOjsQueue();

        $this->assertSame([], RecordingAgency::$deposited);
        $this->assertSame([], Repo::doi()->dao->getAllDepositableSubmissionIds($this->journal)->all());
        $this->assertSame('10.5281/zenodo.7654321', $this->article($submission)->getDoi());
    }

    public function testLateNativeDoiCannotBeOverwrittenByStaleZenodoAssignment(): void
    {
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $stale = Article::of($record);
        $this->assertNull($stale->publication->getDoi());
        $record->fill(['doi' => '10.5072/zenodo.12345', 'doi_status' => DoiStatus::Reserved])->save();
        $otherDoi = '10.63802/late-native';
        $doiId = Repo::doi()->add(Repo::doi()->newDataObject([
            'doi' => $otherDoi, 'contextId' => $this->journal->getId(), 'status' => Doi::STATUS_UNREGISTERED,
        ]));
        // Simulate an assignment that became durable while the remote request was in flight.
        DB::table('publications')->where('publication_id', $record->publication_id)->update(['doi_id' => $doiId]);
        try {
            app(AssignmentService::class)->assign($record, $stale);
            $this->fail('A stale article overwrote a DOI');
        } catch (NeedsReview $e) {
            $this->assertSame('hasOtherDoi', $e->reason);
        }
        $this->assertSame($doiId, (int) DB::table('publications')->where('publication_id', $record->publication_id)->value('doi_id'));
        $this->assertSame($otherDoi, $this->article($submission)->getDoi());
    }

    public function testLateRouteChangeStopsNewDoiWriteback(): void
    {
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $stale = Article::of($record);
        $record->fill(['doi' => '10.5072/zenodo.12345', 'doi_status' => DoiStatus::Reserved])->save();
        $this->setPolicy(PolicyScope::Article, $submission->getId(), DoiRoute::Crossref);
        try {
            app(AssignmentService::class)->assign($record, $stale);
            $this->fail('A reservation ignored a changed policy');
        } catch (NeedsReview $e) {
            $this->assertSame('notRouted', $e->reason);
        }
        $this->assertNull($this->article($submission)->getDoi());
    }

    public function testAReservedDoiCanNotBeChangedInOjs(): void
    {
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $this->perform(Operation::Reserve, $record);
        $doi = $this->article($submission)->getData('doiObject');

        $this->assertArrayHasKey('doi', Repo::doi()->validate($doi, ['doi' => '10.63802/other']));
        $this->assertArrayHasKey('doi', Repo::doi()->validate($doi, ['status' => Doi::STATUS_REGISTERED]));
        $this->assertSame([], Repo::doi()->validate($doi, ['status' => $doi->getData('status')]));
        foreach ([
            fn () => Repo::doi()->edit($doi, ['doi' => '10.63802/other']),
            fn () => Repo::doi()->edit($doi, ['status' => Doi::STATUS_REGISTERED]),
            fn () => Repo::doi()->delete($doi),
        ] as $change) {
            try {
                $change();
                $this->fail('The DOI was changed');
            } catch (DoiProtectedException) {
                $this->addToAssertionCount(1);
            }
        }

        // Taking it off the article, as the DOI page does
        Repo::publication()->edit($this->article($submission), ['doiId' => null]);
        $this->assertSame($record->refresh()->doi, $this->article($submission)->getDoi());
        $this->assertSame(1, AuditEntry::where('action', 'doi.change')->where('outcome', 'refused')->count());

        // A request that read the article before the DOI was written
        Repo::publication()->edit($submission->getCurrentPublication(), ['pages' => '1-2']);
        $this->assertSame($record->doi, $this->article($submission)->getDoi());
        $this->assertSame('1-2', $this->article($submission)->getData('pages'));
    }

    public function testAPolicyChangeDoesNotReachPublishedArticles(): void
    {
        $noDoi = $this->createSection($this->journal, 'Notes');
        $this->setPolicy(PolicyScope::Section, $noDoi, DoiRoute::None);
        $published = $this->publishInOjs($this->createArticle(sectionId: $noDoi));
        $waiting = $this->createArticle(sectionId: $noDoi);

        $this->setPolicy(PolicyScope::Section, $noDoi, DoiRoute::Crossref);

        $routing = app(RoutingEngine::class);
        $route = fn (Submission $submission) => $routing->resolve($submission, $submission->getCurrentPublication(), $this->journal)->route;
        $this->assertSame(DoiRoute::None, $route($published));
        $this->assertSame(DoiRoute::Crossref, $route($waiting));
        // A manager can still decide for the one article
        $this->setPolicy(PolicyScope::Article, $published->getId(), DoiRoute::Crossref);
        $this->assertSame(DoiRoute::Crossref, $route($published));
    }

    public function testSubmissionDateTransitionControlsNativeMintingAndTransfers(): void
    {
        $this->setPolicy(PolicyScope::Section, $this->sectionId, DoiRoute::Zenodo, AutomationMode::Manual, [
            'effectiveFrom' => '2027-01-01',
            'priorRoute' => 'crossref',
        ]);
        $this->setPolicy(PolicyScope::Section, $this->crossrefSection, DoiRoute::Crossref);
        $routing = app(RoutingEngine::class);
        $route = fn (Submission $submission) => $routing->resolve($submission, $submission->getCurrentPublication(), $this->journal)->route;
        $old = $this->createArticle(dateSubmitted: '2026-12-31 23:59:59');
        $new = $this->createArticle(dateSubmitted: '2027-01-01 00:00:00');
        $this->assertSame(DoiRoute::Crossref, $route($old));
        $this->assertSame(DoiRoute::Zenodo, $route($new));

        // Transferring an unregistered manuscript uses the receiving section, not a new date.
        $transfer = $this->createArticle(sectionId: $this->crossrefSection, dateSubmitted: '2026-12-31 23:59:59');
        $publication = $transfer->getCurrentPublication();
        $publication->setData('sectionId', $this->sectionId);
        $this->assertSame(DoiRoute::Crossref, $routing->policyRoute($transfer, $publication, $this->journal->getId())[0]);
        $this->assertSame('2026-12-31', substr((string) $transfer->getData('dateSubmitted'), 0, 10));
        $transferNew = $this->createArticle(sectionId: $this->crossrefSection, dateSubmitted: '2027-01-01 00:00:00');
        $publicationNew = $transferNew->getCurrentPublication();
        $publicationNew->setData('sectionId', $this->sectionId);
        $this->assertSame(DoiRoute::Zenodo, $routing->policyRoute($transferNew, $publicationNew, $this->journal->getId())[0]);
        $publicationNew->setData('sectionId', $this->crossrefSection);
        $this->assertSame(DoiRoute::Crossref, $routing->policyRoute($transferNew, $publicationNew, $this->journal->getId())[0]);

        // The native DOI guard uses the same routing decision; manual Zenodo mode changes who acts, not eligibility.
        $this->assertStringStartsWith('10.63802/', $this->article($this->publishInOjs($old))->getDoi());
        $this->assertNull($this->article($this->publishInOjs($new))->getDoi());
    }

    public function testDatePolicyRespectsArticleOverrideAndFrozenPublication(): void
    {
        $options = ['effectiveFrom' => '2027-01-01', 'priorRoute' => 'none'];
        $this->setPolicy(PolicyScope::Section, $this->sectionId, DoiRoute::Zenodo, AutomationMode::Manual, $options);
        $old = $this->publishInOjs($this->createArticle(dateSubmitted: '2026-12-31 23:59:59'));
        $this->assertNull($this->article($old)->getDoi());
        $routing = app(RoutingEngine::class);
        $route = fn (Submission $submission) => $routing->resolve($submission, $submission->getCurrentPublication(), $this->journal)->route;
        $this->assertSame(DoiRoute::None, $route($old));
        $this->setPolicy(PolicyScope::Section, $this->sectionId, DoiRoute::Crossref);
        $this->assertSame(DoiRoute::None, $route($old));

        $this->setPolicy(PolicyScope::Section, $this->sectionId, DoiRoute::Zenodo, AutomationMode::Manual, $options);
        $new = $this->createArticle(dateSubmitted: '2027-01-01 00:00:00');
        $this->setPolicy(PolicyScope::Article, $new->getId(), DoiRoute::Crossref);
        $this->assertSame(DoiRoute::Crossref, $route($new));
    }

    /** Test DOIs never reach real articles */
    public function testSandboxDoisStayOutOfOjsByDefault(): void
    {
        $this->allowWriteback(false);
        $submission = $this->createArticle();
        $record = $this->record($submission);

        $job = $this->perform(Operation::Reserve, $record);

        $this->assertSame('succeeded', $job->status->value, (string) $job->last_error);
        $this->assertSame('reserved', $record->refresh()->doi_status->value);
        $this->assertNull($this->article($submission)->getDoi());
    }

    private function agency(): RecordingAgency
    {
        $agency = new RecordingAgency();
        PluginRegistry::register('generic', $agency, 'plugins/generic/psgZenodo/tests/support');
        return $agency;
    }

    /**
     * Queue the job that the DOI page queues. The queue waits for the end of a database transaction,
     * and a test is one that never ends, so it is told not to.
     */
    private function deposit(Submission $submission, RecordingAgency $agency): void
    {
        dispatch((new DepositSubmission($submission->getId(), $this->journal, $agency))->beforeCommit());
    }

    /**
     * Run OJS's own queue with OJS's own worker.
     */
    private function runOjsQueue(): void
    {
        for ($count = 0; $count < 20 && DB::table('jobs')->whereNull('reserved_at')->exists(); $count++) {
            app('pkpJobQueue')->runJobInQueue();
        }
    }

    /**
     * What is overridden has to be there in OJS. PHP itself refuses a changed signature, but not a method that was removed.
     */
    public function testOverriddenMethodsExistInOjs(): void
    {
        foreach ([Ojs35DoiRepository::class, Ojs35DoiDao::class] as $class) {
            $reflection = new \ReflectionClass($class);
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC | \ReflectionMethod::IS_PROTECTED) as $method) {
                if ($method->getDeclaringClass()->getName() === $class && !$method->isConstructor()) {
                    $this->assertTrue($reflection->getParentClass()->hasMethod($method->getName()), "{$class}::{$method->getName()}");
                }
            }
        }
    }
}
