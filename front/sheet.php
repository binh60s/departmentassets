<?php
include('../../../inc/includes.php');
Session::checkCentralAccess();
require_once __DIR__ . '/../inc/inventory.class.php';
require_once __DIR__ . '/../inc/permission.class.php';
require_once __DIR__ . '/../inc/spreadsheetml.class.php';

global $DB, $CFG_GLPI;

function plugin_departmentassets_sheet_escape($value)
{
    $value = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}


function plugin_departmentassets_sheet_entity_label($value)
{
    $value = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $parts = preg_split('/\\s*>\\s*/u', $value);
    $label = trim((string) end($parts));
    return $label !== '' ? $label : '—';
}
$sheetId = (int) ($_GET['id'] ?? $_POST['sheet_id'] ?? 0);
$sheet = $sheetId > 0 ? $DB->request([
    'SELECT' => ['id', 'inventories_id', 'entities_id', 'name', 'status', 'checked_by', 'checked_at', 'confirmed_by', 'confirmed_at'],
    'FROM' => 'glpi_plugin_departmentassets_inventory_sheets',
    'WHERE' => ['id' => $sheetId],
    'LIMIT' => 1,
])->current() : null;

if (!$sheet || !Session::haveAccessToEntity((int) $sheet['entities_id'])) {
    Html::displayNotFoundError();
    exit;
}

$sheetId = (int) $sheet['id'];
$inventoryId = (int) $sheet['inventories_id'];
// Sheet-level Entity access is the authorization boundary for department approvers.
// Do not require access to the inventory's parent Entity (often Root) as well.
$inventory = $DB->request([
    'SELECT' => ['id', 'name', 'code', 'status', 'snapshot_at'],
    'FROM' => 'glpi_plugin_departmentassets_inventories',
    'WHERE' => ['id' => $inventoryId],
    'LIMIT' => 1,
])->current();

if (!$inventory) {
    Html::displayNotFoundError();
    exit;
}

$message = '';
$messageType = 'info';

