<?php

/**
 * @file plugins/generic/psgZenodo/classes/state/Environment.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The Zenodo server a record, token or job belongs to. Endpoints are constants on purpose.
 */


namespace APP\plugins\generic\psgZenodo\classes\state;

use PKP\config\Config;

enum Environment: string
{
    case Sandbox = 'sandbox';
    case Production = 'production';

    /** Section of config.inc.php read by this plugin */
    public const CONFIG_SECTION = 'psgzenodo';

    /**
     * Base URL of the API, with a trailing slash.
     *
     * The production address can not be changed. The sandbox address can be pointed at a mock
     * server, but only by whoever can edit config.inc.php on the server.
     */
    public function apiBase(): string
    {
        if ($this === self::Production) {
            return 'https://zenodo.org/api/';
        }
        $override = Config::getVar(self::CONFIG_SECTION, 'sandbox_api_base');
        return $override ? rtrim((string) $override, '/') . '/' : 'https://sandbox.zenodo.org/api/';
    }

    /**
     * Base URL of the website, with a trailing slash.
     */
    public function siteBase(): string
    {
        return $this === self::Production ? 'https://zenodo.org/' : 'https://sandbox.zenodo.org/';
    }

    /**
     * The prefix of the DOIs this server creates.
     */
    public function doiPrefix(): string
    {
        return $this === self::Production ? '10.5281' : '10.5072';
    }
}
