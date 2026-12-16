<?php

/**
 * Plugin-specific authorization for inventory Sheet workflow actions.
 *
 * GLPI Entity access is always checked separately for the Sheet's Entity.
 * These checks intentionally do not depend on the global config UPDATE right.
 */
class PluginDepartmentassetsPermission
{
    public static function getActiveProfileId()
    {
        return (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);
    }

    public static function canConfirmSheet($entitiesId)
    {
        $allowedProfiles = [4, 9, 11];

        return in_array(self::getActiveProfileId(), $allowedProfiles, true)
            && Session::haveAccessToEntity((int) $entitiesId);
    }

    public static function canUnlockSheet($entitiesId)
    {
        return self::getActiveProfileId() === 9
            && Session::haveAccessToEntity((int) $entitiesId);
    }
}
