<?php

/**
 * @file plugins/generic/psgZenodo/api/v1/PsgZenodoController.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The API behind the plugin's pages. Every route checks the person's rights in the journal, and every id is looked up within the journal.
 */

namespace APP\plugins\generic\psgZenodo\api\v1;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\api\ApiException;
use APP\plugins\generic\psgZenodo\classes\api\ClientFactory;
use APP\plugins\generic\psgZenodo\classes\audit\AuditLogger;
use APP\plugins\generic\psgZenodo\classes\community\CommunityService;
use APP\plugins\generic\psgZenodo\classes\core\Diagnostics;
use APP\plugins\generic\psgZenodo\classes\core\JournalCounts;
use APP\plugins\generic\psgZenodo\classes\core\Presenter;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\plugins\generic\psgZenodo\classes\doi\DoiResolver;
use APP\plugins\generic\psgZenodo\classes\doi\PolicyRepository;
use APP\plugins\generic\psgZenodo\classes\doi\PolicyScope;
use APP\plugins\generic\psgZenodo\classes\doi\RoutingEngine;
use APP\plugins\generic\psgZenodo\classes\doi\SubmissionDatePolicy;
use APP\plugins\generic\psgZenodo\classes\history\CsvFile;
use APP\plugins\generic\psgZenodo\classes\history\HistoryCenter;
use APP\plugins\generic\psgZenodo\classes\history\HistoryPlan;
use APP\plugins\generic\psgZenodo\classes\history\HistoryQuery;
use APP\plugins\generic\psgZenodo\classes\lifecycle\ManualTasks;
use APP\plugins\generic\psgZenodo\classes\lifecycle\NoticeService;
use APP\plugins\generic\psgZenodo\classes\lifecycle\Reminders;
use APP\plugins\generic\psgZenodo\classes\models\AuditEntry;
use APP\plugins\generic\psgZenodo\classes\models\Connection;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\ManualTask;
use APP\plugins\generic\psgZenodo\classes\models\Notice;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\queue\SyncQueue;
use APP\plugins\generic\psgZenodo\classes\security\ConnectionTester;
use APP\plugins\generic\psgZenodo\classes\security\Permissions;
use APP\plugins\generic\psgZenodo\classes\security\ProductionGate;
use APP\plugins\generic\psgZenodo\classes\security\TokenVault;
use APP\plugins\generic\psgZenodo\classes\state\AutomationMode;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\JobStatus;
use APP\plugins\generic\psgZenodo\classes\state\NoticeType;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use APP\plugins\generic\psgZenodo\classes\sync\NeedsReview;
use APP\plugins\generic\psgZenodo\classes\sync\RecordPreview;
use APP\plugins\generic\psgZenodo\classes\sync\RecordStore;
use APP\plugins\generic\psgZenodo\classes\sync\RetryLater;
use APP\publication\Publication;
use APP\submission\Submission;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use PKP\context\Context;
use PKP\core\PKPBaseController;
use PKP\core\PKPRequest;
use PKP\security\authorization\ContextRequiredPolicy;
use PKP\security\authorization\UserRequiredPolicy;
use PKP\user\User;
use PKP\userGroup\UserGroup;
use Throwable;

class PsgZenodoController extends PKPBaseController
{
    private const PAGE_SIZE = 50;

    /** Each of them is looked up on Zenodo before it is updated */
    private const MAX_UPDATES = 50;

    /** Settings that a manager can change here. The environment is changed by the production check only. */
    private const EDITABLE = [
        'active', 'autoReserve', 'reserveAt', 'autoPublish', 'autoRetry', 'maxAttempts', 'blockPublishWithoutDoi',
        'includeSupplementary', 'includeJats', 'requireDoiCheck', 'showNotices', 'auditorUserGroupIds', 'reminderUserIds', 'posiEnabled',
    ];

    public function getHandlerPath(): string
    {
        return 'psgZenodo';
    }

    public function getRouteGroupMiddleware(): array
    {
        // Rights depend on the article and on the journal's auditors, so each route checks them itself
        return ['has.user', 'has.context'];
    }

    public function getGroupRoutes(): void
    {
        $read = fn (callable $action) => fn (Request $request) => $this->respond($request, 'mayRead', $action);
        $manage = fn (callable $action) => fn (Request $request) => $this->respond($request, 'mayManage', $action);
        $administer = fn (callable $action) => fn (Request $request) => $this->respond($request, 'isAdministrator', $action);
        $own = fn (callable $action) => fn (Request $request) => $this->respond($request, null, $action);

        Route::get('dashboard', $read($this->dashboard(...)));
        Route::get('group', $administer($this->getGroup(...)));
        Route::get('diagnostics', $read($this->diagnostics(...)));
        Route::get('settings', $read($this->getSettings(...)));
        Route::put('settings', $manage($this->saveSettings(...)));
        Route::put('posiKey', $manage($this->savePosiKey(...)));

        Route::get('connections', $read($this->getConnections(...)));
        Route::put('connections/{environment}', $manage($this->saveToken(...)));
        Route::delete('connections/{environment}', $manage($this->removeToken(...)));
        Route::post('connections/{environment}/test', $manage($this->testConnection(...)));
        Route::get('communities/{community}', $manage($this->findCommunity(...)));

        Route::get('production', $read($this->getProduction(...)));
        Route::post('production/accept', $manage($this->acceptSandbox(...)));
        Route::post('production/unlock', $administer($this->unlockProduction(...)));
        Route::post('production/lock', $manage($this->lockProduction(...)));

        Route::get('policies', $read($this->getPolicies(...)));
        Route::put('policies', $manage($this->savePolicies(...)));
        Route::put('policies/{scope}/{scopeId}', $manage($this->savePolicy(...)))->whereNumber('scopeId');

        Route::get('records', $read($this->getRecords(...)));
        Route::post('records/update', $manage($this->updateRecords(...)));
        Route::get('records/{recordId}', $read($this->getRecord(...)))->whereNumber('recordId');
        Route::get('records/{recordId}/preview', $read($this->previewRecord(...)))->whereNumber('recordId');
        Route::post('records/{recordId}/{action}', $manage($this->actOnRecord(...)))->whereNumber('recordId');
        Route::post('records/{recordId}/communities/{communityId}/resubmit', $manage($this->resubmitCommunity(...)))
            ->whereNumber('recordId')->whereNumber('communityId');

        Route::get('submissions/{submissionId}', $own($this->getSubmission(...)))->whereNumber('submissionId');
        Route::post('submissions/{submissionId}/{action}', $own($this->actOnSubmission(...)))->whereNumber('submissionId');

        Route::get('history', $read($this->searchHistory(...)));
        Route::post('history/plan', $manage($this->planHistory(...)));
        Route::get('history/{submissionId}/preview', $manage($this->previewArticle(...)))->whereNumber('submissionId');
        Route::post('history/run', $manage($this->runHistory(...)));
        Route::post('history/checkDois', $manage($this->checkDois(...)));
        Route::get('history/export', $read($this->exportHistory(...)));
        Route::post('history/import', $manage($this->importHistory(...)));

        Route::get('jobs', $read($this->getJobs(...)));
        Route::post('jobs/retryFailed', $manage($this->retryFailedJobs(...)));
        Route::post('jobs/{jobId}/retry', $manage($this->retryJob(...)))->whereNumber('jobId');
        Route::post('jobs/{jobId}/cancel', $manage($this->cancelJob(...)))->whereNumber('jobId');

        Route::get('notices', $read($this->getNotices(...)));
        Route::post('notices', $manage($this->addNotice(...)));
        Route::post('notices/{noticeId}/withdraw', $manage($this->withdrawNotice(...)))->whereNumber('noticeId');

        Route::get('tasks', $read($this->getTasks(...)));
        Route::post('tasks/close', $manage($this->closeTasks(...)));

        Route::get('audit', $read($this->getAudit(...)));
        Route::get('audit/export', $read($this->exportAudit(...)));
    }

