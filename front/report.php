<?php
include('../../../inc/includes.php');
require_once __DIR__ . '/../inc/inventory.class.php';
require_once __DIR__ . '/../inc/permission.class.php';
require_once __DIR__ . '/../inc/spreadsheetml.class.php';
Session::checkCentralAccess();

global $DB, $CFG_GLPI;

function plugin_departmentassets_report_escape($value)
{
    $value = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}


function plugin_departmentassets_report_entity_label($value)
{
    $value = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $parts = preg_split('/\\s*>\\s*/u', $value);
    $label = trim((string) end($parts));
    return $label !== '' ? $label : '—';
}
function plugin_departmentassets_report_user($id)
{
    return (int) $id > 0 ? getUserName((int) $id) : '—';
}


function plugin_departmentassets_report_asset_tree($assets, $relations, $renderAsset)
{
    $byKey = [];
    $computers = [];
    foreach ($assets as $assetId => $asset) {
        $key = (string) $asset['itemtype'] . ':' . (int) $asset['items_id'];
        $byKey[$key] = $assetId;
        if ((string) $asset['itemtype'] === 'Computer') {
            $computers[(int) $asset['items_id']] = ['asset_id' => $assetId, 'children' => []];
        }
    }
    $linked = [];
    foreach ($relations as $relation) {
        $computerId = (int) $relation['computers_id'];
        $key = (string) $relation['linked_itemtype'] . ':' . (int) $relation['linked_items_id'];
        if (isset($computers[$computerId], $byKey[$key])) {
            $childId = $byKey[$key];
            $computers[$computerId]['children'][] = $childId;
            $linked[$childId] = true;
        }
    }
    $html = '';
    foreach ($computers as $computerId => $node) {
        $computer = $assets[$node['asset_id']];
        $label = (string) ($computer['entity_label'] ?? $computer['sheet_label'] ?? '—');
        $html .= "<details class=\"departmentassets-asset-tree-node\"><summary><strong>"
            . htmlspecialchars((string) $computer['snapshot_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . " - " . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . "</strong> <span class=\"text-muted\">(#" . (int) $computer['items_id'] . ") · "
            . count($node['children']) . " thiết bị liên kết</span></summary><div class=\"departmentassets-asset-tree-children\">";
        $html .= $renderAsset($computer);
        foreach ($node['children'] as $childId) {
            $html .= "<div class=\"departmentassets-asset-tree-child\">" . $renderAsset($assets[$childId]) . "</div>";
        }
        $html .= "</div></details>";
    }
    $unlinked = [];
    $other = [];
    $peripheralTypes = ['Peripheral', 'Monitor', 'Printer', 'Phone', 'NetworkEquipment', 'PDU', 'Rack', 'Enclosure', 'Passivedcequipment'];
    foreach ($assets as $assetId => $asset) {
        if ((string) $asset['itemtype'] === 'Computer' || isset($linked[$assetId])) continue;
        if (in_array((string) $asset['itemtype'], $peripheralTypes, true)) $unlinked[] = $asset;
        else $other[] = $asset;
    }
    if ($unlinked) {
        $html .= "<details class=\"departmentassets-asset-tree-node\"><summary><strong>Thiết bị ngoại vi chưa có liên kết máy tính</strong> <span class=\"text-muted\">(" . count($unlinked) . ")</span></summary><div class=\"departmentassets-asset-tree-children\">";
        foreach ($unlinked as $asset) $html .= "<div class=\"departmentassets-asset-tree-child\">" . $renderAsset($asset) . "</div>";
        $html .= "</div></details>";
    }
    if ($other) {
        $html .= "<details class=\"departmentassets-asset-tree-node\"><summary><strong>Các tài sản khác</strong> <span class=\"text-muted\">(" . count($other) . ")</span></summary><div class=\"departmentassets-asset-tree-children\">";
        foreach ($other as $asset) $html .= "<div class=\"departmentassets-asset-tree-child\">" . $renderAsset($asset) . "</div>";
        $html .= "</div></details>";
    }
    return $html !== '' ? $html : "<div class=\"text-muted p-3\">Không có tài sản trong phạm vi được phép xem.</div>";
}

function plugin_departmentassets_report_csv_value($value)
{
    // Dropdown::getDropdownName() may return HTML entities such as &#62;.
    // CSV is plain text, so decode entities before exporting.
    $value = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (preg_match('/^[=+\-@\t\r]/', $value)) {
        return "'" . $value;
    }
    return $value;
}

$inventoryId = (int) ($_GET['id'] ?? 0);
$inventory = $inventoryId > 0 ? $DB->request([
    'SELECT' => ['id', 'name', 'code', 'entities_id', 'status', 'snapshot_at', 'closed_by', 'closed_at'],
    'FROM' => 'glpi_plugin_departmentassets_inventories',
    'WHERE' => ['id' => $inventoryId],
    'LIMIT' => 1,
])->current() : null;

if (!$inventory) {
    Html::displayNotFoundError();
    exit;
}

$sheets = [];
foreach ($DB->request([
    'SELECT' => ['id', 'entities_id', 'name', 'status', 'checked_by', 'checked_at',
        'confirmed_by', 'confirmed_at'],
    'FROM' => 'glpi_plugin_departmentassets_inventory_sheets',
    'WHERE' => ['inventories_id' => $inventoryId],
    'ORDER' => 'name ASC',
]) as $sheet) {
    if (Session::haveAccessToEntity((int) $sheet['entities_id'])) {
        $sheet['assets'] = 0;
        $sheet['present'] = 0;
        $sheet['absent'] = 0;
        $sheets[(int) $sheet['id']] = $sheet;
    }
}

if (!$sheets && !PluginDepartmentassetsPermission::canViewInventory((int) $inventory['entities_id'])) {
    Html::displayNotFoundError();
    exit;
}

$assets = [];
$assetIds = [];
if ($sheets) {
    foreach ($DB->request([
        'SELECT' => ['id', 'sheets_id', 'itemtype', 'items_id', 'asset_entities_id',
            'users_id', 'locations_id', 'snapshot_name', 'snapshot_serial', 'snapshot_otherserial', 'snapshot_json'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_assets',
        'WHERE' => ['inventories_id' => $inventoryId, 'sheets_id' => array_keys($sheets)],
        'ORDER' => 'sheets_id ASC, snapshot_name ASC',
    ]) as $asset) {
        $assetId = (int) $asset['id'];
        $sheetId = (int) $asset['sheets_id'];
        $snapshot = PluginDepartmentassetsInventory::decodeSnapshot($asset['snapshot_json'] ?? '');
        $asset['configuration'] = is_array($snapshot) ? (string) ($snapshot['configuration'] ?? '') : '';
        $asset['is_present'] = 0;
        $asset['note'] = '';
        $assets[$assetId] = $asset;
        $assetIds[] = $assetId;
        $sheets[$sheetId]['assets']++;
        $sheets[$sheetId]['absent']++;
    }
    if ($assetIds) {
        foreach ($DB->request([
            'SELECT' => ['inventory_assets_id', 'is_present', 'note'],
            'FROM' => 'glpi_plugin_departmentassets_inventory_results',
            'WHERE' => ['inventory_assets_id' => $assetIds],
        ]) as $result) {
            $assetId = (int) $result['inventory_assets_id'];
            if (!isset($assets[$assetId])) {
                continue;
            }
            $assets[$assetId]['is_present'] = (int) $result['is_present'];
            $assets[$assetId]['note'] = (string) ($result['note'] ?? '');
            if ((int) $result['is_present'] === 1) {
                $sheetId = (int) $assets[$assetId]['sheets_id'];
                $sheets[$sheetId]['present']++;
                $sheets[$sheetId]['absent']--;
            }
        }
    }
}


// Đọc phân loại sở hữu từ TS24 Asset Ownership theo cặp itemtype + items_id.
// Tài sản chưa có bản ghi phân loại dùng mặc định "company", giống manage.php.
$ownershipLabels = [
    'company'  => 'Tài sản Cty',
    'personal' => 'Tài sản cá nhân',
    'rented'   => 'Tài sản thuê/mượn',
    'custody'  => 'Tài sản giữ hộ',
    'unknown'  => 'Chưa xác định',
];
$ownershipByAsset = [];
if ($assets && $DB->tableExists('glpi_plugin_ts24assetownerships')) {
    $assetIdsByType = [];
    foreach ($assets as $asset) {
        $itemtype = (string) $asset['itemtype'];
        $itemsId = (int) $asset['items_id'];
        if ($itemtype !== '' && $itemsId > 0) {
            $assetIdsByType[$itemtype][] = $itemsId;
        }
    }

    foreach ($assetIdsByType as $itemtype => $itemsIds) {
        foreach ($DB->request([
            'SELECT' => ['items_id', 'ownership'],
            'FROM' => 'glpi_plugin_ts24assetownerships',
            'WHERE' => [
                'itemtype' => $itemtype,
                'items_id' => array_values(array_unique($itemsIds)),
            ],
        ]) as $classification) {
            $key = $itemtype . ':' . (int) $classification['items_id'];
            $ownershipByAsset[$key] = (string) $classification['ownership'];
        }
    }
}

foreach ($assets as &$asset) {
    $key = (string) $asset['itemtype'] . ':' . (int) $asset['items_id'];
    $ownership = $ownershipByAsset[$key] ?? 'company';
    $asset['ownership'] = $ownershipLabels[$ownership] ?? $ownershipLabels['unknown'];
}
unset($asset);

$snapshotRelations = [];
if ($DB->tableExists('glpi_plugin_departmentassets_inventory_relations')) {
    foreach ($DB->request([
        'SELECT' => ['computers_id', 'linked_itemtype', 'linked_items_id'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_relations',
        'WHERE' => ['inventories_id' => $inventoryId],
    ]) as $relation) {
        $snapshotRelations[] = $relation;
    }
}
foreach ($assets as &$treeAsset) {
    $treeAsset['entity_label'] = plugin_departmentassets_report_entity_label(
        Dropdown::getDropdownName('glpi_entities', (int) $treeAsset['asset_entities_id'])
    );
}
unset($treeAsset);

$totalAssets = count($assets);
$totalPresent = 0;
$totalAbsent = 0;
$confirmedCount = 0;
foreach ($sheets as $sheet) {
    $totalPresent += $sheet['present'];
    $totalAbsent += $sheet['absent'];
    if ($sheet['status'] === 'confirmed') {
        $confirmedCount++;
    }
}

if (($_GET['export'] ?? '') === 'xls') {
    $inventoryStatusLabel = $inventory['status'] === 'closed'
        ? 'Đã chốt'
        : ($inventory['status'] === 'open' ? 'Đang kiểm kê' : $inventory['status']);
    $summaryRows = [
        ['style' => 'title', 'height' => 30, 'cells' => ['BÁO CÁO KIỂM KÊ TÀI SẢN']],
        ['style' => 'meta', 'cells' => [['value' => 'Mã đợt', 'style' => 'label'], $inventory['code']]],
        ['style' => 'meta', 'cells' => [['value' => 'Tên đợt', 'style' => 'label'], $inventory['name']]],
        ['style' => 'meta', 'cells' => [['value' => 'Trạng thái đợt', 'style' => 'label'], $inventoryStatusLabel]],
        ['style' => 'meta', 'cells' => [['value' => 'Thời điểm snapshot', 'style' => 'label'], $inventory['snapshot_at'] ?: '']],
        ['style' => 'meta', 'cells' => [['value' => 'Người chốt đợt', 'style' => 'label'], plugin_departmentassets_report_user($inventory['closed_by'] ?? 0)]],
        ['style' => 'meta', 'cells' => [['value' => 'Thời điểm chốt', 'style' => 'label'], $inventory['closed_at'] ?: '']],
        ['style' => 'body', 'cells' => []],
        ['style' => 'header', 'height' => 30, 'cells' => [
            'Phòng ban / Sheet', 'Tài sản', 'Có', 'Không', 'Trạng thái',
            'Người lưu', 'Thời điểm lưu', 'Người xác nhận', 'Thời điểm xác nhận'
        ]]
    ];
    foreach ($sheets as $sheet) {
        $summaryRows[] = ['style' => 'body', 'cells' => [
            plugin_departmentassets_report_entity_label($sheet['name']),
            ['value' => $sheet['assets'], 'type' => 'Number', 'style' => 'number'],
            ['value' => $sheet['present'], 'type' => 'Number', 'style' => 'number'],
            ['value' => $sheet['absent'], 'type' => 'Number', 'style' => 'number'],
            $sheet['status'] === 'confirmed' ? 'Đã xác nhận' : 'Chờ xác nhận',
            plugin_departmentassets_report_user($sheet['checked_by']),
            $sheet['checked_at'] ?: '',
            plugin_departmentassets_report_user($sheet['confirmed_by']),
            $sheet['confirmed_at'] ?: ''
        ]];
    }

    $assetRows = [
        ['style' => 'title', 'height' => 30, 'cells' => ['BM-07 · BIÊN BẢN KIỂM KÊ CHI TIẾT']],
        ['style' => 'meta', 'cells' => [
            ['value' => 'Mã đợt', 'style' => 'label'], $inventory['code'],
            ['value' => 'Tên đợt', 'style' => 'label'], $inventory['name']
        ]],
        ['style' => 'header', 'height' => 32, 'cells' => [
            'Sheet / Phòng ban', 'Loại tài sản', 'Tên tài sản', 'Cấu hình/Thông số',
            'Serial', 'Mã tài sản (ezBook)', 'Entity tài sản', 'Vị trí', 'Sở hữu',
            'Người sử dụng', 'Kết quả kiểm kê', 'Ghi chú'
        ]]
    ];
    $assetIndex = 0;
    foreach ($assets as $asset) {
        $sheet = $sheets[(int) $asset['sheets_id']];
        $location = (int) $asset['locations_id'] > 0
            ? Dropdown::getDropdownName('glpi_locations', (int) $asset['locations_id']) : '';
        $assetEntity = Dropdown::getDropdownName('glpi_entities', (int) $asset['asset_entities_id']);
        $assetRows[] = ['style' => ($assetIndex++ % 2 === 0 ? 'body' : 'alt'), 'cells' => [
            plugin_departmentassets_report_entity_label($sheet['name']),
            $asset['itemtype'], $asset['snapshot_name'], $asset['configuration'],
            $asset['snapshot_serial'], $asset['snapshot_otherserial'],
            plugin_departmentassets_report_entity_label($assetEntity), $location, $asset['ownership'],
            plugin_departmentassets_report_user($asset['users_id']),
            ((int) $asset['is_present'] === 1 ? 'Có' : 'Không'), $asset['note']
        ]];
    }
    if (!$assets) {
        $assetRows[] = ['style' => 'body', 'cells' => ['Không có dữ liệu tài sản.']];
    }

    $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '-', $inventory['code']);
    PluginDepartmentassetsSpreadsheetML::output('kiem-ke-' . $safeCode . '.xls', [
        ['name' => 'Tong hop', 'widths' => [190, 75, 65, 75, 130, 170, 150, 170, 150], 'rows' => $summaryRows],
        ['name' => 'Chi tiet tai san', 'widths' => [180, 120, 220, 260, 150, 170, 180, 150, 140, 170, 110, 250], 'rows' => $assetRows]
    ]);
}

if (($_GET['export'] ?? '') === 'csv') {
    $filename = 'kiem-ke-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $inventory['code']) . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    // Thông tin chung của đợt kiểm kê: 6 dòng đầu, mỗi dòng 2 cột.
    $inventoryStatusLabel = $inventory['status'] === 'closed'
        ? 'Đã chốt'
        : ($inventory['status'] === 'open' ? 'Đang kiểm kê' : $inventory['status']);
    $inventorySummary = [
        ['Mã đợt', $inventory['code']],
        ['Tên đợt', $inventory['name']],
        ['Trạng thái đợt', $inventoryStatusLabel],
        ['Thời điểm snapshot', $inventory['snapshot_at'] ?: ''],
        ['Người chốt đợt', plugin_departmentassets_report_user($inventory['closed_by'] ?? 0)],
        ['Thời điểm chốt', $inventory['closed_at'] ?: ''],
    ];
    foreach ($inventorySummary as $summaryRow) {
        fputcsv($out, array_map('plugin_departmentassets_report_csv_value', $summaryRow));
    }

    // Dòng 7 để trống; dòng 8 bắt đầu bảng chi tiết tài sản.
    fputcsv($out, []);
    fputcsv($out, [
        'Sheet / Phòng ban', 'Trạng thái Sheet',
        'Người lưu gần nhất', 'Thời điểm lưu',
        'Người xác nhận', 'Thời điểm xác nhận', 'Loại tài sản',
        'Tên tài sản snapshot', 'Cấu hình/Thông số', 'Serial', 'Mã tài sản (ezBook)', 'Entity tài sản',
        'Vị trí', 'Sở hữu', 'Người sử dụng', 'Kết quả kiểm kê', 'Ghi chú'
    ]);
    foreach ($assets as $asset) {
        $sheet = $sheets[(int) $asset['sheets_id']];
        $resultLabel = (int) $asset['is_present'] === 1 ? 'Có' : 'Không';
        $row = [
            $inventory['code'],
            $inventory['name'],
            $inventory['status'] === 'closed' ? 'Đã chốt' : 'Đang kiểm kê',
            $inventory['snapshot_at'] ?: '',
            plugin_departmentassets_report_user($inventory['closed_by'] ?? 0),
            $inventory['closed_at'] ?: '',
            $sheet['name'],
            $sheet['status'] === 'confirmed' ? 'Đã xác nhận' : 'Chờ xác nhận',
            plugin_departmentassets_report_user($sheet['checked_by']),
            $sheet['checked_at'] ?: '',
            plugin_departmentassets_report_user($sheet['confirmed_by']),
            $sheet['confirmed_at'] ?: '',
            $asset['itemtype'],
            $asset['snapshot_name'],
            $asset['configuration'],
            $asset['snapshot_serial'],
            $asset['snapshot_otherserial'],
            Dropdown::getDropdownName('glpi_entities', (int) $asset['asset_entities_id']),
            (int) $asset['locations_id'] > 0 ? Dropdown::getDropdownName('glpi_locations', (int) $asset['locations_id']) : '',
            $asset['ownership'],
            plugin_departmentassets_report_user($asset['users_id']),
            $resultLabel,
            $asset['note'],
        ];
        // Sáu trường đầu đã được đưa lên phần thông tin chung ở dòng 1–6.
        fputcsv($out, array_map('plugin_departmentassets_report_csv_value', array_slice($row, 6)));
    }
    fclose($out);
    exit;
}

$entityName = Dropdown::getDropdownName('glpi_entities', (int) $inventory['entities_id']);
$closedByName = plugin_departmentassets_report_user($inventory['closed_by'] ?? 0);
$baseUrl = $CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/';
Html::header('Báo cáo kiểm kê', $_SERVER['PHP_SELF'], 'tools', 'departmentassets_inventory');

echo "<div class='container-fluid'>";
echo "<div class='d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3'>";
echo "<div><h2>Báo cáo kiểm kê</h2><div class='text-muted'>" . plugin_departmentassets_report_escape($inventory['code']) . " · " . plugin_departmentassets_report_escape($inventory['name']) . "</div></div>";
echo "<div class='d-flex gap-2'><a class='btn btn-outline-success' href='" . plugin_departmentassets_report_escape($baseUrl . 'report.php?id=' . $inventoryId . '&export=xls') . "'>Xuất Excel (.xls)</a><a class='btn btn-outline-secondary' href='" . plugin_departmentassets_report_escape($baseUrl . 'report.php?id=' . $inventoryId . '&export=csv') . "'>Xuất CSV</a><button class='btn btn-primary' onclick='window.print()'>In báo cáo</button><a class='btn btn-secondary' href='" . plugin_departmentassets_report_escape($baseUrl . 'inventory.php?id=' . $inventoryId) . "'>Quay lại đợt</a></div></div>";

echo "<div class='card mb-3'><div class='card-body'><div class='row g-3'>";
foreach ([
    ['Đơn vị quản lý', $entityName],
    ['Trạng thái đợt', $inventory['status'] === 'closed' ? 'Đã chốt' : ($inventory['status'] === 'open' ? 'Đang kiểm kê' : $inventory['status'])],
    ['Thời điểm snapshot', $inventory['snapshot_at'] ?: '—'],
    ['Tổng Sheet', count($sheets)],
    ['Sheet đã xác nhận', $confirmedCount],
    ['Tổng tài sản', $totalAssets],
    ['Có', $totalPresent],
    ['Không', $totalAbsent],
] as $metric) {
    echo "<div class='col-6 col-lg-3'><div class='text-muted'>" . plugin_departmentassets_report_escape($metric[0]) . "</div><strong>" . plugin_departmentassets_report_escape($metric[1]) . "</strong></div>";
}
if ($inventory['status'] === 'closed') {
    echo "<div class='col-6 col-lg-3'><div class='text-muted'>Người chốt</div><strong>" . plugin_departmentassets_report_escape($closedByName) . "</strong></div>";
    echo "<div class='col-6 col-lg-3'><div class='text-muted'>Thời điểm chốt</div><strong>" . plugin_departmentassets_report_escape($inventory['closed_at'] ?: '—') . "</strong></div>";
}
echo "</div></div></div>";

echo "<div class='card mb-3'><div class='card-header'><strong>BM-08 · Báo cáo tổng hợp kết quả kiểm kê</strong></div><div class='table-responsive'><table class='table table-striped mb-0'><thead><tr><th>Phòng ban / Sheet</th><th class='text-end'>Tài sản</th><th class='text-end'>Có</th><th class='text-end'>Không</th><th>Trạng thái</th><th>Người lưu</th><th>Thời điểm lưu</th><th>Người xác nhận</th><th>Thời điểm xác nhận</th></tr></thead><tbody>";
foreach ($sheets as $sheet) {
    echo "<tr><td>" . plugin_departmentassets_report_escape(plugin_departmentassets_report_entity_label($sheet['name'])) . "</td>";
    echo "<td class='text-end'>" . (int) $sheet['assets'] . "</td><td class='text-end'>" . (int) $sheet['present'] . "</td><td class='text-end'>" . (int) $sheet['absent'] . "</td>";
    echo "<td>" . ($sheet['status'] === 'confirmed' ? 'Đã xác nhận' : 'Chờ xác nhận') . "</td>";
    echo "<td>" . plugin_departmentassets_report_escape(plugin_departmentassets_report_user($sheet['checked_by'])) . "</td>";
    echo "<td>" . plugin_departmentassets_report_escape($sheet['checked_at'] ?: '—') . "</td>";
    echo "<td>" . plugin_departmentassets_report_escape(plugin_departmentassets_report_user($sheet['confirmed_by'])) . "</td>";
    echo "<td>" . plugin_departmentassets_report_escape($sheet['confirmed_at'] ?: '—') . "</td></tr>";
}
echo "</tbody></table></div></div>";

echo "<div class='card'><div class='card-header'><strong>BM-07 · Biên bản kiểm kê chi tiết theo phòng ban</strong><span class='text-muted ms-2'>" . $totalAssets . " tài sản</span></div><div class='card-body departmentassets-asset-tree'>";
echo plugin_departmentassets_report_asset_tree($assets, $snapshotRelations, function ($asset) {
    $location = (int) $asset['locations_id'] > 0 ? Dropdown::getDropdownName('glpi_locations', (int) $asset['locations_id']) : '—';
    return "<div class='departmentassets-asset-tree-item'><strong>"
        . plugin_departmentassets_report_escape($asset['itemtype'] . ' (#' . (int) $asset['items_id'] . ') - ' . $asset['snapshot_name']) . "</strong>"
        . "<div class='text-muted'>Entity: " . plugin_departmentassets_report_escape($asset['entity_label']) . " · Vị trí: " . plugin_departmentassets_report_escape($location) . "</div>"
        . "<div>Cấu hình/Thông số: " . nl2br(plugin_departmentassets_report_escape($asset['configuration'] ?: '—')) . "</div>"
        . "<div>Serial: " . plugin_departmentassets_report_escape($asset['snapshot_serial'] ?: '—')
        . " · Mã tài sản: " . plugin_departmentassets_report_escape($asset['snapshot_otherserial'] ?: '—') . "</div>"
        . "<div>Sở hữu: " . plugin_departmentassets_report_escape($asset['ownership'])
        . " · Người sử dụng: " . plugin_departmentassets_report_escape(plugin_departmentassets_report_user($asset['users_id'])) . "</div>"
        . "<div>Kết quả: " . ((int) $asset['is_present'] === 1 ? 'Có' : 'Không')
        . " · Ghi chú: " . nl2br(plugin_departmentassets_report_escape($asset['note'] ?: '—')) . "</div></div>";
});
echo "</div></div>";

echo "<div class='row mt-4 text-center' style='break-inside:avoid;'>";
echo "<div class='col-md-4'><strong>Người lập / kiểm kê</strong><div style='height:90px;'></div><span>Họ tên, chữ ký</span></div>";
echo "<div class='col-md-4'><strong>Trưởng phòng xác nhận</strong><div style='height:90px;'></div><span>Họ tên, chữ ký</span></div>";
echo "<div class='col-md-4'><strong>Trưởng ban kiểm kê</strong><div style='height:90px;'></div><span>Họ tên, chữ ký</span></div>";
echo "</div>";
echo "</div>";

echo <<<'HTML'
<style>
.departmentassets-bm07-table {
    max-height: 500px;
    overflow-x: auto;
    overflow-y: auto;
}
.departmentassets-bm07-table thead th {
    position: sticky;
    top: 0;
    z-index: 2;
    background: var(--bs-table-bg, #fff);
}
@media print {
    #header, .navbar, .page-header, .btn, a.btn { display: none !important; }
    body { background: #fff !important; }
    .container-fluid { width: 100% !important; max-width: none !important; }
    .card { border: 1px solid #bbb !important; break-inside: avoid; }
    .table-responsive { overflow: visible !important; }
    .departmentassets-bm07-table {
        max-height: none !important;
        overflow: visible !important;
    }
     .departmentassets-asset-tree-node { display: block !important; }\n    .departmentassets-asset-tree-node:not([open]) > :not(summary) { display: block !important; }\n    table { font-size: 9pt !important; }
}
 .departmentassets-asset-tree-node { border-bottom: 1px solid var(--bs-border-color, #ddd); padding: .35rem 0; }\n.departmentassets-asset-tree-node > summary { cursor: pointer; padding: .45rem .25rem; }\n.departmentassets-asset-tree-children { padding: .5rem 0 .5rem 1.5rem; border-left: 2px solid var(--bs-border-color, #ddd); margin-left: .65rem; }\n.departmentassets-asset-tree-child { padding: .35rem 0 .35rem .75rem; }\n.departmentassets-asset-tree-item { padding: .25rem 0; }\n</style>
HTML;

echo "<div class='departmentassets-page-bottom-spacing' aria-hidden='true'><br><br><br><br></div>";
Html::footer();
