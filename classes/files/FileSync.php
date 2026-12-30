<?php

/**
 * @file plugins/generic/psgZenodo/classes/files/FileSync.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Brings the files of a draft in line with the article's files. Every step can be repeated.
 */

namespace APP\plugins\generic\psgZenodo\classes\files;

use APP\plugins\generic\psgZenodo\classes\api\ZenodoClient;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\FileFingerprint;
use APP\plugins\generic\psgZenodo\classes\state\FileStatus;
use APP\plugins\generic\psgZenodo\classes\sync\NeedsReview;

class FileSync
{
    /**
     * Upload what is missing or different, and remove files this plugin uploaded that are no longer
     * part of the article. Only for drafts: the files of a published version are never touched.
     *
     * Zenodo has no resumable upload. A file that was interrupted is removed and sent again.
     *
     * @param LocalFile[] $files
     *
     * @throws NeedsReview
     */
    public function upload(DepositRecord $record, ZenodoClient $client, string $draftId, array $files): void
    {
        $remote = $this->byKey($client->listDraftFiles($draftId));
        $wanted = [];
        foreach ($files as $file) {
            $wanted[$file->key] = $file;
        }
        $previous = [];
        foreach (FileFingerprint::where('record_id', $record->getKey())->get() as $row) {
            $previous[$row->remote_key] = $row;
        }

        // Check all collisions before changing any remote file. A matching name (or a local
        // row created simply by observing the file) is not proof that it is ours to delete.
        $foreign = [];
        foreach ($remote as $key => $entry) {
            if (isset($wanted[$key]) && $wanted[$key]->matches($entry)) {
                continue;
            }
            if (!$this->mayReplace($previous[$key] ?? null, $entry)) {
                $foreign[] = $key;
            }
        }
        if ($foreign) {
            throw new NeedsReview('foreignFiles', ['files' => $foreign]);
        }

        foreach ($files as $file) {
            $wasUploading = ($previous[$file->key]->status ?? null) === FileStatus::Uploading;
            $row = $this->row($record, $file);
            $entry = $remote[$file->key] ?? null;
            if (!$entry || !$file->matches($entry)) {
                // Open the source before any destructive draft operation.
                $stream = FileCollector::open($file);
                try {
                    if ($entry) {
                        $this->deleteOwned($client, $draftId, $file->key, $previous[$file->key] ?? null);
                    }
                    $row->fill(['status' => FileStatus::Uploading])->save();
                    $entry = $client->uploadFile($draftId, $file->key, $stream, $file->size);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $row->fill(['status' => FileStatus::Uploaded, 'uploaded_at' => now()])->save();
            } elseif ($wasUploading && !$row->uploaded_at) {
                // The upload was committed but its answer was lost. The matching content is ours.
                $row->fill(['uploaded_at' => now()])->save();
            }
            $this->verify($row, $file, $entry);
        }

        foreach ($previous as $key => $row) {
            if (!isset($wanted[$key])) {
                if (isset($remote[$key])) {
                    $this->deleteOwned($client, $draftId, $key, $row);
                }
                $row->delete();
            }
        }
    }

    /** Re-read ownership just before deletion, in case a manual edit happened since preflight. */
    private function deleteOwned(ZenodoClient $client, string $draftId, string $key, ?FileFingerprint $row): void
    {
        $current = $this->byKey($client->listDraftFiles($draftId))[$key] ?? null;
        if ($current === null) {
            return;
        }
        if (!$this->mayReplace($row, $current)) {
            throw new NeedsReview('foreignFiles', ['files' => [$key]]);
        }
        $client->deleteDraftFile($draftId, $key);
    }

    /** Only a proven earlier upload or its interrupted upload may be replaced. */
    private function mayReplace(?FileFingerprint $row, array $entry): bool
    {
        if (!$row) {
            return false;
        }
        $isComplete = ($entry['status'] ?? 'completed') === 'completed';
        if ($row->status === FileStatus::Uploading) {
            // Upload was announced by this worker; a pending entry can be restarted. A
            // completed entry must have the expected bytes, not just the same name.
            if (!$isComplete) {
                return ($entry['status'] ?? null) === 'pending';
            }
            if (($entry['checksum'] ?? null) === 'md5:' . $row->md5 && (int) ($entry['size'] ?? -1) === $row->size) {
                return true;
            }
        }
        return $row->uploaded_at !== null && $isComplete && $row->remote_checksum !== null
            && ($entry['checksum'] ?? null) === $row->remote_checksum
            && (int) ($entry['size'] ?? -1) === $row->remote_size;
    }

    /** Check the actual remote draft just before the irreversible publication, without writing. */
    public function draftDifferences(array $remoteFiles, array $files): array
    {
        $remaining = $this->byKey($remoteFiles);
        $different = [];
        foreach ($files as $file) {
            if (!isset($remaining[$file->key]) || !$file->matches($remaining[$file->key])) {
                $different[] = $file->key;
            }
            unset($remaining[$file->key]);
        }
        return array_values(array_unique([...$different, ...array_keys($remaining)]));
    }

    /**
     * Compare a published record's files with the article's, without changing Zenodo.
     * Match each remote file at most once; extra remote files are also differences.
     *
     * @param LocalFile[] $files
     *
     * @return string[] The names of files that are missing, different or extra
     */
    public function compare(DepositRecord $record, array $remoteFiles, array $files): array
    {
        $remaining = $this->byKey($remoteFiles);
        $different = [];
        foreach ($files as $file) {
            // A record made by hand may use different names. For duplicates, consume a distinct
            // remote entry for each local file, preferring the exact name.
            $entry = $this->takeMatch($remaining, $file->key, fn (array $entry) => $file->matches($entry));
            $row = $this->row($record, $file);
            if ($entry !== null) {
                $this->verify($row, $file, $entry);
            } else {
                $row->fill(['status' => FileStatus::Mismatch])->save();
                $different[] = $file->key;
            }
        }
        return array_values(array_unique([...$different, ...array_keys($remaining)]));
    }

    /**
     * Drop what is known about files the article does not have any more.
     *
     * @param LocalFile[] $files
     */
    public function forgetOthers(DepositRecord $record, array $files): void
    {
        FileFingerprint::where('record_id', $record->getKey())
            ->whereNotIn('remote_key', array_map(fn (LocalFile $file) => $file->key, $files))
            ->delete();
    }

    /** Verify a published record against the previously recorded local bytes, including extras if all files are known. */
    public function storedDifferences(iterable $rows, array $remoteFiles, bool $isComplete = true): array
    {
        $remaining = $this->byKey($remoteFiles);
        $different = [];
        foreach ($rows as $row) {
            $entry = $this->takeMatch($remaining, $row->remote_key, fn (array $entry) =>
                ($entry['status'] ?? 'completed') === 'completed'
                && ($entry['checksum'] ?? null) === 'md5:' . $row->md5
                && (int) ($entry['size'] ?? -1) === $row->size);
            if ($entry === null) {
                $different[] = $row->remote_key;
            }
        }
        return array_values(array_unique([...$different, ...($isComplete ? array_keys($remaining) : [])]));
    }

    /** @param callable(array): bool $matches */
    private function takeMatch(array &$remaining, string $key, callable $matches): ?array
    {
        if (isset($remaining[$key]) && $matches($remaining[$key])) {
            $entry = $remaining[$key];
            unset($remaining[$key]);
            return $entry;
        }
        foreach ($remaining as $remoteKey => $entry) {
            if ($matches($entry)) {
                unset($remaining[$remoteKey]);
                return $entry;
            }
        }
        return null;
    }

    private function verify(FileFingerprint $row, LocalFile $file, array $entry): void
    {
        $isSame = $file->matches($entry);
        $row->fill([
            'remote_checksum' => $entry['checksum'] ?? null,
            'remote_size' => $entry['size'] ?? null,
            'status' => $isSame ? FileStatus::Verified : FileStatus::Mismatch,
            'verified_at' => $isSame ? now() : null,
        ])->save();
        if (!$isSame) {
            throw new NeedsReview('checksum', ['file' => $file->key]);
        }
    }

    private function row(DepositRecord $record, LocalFile $file): FileFingerprint
    {
        $row = FileFingerprint::firstOrNew([
            'record_id' => $record->getKey(),
            'remote_key_hash' => hash('sha256', $file->key),
        ]);
        $isChanged = $row->exists && $row->sha256 !== $file->sha256;
        $row->fill([
            'submission_file_id' => $file->submissionFileId,
            'galley_id' => $file->galleyId,
            'remote_key' => $file->key,
            'mimetype' => $file->mimetype,
            'size' => $file->size,
            'sha256' => $file->sha256,
            'md5' => $file->md5,
        ] + (!$row->exists || $isChanged ? ['status' => FileStatus::Pending] : []))->save();
        return $row;
    }

    private function byKey(array $entries): array
    {
        return array_column($entries, null, 'key');
    }
}
