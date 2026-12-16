<?php
include('../../../inc/includes.php');
require_once __DIR__ . '/../inc/inventory.class.php';
Session::checkCentralAccess();
require_once __DIR__ . '/../inc/inventory.class.php';

global $DB, $CFG_GLPI;

function plugin_departmentassets_post_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function plugin_departmentassets_post_user($userId)
{
    return (int) $userId > 0 ? getUserName((int) $userId) : '—';
}

function plugin_departmentassets_post_sheet_label($value)
{
    // Sheet names may contain a full Entity path; show only the final department.
    $value = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $parts = preg_split('/\\s*>\\s*/u', $value);
    $label = trim((string) end($parts));
    return $label !== '' ? $label : '—';
}

function plugin_departmentassets_post_valid_date($value)
{
    if ($value === '') {
        return null;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : false;
}

$inventoryId = (int) ($_GET['id'] ?? $_POST['inventory_id'] ?? 0);
$inventory = $inventoryId > 0 ? $DB->request([
    'SELECT' => ['id', 'name', 'code', 'entities_id', 'status', 'snapshot_at', 'closed_at'],
    'FROM' => 'glpi_plugin_departmentassets_inventories',
    'WHERE' => ['id' => $inventoryId],
    'LIMIT' => 1,
])->current() : null;

if (!$inventory) {
    Html::displayNotFoundError();
    exit;
}

$sheetScope = getEntitiesRestrictCriteria('glpi_plugin_departmentassets_inventory_sheets');
$sheetScope['inventories_id'] = $inventoryId;
$accessibleSheets = [];
foreach ($DB->request([
    'SELECT' => ['id', 'entities_id', 'name'],
    'FROM' => 'glpi_plugin_departmentassets_inventory_sheets',
    'WHERE' => $sheetScope,
    'ORDER' => 'name ASC',
]) as $sheet) {
    $accessibleSheets[(int) $sheet['id']] = $sheet;
}

$canManage = Session::haveRight('config', UPDATE)
    && Session::haveAccessToEntity((int) $inventory['entities_id']);

if (!$accessibleSheets && !$canManage) {
    Html::displayNotFoundError();
    exit;
}

if ($inventory['status'] !== 'closed') {
    Html::displayErrorAndDie('Quy trình sau kiểm kê chỉ khả dụng sau khi đợt đã được chốt.');
}

$message = '';
$messageType = 'info';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
    }

    $now = date('Y-m-d H:i:s');
    $transactionStarted = false;

    try {
        $DB->beginTransaction();
        $transactionStarted = true;

        if (isset($_POST['create_action'])) {
            $assetId = (int) ($_POST['inventory_assets_id'] ?? 0);
            $actionText = trim((string) ($_POST['action_text'] ?? ''));
            $assignedTo = (int) ($_POST['assigned_to'] ?? 0);
            $dueDate = plugin_departmentassets_post_valid_date(trim((string) ($_POST['due_date'] ?? '')));

            $asset = $DB->request([
                'SELECT' => ['id', 'sheets_id', 'snapshot_name'],
                'FROM' => 'glpi_plugin_departmentassets_inventory_assets',
                'WHERE' => ['id' => $assetId, 'inventories_id' => $inventoryId],
                'LIMIT' => 1,
            ])->current();

            if (!$asset || !isset($accessibleSheets[(int) $asset['sheets_id']])) {
                throw new RuntimeException('Tài sản không thuộc phạm vi Entity được phép quản lý.');
            }
            if ($actionText === '') {
                throw new RuntimeException('Nội dung xử lý không được để trống.');
            }
            if ($dueDate === false) {
                throw new RuntimeException('Ngày hạn xử lý không hợp lệ.');
            }
            if ($assignedTo > 0) {
                $userWhere = getEntitiesRestrictCriteria('glpi_users');
                $userWhere['id'] = $assignedTo;
                if ($DB->fieldExists('glpi_users', 'is_active')) {
                    $userWhere['is_active'] = 1;
                }
                if ($DB->fieldExists('glpi_users', 'is_deleted')) {
                    $userWhere['is_deleted'] = 0;
                }
                $assignee = $DB->request([
                    'SELECT' => ['id'],
                    'FROM' => 'glpi_users',
                    'WHERE' => $userWhere,
                    'LIMIT' => 1,
                ])->current();
                if (!$assignee) {
                    throw new RuntimeException('Người được giao không tồn tại hoặc đã bị vô hiệu hóa.');
                }
            }

            $inserted = $DB->insert('glpi_plugin_departmentassets_inventory_actions', [
                'inventories_id' => $inventoryId,
                'sheets_id' => (int) $asset['sheets_id'],
                'inventory_assets_id' => $assetId,
                'action_text' => $actionText,
                'assigned_to' => $assignedTo,
                'status' => 'open',
                'due_date' => $dueDate,
                'created_by' => (int) Session::getLoginUserID(),
                'date_creation' => $now,
            ]);
            if (!$inserted) {
                throw new RuntimeException('Không tạo được công việc xử lý: ' . $DB->error());
            }
            if (!PluginDepartmentassetsInventory::log(
                $inventoryId,
                'post_action_created',
                'Tạo công việc xử lý tài sản: ' . $asset['snapshot_name'],
                (int) $asset['sheets_id']
            )) {
                throw new RuntimeException('Không ghi được nhật ký công việc.');
            }
            $DB->commit();
            $transactionStarted = false;
            Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/post_inventory.php?id=' . $inventoryId . '&created=1');
        }

        if (isset($_POST['update_action'])) {
            $actionId = (int) ($_POST['action_id'] ?? 0);
            $newStatus = (string) ($_POST['new_status'] ?? '');
            if (!in_array($newStatus, ['open', 'in_progress', 'completed'], true)) {
                throw new RuntimeException('Trạng thái công việc không hợp lệ.');
            }
            $action = $DB->request([
                'SELECT' => ['id', 'sheets_id', 'status'],
                'FROM' => 'glpi_plugin_departmentassets_inventory_actions',
                'WHERE' => ['id' => $actionId, 'inventories_id' => $inventoryId],
                'LIMIT' => 1,
            ])->current();
            if (!$action || !isset($accessibleSheets[(int) $action['sheets_id']])) {
                throw new RuntimeException('Không tìm thấy công việc trong phạm vi được phép.');
            }
            $updated = $DB->update('glpi_plugin_departmentassets_inventory_actions', [
                'status' => $newStatus,
                'completed_at' => $newStatus === 'completed' ? $now : null,
            ], ['id' => $actionId, 'inventories_id' => $inventoryId]);
            if (!$updated) {
                throw new RuntimeException('Không cập nhật được trạng thái công việc.');
            }
            if (!PluginDepartmentassetsInventory::log(
                $inventoryId,
                'post_action_status',
                'Cập nhật công việc #' . $actionId . ' sang trạng thái ' . $newStatus . '.',
                (int) $action['sheets_id']
            )) {
                throw new RuntimeException('Không ghi được nhật ký cập nhật công việc.');
            }
            $DB->commit();
            $transactionStarted = false;
            Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/post_inventory.php?id=' . $inventoryId . '&updated=1');
        }

        if (isset($_POST['create_discovery'])) {
            $sheetId = (int) ($_POST['sheet_id'] ?? 0);
            $name = trim((string) ($_POST['discovery_name'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            $serial = trim((string) ($_POST['serial'] ?? ''));
            $otherSerial = trim((string) ($_POST['otherserial'] ?? ''));
            $locationId = (int) ($_POST['locations_id'] ?? 0);

            if (!isset($accessibleSheets[$sheetId])) {
                throw new RuntimeException('Sheet không thuộc phạm vi Entity được phép quản lý.');
            }
            if ($name === '') {
                throw new RuntimeException('Tên tài sản phát hiện thêm không được để trống.');
            }
            if ($locationId > 0) {
                $locationWhere = getEntitiesRestrictCriteria('glpi_locations');
                $locationWhere['id'] = $locationId;
                $location = $DB->request([
                    'SELECT' => ['id'],
                    'FROM' => 'glpi_locations',
                    'WHERE' => $locationWhere,
                    'LIMIT' => 1,
                ])->current();
                if (!$location) {
                    throw new RuntimeException('Vị trí không tồn tại hoặc nằm ngoài phạm vi được phép.');
                }
            }

            $inserted = $DB->insert('glpi_plugin_departmentassets_inventory_discoveries', [
                'inventories_id' => $inventoryId,
                'sheets_id' => $sheetId,
                'name' => $name,
                'description' => $description,
                'serial' => $serial,
                'otherserial' => $otherSerial,
                'locations_id' => $locationId,
                'reported_by' => (int) Session::getLoginUserID(),
                'status' => 'reported',
                'date_creation' => $now,
            ]);
            if (!$inserted) {
                throw new RuntimeException('Không ghi nhận được tài sản phát hiện thêm: ' . $DB->error());
            }
            if (!PluginDepartmentassetsInventory::log(
                $inventoryId,
                'post_discovery_created',
                'Ghi nhận tài sản phát hiện ngoài snapshot: ' . $name,
                $sheetId
            )) {
                throw new RuntimeException('Không ghi được nhật ký tài sản phát hiện thêm.');
            }
            $DB->commit();
            $transactionStarted = false;
            Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/post_inventory.php?id=' . $inventoryId . '&discovery=1');
        }

        throw new RuntimeException('Không nhận diện được thao tác.');
    } catch (Throwable $e) {
        if ($transactionStarted) {
            $DB->rollBack();
        }
        Toolbox::logInFile('departmentassets', 'Post-inventory operation failed: ' . $e->getMessage() . PHP_EOL);
        $message = $e->getMessage();
        $messageType = 'warning';
    }
}

if (isset($_GET['created'])) {
    $message = 'Đã tạo công việc xử lý.';
    $messageType = 'success';
} elseif (isset($_GET['updated'])) {
    $message = 'Đã cập nhật trạng thái công việc.';
    $messageType = 'success';
} elseif (isset($_GET['discovery'])) {
    $message = 'Đã ghi nhận tài sản phát hiện thêm. Tài sản chưa được tự động tạo trong GLPI.';
    $messageType = 'success';
}

$sheetIds = array_keys($accessibleSheets);
$assets = [];
$assetIds = [];
if ($sheetIds) {
    foreach ($DB->request([
        'SELECT' => ['id', 'sheets_id', 'itemtype', 'snapshot_name', 'snapshot_serial', 'snapshot_otherserial', 'snapshot_json'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_assets',
        'WHERE' => ['inventories_id' => $inventoryId, 'sheets_id' => $sheetIds],
        'ORDER' => 'snapshot_name ASC',
    ]) as $asset) {
        $snapshot = PluginDepartmentassetsInventory::decodeSnapshot($asset['snapshot_json'] ?? '');
        $asset['configuration'] = is_array($snapshot) ? (string) ($snapshot['configuration'] ?? '') : '';
        $asset['is_present'] = 0;
        $asset['note'] = '';
        $assets[(int) $asset['id']] = $asset;
        $assetIds[] = (int) $asset['id'];
    }
}
if ($assetIds) {
    foreach ($DB->request([
        'SELECT' => ['inventory_assets_id', 'is_present', 'note'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_results',
        'WHERE' => ['inventory_assets_id' => $assetIds],
    ]) as $result) {
        $id = (int) $result['inventory_assets_id'];
        if (isset($assets[$id])) {
            $assets[$id]['is_present'] = (int) $result['is_present'];
            $assets[$id]['note'] = (string) ($result['note'] ?? '');
        }
    }
}

$presentCount = 0;
$absentCount = 0;
foreach ($assets as $asset) {
    if ($asset['is_present'] === 1) {
        $presentCount++;
    } else {
        $absentCount++;
    }
}

$discoveries = [];
$actions = [];
if ($sheetIds) {
    foreach ($DB->request([
        'SELECT' => ['id', 'sheets_id', 'name', 'description', 'serial', 'otherserial', 'locations_id', 'reported_by', 'status', 'date_creation'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_discoveries',
        'WHERE' => ['inventories_id' => $inventoryId, 'sheets_id' => $sheetIds],
        'ORDER' => 'id DESC',
    ]) as $discovery) {
        $discoveries[] = $discovery;
    }

    foreach ($DB->request([
        'SELECT' => ['id', 'sheets_id', 'inventory_assets_id', 'action_text', 'assigned_to', 'status', 'due_date', 'completed_at', 'created_by', 'date_creation'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_actions',
        'WHERE' => ['inventories_id' => $inventoryId, 'sheets_id' => $sheetIds],
        'ORDER' => 'status ASC, due_date ASC, id DESC',
    ]) as $action) {
        $actions[] = $action;
    }
}

$assignableUsers = [];
if ($canManage) {
    $userScope = getEntitiesRestrictCriteria('glpi_users');
    $userScope['is_active'] = 1;
    $userScope['is_deleted'] = 0;
    foreach ($DB->request([
        'SELECT' => ['id', 'name', 'realname', 'firstname'],
        'FROM' => 'glpi_users',
        'WHERE' => $userScope,
        'ORDER' => 'name ASC',
    ]) as $userRow) {
        $assignableUsers[(int) $userRow['id']] = getUserName((int) $userRow['id']);
    }
}

$openActions = 0;
foreach ($actions as $action) {
    if ($action['status'] !== 'completed') {
        $openActions++;
    }
}

$baseUrl = $CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/';
Html::header('Xử lý sau kiểm kê', $_SERVER['PHP_SELF'], 'tools', 'departmentassets_inventory');
echo "<div class='container-fluid'>";
echo "<div class='d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3'>";
echo "<div><h2>Xử lý sau kiểm kê</h2><div class='text-muted'>" . plugin_departmentassets_post_escape($inventory['code']) . " · " . plugin_departmentassets_post_escape($inventory['name']) . "</div></div>";
echo "<div class='d-flex gap-2'><button class='btn btn-outline-secondary' type='button' onclick='window.print()'>In BM-09</button><a class='btn btn-outline-primary' href='" . plugin_departmentassets_post_escape($baseUrl . 'report.php?id=' . $inventoryId) . "'>Báo cáo kiểm kê</a><a class='btn btn-secondary' href='" . plugin_departmentassets_post_escape($baseUrl . 'inventory.php?id=' . $inventoryId) . "'>Quay lại đợt</a></div></div>";

if ($message !== '') {
    echo "<div class='alert alert-" . plugin_departmentassets_post_escape($messageType) . "'>" . plugin_departmentassets_post_escape($message) . "</div>";
}

echo "<div class='alert alert-info'>Đợt đã chốt lúc " . plugin_departmentassets_post_escape($inventory['closed_at'] ?: '—') . ". Snapshot được giữ nguyên. Các mục phát hiện thêm chỉ được ghi nhận để xem xét; hệ thống không tự tạo tài sản trong GLPI.</div>";

echo "<div class='row g-3 mb-3'>";
foreach ([
    ['Tài sản trong snapshot', count($assets)],
    ['Đã tìm thấy', $presentCount],
    ['Không tìm thấy', $absentCount],
    ['Tài sản phát hiện thêm', count($discoveries)],
    ['Công việc chưa hoàn tất', $openActions],
] as $metric) {
    echo "<div class='col-6 col-xl'><div class='card h-100'><div class='card-body'><div class='text-muted'>" . plugin_departmentassets_post_escape($metric[0]) . "</div><div class='fs-4 fw-semibold'>" . (int) $metric[1] . "</div></div></div></div>";
}
echo "</div>";

if ($canManage) {
    echo "<div class='row g-3 mb-3'>";
    echo "<div class='col-xl-6'><div class='card h-100'><div class='card-header'><strong>Giao việc xử lý sai lệch (BM-09)</strong></div><div class='card-body'>";
    echo "<form method='post'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
    echo Html::hidden('inventory_id', ['value' => $inventoryId]);
    echo "<div class='mb-2'><label class='form-label'>Tài sản trong snapshot</label><select class='form-select' name='inventory_assets_id' required><option value=''>-- Chọn tài sản --</option>";
    foreach ($assets as $assetId => $asset) {
        $resultLabel = $asset['is_present'] ? 'Có' : 'Không tìm thấy';
        echo "<option value='" . (int) $assetId . "'>" . plugin_departmentassets_post_escape($asset['snapshot_name']) . " · " . plugin_departmentassets_post_escape($asset['itemtype']) . " · " . $resultLabel . "</option>";
    }
    echo "</select></div>";
    echo "<div class='mb-2'><label class='form-label'>Nội dung / biện pháp xử lý</label><textarea class='form-control' name='action_text' rows='2' required maxlength='6000'></textarea></div>";
    echo "<div class='row g-2'><div class='col-md-6'><label class='form-label'>Giao cho</label><select class='form-select' name='assigned_to'><option value='0'>-- Chưa phân công --</option>";
    foreach ($assignableUsers as $userId => $userName) {
        echo "<option value='" . (int) $userId . "'>" . plugin_departmentassets_post_escape($userName) . "</option>";
    }
    echo "</select></div><div class='col-md-6'><label class='form-label'>Hạn xử lý</label><input class='form-control' type='date' name='due_date'></div></div>";
    echo "<button class='btn btn-primary mt-3' name='create_action' value='1'>TẠO CÔNG VIỆC</button></form>";
    echo "</div></div></div>";

    echo "<div class='col-xl-6'><div class='card h-100'><div class='card-header'><strong>Ghi nhận tài sản phát hiện thêm</strong></div><div class='card-body'>";
    echo "<form method='post'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
    echo Html::hidden('inventory_id', ['value' => $inventoryId]);
    echo "<div class='mb-2'><label class='form-label'>Phòng ban / Sheet</label><select class='form-select' name='sheet_id' required><option value=''>-- Chọn phòng ban --</option>";
    foreach ($accessibleSheets as $sheetId => $sheet) {
        echo "<option value='" . (int) $sheetId . "'>" . plugin_departmentassets_post_escape($sheet['name']) . "</option>";
    }
    echo "</select></div>";
    echo "<div class='mb-2'><label class='form-label'>Tên tài sản</label><input class='form-control' name='discovery_name' required maxlength='255'></div>";
    echo "<div class='mb-2'><label class='form-label'>Mô tả</label><textarea class='form-control' name='description' rows='2'></textarea></div>";
    echo "<div class='row g-2'><div class='col-md-6'><label class='form-label'>Serial</label><input class='form-control' name='serial' maxlength='255'></div><div class='col-md-6'><label class='form-label'>Mã tài sản (ezBook)</label><input class='form-control' name='otherserial' maxlength='255'></div></div>";
    echo "<div class='mt-2'><label class='form-label'>Vị trí</label>";
    Dropdown::show('Location', ['name' => 'locations_id', 'value' => 0]);
    echo "</div>";
    echo "<button class='btn btn-outline-primary mt-3' name='create_discovery' value='1'>GHI NHẬN TÀI SẢN</button></form>";
    echo "</div></div></div>";
    echo "</div>";
}

echo "<div class='card mb-3 post-inventory-reconciliation'><div class='card-header'><strong>Đối chiếu snapshot và kết quả thực tế</strong></div><div class='table-responsive'><table class='table table-striped table-hover mb-0' style='min-width:1050px'><thead><tr><th>Phòng ban</th><th>Loại</th><th>Tên tài sản</th><th>Cấu hình/Thông số</th><th>Serial</th><th>Mã tài sản (ezBook)</th><th>Kết quả</th><th>Ghi chú</th></tr></thead><tbody>";
if (!$assets) {
    echo "<tr><td colspan='8' class='text-center text-muted'>Không có tài sản trong phạm vi được phép xem.</td></tr>";
} else {
    foreach ($assets as $asset) {
        $sheetName = plugin_departmentassets_post_sheet_label(
            $accessibleSheets[(int) $asset['sheets_id']]['name'] ?? '—'
        );
        echo "<tr><td>" . plugin_departmentassets_post_escape($sheetName) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($asset['itemtype']) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($asset['snapshot_name']) . "</td>";
        echo "<td>" . nl2br(plugin_departmentassets_post_escape($asset['configuration'] ?: '—')) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($asset['snapshot_serial'] ?: '—') . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($asset['snapshot_otherserial'] ?: '—') . "</td>";
        echo "<td>" . ($asset['is_present'] ? 'Có' : '<strong class="text-danger">Không tìm thấy</strong>') . "</td>";
        echo "<td>" . nl2br(plugin_departmentassets_post_escape($asset['note'] ?: '—')) . "</td></tr>";
    }
}
echo "</tbody></table></div></div>";

echo "<div class='card mb-3'><div class='card-header'><strong>Tài sản phát hiện ngoài snapshot</strong><span class='text-muted ms-2'>" . count($discoveries) . " bản ghi</span></div><div class='table-responsive'><table class='table table-striped mb-0'><thead><tr><th>Phòng ban</th><th>Tên tài sản</th><th>Serial</th><th>Mã tài sản (ezBook)</th><th>Vị trí</th><th>Người ghi nhận</th><th>Ngày ghi nhận</th></tr></thead><tbody>";
if (!$discoveries) {
    echo "<tr><td colspan='7' class='text-center text-muted'>Chưa ghi nhận tài sản phát hiện thêm.</td></tr>";
} else {
    foreach ($discoveries as $discovery) {
        $location = (int) $discovery['locations_id'] > 0 ? Dropdown::getDropdownName('glpi_locations', (int) $discovery['locations_id']) : '—';
        echo "<tr><td>" . plugin_departmentassets_post_escape($accessibleSheets[(int) $discovery['sheets_id']]['name'] ?? '—') . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($discovery['name']) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($discovery['serial'] ?: '—') . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($discovery['otherserial'] ?: '—') . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($location) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape(plugin_departmentassets_post_user($discovery['reported_by'])) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($discovery['date_creation']) . "</td></tr>";
    }
}
echo "</tbody></table></div></div>";

echo "<div class='card'><div class='card-header'><strong>Theo dõi công việc xử lý (BM-09)</strong></div><div class='table-responsive'><table class='table table-striped table-hover mb-0' style='min-width:1100px'><thead><tr><th>Phòng ban</th><th>Tài sản</th><th>Nội dung xử lý</th><th>Người nhận</th><th>Hạn xử lý</th><th>Trạng thái</th><th>Hoàn tất lúc</th><th>Thao tác</th></tr></thead><tbody>";
if (!$actions) {
    echo "<tr><td colspan='8' class='text-center text-muted'>Chưa có công việc xử lý.</td></tr>";
} else {
    foreach ($actions as $action) {
        $asset = $assets[(int) $action['inventory_assets_id']] ?? null;
        $statusLabels = ['open' => 'Chưa thực hiện', 'in_progress' => 'Đang thực hiện', 'completed' => 'Hoàn tất'];
        echo "<tr><td>" . plugin_departmentassets_post_escape($accessibleSheets[(int) $action['sheets_id']]['name'] ?? '—') . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($asset['snapshot_name'] ?? '—') . "</td>";
        echo "<td>" . nl2br(plugin_departmentassets_post_escape($action['action_text'])) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape(plugin_departmentassets_post_user($action['assigned_to'])) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($action['due_date'] ?: '—') . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($statusLabels[$action['status']] ?? $action['status']) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($action['completed_at'] ?: '—') . "</td><td>";
        if ($canManage && $action['status'] !== 'completed') {
            echo "<form method='post' class='d-flex gap-1'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
            echo Html::hidden('inventory_id', ['value' => $inventoryId]);
            echo Html::hidden('action_id', ['value' => (int) $action['id']]);
            echo "<select class='form-select form-select-sm' name='new_status'><option value='in_progress'" . ($action['status'] === 'in_progress' ? ' selected' : '') . ">Đang thực hiện</option><option value='completed'>Hoàn tất</option></select>";
            echo "<button class='btn btn-sm btn-outline-primary' name='update_action' value='1'>Lưu</button></form>";
        } else {
            echo "—";
        }
        echo "</td></tr>";
    }
}
echo "</tbody></table></div></div>";

echo "</div>";
echo "<br/><br/><br/><br/>";
echo <<<'HTML'
<style>
.post-inventory-reconciliation .table-responsive {
    max-height: 800px;
    overflow-y: auto;
    overflow-x: auto;
}
.post-inventory-reconciliation .table-responsive thead th {
    position: sticky;
    top: 0;
    z-index: 2;
    background: var(--bs-table-bg, #fff);
}
@media print {
    .post-inventory-reconciliation .table-responsive {
        max-height: none !important;
        overflow: visible !important;
    }
    #header, .navbar, .page-header, .btn, form { display: none !important; }
    body { background: #fff !important; }
    .container-fluid { width: 100% !important; max-width: none !important; }
    .card { border: 1px solid #bbb !important; break-inside: avoid; }
    .table-responsive { overflow: visible !important; }
    table { font-size: 9pt !important; }
}
</style>
HTML;
Html::footer();
