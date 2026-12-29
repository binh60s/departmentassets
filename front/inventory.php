<?php
include('../../../inc/includes.php');
Session::checkCentralAccess();
require_once __DIR__ . '/../inc/inventory.class.php';
require_once __DIR__ . '/../inc/permission.class.php';

global $DB, $CFG_GLPI;

function plugin_departmentassets_detail_escape($value)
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


function plugin_departmentassets_detail_entity_label($value)
{
    $value = (string) $value;
    for ($i = 0; $i < 3; $i++) {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $value) {
            break;
        }
        $value = $decoded;
    }
    $parts = preg_split('/\\s*>\\s*/u', $value);
    $label = trim((string) end($parts));
    return $label !== '' ? $label : '—';
}
function plugin_departmentassets_user_label($userId)
{
    $userId = (int) $userId;
    return $userId > 0 ? getUserName($userId) : '—';
}

$inventoryId = (int) ($_GET['id'] ?? $_POST['inventory_id'] ?? 0);
$inventory = $inventoryId > 0 ? $DB->request([
    'SELECT' => ['id', 'name', 'code', 'entities_id', 'status', 'planned_start', 'planned_end',
        'snapshot_at', 'locked_at', 'closed_by', 'closed_at', 'date_creation', 'bm07_plans_id'],
    'FROM' => 'glpi_plugin_departmentassets_inventories',
    'WHERE' => ['id' => $inventoryId],
    'LIMIT' => 1,
])->current() : null;

