<?php

/**
 * @file plugins/generic/psgZenodo/classes/hooks/BackendScripts.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Loads the plugin's scripts and styles on a page of the back end.
 */

namespace APP\plugins\generic\psgZenodo\classes\hooks;

use APP\core\Application;
use APP\plugins\generic\psgZenodo\PsgZenodoPlugin;
use APP\template\TemplateManager;

class BackendScripts
{
    public function __construct(private readonly PsgZenodoPlugin $plugin)
    {
    }

    /**
     * Load scripts, with the address of the API and the texts they show.
     */
    public function add(TemplateManager $templateMgr, string ...$files): void
    {
        $request = Application::get()->getRequest();
        $base = $request->getBaseUrl() . '/' . $this->plugin->getPluginPath();
        $version = $this->plugin->getCurrentVersion()?->getVersionString(false);
        $data = [
            'api' => $request->getDispatcher()->url($request, Application::ROUTE_API, $request->getContext()->getPath(), 'psgZenodo'),
            'journalId' => $request->getContext()->getId(),
            'texts' => InterfaceTexts::all(),
        ];
        $templateMgr->addJavaScript(
            'psgZenodoData',
            'window.psgZenodo = ' . json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ';',
            ['inline' => true, 'contexts' => 'backend', 'priority' => TemplateManager::STYLE_SEQUENCE_LAST]
        );
        foreach (['common.js', ...$files] as $file) {
            $templateMgr->addJavaScript(
                'psgZenodo-' . $file,
                "{$base}/js/{$file}?v={$version}",
                ['contexts' => 'backend', 'priority' => TemplateManager::STYLE_SEQUENCE_LAST]
            );
        }
        $templateMgr->addStyleSheet('psgZenodo', "{$base}/css/backend.css?v={$version}", ['contexts' => 'backend']);
    }
}
