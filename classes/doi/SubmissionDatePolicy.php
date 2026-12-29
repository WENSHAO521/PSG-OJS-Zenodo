<?php

/**
 * @file plugins/generic/psgZenodo/classes/doi/SubmissionDatePolicy.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Apply a policy transition to the original OJS submission date, not publication or payment.
 */

namespace APP\plugins\generic\psgZenodo\classes\doi;

use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use DateTimeInterface;

final class SubmissionDatePolicy
{
    public static function validDate(mixed $date): bool
    {
        return is_string($date)
            && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    /**
     * OJS stores dateSubmitted as a database calendar timestamp. Do not convert it using
     * the publication date, browser timezone, current time or last edit date.
     */
    public static function submissionDay(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            $day = $value->format('Y-m-d');
            return self::validDate($day) ? $day : null;
        }
        if (!is_string($value) || !preg_match('/^([0-9]{4}-[0-9]{2}-[0-9]{2})(?:[ T](?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9](?:\.[0-9]+)?(?:Z|[+-][0-9]{2}:[0-9]{2})?)?$/D', $value, $parts)) {
            return null;
        }
        return self::validDate($parts[1]) ? $parts[1] : null;
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function route(DoiRoute $configured, array $options, mixed $dateSubmitted): DoiRoute
    {
        $effectiveFrom = $options['effectiveFrom'] ?? null;
        if ($effectiveFrom === null || $effectiveFrom === '') {
            return $configured;
        }
        $prior = $options['priorRoute'] ?? null;
        $priorRoute = is_string($prior) ? DoiRoute::tryFrom($prior) : null;
        $day = self::submissionDay($dateSubmitted);
        // Uncertain eligibility must not silently mint a DOI on either provider.
        if (!self::validDate($effectiveFrom) || $priorRoute === null || $day === null) {
            return DoiRoute::Manual;
        }
        return $day < $effectiveFrom ? $priorRoute : $configured;
    }
}
