<?php
include('../../../inc/includes.php');
Session::checkCentralAccess();
require_once __DIR__ . '/../inc/inventory.class.php';
require_once __DIR__ . '/../inc/permission.class.php';
require_once __DIR__ . '/../inc/spreadsheetml.class.php';

function plugin_departmentassets_asset_type_label($itemtype)
{
    global $LANG, $CFG_GLPI;

    $itemtype = trim((string) $itemtype);
    if ($itemtype === '') {
        return '';
    }

    // Generic Objects stores custom labels in its generated locale files.
    // Load the active language file when the label has not already been loaded.
    if ($itemtype === 'PluginGenericobjectCcdcbanghe') {
        $language = (string) ($_SESSION['glpilanguage'] ?? ($CFG_GLPI['language'] ?? 'vi_VN'));
        $language = preg_replace('/[^A-Za-z0-9_]/', '', $language);
        $localeFile = GLPI_ROOT . '/files/_plugins/genericobject/locales/ccdcbanghe/ccdcbanghe.' . $language . '.php';
        if (is_file($localeFile) && !isset($LANG['genericobject'][$itemtype][0])) {
            include_once $localeFile;
        }
        $label = trim((string) ($LANG['genericobject'][$itemtype][0] ?? ''));
        if ($label !== '') {
            return $label;
        }
        return 'Công cụ dụng cụ';
    }

    return $itemtype;
}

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

// Bổ sung thông tin máy tính liên kết cho tất cả tài sản, ngoại trừ Computer.
 // Phạm vi Computer được xác định từ chính Draft preview; Computer bị loại trừ
 // hoặc thuộc Sheet Entity bị loại trừ được xem là ngoài phạm vi rà soát.
$computerScope = [];
$linkedAssetIds = [];
$assetComputerLinks = [];
$assetLinkInfo = [];
foreach ($preview['entities'] as $entityId => $entity) {
    foreach ($entity['items'] as $asset) {
        $itemtype = (string) ($asset['itemtype'] ?? '');
        $assetId = (int) ($asset['id'] ?? 0);
        if ($itemtype === 'Computer') {
            $computerScope[$assetId] = empty($asset['is_excluded']);
        } elseif ($itemtype !== '' && $assetId > 0) {
            $linkedAssetIds[$itemtype][$assetId] = $assetId;
        }
    }
}
if ($linkedAssetIds && $DB->tableExists('glpi_computers_items')) {
    $itemtypes = array_keys($linkedAssetIds);
    $allAssetIds = [];
    foreach ($linkedAssetIds as $ids) {
        foreach ($ids as $assetId) {
            $allAssetIds[$assetId] = $assetId;
        }
    }
    $computerIds = [];
    foreach ($DB->request([
        'SELECT' => ['itemtype', 'items_id', 'computers_id'],
        'FROM' => 'glpi_computers_items',
        'WHERE' => [
            'itemtype' => $itemtypes,
            'items_id' => array_values($allAssetIds),
            'is_deleted' => 0,
        ],
    ]) as $link) {
        $itemtype = (string) $link['itemtype'];
        $assetId = (int) $link['items_id'];
        $computerId = (int) $link['computers_id'];
        // Chỉ nhận đúng cặp loại tài sản và ID đã có trong Draft preview.
        if (!isset($linkedAssetIds[$itemtype][$assetId])) {
            continue;
        }
        $assetComputerLinks[$itemtype][$assetId][$computerId] = true;
        $computerIds[$computerId] = $computerId;
    }

    $computerRows = [];
    if ($computerIds && $DB->tableExists('glpi_computers')) {
        foreach ($DB->request([
            'SELECT' => ['id', 'name'],
            'FROM' => 'glpi_computers',
            'WHERE' => [
                'id' => array_values($computerIds),
                'is_deleted' => 0,
                'is_template' => 0,
            ],
        ]) as $computer) {
            $computerRows[(int) $computer['id']] = $computer;
        }
    }

    foreach ($assetComputerLinks as $itemtype => $assets) {
        foreach ($assets as $assetId => $linkedComputers) {
            $names = [];
            $hasInScope = false;
            $hasOutOfScope = false;
            foreach (array_keys($linkedComputers) as $computerId) {
                $computer = $computerRows[$computerId] ?? null;
                if (!$computer) {
                    $names[] = 'Máy tính không còn khả dụng';
                    $hasOutOfScope = true;
                    continue;
                }
                $computerItem = new Computer();
                if (!$computerItem->can($computerId, READ)) {
                    // Không tiết lộ tên máy tính mà người dùng không có quyền đọc.
                    $names[] = 'Máy tính ngoài phạm vi rà soát';
                    $hasOutOfScope = true;
                    continue;
                }

                $computerName = trim((string) ($computer['name'] ?? ''));
                if ($computerName !== '') {
                    $names[] = $computerName;
                }
                if (!empty($computerScope[$computerId])) {
                    $hasInScope = true;
                } else {
                    $hasOutOfScope = true;
                }
            }
            $names = array_values(array_unique($names));
            $assetLinkInfo[$itemtype][$assetId] = [
                'names' => $names,
                'status' => $hasInScope && $hasOutOfScope
                    ? 'Có liên kết hỗn hợp'
                    : ($hasInScope
                        ? 'Có liên kết – trong phạm vi'
                        : ($hasOutOfScope ? 'Có liên kết – ngoài phạm vi' : 'Chưa có liên kết')),
            ];
        }
    }
}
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
// Excel tự tính các chỉ tiêu từ Sheet Chi tiet tai san; PHP chỉ tạo nhãn và công thức.
foreach ($preview['entities'] as $entityId => $entity) {
    $entityName = Dropdown::getDropdownName('glpi_entities', (int) $entityId);
    $entityLabel = trim((string) preg_replace('/^.*>\s*/u', '', plugin_departmentassets_draft_decode_entities($entityName)));
    $summaryRows[] = ['style' => 'body', 'cells' => [
        $entityLabel,
        ['formula' => '=IFERROR(COUNTIF(\'Chi tiet tai san\'!R5C2:R65536C2,RC1),0)', 'value' => 0, 'type' => 'Number', 'style' => 'number'],
        ['formula' => '=IFERROR(COUNTIFS(\'Chi tiet tai san\'!R5C2:R65536C2,RC1,\'Chi tiet tai san\'!R5C11:R65536C11,"Dự kiến đưa vào"),0)', 'value' => 0, 'type' => 'Number', 'style' => 'number'],
        ['formula' => '=IFERROR(COUNTIFS(\'Chi tiet tai san\'!R5C2:R65536C2,RC1,\'Chi tiet tai san\'!R5C11:R65536C11,"Loại trừ"),0)', 'value' => 0, 'type' => 'Number', 'style' => 'number'],
        ['formula' => '=IFERROR(COUNTIFS(\'Chi tiet tai san\'!R5C2:R65536C2,RC1,\'Chi tiet tai san\'!R5C12:R65536C12,"*AUTO_LINK_SCOPE*"),0)', 'value' => 0, 'type' => 'Number', 'style' => 'number'],
    ]];
}

