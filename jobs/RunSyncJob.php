<?php

/**
 * @file plugins/generic/psgZenodo/jobs/RunSyncJob.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The job in OJS's queue. It carries only a number: the work and its state are in the plugin's own table.
 */

namespace APP\plugins\generic\psgZenodo\jobs;

use APP\plugins\generic\psgZenodo\classes\queue\JobExecutor;
use PKP\jobs\BaseJob;

class RunSyncJob extends BaseJob
{
    /** Retries are decided by JobExecutor */
    public $tries = 1;

    /** Large files take time to send */
    public int $timeout = 1200;

    public function __construct(protected int $syncJobId)
    {
        parent::__construct();
    }

    public function handle(): void
    {
        app(JobExecutor::class)->run($this->syncJobId);
    }
}
