<?php

/**
 * @file plugins/generic/psgZenodo/classes/files/FileCollector.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Finds the files of a published article that may be deposited, and takes their fingerprints.
 */

namespace APP\plugins\generic\psgZenodo\classes\files;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Support\Str;
use PKP\context\Context;
use PKP\db\DAORegistry;
use PKP\galley\Galley;
use PKP\submission\GenreDAO;
use PKP\submission\PKPSubmission;
use PKP\submissionFile\SubmissionFile;

class FileCollector
{
    /** Zenodo's limits: https://help.zenodo.org/docs/deposit/manage-files/ */
    public const MAX_FILES = 100;
    public const MAX_TOTAL = 50_000_000_000;

    /** What the content of a file with this extension has to look like */
    private const CONTENT = [
        'pdf' => '#^application/pdf$#',
        'html' => '#^text/#',
        'htm' => '#^text/#',
        'xml' => '#^(text/|application/xml)#',
        'zip' => '#^application/(zip|x-zip|octet-stream)#',
        'epub' => '#^application/(epub\+zip|zip|octet-stream)#',
        'png' => '#^image/png$#',
        'jpg' => '#^image/jpeg$#',
        'jpeg' => '#^image/jpeg$#',
    ];

    /** @var FileProblem[] */
    private array $problems = [];

    public function __construct(private readonly Settings $settings)
    {
    }

    /**
     * The files that may be deposited.
     *
     * Only what readers can already download from the published article is taken: the galleys,
     * and the images and styles that belong to an HTML galley. Files of the review and editing
     * stages are never looked at. Supplementary files and JATS XML are taken only when the
     * journal chose to.
     *
     * @return LocalFile[]
     */
    public function collect(Submission $submission, Publication $publication, Context $context): array
    {
        $this->problems = [];
        if ((int) $publication->getData('status') !== PKPSubmission::STATUS_PUBLISHED) {
            $this->problems[] = new FileProblem('notPublished', '');
            return [];
        }

        $files = [];
        $total = 0;
        foreach ($this->candidates($submission, $publication, $context) as [$submissionFile, $galley, $key, $name]) {
            $file = $this->fingerprint($submissionFile, $galley, $key);
            if (!$file) {
                continue;
            }
            // A page needs each of its images under the name it uses, even when two of them look the same
            $content = "{$file->sha256}/{$name}";
            if (isset($files[$content])) {
                $this->problems[] = new FileProblem('duplicate', $key, false);
                continue;
            }
            $files[$content] = $file;
            $total += $file->size;
        }

        if (!$files && !$this->isBlocked()) {
            $this->problems[] = new FileProblem('none', '');
        }
        if (count($files) > self::MAX_FILES) {
            $this->problems[] = new FileProblem('tooMany', '');
        }
        if ($total > self::MAX_TOTAL) {
            $this->problems[] = new FileProblem('tooLarge', '');
        }
        return array_values($files);
    }

    /**
     * What was found wrong by the last call of collect().
     *
     * @return FileProblem[]
     */
    public function problems(): array
    {
        return $this->problems;
    }

    public function isBlocked(): bool
    {
        return (bool) array_filter($this->problems, fn (FileProblem $problem) => $problem->isBlocking);
    }

    /**
     * @param LocalFile[] $files
     */
    public static function hash(array $files): string
    {
        $parts = array_map(fn (LocalFile $file) => $file->key . ':' . $file->sha256, $files);
        sort($parts);
        return hash('sha256', implode("\n", $parts));
    }

    /**
     * @return resource
     */
    public static function open(LocalFile $file)
    {
        return app()->get('file')->fs->readStream($file->path);
    }

