<?php

/**
 * @file plugins/generic/psgZenodo/classes/api/ApiException.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A failed call to Zenodo.
 */


namespace APP\plugins\generic\psgZenodo\classes\api;

use RuntimeException;
use Throwable;

class ApiException extends RuntimeException
{
    /**
     * @param array<int, array{field: string, messages: string[]}> $errors
     * @param bool $outcomeUnknown The request may have been carried out although no answer arrived
     */
    public function __construct(
        public readonly ErrorKind $kind,
        string $message,
        public readonly ?int $status = null,
        public readonly array $errors = [],
        public readonly ?int $retryAfter = null,
        public readonly bool $outcomeUnknown = false,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $status ?? 0, $previous);
    }

    /**
     * A short code for the database, such as "http_429" or "no_response".
     */
    public function errorCode(): string
    {
        return $this->status ? 'http_' . $this->status : 'no_response';
    }

    /**
     * Whether any message, field errors included, contains a text.
     */
    public function mentions(string $text): bool
    {
        $all = $this->getMessage() . ' ' . json_encode($this->errors, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return stripos($all, $text) !== false;
    }
}
