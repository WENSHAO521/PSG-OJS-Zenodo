<?php

/**
 * @file plugins/generic/psgZenodo/tests/e2e/HttpTest.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A real OJS behind a web server, asked over HTTP by people with different roles. Needs PSG_E2E_URL and a database that may be thrown away.
 */

namespace APP\plugins\generic\psgZenodo\tests\e2e;

use APP\facades\Repo;
use APP\journal\Journal;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\tests\support\ZenodoTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use PKP\security\Role;
use PKP\security\Validation;
use PKP\stageAssignment\StageAssignment;
use PKP\userGroup\UserGroup;
use Psr\Http\Message\ResponseInterface;

#[CoversNothing]
class HttpTest extends ZenodoTestCase
{
    private string $url;

    protected function setUp(): void
    {
        $this->url = rtrim((string) getenv('PSG_E2E_URL'), '/');
        if (!$this->url) {
            $this->markTestSkipped('PSG_E2E_URL is not set');
        }
        parent::setUp();
        // The web server is another process, so it has to see the data
        DB::commit();
    }

    //
    // People
    //

    /**
     * Make a user with a role in a journal and sign in as them.
     *
     * @return array{Client, string, int} The browser, its CSRF token and the user's id
     */
    private function signIn(?int $roleId, ?Journal $journal = null, ?int $userGroupId = null): array
    {
        $journal ??= $this->journal;
        $name = 'u' . bin2hex(random_bytes(6));
        $user = Repo::user()->newDataObject([
            'userName' => $name,
            'password' => Validation::encryptCredentials($name, 'secret-pass'),
            'givenName' => ['en' => $name],
            'email' => "{$name}@example.org",
            'dateRegistered' => date('Y-m-d H:i:s'),
            'inlineHelp' => 0,
        ]);
        $userId = Repo::user()->add($user);
        if ($roleId) {
            $userGroupId ??= UserGroup::withContextIds([$journal->getId()])->withRoleIds([$roleId])->first()->id;
        }
        if ($userGroupId) {
            Repo::userGroup()->assignUserToGroup($userId, $userGroupId);
        }
        [$client, $csrf] = $this->signInAs($name, 'secret-pass', $journal);
        return [$client, $csrf, $userId];
    }

    private function signInAs(string $name, string $password, ?Journal $journal = null): array
    {
        $journal ??= $this->journal;
        $client = $this->browser();
        $page = (string) $client->get($this->page('login', $journal))->getBody();
        preg_match('/name="csrfToken" value="([^"]+)"/', $page, $match);
        $answer = $client->post($this->page('login/signIn', $journal), ['form_params' => ['csrfToken' => $match[1], 'username' => $name, 'password' => $password]]);
        $this->assertSame(200, $answer->getStatusCode());
        $page = (string) $client->get($this->page('user/profile', $journal))->getBody();
        $this->assertSame(1, preg_match('/"csrfToken":"([^"]+)"/', $page), "{$name} could not sign in");
        preg_match('/"csrfToken":"([^"]+)"/', $page, $match);
        return [$client, $match[1]];
    }

    private function browser(): Client
    {
        return new Client(['cookies' => new CookieJar(), 'http_errors' => false, 'proxy' => '', 'allow_redirects' => true]);
    }

    private function page(string $path, ?Journal $journal = null): string
    {
        return "{$this->url}/index.php/" . ($journal ?? $this->journal)->getPath() . (str_starts_with($path, 'api/') ? '/' : '/en/') . $path;
    }

    private function call(array $person, string $method, string $path, array $json = [], ?Journal $journal = null, bool $sendCsrf = true): ResponseInterface
    {
        [$client, $csrf] = $person;
        return $client->request($method, $this->page("api/v1/psgZenodo/{$path}", $journal), array_filter([
            'headers' => array_filter(['Accept' => 'application/json', 'X-Csrf-Token' => $sendCsrf ? $csrf : null]),
            'json' => $method === 'GET' ? null : $json,
        ]));
    }