    public function authorize(PKPRequest $request, array &$args, array $roleAssignments): bool
    {
        $this->addPolicy(new ContextRequiredPolicy($request));
        $this->addPolicy(new UserRequiredPolicy($request));
        return parent::authorize($request, $args, $roleAssignments);
    }

    //
    // Overview
    //

    private function dashboard(Request $request): array
    {
        $connection = $this->describeConnection($this->environment());
        return [
            'environment' => $this->environment()->value,
            'active' => $this->settings()->isActive($this->contextId()),
            'counts' => app(JournalCounts::class)->of($this->contextId(), $this->environment()),
            'setup' => $this->setup($connection),
            'connection' => $connection,
            'tasks' => $this->tasks('open')->limit(10)->get()->map($this->presenter()->task(...))->all(),
            'problems' => $this->records()
                ->whereIn('workflow_status', ['failed', 'manual_review_required'])
                ->orderByDesc('updated_at')
                ->limit(10)
                ->get()
                ->map($this->presenter()->record(...))
                ->all(),
        ];
    }

    /**
     * All journals of the installation, for its administrators.
     */
    private function getGroup(Request $request): array
    {
        $names = [];
        $journals = [];
        foreach (Application::getContextDAO()->getAll(true)->toIterator() as $journal) { /** @var Context $journal */
            $environment = $this->settings()->environment($journal->getId());
            $names[$journal->getId()] = $journal->getLocalizedName();
            $journals[] = [
                'id' => $journal->getId(),
                'name' => $journal->getLocalizedName(),
                'url' => $this->pageUrl($journal),
                'active' => $this->settings()->isActive($journal->getId()),
                'environment' => $environment->value,
                'connection' => $this->describeConnection($environment, $journal->getId())['status'],
                'counts' => app(JournalCounts::class)->of($journal->getId(), $environment),
            ];
        }
        return [
            'journals' => $journals,
            'tasks' => ManualTask::where('status', 'open')->whereIn('context_id', array_keys($names))->orderByDesc('task_id')->limit(20)->get()
                ->map(fn (ManualTask $task) => ['journalId' => $task->context_id, 'journal' => $names[$task->context_id]] + $this->presenter()->task($task))
                ->all(),
        ];
    }

    private function pageUrl(Context $journal): string
    {
        return $this->getRequest()->getDispatcher()->url($this->getRequest(), Application::ROUTE_PAGE, $journal->getPath(), 'psgZenodo');
    }

    /**
     * What is left to do before a journal that tries the plugin in the sandbox has seen all of it, in order.
     */
    private function setup(array $connection): ?array
    {
        if ($this->environment() !== Environment::Sandbox) {
            return null;
        }
        $conditions = app(ProductionGate::class)->conditions($this->contextId());
        $steps = [
            'active' => ['settings', $this->settings()->isActive($this->contextId())],
            'connection' => ['connections', $connection['status'] === 'ok'],
            'policies' => ['routing', $conditions['policies']],
            'sandboxRun' => ['records', $conditions['sandboxRun']],
            'sandboxAccepted' => ['connections', $conditions['sandboxAccepted']],
        ];
        return array_map(
            fn (string $name) => ['name' => $name, 'page' => $steps[$name][0], 'isDone' => $steps[$name][1]],
            array_keys($steps)
        );
    }

    private function diagnostics(Request $request): array
    {
        return ['checks' => app(Diagnostics::class)->run($this->contextId())];
    }

    //
    // Settings
    //

    private function getSettings(Request $request): array
    {
        $all = $this->settings()->all($this->contextId());
        $user = $this->user();
        return [
            'settings' => array_intersect_key($all, array_flip(self::EDITABLE)),
            'environment' => $this->environment()->value,
            'hasPosiKey' => (bool) $all['posiKeyHash'],
            'posiUrl' => $this->getRequest()->getDispatcher()->url($this->getRequest(), Application::ROUTE_API, $this->context()->getPath(), 'psgZenodoPosi'),
            'userGroups' => UserGroup::withContextIds([$this->contextId()])->get()->map(fn (UserGroup $group) => [
                'id' => $group->id,
                'name' => $group->getLocalizedData('name'),
            ])->values()->all(),
            'people' => $this->permissions()->mayManage($user, $this->contextId())
                ? array_map(fn (User $person) => ['id' => $person->getId(), 'name' => $person->getFullName(), 'email' => $person->getEmail()], app(Reminders::class)->candidates($this->context()))
                : [],
            'can' => [
                'manage' => $this->permissions()->mayManage($user, $this->contextId()),
                'administer' => $this->permissions()->isAdministrator($user),
            ],
        ];
    }

    private function saveSettings(Request $request): array
    {
        $changes = [];
        foreach ($request->only(self::EDITABLE) as $name => $value) {
            [$type] = Settings::JOURNAL_DEFAULTS[$name];
            $value = match ($type) {
                'bool' => filter_var($value, FILTER_VALIDATE_BOOL),
                'int' => filter_var($value, FILTER_VALIDATE_INT),
                'object' => array_values(array_map(intval(...), (array) $value)),
                default => (string) $value,
            };
            $isValid = match ($name) {
                'maxAttempts' => is_int($value) && $value >= 1 && $value <= 20,
                'reserveAt' => in_array($value, ['accept', 'production'], true),
                'auditorUserGroupIds' => UserGroup::withContextIds([$this->contextId()])->whereIn('user_group_id', $value)->count() === count($value),
                'reminderUserIds' => !array_diff($value, array_map(fn (User $person) => $person->getId(), app(Reminders::class)->candidates($this->context()))),
                default => true,
            };
            if (!$isValid) {
                $this->refuse('invalidValue', 400, ['name' => $name]);
            }
            $changes[$name] = $value;
        }
        foreach ($changes as $name => $value) {
            $this->settings()->set($this->contextId(), $name, $value);
        }
        $this->audit('settings.save', 'journal', $this->contextId(), $changes);
        return $this->getSettings($request);
    }

