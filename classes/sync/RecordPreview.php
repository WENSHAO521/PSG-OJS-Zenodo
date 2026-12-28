<?php

/**
 * @file plugins/generic/psgZenodo/classes/sync/RecordPreview.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief What publishing or updating a record would put on Zenodo. Looks only: nothing is changed anywhere.
 */

namespace APP\plugins\generic\psgZenodo\classes\sync;

use APP\plugins\generic\psgZenodo\classes\api\ClientFactory;
use APP\plugins\generic\psgZenodo\classes\doi\RoutingEngine;
use APP\plugins\generic\psgZenodo\classes\files\FileCollector;
use APP\plugins\generic\psgZenodo\classes\files\FileProblem;
use APP\plugins\generic\psgZenodo\classes\files\LocalFile;
use APP\plugins\generic\psgZenodo\classes\metadata\MetadataMapper;
use APP\plugins\generic\psgZenodo\classes\metadata\MetadataSummary;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;

class RecordPreview
{
    public function __construct(
        private readonly RequestBuilder $bodies,
        private readonly MetadataMapper $mapper,
        private readonly MetadataSummary $summary,
        private readonly FileCollector $files,
        private readonly RoutingEngine $routing,
        private readonly ClientFactory $clients
    ) {
    }

    /**
     * @param DepositRecord $record May be one that has not been saved
     *
     * @throws NeedsReview When the article or the published record is gone
     */
    public function of(DepositRecord $record): array
    {
        $article = Article::of($record);
        $body = $this->bodies->build($record, $article);
        $check = $this->mapper->check($body, $article->publication);
        $files = $this->files->collect($article->submission, $article->publication, $article->context);
        $problems = $this->files->problems();
        $preview = [
            'submissionId' => $record->submission_id,
            'title' => (string) $article->publication->getLocalizedFullTitle(),
            'environment' => $record->environment->value,
            'isPublished' => $record->isPublished(),
            'doi' => $record->doi ?: $article->publication->getDoi(),
            'errors' => array_map(fn (string $code) => "metadata.{$code}", $check['errors']),
            'warnings' => array_map(fn (string $code) => "metadata.{$code}", $check['warnings']),
        ];

        if ($record->isPublished()) {
            $client = $this->clients->forContext($record->context_id, $record->environment);
            $remote = RemoteState::observe($client, $record->zenodo_record_id);
            if (!$remote->isPublished()) {
                throw new NeedsReview('recordGone', ['doi' => (string) $record->doi]);
            }
            $fields = $this->summary->compare($body, $remote->data);
            return $preview + [
                'fields' => $fields,
                'hasChanges' => in_array(true, array_column($fields, 'isChanged'), true),
                // Files of a published record stay as they are
                'files' => array_map(
                    fn (array $file) => ['name' => (string) $file['key'], 'size' => (int) ($file['size'] ?? 0)],
                    $client->listRecordFiles($record->zenodo_record_id)
                ),
                'communities' => [],
            ];
        }

        $preview['errors'] = [...$preview['errors'], ...$this->codes($problems, true)];
        $preview['warnings'] = [...$preview['warnings'], ...$this->codes($problems, false)];
        return $preview + [
            'fields' => $this->summary->show($body),
            'hasChanges' => true,
            'files' => array_map(fn (LocalFile $file) => ['name' => $file->key, 'size' => $file->size], $files),
            'communities' => $this->routing->communities($article->submission, $article->publication, $record->context_id),
        ];
    }

    /**
     * @param FileProblem[] $problems
     *
     * @return string[]
     */
    private function codes(array $problems, bool $isBlocking): array
    {
        $found = array_filter($problems, fn (FileProblem $problem) => $problem->isBlocking === $isBlocking);
        return array_values(array_unique(array_map(fn (FileProblem $problem) => "file.{$problem->code}", $found)));
    }
}
