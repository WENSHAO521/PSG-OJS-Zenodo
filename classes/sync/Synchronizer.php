<?php

/**
 * @file plugins/generic/psgZenodo/classes/sync/Synchronizer.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Carries out the operations on a record. Each one looks at Zenodo first, so that it can be repeated after any interruption.
 */

namespace APP\plugins\generic\psgZenodo\classes\sync;

use APP\plugins\generic\psgZenodo\classes\api\ApiException;
use APP\plugins\generic\psgZenodo\classes\api\ClientFactory;
use APP\plugins\generic\psgZenodo\classes\api\ErrorKind;
use APP\plugins\generic\psgZenodo\classes\api\ZenodoClient;
use APP\plugins\generic\psgZenodo\classes\community\CommunityService;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\doi\AssignmentService;
use APP\plugins\generic\psgZenodo\classes\doi\DoiIdentifier;
use APP\plugins\generic\psgZenodo\classes\doi\DoiResolver;
use APP\plugins\generic\psgZenodo\classes\doi\RoutingEngine;
use APP\plugins\generic\psgZenodo\classes\files\DoiTextCheck;
use APP\plugins\generic\psgZenodo\classes\files\FileCollector;
use APP\plugins\generic\psgZenodo\classes\files\FileProblem;
use APP\plugins\generic\psgZenodo\classes\files\FileReconciliation;
use APP\plugins\generic\psgZenodo\classes\files\FileSync;
use APP\plugins\generic\psgZenodo\classes\files\LocalFile;
use APP\plugins\generic\psgZenodo\classes\history\RecordMatcher;
use APP\plugins\generic\psgZenodo\classes\lifecycle\ManualTasks;
use APP\plugins\generic\psgZenodo\classes\metadata\MetadataMapper;
use APP\plugins\generic\psgZenodo\classes\metadata\MetadataSummary;
use APP\plugins\generic\psgZenodo\classes\models\DepositRecord;
use APP\plugins\generic\psgZenodo\classes\models\FileFingerprint;
use APP\plugins\generic\psgZenodo\classes\models\RecordVersion;
use APP\plugins\generic\psgZenodo\classes\queue\SyncQueue;
use APP\plugins\generic\psgZenodo\classes\state\DoiProvider;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;
use APP\plugins\generic\psgZenodo\classes\state\DoiStatus;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use APP\plugins\generic\psgZenodo\classes\state\FileStatus;
use APP\plugins\generic\psgZenodo\classes\state\LifecycleStatus;
use APP\plugins\generic\psgZenodo\classes\state\Operation;
use APP\plugins\generic\psgZenodo\classes\state\RecordStatus;
use APP\plugins\generic\psgZenodo\classes\state\WorkflowStatus;
use Carbon\Carbon;
use PKP\context\Context;

class Synchronizer
{
    /** How long to wait for Zenodo's search to show a draft whose creation got no answer */
    private const SEARCH_DELAY = 90;
    /** After five minutes of search-only recovery, ask a manager rather than risk another create. */
    private const SEARCH_LIMIT = 300;

    /** The states before publication, in order */
    private const PROGRESS = [
        WorkflowStatus::Pending, WorkflowStatus::DraftCreated, WorkflowStatus::DoiReserved, WorkflowStatus::DoiAssigned,
        WorkflowStatus::MetadataReady, WorkflowStatus::FilesReady, WorkflowStatus::ReadyToPublish,
    ];

    public function __construct(
        private readonly ClientFactory $clients,
        private readonly RecordStore $records,
        private readonly RoutingEngine $routing,
        private readonly AssignmentService $assignment,
        private readonly MetadataMapper $mapper,
        private readonly MetadataSummary $summary,
        private readonly FileCollector $files,
        private readonly FileSync $fileSync,
        private readonly DoiTextCheck $doiText,
        private readonly CommunityService $communities,
        private readonly RequestBuilder $bodies,
        private readonly ManualTasks $tasks,
        private readonly RecordMatcher $matcher,
        private readonly SyncQueue $queue,
        private readonly Settings $settings
    ) {
    }

