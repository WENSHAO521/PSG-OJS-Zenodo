<?php

/**
 * @file plugins/generic/psgZenodo/tests/sandbox/SandboxTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The same way as WorkflowTest, but with the real sandbox.zenodo.org. Needs PSG_ZENODO_SANDBOX_TOKEN. It leaves three published test records there, two without a community.
 */

namespace APP\plugins\generic\psgZenodo\tests\sandbox;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\api\ClientFactory;
use APP\plugins\generic\psgZenodo\classes\community\CommunityService;
use APP\plugins\generic\psgZenodo\classes\doi\PolicyScope;
use APP\plugins\generic\psgZenodo\classes\lifecycle\NoticeService;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\security\ConnectionTester;
use APP\plugins\generic\psgZenodo\classes\security\TokenVault;
use APP\plugins\generic\psgZenodo\classes\state\AutomationMode;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\NoticeType;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\plugins\generic\psgZenodo\classes\sync\RecordPreview;
use APP\plugins\generic\psgZenodo\classes\sync\RecordStore;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PKP\context\Context;

#[CoversNothing]
class SandboxTest extends ZenodoTestCase
{
    protected function setUp(): void
    {
        if (!getenv('PSG_ZENODO_SANDBOX_TOKEN')) {
            $this->markTestSkipped('PSG_ZENODO_SANDBOX_TOKEN is not set');
        }
        parent::setUp();
        // The journal has a token of its own for the other tests, and that one comes before the environment's
        (new TokenVault())->forget($this->journal->getId(), Environment::Sandbox);
        app()->instance(ClientFactory::class, new ClientFactory(new TokenVault()));
        $this->assertSame('https://sandbox.zenodo.org/api/', Environment::Sandbox->apiBase());
    }

    /** Run an operation, and wait and run it again as the queue would after a temporary error */
    private function finish(Operation $operation, DepositRecord $record): void
    {
        $job = $this->perform($operation, $record);
        // A verification that publishing planned waits for a minute, and is "queued" until then
        for ($count = 0; $count < 5 && in_array($job->status->value, ['queued', 'retry_scheduled'], true); $count++) {
            sleep(min(30, max(1, (int) now()->diffInSeconds($job->available_at)) + 1));
            $job->fill(['available_at' => now()->subSecond()])->save();
            $job = $this->attempt($job);
        }
        $this->assertSame('succeeded', $job->status->value, "{$operation->value}: {$job->last_error}");
        $record->refresh();
    }

    /** Zenodo's search is some seconds behind */
    private function search(callable $search): array
    {
        for ($count = 0; $count < 12 && !($found = $search()); $count++) {
            sleep(5);
        }
        return array_map(fn (array $hit) => (string) $hit['id'], $found);
    }

    public function testTheToken(): void
    {
        $result = app(ConnectionTester::class)->test($this->journal->getId(), Environment::Sandbox);
        // Says at which step Zenodo refused, never the token
        $this->assertSame('ok', $result['status'], json_encode($result));
        $this->assertSame('yes', $result['capabilities']['write']);
    }

    /** What the real Zenodo answers to a token that it does not know */
    public function testAnUnknownTokenIsReportedAsInvalid(): void
    {
        $token = getenv('PSG_ZENODO_SANDBOX_TOKEN');
        putenv('PSG_ZENODO_SANDBOX_TOKEN=' . str_repeat('x', 60));
        try {
            $result = app(ConnectionTester::class)->test($this->journal->getId(), Environment::Sandbox);
        } finally {
            putenv("PSG_ZENODO_SANDBOX_TOKEN={$token}");
        }
        $this->assertSame(['invalid', 'no'], [$result['status'], $result['capabilities']['read']], json_encode($result));
    }

    public function testAReservationCanBeGivenUp(): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $this->finish(Operation::Reserve, $record);
        $this->assertMatchesRegularExpression('#^10\.5072/zenodo\.\d+$#', $record->doi);
        $this->assertSame($record->doi, $this->article($submission)->getDoi());

