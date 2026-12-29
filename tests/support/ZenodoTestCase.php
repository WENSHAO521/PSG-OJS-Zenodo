<?php

/**
 * @file plugins/generic/psgZenodo/tests/support/ZenodoTestCase.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Base of the integration tests: a real OJS with a journal, sections and articles, and a stand-in for Zenodo. Everything is rolled back afterwards.
 */

namespace APP\plugins\generic\psgZenodo\tests\support;

use APP\core\Application;
use APP\facades\Repo;
use APP\journal\Journal;
use APP\plugins\generic\psgZenodo\classes\api\ClientFactory;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\doi\DoiResolver;
use APP\plugins\generic\psgZenodo\classes\doi\PolicyRepository;
use APP\plugins\generic\psgZenodo\classes\doi\PolicyScope;
use APP\plugins\generic\psgZenodo\classes\migration\SchemaMigration;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\queue\JobExecutor;
use APP\plugins\generic\psgZenodo\classes\queue\SyncQueue;
use APP\plugins\generic\psgZenodo\classes\security\TokenVault;
use APP\plugins\generic\psgZenodo\classes\state\AutomationMode;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\sync\RecordStore;
use APP\plugins\generic\psgZenodo\PsgZenodoPlugin;
use APP\plugins\generic\psgZenodo\tests\mock\FakeZenodo;
use APP\publication\Publication;
use APP\submission\Submission;
use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use PKP\context\Context;
use PKP\core\Registry;
use PKP\db\DAORegistry;
use PKP\plugins\PluginRegistry;
use PKP\submissionFile\SubmissionFile;
use PKP\tests\PKPTestCase;
use PKP\user\User;
use Psr\Http\Message\RequestInterface;

abstract class ZenodoTestCase extends PKPTestCase
{
    protected FakeZenodo $zenodo;
    protected Journal $journal;
    protected int $sectionId;
    protected User $manager;

    /** DOIs that doi.org knows, and the agency of each */
    protected array $registeredDois = [];

    private static ?PsgZenodoPlugin $plugin = null;
    private static int $counter = 0;

    /** Files that were written to OJS's files directory */
    private array $paths = [];

    /** The journal's published issue, made when it is first needed */
    protected ?int $issueId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mockRequest('index/index');
        if (!self::$plugin) {
            (new SchemaMigration())->up();
            (new Settings())->set(0, 'auditEnabled', true);
            /** @var \PKP\plugins\PluginSettingsDAO $settings */
            $settings = DAORegistry::getDAO('PluginSettingsDAO');
            $settings->updateSetting(null, Settings::PLUGIN, 'enabled', true, 'bool');
            self::$plugin = new PsgZenodoPlugin();
            PluginRegistry::register('generic', self::$plugin, 'plugins/generic/psgZenodo');
        }
        DB::beginTransaction();

        $this->zenodo = new FakeZenodo();
        $http = $this->http();
        app()->instance(ClientFactory::class, new ClientFactory(new TokenVault(), $http));
        app()->instance(DoiResolver::class, new DoiResolver($http));