    /**
     * @throws ApiException|NeedsReview|RetryLater
     */
    public function run(Operation $operation, DepositRecord $record, array $payload = []): void
    {
        $this->assertJobAllowed($record);
        $client = $this->clients->forContext($record->context_id, $record->environment);
        $client->guardWrites(function (string $method, string $path) use ($record, $operation) {
            $this->assertJobAllowed($record);
            if ($operation === Operation::Publish && !$record->isPublished() && $method === 'POST' && str_ends_with($path, '/actions/publish')) {
                // Last safe checkpoint; an already in-flight publication cannot be undone.
                $this->assertPublicationCurrent($record, Article::of($record));
            }
        });
        $client->observe(fn (string $method, string $path, ?int $status) => $this->records->history(
            $record,
            'api',
            message: "{$method} {$path}",
            httpStatus: $status
        ));
        $client->observeRorFallback(fn (array $ids) => $this->records->history(
            $record,
            'rorFallback',
            message: __('plugins.generic.psgZenodo.history.rorFallback', ['ids' => implode(', ', $ids)])
        ));
        if ($operation === Operation::Cancel) {
            $this->cancel($record, $client, is_string($payload['confirmedMissingDraftAt'] ?? null) ? $payload['confirmedMissingDraftAt'] : null);
            return;
        }
        // A job queued before an operator cancelled must not recreate the reservation.
        // An explicit later action moves the record back to Pending before queueing.
        if ($record->workflow_status === WorkflowStatus::Cancelled) {
            return;
        }

        $article = Article::of($record);
        match ($operation) {
            Operation::Reserve => $this->reserve($record, $article, $client),
            Operation::Prepare => $this->prepare($record, $article, $client),
            Operation::Publish => $this->publish($record, $article, $client),
            Operation::Update => $this->update($record, $article, $client, (bool) ($payload['replace'] ?? false)),
            Operation::Verify => $this->verify($record, $article, $client),
            Operation::Communities => $this->offerToCommunities($record, $article, $client),
            Operation::Match => $this->match($record, $article, $client, $payload),
        };
    }

    //
    // Operations
    //

    /**
     * Create the draft, have a DOI reserved for it and give the DOI to the article.
     */
    private function reserve(DepositRecord $record, Article $article, ZenodoClient $client): RemoteState
    {
        if ($record->isPrimary() && !$record->doi) {
            $decision = $this->routing->resolve($article->submission, $article->publication, $article->context);
            if ($decision->route !== DoiRoute::Zenodo) {
                throw new NeedsReview($decision->doi ? 'hasDoi' : 'notRouted', ['doi' => (string) $decision->doi]);
            }
        }

        $remote = $this->ensureDraft($record, $article, $client);
        if ($remote->isPublished()) {
            $this->settle($record, $article, $remote);
            return $remote;
        }
        if (!$record->isPrimary()) {
            return $remote;
        }

        $doi = $remote->doi();
        if (!$doi) {
            try {
                $remote = RemoteState::draft($client->reserveDoi($remote->id()));
            } catch (ApiException $exception) {
                if ($exception->kind !== ErrorKind::Invalid || !$exception->mentions('already exists')) {
                    throw $exception;
                }
                $remote = RemoteState::draft($client->getDraft($remote->id()));
            }
            $doi = $remote->doi();
        }
        if (!$doi) {
            throw new NeedsReview('noDoi');
        }
        // Also validate reservations in Sandbox when local DOI writeback is disabled.
        $expected = $record->environment === Environment::Production ? DoiProvider::Zenodo : DoiProvider::ZenodoSandbox;
        if (DoiIdentifier::provider($doi) !== $expected) {
            throw new NeedsReview('unexpectedDoi', ['doi' => $doi]);
        }
        if ($record->doi && !DoiIdentifier::same($record->doi, $doi)) {
            throw new NeedsReview('doiDiffers', ['doi' => $record->doi, 'remote' => $doi]);
        }
        if (!$record->doi) {
            $record->fill([
                'doi' => $doi,
                'doi_provider' => DoiIdentifier::provider($doi),
                'registration_agency' => DoiIdentifier::provider($doi)->registrationAgency(),
                'doi_status' => DoiStatus::Reserved,
                'reserved_at' => now(),
            ])->save();
        }
        $this->advance($record, WorkflowStatus::DoiReserved, $doi);

        if ($this->assignment->writesBack($record->environment)) {
            // An in-flight remote reservation may have completed after cancellation or locking.
            // Keep that reservation for recovery, but do not initiate a new local DOI assignment.
            $this->assertJobAllowed($record);
            $this->assignment->assign($record, $article);
            if ($record->doi_status === DoiStatus::Reserved) {
                $record->fill(['doi_status' => DoiStatus::Assigned, 'assigned_at' => now()])->save();
            }
            $this->advance($record, WorkflowStatus::DoiAssigned, $doi);
        }
        return $remote;
    }

