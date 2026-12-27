<?php

/**
 * @file plugins/generic/psgZenodo/classes/doi/DoiResolver.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Asks doi.org whether a DOI is registered, where it leads and which agency registered it.
 */

namespace APP\plugins\generic\psgZenodo\classes\doi;

use APP\core\Application;
use APP\plugins\generic\psgZenodo\classes\sync\RetryLater;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

class DoiResolver
{
    private const BASE = 'https://doi.org/';

    public function __construct(private ?ClientInterface $http = null)
    {
        $this->http ??= Application::get()->getHttpClient();
    }

    /**
     * The address a DOI leads to, or null when doi.org does not know it.
     *
     * @throws RetryLater When doi.org gave no usable answer
     */
    public function target(string $doi): ?string
    {
        $answer = $this->get('api/handles/' . $this->path($doi) . '?type=URL');
        // 1: found; 100: not found; 200: found, but without an address
        if (($answer['responseCode'] ?? null) !== 1) {
            return null;
        }
        foreach ($answer['values'] ?? [] as $value) {
            if (($value['type'] ?? '') === 'URL') {
                return (string) ($value['data']['value'] ?? '');
            }
        }
        return null;
    }

    /**
     * The registration agency, such as "Crossref" or "DataCite", or null when it is not known.
     *
     * @throws RetryLater
     */
    public function agency(string $doi): ?string
    {
        $answer = $this->get('doiRA/' . $this->path($doi));
        return $answer[0]['RA'] ?? null;
    }

    private function path(string $doi): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $doi)));
    }

    private function get(string $path): array
    {
        try {
            $response = $this->http->request('GET', self::BASE . $path, [
                'timeout' => 20,
                'connect_timeout' => 10,
                'allow_redirects' => false,
                'http_errors' => false,
                'headers' => ['Accept' => 'application/json'],
            ]);
        } catch (GuzzleException) {
            throw new RetryLater(300, 'No answer from doi.org');
        }
        $status = $response->getStatusCode();
        if ($status === 429 || $status >= 500) {
            throw new RetryLater(600, "doi.org answered {$status}");
        }
        $answer = json_decode((string) $response->getBody(), true);
        return is_array($answer) ? $answer : [];
    }
}
