<?php

/**
 * @file plugins/generic/psgZenodo/classes/migration/SchemaMigration.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Creates and upgrades the plugin's tables. Runs more than once, so each step checks what is already there.
 */

namespace APP\plugins\generic\psgZenodo\classes\migration;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PKP\submission\PKPSubmission;
use Throwable;

/** @phpstan-consistent-constructor */
class SchemaMigration extends Migration
{
    public const VERSION_TABLE = 'psg_zenodo_schema';

    /** Tables in the order they are created */
    public const TABLES = [
        'psg_zenodo_policies',
        'psg_zenodo_connections',
        'psg_zenodo_records',
        'psg_zenodo_versions',
        'psg_zenodo_files',
        'psg_zenodo_communities',
        'psg_zenodo_jobs',
        'psg_zenodo_history',
        'psg_zenodo_notices',
        'psg_zenodo_tasks',
        'psg_zenodo_audit',
    ];

    /**
     * The upgrade steps, by schema version. Never edit a released step: add a new one.
     *
     * @return array<int, callable>
     */
    protected function steps(): array
    {
        return [
            1 => $this->createTables(...),
            2 => $this->checkAgain(...),
        ];
    }

    public function up(): void
    {
        if (!Schema::hasTable(self::VERSION_TABLE)) {
            Schema::create(self::VERSION_TABLE, function (Blueprint $table) {
                $table->comment('Schema versions of the PSG Zenodo plugin that have been applied.');
                $table->integer('version')->primary();
                $table->dateTime('applied_at');
            });
        }

        $applied = DB::table(self::VERSION_TABLE)->pluck('version')->map(fn ($version) => (int) $version)->all();
        foreach ($this->steps() as $version => $step) {
            if (in_array($version, $applied, true)) {
                continue;
            }
            $step();
            // Another request can have done the same step at the same time
            DB::table(self::VERSION_TABLE)->insertOrIgnore(['version' => $version, 'applied_at' => date('Y-m-d H:i:s')]);
        }
    }

    /**
     * Apply the steps that are new since the tables were created. OJS runs a plugin's migration when it installs
     * the plugin, and not when it upgrades one on the plugins page: there it only replaces the files.
     */
    public static function bringUpToDate(): void
    {
        $current = self::currentVersion();
        if ($current === 0 || $current >= static::latestVersion()) {
            return;
        }
        try {
            (new static())->up();
        } catch (Throwable $exception) {
            // The site goes on, the diagnostics page shows the open step, and the next request tries again
            error_log('PSG Zenodo: the tables could not be upgraded: ' . $exception->getMessage());
        }
    }

    /**
     * 1.2.2 marked published records for review when the plugin was paused, and each time it looked at a
     * record that had been connected with other files. The scheduled task looks at these once more.
     */
    protected function checkAgain(): void
    {
        DB::table('psg_zenodo_records')
            ->where('record_status', 'published')
            ->where('workflow_status', 'manual_review_required')
            ->where(fn ($query) => $query
                ->where('last_error_code', 'review_environmentChanged')
                ->orWhere(fn ($query) => $query->where('last_error_code', 'review_filesDiffer')->whereNull('files_hash')))
            ->update(['workflow_status' => 'doi_verification_pending', 'last_error_code' => null, 'last_error' => null, 'updated_at' => null]);
        // Records that were made for articles OJS had published before said the opposite
        DB::table('psg_zenodo_records')
            ->where('ojs_status', 'unpublished')
            ->where('record_status', '<>', 'published')
            ->whereIn('publication_id', fn ($query) => $query->select('publication_id')->from('publications')->where('status', PKPSubmission::STATUS_PUBLISHED))
            ->update(['ojs_status' => 'published']);
    }

    /**
     * Nothing is dropped. OJS does not call this when a plugin is deleted, and the DOIs, remote
     * record ids and audit log must outlive the plugin anyway. tools/uninstall.php removes the
     * tables when that is really wanted.
     */
    public function down(): void
    {
    }

    /**
     * The schema version in the database, or 0 when the tables have not been created.
     */
    public static function currentVersion(): int
    {
        return Schema::hasTable(self::VERSION_TABLE) ? (int) DB::table(self::VERSION_TABLE)->max('version') : 0;
    }

    public static function latestVersion(): int
    {
        return max(array_keys((new static())->steps()));
    }

