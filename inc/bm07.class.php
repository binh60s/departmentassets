<?php
require_once __DIR__ . '/permission.class.php';

/**
 * BM-07: ISO inventory plan. This record documents intent; it never changes
 * inventory snapshots or limits the asset scope used by the inventory engine.
 */
class PluginDepartmentassetsBm07
{
    const TABLE = 'glpi_plugin_departmentassets_bm07_plans';
    const APPROVALS = 'glpi_plugin_departmentassets_bm07_approvals';

    public static function installSchema()
    {
        global $DB;
        $queries = [
            "CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `code` varchar(64) NOT NULL,
                `title` varchar(255) NOT NULL DEFAULT 'KẾ HOẠCH KIỂM KÊ TÀI SẢN',
                `inventories_id` int unsigned NOT NULL DEFAULT 0,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `originating_department` varchar(255) NOT NULL DEFAULT '',
                `plan_date` date DEFAULT NULL,
                `scope_text` text,
                `method_text` text,
                `start_date` date DEFAULT NULL,
                `end_date` date DEFAULT NULL,
                `committee_text` text,
                `status` varchar(20) NOT NULL DEFAULT 'draft',
                `created_by` int unsigned NOT NULL DEFAULT 0,
                `submitted_by` int unsigned NOT NULL DEFAULT 0,
                `submitted_at` datetime DEFAULT NULL,
                `approved_by` int unsigned NOT NULL DEFAULT 0,
                `approved_at` datetime DEFAULT NULL,
                `date_creation` datetime DEFAULT NULL,
                `date_mod` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_code` (`code`),
                KEY `entities_status` (`entities_id`, `status`),
                KEY `inventories_id` (`inventories_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `" . self::APPROVALS . "` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `bm07_plans_id` int unsigned NOT NULL,
                `decision` varchar(20) NOT NULL,
                `note` text,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `date_creation` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `plan_date` (`bm07_plans_id`, `date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ];
        foreach ($queries as $sql) {
            if (!$DB->queryOrDie($sql, 'Install BM-07 schema')) {
                return false;
            }
        }
        $inventoryTable = 'glpi_plugin_departmentassets_inventories';
        if (!$DB->fieldExists($inventoryTable, 'bm07_plans_id')) {
            if (!$DB->queryOrDie("ALTER TABLE `$inventoryTable` ADD `bm07_plans_id` int unsigned NOT NULL DEFAULT 0, ADD KEY `bm07_plans_id` (`bm07_plans_id`)", 'Add BM07 link to inventory rounds')) return false;
        }
        // Migrate legacy references without deleting old BM07 records.
        $DB->queryOrDie("UPDATE `$inventoryTable` i INNER JOIN (SELECT `inventories_id`, MIN(`id`) AS `plan_id` FROM `" . self::TABLE . "` WHERE `inventories_id` > 0 GROUP BY `inventories_id`) legacy ON legacy.`inventories_id` = i.`id` SET i.`bm07_plans_id` = legacy.`plan_id` WHERE i.`bm07_plans_id` = 0", 'Migrate legacy BM07 links');
        return true;
    }

    public static function get($id)
    {
        global $DB;
        return $DB->request([
            'FROM' => self::TABLE,
            'WHERE' => ['id' => (int) $id],
            'LIMIT' => 1
        ])->current();
    }

    public static function canView($row)
    {
        return $row
            && PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::BM07_VIEW)
            && Session::haveAccessToEntity((int) $row['entities_id']);
    }

    public static function canCreate($entityId)
    {
        return PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::BM07_CREATE)
            && Session::haveAccessToEntity((int) $entityId);
    }

    public static function canEdit($row)
    {
        return self::canView($row)
            && in_array($row['status'], ['draft', 'rejected'], true)
            && PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::BM07_UPDATE);
    }

    public static function canDelete($row)
    {
        return self::canView($row)
            && $row['status'] === 'draft'
            && PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::BM07_DELETE);
    }

    public static function canSubmit($row)
    {
        return self::canView($row)
            && $row['status'] === 'draft'
            && PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::BM07_SUBMIT);
    }

    public static function canApprove($row)
    {
        return self::canView($row)
            && $row['status'] === 'pending'
            && PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::BM07_APPROVE);
    }

    public static function canReject($row)
    {
        return self::canView($row)
            && $row['status'] === 'pending'
            && PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::BM07_REJECT);
    }

    public static function addApproval($id, $decision, $note = '')
    {
        global $DB;
        return $DB->insert(self::APPROVALS, [
            'bm07_plans_id' => (int) $id,
            'decision' => $decision,
            'note' => $note,
            'users_id' => (int) Session::getLoginUserID(),
            'date_creation' => date('Y-m-d H:i:s')
        ]);
    }
}
