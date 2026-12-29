<?php
include('../../../inc/includes.php');
Session::checkCentralAccess();
require_once __DIR__ . '/../inc/inventory.class.php';
require_once __DIR__ . '/../inc/permission.class.php';
require_once __DIR__ . '/../inc/spreadsheetml.class.php';

function plugin_departmentassets_draft_decode_entities($value)
{
    $value = (string) $value;
    for ($i = 0; $i < 3; $i++) {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $value) {
            break;
        }
        $value = $decoded;
    }
    return $value;
}

$inventoryId = (int) ($_GET['id'] ?? 0);
$preview = $inventoryId > 0 ? PluginDepartmentassetsInventory::getDraftPreview($inventoryId) : false;
if (!$preview || !PluginDepartmentassetsPermission::canManageInventory((int) $preview['inventory']['entities_id'])) {
    Html::displayNotFoundError();
    exit;
}

$inventory = $preview['inventory'];
$summaryRows = [
    ['style' => 'title', 'height' => 30, 'cells' => ['DANH SÁCH TÀI SẢN DỰ KIẾN KIỂM KÊ']],
    ['style' => 'meta', 'cells' => [['value' => 'Mã đợt', 'style' => 'label'], $inventory['code']]],
    ['style' => 'meta', 'cells' => [['value' => 'Tên đợt', 'style' => 'label'], $inventory['name']]],
    ['style' => 'meta', 'cells' => [['value' => 'Trạng thái', 'style' => 'label'], 'Nháp – chưa tạo Snapshot']],
    ['style' => 'meta', 'cells' => [['value' => 'Ngày xuất', 'style' => 'label'], date('d/m/Y H:i:s')]],
    ['style' => 'meta', 'cells' => [['value' => 'Lưu ý', 'style' => 'label'], 'Danh sách dự kiến phục vụ hồ sơ BM07; không phải Snapshot và không phải kết quả kiểm kê chính thức.']],
    ['style' => 'body', 'cells' => []],
    ['style' => 'header', 'cells' => ['Phòng ban / Entity', 'Tổng tài sản đọc được', 'Đưa vào dự kiến', 'Loại trừ', 'Không đọc được']],
];
foreach ($preview['entities'] as $entityId => $entity) {
    $entityName = Dropdown::getDropdownName('glpi_entities', (int) $entityId);
    $summaryRows[] = ['style' => 'body', 'cells' => [
        plugin_departmentassets_draft_decode_entities($entityName),
        ['value' => (int) $entity['assets'], 'type' => 'Number'],
        ['value' => (int) $entity['included'], 'type' => 'Number'],
        ['value' => (int) $entity['excluded'], 'type' => 'Number'],
        ['value' => (int) $entity['denied'], 'type' => 'Number'],
    ]];
}

$assetRows = [
    ['style' => 'title', 'height' => 30, 'cells' => ['CHI TIẾT TÀI SẢN DỰ KIẾN']],
    ['style' => 'meta', 'cells' => [['value' => 'Mã đợt', 'style' => 'label'], $inventory['code'], ['value' => 'Tên đợt', 'style' => 'label'], $inventory['name']]],
    ['style' => 'meta', 'cells' => [['value' => 'Trạng thái', 'style' => 'label'], 'DỰ KIẾN – CHƯA TẠO SNAPSHOT']],
    ['style' => 'header', 'height' => 30, 'cells' => ['STT', 'Entity / Phòng ban', 'Loại tài sản', 'Tên tài sản', 'Serial', 'Mã tài sản', 'Vị trí', 'Người sử dụng', 'Trạng thái phạm vi', 'Lý do loại trừ']],
];
$index = 0;
foreach ($preview['entities'] as $entityId => $entity) {
    $entityName = Dropdown::getDropdownName('glpi_entities', (int) $entityId);
    $entityLabel = trim((string) preg_replace('/^.*>\s*/u', '', plugin_departmentassets_draft_decode_entities($entityName)));
    foreach ($entity['items'] as $asset) {
        $index++;
        $location = !empty($asset['locations_id']) ? plugin_departmentassets_draft_decode_entities(Dropdown::getDropdownName('glpi_locations', (int) $asset['locations_id'])) : '';
        $user = !empty($asset['users_id']) ? getUserName((int) $asset['users_id']) : '';
        $assetRows[] = [
            'style' => ($index % 2 ? 'body' : 'alt'),
            'cells' => [
                ['value' => $index, 'type' => 'Number'],
                $entityLabel,
                $asset['itemtype'],
                $asset['name'],
                $asset['serial'] ?? '',
                $asset['otherserial'] ?? '',
                $location,
                $user,
                !empty($asset['is_excluded']) ? 'Loại trừ' : 'Dự kiến đưa vào',
                $asset['exclusion_reason'] ?? '',
            ],
        ];
    }
}
if ($index === 0) {
    $assetRows[] = ['style' => 'body', 'cells' => ['Không có tài sản đọc được trong phạm vi hiện tại.']];
}

$safeCode = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $inventory['code']);
PluginDepartmentassetsSpreadsheetML::output('danh-sach-du-kien-' . $safeCode . '.xls', [
    ['name' => 'Tong hop', 'widths' => [220, 110, 110, 90, 110], 'rows' => $summaryRows],
    ['name' => 'Chi tiet tai san', 'widths' => [55, 180, 130, 240, 150, 160, 180, 180, 140, 260], 'rows' => $assetRows],
]);
