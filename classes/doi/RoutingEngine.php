<?php

/**
 * @file plugins/generic/psgZenodo/classes/doi/RoutingEngine.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Decides which channel an article's DOI comes from.
 */

namespace APP\plugins\generic\psgZenodo\classes\doi;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\Policy;
use APP\plugins\generic\psgZenodo\classes\state\AutomationMode;
use APP\plugins\generic\psgZenodo\classes\state\DoiProvider;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\publication\Publication;
use APP\submission\Submission;
use PKP\context\Context;
use PKP\doi\Doi;
use PKP\submission\PKPSubmission;

class RoutingEngine
{
    public function __construct(
        private readonly PolicyRepository $policies,
        private readonly Settings $settings
    ) {
    }

    /**
     * The order is: the DOI the article already has, the article's own policy, then the section,
     * journal and group. When every level inherits, OJS does what it does without this plugin.
     */
    public function resolve(Submission $submission, Publication $publication, Context $context): RouteDecision
    {
        $environment = $this->settings->environment($context->getId());
        [$policyRoute, $source] = $this->policyRoute($submission, $publication, $context->getId());
        $mode = $this->mode($submission, $publication, $context->getId());

        /** @var ?Doi $doiObject */
        $doiObject = $publication->getData('doiObject');
        $record = $this->primaryRecord($publication, $environment);

        if (!$doiObject) {
            $reserved = $record?->doi;
            return new RouteDecision(
                $reserved ? DoiRoute::Zenodo : $policyRoute,
                $source,
                $mode,
                $reserved,
                $reserved ? $record->doi_provider : DoiProvider::None,
                $reserved ? RouteDecision::LOCK_RESERVED : null,
                $this->conflicts($policyRoute, $context, null, $reserved, DoiProvider::None)
            );
        }

        $doi = (string) $doiObject->getData('doi');
        $provider = DoiIdentifier::provider($doi, [$context->getData(Context::SETTING_DOI_PREFIX)]);
        $isRegistered = !in_array((int) $doiObject->getData('status'), [Doi::STATUS_UNREGISTERED, Doi::STATUS_ERROR], true)
            || (bool) $record?->doi_status->isRegistered();

        return new RouteDecision(
            match (true) {
                $record !== null && DoiIdentifier::same($record->doi, $doi) => DoiRoute::Zenodo,
                $provider === DoiProvider::Crossref => DoiRoute::Crossref,
                default => DoiRoute::Existing,
            },
            $source,
            $mode,
            $doi,
            $provider,
            $isRegistered ? RouteDecision::LOCK_REGISTERED : RouteDecision::LOCK_ASSIGNED,
            $this->conflicts($policyRoute, $context, $doi, $record?->doi, $provider)
        );
    }

    /**
     * What the policies say, leaving out any DOI the article has.
     *
     * @return array{DoiRoute, ?PolicyScope}
     */
    public function policyRoute(Submission $submission, Publication $publication, int $contextId): array
    {
        foreach ($this->levels($submission, $publication, $contextId) as $level) {
            if ($level instanceof Policy && $level->doi_route !== DoiRoute::Inherit) {
                return [$level->doi_route, PolicyScope::from($level->scope)];
            }
            if ($level === PolicyScope::Published) {
                // Published before the plugin kept track of it: later policies do not reach it
                return [DoiRoute::Crossref, null];
            }
        }
        return [DoiRoute::Crossref, null];
    }

    /**
     * The policy levels for a section that has no article yet, for the preview.
     *
     * @return array{DoiRoute, ?PolicyScope}
     */
    public function sectionRoute(?int $sectionId, int $contextId): array
    {
        foreach ($this->commonLevels($sectionId, $contextId) as $policy) {
            if ($policy && $policy->doi_route !== DoiRoute::Inherit) {
                return [$policy->doi_route, PolicyScope::from($policy->scope)];
            }
        }
        return [DoiRoute::Crossref, null];
    }

