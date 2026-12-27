<?php

/**
 * @file plugins/generic/psgZenodo/classes/files/FileProblem.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A file that may not be deposited, and the reason as a code for the locale keys psgZenodo.file.*
 */

namespace APP\plugins\generic\psgZenodo\classes\files;

final class FileProblem
{
    public function __construct(
        public readonly string $code,
        public readonly string $file,
        /** Whether publication must wait, or the file is only left out */
        public readonly bool $isBlocking = true
    ) {
    }

    public function toArray(): array
    {
        return ['code' => $this->code, 'file' => $this->file, 'blocking' => $this->isBlocking];
    }
}