$assets = [];
foreach ($DB->request([
    'SELECT' => ['id', 'itemtype', 'items_id', 'asset_entities_id', 'users_id', 'locations_id', 'snapshot_name', 'snapshot_serial', 'snapshot_otherserial', 'snapshot_json'],
    'FROM' => 'glpi_plugin_departmentassets_inventory_assets',
    'WHERE' => [
        'inventories_id' => $inventoryId,
        'sheets_id' => $sheetId,
    ],
    'ORDER' => 'snapshot_name ASC',
]) as $asset) {
    $snapshot = PluginDepartmentassetsInventory::decodeSnapshot($asset['snapshot_json'] ?? '');
    $asset['configuration'] = is_array($snapshot) ? (string) ($snapshot['configuration'] ?? '') : '';
    $assets[(int) $asset['id']] = $asset;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sheet_confirm'])) {
    $currentSheet = $DB->request([
        'SELECT' => ['id', 'status', 'checked_at'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_sheets',
        'WHERE' => ['id' => $sheetId, 'inventories_id' => $inventoryId],
        'LIMIT' => 1,
    ])->current();
    $userId = (int) Session::getLoginUserID();
    $currentInventory = $DB->request([
        'SELECT' => ['id', 'status'],
        'FROM' => 'glpi_plugin_departmentassets_inventories',
        'WHERE' => ['id' => $inventoryId],
        'LIMIT' => 1,
    ])->current();
    if (!$currentSheet || $currentSheet['status'] !== 'open'
        || !$currentInventory || $currentInventory['status'] !== 'open'
        || empty($currentSheet['checked_at'])
        || !PluginDepartmentassetsPermission::canConfirmSheet((int) $sheet['entities_id'])) {
        $message = 'Không đủ điều kiện xác nhận. Sheet phải được lưu, đang mở và tài khoản phải có quyền truy cập Entity của phòng ban.';
        $messageType = 'danger';
    } else {
        $now = date('Y-m-d H:i:s');
        $transactionStarted = false;
        try {
            $DB->beginTransaction();
            $transactionStarted = true;
            $inventoryClaim = $DB->update(
                'glpi_plugin_departmentassets_inventories',
                ['status' => 'sheet_confirming'],
                ['id' => $inventoryId, 'status' => 'open']
            );
            if (!$inventoryClaim || (int) $DB->affectedRows() !== 1) {
                throw new RuntimeException('Đợt đã bị khóa hoặc đang có thao tác khác; không thể xác nhận Sheet.');
            }
            $updated = $DB->update('glpi_plugin_departmentassets_inventory_sheets', [
                'status' => 'confirmed',
                'confirmed_by' => $userId,
                'confirmed_at' => $now,
            ], ['id' => $sheetId, 'status' => 'open']);
            if (!$updated || (int) $DB->affectedRows() !== 1) {
                throw new RuntimeException('Sheet đã được xác nhận bởi người khác hoặc không còn mở.');
            }
            if (!$DB->insert('glpi_plugin_departmentassets_inventory_approvals', [
                'inventories_id' => $inventoryId,
                'sheets_id' => $sheetId,
                'approval_type' => 'sheet',
                'decision' => 'approved',
                'note' => 'Người có thẩm quyền xác nhận hoàn tất Sheet.',
                'users_id' => $userId,
                'date_creation' => $now,
            ])) {
                throw new RuntimeException('Không ghi được lịch sử xác nhận Sheet.');
            }
            if (!PluginDepartmentassetsInventory::log($inventoryId, 'sheet_confirmed',
                'Xác nhận hoàn tất Sheet: ' . $sheet['name'], $sheetId)) {
                throw new RuntimeException('Không ghi được nhật ký xác nhận Sheet.');
            }
            $inventoryReleased = $DB->update(
                'glpi_plugin_departmentassets_inventories',
                ['status' => 'open'],
                ['id' => $inventoryId, 'status' => 'sheet_confirming']
            );
            if (!$inventoryReleased || (int) $DB->affectedRows() !== 1) {
                throw new RuntimeException('Không thể giải phóng khóa cập nhật đợt kiểm kê.');
            }
            $DB->commit();
            $transactionStarted = false;
            Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/sheet.php?id='
                . $sheetId . '&confirmed=1');
        } catch (Throwable $e) {
            if ($transactionStarted) {
                $DB->rollBack();
            }
            Toolbox::logInFile('departmentassets', 'Sheet confirmation failed for sheet '
                . $sheetId . ': ' . $e->getMessage() . PHP_EOL);
            $message = 'Không xác nhận được Sheet: ' . $e->getMessage();
            $messageType = 'danger';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sheet_save'])) {
    if (!Session::haveAccessToEntity((int) $sheet['entities_id'])) {
        Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
    }

    $currentInventory = $DB->request([
        'SELECT' => ['id', 'status'],
        'FROM' => 'glpi_plugin_departmentassets_inventories',
        'WHERE' => ['id' => $inventoryId],
        'LIMIT' => 1,
    ])->current();

    $markers = $_POST['asset_marker'] ?? [];
    $notes = $_POST['note'] ?? [];
    $presentValues = $_POST['is_present'] ?? [];
    $validSubmission = is_array($markers)
        && is_array($notes)
        && is_array($presentValues)
        && count($markers) === count($assets);

    $currentSheet = $DB->request([
        'SELECT' => ['id', 'status'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_sheets',
        'WHERE' => ['id' => $sheetId, 'inventories_id' => $inventoryId],
        'LIMIT' => 1,
    ])->current();

    if (!$currentInventory || $currentInventory['status'] !== 'open'
        || !$currentSheet || $currentSheet['status'] !== 'open') {
        $message = 'Đợt kiểm kê đã khóa hoặc không còn ở trạng thái Đang kiểm kê. Không thể lưu thay đổi.';
        $messageType = 'warning';
    } elseif ((int) ($_POST['sheet_id'] ?? 0) !== $sheetId || !$validSubmission) {
        $message = 'Dữ liệu gửi lên không đầy đủ hoặc không hợp lệ. Không có thay đổi nào được lưu.';
        $messageType = 'danger';
    } else {
        foreach ($assets as $assetId => $assetRow) {
            if (!isset($markers[$assetId]) || !is_scalar($markers[$assetId])) {
                $validSubmission = false;
                break;
            }
            if (isset($notes[$assetId]) && !is_scalar($notes[$assetId])) {
                $validSubmission = false;
                break;
            }
            if (isset($presentValues[$assetId]) && (string) $presentValues[$assetId] !== '1') {
                $validSubmission = false;
                break;
            }
        }

        if (!$validSubmission) {
            $message = 'Dữ liệu của một hoặc nhiều tài sản không hợp lệ. Không có thay đổi nào được lưu.';
            $messageType = 'danger';
        } else {
            $now = date('Y-m-d H:i:s');
            if (!empty($sheet['checked_at']) && $sheet['checked_at'] >= $now) {
                $now = date('Y-m-d H:i:s', strtotime($sheet['checked_at']) + 1);
            }
            $userId = (int) Session::getLoginUserID();
            $transactionStarted = false;
            try {
                $DB->beginTransaction();
                $transactionStarted = true;

                // Serialize Sheet writes against inventory deletion and closing.
                $inventoryClaim = $DB->update(
                    'glpi_plugin_departmentassets_inventories',
                    ['status' => 'sheet_saving'],
                    ['id' => $inventoryId, 'status' => 'open']
                );
                if (!$inventoryClaim || (int) $DB->affectedRows() !== 1) {
                    throw new RuntimeException('Đợt đã bị khóa hoặc đang có thao tác khác; không thể lưu Sheet.');
                }

                // Claim/lock the still-open Sheet before writing any result rows.
                $sheetUpdated = $DB->update('glpi_plugin_departmentassets_inventory_sheets', [
                    'checked_by' => $userId,
                    'checked_at' => $now,
                ], ['id' => $sheetId, 'status' => 'open']);
                if (!$sheetUpdated || (int) $DB->affectedRows() !== 1) {
                    throw new RuntimeException(
                        'Sheet đã được xác nhận hoặc không còn mở; không thể lưu thay đổi.'
                    );
                }

                foreach ($assets as $assetId => $assetRow) {
                    $resultValues = [
                        'is_present' => isset($presentValues[$assetId]) ? 1 : 0,
                        'note' => trim((string) ($notes[$assetId] ?? '')),
                        'date_mod' => $now,
                    ];
                    $existing = $DB->request([
                        'SELECT' => ['id'],
                        'FROM' => 'glpi_plugin_departmentassets_inventory_results',
                        'WHERE' => ['inventory_assets_id' => $assetId],
                        'LIMIT' => 1,
                    ])->current();

                    if ($existing) {
                        $saved = $DB->update(
                            'glpi_plugin_departmentassets_inventory_results',
                            $resultValues,
                            ['inventory_assets_id' => $assetId]
                        );
                    } else {
                        $resultValues['inventory_assets_id'] = $assetId;
                        $saved = $DB->insert(
                            'glpi_plugin_departmentassets_inventory_results',
                            $resultValues
                        );
                    }

                    if (!$saved) {
                        throw new RuntimeException(
                            'Lỗi lưu tài sản #' . $assetId . ': '
                            . $DB->errno() . ' ' . $DB->error()
                        );
                    }
                }

                if (!PluginDepartmentassetsInventory::log(
                    $inventoryId,
                    'sheet_saved',
                    'Lưu toàn bộ kết quả Sheet: ' . count($assets) . ' tài sản.',
                    $sheetId
                )) {
                    throw new RuntimeException('Không ghi được nhật ký lưu Sheet.');
                }
                $inventoryReleased = $DB->update(
                    'glpi_plugin_departmentassets_inventories',
                    ['status' => 'open'],
                    ['id' => $inventoryId, 'status' => 'sheet_saving']
                );
                if (!$inventoryReleased || (int) $DB->affectedRows() !== 1) {
                    throw new RuntimeException('Không thể giải phóng khóa cập nhật đợt kiểm kê.');
                }

                $DB->commit();
                $transactionStarted = false;
                Html::redirect(
                    $CFG_GLPI['root_doc']
                    . '/plugins/departmentassets/front/sheet.php?id='
                    . $sheetId . '&saved=1'
                );
            } catch (Throwable $e) {
                if ($transactionStarted) {
                    $DB->rollBack();
                }
                Toolbox::logInFile(
                    'departmentassets',
                    'Sheet save failed for sheet ' . $sheetId . ': '
                    . $e->getMessage() . PHP_EOL
                );
                $message = 'Không lưu được Sheet. Toàn bộ thay đổi đã được hủy. '
                    . 'Chi tiết: ' . $e->getMessage();
                $messageType = 'danger';
            }
        }
    }
}

if (isset($_GET['confirmed']) && $_GET['confirmed'] === '1') {
    $message = 'Sheet đã được xác nhận hoàn tất và khóa chỉnh sửa.';
    $messageType = 'success';
}

if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $message = 'Đã lưu toàn bộ Sheet và cập nhật người/thời điểm lưu.';
    $messageType = 'success';
}

$results = [];
if ($assets) {
    foreach ($DB->request([
        'SELECT' => ['inventory_assets_id', 'is_present', 'note'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_results',
        'WHERE' => ['inventory_assets_id' => array_keys($assets)],
    ]) as $result) {
        $results[(int) $result['inventory_assets_id']] = $result;
    }
}


if (($_GET['export'] ?? '') === 'xls') {
    $exportRows = [];
    $exportRows[] = ['style' => 'title', 'height' => 30, 'cells' => ['PHIẾU KIỂM KÊ TÀI SẢN']];
    $exportRows[] = ['style' => 'meta', 'cells' => [
        ['value' => 'Mã đợt', 'style' => 'label'], $inventory['code'],
        ['value' => 'Tên đợt', 'style' => 'label'], $inventory['name']
    ]];
    $exportRows[] = ['style' => 'meta', 'cells' => [
        ['value' => 'Phòng ban / Sheet', 'style' => 'label'], plugin_departmentassets_sheet_entity_label($sheet['name']),
        ['value' => 'Snapshot', 'style' => 'label'], $inventory['snapshot_at'] ?: ''
    ]];
    $exportRows[] = ['style' => 'meta', 'cells' => [
        ['value' => 'Trạng thái Sheet', 'style' => 'label'],
        $sheet['status'] === 'confirmed' ? 'Đã xác nhận' : 'Chờ xác nhận',
        ['value' => 'Người lưu gần nhất', 'style' => 'label'],
        (int) ($sheet['checked_by'] ?? 0) > 0 ? getUserName((int) $sheet['checked_by']) : '—'
    ]];
    $exportRows[] = ['style' => 'meta', 'cells' => [
        ['value' => 'Thời điểm lưu', 'style' => 'label'], $sheet['checked_at'] ?: '—',
        ['value' => 'Người xác nhận', 'style' => 'label'],
        (int) ($sheet['confirmed_by'] ?? 0) > 0 ? getUserName((int) $sheet['confirmed_by']) : '—'
    ]];
    $exportRows[] = ['style' => 'meta', 'cells' => [
        ['value' => 'Thời điểm xác nhận', 'style' => 'label'], $sheet['confirmed_at'] ?: '—',
        ['value' => 'Tổng tài sản', 'style' => 'label'],
        ['value' => count($assets), 'type' => 'Number', 'style' => 'number']
    ]];
    $exportRows[] = ['style' => 'body', 'cells' => []];
    $exportRows[] = ['style' => 'header', 'height' => 32, 'cells' => [
        'Sheet / Phòng ban', 'Loại tài sản', 'Vị trí', 'Tên tài sản (snapshot)',
        'Cấu hình/Thông số', 'Serial', 'Mã tài sản (ezBook)', 'Entity tài sản',
        'Người sử dụng', 'Kết quả kiểm kê', 'Ghi chú'
    ]];
    $exportIndex = 0;
    foreach ($assets as $assetId => $asset) {
        $result = $results[$assetId] ?? [];
        $itemTypeLabel = $asset['itemtype'] === 'PluginGenericobjectCcdcbanghe' ? 'CCDC' : $asset['itemtype'];
        $location = (int) $asset['locations_id'] > 0
            ? Dropdown::getDropdownName('glpi_locations', (int) $asset['locations_id']) : '';
        $entity = Dropdown::getDropdownName('glpi_entities', (int) $asset['asset_entities_id']);
        $user = (int) $asset['users_id'] > 0 ? getUserName((int) $asset['users_id']) : '';
        $exportRows[] = ['style' => ($exportIndex++ % 2 === 0 ? 'body' : 'alt'), 'cells' => [
            plugin_departmentassets_sheet_entity_label($sheet['name']), $itemTypeLabel, $location,
            $asset['snapshot_name'], $asset['configuration'], $asset['snapshot_serial'],
            $asset['snapshot_otherserial'], plugin_departmentassets_sheet_entity_label($entity),
            $user, ((int) ($result['is_present'] ?? 0) === 1 ? 'Có' : 'Không'),
            (string) ($result['note'] ?? '')
        ]];
    }
    PluginDepartmentassetsSpreadsheetML::output('sheet-kiem-ke-' . $sheetId . '.xls', [[
        'name' => 'Phieu kiem ke',
        'widths' => [180, 120, 160, 230, 260, 150, 170, 180, 180, 110, 260],
        'rows' => $exportRows
    ]]);
}

if (($_GET['export'] ?? '') === 'csv') {
    $filename = 'sheet-kiem-ke-' . $sheetId . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'Sheet / Phòng ban', 'Loại tài sản', 'Vị trí', 'Tên tài sản (snapshot)',
        'Cấu hình/Thông số', 'Serial', 'Mã tài sản (ezBook)', 'Entity tài sản',
        'Người sử dụng', 'Kết quả kiểm kê', 'Ghi chú'
    ]);
    foreach ($assets as $assetId => $asset) {
        $result = $results[$assetId] ?? [];
        $itemTypeLabel = $asset['itemtype'] === 'PluginGenericobjectCcdcbanghe'
            ? 'CCDC' : $asset['itemtype'];
        $location = (int) $asset['locations_id'] > 0
            ? Dropdown::getDropdownName('glpi_locations', (int) $asset['locations_id']) : '';
        $entity = Dropdown::getDropdownName('glpi_entities', (int) $asset['asset_entities_id']);
        $user = (int) $asset['users_id'] > 0 ? getUserName((int) $asset['users_id']) : '';
        $row = [
            $sheet['name'], $itemTypeLabel, $location, $asset['snapshot_name'],
            $asset['configuration'], $asset['snapshot_serial'], $asset['snapshot_otherserial'],
            $entity, $user, ((int) ($result['is_present'] ?? 0) === 1 ? 'Có' : 'Không'),
            (string) ($result['note'] ?? '')
        ];
        $row = array_map(function ($value) {
            $value = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
        }, $row);
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}

$checkedBy = (int) ($sheet['checked_by'] ?? 0);
$checkedByName = $checkedBy > 0 ? getUserName($checkedBy) : '—';
$checkedAt = $sheet['checked_at'] ?? '—';
$confirmedBy = (int) ($sheet['confirmed_by'] ?? 0);
$confirmedByName = $confirmedBy > 0 ? getUserName($confirmedBy) : '—';
$confirmedAt = $sheet['confirmed_at'] ?? '—';

$baseUrl = $CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/';
$entityName = Dropdown::getDropdownName('glpi_entities', (int) $sheet['entities_id']);
$isEditable = $inventory['status'] === 'open' && $sheet['status'] === 'open';
$canConfirm = $isEditable && !empty($sheet['checked_at'])
    && PluginDepartmentassetsPermission::canConfirmSheet((int) $sheet['entities_id']);

Html::header('Danh sách tài sản kiểm kê', $_SERVER['PHP_SELF'], 'tools', 'departmentassets_inventory');

echo "<div class='container-fluid'>";
echo "<div class='d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3'>";
echo "<div><h2>Danh sách tài sản kiểm kê</h2><div class='text-muted'>" . plugin_departmentassets_sheet_escape($inventory['code']) . " · " . plugin_departmentassets_sheet_escape($sheet['name']) . "</div></div>";
echo "<a class='btn btn-secondary' href='" . plugin_departmentassets_sheet_escape($baseUrl . 'inventory.php?id=' . $inventoryId) . "'>Quay lại chi tiết đợt</a></div>";

if ($message !== '') {
    echo "<div class='alert alert-" . plugin_departmentassets_sheet_escape($messageType) . "'>" . plugin_departmentassets_sheet_escape($message) . "</div>";
}

echo "<div class='card mb-3'><div class='card-body'><div style='display:flex;flex-wrap:wrap;gap:1rem;align-items:stretch;'>";
echo "<div style='flex:1 1 220px;min-width:220px;overflow-wrap:anywhere;'><div class='text-muted'>Đợt kiểm kê</div><strong>" . plugin_departmentassets_sheet_escape($inventory['name']) . "</strong></div>";
echo "<div style='flex:1 1 220px;min-width:220px;overflow-wrap:anywhere;'><div class='text-muted'>Sheet / Entity</div><strong>" . plugin_departmentassets_sheet_escape($entityName) . "</strong></div>";
echo "<div style='flex:1 1 220px;min-width:220px;overflow-wrap:anywhere;'><div class='text-muted'>Số tài sản</div><strong>" . count($assets) . "</strong></div>";
echo "<div style='flex:1 1 220px;min-width:220px;overflow-wrap:anywhere;'><div class='text-muted'>Snapshot</div><strong>" . plugin_departmentassets_sheet_escape($inventory['snapshot_at'] ?: '—') . "</strong></div>";
echo "<div style='flex:1 1 220px;min-width:220px;overflow-wrap:anywhere;'><div class='text-muted'>Người lưu Sheet gần nhất</div><strong>" . plugin_departmentassets_sheet_escape($checkedByName) . "</strong></div>";
echo "<div style='flex:1 1 220px;min-width:220px;overflow-wrap:anywhere;'><div class='text-muted'>Thời điểm lưu gần nhất</div><strong>" . plugin_departmentassets_sheet_escape($checkedAt ?: '—') . "</strong></div>";
echo "<div style='flex:1 1 220px;min-width:220px;overflow-wrap:anywhere;'><div class='text-muted'>Người xác nhận</div><strong>" . plugin_departmentassets_sheet_escape($confirmedByName) . "</strong></div>";
echo "<div style='flex:1 1 220px;min-width:220px;overflow-wrap:anywhere;'><div class='text-muted'>Thời điểm xác nhận</div><strong>" . plugin_departmentassets_sheet_escape($confirmedAt ?: '—') . "</strong></div>";
echo "<div style='flex:1 1 220px;min-width:220px;overflow-wrap:anywhere;'><div class='text-muted'>Trạng thái</div><strong>" . plugin_departmentassets_sheet_escape($sheet['status'] === 'confirmed' ? 'Đã xác nhận' : ($isEditable ? 'Đang kiểm kê – được phép cập nhật' : 'Đã khóa – chỉ xem')) . "</strong></div>";
echo "</div></div></div>";

echo "<div class='card'><div class='card-header d-flex align-items-center justify-content-between flex-wrap gap-2'><strong>Tài sản trong Sheet</strong><div class='d-flex align-items-center gap-2'><span class='text-muted'>" . count($assets) . " bản ghi snapshot</span><a class='btn btn-sm btn-outline-success' href='" . plugin_departmentassets_sheet_escape($baseUrl . 'sheet.php?id=' . $sheetId . '&export=xls') . "'>Xuất Excel (.xls)</a><a class='btn btn-sm btn-outline-secondary' href='"
    . plugin_departmentassets_sheet_escape($baseUrl . 'sheet.php?id=' . $sheetId . '&export=csv') . "'>Xuất CSV</a></div></div>";
echo "<div class='px-3 pt-3 text-muted'>Đánh dấu checkbox = Có tài sản; bỏ chọn = Không có tài sản. Nhấn SAVE để lưu toàn bộ Sheet.</div>";
if ($isEditable && $assets) {
    echo "<form id='inventory-sheet-form' method='post'>";
    echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
    echo Html::hidden('sheet_id', ['value' => $sheetId]);
}
echo "<style>
.departmentassets-sheet-table th,
.departmentassets-sheet-table td {
    vertical-align: middle;
    word-break: normal;
    overflow-wrap: normal;
}
.departmentassets-sheet-table thead th {
    white-space: nowrap;
}
.departmentassets-sheet-table td:nth-child(2),
.departmentassets-sheet-table td:nth-child(5),
.departmentassets-sheet-table td:nth-child(6),
.departmentassets-sheet-table td:nth-child(9) {
    white-space: nowrap;
}
.departmentassets-sheet-table td:nth-child(10) textarea {
    width: 100%;
    min-width: 240px;
}
</style>";
echo "<div class='table-responsive'><table class='table table-hover table-striped mb-0 departmentassets-sheet-table' style='width:100%;min-width:1880px;table-layout:fixed;'>";
echo "<colgroup>";
echo "<col style='width:45px;'><col style='width:110px;'><col style='width:160px;'><col style='width:280px;'>";
echo "<col style='width:260px;'><col style='width:160px;'><col style='width:160px;'><col style='width:170px;'><col style='width:180px;'>";
echo "<col style='width:70px;'><col style='width:285px;'>";
echo "</colgroup>";

echo "<thead><tr>";
echo "<th>#</th>";
echo "<th data-sort-index='1' tabindex='0' role='button' style='cursor:pointer;white-space:nowrap;'>Loại <span class='sheet-sort-indicator'>↕</span></th>";
echo "<th data-sort-index='2' tabindex='0' role='button' style='cursor:pointer;white-space:nowrap;'>Vị trí <span class='sheet-sort-indicator'>↕</span></th>";
echo "<th data-sort-index='3' tabindex='0' role='button' style='cursor:pointer;white-space:nowrap;'>Tên tài sản (snapshot) <span class='sheet-sort-indicator'>↕</span></th>";
echo "<th data-sort-index='4' tabindex='0' role='button' style='cursor:pointer;white-space:nowrap;'>Cấu hình/Thông số <span class='sheet-sort-indicator'>↕</span></th>";
echo "<th data-sort-index='5' tabindex='0' role='button' style='cursor:pointer;white-space:nowrap;'>Serial <span class='sheet-sort-indicator'>↕</span></th>";
echo "<th data-sort-index='6' tabindex='0' role='button' style='cursor:pointer;white-space:nowrap;'>Mã tài sản (ezBook) <span class='sheet-sort-indicator'>↕</span></th>";
echo "<th data-sort-index='7' tabindex='0' role='button' style='cursor:pointer;white-space:nowrap;'>Entity tài sản <span class='sheet-sort-indicator'>↕</span></th>";
echo "<th data-sort-index='8' tabindex='0' role='button' style='cursor:pointer;white-space:nowrap;'>Người sử dụng <span class='sheet-sort-indicator'>↕</span></th>";
echo "<th data-sort-index='9' tabindex='0' role='button' style='cursor:pointer;white-space:nowrap;width:70px;'>Kết quả kiểm kê <span class='sheet-sort-indicator'>↕</span></th>";
echo "<th style='min-width:260px;'>Ghi chú</th>";
echo "</tr></thead><tbody>";

if (!$assets) {
    echo "<tr><td colspan='11' class='text-center text-muted py-4'>Sheet chưa có tài sản snapshot.</td></tr>";
} else {
    $index = 0;
    foreach ($assets as $assetId => $asset) {
        $index++;
        $result = $results[$assetId] ?? [];
        $userName = (int) $asset['users_id'] > 0 ? getUserName((int) $asset['users_id']) : '—';
        $locationName = (int) $asset['locations_id'] > 0
            ? Dropdown::getDropdownName('glpi_locations', (int) $asset['locations_id'])
            : '—';
        $assetEntityName = plugin_departmentassets_sheet_entity_label(
            Dropdown::getDropdownName('glpi_entities', (int) $asset['asset_entities_id'])
        );
        $isPresent = (int) ($result['is_present'] ?? 0) === 1;
        $note = (string) ($result['note'] ?? '');

        echo "<tr class='sheet-asset-row'>";
        echo "<td class='sheet-row-number'>" . $index . "</td>";
        $itemTypeLabel = $asset['itemtype'] === 'PluginGenericobjectCcdcbanghe' ? 'CCDC' : $asset['itemtype'];
        echo "<td>" . plugin_departmentassets_sheet_escape($itemTypeLabel) . "</td>";
        echo "<td>" . plugin_departmentassets_sheet_escape($locationName) . "</td>";
        echo "<td><strong>" . plugin_departmentassets_sheet_escape($asset['snapshot_name']) . "</strong></td>";
        echo "<td>" . nl2br(plugin_departmentassets_sheet_escape($asset['configuration'] ?: '—')) . "</td>";
        echo "<td>" . plugin_departmentassets_sheet_escape($asset['snapshot_serial'] ?: '—') . "</td>";
        echo "<td>" . plugin_departmentassets_sheet_escape($asset['snapshot_otherserial'] ?: '—') . "</td>";
        echo "<td>" . plugin_departmentassets_sheet_escape($assetEntityName) . "</td>";
        echo "<td>" . plugin_departmentassets_sheet_escape($userName) . "</td>";
        echo "<td data-sort-value='" . ($isPresent ? '1' : '0') . "'>";
        if ($isEditable) {
            echo "<input type='hidden' name='asset_marker[" . $assetId . "]' value='1'>";
            echo "<div class='form-check d-flex justify-content-center'>";
            echo "<input class='form-check-input' type='checkbox' name='is_present[" . $assetId . "]' value='1' aria-label='Có tài sản'" . ($isPresent ? ' checked' : '') . ">";
            echo "</div>";
        } else {
            echo $isPresent ? 'Có' : 'Không';
        }
        echo "</td>";
        echo "<td>";
        if ($isEditable) {
            echo "<textarea class='form-control form-control-sm' rows='2' name='note[" . $assetId . "]' aria-label='Ghi chú'>" . plugin_departmentassets_sheet_escape($note) . "</textarea>";
        } else {
            echo nl2br(plugin_departmentassets_sheet_escape($note));
            if ($note === '') {
                echo '—';
            }
        }
        echo "</td>";
        echo "</tr>";
    }
}
echo "</tbody></table></div>";
if ($isEditable && $assets) {
    echo "<div class='card-footer text-end'>";
    echo "<button class='btn btn-primary px-4' type='submit' form='inventory-sheet-form' name='sheet_save' value='1'>SAVE</button>";
    echo "</div>";
    echo "</form>";
}
echo "</div></div>";

echo <<<'HTML'
<script>
(function () {
    const table = document.querySelector('.table-responsive table');
    if (!table) {
        return;
    }

    const tbody = table.querySelector('tbody');
    const headers = table.querySelectorAll('thead th[data-sort-index]');

    if (!tbody || !headers.length) {
        return;
    }

    const collator = new Intl.Collator('vi', {
        numeric: true,
        sensitivity: 'base'
    });

    function sortTable(header) {
        const columnIndex = Number(header.dataset.sortIndex);
        const currentDirection = header.dataset.sortDirection;
        const direction = currentDirection === 'asc' ? 'desc' : 'asc';

        const rows = Array.from(
            tbody.querySelectorAll('tr.sheet-asset-row')
        );

        rows.sort(function (rowA, rowB) {
            const cellA = rowA.cells[columnIndex];
            const cellB = rowB.cells[columnIndex];
            const valueA = (cellA.dataset.sortValue || cellA.textContent).trim();
            const valueB = (cellB.dataset.sortValue || cellB.textContent).trim();

            return collator.compare(valueA, valueB) *
                (direction === 'asc' ? 1 : -1);
        });

        rows.forEach(function (row, index) {
            tbody.appendChild(row);
            row.querySelector('.sheet-row-number').textContent = index + 1;
        });

        headers.forEach(function (item) {
            item.dataset.sortDirection = '';
            item.setAttribute('aria-sort', 'none');

            const indicator = item.querySelector('.sheet-sort-indicator');
            if (indicator) {
                indicator.textContent = '↕';
            }
        });

        header.dataset.sortDirection = direction;
        header.setAttribute(
            'aria-sort',
            direction === 'asc' ? 'ascending' : 'descending'
        );

        const indicator = header.querySelector('.sheet-sort-indicator');
        if (indicator) {
            indicator.textContent = direction === 'asc' ? '↑' : '↓';
        }
    }

    headers.forEach(function (header) {
        header.addEventListener('click', function () {
            sortTable(header);
        });

        header.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                sortTable(header);
            }
        });
    });
})();
</script>
HTML;

if ($canConfirm) {
    echo "<div class='card mt-3'><div class='card-body d-flex align-items-center justify-content-between flex-wrap gap-2'>";
    echo "<div><strong>Xác nhận Sheet</strong><div class='text-muted'>Trưởng phòng, Trưởng ban kiểm kê hoặc Super-Admin có quyền trên Entity phòng ban có thể xác nhận Sheet đã hoàn tất.</div></div>";
    echo "<form method='post' onsubmit=\"return confirm('Xác nhận Sheet đã hoàn tất? Sau khi xác nhận sẽ không thể sửa kết quả.');\">";
    echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
    echo Html::hidden('sheet_id', ['value' => $sheetId]);
    echo "<button class='btn btn-success' type='submit' name='sheet_confirm' value='1'>XÁC NHẬN SHEET</button></form>";
    echo "</div></div>";
}
echo "<div class='departmentassets-page-bottom-spacing' aria-hidden='true'><br><br><br><br></div>";
Html::footer();