    public function mode(Submission $submission, Publication $publication, int $contextId): AutomationMode
    {
        $levels = [
            $this->policies->find(PolicyScope::Article, $submission->getId()),
            ...$this->commonLevels((int) $publication->getData('sectionId') ?: null, $contextId),
        ];
        foreach ($levels as $policy) {
            if ($policy && $policy->automation_mode !== AutomationMode::Inherit) {
                return $policy->automation_mode;
            }
        }
        return AutomationMode::Manual;
    }

    /**
     * The communities a record is offered to: those of the nearest level that names any.
     *
     * @return string[]
     */
    public function communities(Submission $submission, Publication $publication, int $contextId): array
    {
        $levels = [
            $this->policies->find(PolicyScope::Article, $submission->getId()),
            ...$this->commonLevels((int) $publication->getData('sectionId') ?: null, $contextId),
        ];
        foreach ($levels as $policy) {
            $communities = $policy?->options['communities'] ?? [];
            if ($communities) {
                return array_values(array_unique($communities));
            }
        }
        return [];
    }

    /**
     * Remember the channel an article was published with, so that a later change of a section's or
     * journal's policy does not reach it. Kept from the first published version on.
     */
    public function freeze(Submission $submission, Publication $publication, int $contextId): void
    {
        if ($this->policies->find(PolicyScope::Published, $submission->getId())) {
            return;
        }
        $context = app()->get('context')->get($contextId);
        $route = $this->resolve($submission, $publication, $context)->route;
        $this->policies->save(PolicyScope::Published, $submission->getId(), $contextId, $route, AutomationMode::Inherit);
    }

    /**
     * @return iterable<Policy|PolicyScope|null>
     */
    private function levels(Submission $submission, Publication $publication, int $contextId): iterable
    {
        yield $this->policies->find(PolicyScope::Article, $submission->getId());
        $published = $this->policies->find(PolicyScope::Published, $submission->getId());
        yield $published;
        if (!$published && (int) $publication->getData('status') === PKPSubmission::STATUS_PUBLISHED) {
            yield PolicyScope::Published;
        }
        yield from $this->commonLevels((int) $publication->getData('sectionId') ?: null, $contextId);
    }

    /**
     * @return iterable<?Policy>
     */
    private function commonLevels(?int $sectionId, int $contextId): iterable
    {
        if ($sectionId) {
            yield $this->policies->find(PolicyScope::Section, $sectionId);
        }
        yield $this->policies->find(PolicyScope::Journal, $contextId);
        yield $this->policies->find(PolicyScope::Group, 0);
    }

    private function primaryRecord(Publication $publication, Environment $environment): ?DepositRecord
    {
        return DepositRecord::where('publication_id', $publication->getId())
            ->where('environment', $environment->value)
            ->where('purpose', DepositRecord::PURPOSE_PRIMARY)
            ->first();
    }

    /**
     * @return string[]
     */
    private function conflicts(DoiRoute $policy, Context $context, ?string $doi, ?string $recordDoi, DoiProvider $provider): array
    {
        $conflicts = [];
        if ($doi && $recordDoi && !DoiIdentifier::same($doi, $recordDoi)) {
            $conflicts[] = 'twoDois';
        }
        if ($policy === DoiRoute::None && ($doi || $recordDoi)) {
            $conflicts[] = 'doiAgainstPolicy';
        }
        if ($policy === DoiRoute::Zenodo && $doi && $provider === DoiProvider::Crossref) {
            $conflicts[] = 'crossrefDoiInZenodoSection';
        }
        if ($policy === DoiRoute::Crossref && ($recordDoi || DoiIdentifier::isZenodo($doi))) {
            $conflicts[] = 'zenodoDoiInCrossrefSection';
        }
        if ($policy === DoiRoute::Zenodo && $context->isDoiTypeEnabled(Repo::doi()::TYPE_REPRESENTATION)) {
            $conflicts[] = 'galleyDoisEnabled';
        }
        if ($provider === DoiProvider::ZenodoSandbox) {
            $conflicts[] = 'sandboxDoi';
        }
        return $conflicts;
    }
}
