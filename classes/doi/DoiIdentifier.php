<?php

/**
 * @file plugins/generic/psgZenodo/classes/doi/DoiIdentifier.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Reads DOIs: normal form, provider and Zenodo record id. A prefix it does not know is never treated as invalid.
 */

namespace APP\plugins\generic\psgZenodo\classes\doi;

use APP\plugins\generic\psgZenodo\classes\state\DoiProvider;
use APP\plugins\generic\psgZenodo\classes\state\Environment;

class DoiIdentifier
{
    private const PATTERN = '10\.\d{4,9}(?:\.\d+)*/[^\s"<>]+';

    /**
     * A DOI without its resolver address, or null when the text is not a DOI.
     */
    public static function normalize(?string $text): ?string
    {
        $text = trim((string) $text);
        $text = preg_replace('#^(?:https?://(?:dx\.|www\.)?doi\.org/|doi:\s*)#i', '', $text);
        return preg_match('#^' . self::PATTERN . '$#', $text) ? $text : null;
    }

    /**
     * DOIs are case insensitive.
     */
    public static function same(?string $one, ?string $other): bool
    {
        $one = self::normalize($one);
        $other = self::normalize($other);
        return $one !== null && $other !== null && strcasecmp($one, $other) === 0;
    }

    /**
     * The first DOI written out in a text, such as a reference.
     */
    public static function findInText(string $text): ?string
    {
        if (!preg_match('#(?<![\w.])' . self::PATTERN . '#', $text, $match)) {
            return null;
        }
        $doi = rtrim($match[0], '.,;:\'’”');
        // A closing bracket belongs to the sentence unless it was opened inside the DOI
        foreach ([')' => '(', ']' => '[', '}' => '{'] as $close => $open) {
            while (str_ends_with($doi, $close) && substr_count($doi, $close) > substr_count($doi, $open)) {
                $doi = rtrim(substr($doi, 0, -1), '.,;:');
            }
        }
        return self::normalize($doi);
    }

    public static function prefix(string $doi): string
    {
        return strstr($doi, '/', true) ?: '';
    }

    /**
     * Who a DOI belongs to, going by its prefix.
     *
     * @param array<?string> $ownPrefixes The prefixes the group registers through Crossref
     */
    public static function provider(?string $doi, array $ownPrefixes = []): DoiProvider
    {
        $doi = self::normalize($doi);
        if ($doi === null) {
            return DoiProvider::None;
        }
        $prefix = self::prefix($doi);
        return match (true) {
            $prefix === Environment::Production->doiPrefix() => DoiProvider::Zenodo,
            $prefix === Environment::Sandbox->doiPrefix() && stripos($doi, '/zenodo.') !== false => DoiProvider::ZenodoSandbox,
            in_array($prefix, array_filter($ownPrefixes), true) => DoiProvider::Crossref,
            default => DoiProvider::Other,
        };
    }

    public static function isZenodo(?string $doi): bool
    {
        return in_array(self::provider($doi), [DoiProvider::Zenodo, DoiProvider::ZenodoSandbox], true);
    }

    /**
     * The id of the record that a Zenodo DOI names. Works for version DOIs and concept DOIs.
     */
    public static function zenodoRecordId(?string $doi): ?string
    {
        $doi = self::normalize($doi);
        return $doi !== null && preg_match('#^10\.(?:5281|5072)/zenodo\.(\d+)$#i', $doi, $match) ? $match[1] : null;
    }
}
