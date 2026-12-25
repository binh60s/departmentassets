<?php

use Glpi\Plugin\Hooks;

function plugin_init_departmentassets()
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS[Hooks::CSRF_COMPLIANT]['departmentassets'] = true;
    $PLUGIN_HOOKS[Hooks::ADD_CSS]['departmentassets'] = 'css/departmentassets.css';
    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['departmentassets'] = 'js/departmentassets.js';

    require_once __DIR__ . '/inc/menu.class.php';
    require_once __DIR__ . '/inc/profile.class.php';
    require_once __DIR__ . '/inc/permission.class.php';
    require_once __DIR__ . '/inc/workflowtab.class.php';

    Plugin::registerClass(PluginDepartmentassetsProfile::class, [
        'addtabon' => ['Profile'],
    ]);
    Plugin::registerClass(PluginDepartmentassetsWorkflowTab::class, [
        'addtabon' => ['Ticket'],
    ]);

    // Refresh plugin-specific rights whenever GLPI switches the active profile.
    $PLUGIN_HOOKS[Hooks::CHANGE_PROFILE]['departmentassets'] = [
        PluginDepartmentassetsPermission::class,
        'changeProfile',
    ];

    if (Session::getLoginUserID()) {
        $PLUGIN_HOOKS[Hooks::MENU_TOADD]['departmentassets'] = [
            'tools' => PluginDepartmentassetsMenu::class,
        ];
    }
}

function plugin_version_departmentassets()
{
    return [
        'name'         => 'Tài sản phòng ban',
        'version'      => '1.0.50',
        'author'       => 'TS24',
        'license'      => 'GPLv2+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => '10.0.0',
                'max' => '10.0.99',
            ],
        ],
    ];
}

function plugin_departmentassets_check_prerequisites()
{
    return version_compare(GLPI_VERSION, '10.0.0', '>=');
}

function plugin_departmentassets_check_config($verbose = false)
{
    return true;
}
