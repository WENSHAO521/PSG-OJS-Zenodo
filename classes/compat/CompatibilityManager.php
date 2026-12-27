<?php

/**
 * @file plugins/generic/psgZenodo/classes/compat/CompatibilityManager.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Picks the compatibility layer for the running OJS, or none.
 */

namespace APP\plugins\generic\psgZenodo\classes\compat;

use APP\core\Application;

class CompatibilityManager
{
    /** The OJS versions that the continuous integration runs all tests on. See docs/TEST_REPORT.md. */
    public const TESTED_VERSIONS = ['3.5.0.0', '3.5.0.1', '3.5.0.2', '3.5.0.3', '3.5.0.4', '3.5.0.5', '3.5.0.6', '3.5.0.7'];

    /** @var CompatibilityLayer[] */
    private array $layers;

    public function __construct()
    {
        $this->layers = [new Ojs35()];
    }

    public function ojsVersion(): string
    {
        return Application::get()->getCurrentVersion()->getVersionString(false);
    }

    /**
     * The layer for the running version, or null when the version is not supported. Without a layer
     * the plugin changes nothing in OJS and only shows its diagnostics.
     */
    public function layer(?string $version = null): ?CompatibilityLayer
    {
        $version ??= $this->ojsVersion();
        foreach ($this->layers as $layer) {
            if ($layer->supports($version)) {
                return $layer;
            }
        }
        return null;
    }

    public function isTested(?string $version = null): bool
    {
        return in_array($version ?? $this->ojsVersion(), self::TESTED_VERSIONS, true);
    }
}
