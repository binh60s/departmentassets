<?php

if (!defined('GLPI_ROOT')) {
    die('Direct access not allowed');
}

class PluginDepartmentassetsWorkflowTab extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'Quy trình BM01-BM03';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Ticket && (int) $item->getID() > 0
            && $item->canViewItem()) {
            require_once __DIR__ . '/workflow.class.php';
            $workflow = PluginDepartmentassetsWorkflow::getByTicket((int) $item->getID());
            $userId = (int) Session::getLoginUserID();
            $canManageExisting = Session::haveRight(PluginDepartmentassetsPermission::RIGHT_NAME, PluginDepartmentassetsPermission::WORKFLOW_VIEW)
                || Session::haveRight(PluginDepartmentassetsPermission::RIGHT_NAME, PluginDepartmentassetsPermission::WORKFLOW_ROUTE)
                || Session::haveRight(PluginDepartmentassetsPermission::RIGHT_NAME, PluginDepartmentassetsPermission::WORKFLOW_MANAGE);
            if (!$workflow || $canManageExisting || (int) ($workflow['created_by'] ?? 0) === $userId) {
                return self::createTabEntry(self::getTypeName());
            }
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Ticket && (int) $item->getID() > 0) {
            global $CFG_GLPI;
            require_once __DIR__ . '/workflow.class.php';
            $url = $CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/workflow.php?tickets_id='
                . (int) $item->getID();
            echo '<div class="center"><a class="btn btn-primary" href="'
                . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
                . '"><i class="ti ti-route"></i> Mở quy trình BM01–BM03</a></div>';
        }
        return true;
    }
}