    /**
     * Set or remove the key that POSI has to send. It is shown once, when it is made.
     */
    private function savePosiKey(Request $request): array
    {
        $key = $request->boolean('remove') ? null : bin2hex(random_bytes(24));
        $this->settings()->set($this->contextId(), 'posiKeyHash', $key ? hash('sha256', $key) : null);
        $this->audit($key ? 'posi.newKey' : 'posi.removeKey', 'journal', $this->contextId());
        return ['key' => $key];
    }

    //
    // Connections
    //

    private function getConnections(Request $request): array
    {
        return ['connections' => array_map(fn (Environment $environment) => $this->describeConnection($environment), Environment::cases())];
    }

    private function describeConnection(Environment $environment, ?int $contextId = null): array
    {
        $contextId ??= $this->contextId();
        $token = app(TokenVault::class)->describe($contextId, $environment);
        $connection = Connection::where('context_id', $token['contextId'] ?? $contextId)
            ->where('environment', $environment->value)
            ->first();
        return [
            'environment' => $environment->value,
            'hasToken' => $token !== null,
            'source' => $token['source'] ?? null,
            'isGroupToken' => $token !== null && $token['contextId'] === 0,
            'fingerprint' => $token['fingerprint'] ?? null,
            'status' => $token ? ($connection->status ?? 'untested') : 'missing',
            'capabilities' => $connection?->capabilities,
            'error' => $connection?->last_error,
            'checkedAt' => $connection?->checked_at?->toIso8601String(),
            'rotatedAt' => $connection?->rotated_at?->toIso8601String(),
        ];
    }

    private function saveToken(Request $request): array
    {
        $environment = $this->requestedEnvironment($request);
        $level = $this->tokenLevel($request);
        try {
            $connection = app(TokenVault::class)->store($level, $environment, (string) $request->input('token'));
        } catch (InvalidArgumentException) {
            $this->refuse('invalidToken');
        } catch (\RuntimeException) {
            $this->refuse('noAppKey', 409);
        }
        $this->audit('connection.saveToken', 'connection', $environment->value, ['fingerprint' => $connection->token_fingerprint, 'level' => $level], $level);
        return $this->describeConnection($environment);
    }

    private function removeToken(Request $request): array
    {
        $environment = $this->requestedEnvironment($request);
        $level = $this->tokenLevel($request);
        app(TokenVault::class)->forget($level, $environment);
        $this->audit('connection.removeToken', 'connection', $environment->value, ['level' => $level], $level);
        return $this->describeConnection($environment);
    }

    private function testConnection(Request $request): array
    {
        $environment = $this->requestedEnvironment($request);
        $result = app(ConnectionTester::class)->test($this->contextId(), $environment);
        $this->audit('connection.test', 'connection', $environment->value, $result, outcome: $result['status'] === 'ok' ? AuditLogger::SUCCESS : AuditLogger::FAILURE);
        return $this->describeConnection($environment);
    }

    private function findCommunity(Request $request): array
    {
        $client = app(ClientFactory::class)->withToken($this->environment(), app(TokenVault::class)->token($this->contextId(), $this->environment()));
        $name = (string) $request->route('community');
        $community = app(CommunityService::class)->find($client, $name);
        $error = $this->environment() === Environment::Sandbox ? 'noCommunitySandbox' : 'noCommunity';
        return ['community' => $community ?? $this->refuse($error, 404, ['community' => $this->communityName($name)])];
    }

    /** What a person typed as a community, for a message */
    private function communityName(string $typed): string
    {
        return mb_substr(preg_replace('/[^\p{L}\p{N}._-]/u', '', $typed) ?? '', 0, 100);
    }

    /**
     * The group's token is for administrators; it is used by every journal that has none of its own.
     */
    private function tokenLevel(Request $request): int
    {
        if (!$request->boolean('group')) {
            return $this->contextId();
        }
        return $this->permissions()->isAdministrator($this->user()) ? 0 : $this->refuse('forbidden', 403);
    }

    //
    // Production
    //

    private function getProduction(Request $request): array
    {
        $gate = app(ProductionGate::class);
        return [
            'environment' => $this->environment()->value,
            'conditions' => $gate->conditions($this->contextId()),
            'isOpen' => $gate->isOpen($this->contextId()),
        ];
    }

    private function acceptSandbox(Request $request): array
    {
        app(ProductionGate::class)->acceptSandbox($this->contextId(), $this->user()->getId());
        return $this->getProduction($request);
    }

    private function unlockProduction(Request $request): array
    {
        // Typed by hand, because from here on DOIs are real and permanent
        if ((string) $request->input('confirm') !== $this->context()->getPath()) {
            $this->refuse('confirmPath');
        }
        if (!app(ProductionGate::class)->unlock($this->contextId())) {
            $this->refuse('gateClosed', 409);
        }
        return $this->getProduction($request);
    }

    private function lockProduction(Request $request): array
    {
        app(ProductionGate::class)->lock($this->contextId());
        return $this->getProduction($request);
    }

    //
    // Policies
    //

    private function getPolicies(Request $request): array
    {
        $repository = app(PolicyRepository::class);
        $routing = app(RoutingEngine::class);
        $show = fn ($policy) => [
            'route' => $policy?->doi_route->value ?? 'inherit',
            'mode' => $policy?->automation_mode->value ?? 'inherit',
            'communities' => $policy?->options['communities'] ?? [],
            'effectiveFrom' => $policy?->options['effectiveFrom'] ?? '',
            'priorRoute' => $policy?->options['priorRoute'] ?? 'crossref',
        ];
        $effective = function (?int $sectionId) use ($routing) {
            [$route, $source] = $routing->sectionRoute($sectionId, $this->contextId());
            return ['route' => $route->value, 'source' => $source?->value];
        };
        $sections = Repo::section()->getCollector()->filterByContextIds([$this->contextId()])->getMany();
        return [
            'group' => $show($repository->find(PolicyScope::Group, 0)),
            'journal' => $show($repository->find(PolicyScope::Journal, $this->contextId())) + ['effective' => $effective(null)],
            'sections' => $sections->map(fn ($section) => [
                'id' => $section->getId(),
                'title' => $section->getLocalizedTitle(),
                'effective' => $effective($section->getId()),
            ] + $show($repository->find(PolicyScope::Section, $section->getId())))->values()->all(),
        ];
    }

