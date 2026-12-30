<?php

/**
 * @file plugins/generic/psgZenodo/classes/community/CommunityService.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Offers published records to communities and follows the review. Nothing here reads or changes a DOI.
 */

namespace APP\plugins\generic\psgZenodo\classes\community;

use APP\plugins\generic\psgZenodo\classes\api\ApiException;
use APP\plugins\generic\psgZenodo\classes\api\ErrorKind;
use APP\plugins\generic\psgZenodo\classes\api\ZenodoClient;
use APP\plugins\generic\psgZenodo\classes\lifecycle\ManualTasks;
use APP\plugins\generic\psgZenodo\classes\models\CommunitySubmission;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\state\CommunityStatus;

class CommunityService
{
    public function __construct(private readonly ManualTasks $tasks)
    {
    }

    /**
     * Look up a community by its id or the name in its address.
     *
     * @return ?array{id: string, slug: string, title: string, submissionPolicy: ?string} Null when there is none
     */
    public function find(ZenodoClient $client, string $slugOrId): ?array
    {
        try {
            $community = $client->getCommunity($slugOrId);
        } catch (ApiException $exception) {
            if ($exception->kind === ErrorKind::NotFound || $exception->kind === ErrorKind::Gone) {
                return null;
            }
            throw $exception;
        }
        return [
            'id' => (string) $community['id'],
            'slug' => (string) ($community['slug'] ?? $slugOrId),
            'title' => (string) ($community['metadata']['title'] ?? $slugOrId),
            'submissionPolicy' => $community['access']['record_submission_policy'] ?? null,
        ];
    }

    /**
     * Offer a published record to communities, and bring the state of each offer up to date.
     *
     * A record can be offered to several communities only after it is published, which also means
     * that a community's answer never decides whether the DOI is registered.
     *
     * @param string[] $communities Ids or names
     * @param string[] $includedIds The communities the record is in, as Zenodo gave them
     *
     * @return bool Whether an answer is still awaited
     */
    public function synchronize(DepositRecord $record, ZenodoClient $client, array $communities, array $includedIds): bool
    {
        foreach ($communities as $slugOrId) {
            $row = $record->communities()->where(
                fn ($query) => $query->where('community_id', $slugOrId)->orWhere('slug', $slugOrId)
            )->first();
            if ($row) {
                continue;
            }
            $community = $this->find($client, $slugOrId);
            $record->communities()->firstOrCreate(
                ['community_id' => $community['id'] ?? $slugOrId],
                [
                    'slug' => $community['slug'] ?? $slugOrId,
                    'status' => $community ? CommunityStatus::Pending : CommunityStatus::Failed,
                    'last_error' => $community ? null : __('plugins.generic.psgZenodo.community.unknown'),
                ]
            );
        }

        $isAwaited = false;
        foreach ($record->communities()->get() as $row) { /** @var CommunitySubmission $row */
            if (in_array($row->community_id, $includedIds, true)) {
                $row->fill(['status' => CommunityStatus::Accepted, 'last_error' => null, 'checked_at' => now()])->save();
            } elseif ($row->status === CommunityStatus::Pending) {
                $this->offer($record, $client, $row);
            } elseif ($row->status === CommunityStatus::Submitted) {
                $this->refresh($record, $client, $row);
            }
            $isAwaited = $isAwaited || $row->status === CommunityStatus::Submitted;
        }
        $record->fill(['community_status' => $this->summary($record)])->save();
        return $isAwaited;
    }

    /**
     * Offer the record again to a community that declined it or could not be reached.
     */
    public function resubmit(DepositRecord $record, CommunitySubmission $row): void
    {
        $row->fill(['status' => CommunityStatus::Pending, 'request_id' => null, 'last_error' => null])->save();
        $record->fill(['community_status' => $this->summary($record)])->save();
        $this->tasks->settle($record, ManualTasks::COMMUNITY_DECLINED);
    }

    private function offer(DepositRecord $record, ZenodoClient $client, CommunitySubmission $row): void
    {
        $row->attempts++;
        try {
            $answer = $client->addToCommunity($record->zenodo_record_id, $row->community_id);
        } catch (ApiException $exception) {
            if ($exception->kind->isRetryable()) {
                $row->save();
                throw $exception;
            }
            // An earlier try whose answer was lost shows up as "already"
            $isKnown = $exception->mentions('already');
            $row->fill([
                'request_id' => $isKnown ? $this->findRequest($record, $client, $row) : null,
                'status' => $isKnown ? CommunityStatus::Submitted : CommunityStatus::Failed,
                'last_error' => $isKnown ? null : $this->reason($exception),
                'checked_at' => now(),
            ])->save();
            return;
        }
        $result = $answer['processed'][0] ?? [];
        $row->fill([
            'request_id' => $result['request_id'] ?? null,
            'status' => CommunityStatus::fromRequest((string) ($result['request']['status'] ?? 'submitted')),
            'last_error' => null,
            'checked_at' => now(),
        ])->save();
    }

    private function refresh(DepositRecord $record, ZenodoClient $client, CommunitySubmission $row): void
    {
        // Without its number nobody would ever hear of the community's answer
        $row->request_id ??= $this->findRequest($record, $client, $row);
        if (!$row->request_id) {
            $row->fill([
                'status' => CommunityStatus::Failed,
                'last_error' => __('plugins.generic.psgZenodo.community.noRequest'),
                'checked_at' => now(),
            ])->save();
            return;
        }
        $request = $client->getRequest($row->request_id);
        $row->fill([
            'status' => CommunityStatus::fromRequest((string) ($request['status'] ?? 'submitted')),
            'checked_at' => now(),
        ])->save();
        if ($row->status === CommunityStatus::Declined) {
            $this->tasks->open($record, ManualTasks::COMMUNITY_DECLINED, ['community' => $row->slug]);
        }
    }

    /**
     * The number of the newest request to include the record in the community. An open one comes first.
     */
    private function findRequest(DepositRecord $record, ZenodoClient $client, CommunitySubmission $row): ?string
    {
        $requests = array_filter(
            $client->listRecordRequests($record->zenodo_record_id),
            fn (array $request) => ($request['receiver']['community'] ?? null) === $row->community_id
        );
        $open = array_filter($requests, fn (array $request) => $request['is_open'] ?? false);
        $request = reset($open) ?: reset($requests);
        return $request ? (string) $request['id'] : null;
    }

    /**
     * The state that needs attention most.
     */
    private function summary(DepositRecord $record): CommunityStatus
    {
        $statuses = $record->communities()->get()->pluck('status')->all();
        $order = [
            CommunityStatus::Failed, CommunityStatus::Declined, CommunityStatus::Expired, CommunityStatus::Cancelled,
            CommunityStatus::Pending, CommunityStatus::Submitted, CommunityStatus::Accepted,
        ];
        foreach ($order as $status) {
            if (in_array($status, $statuses, true)) {
                return $status;
            }
        }
        return CommunityStatus::None;
    }

    private function reason(ApiException $exception): string
    {
        $messages = array_merge(...array_column($exception->errors, 'messages') ?: [[]]);
        return mb_substr($messages ? implode(' ', $messages) : $exception->getMessage(), 0, 900);
    }
}
