<?php

/**
 * @file plugins/generic/psgZenodo/classes/security/Permissions.php
 *
 * Copyright (c) 2026 Panorama Scholarly Group Limited
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @brief Who may do what. Every request is checked here against the journal it was made in.
 */

namespace APP\plugins\generic\psgZenodo\classes\security;

use APP\core\Application;
use APP\plugins\generic\psgZenodo\classes\core\Settings;
use APP\submission\Submission;
use PKP\security\Role;
use PKP\stageAssignment\StageAssignment;
use PKP\user\User;
use PKP\userGroup\UserGroup;

class Permissions
{
    public function __construct(private readonly Settings $settings)
    {
    }

    /** The whole group: its default policy, production, the group's token */
    public function isAdministrator(User $user): bool
    {
        return $user->hasRole([Role::ROLE_ID_SITE_ADMIN], Application::SITE_CONTEXT_ID);
    }

    /** Settings, policies, publishing and everything else in one journal */
    public function mayManage(User $user, int $contextId): bool
    {
        return $this->isAdministrator($user) || $user->hasRole([Role::ROLE_ID_MANAGER], $contextId);
    }

    /** Look at everything in a journal, and change nothing */
    public function mayRead(User $user, int $contextId): bool
    {
        return $this->mayManage($user, $contextId) || $this->isAuditor($user, $contextId);
    }

    /** See the DOI and state of an article */
    public function maySeeArticle(User $user, Submission $submission): bool
    {
        $contextId = (int) $submission->getData('contextId');
        return $this->mayRead($user, $contextId)
            || $this->isAssigned($user, $submission, [Role::ROLE_ID_SUB_EDITOR, Role::ROLE_ID_ASSISTANT]);
    }

    /** Reserve a DOI for an article and prepare its record. Publishing it is for managers. */
    public function mayPrepareArticle(User $user, Submission $submission): bool
    {
        return $this->mayManage($user, (int) $submission->getData('contextId'))
            || $this->isAssigned($user, $submission, [Role::ROLE_ID_SUB_EDITOR]);
    }

    /** Members of the user groups that a manager chose as auditors */
    private function isAuditor(User $user, int $contextId): bool
    {
        $groupIds = array_map(intval(...), $this->settings->get($contextId, 'auditorUserGroupIds'));
        return $groupIds && UserGroup::withUserIds([$user->getId()])
            ->withContextIds([$contextId])
            ->whereHas('userUserGroups', fn ($query) => $query->withUserId($user->getId())->withActive())
            ->whereIn('user_group_id', $groupIds)
            ->exists();
    }

    private function isAssigned(User $user, Submission $submission, array $roleIds): bool
    {
        // The role in the journal is checked too: an old assignment gives nothing to someone who has left
        return $user->hasRole($roleIds, (int) $submission->getData('contextId'))
            && StageAssignment::withSubmissionIds([$submission->getId()])
                ->withUserId($user->getId())
                ->withRoleIds($roleIds)
                ->exists();
    }
}
