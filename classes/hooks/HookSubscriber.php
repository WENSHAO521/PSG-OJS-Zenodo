<?php

/**
 * @file plugins/generic/psgZenodo/classes/hooks/HookSubscriber.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Connects the plugin to OJS's hooks. Each handler hands over to a service, and none may break what OJS is doing.
 */

namespace APP\plugins\generic\psgZenodo\classes\hooks;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\audit\AuditLogger;
use APP\plugins\generic\psgZenodo\classes\compat\CompatibilityLayer;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\doi\AssignmentService;
use APP\plugins\generic\psgZenodo\classes\doi\DoiGuard;
use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\plugins\generic\psgZenodo\classes\doi\RoutingEngine;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\plugins\generic\psgZenodo\classes\sync\Autopilot;
use APP\publication\Publication;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use PKP\plugins\Hook;
use Throwable;

class HookSubscriber
{
    /** Changes to these fields of a published article do not concern its record */
    private const IRRELEVANT = ['doiId', 'lastModified', 'primaryContactId', 'seq', 'relationStatus', 'relationsStatus', 'jatsStatus'];

    public function register(): void
    {
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => app(CrossrefGuard::class)->handle($event));

        Hook::add('Decision::add', $this->onDecision(...));
        Hook::add('Publication::publish', $this->onPublish(...));
        Hook::add('Publication::unpublish', $this->onUnpublish(...));
        Hook::add('Publication::edit', $this->onEdit(...));
        Hook::add('Publication::delete::before', $this->onDelete(...));
        Hook::add('Publication::validatePublish', $this->validatePublish(...));
        Hook::add('Publication::validatePublishWarnings', $this->warnBeforePublish(...));
        Hook::add('Doi::validate', $this->validateDoi(...));
        Hook::add('DoiListPanel::setConfig', $this->nameAgency(...));
    }

    public function onDecision(string $hookName, array $args): bool
    {
        $decision = $args[0];
        return $this->quietly(function () use ($decision) {
            $milestone = app(CompatibilityLayer::class)->milestone($decision);
            $submission = $milestone ? Repo::submission()->get((int) $decision->getData('submissionId')) : null;
            if ($submission) {
                app(Autopilot::class)->onMilestone($submission, $milestone);
            }
        });
    }

    public function onPublish(string $hookName, array $args): bool
    {
        [$publication, , $submission] = $args;
        return $this->quietly(fn () => app(Autopilot::class)->onPublished($submission, $publication));
    }

    public function onUnpublish(string $hookName, array $args): bool
    {
        [$publication] = $args;
        return $this->quietly(fn () => app(Autopilot::class)->onUnpublished($publication));
    }

    /**
     * Keep a DOI that Zenodo reserved or registered on its article, and notice changes to published articles.
     */
    public function onEdit(string $hookName, array $args): bool
    {
        /** @var Publication $new */
        $new = &$args[0];
        /** @var Publication $old */
        $old = $args[1];
        $params = $args[2];

        $this->quietly(fn () => $this->keepDoi($new, $old, $params));
        if (array_diff(array_keys($params), self::IRRELEVANT)) {
            $this->quietly(fn () => app(Autopilot::class)->onEdited($new));
        }
        return Hook::CONTINUE;
    }

    /**
     * Two things can take a reserved DOI off its article: someone who removes it, and a request that
     * read the publication before a job wrote the DOI and saves it afterwards with everything else.
     */
    private function keepDoi(Publication $new, Publication $old, array $params): void
    {
        $guard = app(DoiGuard::class);
        $assigned = $guard->assignedDoi($old->getId());
        if (!$assigned || (int) $new->getData('doiId') === $assigned->getId() || !$guard->isProtected($assigned)) {
            return;
        }
        $new->setData('doiId', $assigned->getId());
        $new->setData('doiObject', $assigned);
        if (array_key_exists('doiId', $params)) {
            app(AuditLogger::class)->log(
                (int) $assigned->getData('contextId'),
                'doi.change',
                'publication',
                $old->getId(),
                ['doi' => $assigned->getData('doi')],
                AuditLogger::REFUSED
            );
        }
    }

    public function onDelete(string $hookName, array $args): bool
    {
        [$publication] = $args;
        return $this->quietly(fn () => app(Autopilot::class)->onDeleted($publication->getId()));
    }

    /**
     * Hold an article back that has no DOI yet, in a journal that asked for that.
     */
    public function validatePublish(string $hookName, array $args): bool
    {
        $errors = &$args[0];
        if ($this->lacksReservedDoi($args[1], $args[2], true)) {
            $errors['psgZenodoDoi'] = __('plugins.generic.psgZenodo.publish.noDoi');
        }
        return Hook::CONTINUE;
    }

    public function warnBeforePublish(string $hookName, array $args): bool
    {
        $warnings = &$args[0];
        if ($this->lacksReservedDoi($args[1], $args[2], false)) {
            $warnings['psgZenodoDoi'] = __('plugins.generic.psgZenodo.publish.noDoi');
        }
        return Hook::CONTINUE;
    }

    /**
     * Tell whoever edits DOIs by hand that this one is fixed, before the repository refuses it.
     */
    public function validateDoi(string $hookName, array $args): bool
    {
        $errors = &$args[0];
        [, $doi, $props] = $args;
        if (!$doi) {
            return Hook::CONTINUE;
        }
        $changesDoi = isset($props['doi']) && !DoiIdentifier::same($props['doi'], $doi->getData('doi'));
        $changesStatus = isset($props['status']) && (int) $props['status'] !== (int) $doi->getData('status');
        if (($changesDoi || $changesStatus) && app(DoiGuard::class)->isProtected($doi)) {
            $errors['doi'] = [__('plugins.generic.psgZenodo.doi.protected')];
        }
        return Hook::CONTINUE;
    }

    /**
     * The DOI page of OJS shows this name for DOIs that Zenodo registered.
     */
    public function nameAgency(string $hookName, array $args): bool
    {
        $config = &$args[0];
        $config['registrationAgencyNames'][AssignmentService::AGENCY] = __('plugins.generic.psgZenodo.agencyName');
        return Hook::CONTINUE;
    }

    private function lacksReservedDoi(Publication $publication, $submission, bool $isBlocking): bool
    {
        $settings = app(Settings::class);
        $contextId = (int) $submission->getData('contextId');
        if (
            !$settings->isActive($contextId)
            || $settings->get($contextId, 'blockPublishWithoutDoi') !== $isBlocking
            || $publication->getDoi()
        ) {
            return false;
        }
        $context = app()->get('context')->get($contextId);
        return app(RoutingEngine::class)->resolve($submission, $publication, $context)->route === DoiRoute::Zenodo;
    }

    /**
     * OJS must be able to go on whatever happens here: an article is published even when nothing can be queued.
     */
    private function quietly(callable $work): bool
    {
        try {
            $work();
        } catch (Throwable $exception) {
            error_log('PSG Zenodo: ' . get_class($exception) . ': ' . $exception->getMessage() . "\n" . $exception->getTraceAsString());
        }
        return Hook::CONTINUE;
    }
}