    private function savePolicy(Request $request): array
    {
        $policy = $this->readPolicy($request->route('scope'), $request->route('scopeId'), $request->all());
        $this->storePolicy($policy);
        return $policy['scope'] === PolicyScope::Article ? $this->describeSubmission($this->submission($policy['scopeId']), $request) : $this->getPolicies($request);
    }

    /**
     * Several levels at once: all of them are saved, or none when one can not be.
     */
    private function savePolicies(Request $request): array
    {
        $policies = [];
        foreach ((array) $request->input('policies') as $input) {
            $policy = is_array($input) ? $this->readPolicy($input['scope'] ?? '', $input['scopeId'] ?? 0, $input) : $this->refuse('invalidPolicy');
            if ($policy['scope'] === PolicyScope::Article) {
                $this->refuse('invalidPolicy');
            }
            $policies[] = $policy;
        }
        DB::transaction(fn () => array_walk($policies, $this->storePolicy(...)));
        return $this->getPolicies($request);
    }

    /**
     * @return array{scope: PolicyScope, scopeId: int, route: DoiRoute, mode: AutomationMode, communities: string[], effectiveFrom: string, priorRoute: DoiRoute, reason: string}
     */
    private function readPolicy(mixed $scope, mixed $scopeId, array $input): array
    {
        $text = fn (mixed $value) => is_scalar($value) ? trim((string) $value) : '';
        $scope = PolicyScope::tryFrom($text($scope));
        $scopeId = (int) $text($scopeId);
        $reason = $text($input['reason'] ?? '');
        $isKnown = match ($scope) {
            PolicyScope::Group => $scopeId === 0 && ($this->permissions()->isAdministrator($this->user()) ?: $this->refuse('forbidden', 403)),
            PolicyScope::Journal => $scopeId === $this->contextId(),
            PolicyScope::Section => Repo::section()->exists($scopeId, $this->contextId()),
            PolicyScope::Article => $this->submission($scopeId)->getId() === $scopeId && ($reason !== '' ?: $this->refuse('reasonNeeded')),
            default => false,
        };
        if (!$isKnown || !$scope) {
            $this->refuse('invalidPolicy');
        }
        $previous = app(PolicyRepository::class)->find($scope, $scopeId);
        // The dedicated date page must not write a stale copy of the DOI channel, mode or communities.
        $dateOnly = ($input['dateOnly'] ?? false) === true;
        if ($dateOnly && ($scope === PolicyScope::Article || !array_key_exists('effectiveFrom', $input)
            || array_key_exists('route', $input) || array_key_exists('mode', $input) || array_key_exists('communities', $input))) {
            $this->refuse('invalidPolicy');
        }
        $route = $dateOnly ? ($previous->doi_route ?? DoiRoute::Inherit) : DoiRoute::tryFrom($text($input['route'] ?? 'inherit'));
        $mode = $dateOnly ? ($previous->automation_mode ?? AutomationMode::Inherit) : AutomationMode::tryFrom($text($input['mode'] ?? 'inherit'));
        if (!$route || !$mode) {
            $this->refuse('invalidPolicy');
        }

        $communityInput = $dateOnly ? ($previous?->options['communities'] ?? []) : ($input['communities'] ?? []);
        $communities = array_values(array_unique(array_filter(array_map($text, (array) $communityInput))));
        foreach ($communities as $community) {
            if (!preg_match('/^[A-Za-z0-9_-]{1,100}$/', $community)) {
                $this->refuse('noCommunity', params: ['community' => $this->communityName($community)]);
            }
        }
        // Older callers and the ordinary channel page that omit dates must not erase an existing transition.
        // OJS's HTTP middleware converts an explicitly empty string to null. Both clear the date.
        $effectiveFrom = array_key_exists('effectiveFrom', $input)
            ? ($input['effectiveFrom'] ?? '') : ($previous?->options['effectiveFrom'] ?? '');
        $prior = array_key_exists('priorRoute', $input)
            ? $input['priorRoute'] : ($previous?->options['priorRoute'] ?? 'crossref');
        $priorRoute = is_string($prior) ? DoiRoute::tryFrom($prior) : null;
        if (!is_string($effectiveFrom) || ($effectiveFrom !== '' && !SubmissionDatePolicy::validDate($effectiveFrom)) || !$priorRoute
            || ($scope === PolicyScope::Article && $effectiveFrom !== '')) {
            $this->refuse('invalidPolicyDate');
        }
        if ($scope === PolicyScope::Article) {
            $this->assertChannelIsFree($scopeId, $route);
        }
        return compact('scope', 'scopeId', 'route', 'mode', 'communities', 'effectiveFrom', 'priorRoute', 'reason');
    }

    private function storePolicy(array $policy): void
    {
        ['scope' => $scope, 'scopeId' => $scopeId, 'route' => $route, 'mode' => $mode, 'communities' => $communities, 'effectiveFrom' => $effectiveFrom, 'priorRoute' => $priorRoute, 'reason' => $reason] = $policy;
        $contextId = $scope === PolicyScope::Group ? 0 : $this->contextId();
        $options = $communities ? ['communities' => $communities] : [];
        if ($effectiveFrom !== '') {
            $options += ['effectiveFrom' => $effectiveFrom, 'priorRoute' => $priorRoute->value];
        }
        app(PolicyRepository::class)->save(
            $scope,
            $scopeId,
            $contextId,
            $route,
            $mode,
            $options,
            $this->user()->getId(),
            $reason ?: null
        );
        $this->audit('policy.save', $scope->value, $scopeId, [
            'route' => $route->value,
            'mode' => $mode->value,
            'communities' => $communities,
            'effectiveFrom' => $effectiveFrom,
            'priorRoute' => $effectiveFrom !== '' ? $priorRoute->value : null,
            'reason' => $reason,
        ], $contextId);
    }

    /**
     * A reservation has to be given up openly before an article can go to another channel.
     */
    private function assertChannelIsFree(int $submissionId, DoiRoute $route): void
    {
        $submission = $this->submission($submissionId);
        $decision = app(RoutingEngine::class)->resolve($submission, $submission->getCurrentPublication(), $this->context());
        if ($decision->lock && $route !== DoiRoute::Inherit && $route !== $decision->route) {
            $this->refuse('channelLocked', 409, ['doi' => (string) $decision->doi]);
        }
    }

    //
    // Records
    //