        // How a draft is found again when Zenodo's answer to its creation got lost
        $client = app(ClientFactory::class)->forContext($this->journal->getId(), Environment::Sandbox);
        $query = "metadata.identifiers.identifier:\"{$record->create_marker}\"";
        $this->assertSame([$record->zenodo_draft_id], $this->search(fn () => $client->searchOwnRecords($query)));

        $this->finish(Operation::Cancel, $record);
        $this->assertSame('cancelled', $record->workflow_status->value);
        $this->assertNull($this->article($submission)->getDoi());
    }

    /** Zenodo gives back more than it got, and none of that may look like a change */
    private function assertNothingDiffers(DepositRecord $record): void
    {
        $fields = app(RecordPreview::class)->of($record->refresh())['fields'];
        $this->assertSame([], array_values(array_filter($fields, fn (array $field) => $field['isChanged'])));
    }

    public function testTheWholeWay(): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle(data: [
            'title' => ['en' => 'PSG-OJS-Zenodo automated test record', 'zh_Hans' => '自动化测试记录'],
            'abstract' => ['en' => "<p>Tests &amp; <em>more</em> tests: a&nbsp;&lt; b.</p>\n<ul><li>One</li><li>Two</li></ul>", 'zh_Hans' => '<p>我们测试了测试。</p>'],
            'keywords' => ['en' => ['tests', 'Zenodo']],
            'citationsRaw' => "Li, Y. (2020). A paper. https://doi.org/10.1234/ABC.5\nKim, M. (2019). A book without a DOI.",
        ]);
        $authorId = $this->addAuthor($submission->getCurrentPublication()->getId(), $this->journal, 'Mina', 'Kim', ['seq' => 2, 'orcid' => 'https://orcid.org/0000-0002-1825-0097', 'orcidIsVerified' => true]);
        Repo::affiliation()->add(Repo::affiliation()->newDataObject(['authorId' => $authorId, 'name' => ['en' => 'An institute of tests']]));
        $record = $this->record($submission);
        $this->finish(Operation::Reserve, $record);
        $doi = $record->doi;
        $this->finish(Operation::Reserve, $record);
        $this->assertSame($doi, $record->doi, 'Asking twice gives the same DOI');

        $this->addGalley($submission, $this->pdf("https://doi.org/{$doi}"));
        $submission = $this->publishInOjs($submission);
        $this->finish(Operation::Publish, $record);
        fwrite(STDERR, "\nPublished in the sandbox: https://sandbox.zenodo.org/records/{$record->zenodo_record_id}\n");
        $this->assertSame(['published', 'registered', 'verified'], [$record->record_status->value, $record->doi_status->value, $record->file_status->value]);
        $this->assertSame($doi, $record->doi);
        $this->assertSame($doi, $record->zenodo_version_doi);
        $this->assertNotEmpty($record->zenodo_concept_doi);

        $this->finish(Operation::Verify, $record);
        $this->assertSame('verified', $record->workflow_status->value);

        $this->assertNothingDiffers($record);

        // What Zenodo keeps, read back
        $client = app(ClientFactory::class)->forContext($this->journal->getId(), Environment::Sandbox);
        $sent = $client->getRecord($record->zenodo_record_id);
        $author = $sent['metadata']['creators'][0]['person_or_org'];
        $this->assertSame(['Li', 'Yan'], [$author['family_name'], $author['given_name']]);
        $this->assertSame('publication-article', $sent['metadata']['resource_type']['id']);
        $this->assertSame('12-34', $sent['custom_fields']['journal:journal']['pages']);

        Repo::publication()->edit($this->article($submission), ['title' => ['en' => 'PSG-OJS-Zenodo automated test record (updated)']]);
        $this->finish(Operation::Update, $record);
        $this->assertSame($doi, $record->doi);
        $this->assertSame('PSG-OJS-Zenodo automated test record (updated)', $client->getRecord($record->zenodo_record_id)['metadata']['title']);

        app(NoticeService::class)->create(Repo::submission()->get($submission->getId()), NoticeType::RetractionNotice, 'This is only a test.', '2026-03-01', null, null, 1);
        $record->refresh();
        $this->finish(Operation::Update, $record);
        $this->assertSame('retracted', $record->workflow_status->value);
        $retracted = $client->getRecord($record->zenodo_record_id);
        $this->assertSame($doi, $retracted['pids']['doi']['identifier']);
        $this->assertStringContainsString('RETRACTED', json_encode($retracted['metadata']));
        $this->assertNothingDiffers($record);

        // How the record of an older article is found by its DOI
        $this->assertSame([$record->zenodo_record_id], $this->search(fn () => $client->searchRecords("pids.doi.identifier:\"{$doi}\"")));
    }

    /** A new version in OJS with a DOI of its own is a new version of the same record. Its draft is given up again. */
    public function testANewVersionBelongsToTheEarlierRecord(): void
    {
        app()->get('context')->edit($this->journal, [Context::SETTING_DOI_VERSIONING => true], Application::get()->getRequest());
        $this->journal = Application::getContextDAO()->getById($this->journal->getId());
        $this->routeToZenodo();
        $submission = $this->createArticle(data: ['title' => ['en' => 'PSG-OJS-Zenodo automated test record (versions)']]);
        $first = $this->record($submission);
        $this->finish(Operation::Reserve, $first);
        $this->addGalley($submission, $this->pdf("https://doi.org/{$first->doi}"));
        $submission = $this->publishInOjs($submission);
        $this->finish(Operation::Publish, $first);

        $this->requestInJournal();
        Repo::publication()->version($submission->getCurrentPublication());
        $submission = Repo::submission()->get($submission->getId());
        $latest = $submission->getLatestPublication();
        $second = app(RecordStore::class)->findOrCreate($submission, $latest, Environment::Sandbox, DepositRecord::PURPOSE_PRIMARY);
        $this->finish(Operation::Reserve, $second);
        $this->assertNotSame($first->doi, $second->doi);
        $this->assertSame($first->zenodo_concept_id, $second->zenodo_concept_id);
        $this->assertSame($first->doi, Repo::publication()->get($first->publication_id)->getDoi(), 'The first version keeps its DOI');
        $this->assertSame($second->doi, Repo::publication()->get($latest->getId())->getDoi());

        $this->finish(Operation::Cancel, $second);
        $client = app(ClientFactory::class)->forContext($this->journal->getId(), Environment::Sandbox);
        $this->assertSame($first->doi, $client->getRecord($first->zenodo_record_id)['pids']['doi']['identifier'], 'Giving up the second leaves the first as it is');

        // And now a second version that is published, with a file of its own
        app(RecordStore::class)->move($second->refresh(), WorkflowStatus::Pending);
        $this->finish(Operation::Reserve, $second);
        foreach (Repo::galley()->getCollector()->filterByPublicationIds([$latest->getId()])->getMany()->all() as $galley) {
            Repo::galley()->delete($galley);
        }
        $this->addGalley($submission, $this->pdf("Second version. https://doi.org/{$second->doi}"), publication: Repo::publication()->get($latest->getId()));
        Repo::publication()->publish(Repo::publication()->get($latest->getId()));
        $this->finish(Operation::Publish, $second);
        $this->finish(Operation::Verify, $second);
        $this->assertSame('verified', $second->workflow_status->value);
        $records = array_map(fn (DepositRecord $record) => $client->getRecord($record->zenodo_record_id), [$first, $second]);
        $this->assertSame([$first->doi, $second->doi], array_map(fn (array $record) => $record['pids']['doi']['identifier'], $records));
        $this->assertSame($records[0]['parent']['id'], $records[1]['parent']['id'], 'Two versions of one record');
        $this->assertSame([false, true], array_map(fn (array $record) => $record['versions']['is_latest'], $records));
        fwrite(STDERR, "\nTwo versions in the sandbox: {$first->zenodo_record_id} and {$second->zenodo_record_id}\n");
    }

    /** An additional record for an article with a DOI of its own. 10.5555 is the prefix for examples. It stays a draft and is deleted. */
    public function testACopyKeepsTheDoiOfTheArticle(): void
    {
        $doi = '10.5555/psg-ojs-zenodo.' . bin2hex(random_bytes(6));
        $submission = $this->createArticle(data: ['title' => ['en' => 'PSG-OJS-Zenodo automated test copy']]);
        $doiId = Repo::doi()->add(Repo::doi()->newDataObject(['doi' => $doi, 'contextId' => $this->journal->getId()]));
        Repo::publication()->edit($submission->getCurrentPublication(), ['doiId' => $doiId]);
        $submission = Repo::submission()->get($submission->getId());
        $this->addGalley($submission, $this->pdf("https://doi.org/{$doi}"));
        $submission = $this->publishInOjs($submission);
        $record = app(RecordStore::class)->findOrCreate($submission, $submission->getCurrentPublication(), Environment::Sandbox, DepositRecord::PURPOSE_SUPPLEMENTARY);
        $this->finish(Operation::Prepare, $record);

        $client = app(ClientFactory::class)->forContext($this->journal->getId(), Environment::Sandbox);
        $draft = $client->getDraft($record->zenodo_draft_id);
        $this->assertSame([$doi, 'external'], [$draft['pids']['doi']['identifier'], $draft['pids']['doi']['provider']]);
        $this->assertSame([], $draft['errors'] ?? [], 'Zenodo has nothing against it');
        $this->assertCount(1, $client->listDraftFiles($record->zenodo_draft_id));
        $this->assertSame($doi, $this->article($submission)->getDoi());

        // What a journal that is already online can do to try the plugin: nothing changes for its readers
        $this->finish(Operation::Publish, $record);
        $this->finish(Operation::Verify, $record);
        $this->assertSame(['verified', $doi], [$record->workflow_status->value, $record->doi]);
        $this->assertSame($doi, $this->article($submission)->getDoi(), 'The article keeps its DOI');
        fwrite(STDERR, "\nPublished copy in the sandbox: {$record->zenodo_record_id}\n");
    }

    /** The answer of a community, which people give on Zenodo's pages */
    private function decide(string $requestId, string $action): void
    {
        $response = Application::get()->getHttpClient()->request('POST', Environment::Sandbox->apiBase() . "requests/{$requestId}/actions/{$action}", [
            'headers' => ['Authorization' => 'Bearer ' . getenv('PSG_ZENODO_SANDBOX_TOKEN'), 'Accept' => 'application/json'],
            'json' => new \stdClass(),
            'http_errors' => false,
        ]);
        $this->assertSame(200, $response->getStatusCode(), "{$action}: " . mb_substr((string) $response->getBody(), 0, 300));
    }

    /** A community of the token's owner, whose name the workflow looks up, and one that does not exist */
    public function testACommunityIsOfferedThePublishedRecord(): void
    {
        $slug = (string) getenv('PSG_ZENODO_SANDBOX_COMMUNITY');
        if ($slug === '') {
            $this->markTestSkipped('The owner of the token has no community in the sandbox');
        }
        $missing = 'psg-ojs-zenodo-missing-' . bin2hex(random_bytes(6));
        $this->routeToZenodo();
        $this->setPolicy(PolicyScope::Journal, $this->journal->getId(), DoiRoute::Inherit, AutomationMode::Inherit, ['communities' => [$slug, $missing]]);
        $submission = $this->createArticle(data: ['title' => ['en' => 'PSG-OJS-Zenodo automated test record (community)']]);
        $record = $this->record($submission);
        $this->finish(Operation::Reserve, $record);
        $this->addGalley($submission, $this->pdf("https://doi.org/{$record->doi}"));
        $submission = $this->publishInOjs($submission);
        $this->finish(Operation::Publish, $record);
        $this->finish(Operation::Communities, $record);

        $row = $record->communities()->where('slug', $slug)->sole();
        fwrite(STDERR, "\nPublished in the sandbox: https://sandbox.zenodo.org/records/{$record->zenodo_record_id}\nAnswer of the community: {$row->status->value}\n");
        $this->assertContains($row->status->value, ['submitted', 'accepted'], (string) $row->last_error);
        $this->assertSame('failed', $record->communities()->where('slug', $missing)->sole()->status->value);

        $client = app(ClientFactory::class)->forContext($this->journal->getId(), Environment::Sandbox);
        $remote = $client->getRecord($record->zenodo_record_id);
        $this->assertSame($row->status->value === 'accepted', in_array($row->community_id, $remote['parent']['communities']['ids'] ?? [], true));
        if ($row->status->value === 'submitted') {
            // The number of an offer whose answer was lost is found again
            $number = $row->request_id;
            $row->fill(['request_id' => null])->save();
            sleep(5);
            $this->finish(Operation::Communities, $record);
            $this->assertSame([$number, 'submitted'], [$row->refresh()->request_id, $row->status->value], (string) $row->last_error);
            // The owner of the token looks after the community too: turned down, offered again, and taken
            $this->decide($row->request_id, 'decline');
            $this->finish(Operation::Communities, $record);
            $this->assertSame('declined', $row->refresh()->status->value);
            app(CommunityService::class)->resubmit($record, $row);
            $this->finish(Operation::Communities, $record);
            $this->assertSame('submitted', $row->refresh()->status->value, (string) $row->last_error);
            $this->decide($row->request_id, 'accept');
            $this->finish(Operation::Communities, $record);
            $this->assertSame('accepted', $row->refresh()->status->value);
            $remote = $client->getRecord($record->zenodo_record_id);
            $this->assertContains($row->community_id, $remote['parent']['communities']['ids']);
        }
        // Neither answer has anything to do with the DOI
        $this->assertSame([$record->doi, 'registered'], [$remote['pids']['doi']['identifier'], $record->doi_status->value]);
        $this->assertSame($record->doi, $this->article($submission)->getDoi());
    }

    /** A long PDF and a large archive, on a server with little memory. The draft is deleted again. */
    public function testLargeFilesArriveWhole(): void
    {
        $limit = ini_set('memory_limit', '256M');
        $sizes = ['pdf' => (int) (getenv('PSG_LARGE_PDF') ?: 95_000_000), 'zip' => (int) (getenv('PSG_LARGE_ZIP') ?: 1_000_000_000)];
        try {
            $this->routeToZenodo();
            $submission = $this->createArticle(data: ['title' => ['en' => 'PSG-OJS-Zenodo automated test of large files']]);
            $record = $this->record($submission);
            $this->finish(Operation::Reserve, $record);
            foreach ($sizes as $extension => $size) {
                $file = $this->largeFile($extension, $size, "https://doi.org/{$record->doi}");
                $this->addGalley($submission, $file, $extension, label: strtoupper($extension));
                unlink($file->getPathname());
            }
            $submission = $this->publishInOjs($submission);
            $start = microtime(true);
            $this->finish(Operation::Prepare, $record);
            fwrite(STDERR, sprintf("\nLarge files: %d MB in %d s, at most %d MB of memory\n", array_sum($sizes) / 1e6, microtime(true) - $start, memory_get_peak_usage(true) / 1e6));

            $this->assertSame('verified', $record->file_status->value);
            $files = app(ClientFactory::class)->forContext($this->journal->getId(), Environment::Sandbox)->listDraftFiles($record->zenodo_draft_id);
            $this->assertEqualsCanonicalizing(array_values($sizes), array_column($files, 'size'));
            $this->finish(Operation::Cancel, $record);
        } finally {
            ini_set('memory_limit', $limit);
        }
    }

    /** Random bytes that begin and end as the type does, with the text of a PDF at its very end */
    private function largeFile(string $extension, int $size, string $text): \SplFileInfo
    {
        [$head, $tail] = $extension === 'pdf' ? ["%PDF-1.4\n", "\n" . $this->pdf($text)] : ["PK\x03\x04\x14\0\0\0\0\0", "PK\x05\x06" . str_repeat("\0", 18)];
        $path = tempnam(sys_get_temp_dir(), 'large');
        $stream = fopen($path, 'w');
        fwrite($stream, $head);
        for ($left = $size - strlen($head) - strlen($tail); $left > 0; $left -= $length) {
            fwrite($stream, random_bytes($length = min($left, 1 << 20)));
        }
        fwrite($stream, $tail);
        fclose($stream);
        return new \SplFileInfo($path);
    }
}
