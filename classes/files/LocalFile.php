<?php

/**
 * @file plugins/generic/psgZenodo/classes/files/LocalFile.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A file of an article that may be deposited, with its fingerprint.
 */

namespace APP\plugins\generic\psgZenodo\classes\files;

final class LocalFile
{
    public function __construct(
        public readonly int $submissionFileId,
        public readonly ?int $galleyId,
        /** Path within the files directory of OJS */
        public readonly string $path,
        /** Name on Zenodo */
        public readonly string $key,
        public readonly string $mimetype,
        public readonly int $size,
        public readonly string $sha256,
        public readonly string $md5
    ) {
    }

    /**
     * Zenodo gives an MD5 checksum only, so the remote copy is compared by MD5 and size.
     */
    public function matches(array $remote): bool
    {
        return ($remote['status'] ?? 'completed') === 'completed'
            && ($remote['checksum'] ?? null) === 'md5:' . $this->md5
            && (int) ($remote['size'] ?? -1) === $this->size;
    }
}
