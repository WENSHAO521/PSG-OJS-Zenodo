<?php

/**
 * @file plugins/generic/psgZenodo/classes/doi/AssignmentService.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Writes a reserved DOI to the OJS publication, through OJS's own repositories.
 */

namespace APP\plugins\generic\psgZenodo\classes\doi;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\state\DoiProvider;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\sync\Article;
use APP\plugins\generic\psgZenodo\classes\sync\NeedsReview;
use Illuminate\Support\Facades\DB;
use PKP\doi\Doi;

class AssignmentService
{
    /** Stored with the DOI in OJS; its display name is given to the DOI page by the plugin */
    public const AGENCY = 'PsgZenodo';

    public function __construct(
        private readonly DoiGuard $guard,
        private readonly Settings $settings
    ) {
    }

    /**
     * Whether DOIs of an environment may reach OJS. Test DOIs never resolve and must stay out of real articles.
     */
    public function writesBack(Environment $environment): bool
    {
        return $environment === Environment::Production || $this->settings->allowsSandboxWriteback();
    }

    /**
     * Give the publication the record's DOI. Does nothing when it has it already.
     *
     * @throws NeedsReview When the publication or another article is in the way
     */
    public function assign(DepositRecord $record, Article $article): void
    {
        if ($article->publication->getId() !== $record->publication_id) {
            throw new NeedsReview('articleDeleted');
        }
        $doi = $record->doi;
        $expected = $record->environment === Environment::Production ? DoiProvider::Zenodo : DoiProvider::ZenodoSandbox;
        if (DoiIdentifier::provider($doi) !== $expected) {
            throw new NeedsReview('unexpectedDoi', ['doi' => (string) $doi]);
        }

        $this->guard->unlocked(function () use ($record, $doi) {
            DB::transaction(function () use ($record, $doi) {
                // The article object may predate a long remote reservation. Lock the actual
                // publication row, and re-read its DOI before the plugin bypasses native guards.
                $publication = DB::table('publications')
                    ->where('publication_id', $record->publication_id)->lockForUpdate()->first();
                if (!$publication) {
                    throw new NeedsReview('articleDeleted');
                }
                $article = Article::of($record);
                if ($publication->doi_id !== null) {
                    $current = $this->guard->assignedDoi($record->publication_id);
                    if ($current && DoiIdentifier::same($current->getData('doi'), $doi)) {
                        return;
                    }
                    throw new NeedsReview('hasOtherDoi', ['doi' => (string) $current?->getData('doi'), 'reserved' => $doi]);
                }
                [$route] = app(RoutingEngine::class)->policyRoute($article->submission, $article->publication, $record->context_id);
                if ($route !== DoiRoute::Zenodo) {
                    throw new NeedsReview('notRouted');
                }
                $existing = Repo::doi()->getCollector()->filterByIdentifier($doi)->getMany()->first();
                if ($existing && $this->isUsedElsewhere($existing, $article)) {
                    throw new NeedsReview('doiUsedElsewhere', ['doi' => $doi]);
                }
                $doiId = $existing?->getId() ?? Repo::doi()->add(Repo::doi()->newDataObject([
                    'doi' => $doi,
                    'contextId' => $record->context_id,
                    // Reserved is not registered. OJS's own word for that is "unregistered".
                    'status' => Doi::STATUS_UNREGISTERED,
                ]));
                Repo::publication()->edit($article->publication, ['doiId' => $doiId]);
            });
        });
    }

    /**
     * Show the DOI as registered in OJS. Called only after Zenodo confirmed the published record.
     */
    public function markRegistered(DepositRecord $record, Article $article): void
    {
        $doi = $article->publication->getData('doiObject');
        if (!$doi || !DoiIdentifier::same($doi->getData('doi'), $record->doi)) {
            throw new NeedsReview('doiNotInOjs', ['doi' => (string) $record->doi]);
        }
        if ((int) $doi->getData('status') === Doi::STATUS_REGISTERED && $doi->getData('registrationAgency') === self::AGENCY) {
            return;
        }
        $this->guard->unlocked(fn () => Repo::doi()->edit($doi, [
            'status' => Doi::STATUS_REGISTERED,
            'registrationAgency' => self::AGENCY,
        ]));
    }

    /**
     * Take a reserved DOI out of OJS after its reservation was given up.
     */
    public function withdraw(DepositRecord $record, Article $article): void
    {
        $doi = Repo::doi()->getCollector()
            ->filterByContextIds([$record->context_id])
            ->filterByIdentifier($record->doi)
            ->getMany()
            ->first();
        if (!$doi) {
            return;
        }
        if ((int) $doi->getData('status') === Doi::STATUS_REGISTERED) {
            throw new NeedsReview('doiRegistered', ['doi' => $record->doi]);
        }
        $this->guard->unlocked(function () use ($article, $doi) {
            if ((int) $article->publication->getData('doiId') === $doi->getId()) {
                Repo::publication()->edit($article->publication, ['doiId' => null]);
            }
            if (!Repo::doi()->isAssigned($doi->getId(), Repo::doi()::TYPE_PUBLICATION)) {
                Repo::doi()->delete($doi);
            }
        });
    }

    private function isUsedElsewhere(Doi $doi, Article $article): bool
    {
        if ((int) $doi->getData('contextId') !== $article->context->getId()) {
            return true;
        }
        return Repo::publication()->getCollector()
            ->filterByDoiIds([$doi->getId()])
            ->getMany()
            ->contains(fn ($publication) => (int) $publication->getData('submissionId') !== $article->submission->getId());
    }
}