    /**
     * @return iterable<array{SubmissionFile, ?Galley, string, string}> The file, its galley, its name on Zenodo, and the name other files refer to it by
     */
    private function candidates(Submission $submission, Publication $publication, Context $context): iterable
    {
        $contextId = $context->getId();
        /** @var GenreDAO $genreDao */
        $genreDao = DAORegistry::getDAO('GenreDAO');
        $keys = [];
        $unique = function (string $key) use (&$keys): string {
            $name = pathinfo($key, PATHINFO_FILENAME);
            $extension = pathinfo($key, PATHINFO_EXTENSION);
            for ($number = 2; isset($keys[strtolower($key)]); $number++) {
                $key = "{$name}-{$number}" . ($extension === '' ? '' : ".{$extension}");
            }
            $keys[strtolower($key)] = true;
            return $key;
        };

        $galleys = Repo::galley()->getCollector()->filterByPublicationIds([$publication->getId()])->getMany();
        foreach ($galleys as $galley) { /** @var Galley $galley */
            $fileId = $galley->getData('submissionFileId');
            // A galley can be a link to another site. Readers are sent there even when it has kept an earlier file.
            $submissionFile = $fileId && !$galley->getData('urlRemote') ? Repo::submissionFile()->get($fileId) : null;
            if (!$submissionFile || (int) $submissionFile->getData('fileStage') !== SubmissionFile::SUBMISSION_FILE_PROOF) {
                continue;
            }
            $genre = $submissionFile->getData('genreId') ? $genreDao->getById($submissionFile->getData('genreId')) : null;
            if ($genre?->getSupplementary() && !$this->settings->get($contextId, 'includeSupplementary')) {
                $this->problems[] = new FileProblem('supplementarySkipped', (string) $galley->getLabel(), false);
                continue;
            }
            yield [$submissionFile, $galley, $unique($this->name($submission, $publication, $context, $submissionFile, (string) $galley->getLabel())), ''];

            $dependents = Repo::submissionFile()->getCollector()
                ->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$submissionFile->getId()])
                ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])
                ->filterBySubmissionIds([$submission->getId()])
                ->includeDependentFiles()
                ->getMany();
            foreach ($dependents as $dependent) {
                // The HTML refers to these by name, so the name is kept
                $name = $this->safeName((string) $dependent->getLocalizedData('name'));
                yield [$dependent, $galley, $unique($name), $name];
            }
        }

        if ($this->settings->get($contextId, 'includeJats')) {
            $jats = Repo::submissionFile()->getCollector()
                ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_JATS])
                ->filterByAssoc(Application::ASSOC_TYPE_PUBLICATION, [$publication->getId()])
                ->filterBySubmissionIds([$submission->getId()])
                ->getMany();
            foreach ($jats as $submissionFile) {
                yield [$submissionFile, null, $unique($this->name($submission, $publication, $context, $submissionFile, 'jats')), ''];
            }
        }
    }

    private function fingerprint(SubmissionFile $submissionFile, ?Galley $galley, string $key): ?LocalFile
    {
        $path = (string) $submissionFile->getData('path');
        $fs = app()->get('file')->fs;
        if (!$path || !$fs->has($path)) {
            $this->problems[] = new FileProblem('missing', $key);
            return null;
        }

        $sha256 = hash_init('sha256');
        $md5 = hash_init('md5');
        $size = 0;
        $head = '';
        $stream = $fs->readStream($path);
        while (!feof($stream)) {
            $chunk = (string) fread($stream, 1 << 20);
            $head = $head === '' ? substr($chunk, 0, 1 << 16) : $head;
            hash_update($sha256, $chunk);
            hash_update($md5, $chunk);
            $size += strlen($chunk);
        }
        fclose($stream);

        if ($size === 0) {
            $this->problems[] = new FileProblem('empty', $key);
            return null;
        }
        $detected = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($head);
        $expected = self::CONTENT[strtolower(pathinfo($key, PATHINFO_EXTENSION))] ?? null;
        if ($expected && !preg_match($expected, $detected)) {
            $this->problems[] = new FileProblem('contentMismatch', $key);
            return null;
        }
        return new LocalFile(
            $submissionFile->getId(),
            $galley?->getId(),
            $path,
            $key,
            (string) $submissionFile->getData('mimetype') ?: $detected,
            $size,
            hash_final($sha256),
            hash_final($md5)
        );
    }

    /**
     * A name that says what the file is, whatever the author's file was called: "jnl-123-v1-pdf.pdf".
     */
    private function name(Submission $submission, Publication $publication, Context $context, SubmissionFile $file, string $label): string
    {
        $extension = strtolower(pathinfo((string) $file->getData('path'), PATHINFO_EXTENSION));
        $parts = [$context->getPath(), $submission->getId(), 'v' . ($publication->getData('version') ?: 1), Str::slug($label) ?: 'file'];
        return $this->safeName(implode('-', $parts) . ($extension === '' ? '' : ".{$extension}"));
    }

    private function safeName(string $name): string
    {
        $name = preg_replace('/[^\p{L}\p{N}._-]+/u', '-', $name) ?? '';
        $name = trim($name, '.-');
        return $name === '' ? 'file' : mb_strcut($name, -200);
    }
}
