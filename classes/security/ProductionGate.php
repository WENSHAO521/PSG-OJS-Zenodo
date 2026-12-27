<?php

/**
 * @file plugins/generic/psgZenodo/classes/security/ProductionGate.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief What must be true before a journal may work with the real Zenodo, and the switch itself.
 */

namespace APP\plugins\generic\psgZenodo\classes\security;

use APP\plugins\generic\psgZenodo\classes\audit\AuditLogger;
use APP\plugins\generic\psgZenodo\classes\compat\CompatibilityManager;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\doi\PolicyRepository;
use APP\plugins\generic\psgZenodo\classes\models\Connection;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;

class ProductionGate
{
    public function __construct(
        private readonly Settings $settings,
        private readonly TokenVault $vault,
        private readonly PolicyRepository $policies,
        private readonly CompatibilityManager $compatibility,
        private readonly AuditLogger $audit
    ) {
    }

    /**
     * @return array<string, bool> Each condition, by the last part of its locale key psgZenodo.gate.*
     */
    public function conditions(int $contextId): array
    {
        $token = $this->vault->describe($contextId, Environment::Production);
        $connection = $token
            ? Connection::where('context_id', $token['contextId'])->where('environment', Environment::Production->value)->first()
            : null;
        $layer = $this->compatibility->layer();
        return [
            'versionTested' => $this->compatibility->isTested(),
            'crossrefGuard' => $layer !== null && $layer->isDoiRepositoryExtended(),
            'productionToken' => $connection?->status === 'ok',
            'policies' => $this->policies->ofJournal($contextId)->isNotEmpty(),
            // A whole run in the sandbox: reserved, published and verified
            'sandboxRun' => DepositRecord::where('context_id', $contextId)
                ->where('environment', Environment::Sandbox->value)
                ->where('workflow_status', WorkflowStatus::Verified->value)
                ->exists(),
            'sandboxAccepted' => (bool) $this->settings->get($contextId, 'sandboxAcceptedAt'),
        ];
    }

    public function isOpen(int $contextId): bool
    {
        return !in_array(false, $this->conditions($contextId), true);
    }

    /**
     * Record that a person looked at the results in the sandbox and accepts them.
     */
    public function acceptSandbox(int $contextId, int $userId): void
    {
        $this->settings->set($contextId, 'sandboxAcceptedAt', now()->toIso8601String());
        $this->settings->set($contextId, 'sandboxAcceptedBy', $userId);
        $this->audit->log($contextId, 'production.acceptSandbox', 'journal', $contextId);
    }

    /**
     * @return bool False when a condition is not met
     */
    public function unlock(int $contextId): bool
    {
        if (!$this->isOpen($contextId)) {
            $this->audit->log($contextId, 'production.unlock', 'journal', $contextId, $this->conditions($contextId), AuditLogger::REFUSED);
            return false;
        }
        $this->settings->set($contextId, 'productionUnlocked', true);
        $this->settings->set($contextId, 'environment', Environment::Production->value);
        // Automation that was on for the tests does not carry over by itself
        $this->settings->set($contextId, 'autoReserve', false);
        $this->settings->set($contextId, 'autoPublish', false);
        $this->audit->log($contextId, 'production.unlock', 'journal', $contextId);
        return true;
    }

    /**
     * Go back to the sandbox. The production records stay as they are.
     */
    public function lock(int $contextId): void
    {
        $this->settings->set($contextId, 'productionUnlocked', false);
        $this->settings->set($contextId, 'environment', Environment::Sandbox->value);
        $this->audit->log($contextId, 'production.lock', 'journal', $contextId);
    }
}
