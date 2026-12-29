<?php

/**
 * @file plugins/generic/psgZenodo/classes/metadata/MetadataSummary.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief A record in lines that a person can read, and what differs between two of them.
 *
 * Zenodo gives a record back with more than it was sent: the names of licenses and languages, or
 * the parts of a name put together. So lines are compared by what identifies them.
 */

namespace APP\plugins\generic\psgZenodo\classes\metadata;

class MetadataSummary
{
    /** What the plugin sends, in the order in which people look at it. Names are locale keys psgZenodo.field.* */
    public const FIELDS = [
        'title', 'titles', 'creators', 'contributors', 'description', 'descriptions', 'date', 'journal', 'publisher', 'rights',
        'access', 'subjects', 'languages', 'version', 'copyright', 'funding', 'references', 'related', 'dates', 'type', 'other',
    ];

    /** Metadata that has a field of its own above; all else on Zenodo is "other" */
    private const KNOWN = [
        'title', 'additional_titles', 'creators', 'contributors', 'description', 'additional_descriptions', 'publication_date',
        'publisher', 'rights', 'subjects', 'languages', 'version', 'copyright', 'funding', 'references', 'related_identifiers',
        'dates', 'resource_type',
    ];

    private const MAX_LENGTH = 3000;

    /**
     * The fields of a record that would be made.
     *
     * @return array<int, array{name: string, next: string[]}>
     */
    public function show(array $body): array
    {
        $fields = [];
        foreach ($this->lines($body) as $name => $lines) {
            if ($lines) {
                $fields[] = ['name' => $name, 'next' => array_values($lines)];
            }
        }
        return $fields;
    }

    /**
     * The fields of a record that is there, and what they would be.
     *
     * @param array $remote The record as the API gave it
     *
     * @return array<int, array{name: string, now: string[], next: string[], isChanged: bool}>
     */
    public function compare(array $body, array $remote): array
    {
        $next = $this->lines($body);
        $fields = [];
        foreach ($this->lines($remote) as $name => $lines) {
            if ($lines || $next[$name]) {
                $fields[] = [
                    'name' => $name,
                    'now' => array_values($lines),
                    'next' => array_values($next[$name]),
                    'isChanged' => array_map(strval(...), array_keys($lines)) !== array_map(strval(...), array_keys($next[$name])),
                ];
            }
        }
        return $fields;
    }

    public function isChanged(array $body, array $remote): bool
    {
        return in_array(true, array_column($this->compare($body, $remote), 'isChanged'), true);
    }

    /**
     * @return array<string, array<string, string>> By field, then by what identifies the line
     */
    private function lines(array $record): array
    {
        $metadata = $record['metadata'] ?? [];
        $lines = [
            'title' => $this->plain($metadata['title'] ?? null),
            'titles' => $this->each($metadata['additional_titles'] ?? [], fn (array $title) => $this->inLanguage($title, (string) ($title['title'] ?? ''))),
            'creators' => $this->each($metadata['creators'] ?? [], $this->person(...)),
            'contributors' => $this->each($metadata['contributors'] ?? [], $this->person(...)),
            'description' => $this->html($metadata['description'] ?? null),
            'descriptions' => $this->each($metadata['additional_descriptions'] ?? [], fn (array $description) => $this->inLanguage(
                $description,
                $this->text((string) ($description['description'] ?? ''))
            )),
            'date' => $this->plain($metadata['publication_date'] ?? null),
            'journal' => $this->journal(array_filter($record['custom_fields']['journal:journal'] ?? [])),
            'publisher' => $this->plain($metadata['publisher'] ?? null),
            'rights' => $this->each($metadata['rights'] ?? [], function (array $right) {
                $id = (string) ($right['id'] ?? $right['link'] ?? $this->name($right['title'] ?? ''));
                return [$id, isset($right['id']) ? strtoupper($id) : $id];
            }),
            'access' => $this->access($record['access'] ?? []),
            'subjects' => $this->each($metadata['subjects'] ?? [], fn (array $subject) => $this->same((string) ($subject['subject'] ?? $subject['id'] ?? ''))),
            'languages' => $this->each($metadata['languages'] ?? [], fn (array $language) => $this->same((string) ($language['id'] ?? ''))),
            'version' => $this->plain($metadata['version'] ?? null),
            'copyright' => $this->plain($metadata['copyright'] ?? null),
            'funding' => $this->each($metadata['funding'] ?? [], $this->funding(...)),
            'references' => $this->each($metadata['references'] ?? [], fn (array $reference) => $this->same((string) ($reference['reference'] ?? ''))),
            'related' => $this->each($metadata['related_identifiers'] ?? [], $this->relation(...)),
            'dates' => $this->each($metadata['dates'] ?? [], function (array $date) {
                $type = (string) ($date['type']['id'] ?? '');
                return ["{$type}|{$date['date']}", trim("{$date['date']} ({$type})")];
            }),
            'type' => $this->plain($metadata['resource_type']['id'] ?? null),
            'other' => $this->other($metadata, $record['custom_fields'] ?? []),
        ];
        return array_merge(array_flip(self::FIELDS), $lines);
    }

    //
    // One line
    //

    /**
     * @param callable(array): ?array{string, string} $line Gives what identifies an entry, and its text
     *
     * @return array<string, string>
     */
    private function each(array $entries, callable $line): array
    {
        $lines = [];
        foreach ($entries as $entry) {
            [$key, $text] = $line($entry);
            if ($text !== '') {
                $lines[$this->collapse($key)] = $text;
            }
        }
        return $lines;
    }

    private function plain(int|string|null $value): array
    {
        $value = trim((string) $value);
        return $value === '' ? [] : [$this->collapse($value) => $value];
    }