    private function json(ResponseInterface $response, int $status = 200): array
    {
        $body = (string) $response->getBody();
        $this->assertSame($status, $response->getStatusCode(), substr($body, 0, 600));
        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    /** Run the jobs of this journal as the scheduled task would */
    private function work(): void
    {
        $root = getcwd();
        for ($round = 0; $round < 10; $round++) {
            // The web server may have taken a job on at the end of a request, and be busy with it
            for ($wait = 0; $wait < 50 && SyncJob::where('context_id', $this->journal->getId())->where('status', 'running')->exists(); $wait++) {
                usleep(200000);
            }
            $isWaiting = SyncJob::where('context_id', $this->journal->getId())->where('status', 'queued')->where('available_at', '<=', now())->exists();
            if (!$isWaiting) {
                return;
            }
            // Up to OJS 3.5.0-6 the option works only with a value, and without one the worker never ends
            exec('cd ' . escapeshellarg($root) . ' && php lib/pkp/tools/jobs.php work --stop-when-empty=1 2>&1', $output);
        }
        $this->fail("The queue never became empty:\n" . implode("\n", $output));
    }

    //
    // Rights
    //

    public function testPeopleWithoutTheRightsGetNothing(): void
    {
        $visitor = [$this->browser(), ''];
        $this->assertContains($this->call($visitor, 'GET', 'dashboard')->getStatusCode(), [401, 403]);
        foreach ([Role::ROLE_ID_AUTHOR, Role::ROLE_ID_READER, Role::ROLE_ID_REVIEWER, Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_ASSISTANT] as $roleId) {
            $person = $this->signIn($roleId);
            foreach (['dashboard', 'records', 'connections', 'audit', 'history', 'settings', 'history/export', 'audit/export', 'jobs', 'tasks', 'notices', 'production', 'policies', 'diagnostics'] as $path) {
                $this->assertSame(403, $this->call($person, 'GET', $path)->getStatusCode(), "Role {$roleId}, {$path}");
            }
            $this->assertSame(403, $this->call($person, 'PUT', 'settings', ['autoPublish' => true])->getStatusCode());
            $page = $person[0]->get($this->page('psgZenodo'));
            $this->assertStringNotContainsString('psg-zenodo-admin', (string) $page->getBody());
        }
    }

    public function testManagersOfOneJournalCanNotReachAnother(): void
    {
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $other = $this->createJournal();
        $this->settings()->set($other->getId(), 'active', true);
        $stranger = $this->signIn(Role::ROLE_ID_MANAGER, $other);

        // In their own journal, the other journal's things do not exist
        $this->json($this->call($stranger, 'GET', "records/{$record->getKey()}", journal: $other), 404);
        $this->json($this->call($stranger, 'POST', "records/{$record->getKey()}/reserve", journal: $other), 404);
        $this->json($this->call($stranger, 'GET', "submissions/{$submission->getId()}", journal: $other), 404);
        $this->json($this->call($stranger, 'PUT', "policies/section/{$this->sectionId}", ['route' => 'none'], $other), 400);
        $this->json($this->call($stranger, 'PUT', "policies/journal/{$this->journal->getId()}", ['route' => 'none'], $other), 400);
        $this->assertSame([], $this->json($this->call($stranger, 'GET', 'records', journal: $other))['items']);
        $plan = $this->json($this->call($stranger, 'POST', 'history/plan', ['ids' => [$submission->getId()]], $other));
        $this->assertStringNotContainsString('reliability', json_encode($plan));

        // And in the other journal, they have no rights
        foreach (['records', 'connections', "submissions/{$submission->getId()}", 'audit'] as $path) {
            $this->assertSame(403, $this->call($stranger, 'GET', $path)->getStatusCode(), $path);
        }
    }

    public function testSeveralPoliciesAreSavedTogetherOrNotAtAll(): void
    {
        $manager = $this->signIn(Role::ROLE_ID_MANAGER);
        $journal = ['scope' => 'journal', 'scopeId' => $this->journal->getId(), 'route' => 'crossref', 'mode' => 'inherit', 'communities' => []];
        $section = ['scope' => 'section', 'scopeId' => $this->sectionId, 'route' => 'zenodo', 'mode' => 'manual', 'communities' => ['psg-group']];
        $save = fn (array ...$policies) => $this->call($manager, 'PUT', 'policies', ['policies' => $policies]);
        $before = $this->json($this->call($manager, 'GET', 'policies'));

        // The first is fine and is not saved either, because the second is refused
        $this->json($save($journal, ['route' => 'elsewhere'] + $section), 400);
        $this->json($save($journal, ['communities' => ['not a name']] + $section), 400);
        $this->json($save($journal, ['scopeId' => 999999] + $section), 400);
        $this->json($save($journal, ['scope' => 'group', 'scopeId' => 0] + $section), 403);
        $this->json($save($journal, ['scope' => 'article', 'scopeId' => $this->createArticle()->getId(), 'reason' => 'x'] + $section), 400);
        $this->json($this->call($manager, 'PUT', 'policies', ['policies' => ['journal']]), 400);
        $this->assertSame($before, $this->json($this->call($manager, 'GET', 'policies')));

        $after = $this->json($save($journal, $section));
        $this->assertSame('crossref', $after['journal']['route']);
        $saved = collect($after['sections'])->firstWhere('id', $this->sectionId);
        $this->assertSame(['zenodo', 'manual', ['psg-group']], [$saved['route'], $saved['mode'], $saved['communities']]);
        $this->assertSame(['route' => 'zenodo', 'source' => 'section'], $saved['effective']);
    }

    public function testDatePolicyRoundTripAndValidation(): void
    {
        $manager = $this->signIn(Role::ROLE_ID_MANAGER);
        $section = ['scope' => 'section', 'scopeId' => $this->sectionId, 'route' => 'zenodo', 'mode' => 'manual', 'communities' => []];
        $transition = ['effectiveFrom' => '2027-01-01', 'priorRoute' => 'crossref'];
        $save = fn (array ...$policies) => $this->call($manager, 'PUT', 'policies', ['policies' => $policies]);
        $get = fn () => $this->json($this->call($manager, 'GET', 'policies'));
        $saved = fn (array $data) => collect($data['sections'])->firstWhere('id', $this->sectionId);
        $before = $get();
        foreach ([
            ['effectiveFrom' => '2027-02-30'],
            ['effectiveFrom' => []],
            ['effectiveFrom' => 20270101],
            ['priorRoute' => 'unknown'],
            ['priorRoute' => null],
        ] as $invalid) {
            $this->json($save($invalid + $transition + $section), 400);
            $this->assertSame($before, $get());
        }
        // The UI sends a blank date even when saving an ordinary policy without a transition.
        $this->json($save(['effectiveFrom' => '', 'priorRoute' => 'crossref'] + $section));
        $this->assertSame('', $saved($get())['effectiveFrom']);
        $this->json($save($transition + $section));
        $this->assertSame('2027-01-01', $saved($get())['effectiveFrom']);
        $this->assertSame('crossref', $saved($get())['priorRoute']);
        // The separate date page updates only the transition, never channel, mode or communities.
        $this->json($save(['mode' => 'assisted', 'communities' => ['psg-group']] + $section));
        $dateOnly = ['scope' => 'section', 'scopeId' => $this->sectionId, 'dateOnly' => true];
        $this->json($save(['effectiveFrom' => '2027-01-02', 'priorRoute' => 'crossref'] + $dateOnly));
        $dateSaved = $saved($get());
        $this->assertSame(['zenodo', 'assisted', ['psg-group'], '2027-01-02'], [$dateSaved['route'], $dateSaved['mode'], $dateSaved['communities'], $dateSaved['effectiveFrom']]);
        $this->json($save($transition + $dateOnly + ['route' => 'none']), 400);
        $this->assertSame($dateSaved, $saved($get()));
        $this->json($save($transition + $dateOnly));
        // Legacy API requests cannot silently remove a date gate.
        $this->json($save(['mode' => 'assisted'] + $section));
        $this->assertSame('2027-01-01', $saved($get())['effectiveFrom']);
        $this->json($save(['effectiveFrom' => ''] + $section));
        $this->assertSame('', $saved($get())['effectiveFrom']);
        // An explicit JSON null and an empty string are equivalent after HTTP middleware.
        $this->json($save($transition + $section));
        $this->json($this->call($manager, 'PUT', "policies/section/{$this->sectionId}", ['effectiveFrom' => null] + $section));
        $this->assertSame('', $saved($get())['effectiveFrom']);
    }

    public function testAuditorsSeeEverythingAndChangeNothing(): void
    {
        $group = UserGroup::withContextIds([$this->journal->getId()])->withRoleIds([Role::ROLE_ID_ASSISTANT])->first();
        $manager = $this->signIn(Role::ROLE_ID_MANAGER);
        $this->json($this->call($manager, 'PUT', 'settings', ['auditorUserGroupIds' => [$group->id]]));

        $auditor = $this->signIn(null, userGroupId: $group->id);
        foreach (['dashboard', 'records', 'connections', 'audit', 'history', 'settings', 'jobs', 'tasks', 'notices', 'policies'] as $path) {
            $this->json($this->call($auditor, 'GET', $path));
        }
        $this->assertFalse($this->json($this->call($auditor, 'GET', 'settings'))['can']['manage']);
        foreach ([
            ['PUT', 'settings'], ['PUT', 'connections/sandbox'], ['DELETE', 'connections/sandbox'], ['POST', 'connections/sandbox/test'],
            ['PUT', 'policies'], ['PUT', "policies/journal/{$this->journal->getId()}"], ['POST', 'history/run'], ['POST', 'history/import'], ['POST', 'jobs/retryFailed'],
            ['POST', 'notices'], ['POST', 'tasks/close'], ['POST', 'records/update'], ['POST', 'production/accept'], ['POST', 'production/unlock'], ['PUT', 'posiKey'],
        ] as [$method, $path]) {
            $this->assertSame(403, $this->call($auditor, $method, $path)->getStatusCode(), "{$method} {$path}");
        }
        $this->assertStringContainsString('psg-zenodo-admin', (string) $auditor[0]->get($this->page('psgZenodo'))->getBody());
    }

    public function testChangesNeedTheTokenAgainstForgedRequests(): void
    {
        $manager = $this->signIn(Role::ROLE_ID_MANAGER);
        $answer = $this->call($manager, 'PUT', 'settings', ['autoPublish' => true], sendCsrf: false);
        $this->assertSame(403, $answer->getStatusCode());
        $this->assertFalse($this->json($this->call($manager, 'GET', 'settings'))['settings']['autoPublish']);
        $this->assertTrue($this->json($this->call($manager, 'PUT', 'settings', ['autoPublish' => true]))['settings']['autoPublish']);
    }

    public function testSectionEditorsReserveForTheirOwnArticlesOnly(): void
    {
        $this->routeToZenodo();
        $own = $this->createArticle();
        $foreign = $this->createArticle();
        $editor = $this->signIn(Role::ROLE_ID_SUB_EDITOR);
        $group = UserGroup::withContextIds([$this->journal->getId()])->withRoleIds([Role::ROLE_ID_SUB_EDITOR])->first();
        StageAssignment::create(['submissionId' => $own->getId(), 'userGroupId' => $group->id, 'userId' => $editor[2], 'dateAssigned' => now(), 'recommendOnly' => 0, 'canChangeMetadata' => 1]);

        $seen = $this->json($this->call($editor, 'GET', "submissions/{$own->getId()}"));
        $this->assertSame(['reserve'], $seen['actions']);
        $this->assertFalse($seen['can']['manage']);
        $this->json($this->call($editor, 'POST', "submissions/{$own->getId()}/reserve"));
        $this->json($this->call($editor, 'POST', "submissions/{$own->getId()}/publish", ['confirm' => true]), 403);
        $this->json($this->call($editor, 'POST', "submissions/{$own->getId()}/cancel", ['confirm' => true]), 403);
        $this->json($this->call($editor, 'PUT', "policies/article/{$own->getId()}", ['route' => 'none', 'reason' => 'x']), 403);
        $this->json($this->call($editor, 'GET', "submissions/{$foreign->getId()}"), 403);
        $this->json($this->call($editor, 'POST', "submissions/{$foreign->getId()}/reserve"), 403);
    }

    //
    // Secrets
    //

    public function testTheTokenIsNeverShown(): void
    {
        $manager = $this->signIn(Role::ROLE_ID_MANAGER);
        $token = str_repeat('Zx9', 20);
        $this->json($this->call($manager, 'PUT', 'connections/sandbox', ['token' => $token]));
        $this->json($this->call($manager, 'PUT', 'connections/production', ['token' => $token]));
        $this->json($this->call($manager, 'PUT', 'connections/sandbox', ['token' => $token, 'group' => true]), 403);
        $this->json($this->call($manager, 'PUT', 'connections/elsewhere', ['token' => $token]), 404);
        $test = $this->json($this->call($manager, 'POST', 'connections/sandbox/test'));
        $this->assertSame('invalid', $test['status']);
        foreach (['connections', 'dashboard', 'settings', 'audit', 'audit/export', 'diagnostics', 'jobs', 'history/export'] as $path) {
            $this->assertStringNotContainsString($token, (string) $this->call($manager, 'GET', $path)->getBody(), $path);
        }
        $this->assertStringNotContainsString($token, (string) $manager[0]->get($this->page('psgZenodo'))->getBody());
        $stored = json_encode(DB::table('psg_zenodo_connections')->get()) . json_encode(DB::table('psg_zenodo_audit')->get()) . json_encode(DB::table('plugin_settings')->get());
        $this->assertStringNotContainsString($token, $stored, 'The database has the token encrypted');
    }

    public function testNobodyCanChangeTheServerOrTheEnvironmentWithSettings(): void
    {
        $manager = $this->signIn(Role::ROLE_ID_MANAGER);
        $saved = $this->json($this->call($manager, 'PUT', 'settings', [
            'environment' => 'production', 'apiBase' => 'https://evil.example/', 'sandbox_api_base' => 'https://evil.example/', 'posiKeyHash' => 'x', 'maxAttempts' => 5,
        ]));
        $this->assertSame('sandbox', $saved['environment']);
        $this->assertSame(5, $saved['settings']['maxAttempts']);
        $this->assertFalse($saved['hasPosiKey']);
        $this->json($this->call($manager, 'PUT', 'settings', ['maxAttempts' => 5000]), 400);
        $this->json($this->call($manager, 'PUT', 'settings', ['auditorUserGroupIds' => [1]]), 400);
        // Mails go only to those who can do something in this journal
        $this->assertContains($manager[2], array_column($saved['people'], 'id'));
        $this->assertSame([$manager[2]], $this->json($this->call($manager, 'PUT', 'settings', ['reminderUserIds' => [$manager[2]]]))['settings']['reminderUserIds']);
        $stranger = $this->signIn(Role::ROLE_ID_MANAGER, $this->createJournal());
        $this->json($this->call($manager, 'PUT', 'settings', ['reminderUserIds' => [$stranger[2]]]), 400);
    }

    //
    // Production
    //

    public function testProductionStaysClosedUntilTheSandboxWasAccepted(): void
    {
        $manager = $this->signIn(Role::ROLE_ID_MANAGER);
        $gate = $this->json($this->call($manager, 'GET', 'production'));
        $this->assertFalse($gate['isOpen']);
        $this->json($this->call($manager, 'POST', 'production/unlock', ['confirm' => $this->journal->getPath()]), 403);
        $administrator = $this->signInAs('admin', 'admin');
        $this->json($this->call($administrator, 'POST', 'production/unlock'), 400);
        $this->json($this->call($administrator, 'POST', 'production/unlock', ['confirm' => $this->journal->getPath()]), 409);
        $this->assertSame('sandbox', $this->json($this->call($administrator, 'GET', 'production'))['environment']);
    }

    //
    // The whole way
    //

    public function testUncertainDraftCancellationNeedsSpecificCurrentConfirmation(): void
    {
        $manager = $this->signIn(Role::ROLE_ID_MANAGER);
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $record = $this->record($submission);
        $record->fill([
            'create_marker' => 'urn:psg-ojs:http-test:pub-' . $record->publication_id,
            'create_attempted_at' => now()->subMinutes(6),
            'workflow_status' => 'manual_review_required',
        ])->save();
        $path = "records/{$record->getKey()}";
        $state = $this->json($this->call($manager, 'GET', $path));
        $this->assertNotEmpty($state['uncertainDraftAt']);
        $this->json($this->call($manager, 'POST', "{$path}/cancel", ['confirm' => true]), 409);
        $this->json($this->call($manager, 'POST', "{$path}/cancel", ['confirm' => true, 'confirmedMissingDraftAt' => 'stale']), 409);
        $this->assertSame(0, SyncJob::where('record_id', $record->getKey())->count());
        $this->json($this->call($manager, 'POST', "{$path}/cancel", ['confirm' => true, 'confirmedMissingDraftAt' => $state['uncertainDraftAt']]));
        $this->work();
        $state = $this->json($this->call($manager, 'GET', $path));
        $this->assertSame('cancelled', $state['status'], json_encode($state));
        $this->assertNull($state['uncertainDraftAt']);
    }

    public function testAnArticleFromReservationToTheReadersPage(): void
    {
        $manager = $this->signIn(Role::ROLE_ID_MANAGER);
        $this->assertSame('ok', $this->json($this->call($manager, 'POST', 'connections/sandbox/test'))['status']);
        $policies = $this->json($this->call($manager, 'PUT', "policies/section/{$this->sectionId}", ['route' => 'zenodo', 'mode' => 'assisted', 'communities' => ['psg-group']]));
        $this->assertSame('zenodo', collect($policies['sections'])->firstWhere('id', $this->sectionId)['effective']['route']);

        $submission = $this->createArticle();
        $path = "submissions/{$submission->getId()}";
        $this->assertSame(['reserve'], $this->json($this->call($manager, 'GET', $path))['actions']);
        $this->json($this->call($manager, 'POST', "{$path}/reserve"));
        // Twice, as a person with a slow connection would
        $second = $this->call($manager, 'POST', "{$path}/reserve")->getStatusCode();
        $this->assertContains($second, [200, 409], 'The second click does nothing, or is refused when the first is already done');
        $this->work();
        $state = $this->json($this->call($manager, 'GET', $path));
        $doi = $state['record']['doi'];
        $this->assertStringStartsWith('10.5072/zenodo.', $doi);
        $this->assertSame('assigned', $state['record']['doiStatus']);
        $this->assertSame($doi, $this->article($submission)->getDoi());
        $this->assertSame(1, SyncJob::where('context_id', $this->journal->getId())->count(), 'Two clicks are one job');

        $this->addGalley($submission, $this->pdf($doi));
        $submission = $this->publishInOjs($submission);
        $this->work();
        $this->json($this->call($manager, 'POST', "{$path}/prepare"));
        $this->work();
        $state = $this->json($this->call($manager, 'GET', $path));
        $this->assertContains('publish', $state['actions'], json_encode($state));
        $this->json($this->call($manager, 'POST', "{$path}/publish"), 409);
        // The person confirmed what they saw. Another record, or none, is something else.
        $this->json($this->call($manager, 'POST', "{$path}/publish", ['confirm' => true]), 409);
        $this->json($this->call($manager, 'POST', "{$path}/publish", ['confirm' => true, 'recordId' => $state['record']['id'] + 1]), 409);
        $this->json($this->call($manager, 'POST', "{$path}/cancel", ['confirm' => true]), 409);
        $this->json($this->call($manager, 'POST', "{$path}/publish", ['confirm' => true, 'recordId' => $state['record']['id']]));
        $this->work();
        $state = $this->json($this->call($manager, 'GET', $path));
        $this->assertSame('published', $state['record']['recordStatus'], json_encode($state));

        $record = $this->json($this->call($manager, 'GET', "records/{$state['record']['id']}"));
        $this->assertCount(1, $record['files']);
        $this->assertSame('verified', $record['fileStatus']);
        $this->assertNotEmpty($record['communities']);

        // Lists, exports and the readers' page
        $this->assertSame(1, $this->json($this->call($manager, 'GET', 'dashboard'))['counts']['published']);
        $history = $this->json($this->call($manager, 'GET', 'history'));
        $this->assertSame(1, $history['total']);
        $this->assertSame('zenodo_sandbox', $history['items'][0]['provider']);
        $csv = (string) $this->call($manager, 'GET', 'history/export')->getBody();
        $this->assertStringContainsString($doi, $csv);
        $readers = (string) $this->browser()->get($this->page("article/view/{$submission->getId()}"))->getBody();
        $this->assertStringContainsString("https://doi.org/{$doi}", $readers);

        // What an update would change is shown first
        $preview = fn () => $this->json($this->call($manager, 'GET', "records/{$state['record']['id']}/preview"));
        $this->assertFalse($preview()['hasChanges'], json_encode($preview()['fields']));
        Repo::publication()->edit($this->article($submission), ['title' => ['en' => 'A better title']]);
        $changed = array_values(array_filter($preview()['fields'], fn (array $field) => $field['isChanged']));
        $this->assertSame(['title'], array_column($changed, 'name'));
        $this->assertSame(['A better title'], $changed[0]['next']);
        $this->json($this->call($manager, 'POST', 'records/update', ['ids' => [$state['record']['id']]]), 409);
        $batch = $this->json($this->call($manager, 'POST', 'records/update', ['ids' => [$state['record']['id'], 999999], 'confirm' => true]));
        $this->assertSame([1, 1], [$batch['queued'], $batch['skipped']]);
        $this->work();
        $this->assertFalse($preview()['hasChanges']);

        // A retraction stays visible in OJS and marks the record
        $this->json($this->call($manager, 'POST', 'notices', ['submissionId' => $submission->getId(), 'type' => 'retraction_notice', 'effectiveAt' => '2026-03-01']), 400);
        $this->json($this->call($manager, 'POST', 'notices', ['submissionId' => $submission->getId(), 'type' => 'retraction_notice', 'effectiveAt' => '2026-03-01', 'statement' => 'The data were <b>wrong</b>.']));
        $state = $this->json($this->call($manager, 'GET', $path));
        $this->assertSame('synchronization_required', $state['record']['status']);
        $tasks = $this->json($this->call($manager, 'GET', 'tasks'));
        $this->assertSame(1, $tasks['total']);
        $stranger = $this->signIn(Role::ROLE_ID_MANAGER, $other = $this->createJournal());
        $this->json($this->call($stranger, 'POST', 'tasks/close', ['ids' => [$tasks['items'][0]['id']]], $other), 404);
        $this->assertSame(['closed' => 1], $this->json($this->call($manager, 'POST', 'tasks/close', ['ids' => [$tasks['items'][0]['id']]])));
        $this->json($this->call($manager, 'POST', 'tasks/close', ['ids' => [$tasks['items'][0]['id']]]), 404);
        $readers = (string) $this->browser()->get($this->page("article/view/{$submission->getId()}"))->getBody();
        $this->assertStringContainsString('RETRACTED', $readers);
        $this->assertStringNotContainsString('<b>wrong</b>', $readers);

        $actions = array_column($this->json($this->call($manager, 'GET', 'audit'))['items'], 'action');
        foreach (['connection.test', 'policy.save', 'record.reserve', 'record.publish'] as $action) {
            $this->assertContains($action, $actions);
        }
    }

    /** OJS calls the published version the current one while the next is being prepared */
    public function testTheNextVersionGetsItsOwnDoiBeforeItIsPublished(): void
    {
        $manager = $this->signIn(Role::ROLE_ID_MANAGER);
        $context = app()->get('context')->edit($this->journal, [\PKP\context\Context::SETTING_DOI_VERSIONING => true], \APP\core\Application::get()->getRequest());
        $this->journal = $context;
        $this->routeToZenodo();
        $submission = $this->createArticle();
        $path = "submissions/{$submission->getId()}";
        $this->json($this->call($manager, 'POST', "{$path}/reserve"));
        $this->work();
        $submission = $this->publishInOjs($submission);
        $first = $this->json($this->call($manager, 'GET', $path));
        $this->assertNotNull($first['record']['doi']);

        $this->requestInJournal();
        $next = Repo::publication()->version($this->article($submission));
        $this->assertSame($first['publicationId'], $this->json($this->call($manager, 'GET', $path))['publicationId']);
        $shown = $this->json($this->call($manager, 'GET', "{$path}?publicationId={$next}"));
        $this->assertSame([$next, null, ['reserve']], [$shown['publicationId'], $shown['record'], $shown['actions']]);
        $shown = $this->json($this->call($manager, 'POST', "{$path}/reserve", ['publicationId' => $next, 'recordId' => null]));
        $this->assertSame($next, $shown['publicationId']);
        $this->work();
        $doi = Repo::publication()->get($next)->getDoi();
        $this->assertStringStartsWith('10.5072/zenodo.', (string) $doi);
        $this->assertNotSame($first['record']['doi'], $doi);

        $other = $this->createArticle();
        $this->json($this->call($manager, 'GET', "{$path}?publicationId={$other->getCurrentPublication()->getId()}"), 404);
    }

    public function testMatchingOlderArticlesWithTheirRecords(): void
    {
        $manager = $this->signIn(Role::ROLE_ID_MANAGER);
        $submission = $this->publishInOjs($this->createArticle());
        $plan = $this->json($this->call($manager, 'POST', 'history/plan', ['ids' => [$submission->getId()]]))['items'];
        $this->assertCount(1, $plan);
        $this->json($this->call($manager, 'POST', 'history/plan', ['ids' => []]), 400);
        $this->json($this->call($manager, 'POST', 'history/run', ['ids' => [$submission->getId()], 'publish' => true]), 409);
        $this->assertSame(0, DepositRecord::where('context_id', $this->journal->getId())->count(), 'A preview changes nothing');

        $items = $this->json($this->call($manager, 'POST', 'history/import', ['csv' => "submission_id,zenodo_record_id\n{$submission->getId()},123\n999999,5\n"]))['items'];
        $this->assertSame('unknownArticle', $items[1]['result']);
        $this->json($this->call($manager, 'POST', 'history/import', ['csv' => "a,b\n1,2\n"]), 400);
        $this->json($this->call($manager, 'POST', 'history/import', ['csv' => "submission_id,zenodo_record_id\n1,../../x\n"]), 400);
    }

    public function testOnlyAdministratorsSeeAllJournals(): void
    {
        $other = $this->createJournal();
        $this->json($this->call($this->signIn(Role::ROLE_ID_MANAGER), 'GET', 'group'), 403);
        $group = $this->json($this->call($this->signInAs('admin', 'admin'), 'GET', 'group'));
        $journals = array_column($group['journals'], null, 'id');
        $this->assertArrayHasKey($other->getId(), $journals);
        $this->assertTrue($journals[$this->journal->getId()]['active']);
        $this->assertMatchesRegularExpression("#/{$other->getPath()}/(en/)?psgZenodo$#", $journals[$other->getId()]['url']);
        $this->assertSame(0, $journals[$this->journal->getId()]['counts']['published']);
    }

    public function testThePosiFeedIsOffUntilItIsTurnedOnAndCanHaveAKey(): void
    {
        $manager = $this->signIn(Role::ROLE_ID_MANAGER);
        $this->publishInOjs($this->createArticle());
        $feed = $this->page('api/v1/psgZenodoPosi');
        $this->assertSame(404, $this->browser()->get($feed)->getStatusCode());
        $this->json($this->call($manager, 'PUT', 'settings', ['posiEnabled' => true]));
        $items = $this->json($this->browser()->get($feed));
        $this->assertSame(1, $items['total']);
        $this->assertNull($items['items'][0]['repository_provider']);
        $key = $this->json($this->call($manager, 'PUT', 'posiKey'))['key'];
        $this->assertSame(404, $this->browser()->get($feed)->getStatusCode());
        $this->assertSame(200, $this->browser()->get($feed, ['headers' => ['X-Posi-Key' => $key]])->getStatusCode());
        $this->assertSame(0, $this->json($this->browser()->get("{$feed}?changedSince=2099-01-01", ['headers' => ['X-Posi-Key' => $key]]))['total']);
        $this->assertSame(Environment::Sandbox, $this->settings()->environment($this->journal->getId()));
    }
}
