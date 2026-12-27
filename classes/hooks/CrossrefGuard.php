<?php

/**
 * @file plugins/generic/psgZenodo/classes/hooks/CrossrefGuard.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The last line of defense: takes a job out of the queue that would send a Zenodo DOI to the journal's registration agency.
 */

namespace APP\plugins\generic\psgZenodo\classes\hooks;

use APP\plugins\generic\psgZenodo\classes\audit\AuditLogger;
use APP\plugins\generic\psgZenodo\classes\doi\DoiGuard;
use Closure;
use Illuminate\Queue\Events\JobProcessing;
use PKP\jobs\doi\DepositSubmission;
use Throwable;

class CrossrefGuard
{
    /**
     * Called before any job runs. OJS queues a deposit for each article that is selected on the DOI
     * page, whatever its DOI. A job that is deleted here is not run, and the others are not touched.
     */
    public function handle(JobProcessing $event): void
    {
        $payload = $event->job->payload();
        if (($payload['displayName'] ?? null) !== DepositSubmission::class) {
            return;
        }
        [$submissionId, $contextId] = $this->read($payload);
        if (!$submissionId || !app(DoiGuard::class)->hasZenodoDoi($submissionId)) {
            return;
        }
        $event->job->delete();
        app(AuditLogger::class)->log(
            $contextId,
            'crossref.blocked',
            'submission',
            $submissionId,
            outcome: AuditLogger::REFUSED
        );
    }

    /**
     * The properties of the job are protected and have no getters, so they are read from inside.
     *
     * @return array{?int, int}
     */
    private function read(array $payload): array
    {
        try {
            $job = unserialize($payload['data']['command'], ['allowed_classes' => true]);
            return Closure::bind(
                fn () => [$this->submissionId, (int) $this->context->getId()],
                $job,
                DepositSubmission::class
            )();
        } catch (Throwable $exception) {
            error_log('PSG Zenodo: a deposit job could not be read: ' . $exception->getMessage());
            return [null, 0];
        }
    }
}
