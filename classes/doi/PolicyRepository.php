<?php

/**
 * @file plugins/generic/psgZenodo/classes/doi/PolicyRepository.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Stores the DOI policies.
 */

namespace APP\plugins\generic\psgZenodo\classes\doi;

use APP\plugins\generic\psgZenodo\classes\models\Policy;
use APP\plugins\generic\psgZenodo\classes\state\AutomationMode;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use Illuminate\Support\Collection;

class PolicyRepository
{
    public function find(PolicyScope $scope, int $scopeId): ?Policy
    {
        return Policy::where('scope', $scope->value)->where('scope_id', $scopeId)->first();
    }

    public function save(
        PolicyScope $scope,
        int $scopeId,
        int $contextId,
        DoiRoute $route,
        AutomationMode $mode,
        array $options = [],
        ?int $userId = null,
        ?string $reason = null
    ): Policy {
        return Policy::updateOrCreate(
            ['scope' => $scope->value, 'scope_id' => $scopeId],
            [
                'context_id' => $contextId,
                'doi_route' => $route,
                'automation_mode' => $mode,
                'options' => $options ?: null,
                'authorized_by' => $userId,
                'reason' => $reason,
            ]
        );
    }

    public function remove(PolicyScope $scope, int $scopeId): void
    {
        Policy::where('scope', $scope->value)->where('scope_id', $scopeId)->delete();
    }

    /**
     * The journal and section policies of a journal.
     *
     * @return Collection<int, Policy>
     */
    public function ofJournal(int $contextId): Collection
    {
        return Policy::where('context_id', $contextId)
            ->whereIn('scope', [PolicyScope::Journal->value, PolicyScope::Section->value])
            ->get();
    }
}