    private function getRecords(Request $request): array
    {
        $query = $this->records();
        foreach (['workflow_status' => 'status', 'doi_status' => 'doiStatus', 'file_status' => 'fileStatus', 'record_status' => 'recordStatus', 'section_id' => 'sectionId'] as $column => $name) {
            if ($request->query($name)) {
                $query->where($column, $request->query($name));
            }
        }
        if ($search = trim((string) $request->query('search'))) {
            $query->where(fn (Builder $q) => ctype_digit($search)
                ? $q->where('submission_id', (int) $search)->orWhere('zenodo_record_id', $search)->orWhere('zenodo_draft_id', $search)
                : $q->where('doi', 'like', '%' . addcslashes($search, '%_\\') . '%'));
        }
        return $this->page($request, $query->orderByDesc('updated_at')->orderByDesc('record_id'), $this->presenter()->record(...));
    }

    private function getRecord(Request $request): array
    {
        return $this->presenter()->recordWithDetails($this->findRecord($request));
    }

    private function previewRecord(Request $request): array
    {
        return app(RecordPreview::class)->of($this->findRecord($request));
    }

    /**
     * The same for a published article that may have no record yet. None is made.
     */
    private function previewArticle(Request $request): array
    {
        $submission = $this->submission((int) $request->route('submissionId'));
        $publication = $submission->getCurrentPublication();
        $record = app(RecordStore::class)->find($publication->getId(), $this->environment()) ?? new DepositRecord([
            'context_id' => $this->contextId(),
            'submission_id' => $submission->getId(),
            'publication_id' => $publication->getId(),
            'environment' => $this->environment(),
            'purpose' => app(HistoryPlan::class)->forArticle($submission, $this->context())['purpose'] ?? DepositRecord::PURPOSE_SUPPLEMENTARY,
        ]);
        return app(RecordPreview::class)->of($record);
    }

    /**
     * Update the metadata of several published records.
     */
    private function updateRecords(Request $request): array
    {
        if (!$request->boolean('confirm')) {
            $this->refuse('confirmNeeded', 409);
        }
        $ids = $this->requestedIds($request, self::MAX_UPDATES);
        $batchId = SyncQueue::newBatchId();
        $queued = 0;
        foreach ($this->records()->whereIn('record_id', $ids)->get() as $record) {
            if (in_array('update', $this->presenter()->record($record)['actions'], true)) {
                app(SyncQueue::class)->add(Operation::Update, $record, $this->user()->getId(), ['replace' => true], $batchId);
                $queued++;
            }
        }
        $this->audit('record.updateSeveral', 'batch', $batchId, ['records' => $ids, 'queued' => $queued]);
        return ['batchId' => $batchId, 'queued' => $queued, 'skipped' => count($ids) - $queued];
    }

    private function actOnRecord(Request $request): array
    {
        $record = $this->findRecord($request);
        $action = (string) $request->route('action');
        $this->perform($record, $action, $request);
        return $this->presenter()->recordWithDetails($record->refresh());
    }

    private function resubmitCommunity(Request $request): array
    {
        $record = $this->findRecord($request);
        $row = $record->communities()->whereKey((int) $request->route('communityId'))->first() ?? $this->refuse('notFound', 404);
        app(CommunityService::class)->resubmit($record, $row);
        app(SyncQueue::class)->add(Operation::Communities, $record, $this->user()->getId());
        $this->audit('community.resubmit', 'record', $record->getKey(), ['community' => $row->slug]);
        return $this->presenter()->recordWithDetails($record->refresh());
    }

    /**
     * Start an action on a record. The work itself is done by the queue.
     */
    private function perform(DepositRecord $record, string $action, Request $request): void
    {
        if ($action === 'confirmDoi') {
            $record->fill(['doi_check' => 'confirmed', 'doi_checked_at' => now(), 'doi_checked_by' => $this->user()->getId()])->save();
            $this->audit('record.confirmDoi', 'record', $record->getKey(), ['doi' => $record->doi]);
            return;
        }
        // A second click, or a second person, while the first is still being worked on
        if (SyncJob::where('record_id', $record->getKey())->where('operation', $action)->whereNotNull('active_key')->exists()) {
            return;
        }
        if (!in_array($action, $this->presenter()->record($record)['actions'], true)) {
            $this->refuse('actionNotPossible', 409);
        }
        $operation = Operation::from($action);
        // Publishing registers a DOI for good, and cancelling loses one for good
        if (in_array($operation, [Operation::Publish, Operation::Cancel], true) && !$request->boolean('confirm')) {
            $this->refuse('confirmNeeded', 409);
        }
        if ($record->workflow_status === WorkflowStatus::Cancelled) {
            app(RecordStore::class)->move($record, WorkflowStatus::Pending);
        }
        $payload = $operation === Operation::Update ? ['replace' => true] : [];
        if ($operation === Operation::Cancel && ($record->hasUncertainCreation() || $request->has('confirmedMissingDraftAt'))) {
            $confirmation = $request->input('confirmedMissingDraftAt');
            if (!$record->hasUncertainCreation() || !is_string($confirmation) || $confirmation !== $record->create_attempted_at?->toIso8601String()) {
                $this->refuse('confirmNeeded', 409);
            }
            $payload['confirmedMissingDraftAt'] = $confirmation;
        }
        app(SyncQueue::class)->add($operation, $record, $this->user()->getId(), $payload);
        $this->audit("record.{$action}", 'record', $record->getKey(), ['doi' => $record->doi, 'environment' => $record->environment->value]);
    }

    //
    // One article, for the editorial workflow
    //

    private function getSubmission(Request $request): array
    {
        $submission = $this->submission((int) $request->route('submissionId'));
        if (!$this->permissions()->maySeeArticle($this->user(), $submission)) {
            $this->refuse('forbidden', 403);
        }
        return $this->describeSubmission($submission, $request);
    }

    private function actOnSubmission(Request $request): array
    {
        $submission = $this->submission((int) $request->route('submissionId'));
        $action = (string) $request->route('action');
        $isAllowed = in_array($action, ['reserve', 'prepare', 'confirmDoi'], true)
            ? $this->permissions()->mayPrepareArticle($this->user(), $submission)
            : $this->permissions()->mayManage($this->user(), $this->contextId());
        if (!$isAllowed) {
            $this->refuse('forbidden', 403);
        }
        if (!$this->settings()->isActive($this->contextId())) {
            $this->refuse('notActive', 409);
        }

        $publication = $this->publication($submission, $request);
        $record = app(RecordStore::class)->find($publication->getId(), $this->environment());
        // What a person confirmed was about the record they saw. Someone may have switched the journal
        // to the other environment since, where the same article has another record.
        $isBinding = in_array($action, ['publish', 'update', 'cancel'], true);
        if (($isBinding || $request->has('recordId')) && (int) $request->input('recordId') !== (int) $record?->getKey()) {
            $this->refuse('recordChanged', 409);
        }
        if (!$record) {
            $decision = app(RoutingEngine::class)->resolve($submission, $publication, $this->context());
            if ($action !== 'reserve' || !$decision->wantsZenodoDoi()) {
                $this->refuse('notRouted', 409);
            }
            $record = app(RecordStore::class)->findOrCreate($submission, $publication, $this->environment(), DepositRecord::PURPOSE_PRIMARY);
        }
        $this->perform($record, $action, $request);
        return $this->describeSubmission($submission, $request);
    }