    /**
     * Send the metadata, and the files once the article is published in OJS.
     */
    private function prepare(DepositRecord $record, Article $article, ZenodoClient $client): RemoteState
    {
        $remote = $this->reserve($record, $article, $client);
        if ($remote->isPublished()) {
            $this->update($record, $article->refreshed(), $client);
            return $remote;
        }
        $article = $article->refreshed();

        $body = $this->bodies->build($record, $article);
        $problems = $this->mapper->check($body, $article->publication);
        if ($problems['errors']) {
            throw new NeedsReview('metadata', ['fields' => $this->labels('metadata', $problems['errors'])]);
        }
        $remote = RemoteState::draft($client->updateDraft($remote->id(), $body + ['pids' => $this->pids($record, $remote)]));
        // Files are complained about until they are there, which is the next step
        $errors = array_filter($remote->errors(), fn (string $error) => !str_starts_with($error, 'files'));
        if ($errors) {
            throw new NeedsReview('metadataRefused', ['errors' => array_values($errors)]);
        }
        $record->fill(['metadata_hash' => MetadataMapper::hash($body)])->save();
        $this->advance($record, WorkflowStatus::MetadataReady);

        if (!$article->isPublished()) {
            // Nothing of an article that readers can not see yet leaves the site
            return $remote;
        }

        $files = $this->collect($record, $article);
        $record->fill(['file_status' => FileStatus::Uploading])->save();
        try {
            $this->fileSync->upload($record, $client, $remote->id(), $files);
        } catch (NeedsReview $exception) {
            $record->fill(['file_status' => $exception->reason === 'checksum' ? FileStatus::Mismatch : FileStatus::Blocked])->save();
            throw $exception;
        }
        $hash = FileCollector::hash($files);
        $isNewContent = $record->files_hash !== $hash;
        $record->fill(['file_status' => FileStatus::Verified, 'files_hash' => $hash]);
        // An additional copy keeps the DOI under which the article was published, often long after the file was made
        if ($record->isPrimary() && ($isNewContent || $record->doi_check === null)) {
            $record->fill([
                'doi_check' => $this->doiText->check($files, $record->doi),
                'doi_checked_at' => now(),
                'doi_checked_by' => null,
            ]);
        }
        $record->save();
        $this->advance($record, WorkflowStatus::FilesReady);
        $this->advance($record, WorkflowStatus::ReadyToPublish);
        return $remote;
    }

    /**
     * Publish the record. This registers the DOI and can not be undone.
     */
    private function publish(DepositRecord $record, Article $article, ZenodoClient $client): void
    {
        if (!$article->isPublished()) {
            throw new NeedsReview('notPublishedInOjs');
        }
        $remote = $this->prepare($record, $article, $client);
        if ($remote->isPublished()) {
            return;
        }
        // Verify local and remote bytes again after the potentially long upload. A withdrawal,
        // new galley or metadata revision must not be published from a stale prepared snapshot.
        $article = Article::of($record);
        $this->assertPublicationCurrent($record, $article);
        $files = $this->collect($record, $article);
        if ($record->files_hash !== FileCollector::hash($files)) {
            $record->fill(['file_status' => FileStatus::Changed])->save();
            throw new NeedsReview('articleChanged');
        }
        $different = $this->fileSync->draftDifferences($client->listDraftFiles($remote->id()), $files);
        if ($different) {
            $record->fill(['file_status' => FileStatus::Mismatch])->save();
            throw new NeedsReview('filesDiffer', ['files' => $different]);
        }
        $current = RemoteState::draft($client->getDraft($remote->id()));
        if (!DoiIdentifier::same($current->doi(), $remote->doi())) {
            throw new NeedsReview('doiDiffers', ['doi' => (string) $remote->doi(), 'remote' => (string) $current->doi()]);
        }
        if ($this->summary->isChanged($remote->data, $current->data)) {
            throw new NeedsReview('draftChanged');
        }
        // Make this fresh OJS read after the remote checks, immediately before the final write.
        $article = Article::of($record);
        $this->assertPublicationCurrent($record, $article);
        if ($this->assignment->writesBack($record->environment) && !DoiIdentifier::same($article->publication->getDoi(), $record->doi)) {
            throw new NeedsReview('doiNotInOjs', ['doi' => (string) $record->doi]);
        }
        $isDoiChecked = in_array($record->doi_check, [DoiTextCheck::FOUND, 'confirmed'], true);
        if ($record->isPrimary() && !$isDoiChecked && $this->settings->get($record->context_id, 'requireDoiCheck')) {
            throw new NeedsReview('doiCheck_' . $record->doi_check, ['doi' => $record->doi]);
        }

        // Saved before the call: if its answer is lost, the next attempt finds the record published
        $this->records->move($record, WorkflowStatus::Publishing);
        try {
            $published = RemoteState::published($client->publish($remote->id()));
        } catch (ApiException $exception) {
            if (in_array($exception->kind, [ErrorKind::Invalid, ErrorKind::Conflict], true)) {
                throw new NeedsReview('publishRefused', ['errors' => array_merge(
                    [$exception->getMessage()],
                    ...array_column($exception->errors, 'messages')
                )]);
            }
            throw $exception;
        }
        $this->settle($record, $article, $published);
    }

