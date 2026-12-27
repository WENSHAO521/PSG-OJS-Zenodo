<?php

/**
 * @file plugins/generic/psgZenodo/tests/ci/phpstan-bootstrap.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Lets PHPStan load OJS's classes. Expects to be run in the plugin's folder inside OJS.
 */

$ojs = dirname(getcwd(), 3);
define('INDEX_FILE_LOCATION', $ojs . '/index.php');
chdir($ojs);
require_once $ojs . '/lib/pkp/includes/bootstrap.php';
