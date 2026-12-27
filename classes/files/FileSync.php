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
            $wanted[$file->key] = true;
            $row = $this->row($record, $file);
            $entry = $remote[$file->key] ?? null;
            if (!$entry || !$file->matches($entry)) {
                if ($entry) {
                    $client->deleteDraftFile($draftId, $file->key);
                }
                $row->fill(['status' => FileStatus::Uploading])->save();
                $stream = FileCollector::open($file);
                try {
                    $entry = $client->uploadFile($draftId, $file->key, $stream, $file->size);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $row->fill(['status' => FileStatus::Uploaded, 'uploaded_at' => now()])->save();
            }
            $this->verify($row, $file, $entry);
        }

        // Files of earlier uploads only: a file someone added on Zenodo by hand is not ours to delete
        $rows = FileFingerprint::where('record_id', $record->getKey())->get();
        foreach ($rows as $row) {
            if (!isset($wanted[$row->remote_key])) {
                if (isset($remote[$row->remote_key])) {
                    $client->deleteDraftFile($draftId, $row->remote_key);
                }
                $row->delete();
                unset($remote[$row->remote_key]);
            }
        }
        $foreign = array_diff_key($remote, $wanted);
        if ($foreign) {
            throw new NeedsReview('foreignFiles', ['files' => array_keys($foreign)]);
        }
    }

    /**
     * Compare a published record's files with the article's, without changing anything.
     *
     * @param LocalFile[] $files
     *
     * @return string[] The names of files that are missing or different
     */
    public function compare(DepositRecord $record, array $remoteFiles, array $files): array
    {
        $byKey = $this->byKey($remoteFiles);
        $byChecksum = [];
        foreach ($remoteFiles as $entry) {
            $byChecksum[$entry['checksum'] ?? ''] = $entry;
        }
        $different = [];
        foreach ($files as $file) {
            // A record made by hand has its own file names, so the content decides
            $entry = $byChecksum['md5:' . $file->md5] ?? $byKey[$file->key] ?? null;
            $row = $this->row($record, $file);
            if ($entry && $file->matches($entry)) {
                $this->verify($row, $file, $entry);
            } else {
                $row->fill(['status' => FileStatus::Mismatch])->save();
                $different[] = $file->key;
            }
        }
        return $different;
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
