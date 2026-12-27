<?php

/**
 * @file plugins/generic/psgZenodo/classes/history/HistoryQuery.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Finds published articles by journal, year, issue, section, DOI and deposit state.
 */

namespace APP\plugins\generic\psgZenodo\classes\history;

use APP\plugins\generic\psgZenodo\classes\state\Environment;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PKP\submission\PKPSubmission;

class HistoryQuery
{
    public const FILTERS = [
        'year', 'volume', 'issueId', 'sectionId', 'provider', 'doiRegistered', 'deposit', 'fileStatus', 'lifecycle', 'versions', 'search',
    ];

    /**
     * @return array{total: int, ids: int[]} Submission ids, newest first
     */
    public function find(int $contextId, Environment $environment, ?string $ownPrefix, array $filters, int $limit = 50, int $offset = 0): array
    {
        $query = DB::table('submissions as s')
            ->join('publications as p', 'p.publication_id', '=', 's.current_publication_id')
            ->leftJoin('issues as i', 'i.issue_id', '=', 'p.issue_id')
            ->leftJoin('dois as d', 'd.doi_id', '=', 'p.doi_id')
            ->leftJoin('psg_zenodo_records as r', fn ($join) => $join
                ->on('r.publication_id', '=', 'p.publication_id')
                ->where('r.environment', '=', $environment->value))
            ->where('s.context_id', $contextId)
            ->where('p.status', PKPSubmission::STATUS_PUBLISHED);

        foreach (array_intersect_key($filters, array_flip(self::FILTERS)) as $name => $value) {
            if ($value !== null && $value !== '') {
                $this->filter($query, $name, (string) $value, $ownPrefix);
            }
        }
        return [
            'total' => (clone $query)->count(),
            'ids' => $query->orderByDesc('p.date_published')
                ->orderByDesc('s.submission_id')
                ->limit($limit)
                ->offset($offset)
                ->pluck('s.submission_id')
                ->map(intval(...))
                ->all(),
        ];
    }

    private function filter(Builder $query, string $name, string $value, ?string $ownPrefix): void
    {
        $year = sprintf('%04d', max(1, min(9999, (int) $value)));
        $like = '%' . addcslashes(mb_strtolower($value), '%_\\') . '%';
        match ($name) {
            'year' => $query->whereBetween('p.date_published', ["{$year}-01-01", "{$year}-12-31"]),
            'volume' => $query->where('i.volume', (int) $value),
            'issueId' => $query->where('p.issue_id', (int) $value),
            'sectionId' => $query->where('p.section_id', (int) $value),
            'provider' => $this->filterProvider($query, $value, $ownPrefix),
            'doiRegistered' => $value === 'yes'
                ? $query->where('d.status', \PKP\doi\Doi::STATUS_REGISTERED)
                : $query->whereNotNull('d.doi_id')->where('d.status', '<>', \PKP\doi\Doi::STATUS_REGISTERED),
            'deposit' => match ($value) {
                'none' => $query->whereNull('r.record_id'),
                'published' => $query->where('r.record_status', 'published'),
                'problem' => $query->whereIn('r.workflow_status', ['failed', 'manual_review_required', 'retry_scheduled']),
                default => $query->whereNotNull('r.record_id')->where('r.record_status', '<>', 'published'),
            },
            'fileStatus' => $query->where('r.file_status', $value),
            'lifecycle' => $query->whereExists(fn (Builder $notices) => $notices
                ->select(DB::raw(1))
                ->from('psg_zenodo_notices as n')
                ->whereColumn('n.submission_id', 's.submission_id')
                ->where('n.status', 'active')
                ->when($value === 'retracted', fn (Builder $q) => $q->where('n.type', 'retraction_notice'))
                ->when($value === 'corrected', fn (Builder $q) => $q->whereIn('n.type', ['minor_correction', 'major_correction', 'correction_notice']))),
            'versions' => $value === 'many'
                ? $query->where('p.version', '>', 1)
                : $query->where('p.version', '=', 1),
            'search' => ctype_digit($value) && strlen($value) < 12
                ? $query->where('s.submission_id', (int) $value)
                : $query->where(fn (Builder $q) => $q
                    ->whereRaw('lower(d.doi) like ?', [$like])
                    ->orWhereExists(fn (Builder $titles) => $titles
                        ->select(DB::raw(1))
                        ->from('publication_settings as ps')
                        ->whereColumn('ps.publication_id', 'p.publication_id')
                        ->where('ps.setting_name', 'title')
                        ->whereRaw('lower(ps.setting_value) like ?', [$like]))),
            default => null,
        };
    }

    private function filterProvider(Builder $query, string $provider, ?string $ownPrefix): void
    {
        $prefixes = ['zenodo' => '10.5281/%', 'zenodo_sandbox' => '10.5072/zenodo.%', 'crossref' => $ownPrefix ? $ownPrefix . '/%' : null];
        if ($provider === 'none') {
            $query->whereNull('d.doi_id');
        } elseif ($provider === 'other') {
            $query->whereNotNull('d.doi_id');
            foreach (array_filter($prefixes) as $prefix) {
                $query->where('d.doi', 'not like', $prefix);
            }
        } else {
            $query->where('d.doi', 'like', $prefixes[$provider] ?? '');
        }
    }
}
