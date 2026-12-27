<?php

/**
 * @file plugins/generic/psgZenodo/classes/history/CsvFile.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Reads and writes the CSV files of the plugin. Cells that a spreadsheet would run as a formula are made harmless.
 */

namespace APP\plugins\generic\psgZenodo\classes\history;

use InvalidArgumentException;

class CsvFile
{
    private const MAX_ROWS = 5000;
    private const BOM = "\xEF\xBB\xBF";

    /**
     * @param string[] $columns
     * @param iterable<array<string, mixed>> $rows
     */
    public static function write(array $columns, iterable $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        // With this mark, spreadsheets read Chinese and Korean titles correctly
        fwrite($handle, self::BOM);
        fputcsv($handle, $columns, escape: '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn (string $column) => self::safe($row[$column] ?? ''), $columns), escape: '');
        }
        rewind($handle);
        $content = stream_get_contents($handle);
        fclose($handle);
        return $content;
    }

    /**
     * Read the assignment of Zenodo records to articles: a file with the columns submission_id and zenodo_record_id.
     *
     * @throws InvalidArgumentException With a code for the locale keys psgZenodo.csv.*
     *
     * @return array<int, string> Record ids by submission id
     */
    public static function readAssignments(string $content): array
    {
        $content = str_starts_with($content, self::BOM) ? substr($content, 3) : $content;
        if (!mb_check_encoding($content, 'UTF-8')) {
            throw new InvalidArgumentException('encoding');
        }
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);
        $header = array_map(fn ($name) => strtolower(trim((string) $name)), fgetcsv($handle, escape: '') ?: []);
        $articleColumn = array_search('submission_id', $header, true);
        $recordColumn = array_search('zenodo_record_id', $header, true);
        if ($articleColumn === false || $recordColumn === false) {
            throw new InvalidArgumentException('columns');
        }

        $assignments = [];
        for ($number = 0; ($row = fgetcsv($handle, escape: '')) !== false; $number++) {
            if ($number >= self::MAX_ROWS) {
                throw new InvalidArgumentException('tooLong');
            }
            $article = trim((string) ($row[$articleColumn] ?? ''));
            $record = trim((string) ($row[$recordColumn] ?? ''));
            if ($article === '' || $record === '') {
                continue;
            }
            if (!ctype_digit($article) || !preg_match('/^\d{1,20}$/', $record)) {
                throw new InvalidArgumentException('values');
            }
            $assignments[(int) $article] = $record;
        }
        fclose($handle);
        return $assignments;
    }

    private static function safe(mixed $value): string
    {
        $value = is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value;
        return preg_match('/^[=+\-@\t\r]/', $value) && !is_numeric($value) ? "'" . $value : $value;
    }
}
