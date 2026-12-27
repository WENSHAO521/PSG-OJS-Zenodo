<?php

/**
 * @file plugins/generic/psgZenodo/classes/hooks/InterfaceSubscriber.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Adds the plugin's page, its place in the menu, and its panel in the editorial workflow.
 */

namespace APP\plugins\generic\psgZenodo\classes\hooks;

use APP\core\Application;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\plugins\generic\psgZenodo\classes\lifecycle\NoticeService;
use APP\plugins\generic\psgZenodo\classes\metadata\RelatedNotice;
use APP\plugins\generic\psgZenodo\classes\security\Permissions;
use APP\plugins\generic\psgZenodo\pages\PsgZenodoHandler;
use APP\plugins\generic\psgZenodo\PsgZenodoPlugin;
use APP\template\TemplateManager;
use PKP\plugins\Hook;

class InterfaceSubscriber
{
    private PsgZenodoPlugin $plugin;

    public function register(PsgZenodoPlugin $plugin): void
    {
        $this->plugin = $plugin;
        Hook::add('LoadHandler', $this->loadHandler(...));
        Hook::add('TemplateManager::display', $this->onDisplay(...));
        Hook::add('Templates::Article::Main', $this->showNotices(...));
    }

    /**
     * Corrections and retractions on the article's page, for readers.
     */
    public function showNotices(string $hookName, array $args): bool
    {
        /** @var TemplateManager $templateMgr */
        $templateMgr = $args[1];
        $output = &$args[2];
        $submission = $templateMgr->getTemplateVars('article');
        $contextId = (int) $submission?->getData('contextId');
        $settings = app(Settings::class);
        if (!$contextId || !$settings->isActive($contextId) || !$settings->get($contextId, 'showNotices')) {
            return Hook::CONTINUE;
        }
        $notices = array_map(fn (RelatedNotice $notice) => [
            'label' => __('plugins.generic.psgZenodo.notice.public.' . $notice->type->value, ['date' => $notice->date]),
            'statement' => $notice->statement,
            'doi' => $notice->doi,
            'isAboutThisArticle' => $notice->isAboutThisArticle,
        ], app(NoticeService::class)->related($submission->getId()));
        if ($notices) {
            $templateMgr->assign('psgZenodoNotices', $notices);
            $output .= $templateMgr->fetch($this->plugin->getTemplateResource('notices.tpl'));
        }
        return Hook::CONTINUE;
    }

    public function loadHandler(string $hookName, array $args): bool
    {
        $page = $args[0];
        $handler = &$args[3];
        if ($page !== 'psgZenodo') {
            return Hook::CONTINUE;
        }
        $handler = new PsgZenodoHandler($this->plugin);
        return Hook::ABORT;
    }

    public function onDisplay(string $hookName, array $args): bool
    {
        /** @var TemplateManager $templateMgr */
        $templateMgr = $args[0];
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $user = $request->getUser();
        $menu = $templateMgr->getState('menu');
        // Only back-end pages have the menu
        if (!$context || !$user || !$menu) {
            return Hook::CONTINUE;
        }

        if (app(Permissions::class)->mayRead($user, $context->getId())) {
            $item = ['psgZenodo' => [
                'name' => __('plugins.generic.psgZenodo.menu'),
                'url' => $request->getDispatcher()->url($request, Application::ROUTE_PAGE, $context->getPath(), 'psgZenodo'),
                'isCurrent' => $request->getRequestedPage() === 'psgZenodo',
                // The menu takes only OJS's own icons. menu.css puts Zenodo's over it.
                'icon' => 'Hdd',
            ]];
            $keys = array_keys($menu);
            $position = array_search('dois', $keys, true);
            $position = $position === false ? count($keys) : $position + 1;
            $templateMgr->addStyleSheet('psgZenodoMenu', $request->getBaseUrl() . '/' . $this->plugin->getPluginPath() . '/css/menu.css?v=' . $this->plugin->getCurrentVersion()?->getVersionString(false), ['contexts' => 'backend']);
            $templateMgr->setState(['menu' => array_slice($menu, 0, $position, true) + $item + array_slice($menu, $position, null, true)]);
        }

        $isWorkflow = $request->getRequestedPage() === 'dashboard' && $request->getRequestedOp() === 'editorial';
        if ($isWorkflow && app(Settings::class)->isActive($context->getId())) {
            (new BackendScripts($this->plugin))->add($templateMgr, 'workflow.js');
        }
        return Hook::CONTINUE;
    }
}