    private function describeSubmission(Submission $submission, Request $request): array
    {
        $publication = $this->publication($submission, $request);
        $record = app(RecordStore::class)->find($publication->getId(), $this->environment());
        $decision = app(RoutingEngine::class)->resolve($submission, $publication, $this->context());
        $policy = app(PolicyRepository::class)->find(PolicyScope::Article, $submission->getId());
        $user = $this->user();
        $mayManage = $this->permissions()->mayManage($user, $this->contextId());
        $mayPrepare = $this->permissions()->mayPrepareArticle($user, $submission);
        $shown = $record ? $this->presenter()->record($record) : null;
        $actions = $shown['actions'] ?? ($decision->wantsZenodoDoi() ? ['reserve'] : []);
        $job = $record ? SyncJob::where('record_id', $record->getKey())->whereNotNull('active_key')->first() : null;
        return [
            'submissionId' => $submission->getId(),
            'publicationId' => $publication->getId(),
            'initialSubmissionDate' => SubmissionDatePolicy::submissionDay($submission->getData('dateSubmitted')),
            'active' => $this->settings()->isActive($this->contextId()),
            'environment' => $this->environment()->value,
            'decision' => $decision->toArray(),
            'policy' => $policy ? ['route' => $policy->doi_route->value, 'mode' => $policy->automation_mode->value, 'reason' => $policy->reason] : null,
            'record' => $shown ? array_diff_key($shown, ['actions' => true]) : null,
            'job' => $job ? $this->presenter()->job($job) : null,
            'actions' => array_values(array_filter($actions, fn (string $action) => $mayManage
                || ($mayPrepare && in_array($action, ['reserve', 'prepare', 'confirmDoi'], true)))),
            'can' => ['manage' => $mayManage],
        ];
    }

    //
    // Published articles
    //

    private function searchHistory(Request $request): array
    {
        $offset = max(0, (int) $request->query('offset', '0'));
        $found = $this->findHistory($request, self::PAGE_SIZE, $offset);
        return [
            'total' => $found['total'],
            'offset' => $offset,
            'count' => self::PAGE_SIZE,
            'items' => array_map($this->describeArticle(...), $found['ids']),
            'issues' => Repo::issue()->getCollector()->filterByContextIds([$this->contextId()])->filterByPublished(true)->getMany()->map(fn ($issue) => [
                'id' => $issue->getId(),
                'title' => $issue->getIssueIdentification(),
            ])->values()->all(),
            'sections' => Repo::section()->getCollector()->filterByContextIds([$this->contextId()])->getMany()->map(fn ($section) => [
                'id' => $section->getId(),
                'title' => $section->getLocalizedTitle(),
            ])->values()->all(),
        ];
    }

    private function planHistory(Request $request): array
    {
        return ['items' => app(HistoryPlan::class)->forArticles($this->requestedIds($request, 50), $this->context())];
    }

    private function runHistory(Request $request): array
    {
        if (!$this->settings()->isActive($this->contextId())) {
            $this->refuse('notActive', 409);
        }
        // Drafts can be deleted again; publishing can not be undone and needs a second yes
        $publish = $request->boolean('publish');
        if ($publish && !$request->boolean('confirm')) {
            $this->refuse('confirmNeeded', 409);
        }
        $recordIds = array_filter(
            array_map(strval(...), (array) $request->input('recordIds', [])),
            fn (string $id) => preg_match('/^\d{1,20}$/', $id)
        );
        return app(HistoryCenter::class)->run(
            $this->requestedIds($request, HistoryCenter::MAX_ARTICLES),
            $this->context(),
            $publish,
            $this->user()->getId(),
            $recordIds
        );
    }

    /**
     * Ask doi.org about the DOIs of a few articles. Only reads.
     */
    private function checkDois(Request $request): array
    {
        $resolver = app(DoiResolver::class);
        $results = [];
        foreach ($this->requestedIds($request, 20) as $id) {
            $doi = Repo::submission()->get($id, $this->contextId())?->getCurrentPublication()?->getDoi();
            if (!$doi) {
                continue;
            }
            try {
                $target = $resolver->target($doi);
                $results[] = ['submissionId' => $id, 'doi' => $doi, 'result' => $target === null ? 'unresolved' : 'resolving', 'target' => $target, 'agency' => $resolver->agency($doi)];
            } catch (RetryLater) {
                $results[] = ['submissionId' => $id, 'doi' => $doi, 'result' => 'unknown', 'target' => null, 'agency' => null];
            }
        }
        return ['items' => $results];
    }

    private function exportHistory(Request $request): Response
    {
        $columns = ['submission_id', 'title', 'doi', 'doi_provider', 'date_published', 'section', 'zenodo_record_id', 'zenodo_doi', 'status', 'file_status', 'lifecycle', 'verified_at', 'last_error'];
        $ids = $this->findHistory($request, 5000, 0)['ids'];
        $rows = (function () use ($ids) {
            foreach ($ids as $id) {
                $article = $this->describeArticle($id);
                yield [
                    'submission_id' => $id,
                    'title' => $article['title'],
                    'doi' => $article['doi'],
                    'doi_provider' => $article['provider'],
                    'date_published' => $article['datePublished'],
                    'section' => $article['record']['section'] ?? '',
                    'zenodo_record_id' => $article['record']['recordId'] ?? '',
                    'zenodo_doi' => $article['record']['versionDoi'] ?? '',
                    'status' => $article['record']['status'] ?? '',
                    'file_status' => $article['record']['fileStatus'] ?? '',
                    'lifecycle' => $article['lifecycle'],
                    'verified_at' => $article['record']['verifiedAt'] ?? '',
                    'last_error' => $article['record']['error'] ?? '',
                ];
            }
        })();
        $this->audit('history.export', 'journal', $this->contextId(), ['articles' => count($ids)]);
        return $this->csv('zenodo-articles.csv', CsvFile::write($columns, $rows));
    }

