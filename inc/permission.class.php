<?php

/**
 * Plugin-specific authorization for inventory workflows.
 *
 * RIGHT_MANAGE bundles inventory-round administration. Department opinions
 * have a separate permission and remain editable/deletable only by their creator.
 * GLPI Entity access remains mandatory for entity-scoped operations.
 */
class PluginDepartmentassetsPermission
{
    const RIGHT_NAME = 'plugin_departmentassets_inventory';

    const RIGHT_VIEW    = READ;
    const RIGHT_MANAGE  = UPDATE;
    const RIGHT_CONFIRM = 128; // Sheet confirmation + department opinion permission.
    const RIGHT_BM08_APPROVE = 8388608; // Reserved independent BM-08 approval permission.
    const RIGHT_BM08_REJECT  = 16777216; // Reserved independent BM-08 rejection permission.

    const BM07_VIEW   = 1024;
    const BM07_CREATE = 2048;
    const BM07_UPDATE = 4096;
    const BM07_DELETE = 8192;
    const BM07_SUBMIT = 16384;
    const BM07_APPROVE = 32768;
    const BM07_MANAGE = 65536; // Legacy bit; no longer exposed.
    const BM07_REJECT = 131072;
    const ISO_PATTERN_MANAGE = 262144;

    const WORKFLOW_VIEW = 524288;
    const WORKFLOW_CREATE = 1048576;
    const WORKFLOW_ROUTE = 2097152;
    const WORKFLOW_MANAGE = 4194304;

