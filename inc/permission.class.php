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

    public static function getRightsDefinition()
    {
        return [
            self::RIGHT_VIEW    => 'Xem danh sách và chi tiết đợt kiểm kê',
            self::RIGHT_CREATE  => 'Tạo đợt kiểm kê',
            self::RIGHT_MANAGE  => 'Quản lý đợt: rà soát phạm vi, tạo Snapshot và chốt đợt',
            self::RIGHT_DELETE  => 'Xóa đợt kiểm kê và Snapshot',
            self::RIGHT_CONFIRM => 'Xác nhận Sheet kiểm kê',
            self::RIGHT_UNLOCK  => 'Mở khóa Sheet đã xác nhận',
            self::RIGHT_NOTE_CREATE => 'Tạo ghi nhận sau kiểm kê (BM-09)',
        ];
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
     * BM-08 Part II is editable only while the user is operating in the
     * dedicated "Head manager" Entity. This is an Entity check, not a profile check.
     */
    public static function canManageBm08PartTwo($inventoryEntitiesId, $hasAccessibleSheet = false)
    {
        global $DB;

        $activeEntityId = (int) ($_SESSION['glpiactive_entity'] ?? -1);
        if ($activeEntityId <= 0
            || !(Session::haveAccessToEntity((int) $inventoryEntitiesId) || (bool) $hasAccessibleSheet)) {
            return false;
        }

        $entity = $DB->request([
            'SELECT' => ['id', 'name'],
            'FROM' => 'glpi_entities',
            'WHERE' => ['id' => $activeEntityId],
            'LIMIT' => 1,
        ])->current();

        $name = mb_strtolower(trim((string) ($entity['name'] ?? '')), 'UTF-8');
        $normalized = preg_replace('/[\\s_-]+/u', '', $name);
        return $normalized === 'headmanager';
    }

    /**
     * Register the right in GLPI and initialize sensible defaults once.
     * Existing user-configured rights are never overwritten on plugin updates.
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

            $allRights = self::RIGHT_VIEW
                | self::RIGHT_CREATE
                | self::RIGHT_MANAGE
                | self::RIGHT_DELETE
                | self::RIGHT_CONFIRM
                | self::RIGHT_UNLOCK
                | self::RIGHT_NOTE_CREATE;

            // Super-admin profiles are identified by GLPI's own profile UPDATE right.
            foreach ($DB->request([
                'SELECT' => ['profiles_id'],
                'DISTINCT' => true,
                'FROM' => 'glpi_profilerights',
                'WHERE' => [
                    'name' => 'profile',
                    'rights' => ['&', UPDATE],
                ],
            ]) as $row) {
                $DB->update('glpi_profilerights', ['rights' => $allRights], [
                    'profiles_id' => (int) $row['profiles_id'],
                    'name' => $rightName,
                ]);
            }

            // TS24's named operational profiles receive the agreed defaults.
            foreach ($DB->request([
                'SELECT' => ['id', 'name'],
                'FROM' => 'glpi_profiles',
            ]) as $profile) {
                $name = mb_strtolower(trim((string) $profile['name']), 'UTF-8');
                $rights = null;

                if ($name === 'head-manager') {
                    $rights = $allRights;
                } elseif ($name === 'trưởng phòng') {
                    $rights = self::RIGHT_VIEW | self::RIGHT_CONFIRM | self::RIGHT_NOTE_CREATE;
                }

                if ($rights !== null) {
                    $DB->update('glpi_profilerights', ['rights' => $rights], [
                        'profiles_id' => (int) $profile['id'],
                        'name' => $rightName,
                    ]);
                }
            }
        } else {
            // Add a zero-valued row for profiles created after the right was introduced.
            foreach ($DB->request([
                'SELECT' => ['id'],
                'FROM' => 'glpi_profiles',
            ]) as $profile) {
                ProfileRight::fillProfileRights((int) $profile['id']);
            }
        }

        // Existing profiles keep their configured rights; only add the BM-09
        // create bit to the agreed operational roles and GLPI Super-Admins.
        foreach ($DB->request([
            'SELECT' => ['id', 'name'],
            'FROM' => 'glpi_profiles',
        ]) as $profile) {
            $profileName = mb_strtolower(trim((string) $profile['name']), 'UTF-8');
            if ($profileName === 'head-manager' || $profileName === 'trưởng phòng') {
                $current = $DB->request([
                    'SELECT' => ['rights'],
                    'FROM' => 'glpi_profilerights',
                    'WHERE' => ['profiles_id' => (int) $profile['id'], 'name' => $rightName],
                    'LIMIT' => 1,
                ])->current();
                if ($current) {
                    $DB->update('glpi_profilerights', [
                        'rights' => ((int) $current['rights']) | self::RIGHT_NOTE_CREATE,
                    ], ['profiles_id' => (int) $profile['id'], 'name' => $rightName]);
                }
            }
        }

        foreach ($DB->request([
            'SELECT' => ['profiles_id'],
            'DISTINCT' => true,
            'FROM' => 'glpi_profilerights',
            'WHERE' => ['name' => 'profile', 'rights' => ['&', UPDATE]],
        ]) as $row) {
            $current = $DB->request([
                'SELECT' => ['rights'],
                'FROM' => 'glpi_profilerights',
                'WHERE' => ['profiles_id' => (int) $row['profiles_id'], 'name' => $rightName],
                'LIMIT' => 1,
            ])->current();
            if ($current) {
                $DB->update('glpi_profilerights', [
                    'rights' => ((int) $current['rights']) | self::RIGHT_NOTE_CREATE,
                ], ['profiles_id' => (int) $row['profiles_id'], 'name' => $rightName]);
            }
        }

        ProfileRight::cleanAllPossibleRights();

        // Refresh the currently logged-in profile after an in-place plugin upgrade.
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
