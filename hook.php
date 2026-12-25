<?php

function plugin_departmentassets_install()
{
    global $DB;

    $query = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_preferences` (
        `id` int unsigned NOT NULL AUTO_INCREMENT,
        `users_id` int unsigned NOT NULL,
        `columns_order` text,
        `columns_visible` text,
        `date_mod` timestamp NULL DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `users_id` (`users_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    if (!$DB->queryOrDie($query, "Create department assets preferences table")) {
        return false;
    }

    require_once __DIR__ . '/inc/inventory.class.php';
    require_once __DIR__ . '/inc/permission.class.php';
    require_once __DIR__ . '/inc/bm07.class.php';
    require_once __DIR__ . '/inc/isofilepattern.class.php';
    require_once __DIR__ . '/inc/workflow.class.php';
    if (!PluginDepartmentassetsInventory::installSchema()
        || !PluginDepartmentassetsInventory::installNotesSchema()
        || !PluginDepartmentassetsBm07::installSchema()
        || !PluginDepartmentassetsIsoFilePattern::installSchema()
        || !PluginDepartmentassetsWorkflow::installSchema()) {
        return false;
    }
    return PluginDepartmentassetsPermission::installRights();
}

/**
 * Upgrade schema without uninstalling or deleting existing inventory records.
 */
function plugin_departmentassets_update()
{
    require_once __DIR__ . '/inc/inventory.class.php';
    require_once __DIR__ . '/inc/permission.class.php';
    require_once __DIR__ . '/inc/bm07.class.php';
    require_once __DIR__ . '/inc/isofilepattern.class.php';
    require_once __DIR__ . '/inc/workflow.class.php';
    if (!PluginDepartmentassetsInventory::installScopeSchema()
        || !PluginDepartmentassetsInventory::installNotesSchema()
        || !PluginDepartmentassetsBm07::installSchema()
        || !PluginDepartmentassetsIsoFilePattern::installSchema()
        || !PluginDepartmentassetsWorkflow::installSchema()) {
        return false;
    }
    if (!PluginDepartmentassetsPermission::installRights()) {
        return false;
    }
    return PluginDepartmentassetsPermission::resetBm07ProfileRights();
}

/**
 * Keep inventory history and user preferences when uninstalling the plugin.
 * Data removal must be an explicit, separately backed-up administrative task.
 */
function plugin_departmentassets_uninstall()
{
    return true;
}

/**
 * Add plugin search options:
 * - Connected computer for Peripheral, through GLPI's computers_items relation.
 * - Configuration/comment for the CCDC Generic Object.
 */
function plugin_departmentassets_getAddSearchOptionsNew($itemtype)
{
    global $DB;

    $options = [];

    if ($itemtype === 'Peripheral') {
        $options[] = [
            'id'            => 9501,
            'table'         => 'glpi_computers',
            'field'         => 'name',
            'name'          => __('Máy tính đang kết nối'),
            'datatype'      => 'itemlink',
            'forcegroupby'  => true,
            'massiveaction' => false,
            'joinparams'    => [
                'beforejoin' => [
                    'table'      => 'glpi_computers_items',
                    'joinparams' => [
                        'jointype'          => 'itemtype_item',
                        'specific_itemtype' => 'Peripheral',
                    ],
                ],
            ],
        ];
    }

    if ($itemtype === 'Monitor') {
        $options[] = [
            'id'            => 9502,
            'table'         => 'glpi_computers',
            'field'         => 'name',
            'name'          => __('Máy tính đang kết nối'),
            'datatype'      => 'itemlink',
            'forcegroupby'  => true,
            'massiveaction' => false,
            'joinparams'    => [
                'beforejoin' => [
                    'table'      => 'glpi_computers_items',
                    'joinparams' => [
                        'jointype'          => 'itemtype_item',
                        'specific_itemtype' => 'Monitor',
                    ],
                ],
            ],
        ];
    }

    if (!class_exists($itemtype)) {
        return $options;
    }

    $item = getItemForItemtype($itemtype);
    if (!$item || !method_exists($item, 'getTable')
        || $item->getTable() !== 'glpi_plugin_genericobject_ccdcbanghes'
        || !$DB->fieldExists('glpi_plugin_genericobject_ccdcbanghes', 'comment')) {
        return $options;
    }

    $options[] = [
        'id'           => 9002,
        'table'        => 'glpi_plugin_genericobject_ccdcbanghes',
        'field'        => 'comment',
        'name'         => 'Cấu hình/Thông số',
        'datatype'     => 'text',
        'massiveaction'=> false,
        'nosearch'     => false,
        'nodisplay'    => false,
    ];

    return $options;
}