    private function assertPublicationCurrent(DepositRecord $record, Article $article): void
    {
        if (!$article->isPublished()) {
            throw new NeedsReview('notPublishedInOjs');
        }
        if ($record->metadata_hash !== MetadataMapper::hash($this->bodies->build($record, $article))) {
            throw new NeedsReview('articleChanged');
        }
    }

    private function assertJobAllowed(DepositRecord $record): void
    {
        $this->records->assertJobNotCancelled();
        if (!$this->settings->mayRunJob($record->context_id, $record->environment)) {
            throw new NeedsReview('environmentChanged');
        }
    }

    /**
     * Bring the metadata of a published record in line with OJS. Its files can not be changed.
     *
     * @param bool $isReplacing Whether to undo what was changed on Zenodo by hand, which only a person asks for
     */
    private function update(DepositRecord $record, Article $article, ZenodoClient $client, bool $isReplacing = false): void
    {
        $id = $record->zenodo_record_id ?? throw new NeedsReview('notPublished');
        $remote = RemoteState::observe($client, $id);
        if (!$remote->isPublished()) {
            $this->lost($record, $remote);
        }

        $body = $this->bodies->build($record, $article);
        $problems = $this->mapper->check($body, $article->publication);
        if ($problems['errors']) {
            throw new NeedsReview('metadata', ['fields' => $this->labels('metadata', $problems['errors'])]);
        }
        $hash = MetadataMapper::hash($body);
        if ($record->metadata_hash !== $hash || ($isReplacing && $this->summary->isChanged($body, $remote->data))) {
            $draft = RemoteState::draft($client->editRecord($id));
            $draft = RemoteState::draft($client->updateDraft($id, $body + ['pids' => ($draft->data['pids'] ?? []) ?: new \stdClass()]));
            if ($draft->errors()) {
                throw new NeedsReview('metadataRefused', ['errors' => $draft->errors()]);
            }
            $remote = RemoteState::published($client->publish($id));
            $record->fill(['metadata_hash' => $hash])->save();
            $this->records->history($record, 'update', message: __('plugins.generic.psgZenodo.history.metadataUpdated'));
        }
        $this->settle($record, $article, $remote);
        app(FileReconciliation::class)->check($record, $article);
    }

