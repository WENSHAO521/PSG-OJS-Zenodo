<?php

/**
 * @file plugins/generic/psgZenodo/tests/e2e/install.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Installs or upgrades a package with OJS's own functions, as uploading it does, and enables the plugin. Run in OJS's directory: php install.php PACKAGE
 */

use PKP\cliTool\CommandLineTool;
use PKP\plugins\PluginHelper;

require getcwd() . '/tools/bootstrap.php';

// Gives OJS the request that its plugins expect
new CommandLineTool([]);
$package = realpath($argv[1]);
$name = basename($package);
$helper = new PluginHelper();
$version = is_dir('plugins/generic/psgZenodo')
    ? $helper->upgradePlugin('generic', 'psgZenodo', $package, $name)
    : $helper->installPlugin($package, $name);
/** @var \PKP\plugins\PluginSettingsDAO $settings */
$settings = \PKP\db\DAORegistry::getDAO('PluginSettingsDAO');
$settings->updateSetting(null, 'psgzenodoplugin', 'enabled', true, 'bool');
echo $version->getVersionString(false), "\n";