$accessibleSheet = null;
if ($inventory) {
    // Department access is determined by the Sheet Entity, not the inventory parent Entity.
    $sheetScope = getEntitiesRestrictCriteria('glpi_plugin_departmentassets_inventory_sheets');
    $sheetScope['inventories_id'] = $inventoryId;
    $accessibleSheet = $DB->request([
        'SELECT' => ['id'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_sheets',
        'WHERE' => $sheetScope,
        'LIMIT' => 1,
    ])->current();
}

$canManageInventoryEntity = $inventory
    && (
        PluginDepartmentassetsPermission::canViewInventory((int) $inventory['entities_id'])
        || PluginDepartmentassetsPermission::canManageInventory((int) $inventory['entities_id'])
        || PluginDepartmentassetsPermission::canDeleteInventory((int) $inventory['entities_id'])
    );

if (!$inventory || (!$accessibleSheet && !$canManageInventoryEntity)) {
    Html::displayNotFoundError();
    exit;
}

$canManage = PluginDepartmentassetsPermission::canManageInventory((int) $inventory['entities_id']);
$canDelete = PluginDepartmentassetsPermission::canDeleteInventory((int) $inventory['entities_id']);
$canCloseInventory = $canManage;
$message = '';
$messageType = 'info';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['save_bm07_link'])) {
        if (!$canManage || !in_array($inventory['status'], ['draft', 'open'], true)) Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
        $planId = (int) ($_POST['bm07_plans_id'] ?? 0);
        $plan = $planId > 0 ? $DB->request(['SELECT' => ['id','code','status','entities_id'], 'FROM' => 'glpi_plugin_departmentassets_bm07_plans', 'WHERE' => ['id' => $planId, 'status' => 'approved'], 'LIMIT' => 1])->current() : null;
        if ($planId > 0 && (!$plan || !Session::haveAccessToEntity((int) $plan['entities_id']))) { $message = 'Chỉ được chọn BM07 đã được phê duyệt và thuộc phạm vi truy cập.'; $messageType = 'warning'; }
        else {
            $saved = $DB->update('glpi_plugin_departmentassets_inventories', ['bm07_plans_id' => $planId, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $inventoryId, 'status' => $inventory['status']]);
            if ($saved) { PluginDepartmentassetsInventory::log($inventoryId, 'bm07_link_updated', $plan ? ('Cập nhật căn cứ BM07: ' . $plan['code']) : 'Để trống căn cứ BM07.'); Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/inventory.php?id=' . $inventoryId . '&bm07_saved=1'); }
            $message = 'Không lưu được căn cứ BM07.'; $messageType = 'danger';
        }
    }
    if (isset($_POST['delete_inventory'])) {
        if (!$canDelete) {
            Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
        }
        if (PluginDepartmentassetsInventory::deleteInventory($inventoryId)) {
            Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/inventories.php?deleted=1');
        }
        $message = 'Không thể xóa đợt. Chỉ được xóa khi đợt chưa hoàn thành và chưa chốt; toàn bộ dữ liệu kiểm kê liên quan phải được xóa trong cùng transaction.';
        $messageType = 'danger';
    }

    if (isset($_POST['unlock_sheet'])) {
        $sheetId = (int) ($_POST['sheet_id'] ?? 0);
        $transactionStarted = false;
        try {
            $DB->beginTransaction();
            $transactionStarted = true;
            $currentSheet = $DB->request([
                'SELECT' => ['id', 'entities_id', 'status'],
                'FROM' => 'glpi_plugin_departmentassets_inventory_sheets',
                'WHERE' => ['id' => $sheetId, 'inventories_id' => $inventoryId],
                'LIMIT' => 1,
            ])->current();

            $currentInventory = $DB->request([
                'SELECT' => ['id', 'status'],
                'FROM' => 'glpi_plugin_departmentassets_inventories',
                'WHERE' => ['id' => $inventoryId],
                'LIMIT' => 1,
            ])->current();

            if (!$currentSheet || !$currentInventory || $currentInventory['status'] !== 'open'
                || $currentSheet['status'] !== 'confirmed'
                || !PluginDepartmentassetsPermission::canUnlockSheet((int) $currentSheet['entities_id'])) {
                throw new RuntimeException('Không thể mở khóa: đợt kiểm kê phải còn mở và Sheet phải ở trạng thái đã xác nhận.');
            }

            $inventoryClaim = $DB->update(
                'glpi_plugin_departmentassets_inventories',
                ['status' => 'sheet_unlocking'],
                ['id' => $inventoryId, 'status' => 'open']
            );
            if (!$inventoryClaim || (int) $DB->affectedRows() !== 1) {
                throw new RuntimeException('Đợt đã bị khóa hoặc đang có thao tác khác; không thể mở khóa Sheet.');
            }

            $updated = $DB->update('glpi_plugin_departmentassets_inventory_sheets', [
                'status' => 'open',
                'confirmed_by' => 0,
                'confirmed_at' => null,
            ], ['id' => $sheetId, 'status' => 'confirmed']);
            if (!$updated || (int) $DB->affectedRows() !== 1) {
                throw new RuntimeException('Sheet đã thay đổi trạng thái hoặc không thể mở khóa.');
            }
            if (!PluginDepartmentassetsInventory::log(
                $inventoryId,
                'sheet_unlocked',
                'Trưởng ban kiểm kê mở khóa Sheet #' . $sheetId . '.',
                $sheetId
            )) {
                throw new RuntimeException('Không ghi được nhật ký mở khóa Sheet.');
            }
            $inventoryReleased = $DB->update(
                'glpi_plugin_departmentassets_inventories',
                ['status' => 'open'],
                ['id' => $inventoryId, 'status' => 'sheet_unlocking']
            );
            if (!$inventoryReleased || (int) $DB->affectedRows() !== 1) {
                throw new RuntimeException('Không thể giải phóng khóa cập nhật đợt kiểm kê.');
            }
            $DB->commit();
            $transactionStarted = false;
            Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/inventory.php?id=' . $inventoryId . '&unlocked=1');
        } catch (Throwable $e) {
            if ($transactionStarted) {
                $DB->rollBack();
            }
            $message = $e->getMessage();
            $messageType = 'warning';
        }
    }

    if (isset($_POST['close_inventory'])) {
        if (!$canCloseInventory) {
            Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
        }
        $transactionStarted = false;
        try {
            if (empty($_POST['bm08_part2_completed'])) {
                throw new RuntimeException('Vui lòng xác nhận Part II – BM-08 đã hoàn tất trước khi chốt đợt.');
            }

            $DB->beginTransaction();
            $transactionStarted = true;
            $current = $DB->request([
                'SELECT' => ['id', 'status'],
                'FROM' => 'glpi_plugin_departmentassets_inventories',
                'WHERE' => ['id' => $inventoryId],
                'LIMIT' => 1,
            ])->current();

            $sheetCount = 0;
            $unconfirmedCount = 0;
            foreach ($DB->request([
                'SELECT' => ['id', 'status'],
                'FROM' => 'glpi_plugin_departmentassets_inventory_sheets',
                'WHERE' => ['inventories_id' => $inventoryId],
            ]) as $sheetState) {
                $sheetCount++;
                if ($sheetState['status'] !== 'confirmed') {
                    $unconfirmedCount++;
                }
            }

            if (!$current || $current['status'] !== 'open' || $sheetCount === 0 || $unconfirmedCount > 0) {
                throw new RuntimeException(
                    'Chưa thể chốt đợt: cần có ít nhất một Sheet và tất cả Sheet phải được xác nhận. Còn '
                    . $unconfirmedCount . ' Sheet chưa xác nhận.'
                );
            }

            $now = date('Y-m-d H:i:s');
            $userId = (int) Session::getLoginUserID();
            $updated = $DB->update('glpi_plugin_departmentassets_inventories', [
                'status' => 'closed',
                'locked_at' => $now,
                'closed_by' => $userId,
                'closed_at' => $now,
                'date_mod' => $now,
            ], ['id' => $inventoryId, 'status' => 'open']);
            if (!$updated || (int) $DB->affectedRows() !== 1) {
                throw new RuntimeException('Đợt đã được chốt bởi người khác hoặc không còn mở.');
            }
            if (!PluginDepartmentassetsInventory::log(
                $inventoryId,
                'inventory_closed',
                'Quản lý xác nhận Part II – BM-08 đã hoàn tất và chốt đợt sau khi tất cả Sheet đã xác nhận.'
            )) {
                throw new RuntimeException('Không ghi được nhật ký chốt đợt.');
            }
            $DB->commit();
            $transactionStarted = false;
            Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/inventory.php?id=' . $inventoryId . '&closed=1');
        } catch (Throwable $e) {
            if ($transactionStarted) {
                $DB->rollBack();
            }
            $message = $e->getMessage();
            $messageType = 'warning';
        }
    }
}