    /**
     * Check the published record, its files and its DOI.
     */
    private function verify(DepositRecord $record, Article $article, ZenodoClient $client): void
    {
        $id = $record->zenodo_record_id ?? throw new NeedsReview('notPublished');
        $remote = RemoteState::observe($client, $id);
        if (!$remote->isPublished()) {
            $this->lost($record, $remote);
        }
        $this->assertDoi($record, $remote);

        // A sandbox DOI is never registered, so there is nothing to look up
        if ($record->environment === Environment::Production && $record->doi) {
            $resolver = app(DoiResolver::class);
            if ($resolver->target($record->doi) === null) {
                $record->fill(['doi_status' => DoiStatus::Unresolved])->save();
                if (Carbon::now()->subDay()->greaterThan($record->published_at ?? now())) {
                    $this->tasks->open($record, ManualTasks::DOI_UNRESOLVED, ['doi' => $record->doi]);
                }
                throw new RetryLater(900, __('plugins.generic.psgZenodo.history.doiNotYet'));
            }
            $record->fill([
                'doi_status' => DoiStatus::Resolving,
                'registration_agency' => $resolver->agency($record->doi) ?? $record->registration_agency,
            ])->save();
            $this->tasks->settle($record, ManualTasks::DOI_UNRESOLVED);
        }

        // Names may differ on a record created by hand, but every file must be accounted for,
        // not merely each checksum that happened to be marked Verified earlier.
        // A record that was connected with other files than the article's has a task about that. Of
        // such a record only the files that were the same then can be missing now.
        $hasOtherFiles = $record->files_hash === null;
        $rows = $record->files()->get()->filter(fn (FileFingerprint $row) => !$hasOtherFiles || $row->status === FileStatus::Verified);
        $remoteFiles = $client->listRecordFiles($id);
        $different = $this->fileSync->storedDifferences($rows, $remoteFiles, !$hasOtherFiles);
        if ($different) {
            $record->fill(['file_status' => FileStatus::Mismatch])->save();
            throw new NeedsReview('filesDiffer', ['files' => $different]);
        }
        if ($hasOtherFiles && $article->isPublished()) {
            // The article may have got the file that Zenodo has in the meantime
            $files = $this->files->collect($article->submission, $article->publication, $article->context);
            if ($files && !$this->files->isBlocked()) {
                $stillDifferent = $this->fileSync->compare($record, $remoteFiles, $files);
                $this->fileSync->forgetOthers($record, $files);
                if (!$stillDifferent) {
                    $record->fill(['file_status' => FileStatus::Verified, 'files_hash' => FileCollector::hash($files)])->save();
                    $this->tasks->settle($record, ManualTasks::FILES_DIFFER);
                    $hasOtherFiles = false;
                }
            }
        }

        if (app(FileReconciliation::class)->check($record, Article::of($record))) {
            throw new NeedsReview('localFilesChanged');
        }
        if ($record->file_status === FileStatus::Mismatch) {
            $record->file_status = $hasOtherFiles ? FileStatus::Changed : FileStatus::Verified;
        }
        $record->fill(['verified_at' => now()])->save();
        if ($record->workflow_status !== WorkflowStatus::SyncRequired && $record->workflow_status !== WorkflowStatus::Retracted) {
            $this->records->move($record, WorkflowStatus::Verified);
        }
    }

    private function offerToCommunities(DepositRecord $record, Article $article, ZenodoClient $client): void
    {
        $id = $record->zenodo_record_id ?? throw new NeedsReview('notPublished');
        $remote = RemoteState::observe($client, $id);
        if (!$remote->isPublished()) {
            $this->lost($record, $remote);
        }
        $this->communities->synchronize(
            $record,
            $client,
            $this->routing->communities($article->submission, $article->publication, $record->context_id),
            $remote->data['parent']['communities']['ids'] ?? []
        );
    }

    /**
     * Give up a reservation. The draft is deleted on Zenodo and its DOI is lost for good.
     */
    private function cancel(DepositRecord $record, ZenodoClient $client, ?string $confirmedMissingDraftAt = null): void
    {
        if ($confirmedMissingDraftAt !== null && !$record->hasUncertainCreation()) {
            throw new NeedsReview('draftStateChanged');
        }
        if ($record->hasUncertainCreation()) {
            // The ordinary cancellation confirmation cannot clear an unresolved write. If a draft
            // is discovered, link it but require a fresh explicit cancellation of that known draft.
            if ($remote = $this->findUncertainDraft($record, $client)) {
                $this->adoptDraft($record, $remote);
                throw new NeedsReview('draftFoundForCancel');
            }
            if (!$this->creationSearchExpired($record) || $confirmedMissingDraftAt !== $record->create_attempted_at?->toIso8601String()) {
                throw new NeedsReview('draftUncertain');
            }
            $this->records->history($record, 'draftAbsenceConfirmed', message: __('plugins.generic.psgZenodo.history.draftAbsenceConfirmed'));
        }

        if ($record->remoteId()) {
            $remote = RemoteState::observe($client, $record->remoteId());
            if ($remote->isPublished()) {
                throw new NeedsReview('alreadyPublished', ['doi' => (string) $record->doi]);
            }
            if ($remote->isDraft()) {
                $client->deleteDraft($record->remoteId());
            }
        }
        if ($record->isPrimary() && $record->doi) {
            try {
                $this->assignment->withdraw($record, Article::of($record));
            } catch (NeedsReview $exception) {
                if ($exception->reason !== 'articleDeleted') {
                    throw $exception;
                }
            }
        }
        $record->files()->delete();
        $this->records->move($record, WorkflowStatus::Cancelled, (string) $record->doi, [
            'doi' => null,
            'doi_provider' => 'none',
            'doi_status' => DoiStatus::None,
            'registration_agency' => null,
            'zenodo_draft_id' => null,
            'zenodo_concept_id' => null,
            'zenodo_concept_doi' => null,
            'record_status' => RecordStatus::None,
            'file_status' => FileStatus::Pending,
            'metadata_hash' => null,
            'files_hash' => null,
            'doi_check' => null,
            'doi_checked_at' => null,
            'doi_checked_by' => null,
            'create_marker' => null,
            'create_attempted_at' => null,
            'reserved_at' => null,
            'assigned_at' => null,
        ]);
    }