    public static function getRightsGroups()
    {
        return [
            'A. Đợt kiểm kê' => [
                self::RIGHT_VIEW => 'Xem danh sách và chi tiết đợt kiểm kê',
                self::RIGHT_MANAGE => 'Quản lý đợt (tạo đợt, rà soát phạm vi, tạo Snapshot, xóa đợt/Snapshot, mở khóa Sheet, trình duyệt BM-08, biên tập Part II và chốt đợt)',
                self::RIGHT_CONFIRM => 'Xác nhận Sheet kiểm kê + Tạo ý kiến phòng ban',
                self::RIGHT_BM08_APPROVE => 'Phê duyệt BM-08',
                self::RIGHT_BM08_REJECT => 'Từ chối BM-08',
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
            'C. Quy trình BM01–BM03' => [
                self::WORKFLOW_VIEW => 'Xem quy trình BM01–BM03',
                self::WORKFLOW_CREATE => 'Khởi tạo quy trình từ Ticket',
                self::WORKFLOW_ROUTE => 'Chuyển tiếp, trả lại hoặc giao lại quy trình',
                self::WORKFLOW_MANAGE => 'Tạo/sửa BM02, BM03 và hoàn tất quy trình',
            ],
            'D. Tài liệu ISO' => [
                self::ISO_PATTERN_MANAGE => 'Quản lý quy tắc tên file ISO',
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
        return (self::hasRight(self::RIGHT_VIEW) || self::hasRight(self::RIGHT_MANAGE))
            && Session::haveAccessToEntity((int) $entitiesId);
    }

    public static function canCreateInventory($entitiesId)
    {
        return self::hasRight(self::RIGHT_MANAGE)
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
        return self::hasRight(self::RIGHT_MANAGE)
            && Session::haveAccessToEntity((int) $entitiesId);
    }

    /**
     * Saving a draft and confirming/locking a Sheet share RIGHT_CONFIRM.
     * RIGHT_MANAGE also grants this capability. Entity access remains mandatory.
     */
    public static function canConfirmSheet($entitiesId)
    {
        return (self::hasRight(self::RIGHT_MANAGE) || self::hasRight(self::RIGHT_CONFIRM))
            && Session::haveAccessToEntity((int) $entitiesId);
    }

    public static function canUnlockSheet($entitiesId)
    {
        return self::hasRight(self::RIGHT_MANAGE)
            && Session::haveAccessToEntity((int) $entitiesId);
    }

    public static function canCreatePostInventoryNote($entitiesId, $hasAccessibleSheet = false)
    {
        return (self::hasRight(self::RIGHT_MANAGE) || self::hasRight(self::RIGHT_CONFIRM))
            && (Session::haveAccessToEntity((int) $entitiesId) || (bool) $hasAccessibleSheet);
    }

    /**
     * A department participant may manage only their own opinion while the
     * round is open. Entity scope is satisfied by direct access to the round
     * Entity or GLPI access to at least one Sheet Entity in that round.
     */
    public static function canManageOwnPostInventoryNote(
        $ownerId,
        $inventoryEntitiesId,
        $hasAccessibleSheet = false,
        $inventoryStatus = 'open'
    ) {
        return (int) $ownerId === (int) Session::getLoginUserID()
            && (string) $inventoryStatus === 'open'
            && (self::hasRight(self::RIGHT_MANAGE) || self::hasRight(self::RIGHT_CONFIRM))
            && (
                Session::haveAccessToEntity((int) $inventoryEntitiesId)
                || (bool) $hasAccessibleSheet
            );
    }

    /**
     * Backward-compatible alias for existing integrations.
     */
    public static function canEditOwnPostInventoryNote(
        $ownerId,
        $entitiesId,
        $hasAccessibleSheet = false,
        $inventoryStatus = 'open'
    ) {
        return self::canManageOwnPostInventoryNote(
            $ownerId,
            $entitiesId,
            $hasAccessibleSheet,
            $inventoryStatus
        );
    }

    /**
     * BM-08 Part II is part of inventory management and is editable only
     * while the inventory remains open, subject to GLPI Entity access.
     */
    public static function canManageBm08PartTwo($inventoryEntitiesId, $hasAccessibleSheet = false)
    {
        return self::hasRight(self::RIGHT_MANAGE)
            && (Session::haveAccessToEntity((int) $inventoryEntitiesId) || (bool) $hasAccessibleSheet);
    }

    /**
     * Synchronize the plugin rights for the profile currently selected in GLPI.
     *
     * GLPI calls the change_profile hook after replacing glpiactiveprofile.
     * Keeping this value synchronized prevents permissions from the previous
     * profile remaining active in the current session.
     */
    public static function changeProfile()
    {
        global $DB;

        $activeProfileId = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        if ($activeProfileId <= 0) {
            return;
        }

        $activeRight = $DB->request([
            'SELECT' => ['rights'],
            'FROM' => 'glpi_profilerights',
            'WHERE' => [
                'profiles_id' => $activeProfileId,
                'name' => self::RIGHT_NAME,
            ],
            'LIMIT' => 1,
        ])->current();

        $_SESSION['glpiactiveprofile'][self::RIGHT_NAME] = $activeRight
            ? (int) $activeRight['rights']
            : 0;

        unset($_SESSION['glpimenu']);
    }

    /**
     * Register the plugin right and ensure every GLPI profile has a rights row.
     * BM07 rights are intentionally left for the administrator to configure.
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

        // Remove superseded BM-08 permission bits from every Profile while
        // preserving the current view/manage/confirm rights and all BM07 rights.
        $legacyBm08Mask = CREATE | DELETE | 256 | 512;
        foreach ($DB->request([
            'SELECT' => ['profiles_id', 'rights'],
            'FROM' => 'glpi_profilerights',
            'WHERE' => ['name' => $rightName],
        ]) as $row) {
            $rights = (int) $row['rights'] & ~$legacyBm08Mask;
            if ($rights !== (int) $row['rights']) {
                $DB->update('glpi_profilerights', ['rights' => $rights], [
                    'profiles_id' => (int) $row['profiles_id'],
                    'name' => $rightName,
                ]);
            }
        }

        ProfileRight::cleanAllPossibleRights();

        self::changeProfile();

        return true;
    }

    /**
     * Clear legacy BM07 defaults once during upgrade, preserving all group A
     * inventory-round permissions. Administrators then select rights per profile.
     */
    public static function resetBm07ProfileRights()
    {
        global $DB;

        $bm07Mask = self::BM07_VIEW | self::BM07_CREATE | self::BM07_UPDATE
            | self::BM07_DELETE | self::BM07_SUBMIT | self::BM07_APPROVE
            | self::BM07_MANAGE | self::BM07_REJECT;

        foreach ($DB->request([
            'SELECT' => ['profiles_id', 'rights'],
            'FROM' => 'glpi_profilerights',
            'WHERE' => ['name' => self::RIGHT_NAME],
        ]) as $row) {
            $rights = (int) $row['rights'] & ~$bm07Mask;
            $DB->update('glpi_profilerights', ['rights' => $rights], [
                'profiles_id' => (int) $row['profiles_id'],
                'name' => self::RIGHT_NAME,
            ]);
        }

        $activeProfileId = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
        if ($activeProfileId > 0) {
            $current = $DB->request([
                'SELECT' => ['rights'],
                'FROM' => 'glpi_profilerights',
                'WHERE' => [
                    'profiles_id' => $activeProfileId,
                    'name' => self::RIGHT_NAME,
                ],
                'LIMIT' => 1,
            ])->current();
            $_SESSION['glpiactiveprofile'][self::RIGHT_NAME] = $current
                ? (int) $current['rights']
                : 0;
            unset($_SESSION['glpimenu']);
        }

        return true;
    }

}

