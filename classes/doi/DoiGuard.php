<?php

/**
 * @file plugins/generic/psgZenodo/classes/doi/DoiGuard.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Keeps DOI channels apart: no Crossref DOI where Zenodo supplies one, no Zenodo DOI in the Crossref queue, no change to a reserved or registered DOI.
 */

namespace APP\plugins\generic\psgZenodo\classes\doi;

use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use PKP\context\Context;
use PKP\doi\Doi;

class DoiGuard
{
    private int $unlocked = 0;

    public function __construct(
        private readonly RoutingEngine $routing,
        private readonly Settings $settings
    ) {
    }

    /**
     * Run the plugin's own change to a DOI it manages.
     *
     * @template T
     *
     * @param callable(): T $change
     *
     * @return T
     */
    public function unlocked(callable $change): mixed
    {
        $this->unlocked++;
        try {
            return $change();
        } finally {
            $this->unlocked--;
        }
    }

    /**
     * Why OJS must not create a DOI with the journal's prefix, as a locale key, or null when it may.
     */
    public function reasonAgainstNativeDoi(Publication $publication, Submission $submission, Context $context): ?string
    {
        if (!$this->settings->isActive($context->getId())) {
            return null;
        }
        $decision = $this->routing->resolve($submission, $publication, $context);
        return match (true) {
            $decision->route->allowsNativeMinting() => null,
            $decision->route === DoiRoute::Zenodo => 'plugins.generic.psgZenodo.doi.refused.zenodo',
            $decision->route === DoiRoute::None => 'plugins.generic.psgZenodo.doi.refused.none',
            default => 'plugins.generic.psgZenodo.doi.refused.manual',
        };
    }

    /**
     * Leave out the ids of DOIs that belong to Zenodo, whether or not this plugin created them.
     *
     * @param int[] $doiIds
     *
     * @return int[]
     */
    public function withoutZenodoDois(array $doiIds): array
    {
        if (!$doiIds) {
            return [];
        }
        $zenodo = DB::table('dois')
            ->whereIn('doi_id', $doiIds)
            ->pluck('doi', 'doi_id')
            ->filter(fn (string $doi) => DoiIdentifier::isZenodo($doi))
            ->keys()
            ->all();
        return array_values(array_diff($doiIds, $zenodo));
    }

    /**
     * Whether a submission has a DOI that must not go to the journal's registration agency.
     */
    public function hasZenodoDoi(int $submissionId): bool
    {
        return DB::table('publications as p')
            ->join('submissions as s', 's.current_publication_id', '=', 'p.publication_id')
            ->join('dois as d', 'd.doi_id', '=', 'p.doi_id')
            ->where('s.submission_id', $submissionId)
            ->pluck('d.doi')
            ->contains(fn (string $doi) => DoiIdentifier::isZenodo($doi));
    }

    /**
     * Whether the text of a DOI is fixed because Zenodo holds or registered it.
     */
    public function isProtected(?Doi $doi): bool
    {
        return $doi !== null && !$this->unlocked && $this->recordOf((string) $doi->getData('doi')) !== null;
    }

    /**
     * The DOI in the database that a publication has now, whatever the object in memory says.
     */
    public function assignedDoi(int $publicationId): ?Doi
    {
        $doiId = DB::table('publications')->where('publication_id', $publicationId)->value('doi_id');
        return $doiId ? Repo::doi()->get((int) $doiId) : null;
    }

    /**
     * @throws DoiProtectedException
     */
    public function assertMayChange(Doi $doi, array $params): void
    {
        $changesDoi = array_key_exists('doi', $params) && !DoiIdentifier::same($params['doi'], $doi->getData('doi'));
        $changesStatus = isset($params['status']) && (int) $params['status'] !== (int) $doi->getData('status');
        if (($changesDoi || $changesStatus) && $this->isProtected($doi)) {
            throw new DoiProtectedException();
        }
    }

    /**
     * @throws DoiProtectedException
     */
    public function assertMayDelete(Doi $doi): void
    {
        if ($this->isProtected($doi)) {
            throw new DoiProtectedException();
        }
    }

    private function recordOf(string $doi): ?DepositRecord
    {
        return DepositRecord::where('doi', $doi)
            ->where('purpose', DepositRecord::PURPOSE_PRIMARY)
            ->where('doi_status', '<>', 'none')
            ->first();
    }
}