    private function same(string $value): array
    {
        return [$value, trim($value)];
    }

    /** Spaces around tags depend on who wrote the HTML, so none of them count */
    private function html(?string $value): array
    {
        $text = $this->text((string) $value);
        return $text === '' ? [] : [md5((string) preg_replace('/\s+/u', '', $text)) => mb_strimwidth($text, 0, self::MAX_LENGTH, '…')];
    }

    private function inLanguage(array $entry, string $text): array
    {
        $language = (string) ($entry['lang']['id'] ?? '');
        $type = (string) ($entry['type']['id'] ?? '');
        $isLong = isset($entry['description']);
        return [
            implode('|', [$type, $language, $isLong ? md5((string) preg_replace('/\s+/u', '', $text)) : $text]),
            $text === '' ? '' : mb_strimwidth($text, 0, self::MAX_LENGTH, '…') . ($language ? " ({$language})" : ''),
        ];
    }

    private function person(array $entry): array
    {
        $person = $entry['person_or_org'] ?? [];
        $parts = array_filter([$person['family_name'] ?? null, $person['given_name'] ?? null]);
        $name = $parts ? implode(', ', $parts) : (string) ($person['name'] ?? '');
        $orcid = null;
        foreach ($person['identifiers'] ?? [] as $identifier) {
            if (($identifier['scheme'] ?? '') === 'orcid') {
                $orcid = $identifier['identifier'];
            }
        }
        $affiliations = $entry['affiliations'] ?? [];
        $about = array_filter([
            $orcid ? "ORCID {$orcid}" : null,
            ...array_map($this->institution(...), $affiliations),
            $entry['role']['id'] ?? null,
        ]);
        return [
            implode('|', [$name, $orcid, $entry['role']['id'] ?? '', ...array_map(fn (array $affiliation) => $affiliation['id'] ?? $affiliation['name'] ?? '', $affiliations)]),
            $name . ($about ? ' (' . implode('; ', $about) . ')' : ''),
        ];
    }

    /** Show the identifier as well as the name so a ROR downgrade is visible in the preview. */
    private function institution(array $entry): string
    {
        $name = (string) ($entry['name'] ?? '');
        $id = (string) ($entry['id'] ?? '');
        if ($id === '') {
            return $name;
        }
        if ($name === '' || $name === $id) {
            return $id;
        }
        $label = preg_match('/^0[0-9abcdefghjkmnpqrstvwxyz]{6}[0-9]{2}$/iD', $id) ? 'ROR' : 'ID';
        return "{$name} ({$label}: {$id})";
    }

    private function funding(array $entry): array
    {
        $funder = $entry['funder'] ?? [];
        $award = (string) ($entry['award']['number'] ?? $this->name($entry['award']['title'] ?? ''));
        return [
            ($funder['id'] ?? $funder['name'] ?? '') . '|' . $award,
            trim($this->institution($funder) . ($award !== '' ? ", {$award}" : ''), ', '),
        ];
    }

    private function relation(array $entry): array
    {
        $relation = (string) ($entry['relation_type']['id'] ?? '');
        $identifier = (string) ($entry['identifier'] ?? '');
        $key = "plugins.generic.psgZenodo.relation.{$relation}";
        $label = __($key);
        return [
            strtolower("{$relation}|{$identifier}"),
            ($label === "##{$key}##" ? $this->name($entry['relation_type']['title'] ?? $relation) : $label) . ": {$identifier}",
        ];
    }

    private function journal(array $journal): array
    {
        if (!$journal) {
            return [];
        }
        $values = array_map(fn (string $name) => (string) ($journal[$name] ?? ''), ['title', 'volume', 'issue', 'pages', 'issn']);
        [$title, $volume, $issue, $pages, $issn] = $values;
        $number = $volume . ($issue !== '' ? "({$issue})" : '');
        return [implode('|', $values) => implode(', ', array_filter([$title, $number, $pages, $issn !== '' ? "ISSN {$issn}" : '']))];
    }

    private function access(array $access): array
    {
        $isOpen = ($access['record'] ?? 'public') === 'public' && ($access['files'] ?? 'public') === 'public';
        $until = !empty($access['embargo']['active']) ? (string) ($access['embargo']['until'] ?? '') : '';
        $kind = $isOpen ? 'open' : ($until !== '' ? 'until' : 'restricted');
        return ["{$kind}|{$until}" => __("plugins.generic.psgZenodo.access.{$kind}", ['date' => $until])];
    }

    /**
     * What someone filled in on Zenodo and OJS has no place for. An update takes it away.
     */
    private function other(array $metadata, array $customFields): array
    {
        $lines = [];
        $entries = array_diff_key($metadata, array_flip(self::KNOWN)) + array_diff_key($customFields, ['journal:journal' => true]);
        foreach (array_filter($entries) as $name => $value) {
            $values = [];
            $value = (array) $value;
            array_walk_recursive($value, function (mixed $part) use (&$values) {
                $values[] = (string) $part;
            });
            $lines["{$name}|" . json_encode($value)] = "{$name}: " . mb_strimwidth(implode(', ', array_filter($values)), 0, 300, '…');
        }
        return $lines;
    }

    //
    // Text
    //

    private function text(string $html): string
    {
        $html = (string) preg_replace('#<(/p|/li|/h\d|br)\b[^>]*>#i', '$0 ', $html);
        return $this->collapse(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }

    private function collapse(string $value): string
    {
        return trim((string) preg_replace('/[\s\x{A0}]+/u', ' ', $value));
    }

    /** A title in Zenodo's vocabularies is given in several languages */
    private function name(array|string $title): string
    {
        return is_array($title) ? (string) ($title['en'] ?? reset($title)) : $title;
    }
}