// Bảng thứ hai: tổng hợp theo loại tài sản.
$assetTypes = [];
foreach ($preview['entities'] as $entity) {
    foreach ($entity['items'] as $asset) {
        $itemtype = trim((string) ($asset['itemtype'] ?? ''));
        if ($itemtype !== '') {
            $assetTypes[$itemtype] = plugin_departmentassets_asset_type_label($itemtype);
        }
    }
}
if ($assetTypes) {
    $summaryRows[] = ['style' => 'body', 'cells' => []];
    $summaryRows[] = ['style' => 'header', 'cells' => [
        'Loại tài sản',
        'Tổng tài sản đọc được',
        'Đưa vào dự kiến',
        'Loại trừ',
        'Không đọc được',
    ]];
    foreach (array_values($assetTypes) as $itemtype) {
        $summaryRows[] = ['style' => 'body', 'cells' => [
            $itemtype,
            ['formula' => '=IFERROR(COUNTIF(\'Chi tiet tai san\'!R5C3:R65536C3,RC1),0)', 'value' => 0, 'type' => 'Number', 'style' => 'number'],
            ['formula' => '=IFERROR(COUNTIFS(\'Chi tiet tai san\'!R5C3:R65536C3,RC1,\'Chi tiet tai san\'!R5C11:R65536C11,"Dự kiến đưa vào"),0)', 'value' => 0, 'type' => 'Number', 'style' => 'number'],
            ['formula' => '=IFERROR(COUNTIFS(\'Chi tiet tai san\'!R5C3:R65536C3,RC1,\'Chi tiet tai san\'!R5C11:R65536C11,"Loại trừ"),0)', 'value' => 0, 'type' => 'Number', 'style' => 'number'],
            ['formula' => '=IFERROR(COUNTIFS(\'Chi tiet tai san\'!R5C3:R65536C3,RC1,\'Chi tiet tai san\'!R5C12:R65536C12,"*AUTO_LINK_SCOPE*"),0)', 'value' => 0, 'type' => 'Number', 'style' => 'number'],
        ]];
    }
}

$assetRows = [
    ['style' => 'title', 'height' => 30, 'cells' => ['CHI TIẾT TÀI SẢN DỰ KIẾN']],
    ['style' => 'meta', 'cells' => [['value' => 'Mã đợt', 'style' => 'label'], $inventory['code'], ['value' => 'Tên đợt', 'style' => 'label'], $inventory['name']]],
    ['style' => 'meta', 'cells' => [['value' => 'Trạng thái', 'style' => 'label'], 'DỰ KIẾN – CHƯA TẠO SNAPSHOT']],
    ['style' => 'header', 'height' => 30, 'cells' => ['STT', 'Entity / Phòng ban', 'Loại tài sản', 'Tên tài sản', 'Serial', 'Mã tài sản', 'Vị trí', 'Người sử dụng', 'Máy tính liên kết', 'Trạng thái liên kết', 'Trạng thái phạm vi', 'Lý do loại trừ']],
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
                plugin_departmentassets_asset_type_label($asset['itemtype'] ?? ''),
                $asset['name'],
                $asset['serial'] ?? '',
                $asset['otherserial'] ?? '',
                $location,
                $user,
                ($asset['itemtype'] ?? '') !== 'Computer'
                    ? implode('; ', $assetLinkInfo[$asset['itemtype']][(int) $asset['id']]['names'] ?? [])
                    : '',
                ($asset['itemtype'] ?? '') !== 'Computer'
                    ? ($assetLinkInfo[$asset['itemtype']][(int) $asset['id']]['status'] ?? 'Chưa có liên kết')
                    : '',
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
    ['name' => 'Chi tiet tai san', 'widths' => [55, 180, 130, 240, 150, 160, 180, 180, 240, 190, 140, 260], 'rows' => $assetRows],
]);
