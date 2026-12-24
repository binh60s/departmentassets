<?php

/**
 * Plugin-specific authorization for inventory workflows.
 *
 * Every permission is independent from GLPI's global configuration rights.
 * Entity access remains a mandatory second check for every entity-scoped action.
 */
class PluginDepartmentassetsPermission
{
    const RIGHT_NAME = 'plugin_departmentassets_inventory';

    const RIGHT_VIEW    = READ;
    const RIGHT_CREATE  = CREATE;
    const RIGHT_MANAGE  = UPDATE;
    const RIGHT_DELETE  = DELETE;
    const RIGHT_CONFIRM = 128;
    const RIGHT_UNLOCK  = 256;
    const RIGHT_NOTE_CREATE = 512;

    const BM07_VIEW   = 1024;
    const BM07_CREATE = 2048;
    const BM07_UPDATE = 4096;
    const BM07_DELETE = 8192;
    const BM07_SUBMIT = 16384;
    const BM07_APPROVE = 32768;
    const BM07_MANAGE = 65536; // Legacy bit; no longer exposed.
    const BM07_REJECT = 131072;

    public static function getRightsGroups()
    {
        return [
            'A. Đợt kiểm kê' => [
                self::RIGHT_VIEW => 'Xem danh sách và chi tiết đợt kiểm kê',
                self::RIGHT_CREATE => 'Tạo đợt kiểm kê',
                self::RIGHT_MANAGE => 'Quản lý đợt: rà soát phạm vi, tạo Snapshot và chốt đợt',
                self::RIGHT_DELETE => 'Xóa đợt kiểm kê và Snapshot',
                self::RIGHT_CONFIRM => 'Xác nhận Sheet kiểm kê',
                self::RIGHT_UNLOCK => 'Mở khóa Sheet đã xác nhận',
                self::RIGHT_NOTE_CREATE => 'Tạo ý kiến phòng ban sau kiểm kê',
            ],
            'B. BM07 – Kế hoạch kiểm kê' => [
                self::BM07_VIEW => 'Xem kế hoạch BM07',
                self::BM07_CREATE => 'Tạo kế hoạch BM07',
                self::BM07_UPDATE => 'Sửa bản nháp hoặc bản bị từ chối',
                self::BM07_DELETE => 'Xóa bản nháp BM07',
                self::BM07_SUBMIT => 'Trình duyệt BM07',
                self::BM07_APPROVE => 'Phê duyệt BM07',
                self::BM07_REJECT => 'Từ chối BM07',
            ],
        ];
    }

    public static function getRightsDefinition()
    {
        $definitions = [];
        foreach (self::getRightsGroups() as $group) {
            foreach ($group as $bit => $label) {
                $definitions[$bit] = $label;
            }
        }
        return $definitions;
    }

    public static function hasRight($right)
    {
        return Session::haveRight(self::RIGHT_NAME, (int) $right);
    }

    public static function canViewInventory($entitiesId)
    {
        return self::hasRight(self::RIGHT_VIEW)
            && Session::haveAccessToEntity((int) $entitiesId);
    }

    public static function canCreateInventory($entitiesId)
    {
        return self::hasRight(self::RIGHT_CREATE)
            && (int) $entitiesId >= 0
            && Session::haveAccessToEntity((int) $entitiesId);
    }

    public static function canManageInventory($entitiesId)
    {
        return self::hasRight(self::RIGHT_MANAGE)
            && Session::haveAccessToEntity((int) $entitiesId);
    }

    public static function canDeleteInventory($entitiesId)
    {
        return self::hasRight(self::RIGHT_DELETE)
            && Session::haveAccessToEntity((int) $entitiesId);
    }

    public static function canConfirmSheet($entitiesId)
    {
        return self::hasRight(self::RIGHT_CONFIRM)
            && Session::haveAccessToEntity((int) $entitiesId);
    }

    public static function canUnlockSheet($entitiesId)
    {
        return self::hasRight(self::RIGHT_UNLOCK)
            && Session::haveAccessToEntity((int) $entitiesId);
    }

    public static function canCreatePostInventoryNote($entitiesId, $hasAccessibleSheet = false)
    {
        return self::hasRight(self::RIGHT_NOTE_CREATE)
            && (Session::haveAccessToEntity((int) $entitiesId) || (bool) $hasAccessibleSheet);
    }

    public static function canEditOwnPostInventoryNote($ownerId, $entitiesId, $hasAccessibleSheet = false)
    {
        return (int) $ownerId === (int) Session::getLoginUserID()
            && (Session::haveAccessToEntity((int) $entitiesId) || (bool) $hasAccessibleSheet);
    }

    /**
     * BM-08 Part II is managed by users with the plugin's inventory-management
     * right (the existing Head-Manager profile), subject to inventory Entity access.
     */
    public static function canManageBm08PartTwo($inventoryEntitiesId, $hasAccessibleSheet = false)
    {
        return self::hasRight(self::RIGHT_MANAGE)
            && (Session::haveAccessToEntity((int) $inventoryEntitiesId) || (bool) $hasAccessibleSheet);
    }

