<?php

/**
 * @file plugins/generic/psgZenodo/classes/security/Redactor.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Makes text from outside safe to store and show: no secrets, no markup, no control characters, limited length.
 */


namespace APP\plugins\generic\psgZenodo\classes\security;

class Redactor
{
    public const MASK = '[redacted]';

    /** Array keys whose values are secrets */
    private const SECRET_KEYS = '/token|secret|password|authorization|api_?key|ciphertext/i';

    /**
     * @param array<?string> $secrets Values that must not appear
     */
    public static function clean(string $text, int $limit = 1000, array $secrets = []): string
    {
        foreach (array_filter($secrets) as $secret) {
            $text = str_replace([$secret, rawurlencode($secret)], self::MASK, $text);
        }
        $text = preg_replace('/(Bearer\s+)[^\s"\'<>]+/i', '$1' . self::MASK, $text);
        $text = preg_replace('/((?:access_token|token|api_?key)["\']?\s*[=:]\s*["\']?)[^\s"\'&<>]+/i', '$1' . self::MASK, $text);
        $text = strip_tags(mb_scrub($text, 'UTF-8'));
        $text = trim(preg_replace('/[\p{C}\s]+/u', ' ', $text) ?? '');
        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - 1) . '…' : $text;
    }

    /**
     * Clean every string of a nested array, and mask values stored under a secret's name.
     */
    public static function cleanArray(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            $clean[$key] = match (true) {
                is_string($key) && preg_match(self::SECRET_KEYS, $key) && is_scalar($value) => self::MASK,
                is_array($value) => self::cleanArray($value),
                is_string($value) => self::clean($value),
                is_scalar($value), $value === null => $value,
                default => self::MASK,
            };
        }
        return $clean;
    }
}
