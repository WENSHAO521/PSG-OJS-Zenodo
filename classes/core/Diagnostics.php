<?php

/**
 * @file plugins/generic/psgZenodo/classes/core/Diagnostics.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Checks of the installation, for the diagnostics page and before an installation. No secrets in the results.
 */

namespace APP\plugins\generic\psgZenodo\classes\core;

use APP\plugins\generic\psgZenodo\classes\compat\CompatibilityManager;
use APP\plugins\generic\psgZenodo\classes\migration\SchemaMigration;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\SyncJob;
use APP\plugins\generic\psgZenodo\classes\security\TokenVault;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use PKP\config\Config;
use PKP\core\PKPAppKey;

class Diagnostics
{
    public const OK = 'ok';
    public const WARNING = 'warning';
    public const ERROR = 'error';

    private const EXTENSIONS = ['curl', 'fileinfo', 'hash', 'intl', 'json', 'mbstring', 'openssl'];

    public function __construct(
        private readonly CompatibilityManager $compatibility,
        private readonly Settings $settings,
        private readonly TokenVault $vault
    ) {
    }

    /**
     * @param ?string[] $only The checks to make, or all
     *
     * @return array<int, array{check: string, result: string, value: string}> Names are locale keys psgZenodo.check.*
     */
    public function run(int $contextId, ?array $only = null): array
    {
        $checks = $this->checks($contextId);
        return array_map(
            fn (string $name) => $checks[$name]($name),
            array_values(array_intersect(array_keys($checks), $only ?? array_keys($checks)))
        );
    }

    /**
     * @return array<string, callable>
     */
    private function checks(int $contextId): array
    {
        $environment = $contextId ? $this->settings->environment($contextId) : Environment::Sandbox;
        $layer = $this->compatibility->layer();
        return [
            'php' => fn ($name) => $this->result($name, PHP_VERSION_ID >= 80200, PHP_VERSION),
            'extensions' => function ($name) {
                $missing = array_values(array_filter(self::EXTENSIONS, fn (string $extension) => !extension_loaded($extension)));
                return $this->result($name, !$missing, implode(', ', $missing ?: self::EXTENSIONS));
            },
            'ojsVersion' => fn ($name) => $this->result($name, $layer !== null, $this->compatibility->ojsVersion(), $this->compatibility->isTested() ? self::OK : self::WARNING),
            'schema' => function ($name) {
                $schema = SchemaMigration::currentVersion();
                return $this->result($name, $schema === SchemaMigration::latestVersion(), $schema . ' / ' . SchemaMigration::latestVersion());
            },
            'constraints' => fn ($name) => $this->result($name, $this->areRowsConsistent(), ''),
            'crossrefGuard' => fn ($name) => $this->result($name, $layer !== null && $layer->isDoiRepositoryExtended(), ''),
            'appKey' => fn ($name) => $this->result($name, PKPAppKey::hasKey(), ''),
            'token' => function ($name) use ($contextId, $environment) {
                $token = $this->vault->describe($contextId, $environment);
                return $this->result($name, $token !== null, $token ? "{$environment->value}: {$token['source']}" : $environment->value, failure: self::WARNING);
            },
            'apiHost' => fn ($name) => $this->result($name, true, (string) parse_url($environment->apiBase(), PHP_URL_HOST), $this->isStandardHost() ? self::OK : self::WARNING),
            'maintenance' => function ($name) {
                $maintained = $this->settings->get(0, 'maintainedAt');
                $isMaintained = $maintained && Carbon::parse($maintained)->greaterThan(now()->subHours(2));
                return $this->result($name, $isMaintained, $maintained ? Carbon::parse($maintained)->toDateTimeString() : '', failure: self::WARNING);
            },
            'queue' => function ($name) {
                $waiting = SyncJob::whereIn('status', ['queued', 'retry_scheduled'])->where('available_at', '<', now()->subHour())->count();
                return $this->result($name, $waiting === 0, (string) $waiting, failure: self::WARNING);
            },
            'deadJobs' => function ($name) use ($contextId, $environment) {
                // The list of jobs shows those of the environment in use, so only they can be tried again
                $dead = SyncJob::where('context_id', $contextId)->where('environment', $environment->value)->where('status', 'dead')->count();
                return $this->result($name, $dead === 0, (string) $dead, failure: self::WARNING);
            },
            'pdfText' => fn ($name) => $this->result($name, (bool) Config::getVar('search', 'index[application/pdf]'), '', failure: self::WARNING),
            'sandboxWriteback' => fn ($name) => $this->result($name, !$this->settings->allowsSandboxWriteback(), '', failure: self::WARNING),
        ];
    }

    private function result(string $check, bool $isGood, string $value, string $success = self::OK, string $failure = self::ERROR): array
    {
        return ['check' => $check, 'result' => $isGood ? $success : $failure, 'value' => $value];
    }

    private function isStandardHost(): bool
    {
        return parse_url(Environment::Sandbox->apiBase(), PHP_URL_HOST) === 'sandbox.zenodo.org';
    }

    /**
     * No DOI on two articles, and no published record without an id.
     */
    private function areRowsConsistent(): bool
    {
        $shared = DB::table('psg_zenodo_records')
            ->whereNotNull('doi')
            ->where('purpose', DepositRecord::PURPOSE_PRIMARY)
            ->groupBy('environment', 'doi')
            ->havingRaw('COUNT(DISTINCT submission_id) > 1')
            ->select('doi')
            ->limit(1)
            ->exists();
        $incomplete = DepositRecord::where('record_status', 'published')->whereNull('zenodo_record_id')->exists();
        return !$shared && !$incomplete;
    }
}