    /**
     * Read a CSV file that says which Zenodo records belong to which articles, and show what would be done.
     */
    private function importHistory(Request $request): array
    {
        try {
            $assignments = CsvFile::readAssignments((string) $request->input('csv'));
        } catch (InvalidArgumentException $exception) {
            $this->refuse('csv.' . $exception->getMessage());
        }
        if (count($assignments) > HistoryCenter::MAX_ARTICLES) {
            $this->refuse('csv.tooLong');
        }
        $items = [];
        foreach (array_keys($assignments) as $id) {
            $submission = Repo::submission()->get($id, $this->contextId());
            $record = $submission ? app(RecordStore::class)->find($submission->getCurrentPublication()->getId(), $this->environment()) : null;
            $items[] = [
                'submissionId' => $id,
                'title' => $submission ? $submission->getCurrentPublication()->getLocalizedFullTitle() : '',
                'zenodoRecordId' => $assignments[$id],
                'result' => match (true) {
                    !$submission => 'unknownArticle',
                    !$submission->getCurrentPublication()->getDoi() => 'noDoi',
                    $record?->remoteId() !== null => 'hasRecord',
                    default => 'match',
                },
            ];
        }
        return ['items' => $items];
    }

    private function findHistory(Request $request, int $limit, int $offset): array
    {
        return app(HistoryQuery::class)->find(
            $this->contextId(),
            $this->environment(),
            $this->context()->getData(Context::SETTING_DOI_PREFIX),
            array_filter($request->only(HistoryQuery::FILTERS), is_scalar(...)),
            $limit,
            $offset
        );
    }

    private function describeArticle(int $submissionId): array
    {
        $submission = Repo::submission()->get($submissionId);
        $publication = $submission->getCurrentPublication();
        $record = app(RecordStore::class)->find($publication->getId(), $this->environment());
        $decision = app(RoutingEngine::class)->resolve($submission, $publication, $this->context());
        return [
            'submissionId' => $submissionId,
            'title' => $publication->getLocalizedFullTitle(),
            'datePublished' => $publication->getData('datePublished'),
            'doi' => $decision->doi,
            'provider' => $decision->provider->value,
            'conflicts' => $decision->conflicts,
            'lifecycle' => app(NoticeService::class)->lifecycle($submissionId)->value,
            'version' => $publication->getData('version'),
            'record' => $record ? $this->presenter()->record($record) : null,
        ];
    }

    //
    // Jobs
    //

    private function getJobs(Request $request): array
    {
        $query = SyncJob::where('context_id', $this->contextId())->where('environment', $this->environment()->value);
        if ($request->query('batchId')) {
            $query->where('batch_id', $request->query('batchId'));
        }
        match ($request->query('status')) {
            'active' => $query->whereNotNull('active_key'),
            'failed' => $query->whereIn('status', [JobStatus::Failed->value, JobStatus::Dead->value]),
            'done' => $query->whereIn('status', [JobStatus::Succeeded->value, JobStatus::Cancelled->value]),
            default => null,
        };
        return $this->page($request, $query->orderByDesc('job_id'), $this->presenter()->job(...));
    }

    private function retryJob(Request $request): array
    {
        $job = $this->findJob($request);
        if (!app(SyncQueue::class)->retry($job, $this->user()->getId())) {
            $this->refuse('actionNotPossible', 409);
        }
        $this->audit('job.retry', 'job', $job->getKey());
        return $this->presenter()->job($job->refresh());
    }

    /**
     * Try the newest failed job of each record and operation again.
     */
    private function retryFailedJobs(Request $request): array
    {
        $jobs = SyncJob::where('context_id', $this->contextId())
            ->where('environment', $this->environment()->value)
            ->whereIn('status', [JobStatus::Failed->value, JobStatus::Dead->value])
            ->when($request->input('batchId'), fn (Builder $query, $batchId) => $query->where('batch_id', (string) $batchId))
            ->orderByDesc('job_id')
            ->limit(500)
            ->get()
            ->unique(fn (SyncJob $job) => $job->operation->value . ':' . $job->record_id);
        $count = $jobs->filter(function (SyncJob $job) {
            $isNewest = !SyncJob::where('record_id', $job->record_id)
                ->where('operation', $job->operation->value)
                ->where('job_id', '>', $job->getKey())
                ->exists();
            return $isNewest && app(SyncQueue::class)->retry($job, $this->user()->getId());
        })->count();
        $this->audit('job.retryFailed', 'journal', $this->contextId(), ['jobs' => $count]);
        return ['count' => $count];
    }

    private function cancelJob(Request $request): array
    {
        $job = $this->findJob($request);
        if (!app(SyncQueue::class)->cancel($job)) {
            $this->refuse('actionNotPossible', 409);
        }
        $this->audit('job.cancel', 'job', $job->getKey());
        return $this->presenter()->job($job->refresh());
    }

    //
    // Notices, tasks, audit log
    //

    private function getNotices(Request $request): array
    {
        return $this->page($request, Notice::where('context_id', $this->contextId())->orderByDesc('notice_id'), $this->presenter()->notice(...));
    }

    private function addNotice(Request $request): array
    {
        $type = NoticeType::tryFrom((string) $request->input('type')) ?? $this->refuse('notice.type');
        $submission = $this->submission((int) $request->input('submissionId'));
        try {
            $date = Carbon::parse((string) $request->input('effectiveAt', 'now'))->format('Y-m-d');
        } catch (Throwable) {
            $this->refuse('notice.date');
        }
        try {
            $notice = app(NoticeService::class)->create(
                $submission,
                $type,
                (string) $request->input('statement'),
                $date,
                (int) $request->input('noticeSubmissionId') ?: null,
                trim((string) $request->input('noticeDoi')) ?: null,
                $this->user()->getId()
            );
        } catch (InvalidArgumentException $exception) {
            $this->refuse('notice.' . $exception->getMessage());
        }
        $this->markOutdated($submission->getId());
        return $this->presenter()->notice($notice);
    }

    private function withdrawNotice(Request $request): array
    {
        $notice = Notice::where('context_id', $this->contextId())->find((int) $request->route('noticeId')) ?? $this->refuse('notFound', 404);
        $reason = trim((string) $request->input('reason')) ?: $this->refuse('reasonNeeded');
        app(NoticeService::class)->withdraw($notice, $reason);
        $this->markOutdated($notice->submission_id);
        return $this->presenter()->notice($notice->refresh());
    }

    /**
     * The published records say something about the notices, so they have to be updated.
     */
    private function markOutdated(int $submissionId): void
    {
        foreach (DepositRecord::where('submission_id', $submissionId)->where('record_status', 'published')->get() as $record) {
            if ($record->workflow_status->canBecome(WorkflowStatus::SyncRequired)) {
                app(RecordStore::class)->move($record, WorkflowStatus::SyncRequired);
            }
        }
    }

    private function getTasks(Request $request): array
    {
        return $this->page($request, $this->tasks((string) $request->query('status', 'open')), $this->presenter()->task(...));
    }

