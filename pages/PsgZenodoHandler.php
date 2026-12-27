<?php

/**
 * @file plugins/generic/psgZenodo/pages/PsgZenodoHandler.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The plugin's page in the back end.
 */

namespace APP\plugins\generic\psgZenodo\pages;

use APP\core\Request;
use APP\handler\Handler;
use APP\plugins\generic\psgZenodo\classes\hooks\BackendScripts;
use APP\plugins\generic\psgZenodo\classes\security\Permissions;
use APP\plugins\generic\psgZenodo\PsgZenodoPlugin;
use APP\template\TemplateManager;
use PKP\security\authorization\ContextRequiredPolicy;
use PKP\security\authorization\UserRequiredPolicy;

class PsgZenodoHandler extends Handler
{
    /** @copydoc PKPHandler::_isBackendPage */
    public $_isBackendPage = true;

    public function __construct(private readonly PsgZenodoPlugin $plugin)
    {
        parent::__construct();
    }

    /**
     * @copydoc PKPHandler::authorize()
     */
    public function authorize($request, &$args, $roleAssignments)
    {
        $this->addPolicy(new ContextRequiredPolicy($request));
        $this->addPolicy(new UserRequiredPolicy($request));
        if (!parent::authorize($request, $args, $roleAssignments)) {
            return false;
        }
        $user = $request->getUser();
        return $user && app(Permissions::class)->mayRead($user, $request->getContext()->getId());
    }

    /**
     * @param array $args
     * @param Request $request
     */
    public function index($args, $request)
    {
        $this->setupTemplate($request);
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign(['pageTitle' => __('plugins.generic.psgZenodo.menu'), 'pageComponent' => 'Page', 'pageWidth' => 'full']);
        (new BackendScripts($this->plugin))->add($templateMgr, 'admin.js');
        $templateMgr->display($this->plugin->getTemplateResource('admin.tpl'));
    }
}