    /**
     * Version 1
     */
    protected function createTables(): void
    {
        $this->create('psg_zenodo_policies', 'DOI routing policies of the group, journals, sections and articles.', function (Blueprint $table) {
            $table->bigIncrements('policy_id');
            $table->string('scope', 16);
            // The id of the journal, section or submission; 0 for the group
            $table->bigInteger('scope_id');
            // 0 for the group. Lets a journal's policies be listed without joins.
            $table->bigInteger('context_id');
            $table->string('doi_route', 16)->default('inherit');
            $table->string('automation_mode', 16)->default('inherit');
            $table->text('options')->nullable();
            $table->bigInteger('authorized_by')->nullable();
            $table->string('reason', 1000)->nullable();
            $table->timestamps();
            $table->unique(['scope', 'scope_id'], 'psg_zenodo_policies_scope');
            $table->index(['context_id'], 'psg_zenodo_policies_context');
        });

        $this->create('psg_zenodo_connections', 'Zenodo accounts, one per journal (0 for the group) and environment.', function (Blueprint $table) {
            $table->bigIncrements('connection_id');
            $table->bigInteger('context_id');
            $table->string('environment', 16);
            $table->text('token_ciphertext')->nullable();
            $table->string('token_fingerprint', 32)->nullable();
            $table->string('status', 24)->default('untested');
            $table->text('capabilities')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->dateTime('rotated_at')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->timestamps();
            $table->unique(['context_id', 'environment'], 'psg_zenodo_connections_scope');
        });

        $this->create('psg_zenodo_records', 'The Zenodo record of an article version, one per environment.', function (Blueprint $table) {
            $table->bigIncrements('record_id');
            $table->bigInteger('context_id');
            $table->bigInteger('submission_id');
            $table->bigInteger('publication_id');
            $table->bigInteger('section_id')->nullable();
            $table->string('environment', 16);
            // primary: Zenodo supplies the DOI. supplementary: the article keeps its own DOI.
            $table->string('purpose', 16)->default('primary');

            $table->string('doi', 255)->nullable();
            $table->string('doi_provider', 24)->default('none');
            $table->string('registration_agency', 32)->nullable();

            $table->string('zenodo_record_id', 64)->nullable();
            $table->string('zenodo_draft_id', 64)->nullable();
            $table->string('zenodo_concept_id', 64)->nullable();
            $table->string('zenodo_concept_doi', 255)->nullable();
            $table->string('zenodo_version_doi', 255)->nullable();
            $table->string('repository_url', 255)->nullable();

            $table->string('workflow_status', 32)->default('pending');
            $table->string('doi_status', 16)->default('none');
            $table->string('file_status', 16)->default('pending');
            $table->string('record_status', 16)->default('none');
            $table->string('community_status', 16)->default('none');
            $table->string('ojs_status', 16)->default('unpublished');
            $table->string('lifecycle_status', 24)->default('current');

            $table->string('metadata_hash', 64)->nullable();
            $table->string('files_hash', 64)->nullable();

            // Whether the DOI was found in the galleys, or confirmed by a person
            $table->string('doi_check', 16)->nullable();
            $table->dateTime('doi_checked_at')->nullable();
            $table->bigInteger('doi_checked_by')->nullable();

            // Written before a draft is created, so a lost answer can be found again
            $table->string('create_marker', 191)->nullable();
            $table->dateTime('create_attempted_at')->nullable();

            $table->string('last_error_code', 64)->nullable();
            $table->text('last_error')->nullable();

            $table->string('lock_token', 64)->nullable();
            $table->dateTime('locked_until')->nullable();

            $table->dateTime('reserved_at')->nullable();
            $table->dateTime('assigned_at')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->dateTime('verified_at')->nullable();
            // When the metadata was last compared with the article's
            $table->dateTime('reconciled_at')->nullable();
            $table->timestamps();

            $table->unique(['publication_id', 'environment'], 'psg_zenodo_records_publication');
            $table->unique(['environment', 'zenodo_record_id'], 'psg_zenodo_records_remote');
            $table->index(['context_id', 'environment', 'workflow_status'], 'psg_zenodo_records_status');
            $table->index(['submission_id'], 'psg_zenodo_records_submission');
            $table->index(['doi'], 'psg_zenodo_records_doi');
        });

        $this->create('psg_zenodo_versions', 'The versions a Zenodo record has had.', function (Blueprint $table) {
            $table->bigIncrements('version_id');
            $table->bigInteger('record_id');
            $table->bigInteger('publication_id');
            $table->string('environment', 16);
            $table->string('zenodo_record_id', 64);
            $table->string('zenodo_concept_id', 64)->nullable();
            $table->string('version_doi', 255)->nullable();
            $table->string('concept_doi', 255)->nullable();
            $table->string('version_label', 32)->nullable();
            $table->string('files_hash', 64)->nullable();
            $table->dateTime('published_at')->nullable();
            $table->timestamps();
            $table->unique(['environment', 'zenodo_record_id'], 'psg_zenodo_versions_remote');
            $table->index(['record_id'], 'psg_zenodo_versions_record');
        });

        $this->create('psg_zenodo_files', 'Fingerprints of the files of a record.', function (Blueprint $table) {
            $table->bigIncrements('file_row_id');
            $table->bigInteger('record_id');
            $table->bigInteger('submission_file_id');
            $table->bigInteger('galley_id')->nullable();
            $table->string('remote_key', 255);
            $table->string('mimetype', 255)->nullable();
            $table->bigInteger('size');
            $table->string('sha256', 64);
            $table->string('md5', 32);
            $table->string('remote_checksum', 128)->nullable();
            $table->bigInteger('remote_size')->nullable();
            $table->string('status', 16)->default('pending');
            $table->dateTime('uploaded_at')->nullable();
            $table->dateTime('verified_at')->nullable();
            $table->timestamps();
            // Index prefix lengths differ between databases, so the key is hashed into the unique index
            $table->string('remote_key_hash', 64);
            $table->unique(['record_id', 'remote_key_hash'], 'psg_zenodo_files_key');
            $table->index(['sha256'], 'psg_zenodo_files_sha256');
        });

        $this->create('psg_zenodo_communities', 'Community submissions of a record and their review state.', function (Blueprint $table) {
            $table->bigIncrements('community_row_id');
            $table->bigInteger('record_id');
            $table->string('community_id', 64);
            $table->string('slug', 191)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->string('status', 16)->default('pending');
            $table->integer('attempts')->default(0);
            $table->string('last_error', 1000)->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->timestamps();
            $table->unique(['record_id', 'community_id'], 'psg_zenodo_communities_record');
        });

        $this->create('psg_zenodo_jobs', 'Synchronization jobs, including retries and the dead letter queue.', function (Blueprint $table) {
            $table->bigIncrements('job_id');
            $table->bigInteger('context_id');
            $table->bigInteger('record_id')->nullable();
            $table->string('environment', 16);
            $table->string('operation', 24);
            $table->string('status', 24)->default('queued');
            // Set while the job is active and cleared when it ends, so the same work is queued once
            $table->string('active_key', 191)->nullable();
            $table->string('batch_id', 64)->nullable();
            $table->text('payload')->nullable();
            $table->integer('attempts')->default(0);
            $table->integer('max_attempts')->default(6);
            $table->dateTime('available_at');
            $table->string('lock_token', 64)->nullable();
            $table->dateTime('locked_until')->nullable();
            $table->boolean('cancel_requested')->default(false);
            $table->bigInteger('requested_by')->nullable();
            $table->string('last_error_code', 64)->nullable();
            $table->text('last_error')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['active_key'], 'psg_zenodo_jobs_active');
            $table->index(['status', 'available_at'], 'psg_zenodo_jobs_due');
            $table->index(['context_id', 'status'], 'psg_zenodo_jobs_context');
            $table->index(['batch_id'], 'psg_zenodo_jobs_batch');
        });

