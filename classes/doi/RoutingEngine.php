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
                $this->conflicts($policyRoute, $source !== null, $context, null, $reserved, DoiProvider::None)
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
            $this->conflicts($policyRoute, $source !== null, $context, $doi, $record?->doi, $provider)
        );
    }

    /**
     * What the policies say, leaving out any DOI the article has.
     *
     * @return array{DoiRoute, ?PolicyScope}
     */
    public function policyRoute(Submission $submission, Publication $publication, int $contextId): array
    {
        $isPublished = (int) $publication->getData('status') === PKPSubmission::STATUS_PUBLISHED;
        return $this->firstRoute($isPublished
            ? $this->publishedLevels($submission)
            : $this->unpublishedLevels($submission, $publication, $contextId), $submission);
    }

    /**
     * The policy levels for a section that has no article yet, for the preview.
     *
     * @return array{DoiRoute, ?PolicyScope}
     */
    public function sectionRoute(?int $sectionId, int $contextId): array
    {
        return $this->firstRoute($this->commonLevels($sectionId, $contextId));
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
        // The article is published by now, but the policies of this moment are the ones that count for it
        $route = $publication->getDoi()
            ? $this->resolve($submission, $publication, app()->get('context')->get($contextId))->route
            : $this->firstRoute($this->unpublishedLevels($submission, $publication, $contextId), $submission)[0];
        $this->policies->save(PolicyScope::Published, $submission->getId(), $contextId, $route, AutomationMode::Inherit);
    }

    /**
     * The first level that does not inherit. When all do, OJS's own way applies.
     *
     * @param iterable<?Policy> $levels
     *
     * @return array{DoiRoute, ?PolicyScope}
     */
    private function firstRoute(iterable $levels, ?Submission $submission = null): array
    {
        foreach ($levels as $policy) {
            if (!$policy) {
                continue;
            }
            $scope = PolicyScope::from($policy->scope);
            $route = $policy->doi_route;
            // Article overrides and the frozen publication policy outrank new dates.
            // A section-only preview has no submission: show the configured route.
            if ($submission !== null && in_array($scope, [PolicyScope::Section, PolicyScope::Journal, PolicyScope::Group], true)) {
                $route = SubmissionDatePolicy::route($route, $policy->options ?? [], $submission->getData('dateSubmitted'));
            }
            if ($route !== DoiRoute::Inherit) {
                return [$route, $scope];
            }
        }
        return [DoiRoute::Crossref, null];
    }

    /**
     * For a published article only its own policy and the one it was published with count. The
     * section and journal may have changed since, or may never have applied to it.
     *
     * @return iterable<?Policy>
     */
    private function publishedLevels(Submission $submission): iterable
    {
        yield $this->policies->find(PolicyScope::Article, $submission->getId());
        yield $this->policies->find(PolicyScope::Published, $submission->getId());
    }

    /**
     * @return iterable<?Policy>
     */
    private function unpublishedLevels(Submission $submission, Publication $publication, int $contextId): iterable
    {
        // Set already when this is a new version of a published article
        yield from $this->publishedLevels($submission);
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
     * @param bool $isChosen Whether somebody set the policy. OJS's default says nothing against a DOI an article has.
     *
     * @return string[]
     */
    private function conflicts(DoiRoute $policy, bool $isChosen, Context $context, ?string $doi, ?string $recordDoi, DoiProvider $provider): array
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
        if ($policy === DoiRoute::Crossref && ($isChosen || !$doi) && ($recordDoi || DoiIdentifier::isZenodo($doi))) {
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