    /**
     * Take over a record that the article already has on Zenodo. Nothing is changed there.
     */
    private function match(DepositRecord $record, Article $article, ZenodoClient $client, array $payload): void
    {
        $remote = $this->matcher->find($article, $client, $payload['recordId'] ?? null);
        if (!$remote) {
            throw new NeedsReview('noMatch', ['doi' => (string) $article->publication->getDoi()]);
        }
        $record->fill([
            'doi' => $article->publication->getDoi(),
            'doi_provider' => DoiIdentifier::provider(
                $article->publication->getDoi(),
                [$article->context->getData(Context::SETTING_DOI_PREFIX)]
            ),
        ])->save();
        $this->settle($record, $article, $remote, isMatch: true);

        $files = $this->files->collect($article->submission, $article->publication, $article->context);
        $remoteFiles = $client->listRecordFiles($remote->id());
        $different = $this->fileSync->compare($record, $remoteFiles, $files);
        $record->fill([
            'file_status' => $different || !$files ? FileStatus::Changed : FileStatus::Verified,
            'files_hash' => $different ? null : FileCollector::hash($files),
        ])->save();
        if ($different) {
            $describe = fn (string $name, int $size) => sprintf('%s (%s KB)', $name, number_format($size / 1024, 1, '.', ''));
            $this->tasks->open($record, ManualTasks::FILES_DIFFER, [
                'files' => array_map(
                    fn (LocalFile $file) => $describe($file->key, $file->size),
                    array_values(array_filter($files, fn (LocalFile $file) => in_array($file->key, $different, true)))
                ),
                'remote' => array_map(fn (array $file) => $describe((string) $file['key'], (int) ($file['size'] ?? 0)), $remoteFiles) ?: ['—'],
            ]);
        }
    }

    //
    // Steps
    //

    /**
     * The draft of a record: the known one, one whose creation got no answer, the next version of an
     * earlier record, or a new one, in that order.
     */
    private function ensureDraft(DepositRecord $record, Article $article, ZenodoClient $client): RemoteState
    {
        if ($id = $record->remoteId()) {
            $remote = RemoteState::observe($client, $id);
            if ($remote->isPublished() || $remote->isDraft()) {
                return $remote;
            }
            $this->lost($record, $remote);
        }

        if ($record->hasUncertainCreation()) {
            if ($remote = $this->findUncertainDraft($record, $client)) {
                return $this->adoptDraft($record, $remote);
            }
            // A negative search can be just an indexing delay, even minutes later. Never
            // issue a second POST merely because the previous attempt got no answer.
            if (!$this->creationSearchExpired($record)) {
                throw new RetryLater(self::SEARCH_DELAY, __('plugins.generic.psgZenodo.history.waitingForDraft'));
            }
            throw new NeedsReview('draftUncertain');
        }

        $previous = $record->isPrimary() ? $this->bodies->previousVersion($record, $article) : null;
        if ($previous) {
            // Zenodo gives back the same draft when this is asked twice
            return $this->adoptDraft($record, RemoteState::draft($client->newVersion($previous->zenodo_record_id)));
        }

        $marker = "urn:psg-ojs:{$this->settings->installationId()}:pub-{$record->publication_id}";
        $body = $this->bodies->build($record, $article);
        $body['metadata']['identifiers'] = [['scheme' => 'urn', 'identifier' => $marker]];
        $pids = $this->pids($record, null);
        $record->fill(['create_marker' => $marker, 'create_attempted_at' => now()])->save();
        try {
            $created = $client->createDraft($body + ['pids' => $pids]);
        } catch (NeedsReview $exception) {
            // The local write guard refused before the request (also before a fallback retry
            // after a definite 400), so there is no uncertain remote creation to reconcile.
            if (in_array($exception->reason, ['jobCancelled', 'environmentChanged'], true)) {
                $record->fill(['create_attempted_at' => null])->save();
            }
            throw $exception;
        } catch (ApiException $exception) {
            // Only known no-write outcomes can clear this marker. A timeout or gateway error
            // may conceal a successful creation, including on a ROR fallback request.
            if (!$exception->outcomeUnknown && (
                in_array($exception->status, [400, 401, 403, 422, 429], true)
                || ($exception->kind === ErrorKind::Transient && $exception->status === null)
            )) {
                $record->fill(['create_attempted_at' => null])->save();
            }
            throw $exception;
        }
        return $this->adoptDraft($record, RemoteState::draft($created));
    }

