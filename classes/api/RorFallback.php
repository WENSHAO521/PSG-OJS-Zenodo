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

        $messages = [$exception->getMessage()];
        foreach ($exception->errors as $error) {
            // Some versions put the error under a specific metadata field instead of in the top-level message.
            if (preg_match('/^(?:metadata\.)?(?:(?:creators|contributors)\.(?:\d+\.)?affiliations|funding\.(?:\d+\.)?funder)(?:\.|$)/', $error['field'])) {
                array_push($messages, ...$error['messages']);
            }
        }
        $rejected = [];
        foreach ($messages as $message) {
            if (preg_match('~^(?:Zenodo answered 400: )?Invalid value (?:https://ror\.org/)?(0[0-9abcdefghjkmnpqrstvwxyz]{6}[0-9]{2})\.?$~i', trim($message), $match)) {
                $rejected[] = strtolower($match[1]);
            }
        }
        if (!$rejected) {
            return [];
        }

        $changed = [];
        foreach (['creators', 'contributors'] as $field) {
            foreach ($record['metadata'][$field] ?? [] as $index => $person) {
                foreach ($person['affiliations'] ?? [] as $position => $affiliation) {
                    if (self::canReplace($affiliation, $rejected)) {
                        $id = $affiliation['id'];
                        unset($record['metadata'][$field][$index]['affiliations'][$position]['id']);
                        $changed[] = $id;
                    }
                }
            }
        }
        foreach ($record['metadata']['funding'] ?? [] as $index => $funding) {
            $funder = $funding['funder'] ?? [];
            if (self::canReplace($funder, $rejected)) {
                $id = $funder['id'];
                unset($record['metadata']['funding'][$index]['funder']['id']);
                $changed[] = $id;
            }
        }

        return array_values(array_unique($changed));
    }

    private static function canReplace(array $entry, array $rejected): bool
    {
        return isset($entry['id'], $entry['name'])
            && is_string($entry['id'])
            && is_string($entry['name'])
            && trim($entry['name']) !== ''
            && in_array(strtolower($entry['id']), $rejected, true);
    }
}
