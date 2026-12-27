<?php

/**
 * @file plugins/generic/psgZenodo/PsgZenodoPlugin.php
 *
 * Copyright (c) 2025-2026 Simon Fraser University
 * Copyright (c) 2025-2026 John Willinsky
 * Modifications copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Zenodo DOI and repository integration for OJS, for a group of journals.
 */

namespace APP\plugins\generic\psgZenodo;

use APP\core\Application;
use APP\plugins\generic\psgZenodo\api\v1\PosiController;
use APP\plugins\generic\psgZenodo\api\v1\PsgZenodoController;
use APP\plugins\generic\psgZenodo\classes\compat\CompatibilityLayer;
use APP\plugins\generic\psgZenodo\classes\compat\CompatibilityManager;
use APP\plugins\generic\psgZenodo\classes\doi\DoiGuard;
use APP\plugins\generic\psgZenodo\classes\hooks\HookSubscriber;
use APP\plugins\generic\psgZenodo\classes\hooks\InterfaceSubscriber;
use APP\plugins\generic\psgZenodo\classes\migration\SchemaMigration;
use APP\plugins\generic\psgZenodo\classes\queue\MaintenanceTask;
use APP\plugins\generic\psgZenodo\classes\sync\RecordStore;
use PKP\core\APIRouter;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\RedirectAction;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\plugins\interfaces\HasTaskScheduler;
use PKP\scheduledTask\PKPScheduler;

class PsgZenodoPlugin extends GenericPlugin implements HasTaskScheduler
{
    /**
     * @copydoc GenericPlugin::register()
     *
     * The plugin is site-wide, so that its checks are there in every request. OJS runs queued jobs
     * at the end of any request, and a job of one journal can run in a request to another.
     *
     * @param null|mixed $mainContextId
     */
    public function register($category, $path, $mainContextId = null)
    {
        $isRegistered = parent::register($category, $path, $mainContextId);
        if (!$isRegistered || !Application::isInstalled() || Application::isUnderMaintenance() || !$this->getEnabled()) {
            return $isRegistered;
        }
        $this->bindServices();

        $layer = app(CompatibilityManager::class)->layer();
        // On an OJS it does not know, or before its tables exist, the plugin keeps its hands off
        if ($layer && SchemaMigration::currentVersion() > 0) {
            $layer->extendDoiRepository();
            app(HookSubscriber::class)->register();
        }
        app(InterfaceSubscriber::class)->register($this);
        Hook::add('APIHandler::endpoints::plugin', function (string $hookName, APIRouter $router): bool {
            $router->registerPluginApiControllers([new PsgZenodoController(), new PosiController()]);
            return Hook::CONTINUE;
        });
        return $isRegistered;
    }

    /**
     * Services that hold something for the length of a request. Laravel builds all others when they are needed.
     */
    public function bindServices(): void
    {
        app()->singletonIf(CompatibilityManager::class);
        app()->singletonIf(DoiGuard::class);
        app()->singletonIf(RecordStore::class);
        app()->bindIf(CompatibilityLayer::class, fn () => app(CompatibilityManager::class)->layer());
    }

    /**
     * @copydoc HasTaskScheduler::registerSchedules()
     */
    public function registerSchedules(PKPScheduler $scheduler): void
    {
        if (!$this->getEnabled()) {
            return;
        }
        $this->bindServices();
        $scheduler->addSchedule(new MaintenanceTask())
            ->everyTenMinutes()
            ->name(MaintenanceTask::class)
            ->withoutOverlapping();
    }

    /**
     * @copydoc \PKP\plugins\Plugin::getInstallMigration()
     */
    public function getInstallMigration()
    {
        return new SchemaMigration();
    }

    /**
     * @copydoc \PKP\plugins\Plugin::isSitePlugin()
     */
    public function isSitePlugin()
    {
        return true;
    }

    /**
     * @copydoc \PKP\plugins\Plugin::getDisplayName()
     */
    public function getDisplayName()
    {
        return __('plugins.generic.psgZenodo.displayName');
    }

    /**
     * @copydoc \PKP\plugins\Plugin::getDescription()
     */
    public function getDescription()
    {
        return __('plugins.generic.psgZenodo.description');
    }

    /**
     * @copydoc \PKP\plugins\Plugin::getActions()
     */
    public function getActions($request, $actionArgs)
    {
        $actions = parent::getActions($request, $actionArgs);
        if ($this->getEnabled() && $request->getContext()) {
            $url = $request->getDispatcher()->url($request, Application::ROUTE_PAGE, $request->getContext()->getPath(), 'psgZenodo');
            array_unshift($actions, new LinkAction('settings', new RedirectAction($url), __('plugins.generic.psgZenodo.open')));
        }
        return $actions;
    }
}
