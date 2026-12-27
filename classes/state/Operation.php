<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/Operation.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The operations a job can carry out.
 */


namespace APP\plugins\generic\psgZenodo\classes\state;

enum Operation: string
{
    case Reserve = 'reserve';
    case Prepare = 'prepare';
    case Publish = 'publish';
    case Update = 'update';
    case Verify = 'verify';
    case Communities = 'communities';
    case NewVersion = 'new_version';
    case Match = 'match';

    /**
     * Whether the operation makes something public that can not be taken back.
     */
    public function isIrreversible(): bool
    {
        return $this === self::Publish;
    }
}
