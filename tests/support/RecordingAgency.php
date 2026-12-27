<?php

/**
 * @file plugins/generic/psgZenodo/tests/support/RecordingAgency.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A registration agency that only writes down what it was asked to deposit.
 */

namespace APP\plugins\generic\psgZenodo\tests\support;

use APP\plugins\IDoiRegistrationAgency;
use PKP\context\Context;
use PKP\doi\RegistrationAgencySettings;
use PKP\plugins\GenericPlugin;


class RecordingAgency extends GenericPlugin implements IDoiRegistrationAgency
{
    /** @var int[] */
    public static array $deposited = [];

    public function getDisplayName()
    {
        return 'Recording agency';
    }

    public function getDescription()
    {
        return '';
    }

    public function depositSubmissions(array $submissions, Context $context): array
    {
        foreach ($submissions as $submission) {
            self::$deposited[] = $submission->getId();
        }
        return ['hasErrors' => false, 'responseMessage' => ''];
    }

    public function exportSubmissions(array $submissions, Context $context): array
    {
        return [];
    }

    public function exportIssues(array $issues, Context $context): array
    {
        return [];
    }

    public function depositIssues(array $issues, Context $context): array
    {
        return ['hasErrors' => false, 'responseMessage' => ''];
    }

    public function addAsRegistrationAgencyOption(string $hookName, array $args)
    {
    }

    public function isPluginConfigured(Context $context): bool
    {
        return true;
    }

    public function getRegistrationAgencyName(): string
    {
        return 'Recording agency';
    }

    public function getErrorMessageKey(): ?string
    {
        return null;
    }

    public function getRegisteredMessageKey(): ?string
    {
        return null;
    }

    public function getSettingsObject(): RegistrationAgencySettings
    {
        throw new \LogicException('Not needed');
    }

    public function getAllowedDoiTypes(): array
    {
        return ['publication'];
    }
}
