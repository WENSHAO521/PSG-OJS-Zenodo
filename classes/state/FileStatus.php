<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/FileStatus.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief State of the files of a record, and of a single file.
 */


namespace APP\plugins\generic\psgZenodo\classes\state;

enum FileStatus: string
{
    case Pending = 'pending';
    case Uploading = 'uploading';
    case Uploaded = 'uploaded';
    /** The remote size and checksum match the local file */
    case Verified = 'verified';
    case Mismatch = 'mismatch';
    /** The local files changed after the record was published */
    case Changed = 'changed';
    case Blocked = 'blocked';
}