    private function creationSearchExpired(DepositRecord $record): bool
    {
        return $record->create_attempted_at !== null
            && !$record->create_attempted_at->copy()->addSeconds(self::SEARCH_LIMIT)->isFuture();
    }

    /** Search only. Multiple matches and stale search hits must never select an arbitrary draft. */
    private function findUncertainDraft(DepositRecord $record, ZenodoClient $client): ?RemoteState
    {
        if (!$record->create_marker) {
            throw new NeedsReview('draftUncertain');
        }
        $marker = addcslashes($record->create_marker, '"\\');
        $found = $client->searchOwnRecords("metadata.identifiers.identifier:\"{$marker}\"");
        $ids = array_values(array_unique(array_map(fn (array $item) => (string) ($item['id'] ?? ''), $found)));
        if (count($ids) > 1) {
            throw new NeedsReview('multipleDrafts', ['ids' => $ids]);
        }
        if (!$ids || $ids[0] === '') {
            return null;
        }
        $remote = RemoteState::observe($client, $ids[0]);
        return $remote->isDraft() || $remote->isPublished() ? $remote : null;
    }

    private function adoptDraft(DepositRecord $record, RemoteState $remote): RemoteState
    {
        $record->fill([
            'zenodo_draft_id' => $remote->id(),
            'zenodo_concept_id' => $remote->conceptId(),
            'zenodo_concept_doi' => $remote->conceptDoi(),
            'repository_url' => $remote->url(),
            'record_status' => RecordStatus::Draft,
        ])->save();
        if (!$record->isPrimary()) {
            $doi = Article::of($record)->publication->getData('doiObject');
            $provider = DoiIdentifier::provider($doi?->getData('doi'));
            $record->fill([
                'doi' => $doi?->getData('doi'),
                'doi_provider' => $provider,
                'doi_status' => DoiStatus::Assigned,
            ])->save();
        }
        $this->advance($record, WorkflowStatus::DraftCreated, $remote->id());
        return $remote;
    }

    /**
     * Record that Zenodo has published the record, on both sides. Repeating this changes nothing.
     */
    private function settle(DepositRecord $record, Article $article, RemoteState $remote, bool $isMatch = false): void
    {
        $isNew = !$record->isPublished();
        $record->fill([
            'zenodo_record_id' => $remote->id(),
            'zenodo_draft_id' => $remote->id(),
            'zenodo_concept_id' => $remote->conceptId() ?? $record->zenodo_concept_id,
            'zenodo_concept_doi' => $remote->conceptDoi() ?? $record->zenodo_concept_doi,
            'zenodo_version_doi' => $remote->doi(),
            'repository_url' => $remote->url() ?? $record->repository_url,
            'record_status' => RecordStatus::Published,
            'published_at' => $record->published_at ?? Carbon::parse($remote->data['created'] ?? 'now'),
            'ojs_status' => $article->isPublished() ? 'published' : 'unpublished',
        ]);
        if ($record->isPrimary() && !$record->doi) {
            $record->fill(['doi' => $remote->doi(), 'doi_provider' => DoiIdentifier::provider($remote->doi())]);
        }
        if (!$record->doi_status->isRegistered()) {
            $record->fill(['doi_status' => DoiStatus::Registered]);
        }
        $record->registration_agency ??= $record->doi_provider->registrationAgency();
        $record->save();

        RecordVersion::updateOrCreate(
            ['environment' => $record->environment, 'zenodo_record_id' => $remote->id()],
            [
                'record_id' => $record->getKey(),
                'publication_id' => $record->publication_id,
                'zenodo_concept_id' => $record->zenodo_concept_id,
                'version_doi' => $remote->doi(),
                'concept_doi' => $record->zenodo_concept_doi,
                'version_label' => $remote->data['metadata']['version'] ?? null,
                'files_hash' => $record->files_hash,
                'published_at' => $record->published_at,
            ]
        );

        // Stored first, checked second: whatever is wrong, the record must not be created again
        if (!$isMatch) {
            $this->assertDoi($record, $remote);
        }
        if ($record->isPrimary() && $this->assignment->writesBack($record->environment)) {
            $this->assignment->assign($record, $article);
            $this->assignment->markRegistered($record, $article->refreshed());
            $record->fill(['assigned_at' => $record->assigned_at ?? now()])->save();
        }

        if ($record->workflow_status === WorkflowStatus::Retracted) {
            return;
        }
        if ($isNew) {
            $this->records->move($record, WorkflowStatus::Published, $remote->doi());
        }
        // A retraction stays in sight: the record does not go back to "verified"
        $isRetracted = in_array($record->lifecycle_status, [LifecycleStatus::Retracted, LifecycleStatus::Withdrawn], true);
        $this->records->move($record, $isRetracted ? WorkflowStatus::Retracted : WorkflowStatus::VerificationPending);
        $this->queue->add(Operation::Verify, $record, delay: $isNew && !$isMatch ? 60 : 0);
        if (!$isMatch && $this->routing->communities($article->submission, $article->publication, $record->context_id)) {
            $this->queue->add(Operation::Communities, $record);
        }
    }

