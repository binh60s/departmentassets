<?php

if (!defined('GLPI_ROOT')) {
    die('Direct access not allowed');
}

/**
 * Adds the Department Assets workflow-rights tab to GLPI profile forms.
 */
class PluginDepartmentassetsProfile extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'Quy trình tài sản';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Profile && (int) $item->getID() > 0) {
            return self::createTabEntry(self::getTypeName());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Profile && (int) $item->getID() > 0) {
            self::showForProfile((int) $item->getID());
        }
        return true;
    }

    public static function showForProfile($profilesId)
    {
        global $DB, $CFG_GLPI;
        require_once __DIR__ . '/permission.class.php';

        $profilesId = (int) $profilesId;
        $row = $DB->request([
            'SELECT' => ['rights'],
            'FROM' => 'glpi_profilerights',
            'WHERE' => [
                'profiles_id' => $profilesId,
                'name' => PluginDepartmentassetsPermission::RIGHT_NAME,
            ],
            'LIMIT' => 1,
        ])->current();

        $currentRights = $row ? (int) $row['rights'] : 0;
        $canEdit = Session::haveRight('profile', UPDATE);
        $groups = PluginDepartmentassetsPermission::getRightsGroups();

        echo "<div class='spaced'>";
        echo "<div class='alert alert-info'>Quyền trong tab này được cấu hình độc lập theo từng thao tác. Người dùng vẫn phải có quyền truy cập Entity tương ứng của GLPI.</div>";
        echo "<form method='post' action='"
            . htmlspecialchars($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/profile.php', ENT_QUOTES, 'UTF-8')
            . "'>";
        echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
        echo Html::hidden('profiles_id', ['value' => $profilesId]);
        echo "<div class='table-responsive'><table class='tab_cadre_fixehov table'>";
        echo "<thead><tr><th>Quyền thao tác</th><th class='text-center'>Cho phép</th></tr></thead><tbody>";

        foreach ($groups as $groupName => $definitions) {
            echo "<tr class='table-secondary'><th colspan='2'>"
                . htmlspecialchars($groupName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . "</th></tr>";
            foreach ($definitions as $bit => $label) {
                $checked = (($currentRights & (int) $bit) === (int) $bit) ? ' checked' : '';
                $disabled = $canEdit ? '' : ' disabled';
                echo "<tr><td>" . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</td>";
                echo "<td class='text-center'><input type='checkbox' name='rights[]' value='"
                    . (int) $bit . "'" . $checked . $disabled . "></td></tr>";
            }
        }

        echo "<tr class='table-secondary'><th colspan='2'>D. BM08 – Báo cáo kiểm kê</th></tr>";
        echo "<tr><td colspan='2'>Phần II BM08 hiện sử dụng quyền “Quản lý đợt kiểm kê” ở nhóm A. Các quyền riêng cho BM08 sẽ được tách khi hoàn thiện chức năng khóa/mở khóa và quản lý báo cáo.</td></tr>";
        echo "</tbody></table></div>";
        if ($canEdit) {
            echo "<div class='center'>";
            echo "<button class='btn btn-primary' type='submit' name='save_departmentassets_rights' value='1'>"
                . "<i class='ti ti-device-floppy'></i> Lưu quyền Quy trình tài sản</button>";
            echo "</div>";
        } else {
            echo "<div class='alert alert-warning'>Bạn chỉ có quyền xem. Cần quyền cập nhật Profile để thay đổi phân quyền.</div>";
        }
        echo "</form></div>";
    }
}
