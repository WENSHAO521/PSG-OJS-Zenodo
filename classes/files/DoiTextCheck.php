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
use PKP\config\Config;
use PKP\search\SearchHelperParser;
use Throwable;

class DoiTextCheck
{
    public const FOUND = 'found';
    /** The text has another Zenodo DOI, most likely of an earlier reservation */
    public const OTHER = 'other';
    public const NOT_FOUND = 'not_found';
    /** The text of the file could not be read */
    public const UNKNOWN = 'unknown';

    /** Files larger than this are not searched. A PDF is read piece by piece, the others as a whole. */
    private const MAX_PDF = 2_000_000_000;
    private const MAX_TEXT = 20_000_000;

    private const PIECE = 1_000_000;
    /** Pieces overlap by more than a DOI with line breaks in it is long */
    private const OVERLAP = 500;
    /** Compressed parts of a PDF larger than this are images, and too many of them are not opened */
    private const MAX_PART = 5_000_000;
    private const MAX_PARTS = 2000;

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
        $isPdf = $extension === 'pdf';
        if ($file->size > ($isPdf ? self::MAX_PDF : self::MAX_TEXT)) {
            return self::UNKNOWN;
        }
        $isOther = false;
        foreach ($isPdf ? $this->pdfTexts($file) : $this->plainText($file) as $text) {
            $result = $this->search($text, $doi);
            if ($result === self::FOUND) {
                return $result;
            }
            $isOther = $isOther || $result === self::OTHER;
        }
        if ($isOther) {
            return self::OTHER;
        }
        // Without a converter, a PDF that does not show the DOI proves nothing: its text may be encoded
        return $isPdf && !$this->converted ? self::UNKNOWN : self::NOT_FOUND;
    }

    private function search(string $text, string $doi): string
    {
        // Line breaks inside a DOI are common in typeset text
        $compact = preg_replace('/\s+/', '', $text);
        $pattern = '#' . preg_quote($doi, '#') . '(?!\d)#i';
        if (preg_match($pattern, $text) || preg_match($pattern, $compact)) {
            return self::FOUND;
        }
        $expected = DoiIdentifier::prefix($doi);
        return preg_match('#' . preg_quote($expected, '#') . '/zenodo\.\d+#i', $compact) ? self::OTHER : self::NOT_FOUND;
    }

    /** @return iterable<string> */
    private function plainText(LocalFile $file): iterable
    {
        $stream = FileCollector::open($file);
        $content = stream_get_contents($stream);
        fclose($stream);
        yield html_entity_decode($content, ENT_QUOTES | ENT_HTML5);
    }

    /**
     * The text by the converter that OJS uses for its search index, when one is configured, together
     * with the links and uncompressed strings in the file itself.
     *
     * @return iterable<string>
     */
    private function pdfTexts(LocalFile $file): iterable
    {
        yield $this->converterText($file);
        foreach ([$this->pieces(...), $this->compressedParts(...)] as $read) {
            // Opened anew, because not every storage can go back to the start of a file
            $stream = FileCollector::open($file);
            try {
                yield from $read($stream);
            } finally {
                fclose($stream);
            }
        }
    }

    /**
     * @param resource $stream
     *
     * @return iterable<string>
     */
    private function pieces($stream): iterable
    {
        $end = '';
        while (($piece = (string) stream_get_contents($stream, self::PIECE)) !== '') {
            // A number that the piece cuts off could look like a shorter DOI: read on to where it ends
            while (ctype_digit(substr($piece, -1)) && ($next = (string) fread($stream, 1)) !== '') {
                $piece .= $next;
            }
            yield $end . $piece;
            $end = substr($piece, -self::OVERLAP);
        }
    }

    /**
     * Link targets are often in compressed object streams.
     *
     * @param resource $stream
     *
     * @return iterable<string>
     */
    private function compressedParts($stream): iterable
    {
        $buffer = '';
        $isInside = $isTooLarge = false;
        $count = 0;
        while ($count < self::MAX_PARTS && ($piece = (string) stream_get_contents($stream, self::PIECE)) !== '') {
            $buffer .= $piece;
            while ($count < self::MAX_PARTS) {
                if (!$isInside) {
                    if (!preg_match('/stream\r?\n/', $buffer, $match, PREG_OFFSET_CAPTURE)) {
                        $buffer = substr($buffer, -strlen("stream\r"));
                        break;
                    }
                    $buffer = substr($buffer, $match[0][1] + strlen($match[0][0]));
                    $isInside = true;
                    $isTooLarge = false;
                }
                $end = strpos($buffer, 'endstream');
                if ($end === false) {
                    if (strlen($buffer) > self::MAX_PART) {
                        $isTooLarge = true;
                        $buffer = substr($buffer, -strlen('endstrea'));
                    }
                    break;
                }
                if (!$isTooLarge) {
                    $count++;
                    $inflated = @gzuncompress(rtrim(substr($buffer, 0, $end), "\r\n"), self::MAX_PART);
                    // A last byte of the data that looks like a line end was cut off too
                    $inflated = $inflated === false ? @gzuncompress(substr($buffer, 0, $end), self::MAX_PART) : $inflated;
                    if ($inflated !== false && str_contains($inflated, 'doi')) {
                        yield $inflated;
                    }
                }
                $buffer = substr($buffer, $end + strlen('endstream'));
                $isInside = false;
            }
        }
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
        } catch (Throwable) {
            // A PDF the converter can not read is reported as unknown, also where the server does not allow popen()
        }
        $this->converted = trim($text) !== '';
        return $text;
    }
}
