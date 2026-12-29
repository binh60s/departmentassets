<?php
include('../../../inc/includes.php');
Session::checkCentralAccess();
require_once __DIR__ . '/../inc/inventory.class.php';
require_once __DIR__ . '/../inc/permission.class.php';
global $DB, $CFG_GLPI;

function plugin_departmentassets_inventory_escape($value)
{
    $value = (string) $value;
    for ($i = 0; $i < 3; $i++) {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $value) {
            break;
        }
        $value = $decoded;
    }
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// The manager right includes inventory creation and all inventory-round administration.
$activeEntity = (int) ($_SESSION['glpiactive_entity'] ?? -1);
if (!PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::RIGHT_VIEW)
    && !PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::RIGHT_MANAGE)) {
    Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
}
$canCreate = PluginDepartmentassetsPermission::canCreateInventory($activeEntity);
$canManage = PluginDepartmentassetsPermission::canManageInventory($activeEntity);
$message = '';
$messageType = 'info';
if (isset($_GET['created']) && (int) $_GET['created'] > 0) {
    $createdId = (int) $_GET['created'];
    $createdRow = $DB->request([
        'SELECT' => ['id', 'name', 'code'],
        'FROM' => 'glpi_plugin_departmentassets_inventories',
        'WHERE' => ['id' => $createdId],
        'LIMIT' => 1,
    ])->current();
    if ($createdRow && Session::haveAccessToEntity((int) ($_SESSION['glpiactive_entity'] ?? -1))) {
        $message = 'Đã tạo đợt kiểm kê ' . $createdRow['code'] . ' – ' . $createdRow['name'] . '. Đợt mới được hiển thị trong danh sách bên dưới.';
        $messageType = 'success';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_inventory'])) {
    $activeEntity = (int) ($_SESSION['glpiactive_entity'] ?? -1);
    if (!PluginDepartmentassetsPermission::canCreateInventory($activeEntity)) {
        Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
    }

    if (isset($_POST['create_inventory'])) {
        $name = trim((string) ($_POST['name'] ?? ''));
        $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
        $start = trim((string) ($_POST['planned_start'] ?? ''));
        $end = trim((string) ($_POST['planned_end'] ?? ''));
        $bm07PlanId = max(0, (int) ($_POST['bm07_plans_id'] ?? 0));
        $activeEntity = (int) ($_SESSION['glpiactive_entity'] ?? -1);

        $validStart = $start === '' || (
            DateTime::createFromFormat('!Y-m-d', $start)
            && DateTime::createFromFormat('!Y-m-d', $start)->format('Y-m-d') === $start
        );
        $validEnd = $end === '' || (
            DateTime::createFromFormat('!Y-m-d', $end)
            && DateTime::createFromFormat('!Y-m-d', $end)->format('Y-m-d') === $end
        );

        if ($name === '' || !preg_match('/^[A-Z0-9_-]{3,64}$/', $code)) {
            $message = 'Không tạo được đợt: vui lòng nhập Tên đợt và Mã đợt. Mã đợt chỉ được gồm chữ A–Z, số 0–9, dấu gạch ngang (-) hoặc gạch dưới (_), không có khoảng trắng. Ví dụ: KK-2027-01.';
            $messageType = 'danger';
        } elseif ($activeEntity < 0 || !Session::haveAccessToEntity($activeEntity)) {
            $message = 'Entity đang chọn không hợp lệ hoặc tài khoản không có quyền truy cập.';
            $messageType = 'danger';
        } elseif (!$validStart || !$validEnd || ($start !== '' && $end !== '' && $end < $start)) {
            $message = 'Ngày bắt đầu hoặc ngày kết thúc không hợp lệ. Ngày kết thúc phải từ ngày bắt đầu trở đi.';
            $messageType = 'danger';
        } elseif ($bm07PlanId > 0 && !(int) ($DB->request(['COUNT' => 'cpt', 'FROM' => 'glpi_plugin_departmentassets_bm07_plans', 'WHERE' => ['id' => $bm07PlanId, 'status' => 'approved', 'entities_id' => $activeEntity]])->current()['cpt'])) {
            $message = 'BM07 được chọn không hợp lệ hoặc chưa được phê duyệt trong Entity hiện tại.';
            $messageType = 'danger';
        } else {
            $transactionStarted = false;
            try {
                $DB->beginTransaction();
                $transactionStarted = true;
                $now = date('Y-m-d H:i:s');
                $inventoryInsert = $DB->insert('glpi_plugin_departmentassets_inventories', [
                    'name' => $name,
                    'code' => $code,
                    'entities_id' => $activeEntity,
                    'status' => 'draft',
                    'planned_start' => $start !== '' ? $start : null,
                    'planned_end' => $end !== '' ? $end : null,
                    'bm07_plans_id' => $bm07PlanId,
                    'created_by' => (int) Session::getLoginUserID(),
                    'date_creation' => $now,
                    'date_mod' => $now,
                ]);

                if (!$inventoryInsert) {
                    throw new RuntimeException(
                        'MariaDB error ' . $DB->errno() . ': ' . $DB->error()
                    );
                }

                $id = (int) $DB->insertId();
                if ($id <= 0) {
                    throw new RuntimeException('Đã INSERT nhưng không lấy được ID đợt kiểm kê.');
                }

                if (!PluginDepartmentassetsInventory::log($id, 'created', 'Tạo đợt kiểm kê.')) {
                    throw new RuntimeException(
                        'Đợt đã được ghi nhưng không ghi được nhật ký: '
                        . $DB->errno() . ' ' . $DB->error()
                    );
                }

                $DB->commit();
                $transactionStarted = false;
                Html::redirect(
                    $CFG_GLPI['root_doc']
                    . '/plugins/departmentassets/front/inventories.php?created=' . $id
                );
            } catch (Throwable $e) {
                if ($transactionStarted) {
                    $DB->rollBack();
                }
                Toolbox::logInFile(
                    'departmentassets',
                    'Inventory creation failed: ' . $e->getMessage() . PHP_EOL
                );
                $message = 'Không tạo được đợt kiểm kê. ' . $e->getMessage();
                $messageType = 'danger';
            }
        }
    }

}

Html::header('Quản lý kiểm kê', $_SERVER['PHP_SELF'], 'tools', 'departmentassets_inventory');
echo "<div class='container-fluid'>";
echo "<div class='d-flex align-items-center justify-content-between mb-3'><h2>Quản lý kiểm kê</h2>";
echo "<a class='btn btn-secondary' href='myassets.php'>Danh sách tài sản</a></div>";
if ($message !== '') {
    echo "<div class='alert alert-" . plugin_departmentassets_inventory_escape($messageType) . ($messageType === 'danger' ? " fw-bold text-danger" : "") . "' role='alert'>" . plugin_departmentassets_inventory_escape($message) . "</div>";
}
if ($canCreate) {
    echo "<div class='card mb-3'><div class='card-header'><strong>Tạo đợt kiểm kê</strong></div><div class='card-body'>";
    echo "<form method='post'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
    echo "<div class='row g-3'>";
    echo "<div class='col-md-4'><label class='form-label'>Tên đợt</label><input class='form-control' name='name' required maxlength='255'></div>";
    echo "<div class='col-md-2'><label class='form-label'>Mã đợt</label><input class='form-control' name='code' required maxlength='64' pattern='[A-Za-z0-9_-]{3,64}' title='Chỉ dùng chữ A-Z, số 0-9, dấu gạch ngang hoặc gạch dưới; không có khoảng trắng.' placeholder='KK-2027-01'><small class='form-text text-muted'>Không nhập khoảng trắng. Ví dụ: KK-2027-01</small></div>";
    echo "<div class='col-md-2'><label class='form-label'>Ngày bắt đầu</label><input class='form-control' type='date' name='planned_start'></div>";
    echo "<div class='col-md-2'><label class='form-label'>Ngày kết thúc</label><input class='form-control' type='date' name='planned_end'></div>";
    echo "<div class='col-md-2 d-flex align-items-end'><button class='btn btn-primary' name='create_inventory' value='1'>Tạo đợt</button></div>";
    echo "<div class='col-md-4'><label class='form-label'>Kế hoạch BM07 (không bắt buộc)</label><select class='form-select' name='bm07_plans_id'><option value='0'>Chưa liên kết BM07</option>";
    foreach ($DB->request(['FROM' => 'glpi_plugin_departmentassets_bm07_plans', 'WHERE' => ['status' => 'approved', 'entities_id' => $activeEntity], 'ORDER' => 'id DESC']) as $plan) {
        $planStart = !empty($plan['start_date']) ? date('d/m/Y', strtotime($plan['start_date'])) : '—';
        $planEnd = !empty($plan['end_date']) ? date('d/m/Y', strtotime($plan['end_date'])) : '—';
        $planLabel = $plan['code'] . ' – ' . $plan['originating_department'] . ' (' . $planStart . '-' . $planEnd . ')';
        echo "<option value='" . (int) $plan['id'] . "'>" . plugin_departmentassets_inventory_escape($planLabel) . "</option>";
    }
    echo "</select><small class='form-text text-muted'>Chỉ chọn BM07 đã phê duyệt trong Entity hiện tại.</small></div></div></form></div></div>";
}
// A department user may not have access to the inventory's parent Entity.
// Show the inventory when at least one of its Sheets belongs to an accessible Entity.
$sheetScope = getEntitiesRestrictCriteria('glpi_plugin_departmentassets_inventory_sheets');
$accessibleInventoryIds = [];
foreach ($DB->request([
    'SELECT' => ['inventories_id'],
    'FROM' => 'glpi_plugin_departmentassets_inventory_sheets',
    'WHERE' => $sheetScope,
]) as $accessibleSheet) {
    $accessibleInventoryIds[(int) $accessibleSheet['inventories_id']] = true;
}

$iterator = $DB->request([
    'SELECT' => '*',
    'FROM' => 'glpi_plugin_departmentassets_inventories',
    'ORDER' => 'id DESC',
]);
echo "<div class='table-responsive'><table class='table table-hover table-striped'>";
echo "<thead><tr><th>Mã</th><th>Đợt kiểm kê</th><th>BM07</th><th>Entity</th><th>Trạng thái</th><th>Snapshot</th><th>Thao tác</th></tr></thead><tbody>";
$hasRows = false;
foreach ($iterator as $row) {
    $inventoryEntityAccessible = Session::haveAccessToEntity((int) $row['entities_id']);
    if (!$inventoryEntityAccessible && !isset($accessibleInventoryIds[(int) $row['id']])) {
        continue;
    }
    $hasRows = true;
    $entityName = Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']);
    $labels = ['draft' => 'Nháp', 'open' => 'Đang kiểm kê', 'locked' => 'Đã khóa', 'closed' => 'Đã chốt'];
    echo "<tr><td>" . plugin_departmentassets_inventory_escape($row['code']) . "</td>";
    echo "<td><a href='inventory.php?id=" . (int) $row['id'] . "'><strong>" . plugin_departmentassets_inventory_escape($row['name']) . "</strong></a></td>";
    $linkedPlan = !empty($row['bm07_plans_id']) ? $DB->request(['SELECT' => ['id', 'code'], 'FROM' => 'glpi_plugin_departmentassets_bm07_plans', 'WHERE' => ['id' => (int) $row['bm07_plans_id']], 'LIMIT' => 1])->current() : null;
    echo "<td>" . ($linkedPlan ? "<a href='" . $CFG_GLPI['root_doc'] . "/plugins/departmentassets/front/bm07.php?id=" . (int) $linkedPlan['id'] . "'>" . plugin_departmentassets_inventory_escape($linkedPlan['code']) . "</a>" : '—') . "</td>";
    echo "<td>" . plugin_departmentassets_inventory_escape($entityName) . "</td>";
    echo "<td>" . plugin_departmentassets_inventory_escape($labels[$row['status']] ?? $row['status']) . "</td>";
    echo "<td>" . plugin_departmentassets_inventory_escape($row['snapshot_at'] ?: '—') . "</td><td class='text-nowrap'>";
    if ($canManage && $row['status'] === 'draft'
        && $activeEntity === (int) $row['entities_id']) {
        echo "<a class='btn btn-sm btn-primary' href='review.php?id=" . (int) $row['id'] . "'>Rà soát phạm vi</a> ";
    }
    echo "</td></tr>";
}
if (!$hasRows) {
    echo "<tr><td colspan='7' class='text-center text-muted'>Chưa có đợt kiểm kê.</td></tr>";
}
echo "</tbody></table></div></div>";

// Audit view: show creation events only for inventories visible to this user.
$visibleInventoryIds = [];
foreach ($DB->request([
    'SELECT' => ['id', 'entities_id'],
    'FROM' => 'glpi_plugin_departmentassets_inventories',
]) as $visibleInventory) {
    $visibleId = (int) $visibleInventory['id'];
    if (
        Session::haveAccessToEntity((int) $visibleInventory['entities_id'])
        || isset($accessibleInventoryIds[$visibleId])
    ) {
        $visibleInventoryIds[$visibleId] = true;
    }
}

$creationLogs = $DB->request([
    'SELECT' => ['id', 'inventories_id', 'users_id', 'details', 'date_creation'],
    'FROM' => 'glpi_plugin_departmentassets_inventory_logs',
    'WHERE' => ['action' => 'created'],
    'ORDER' => 'date_creation DESC, id DESC',
    'LIMIT' => 200,
]);

echo "<div class='card mt-3'><div class='card-header'><strong>Nhật ký hoạt động tạo đợt</strong><span class='text-muted ms-2'>Tối đa 200 lần tạo gần nhất trong phạm vi được phép xem</span></div>";
echo "<div class='table-responsive'><table class='table table-sm table-striped mb-0'><thead><tr><th>Thời điểm</th><th>Người tạo</th><th>Mã đợt</th><th>Tên đợt</th><th>Chi tiết</th></tr></thead><tbody>";
$hasCreationLogs = false;
foreach ($creationLogs as $log) {
    $loggedInventoryId = (int) $log['inventories_id'];
    if (!isset($visibleInventoryIds[$loggedInventoryId])) {
        continue;
    }
    $loggedInventory = $DB->request([
        'SELECT' => ['id', 'code', 'name'],
        'FROM' => 'glpi_plugin_departmentassets_inventories',
        'WHERE' => ['id' => $loggedInventoryId],
        'LIMIT' => 1,
    ])->current();
    if (!$loggedInventory) {
        continue;
    }
    $hasCreationLogs = true;
    echo "<tr><td class='text-nowrap'>" . plugin_departmentassets_inventory_escape($log['date_creation']) . "</td>";
    echo "<td>" . plugin_departmentassets_inventory_escape(getUserName((int) $log['users_id'])) . "</td>";
    echo "<td class='text-nowrap'>" . plugin_departmentassets_inventory_escape($loggedInventory['code']) . "</td>";
    echo "<td><a href='inventory.php?id=" . (int) $loggedInventoryId . "'>" . plugin_departmentassets_inventory_escape($loggedInventory['name']) . "</a></td>";
    echo "<td>" . plugin_departmentassets_inventory_escape($log['details'] ?: '—') . "</td></tr>";
}
if (!$hasCreationLogs) {
    echo "<tr><td colspan='5' class='text-center text-muted'>Chưa có nhật ký tạo đợt trong phạm vi được phép xem.</td></tr>";
}
echo "</tbody></table></div></div>";
echo "<br/><br/><br/><br/>";
Html::footer();