    /**
     * Register the right in GLPI and initialize sensible defaults once.
     * Existing user-configured rights are never overwritten on plugin updates.
     */
    /**
     * Register the plugin profile right and apply the agreed role defaults.
     * Operational roles do not receive BM07 approval or rejection rights.
     */
    public static function installRights()
    {
        global $DB;

        $rightName = self::RIGHT_NAME;
        $existing = $DB->request([
            'COUNT' => 'cpt',
            'FROM' => 'glpi_profilerights',
            'WHERE' => ['name' => $rightName],
        ])->current();

        if (!$existing || (int) $existing['cpt'] === 0) {
            if (!ProfileRight::addProfileRights([$rightName])) {
                return false;
            }
        }

        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM' => 'glpi_profiles',
        ]) as $profile) {
            ProfileRight::fillProfileRights((int) $profile['id']);
        }

        $allInventoryRights = self::RIGHT_VIEW | self::RIGHT_CREATE
            | self::RIGHT_MANAGE | self::RIGHT_DELETE | self::RIGHT_CONFIRM
            | self::RIGHT_UNLOCK | self::RIGHT_NOTE_CREATE;
        $preparerRights = self::BM07_VIEW | self::BM07_CREATE
            | self::BM07_UPDATE | self::BM07_DELETE | self::BM07_SUBMIT;
        $approvalRights = self::BM07_APPROVE | self::BM07_REJECT;
        $restrictedBm07Rights = $preparerRights | $approvalRights | self::BM07_MANAGE;

        $superAdminIds = [];
        foreach ($DB->request([
            'SELECT' => ['profiles_id'],
            'DISTINCT' => true,
            'FROM' => 'glpi_profilerights',
            'WHERE' => [
                'name' => 'profile',
                'rights' => ['&', UPDATE],
            ],
        ]) as $admin) {
            $superAdminIds[(int) $admin['profiles_id']] = true;
        }

        foreach ($DB->request([
            'SELECT' => ['id', 'name'],
            'FROM' => 'glpi_profiles',
        ]) as $profile) {
            $profileId = (int) $profile['id'];
            $profileName = mb_strtolower(trim((string) $profile['name']), 'UTF-8');
            $current = $DB->request([
                'SELECT' => ['rights'],
                'FROM' => 'glpi_profilerights',
                'WHERE' => ['profiles_id' => $profileId, 'name' => $rightName],
                'LIMIT' => 1,
            ])->current();
            $rights = $current ? (int) $current['rights'] : 0;

            if ($profileName === 'tổng giám đốc') {
                // Business approver: BM07 view, approve and reject only.
                $rights &= ~$restrictedBm07Rights;
                $rights |= self::BM07_VIEW | $approvalRights;
            } elseif ($profileName === 'head-manager') {
                $rights |= self::RIGHT_VIEW | self::RIGHT_CREATE | self::RIGHT_MANAGE
                    | self::RIGHT_DELETE | self::RIGHT_CONFIRM | self::RIGHT_UNLOCK
                    | self::RIGHT_NOTE_CREATE | $preparerRights;
                $rights &= ~$restrictedBm07Rights;
            } elseif ($profileName === 'trưởng phòng') {
                $rights |= self::RIGHT_VIEW | self::RIGHT_CONFIRM
                    | self::RIGHT_NOTE_CREATE | $preparerRights;
                $rights &= ~$approvalRights;
                $rights &= ~self::BM07_MANAGE;
            } elseif (isset($superAdminIds[$profileId])) {
                // Super-Admin retains technical administration, not business approval.
                $rights |= $allInventoryRights | self::BM07_VIEW;
                $rights &= ~$approvalRights;
                $rights &= ~self::BM07_MANAGE;
            }

            if ($current) {
                $DB->update('glpi_profilerights', ['rights' => $rights], [
                    'profiles_id' => $profileId,
                    'name' => $rightName,
                ]);
            } else {
                $DB->insert('glpi_profilerights', [
                    'profiles_id' => $profileId,
                    'name' => $rightName,
                    'rights' => $rights,
                ]);
            }
        }

        ProfileRight::cleanAllPossibleRights();

        $activeProfileId = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        if ($activeProfileId > 0) {
            $activeRight = $DB->request([
                'SELECT' => ['rights'],
                'FROM' => 'glpi_profilerights',
                'WHERE' => [
                    'profiles_id' => $activeProfileId,
                    'name' => $rightName,
                ],
                'LIMIT' => 1,
            ])->current();
            $_SESSION['glpiactiveprofile'][$rightName] = $activeRight
                ? (int) $activeRight['rights']
                : 0;
            unset($_SESSION['glpimenu']);
        }

        return true;
    }
}