    //
    // Helpers
    //

    /**
     * The DOI part of the request. A draft that is saved without it would lose its reservation.
     */
    private function pids(DepositRecord $record, ?RemoteState $remote): array|\stdClass
    {
        if (!$record->isPrimary()) {
            $doi = Article::of($record)->publication->getDoi() ?? throw new NeedsReview('noDoi');
            return ['doi' => ['identifier' => $doi, 'provider' => 'external']];
        }
        $pids = $remote?->data['pids'] ?? [];
        // An empty array would become a list in JSON
        return $pids ?: new \stdClass();
    }

    /**
     * @return \APP\plugins\generic\psgZenodo\classes\files\LocalFile[]
     */
    private function collect(DepositRecord $record, Article $article): array
    {
        $files = $this->files->collect($article->submission, $article->publication, $article->context);
        if ($this->files->isBlocked()) {
            $record->fill(['file_status' => FileStatus::Blocked])->save();
            $blocking = array_filter($this->files->problems(), fn (FileProblem $problem) => $problem->isBlocking);
            throw new NeedsReview('files', ['problems' => array_map(
                fn (FileProblem $problem) => trim(__('plugins.generic.psgZenodo.file.' . $problem->code) . ' ' . $problem->file),
                array_values($blocking)
            )]);
        }
        foreach ($this->files->problems() as $problem) {
            $this->records->history($record, 'file', message: trim(__('plugins.generic.psgZenodo.file.' . $problem->code) . ' ' . $problem->file));
        }
        return $files;
    }

    private function assertDoi(DepositRecord $record, RemoteState $remote): void
    {
        $matches = DoiIdentifier::same($record->doi, $remote->doi()) || DoiIdentifier::same($record->doi, $remote->conceptDoi());
        if (!$matches) {
            throw new NeedsReview('doiDiffers', ['doi' => (string) $record->doi, 'remote' => (string) $remote->doi()]);
        }
    }

    /**
     * The remote record is gone. Creating another one would mean another DOI, so a person decides,
     * unless there was no DOI yet.
     */
    private function lost(DepositRecord $record, RemoteState $remote): void
    {
        $hadDoi = $record->doi_status !== DoiStatus::None;
        if ($hadDoi || $record->isPublished()) {
            $record->fill(['record_status' => $remote->status])->save();
            throw new NeedsReview($record->published_at ? 'recordGone' : 'draftGone', ['doi' => (string) $record->doi]);
        }
        $record->fill([
            'zenodo_draft_id' => null,
            'zenodo_concept_id' => null,
            'create_marker' => null,
            'create_attempted_at' => null,
            'record_status' => RecordStatus::None,
        ])->save();
    }

    /**
     * Move forward through the states before publication, never back. After an interruption any of them can follow.
     */
    private function advance(DepositRecord $record, WorkflowStatus $status, ?string $message = null): void
    {
        if ($record->workflow_status === WorkflowStatus::Publishing) {
            // The worker stopped before Zenodo published the draft: everything up to there was done
            $this->records->move($record, WorkflowStatus::ReadyToPublish);
        }
        $current = array_search($record->workflow_status, self::PROGRESS, true);
        if ($current === false || $current < array_search($status, self::PROGRESS, true)) {
            $this->records->move($record, $status, $message);
        }
    }

    private function labels(string $group, array $codes): array
    {
        return array_map(fn (string $code) => __("plugins.generic.psgZenodo.{$group}.{$code}"), $codes);
    }
}