        $this->manager = Repo::user()->getCollector()->filterByRoleIds([\PKP\security\Role::ROLE_ID_SITE_ADMIN])->getMany()->first();
        Registry::set('user', $this->manager);
        $this->journal = $this->createJournal();
        $this->sectionId = $this->createSection($this->journal, 'Articles');
        $this->settings()->set($this->journal->getId(), 'active', true);
        (new TokenVault())->store($this->journal->getId(), Environment::Sandbox, $this->zenodo->token);
        $this->allowWriteback(true);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($this->paths as $path) {
            app()->get('file')->fs->deleteDirectory($path);
        }
        $user = null;
        Registry::set('user', $user);
        parent::tearDown();
    }

    //
    // The world outside
    //

    /**
     * An HTTP client whose requests go to the stand-ins. Any other address fails the test.
     */
    private function http(): Client
    {
        return new Client(['handler' => function (RequestInterface $request) {
            $uri = $request->getUri();
            if ($uri->getHost() === 'doi.org') {
                return Create::promiseFor($this->answerDoiOrg($uri->getPath()));
            }
            $isZenodo = in_array($uri->getHost(), ['sandbox.zenodo.org', 'zenodo.org'], true) && str_starts_with($uri->getPath(), '/api/');
            $this->assertTrue($isZenodo, "No request may go to {$uri}");
            $this->assertSame('https', $uri->getScheme());
            parse_str($uri->getQuery(), $query);
            [$status, $headers, $body] = $this->zenodo->handle(
                $request->getMethod(),
                substr($uri->getPath(), strlen('/api/')),
                $query,
                $request->getHeaderLine('Authorization') ?: null,
                (string) $request->getBody(),
                $request->getHeaderLine('Accept')
            );
            if ($status === 0) {
                return Create::rejectionFor(new ConnectException('cURL error 28: Operation timed out', $request, null, ['errno' => 28]));
            }
            return Create::promiseFor(new Response($status, $headers, $body));
        }]);
    }

    private function answerDoiOrg(string $path): Response
    {
        $path = rawurldecode($path);
        if (str_starts_with($path, '/doiRA/')) {
            $agency = $this->registeredDois[substr($path, 7)] ?? null;
            return new Response(200, [], json_encode([$agency ? ['DOI' => substr($path, 7), 'RA' => $agency] : ['status' => 'DOI does not exist']]));
        }
        $doi = substr($path, strlen('/api/handles/'));
        return isset($this->registeredDois[$doi])
            ? new Response(200, [], json_encode(['responseCode' => 1, 'values' => [['type' => 'URL', 'data' => ['value' => 'https://zenodo.org/doi/' . $doi]]]]))
            : new Response(404, [], json_encode(['responseCode' => 100]));
    }

    //
    // OJS
    //

    protected function createJournal(): Journal
    {
        $request = Application::get()->getRequest();
        $path = 'psgtest' . (++self::$counter) . bin2hex(random_bytes(3));
        /** @var \PKP\services\PKPContextService $service */
        $service = app()->get('context');
        /** @var Journal $journal */
        $journal = Application::getContextDAO()->newDataObject();
        $journal->setAllData([
            'urlPath' => $path,
            'name' => ['en' => 'Journal of Tests', 'zh_Hans' => '测试学报'],
            'acronym' => ['en' => 'JT'],
            'primaryLocale' => 'en',
            'supportedLocales' => ['en', 'zh_Hans'],
            'supportedFormLocales' => ['en', 'zh_Hans'],
            'supportedSubmissionLocales' => ['en', 'zh_Hans'],
            'supportedSubmissionMetadataLocales' => ['en', 'zh_Hans'],
            'supportedDefaultSubmissionLocale' => 'en',
            'contactName' => 'Test Contact',
            'contactEmail' => 'contact@example.org',
            'enabled' => true,
        ]);
        $journal = $service->add($journal, $request);
        return $service->edit($journal, [
            'publisherInstitution' => 'Panorama Scholarly Group',
            'onlineIssn' => '2049-3630',
            'licenseUrl' => 'https://creativecommons.org/licenses/by/4.0',
            Context::SETTING_ENABLE_DOIS => true,
            Context::SETTING_ENABLED_DOI_TYPES => [Repo::doi()::TYPE_PUBLICATION],
            Context::SETTING_DOI_PREFIX => '10.63802',
            Context::SETTING_DOI_SUFFIX_TYPE => Repo::doi()::SUFFIX_DEFAULT,
            Context::SETTING_DOI_CREATION_TIME => Repo::doi()::CREATION_TIME_COPYEDIT,
            Context::SETTING_DOI_VERSIONING => false,
        ], $request);
    }

    /**
     * Go on as a request to the journal's own address, which some parts of OJS rely on.
     */
    protected function requestInJournal(): void
    {
        $this->mockRequest($this->journal->getPath() . '/index', $this->manager->getId());
        Registry::set('user', $this->manager);
    }

    protected function createSection(Journal $journal, string $title): int
    {
        return Repo::section()->add(Repo::section()->newDataObject([
            'contextId' => $journal->getId(),
            'title' => ['en' => $title],
            'abbrev' => ['en' => strtoupper(substr($title, 0, 3))],
            'policy' => ['en' => ''],
        ]));
    }

    /**
     * An article in the copyediting stage, with one author and no file.
     */
    protected function createArticle(?Journal $journal = null, ?int $sectionId = null, array $data = [], string $dateSubmitted = '2026-01-10 10:00:00'): Submission
    {
        $journal ??= $this->journal;
        $submission = Repo::submission()->newDataObject([
            'contextId' => $journal->getId(),
            'locale' => 'en',
            'status' => Submission::STATUS_QUEUED,
            'stageId' => WORKFLOW_STAGE_ID_EDITING,
            'submissionProgress' => '',
            'dateSubmitted' => $dateSubmitted,
        ]);
        $publication = Repo::publication()->newDataObject($data + [
            'sectionId' => $sectionId ?? $this->sectionId,
            'version' => 1,
            'status' => Submission::STATUS_QUEUED,
            'title' => ['en' => 'On the reliability of tests', 'zh_Hans' => '论测试的可靠性'],
            'abstract' => ['en' => '<p>We test <em>tests</em>.</p>', 'zh_Hans' => '<p>我们测试了测试。</p>'],
            'pages' => '12-34',
        ]);
        $id = Repo::submission()->add($submission, $publication, $journal);
        $publicationId = Repo::submission()->get($id)->getCurrentPublication()->getId();
        $this->addAuthor($publicationId, $journal, 'Yan', 'Li');
        return Repo::submission()->get($id);
    }

    /** Translators have the role of an author too, so the group is chosen by its name */
    protected function addAuthor(int $publicationId, Journal $journal, string $given, string $family, array $data = []): int
    {
        $group = \PKP\userGroup\UserGroup::withContextIds([$journal->getId()])->withRoleIds([\PKP\security\Role::ROLE_ID_AUTHOR])->get()
            ->first(fn (\PKP\userGroup\UserGroup $group) => $group->nameLocaleKey === 'default.groups.name.author');
        return Repo::author()->add(Repo::author()->newDataObject($data + [
            'publicationId' => $publicationId,
            'givenName' => ['en' => $given],
            'familyName' => ['en' => $family],
            'email' => 'author@example.org',
            'userGroupId' => $group->id,
            'includeInBrowse' => true,
            'seq' => 1,
        ]));
    }

    /**
     * Add a galley. The content of a PDF is not checked beyond its first bytes, so a short one will do.
     */
    /** @param string|\SplFileInfo $content The content, or a file to copy it from */
    protected function addGalley(Submission $submission, string|\SplFileInfo $content, string $extension = 'pdf', int $fileStage = SubmissionFile::SUBMISSION_FILE_PROOF, string $label = 'PDF', ?Publication $publication = null): int
    {
        $contextId = (int) $submission->getData('contextId');
        $directory = Repo::submissionFile()->getSubmissionDir($contextId, $submission->getId());
        $this->paths[] = $directory;
        $temporary = tempnam(sys_get_temp_dir(), 'psg');
        $content instanceof \SplFileInfo ? copy($content->getPathname(), $temporary) : file_put_contents($temporary, $content);
        $fileId = app()->get('file')->add($temporary, "{$directory}/" . uniqid() . ".{$extension}");
        unlink($temporary);

        /** @var \PKP\submission\GenreDAO $genres */
        $genres = DAORegistry::getDAO('GenreDAO');
        $genre = $genres->getPrimaryByContextId($contextId)->next();
        $publication ??= $submission->getCurrentPublication();
        $galleyId = Repo::galley()->add(Repo::galley()->newDataObject([
            'publicationId' => $publication->getId(),
            'label' => $label,
            'locale' => 'en',
        ]));
        $submissionFileId = Repo::submissionFile()->add(Repo::submissionFile()->newDataObject([
            'fileId' => $fileId,
            'fileStage' => $fileStage,
            'genreId' => $genre->getId(),
            'name' => ['en' => "article.{$extension}"],
            'submissionId' => $submission->getId(),
            'uploaderUserId' => $this->manager->getId(),
            'assocType' => Application::ASSOC_TYPE_REPRESENTATION,
            'assocId' => $galleyId,
        ]));
        Repo::galley()->edit(Repo::galley()->get($galleyId), ['submissionFileId' => $submissionFileId]);
        return $galleyId;
    }

    protected function pdf(string $text): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n% {$text}\n%%EOF\n";
    }

    /**
     * A published issue, or one that is still being prepared.
     */
    protected function createIssue(Journal $journal, bool $isPublished = true, array $data = []): int
    {
        return Repo::issue()->add(Repo::issue()->newDataObject($data + [
            'journalId' => $journal->getId(),
            'volume' => 3,
            'number' => '2',
            'year' => 2026,
            'published' => $isPublished ? 1 : 0,
            'datePublished' => $isPublished ? '2026-02-01 00:00:00' : null,
            'accessStatus' => \APP\issue\Issue::ISSUE_ACCESS_OPEN,
            'showVolume' => 1,
            'showNumber' => 1,
            'showYear' => 1,
            'showTitle' => 0,
        ]));
    }

    protected function publishInOjs(Submission $submission, ?int $issueId = null): Submission
    {
        $issueId ??= $this->issueId ??= $this->createIssue($this->journal);
        Repo::publication()->edit($submission->getCurrentPublication(), ['issueId' => $issueId]);
        Repo::publication()->publish(Repo::publication()->get($submission->getCurrentPublication()->getId()));
        return Repo::submission()->get($submission->getId());
    }

    protected function article(Submission $submission): Publication
    {
        return Repo::submission()->get($submission->getId())->getCurrentPublication();
    }

    //
    // The plugin
    //

    protected function settings(): Settings
    {
        return app(Settings::class);
    }

    /**
     * Tests need test DOIs in OJS, which only config.inc.php can allow.
     */
    protected function allowWriteback(bool $isAllowed): void
    {
        $config = &\PKP\config\Config::getData();
        $config['psgzenodo']['allow_sandbox_doi_writeback'] = $isAllowed;
    }

    protected function setPolicy(PolicyScope $scope, int $scopeId, DoiRoute $route, AutomationMode $mode = AutomationMode::Inherit, array $options = []): void
    {
        app(PolicyRepository::class)->save($scope, $scopeId, $scope === PolicyScope::Group ? 0 : $this->journal->getId(), $route, $mode, $options, $this->manager->getId());
    }

    protected function routeToZenodo(AutomationMode $mode = AutomationMode::Manual): void
    {
        $this->setPolicy(PolicyScope::Section, $this->sectionId, DoiRoute::Zenodo, $mode);
    }

    protected function record(Submission $submission, string $purpose = DepositRecord::PURPOSE_PRIMARY): DepositRecord
    {
        return app(RecordStore::class)->findOrCreate(
            $submission,
            $submission->getCurrentPublication(),
            $this->settings()->environment((int) $submission->getData('contextId')),
            $purpose
        );
    }

    /**
     * Queue an operation and run it once.
     */
    protected function perform(Operation $operation, DepositRecord $record, array $payload = []): SyncJob
    {
        $job = app(SyncQueue::class)->add($operation, $record, $this->manager->getId(), $payload);
        return $this->attempt($job);
    }

    protected function attempt(SyncJob $job): SyncJob
    {
        app(JobExecutor::class)->run($job->getKey());
        return $job->refresh();
    }

    /**
     * Run everything that is queued, moving the clock to each job's time, until nothing is left.
     */
    protected function drain(int $limit = 60): void
    {
        for ($count = 0; $count < $limit; $count++) {
            $job = SyncJob::whereIn('status', ['queued', 'retry_scheduled'])->orderBy('available_at')->orderBy('job_id')->first();
            if (!$job) {
                return;
            }
            if ($job->available_at->isFuture()) {
                Carbon::setTestNow($job->available_at->copy()->addSecond());
            }
            app(JobExecutor::class)->run($job->getKey());
        }
        $this->fail('The queue never became empty');
    }

    /**
     * Take an article through reservation and publication in the sandbox.
     *
     * @return array{Submission, DepositRecord}
     */
    protected function depositedArticle(array $data = []): array
    {
        $this->routeToZenodo();
        $submission = $this->createArticle(data: $data);
        $record = $this->record($submission);
        $this->assertSame('succeeded', $this->perform(Operation::Reserve, $record)->status->value, (string) $record->refresh()->last_error);
        $this->addGalley($submission, $this->pdf($record->refresh()->doi));
        $submission = $this->publishInOjs($submission);
        $job = $this->perform(Operation::Publish, $record);
        $this->assertSame('succeeded', $job->status->value, (string) $job->last_error);
        $this->drain();
        return [$submission, $record->refresh()];
    }
}
