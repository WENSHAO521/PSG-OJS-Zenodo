<?php

/**
 * @file plugins/generic/psgZenodo/classes/files/DoiTextCheck.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Looks for the reserved DOI in the text of the galleys. It only reads: a wrong DOI is for the typesetter to correct.
 */

namespace APP\plugins\generic\psgZenodo\classes\files;

use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use Exception;
use PKP\config\Config;
use PKP\search\SearchHelperParser;

class DoiTextCheck
{
    public const FOUND = 'found';
    /** The text has another Zenodo DOI, most likely of an earlier reservation */
    public const OTHER = 'other';
    public const NOT_FOUND = 'not_found';
    /** The text of the file could not be read */
    public const UNKNOWN = 'unknown';

    /** Files larger than this are not searched */
    private const MAX_SIZE = 100_000_000;

    /** Whether a converter gave the text of the last PDF */
    private bool $converted = false;

    /**
     * The result for all PDF, HTML and XML files together: the worst single one.
     *
     * @param LocalFile[] $files
     */
    public function check(array $files, string $doi): string
    {
        $results = [];
        foreach ($files as $file) {
            $extension = strtolower(pathinfo($file->key, PATHINFO_EXTENSION));
            if (in_array($extension, ['pdf', 'html', 'htm', 'xml'], true)) {
                $results[] = $this->checkFile($file, $extension, $doi);
            }
        }
        foreach ([self::OTHER, self::NOT_FOUND, self::UNKNOWN, self::FOUND] as $result) {
            if (in_array($result, $results, true)) {
                return $result;
            }
        }
        return self::UNKNOWN;
    }

    private function checkFile(LocalFile $file, string $extension, string $doi): string
    {
        if ($file->size > self::MAX_SIZE) {
            return self::UNKNOWN;
        }
        $stream = FileCollector::open($file);
        $content = stream_get_contents($stream);
        fclose($stream);

        $isPdf = $extension === 'pdf';
        $text = $isPdf ? $this->pdfText($file, $content) : html_entity_decode($content, ENT_QUOTES | ENT_HTML5);
        // Line breaks inside a DOI are common in typeset text
        $compact = preg_replace('/\s+/', '', $text);
        $pattern = '#' . preg_quote($doi, '#') . '(?!\d)#i';
        if (preg_match($pattern, $text) || preg_match($pattern, $compact)) {
            return self::FOUND;
        }
        $expected = DoiIdentifier::prefix($doi);
        if (preg_match('#' . preg_quote($expected, '#') . '/zenodo\.\d+#i', $compact)) {
            return self::OTHER;
        }
        // Without a converter, a PDF that does not show the DOI proves nothing: its text may be encoded
        return $isPdf && !$this->converted ? self::UNKNOWN : self::NOT_FOUND;
    }

    /**
     * The text by the converter that OJS uses for its search index, when one is configured, together
     * with the links and uncompressed strings in the file itself.
     */
    private function pdfText(LocalFile $file, string $content): string
    {
        $text = $this->converterText($file);
        $text .= $content;
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $content, $matches)) {
            foreach (array_slice($matches[1], 0, 2000) as $stream) {
                // Link targets are often in compressed object streams
                $inflated = @gzuncompress($stream, 5_000_000);
                if ($inflated !== false && str_contains($inflated, 'doi')) {
                    $text .= $inflated;
                }
            }
        }
        return $text;
    }

    /**
     * The converter is the one an administrator set in config.inc.php for OJS's search index.
     */
    private function converterText(LocalFile $file): string
    {
        $this->converted = false;
        $localPath = rtrim((string) Config::getVar('files', 'files_dir'), '/') . '/' . $file->path;
        if (!Config::getVar('search', 'index[application/pdf]') || !is_file($localPath)) {
            return '';
        }
        $text = '';
        try {
            $parser = new SearchHelperParser('application/pdf', $localPath);
            $parser->open();
            while (($line = $parser->read()) !== false) {
                $text .= $line;
            }
            $parser->close();
        } catch (Exception) {
            // A PDF the converter can not read is reported as unknown
        }
        $this->converted = trim($text) !== '';
        return $text;
    }
}
