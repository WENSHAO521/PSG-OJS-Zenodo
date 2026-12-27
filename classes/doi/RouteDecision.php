<?php

/**
 * @file plugins/generic/psgZenodo/classes/doi/RouteDecision.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief The DOI channel of an article, and why.
 */

namespace APP\plugins\generic\psgZenodo\classes\doi;

use APP\plugins\generic\psgZenodo\classes\state\AutomationMode;
use APP\plugins\generic\psgZenodo\classes\state\DoiProvider;
use APP\plugins\generic\psgZenodo\classes\state\DoiRoute;

final class RouteDecision
{
    public const LOCK_REGISTERED = 'registered';
    public const LOCK_ASSIGNED = 'assigned';
    public const LOCK_RESERVED = 'reserved';

    /**
     * @param ?PolicyScope $source The level whose policy decided. Null: the article's own DOI, or OJS's default.
     * @param ?string $lock Why the channel can not be changed by a policy, or null
     * @param string[] $conflicts Codes of what does not fit together; see locale keys psgZenodo.conflict.*
     */
    public function __construct(
        public readonly DoiRoute $route,
        public readonly ?PolicyScope $source,
        public readonly AutomationMode $mode,
        public readonly ?string $doi = null,
        public readonly DoiProvider $provider = DoiProvider::None,
        public readonly ?string $lock = null,
        public readonly array $conflicts = []
    ) {
    }

    /**
     * Whether Zenodo is to supply a DOI that the article does not have yet.
     */
    public function wantsZenodoDoi(): bool
    {
        return $this->route === DoiRoute::Zenodo && ($this->doi === null || $this->lock === self::LOCK_RESERVED);
    }

    public function toArray(): array
    {
        return [
            'route' => $this->route->value,
            'source' => $this->source?->value,
            'mode' => $this->mode->value,
            'doi' => $this->doi,
            'provider' => $this->provider->value,
            'lock' => $this->lock,
            'conflicts' => $this->conflicts,
        ];
    }
}