    /**
     * Close one task or several. What was done about them can be noted, and need not be.
     */
    private function closeTasks(Request $request): array
    {
        $ids = array_filter(array_map(intval(...), (array) $request->input('ids', [])));
        $tasks = $this->tasks('open')->whereIn('task_id', $ids)->limit(self::PAGE_SIZE)->get();
        if ($tasks->isEmpty()) {
            $this->refuse('noTasks', 404);
        }
        $resolution = mb_substr(trim((string) $request->input('resolution')), 0, 900) ?: null;
        foreach ($tasks as $task) {
            app(ManualTasks::class)->close($task, $this->user()->getId(), $resolution);
            $this->audit('task.close', 'task', $task->getKey(), array_filter(['type' => $task->type, 'resolution' => $resolution]));
        }
        return ['closed' => $tasks->count()];
    }

    private function getAudit(Request $request): array
    {
        return $this->page($request, $this->auditQuery($request), $this->presenter()->auditEntry(...));
    }

    private function exportAudit(Request $request): Response
    {
        $rows = $this->auditQuery($request)->limit(20000)->get()->map(function (AuditEntry $entry) {
            $shown = $this->presenter()->auditEntry($entry);
            $shown['detail'] = $shown['detail'] ? json_encode($shown['detail'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
            return $shown;
        });
        $this->audit('audit.export', 'journal', $this->contextId());
        return $this->csv('zenodo-audit.csv', CsvFile::write(['id', 'at', 'user', 'action', 'object', 'outcome', 'detail'], $rows));
    }

    private function auditQuery(Request $request): Builder
    {
        // Changes for the whole group, such as its policy and token, are for administrators to see
        $contextIds = $this->permissions()->isAdministrator($this->user()) ? [$this->contextId(), 0] : [$this->contextId()];
        return AuditEntry::whereIn('context_id', $contextIds)
            ->when($request->query('outcome'), fn (Builder $query, $outcome) => $query->where('outcome', (string) $outcome))
            ->when($request->query('action'), fn (Builder $query, $action) => $query->where('action', 'like', addcslashes((string) $action, '%_\\') . '%'))
            ->orderByDesc('audit_id');
    }

    //
    // Helpers
    //

    /**
     * Check the rights, do the work and turn a refusal into an answer.
     */
    private function respond(Request $request, ?string $right, callable $action): JsonResponse|Response
    {
        $isAllowed = match ($right) {
            null => true,
            'isAdministrator' => $this->permissions()->isAdministrator($this->user()),
            default => $this->permissions()->$right($this->user(), $this->contextId()),
        };
        try {
            $isAllowed ?: $this->refuse('forbidden', 403);
            $result = $action($request);
        } catch (Refusal $refusal) {
            return response()->json(['error' => $refusal->getMessage()], $refusal->status);
        } catch (NeedsReview $exception) {
            return response()->json(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
        } catch (ApiException $exception) {
            return response()->json(['error' => __('plugins.generic.psgZenodo.error.zenodo', ['message' => $exception->getMessage()])], Response::HTTP_BAD_GATEWAY);
        }
        return $result instanceof Response ? $result : response()->json($result);
    }

    private function refuse(string $code, int $status = 400, array $params = []): never
    {
        throw new Refusal(__("plugins.generic.psgZenodo.error.{$code}", $params), $status);
    }

    private function page(Request $request, Builder $query, callable $show): array
    {
        $offset = max(0, (int) $request->query('offset', '0'));
        return [
            'total' => (clone $query)->count(),
            'offset' => $offset,
            'count' => self::PAGE_SIZE,
            'items' => $query->limit(self::PAGE_SIZE)->offset($offset)->get()->map($show)->values()->all(),
        ];
    }

    private function csv(string $name, string $content): Response
    {
        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return int[]
     */
    private function requestedIds(Request $request, int $limit): array
    {
        $ids = array_values(array_unique(array_filter(array_map(intval(...), (array) $request->input('ids', [])))));
        if (!$ids) {
            $this->refuse('noArticles');
        }
        if (count($ids) > $limit) {
            $this->refuse('tooManyArticles', 400, ['limit' => $limit]);
        }
        return $ids;
    }

    private function requestedEnvironment(Request $request): Environment
    {
        return Environment::tryFrom((string) $request->route('environment')) ?? $this->refuse('notFound', 404);
    }

    /** Records of this journal and its environment; no others can be reached */
    private function records(): Builder
    {
        return DepositRecord::where('context_id', $this->contextId())->where('environment', $this->environment()->value);
    }

    private function findRecord(Request $request): DepositRecord
    {
        return $this->records()->find((int) $request->route('recordId')) ?? $this->refuse('notFound', 404);
    }

    private function findJob(Request $request): SyncJob
    {
        return SyncJob::where('context_id', $this->contextId())->where('environment', $this->environment()->value)->find((int) $request->route('jobId')) ?? $this->refuse('notFound', 404);
    }

    private function tasks(string $status): Builder
    {
        return ManualTask::where('context_id', $this->contextId())->where('status', $status === 'done' ? 'done' : 'open')->orderByDesc('task_id');
    }

    /**
     * The version of the article that the workflow page shows. OJS calls the published one the current
     * version for as long as the next one is being prepared.
     */
    private function publication(Submission $submission, Request $request): Publication
    {
        $current = $submission->getCurrentPublication();
        $id = (int) $request->input('publicationId');
        if (!$id || $id === $current->getId()) {
            return $current;
        }
        $chosen = $submission->getData('publications')->first(fn (Publication $publication) => $publication->getId() === $id)
            ?? $this->refuse('notFound', 404);
        $records = app(RecordStore::class);
        if ($chosen->getDoi() && !$records->find($id, $this->environment())) {
            // All versions have one DOI, so they have one record too
            $shared = $records->find($current->getId(), $this->environment());
            if ($shared && DoiIdentifier::same($shared->doi, $chosen->getDoi())) {
                return $current;
            }
        }
        return $chosen;
    }

    private function submission(int $submissionId): Submission
    {
        return Repo::submission()->get($submissionId, $this->contextId()) ?? $this->refuse('notFound', 404);
    }

    private function audit(string $action, string $objectType, int|string $objectId, array $detail = [], ?int $contextId = null, string $outcome = AuditLogger::SUCCESS): void
    {
        app(AuditLogger::class)->log($contextId ?? $this->contextId(), $action, $objectType, $objectId, $detail, $outcome);
    }

    private function user(): User
    {
        return $this->getRequest()->getUser();
    }

    private function context(): Context
    {
        return $this->getRequest()->getContext();
    }

    private function contextId(): int
    {
        return $this->context()->getId();
    }

    private function environment(): Environment
    {
        return $this->settings()->environment($this->contextId());
    }

    private function settings(): Settings
    {
        return app(Settings::class);
    }

    private function permissions(): Permissions
    {
        return app(Permissions::class);
    }

    private ?Presenter $presenter = null;

    private function presenter(): Presenter
    {
        return $this->presenter ??= app(Presenter::class);
    }
}
