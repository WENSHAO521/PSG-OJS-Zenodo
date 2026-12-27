<?php

/**
 * @file plugins/generic/psgZenodo/classes/compat/PluginApi.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class PluginApi
 *
 * @brief Adds the plugin's API to OJS.
 *
 * Plugins can have an API of their own since OJS 3.5.0-4. The releases before it know only the files in OJS's own
 * folder "api", so there the plugin answers its own addresses at the hook that OJS calls just before it looks for
 * such a file, in the way that later releases do.
 */

namespace APP\plugins\generic\psgZenodo\classes\compat;

use APP\core\Request;
use Closure;
use PKP\core\APIRouter;
use PKP\core\PKPBaseController;
use PKP\handler\APIHandler;
use PKP\plugins\Hook;
use PKP\services\PKPSchemaService;

class PluginApi
{
    /**
     * @param Closure(): PKPBaseController[] $controllers
     */
    public function __construct(private readonly Closure $controllers)
    {
    }

    public function register(): void
    {
        // @phpstan-ignore function.alreadyNarrowedType (only true for the OJS it is analysed with: 3.5.0-0 to 3.5.0-3 have no such method)
        if (method_exists(APIRouter::class, 'registerPluginApiControllers')) {
            Hook::add('APIHandler::endpoints::plugin', function (string $hookName, APIRouter $router): bool {
                $router->registerPluginApiControllers(($this->controllers)());
                return Hook::CONTINUE;
            });
            return;
        }
        // Last, so that other plugins have done what they do at this hook
        Hook::add('Dispatcher::dispatch', function (string $hookName, array $args): bool {
            $this->answer($args[0]);
            return Hook::CONTINUE;
        }, Hook::SEQUENCE_LAST);
    }

    private function answer(Request $request): void
    {
        $router = $request->getRouter();
        if (!$router instanceof APIRouter) {
            return;
        }
        foreach (($this->controllers)() as $controller) {
            if ($controller->getHandlerPath() !== $router->getEntity()) {
                continue;
            }
            // OJS does this between the hook and the router, for plugins that add settings to the journal
            app()->get('schema')->get(PKPSchemaService::SCHEMA_CONTEXT, true);
            $router->getContext($request, true);

            $handler = new APIHandler($controller);
            $router->setHandler($handler);
            $handler->runRoutes();
            exit;
        }
    }
}
