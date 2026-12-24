<?php

if (!defined('GLPI_ROOT')) {
    die('Direct access not allowed');
}

class PluginDepartmentassetsMenu extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'Tài sản phòng ban';
    }

    public static function getMenuName()
    {
        return 'Tài sản phòng ban';
    }

    public static function getMenuContent()
    {
        $assetsUrl = Plugin::getWebDir('departmentassets', false)
            . '/front/myassets.php';

        $inventoryUrl = Plugin::getWebDir('departmentassets', false)
            . '/front/inventories.php';

        $bm07Url = Plugin::getWebDir('departmentassets', false) . '/front/bm07.php';

        $menu = [
            'is_multi_entries' => true,
            'plugindepartmentassetsmenu' => [
                'title' => 'Tài sản phòng ban',
                'page'  => $assetsUrl,
                'icon'  => 'ti ti-list',
                'links' => [
                    'search' => $assetsUrl,
                ],
            ],
        ];

        require_once __DIR__ . '/permission.class.php';
        if (PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::RIGHT_VIEW)) {
            $menu['departmentassets_inventory'] = [
                'title' => 'Quản lý kiểm kê',
                'page'  => $inventoryUrl,
                'icon'  => 'ti ti-clipboard-check',
                'links' => [
                    'search' => $inventoryUrl,
                ],
            ];
        }

        if (PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::BM07_VIEW)) {
            $menu['departmentassets_bm07'] = [
                'title' => 'Kế hoạch kiểm kê (BM-07)',
                'page' => $bm07Url,
                'icon' => 'ti ti-file-description',
                'links' => ['search' => $bm07Url],
            ];
        }

        return $menu;
    }
}
