<?php

/**
 * @file plugins/generic/psgZenodo/classes/api/RorFallback.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Zenodo's local vocabulary may not yet contain a ROR known to OJS.
 */

namespace APP\plugins\generic\psgZenodo\classes\api;

class RorFallback
{
    /**
     * Remove only a ROR explicitly rejected by Zenodo, and only when the request already has a name.
     * A 400 is a definitive refusal, not a lost response. Other errors must not trigger a new write.
     * No change is made to OJS metadata, identifiers of people, DOIs, or other vocabulary fields.
     *
     * @return string[] ROR ids replaced in this request
     */
    public static function apply(array &$record, ApiException $exception): array
    {
        if ($exception->status !== 400 || $exception->kind !== ErrorKind::Invalid || $exception->outcomeUnknown) {
            return [];
        }

        // Collect each precise error path. A field-specific refusal must not remove the same ROR
        // from another creator, contributor or the separate funder vocabulary.
        $scoped = [];
        $hasField = false;
        foreach ($exception->errors as $error) {
            $field = preg_replace('/\[(\d+)\]/', '.$1', $error['field']);
            if ($field !== '' && $field !== 'metadata') {
                $hasField = true;
            }
            $scope = self::scope((string) $field);
            if ($scope === null) {
                continue;
            }
            foreach ($error['messages'] as $message) {
                if ($id = self::rejectedId($message)) {
                    $scoped[$id][] = $scope;
                }
            }
        }

        // Old Zenodo responses carry only "Invalid value <ROR>." Without an error path,
        // downgrade only if the ID occurs in one vocabulary; otherwise fail closed.
        if (!$hasField && ($id = self::rejectedId($exception->getMessage()))) {
            $scoped[$id] = [[]];
        }
        if (!$scoped && !$hasField) {
            foreach ($exception->errors as $error) {
                foreach ($error['messages'] as $message) {
                    if ($id = self::rejectedId($message)) {
                        $scoped[$id] = [[]];
                    }
                }
            }
        }

        $locations = [];
        foreach (['creators', 'contributors'] as $field) {
            foreach ($record['metadata'][$field] ?? [] as $index => $person) {
                foreach ($person['affiliations'] ?? [] as $position => $affiliation) {
                    if (is_string($affiliation['id'] ?? null)) {
                        $locations[strtolower($affiliation['id'])][] = [$field, $index, $position, $affiliation];
                    }
                }
            }
        }
        foreach ($record['metadata']['funding'] ?? [] as $index => $funding) {
            $funder = $funding['funder'] ?? [];
            if (is_string($funder['id'] ?? null)) {
                $locations[strtolower($funder['id'])][] = ['funding', $index, null, $funder];
            }
        }

        $changed = [];
        foreach ($scoped as $id => $scopes) {
            $entries = $locations[$id] ?? [];
            if (in_array([], $scopes, true)) {
                $vocabularies = array_unique(array_map(fn (array $entry) => $entry[0] === 'funding' ? 'funding' : 'affiliations', $entries));
                if (count($vocabularies) !== 1) {
                    continue;
                }
            }
            foreach ($entries as [$field, $index, $position, $entry]) {
                if (!self::hasName($entry) || !self::matches($scopes, $field, $index, $position)) {
                    continue;
                }
                if ($field === 'funding') {
                    unset($record['metadata']['funding'][$index]['funder']['id']);
                } else {
                    unset($record['metadata'][$field][$index]['affiliations'][$position]['id']);
                }
                $changed[] = $entry['id'];
            }
        }

        return array_values(array_unique($changed));
    }

    /** @return ?array{0: string, 1: ?int, 2: ?int} */
    private static function scope(string $field): ?array
    {
        if (preg_match('/^(?:metadata\.)?(creators|contributors)(?:\.(\d+))?\.affiliations(?:\.(\d+))?(?:\.id)?$/D', $field, $parts, PREG_UNMATCHED_AS_NULL)) {
            return [$parts[1], isset($parts[2]) ? (int) $parts[2] : null, isset($parts[3]) ? (int) $parts[3] : null];
        }
        if (preg_match('/^(?:metadata\.)?(funding)(?:\.(\d+))?\.funder(?:\.id)?$/D', $field, $parts, PREG_UNMATCHED_AS_NULL)) {
            return [$parts[1], isset($parts[2]) ? (int) $parts[2] : null, null];
        }
        return null;
    }

    private static function rejectedId(string $message): ?string
    {
        return preg_match('~^(?:Zenodo answered 400: )?Invalid value (?:https://ror\.org/)?(0[0-9abcdefghjkmnpqrstvwxyz]{6}[0-9]{2})\.?$~i', trim($message), $match)
            ? strtolower($match[1]) : null;
    }

    private static function matches(array $scopes, string $field, int $index, ?int $position): bool
    {
        foreach ($scopes as $scope) {
            if (!$scope || ($scope[0] === $field && ($scope[1] === null || $scope[1] === $index)
                && ($scope[2] === null || $scope[2] === $position))) {
                return true;
            }
        }
        return false;
    }

    private static function hasName(array $entry): bool
    {
        return isset($entry['name']) && is_string($entry['name']) && trim($entry['name']) !== '';
    }
}
