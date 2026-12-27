<?php

/**
 * @file plugins/generic/psgZenodo/classes/api/ClientFactory.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Builds API clients with the token of a journal or of the group.
 */

namespace APP\plugins\generic\psgZenodo\classes\api;

use APP\core\Application;
use APP\plugins\generic\psgZenodo\classes\security\TokenVault;
use APP\plugins\generic\psgZenodo\classes\state\Environment;
use GuzzleHttp\ClientInterface;

class ClientFactory
{
    /**
     * @param ?ClientInterface $http OJS's own client, with the proxy settings of config.inc.php, unless another is given
     */
    public function __construct(private readonly TokenVault $vault, private readonly ?ClientInterface $http = null)
    {
    }

    /**
     * @throws ApiException When no token has been set for the journal or the group
     */
    public function forContext(int $contextId, Environment $environment): ZenodoClient
    {
        $token = $this->vault->token($contextId, $environment);
        if (!$token) {
            throw new ApiException(ErrorKind::Unauthorized, 'No Zenodo token has been set');
        }
        return $this->withToken($environment, $token);
    }

    public function withToken(Environment $environment, #[\SensitiveParameter] ?string $token): ZenodoClient
    {
        return new ZenodoClient($this->http ?? Application::get()->getHttpClient(), $environment, $token);
    }
}
