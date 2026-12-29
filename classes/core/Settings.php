<?php

/**
 * @file plugins/generic/psgZenodo/classes/core/Settings.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Settings of the plugin: group level (context 0) and journal level, with safe defaults.
 */

namespace APP\plugins\generic\psgZenodo\classes\core;

use APP\plugins\generic\psgZenodo\classes\state\Environment;
use PKP\config\Config;
use PKP\db\DAORegistry;
use PKP\plugins\PluginSettingsDAO;

class Settings
{
    /** Name the settings are stored under; the plugin's own name */
    public const PLUGIN = 'psgzenodoplugin';

    /**
     * Journal settings, their types and their defaults. Everything that acts on Zenodo is off.
     */
    public const JOURNAL_DEFAULTS = [
        // Whether the journal uses the plugin at all
        'active' => ['bool', false],
        'environment' => ['string', 'sandbox'],
        // Set only by the production check list; see ProductionGate
        'productionUnlocked' => ['bool', false],
        'autoReserve' => ['bool', false],
        // accept: when the article is accepted. production: when it moves to production.
        'reserveAt' => ['string', 'production'],
        'autoPublish' => ['bool', false],
        'autoRetry' => ['bool', true],
        'maxAttempts' => ['int', 6],
        // Refuse to publish in OJS while the reserved DOI is missing. Off: a warning only.
        'blockPublishWithoutDoi' => ['bool', false],
        'includeSupplementary' => ['bool', false],
        'includeJats' => ['bool', false],
        // An editor must confirm that the DOI in the PDF was checked before a record is published
        'requireDoiCheck' => ['bool', true],
        // On the article's page in OJS. A retraction must not be something that only Zenodo shows.
        'showNotices' => ['bool', true],
        'auditorUserGroupIds' => ['object', []],
        // Who gets a mail when a job has failed or something waits for a person. Nobody: no mails.
        'reminderUserIds' => ['object', []],
        'remindedAt' => ['string', null],
        'posiEnabled' => ['bool', false],
        // Only a hash is kept. Without a key the feed is open, like the articles it describes.
        'posiKeyHash' => ['string', null],
        'sandboxAcceptedAt' => ['string', null],
        'sandboxAcceptedBy' => ['int', null],
    ];

    public const GROUP_DEFAULTS = [
        'installationId' => ['string', null],
        'auditEnabled' => ['bool', true],
        'historyRetentionDays' => ['int', 730],
        // When the scheduled task last ran, for the diagnostics
        'maintainedAt' => ['string', null],
    ];

    public function get(int $contextId, string $name): mixed
    {
        [$type, $default] = $this->definition($contextId, $name);
        $value = $this->dao()->getSetting($contextId ?: null, self::PLUGIN, $name);
        if ($value === null) {
            return $default;
        }
        return match ($type) {
            'bool' => (bool) $value,
            'int' => (int) $value,
            'object' => (array) $value,
            default => $value,
        };
    }

    public function set(int $contextId, string $name, mixed $value): void
    {
        [$type] = $this->definition($contextId, $name);
        $this->dao()->updateSetting($contextId ?: null, self::PLUGIN, $name, $value, $type);
    }

    /**
     * @return array<string, mixed>
     */
    public function all(int $contextId): array
    {
        $names = array_keys($contextId ? self::JOURNAL_DEFAULTS : self::GROUP_DEFAULTS);
        return array_combine($names, array_map(fn (string $name) => $this->get($contextId, $name), $names));
    }

    public function isActive(int $contextId): bool
    {
        return $this->get($contextId, 'active');
    }

    /**
     * The environment a journal works in. Production only after it has been unlocked.
     */
    public function environment(int $contextId): Environment
    {
        $environment = Environment::tryFrom((string) $this->get($contextId, 'environment')) ?? Environment::Sandbox;
        return $environment === Environment::Production && !$this->get($contextId, 'productionUnlocked')
            ? Environment::Sandbox
            : $environment;
    }

    /**
     * Re-read the database for each queued operation/write. A worker can outlive a manager's
     * production lock, environment switch or deactivation; cached settings are not authority.
     */
    public function mayRunJob(int $contextId, Environment $environment): bool
    {
        $current = $this->dao()->getPluginSettings($contextId, self::PLUGIN);
        $selected = Environment::tryFrom((string) ($current['environment'] ?? 'sandbox')) ?? Environment::Sandbox;
        if ($selected === Environment::Production && !($current['productionUnlocked'] ?? false)) {
            $selected = Environment::Sandbox;
        }
        return (bool) ($current['active'] ?? false) && $environment === $selected;
    }

    /**
     * Whether sandbox DOIs may be written to OJS publications.
     *
     * They never resolve, so this is only for a staging copy of the site, and can only be turned
     * on by whoever can edit config.inc.php.
     */
    public function allowsSandboxWriteback(): bool
    {
        return (bool) Config::getVar(Environment::CONFIG_SECTION, 'allow_sandbox_doi_writeback', false);
    }

    /**
     * An id for this installation, used to recognize the drafts it created.
     */
    public function installationId(): string
    {
        $id = $this->get(0, 'installationId');
        if (!$id) {
            $id = bin2hex(random_bytes(8));
            $this->set(0, 'installationId', $id);
        }
        return $id;
    }

    private function definition(int $contextId, string $name): array
    {
        $definitions = $contextId ? self::JOURNAL_DEFAULTS : self::GROUP_DEFAULTS;
        return $definitions[$name] ?? throw new \InvalidArgumentException("Unknown setting \"{$name}\"");
    }

    private function dao(): PluginSettingsDAO
    {
        /** @var PluginSettingsDAO */
        return DAORegistry::getDAO('PluginSettingsDAO');
    }
}