        $this->create('psg_zenodo_history', 'State changes and API calls of a record.', function (Blueprint $table) {
            $table->bigIncrements('history_id');
            $table->bigInteger('record_id');
            $table->bigInteger('job_id')->nullable();
            $table->string('kind', 24);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->nullable();
            $table->string('message', 1000)->nullable();
            $table->integer('http_status')->nullable();
            $table->dateTime('created_at');
            $table->index(['record_id', 'history_id'], 'psg_zenodo_history_record');
        });

        $this->create('psg_zenodo_notices', 'Corrections, retractions and other changes after publication.', function (Blueprint $table) {
            $table->bigIncrements('notice_id');
            $table->bigInteger('context_id');
            $table->bigInteger('submission_id');
            $table->bigInteger('publication_id')->nullable();
            $table->string('type', 32);
            $table->text('statement')->nullable();
            // The notice as an article of its own, when it is one
            $table->bigInteger('notice_submission_id')->nullable();
            $table->string('notice_doi', 255)->nullable();
            $table->string('status', 24)->default('active');
            $table->dateTime('effective_at');
            $table->bigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['submission_id'], 'psg_zenodo_notices_submission');
            $table->index(['context_id'], 'psg_zenodo_notices_context');
        });

        $this->create('psg_zenodo_tasks', 'Work that only a person can do, because the API can not.', function (Blueprint $table) {
            $table->bigIncrements('task_id');
            $table->bigInteger('context_id');
            $table->bigInteger('record_id')->nullable();
            $table->bigInteger('submission_id')->nullable();
            $table->string('type', 48);
            $table->text('params')->nullable();
            $table->string('status', 16)->default('open');
            // Set while the task is open, so the same task is opened once
            $table->string('open_key', 191)->nullable();
            $table->bigInteger('closed_by')->nullable();
            $table->string('resolution', 1000)->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['open_key'], 'psg_zenodo_tasks_open');
            $table->index(['context_id', 'status'], 'psg_zenodo_tasks_context');
        });

        $this->create('psg_zenodo_audit', 'Who did what, when and with what result.', function (Blueprint $table) {
            $table->bigIncrements('audit_id');
            // 0 for actions on the whole group
            $table->bigInteger('context_id');
            $table->bigInteger('user_id')->nullable();
            // Kept so the entry still names the person after the account is removed
            $table->string('username', 191)->nullable();
            $table->string('action', 64);
            $table->string('object_type', 32)->nullable();
            $table->string('object_id', 64)->nullable();
            $table->string('outcome', 16)->default('success');
            $table->text('detail')->nullable();
            $table->dateTime('created_at');
            $table->index(['context_id', 'audit_id'], 'psg_zenodo_audit_context');
            $table->index(['object_type', 'object_id'], 'psg_zenodo_audit_object');
        });
    }

    /**
     * Create a table unless an interrupted run already did.
     */
    private function create(string $name, string $comment, callable $definition): void
    {
        if (Schema::hasTable($name)) {
            return;
        }
        Schema::create($name, function (Blueprint $table) use ($comment, $definition) {
            $table->comment($comment);
            $definition($table);
        });
    }
}
