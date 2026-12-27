<?php

/**
 * @file plugins/generic/psgZenodo/classes/api/ErrorKind.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief What kind of failure an API call ended with, and so what may be done next.
 */


namespace APP\plugins\generic\psgZenodo\classes\api;

enum ErrorKind: string
{
    /** No answer, a timeout, or a 5xx. A later attempt may succeed. */
    case Transient = 'transient';
    case RateLimited = 'rate_limited';
    /** The token is missing, wrong or revoked */
    case Unauthorized = 'unauthorized';
    /** The token is valid but may not do this */
    case Forbidden = 'forbidden';
    case NotFound = 'not_found';
    case Gone = 'gone';
    case Conflict = 'conflict';
    /** Zenodo refused the data */
    case Invalid = 'invalid';
    /** The answer could not be understood */
    case Unexpected = 'unexpected';

    public static function fromStatus(int $status): self
    {
        return match (true) {
            $status === 429 => self::RateLimited,
            $status === 408, $status >= 500 => self::Transient,
            $status === 401 => self::Unauthorized,
            $status === 403 => self::Forbidden,
            $status === 404 => self::NotFound,
            $status === 410 => self::Gone,
            $status === 409, $status === 412 => self::Conflict,
            $status >= 400 => self::Invalid,
            default => self::Unexpected,
        };
    }

    public function isRetryable(): bool
    {
        return $this === self::Transient || $this === self::RateLimited;
    }
}
