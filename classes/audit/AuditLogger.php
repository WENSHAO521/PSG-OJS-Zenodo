<?php

/**
 * @file plugins/generic/psgZenodo/classes/audit/AuditLogger.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Writes the audit log. Entries are never changed; details are cleaned of secrets first.
 */

namespace APP\plugins\generic\psgZenodo\classes\audit;

use APP\core\Application;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\models\AuditEntry;
use APP\plugins\generic\psgZenodo\classes\security\Redactor;
use PKP\core\Registry;
use PKP\user\User;

class AuditLogger
{
    public const SUCCESS = 'success';
    public const REFUSED = 'refused';
    public const FAILURE = 'failure';

    public function __construct(private readonly Settings $settings)
    {
    }

    public function log(
        int $contextId,
        string $action,
        ?string $objectType = null,
        int|string|null $objectId = null,
        array $detail = [],
        string $outcome = self::SUCCESS
    ): void {
        if (!$this->settings->get(0, 'auditEnabled')) {
            return;
        }
        $user = $this->user();
        AuditEntry::create([
            'context_id' => $contextId,
            'user_id' => $user?->getId(),
            'username' => $user?->getUsername(),
            'action' => $action,
            'object_type' => $objectType,
            'object_id' => $objectId === null ? null : (string) $objectId,
            'outcome' => $outcome,
            'detail' => $detail ? Redactor::cleanArray($detail) : null,
            'created_at' => now(),
        ]);
    }

    private function user(): ?User
    {
        $user = Registry::get('user') ?: Application::get()->getRequest()->getUser();
        return $user instanceof User ? $user : null;
    }
}
