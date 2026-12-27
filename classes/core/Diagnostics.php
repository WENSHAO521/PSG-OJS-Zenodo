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
     * @return array<int, array{check: string, result: string, value: string}> Names are locale keys psgZenodo.check.*
     */
    public function run(int $contextId): array
    {
        $environment = $this->settings->environment($contextId);
        $layer = $this->compatibility->layer();
        $missing = array_values(array_filter(self::EXTENSIONS, fn (string $extension) => !extension_loaded($extension)));
        $schema = SchemaMigration::currentVersion();
        $maintained = $this->settings->get(0, 'maintainedAt');
        $isMaintained = $maintained && Carbon::parse($maintained)->greaterThan(now()->subHours(2));
        $waiting = SyncJob::whereIn('status', ['queued', 'retry_scheduled'])->where('available_at', '<', now()->subHour())->count();
        $dead = SyncJob::where('context_id', $contextId)->where('status', 'dead')->count();
        $token = $this->vault->describe($contextId, $environment);

        return [
            $this->result('php', PHP_VERSION_ID >= 80200, PHP_VERSION),
            $this->result('extensions', !$missing, implode(', ', $missing ?: self::EXTENSIONS)),
            $this->result('ojsVersion', $layer !== null, $this->compatibility->ojsVersion(), $this->compatibility->isTested() ? self::OK : self::WARNING),
            $this->result('schema', $schema === SchemaMigration::latestVersion(), $schema . ' / ' . SchemaMigration::latestVersion()),
            $this->result('constraints', $this->areRowsConsistent(), ''),
            $this->result('crossrefGuard', $layer !== null && $layer->isDoiRepositoryExtended(), ''),
            $this->result('appKey', PKPAppKey::hasKey(), ''),
            $this->result('token', $token !== null, $token ? "{$environment->value}: {$token['source']}" : $environment->value, failure: self::WARNING),
            $this->result('apiHost', true, (string) parse_url($environment->apiBase(), PHP_URL_HOST), $this->isStandardHost() ? self::OK : self::WARNING),
            $this->result('maintenance', $isMaintained, $maintained ? Carbon::parse($maintained)->toDateTimeString() : '', failure: self::WARNING),
            $this->result('queue', $waiting === 0, (string) $waiting, failure: self::WARNING),
            $this->result('deadJobs', $dead === 0, (string) $dead, failure: self::WARNING),
            $this->result('pdfText', (bool) Config::getVar('search', 'index[application/pdf]'), '', failure: self::WARNING),
            $this->result('sandboxWriteback', !$this->settings->allowsSandboxWriteback(), '', failure: self::WARNING),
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
