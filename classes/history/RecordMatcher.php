<?php

/**
 * @file plugins/generic/psgZenodo/classes/history/RecordMatcher.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Finds the Zenodo record that an article already has, by its DOI. It never creates anything.
 */

namespace APP\plugins\generic\psgZenodo\classes\history;

use APP\plugins\generic\psgZenodo\classes\api\ZenodoClient;
use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\plugins\generic\psgZenodo\classes\sync\Article;
use APP\plugins\generic\psgZenodo\classes\sync\NeedsReview;
use APP\plugins\generic\psgZenodo\classes\sync\RemoteState;

class RecordMatcher
{
    /**
     * The published record whose DOI is the article's.
     *
     * A Zenodo DOI names its record. For any other DOI Zenodo is searched. A record id given by
     * hand is accepted only when the record has the article's DOI.
     *
     * @throws NeedsReview When a record was found that does not belong to the article
     */
    public function find(Article $article, ZenodoClient $client, ?string $recordId = null): ?RemoteState
    {
        $doi = $article->publication->getDoi();
        if (!$doi) {
            return null;
        }
        $id = $recordId ?: DoiIdentifier::zenodoRecordId($doi);
        if ($id) {
            $remote = RemoteState::observe($client, $id);
            if (!$remote->isPublished()) {
                return null;
            }
            // A concept DOI answers with the newest version, which has a DOI of its own
            if (!DoiIdentifier::same($remote->doi(), $doi) && !DoiIdentifier::same($remote->conceptDoi(), $doi)) {
                throw new NeedsReview('matchHasOtherDoi', ['doi' => $doi, 'remote' => (string) $remote->doi()]);
            }
            return $remote;
        }

        $matches = [];
        foreach ($client->searchRecords('pids.doi.identifier:"' . addcslashes($doi, '"\\') . '"') as $hit) {
            $remote = RemoteState::published($hit);
            if (DoiIdentifier::same($remote->doi(), $doi)) {
                $matches[$remote->id()] = $remote;
            }
        }
        if (count($matches) > 1) {
            throw new NeedsReview('manyMatches', ['records' => array_keys($matches)]);
        }
        return $matches ? reset($matches) : null;
    }
}
