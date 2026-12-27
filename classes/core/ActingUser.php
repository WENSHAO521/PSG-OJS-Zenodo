<?php

/**
 * @file plugins/generic/psgZenodo/classes/core/ActingUser.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Gives OJS a user while a job runs. OJS logs every change to a publication under the current user, and a worker has none.
 */

namespace APP\plugins\generic\psgZenodo\classes\core;

use APP\facades\Repo;
use PKP\core\Registry;
use PKP\security\Role;
use PKP\user\User;

class ActingUser
{
    /**
     * Run as the person who asked for the work, or as a site administrator when nobody did.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public static function run(?int $userId, callable $work): mixed
    {
        $current = Registry::get('user');
        if ($current instanceof User) {
            return $work();
        }

        $user = $userId ? Repo::user()->get($userId) : null;
        $user ??= Repo::user()->getCollector()
            ->filterByRoleIds([Role::ROLE_ID_SITE_ADMIN])
            ->limit(1)
            ->getMany()
            ->first();
        Registry::set('user', $user);
        try {
            return $work();
        } finally {
            Registry::set('user', $current);
        }
    }
}