if (isset($_GET['unlocked'])) {
    $message = 'Đã mở khóa Sheet. Kết quả kiểm kê đã lưu được giữ nguyên.';
    $messageType = 'success';
}
if (isset($_GET['closed'])) {
    $message = 'Đợt kiểm kê đã được chốt. Toàn bộ Sheet và kết quả hiện ở chế độ chỉ xem.';
    $messageType = 'success';
}

$sheetRows = [];
$assetToSheet = [];
foreach ($DB->request([
    'SELECT' => ['id', 'inventories_id', 'entities_id', 'name', 'status',
        'checked_by', 'checked_at', 'confirmed_by', 'confirmed_at'],
    'FROM' => 'glpi_plugin_departmentassets_inventory_sheets',
    'WHERE' => ['inventories_id' => $inventoryId],
    'ORDER' => 'name ASC',
]) as $sheet) {
    if (!Session::haveAccessToEntity((int) $sheet['entities_id'])) {
        continue;
    }
    $sheet['assets'] = 0;
    $sheet['present'] = 0;
    $sheet['absent'] = 0;
    $sheetRows[(int) $sheet['id']] = $sheet;
}

if ($sheetRows) {
    foreach ($DB->request([
        'SELECT' => ['id', 'sheets_id'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_assets',
        'WHERE' => ['inventories_id' => $inventoryId, 'sheets_id' => array_keys($sheetRows)],
    ]) as $assetRow) {
        $sheetId = (int) $assetRow['sheets_id'];
        $assetToSheet[(int) $assetRow['id']] = $sheetId;
        $sheetRows[$sheetId]['assets']++;
        $sheetRows[$sheetId]['absent']++;
    }
    if ($assetToSheet) {
        foreach ($DB->request([
            'SELECT' => ['inventory_assets_id', 'is_present'],
            'FROM' => 'glpi_plugin_departmentassets_inventory_results',
            'WHERE' => ['inventory_assets_id' => array_keys($assetToSheet)],
        ]) as $result) {
            $sheetId = $assetToSheet[(int) $result['inventory_assets_id']] ?? 0;
            if ($sheetId && (int) $result['is_present'] === 1) {
                $sheetRows[$sheetId]['present']++;
                $sheetRows[$sheetId]['absent']--;
            }
        }
    }
}

$totalAssets = count($assetToSheet);
$totalPresent = 0;
$totalAbsent = 0;
$confirmedSheets = 0;
$unconfirmedSheets = 0;
foreach ($sheetRows as $sheet) {
    $totalPresent += $sheet['present'];
    $totalAbsent += $sheet['absent'];
    if ($sheet['status'] === 'confirmed') {
        $confirmedSheets++;
    } else {
        $unconfirmedSheets++;
    }
}
$totalSheets = count($sheetRows);
$allConfirmed = $totalSheets > 0 && $unconfirmedSheets === 0;

$statusLabels = [
    'draft' => 'Nháp',
    'snapshotting' => 'Đang tạo snapshot',
    'open' => 'Đang kiểm kê',
    'locked' => 'Đã khóa (cũ)',
    'closed' => 'Đã chốt',
];
$sheetStatusLabels = ['open' => 'Chờ xác nhận', 'confirmed' => 'Đã xác nhận'];
$entityName = Dropdown::getDropdownName('glpi_entities', (int) $inventory['entities_id']);
$closedByName = plugin_departmentassets_user_label($inventory['closed_by'] ?? 0);
$baseUrl = $CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/';

Html::header('Chi tiết đợt kiểm kê', $_SERVER['PHP_SELF'], 'tools', 'departmentassets_inventory');
echo "<div class='container-fluid'>";
echo "<div class='d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3'>";
echo "<div><h2>Chi tiết đợt kiểm kê</h2><div class='text-muted'>" . plugin_departmentassets_detail_escape($inventory['code']) . "</div></div>";
echo "<div class='d-flex gap-2'>";
if (!empty($inventory['snapshot_at']) && in_array($inventory['status'], ['open', 'closed', 'locked'], true)) echo "<a class='btn btn-success' href='" . plugin_departmentassets_detail_escape($baseUrl . 'report.php?id=' . $inventoryId . '&export=xls') . "'>Xuất danh sách</a>";
if (!empty($inventory['snapshot_at']) && in_array($inventory['status'], ['open', 'closed'], true)) {
    echo "<a class='btn btn-outline-success' href='" . plugin_departmentassets_detail_escape($baseUrl . 'post_inventory.php?id=' . $inventoryId) . "'>Ý kiến - Xử lý (Part II - BM-08)</a>";
}
if ($inventory['status'] === 'draft' && $canManage
    && (int) ($_SESSION['glpiactive_entity'] ?? -1) === (int) $inventory['entities_id']) {
    echo "<a class='btn btn-primary' href='" . plugin_departmentassets_detail_escape($baseUrl . 'review.php?id=' . $inventoryId) . "'>Rà soát phạm vi Draft</a>";
}
echo "<a class='btn btn-outline-primary' href='" . plugin_departmentassets_detail_escape($baseUrl . 'report.php?id=' . $inventoryId) . "'>Báo cáo kiểm kê</a><a class='btn btn-secondary' href='inventories.php'>Quay lại danh sách đợt</a></div></div>";
if ($canDelete && PluginDepartmentassetsInventory::canDeleteInventory($inventoryId)) {
    echo "<div class='alert alert-warning d-flex align-items-center justify-content-between flex-wrap gap-2'><span><strong>Xóa đợt kiểm kê:</strong> chỉ khả dụng khi chưa hoàn thành và chưa chốt. Thao tác sẽ xóa Snapshot và dữ liệu kiểm kê của plugin, không xóa tài sản GLPI.<br>(Snapshot: Danh sách tài sản theo sổ sách)</span><form method='post' onsubmit=\"return confirm('Xóa toàn bộ đợt và dữ liệu Snapshot liên quan? Không thể hoàn tác. Tài sản gốc GLPI sẽ được giữ nguyên.');\">" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('inventory_id', ['value' => $inventoryId]) . "<button class='btn btn-danger' name='delete_inventory' value='1'>Xóa đợt và snapshot</button></form></div>";
}

if ($message !== '') {
    echo "<div class='alert alert-" . plugin_departmentassets_detail_escape($messageType) . "'>" . plugin_departmentassets_detail_escape($message) . "</div>";
}

echo "<div class='card mb-3'><div class='card-body'>";
echo "<h4 class='mb-3'>" . plugin_departmentassets_detail_escape($inventory['name']) . "</h4>";
echo "<div style='display:flex;flex-wrap:wrap;gap:1rem;align-items:stretch;'>";
echo "<div style='flex:1 1 220px;min-width:220px;'><div class='text-muted'>Entity quản lý</div><strong>" . plugin_departmentassets_detail_escape($entityName) . "</strong></div>";
echo "<div style='flex:1 1 220px;min-width:220px;'><div class='text-muted'>Trạng thái</div><strong>" . plugin_departmentassets_detail_escape($statusLabels[$inventory['status']] ?? $inventory['status']) . "</strong></div>";
echo "<div style='flex:1 1 220px;min-width:220px;'><div class='text-muted'>Sheet đã xác nhận</div><strong>" . $confirmedSheets . " / " . $totalSheets . "</strong></div>";
echo "<div style='flex:1 1 220px;min-width:220px;'><div class='text-muted'>Tổng tài sản</div><strong>" . $totalAssets . "</strong></div>";
echo "<div style='flex:1 1 220px;min-width:220px;'><div class='text-muted'>Thời điểm lập danh sách</div><strong>" . plugin_departmentassets_detail_escape($inventory['snapshot_at'] ?: '—') . "</strong></div>";
if ($inventory['status'] === 'closed') {
    echo "<div style='flex:1 1 220px;min-width:220px;'><div class='text-muted'>Người chốt đợt</div><strong>" . plugin_departmentassets_detail_escape($closedByName) . "</strong></div>";
    echo "<div style='flex:1 1 220px;min-width:220px;'><div class='text-muted'>Thời điểm chốt</div><strong>" . plugin_departmentassets_detail_escape($inventory['closed_at'] ?: '—') . "</strong></div>";
}
echo "</div></div></div>";
$selectedBm07 = (int) ($inventory['bm07_plans_id'] ?? 0);
$approvedBm07 = [];
foreach ($DB->request(['SELECT' => ['id','code','title','entities_id'], 'FROM' => 'glpi_plugin_departmentassets_bm07_plans', 'WHERE' => ['status' => 'approved'], 'ORDER' => 'approved_at DESC, code ASC']) as $p) if (Session::haveAccessToEntity((int) $p['entities_id'])) $approvedBm07[] = $p;
$bm07Row = $selectedBm07 ? $DB->request(['SELECT' => ['id','code','title'], 'FROM' => 'glpi_plugin_departmentassets_bm07_plans', 'WHERE' => ['id' => $selectedBm07], 'LIMIT' => 1])->current() : null;
$bm07Editable = $canManage && in_array($inventory['status'], ['draft','open'], true);
echo "<div class='card mb-3'><div class='card-body'><h4 class='mb-3'>BM07 – Căn cứ kiểm kê</h4>";
if ($bm07Editable) {
 echo "<form method='post' class='d-flex flex-wrap align-items-end gap-2'>";
 echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('inventory_id', ['value' => $inventoryId]);
 echo "<div style='flex:1 1 420px;'><label class='form-label' for='bm07_plans_id'>Chọn BM07 đã được duyệt</label><select class='form-select' id='bm07_plans_id' name='bm07_plans_id'><option value='0'>Chưa có BM07</option>";
 foreach ($approvedBm07 as $p) echo "<option value='" . (int) $p['id'] . "'" . ($selectedBm07 === (int) $p['id'] ? ' selected' : '') . '>' . plugin_departmentassets_detail_escape($p['code'] . ' – ' . $p['title']) . '</option>';
 echo "</select></div><button class='btn btn-primary' name='save_bm07_link' value='1'>Lưu căn cứ</button></form><div class='text-muted mt-2'>Không bắt buộc. Có thể cập nhật đến khi chốt đợt.</div>";
} else {
 echo '<strong>' . plugin_departmentassets_detail_escape($bm07Row ? ($bm07Row['code'] . ' – ' . $bm07Row['title']) : 'Chưa có BM07') . '</strong><div class="text-muted mt-2">Đợt đã chốt; căn cứ được giữ nguyên.</div>';
}
echo "</div></div>";
echo "<div style='display:flex;flex-wrap:wrap;gap:1rem;margin-bottom:1rem;'>";
foreach ([['Tổng tài sản', $totalAssets], ['Có', $totalPresent], ['Không', $totalAbsent]] as $metric) {
    echo "<div class='card h-100' style='flex:1 1 220px;min-width:220px;'><div class='card-body'><div class='text-muted'>" . plugin_departmentassets_detail_escape($metric[0]) . "</div><div class='fs-4 fw-semibold'>" . (int) $metric[1] . "</div></div></div>";
}
echo "</div>";

if ($canManage && $inventory['status'] === 'open') {
    echo "<div class='card mb-3'><div class='card-body d-flex align-items-center justify-content-between flex-wrap gap-3'>";
    echo "<div><strong>Chốt đợt kiểm kê</strong><div class='text-muted'>Chỉ chốt sau khi Part II – BM-08 đã hoàn tất và tất cả " . $totalSheets . " Sheet đã được xác nhận. Hiện còn " . $unconfirmedSheets . " Sheet chưa xác nhận.</div></div>";
    if ($allConfirmed) {
        echo "<form method='post' onsubmit=\"return confirm('Xác nhận Part II – BM-08 đã hoàn tất và chốt đợt kiểm kê? Sau thao tác này toàn bộ dữ liệu sẽ chuyển sang chỉ xem.');\">";
        echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
        echo Html::hidden('inventory_id', ['value' => $inventoryId]);
        echo "<div class='form-check mb-2'><input class='form-check-input' type='checkbox' id='bm08_part2_completed' name='bm08_part2_completed' value='1' required><label class='form-check-label' for='bm08_part2_completed'>Tôi xác nhận Part II – BM-08 đã hoàn tất.</label></div>";
        echo "<button class='btn btn-danger' name='close_inventory' value='1'>CHỐT ĐỢT KIỂM KÊ</button></form>";
    } else {
        echo "<button class='btn btn-secondary' disabled>Chưa đủ điều kiện chốt</button>";
    }
    echo "</div></div>";
}

echo "<div class='card'><div class='card-header d-flex align-items-center justify-content-between'><strong>Danh sách Sheet theo phòng ban</strong><span class='text-muted'>" . $totalSheets . " Sheet</span></div>";
echo "<div class='table-responsive'><table class='table table-hover table-striped mb-0' style='min-width:1250px;'>";
echo "<thead><tr><th>Sheet</th><th>Entity</th><th class='text-end'>Tài sản</th><th class='text-end'>Có</th><th class='text-end'>Không</th><th>Người xác nhận</th><th>Thời điểm xác nhận</th><th>Trạng thái</th><th>Thao tác</th></tr></thead><tbody>";
if (!$sheetRows) {
    echo "<tr><td colspan='9' class='text-center text-muted py-4'>Không có Sheet trong phạm vi Entity được phép truy cập.</td></tr>";
} else {
    foreach ($sheetRows as $sheet) {
        $sheetId = (int) $sheet['id'];
        $sheetEntityName = plugin_departmentassets_detail_entity_label(
            Dropdown::getDropdownName('glpi_entities', (int) $sheet['entities_id'])
        );
        $sheetUrl = $baseUrl . 'sheet.php?id=' . $sheetId;
        $confirmedName = plugin_departmentassets_user_label($sheet['confirmed_by']);
        echo "<tr>";
        echo "<td><a href='" . plugin_departmentassets_detail_escape($sheetUrl) . "'><strong>" . plugin_departmentassets_detail_escape($sheet['name']) . "</strong></a><div class='text-muted'>Người lưu gần nhất: " . plugin_departmentassets_detail_escape(plugin_departmentassets_user_label($sheet['checked_by'])) . " · " . plugin_departmentassets_detail_escape($sheet['checked_at'] ?: '—') . "</div></td>";
        echo "<td>" . plugin_departmentassets_detail_escape($sheetEntityName) . "</td>";
        echo "<td class='text-end'>" . (int) $sheet['assets'] . "</td><td class='text-end'>" . (int) $sheet['present'] . "</td><td class='text-end'>" . (int) $sheet['absent'] . "</td>";
        echo "<td>" . plugin_departmentassets_detail_escape($confirmedName) . "</td><td>" . plugin_departmentassets_detail_escape($sheet['confirmed_at'] ?: '—') . "</td>";
        echo "<td>" . plugin_departmentassets_detail_escape($sheetStatusLabels[$sheet['status']] ?? $sheet['status']) . "</td><td class='text-nowrap'>";
        $canUnlockThisSheet = $inventory['status'] === 'open'
            && $sheet['status'] === 'confirmed'
            && PluginDepartmentassetsPermission::canUnlockSheet((int) $sheet['entities_id']);
        if ($canUnlockThisSheet) {
            echo "<form method='post' class='d-inline' onsubmit=\"return confirm('Mở khóa Sheet này để tiếp tục chỉnh sửa?');\">";
            echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
            echo Html::hidden('inventory_id', ['value' => $inventoryId]);
            echo Html::hidden('sheet_id', ['value' => $sheetId]);
            echo "<button class='btn btn-sm btn-warning' name='unlock_sheet' value='1'>MỞ KHÓA SHEET</button></form> ";
        }
        echo "<a class='btn btn-sm btn-outline-secondary' href='" . plugin_departmentassets_detail_escape($sheetUrl) . "'>Mở Sheet</a></td>";
        echo "</tr>";
    }
}
echo "</tbody></table></div></div>";

$actionLabels = [
    'created' => 'Tạo đợt',
    'snapshot_created' => 'Tạo snapshot',
    'sheet_unlocked' => 'Mở khóa Sheet',
    'sheet_saved' => 'Lưu kết quả Sheet',
    'sheet_confirmed' => 'Xác nhận Sheet',
    'inventory_closed' => 'Chốt đợt',
    'post_action_created' => 'Tạo công việc xử lý sau kiểm kê',
    'post_action_status' => 'Cập nhật công việc xử lý sau kiểm kê',
    'post_discovery_created' => 'Ghi nhận tài sản phát hiện thêm',
];
$logs = $DB->request([
    'SELECT' => ['id', 'sheets_id', 'users_id', 'action', 'details', 'date_creation'],
    'FROM' => 'glpi_plugin_departmentassets_inventory_logs',
    'WHERE' => ['inventories_id' => $inventoryId],
    'ORDER' => 'date_creation DESC, id DESC',
    'LIMIT' => 200,
]);
echo "<div class='card mt-3'><div class='card-header'><strong>Nhật ký hoạt động</strong><span class='text-muted ms-2'>Tối đa 200 thao tác gần nhất</span></div>";
echo "<div class='table-responsive'><table class='table table-sm table-striped mb-0'><thead><tr><th>Thời điểm</th><th>Người thực hiện</th><th>Thao tác</th><th>Chi tiết</th></tr></thead><tbody>";
$hasLogs = false;
foreach ($logs as $log) {
    $hasLogs = true;
    $sheetLabel = (int) $log['sheets_id'] > 0 ? ' · Sheet #' . (int) $log['sheets_id'] : '';
    echo "<tr><td class='text-nowrap'>" . plugin_departmentassets_detail_escape($log['date_creation']) . "</td>";
    echo "<td>" . plugin_departmentassets_detail_escape(plugin_departmentassets_user_label($log['users_id'])) . "</td>";
    echo "<td>" . plugin_departmentassets_detail_escape($actionLabels[$log['action']] ?? $log['action']) . plugin_departmentassets_detail_escape($sheetLabel) . "</td>";
    echo "<td>" . plugin_departmentassets_detail_escape($log['details'] ?: '—') . "</td></tr>";
}
if (!$hasLogs) {
    echo "<tr><td colspan='4' class='text-center text-muted'>Chưa có nhật ký.</td></tr>";
}
echo "</tbody></table></div></div>";
echo "</div>";
echo "<div class='departmentassets-page-bottom-spacing' aria-hidden='true'><br><br><br><br></div>";
Html::footer();
