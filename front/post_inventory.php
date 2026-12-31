<?php
include('../../../inc/includes.php');
require_once __DIR__ . '/../inc/asset.class.php';
require_once __DIR__ . '/../inc/localization.class.php';
require_once __DIR__ . '/../inc/inventory.class.php';
require_once __DIR__ . '/../inc/permission.class.php';
Session::checkCentralAccess();

if (!PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::RIGHT_VIEW)
    && !PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::RIGHT_MANAGE)) {
    Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
}

global $DB, $CFG_GLPI;

function plugin_departmentassets_post_escape($value)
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

function plugin_departmentassets_post_format_configuration($value)
{
    return preg_replace('/\\s*;\\s*/u', ";\n", (string) $value);
}

function plugin_departmentassets_post_user($userId)
{
    return (int) $userId > 0 ? getUserName((int) $userId) : '—';
}

function plugin_departmentassets_post_sheet_label($value)
{
    $value = (string) $value;
    for ($i = 0; $i < 3; $i++) {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $value) {
            break;
        }
        $value = $decoded;
    }
    $parts = preg_split('/\s*>\s*/u', $value);
    $label = trim((string) end($parts));
    return $label !== '' ? $label : '—';
}


function plugin_departmentassets_post_asset_table_rows($assets, $relations, $renderAsset)
{
    $byKey = [];
    $computers = [];
    foreach ($assets as $assetId => $asset) {
        $byKey[(string) $asset['itemtype'] . ':' . (int) $asset['items_id']] = (int) $assetId;
        if ((string) $asset['itemtype'] === 'Computer') $computers[(int) $asset['items_id']] = ['asset_id' => (int) $assetId, 'children' => []];
    }
    $linked = [];
    foreach ($relations as $relation) {
        $computerId = (int) $relation['computers_id'];
        $key = (string) $relation['linked_itemtype'] . ':' . (int) $relation['linked_items_id'];
        if (isset($computers[$computerId], $byKey[$key])) {
            $childId = $byKey[$key];
            if (!in_array($childId, $computers[$computerId]['children'], true)) $computers[$computerId]['children'][] = $childId;
            $linked[$childId] = true;
        }
    }
    $rows = [];
    foreach ($computers as $node) {
        $rows[] = ['asset_id' => $node['asset_id'], 'parent' => '', 'children' => count($node['children'])];
        foreach ($node['children'] as $childId) $rows[] = ['asset_id' => $childId, 'parent' => 'asset-' . $node['asset_id'], 'children' => 0];
    }
    foreach ($assets as $assetId => $asset) {
        if ((string) $asset['itemtype'] !== 'Computer' && !isset($linked[(int) $assetId])) $rows[] = ['asset_id' => (int) $assetId, 'parent' => '', 'children' => 0];
    }
    $html = '<tbody>';
    if (!$rows) return $html . '<tr><td colspan="9" class="text-center text-muted p-3">Không có tài sản trong phạm vi được phép xem.</td></tr></tbody>';
    $index = 0;
    foreach ($rows as $row) {
        $index++;
        $assetId = (int) $row['asset_id'];
        $isChild = $row['parent'] !== '';
        $hasChildren = (int) $row['children'] > 0;
        $key = 'asset-' . $assetId;
        $html .= '<tr' . ($isChild ? ' class="departmentassets-tree-child-row" data-tree-parent="' . htmlspecialchars($row['parent'], ENT_QUOTES, 'UTF-8') . '" hidden' : '') .
            ($hasChildren ? ' id="' . $key . '"' : '') . '>';
        $html .= '<td class="departmentassets-tree-number">';
        if ($hasChildren) $html .= '<button type="button" class="departmentassets-tree-toggle" data-tree-toggle="' . $key . '" aria-expanded="false" aria-label="Mở thiết bị liên kết">▼</button> ';
        elseif ($isChild) $html .= '<span class="departmentassets-tree-indent">↳</span> ';
        $html .= $index . '</td>' . $renderAsset($assets[$assetId]) . '</tr>';
    }
    return $html . '</tbody>';
}

function plugin_departmentassets_post_asset_options($assets, $sheets, $selectedIds = [])
{
    $selectedIds = array_map('intval', (array) $selectedIds);
    foreach ($sheets as $sheetId => $sheet) {
        $sheetAssets = [];
        foreach ($assets as $assetId => $asset) {
            if ((int) $asset['sheets_id'] === (int) $sheetId) {
                $sheetAssets[$assetId] = $asset;
            }
        }
        if (!$sheetAssets) {
            continue;
        }
        echo "<optgroup label='" . plugin_departmentassets_post_escape(plugin_departmentassets_post_sheet_label($sheet['name'])) . "'>";
        foreach ($sheetAssets as $assetId => $asset) {
            $label = $asset['snapshot_name'];
            if ($asset['snapshot_otherserial'] !== '') {
                $label .= ' · ' . $asset['snapshot_otherserial'];
            } elseif ($asset['snapshot_serial'] !== '') {
                $label .= ' · ' . $asset['snapshot_serial'];
            }
            $selected = in_array((int) $assetId, $selectedIds, true) ? ' selected' : '';
            echo "<option value='" . (int) $assetId . "' data-entity='" . plugin_departmentassets_post_escape($asset['entity_label'] ?? '') . "' data-location='" . plugin_departmentassets_post_escape($asset['location_label'] ?? '') . "' data-location-id='" . (int) ($asset['snapshot_location_id'] ?? 0) . "'" . $selected . ">"
                . plugin_departmentassets_post_escape($label) . "</option>";
        }
        echo "</optgroup>";
    }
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

$canAccessInventory = Session::haveAccessToEntity((int) $inventory['entities_id']) || !empty($accessibleSheets);
if (!$canAccessInventory) {
    Html::displayNotFoundError();
    exit;
}
if (empty($inventory['snapshot_at']) || !in_array($inventory['status'], ['open', 'closed', 'locked'], true)) {
    Html::displayErrorAndDie('Chức năng ghi nhận chỉ khả dụng sau khi có snapshot.');
}

$canEditData = $inventory['status'] === 'open';
$canAddNote = $canEditData && PluginDepartmentassetsPermission::canCreatePostInventoryNote(
    (int) $inventory['entities_id'],
    !empty($accessibleSheets)
);
$canEditBm08 = $canEditData && PluginDepartmentassetsPermission::canManageBm08PartTwo(
    (int) $inventory['entities_id'],
    !empty($accessibleSheets)
);
$currentUserId = (int) Session::getLoginUserID();
$message = '';
$messageType = 'info';

$assets = [];
$assetIds = [];
if ($accessibleSheets) {
    foreach ($DB->request([
        'SELECT' => ['id', 'sheets_id', 'itemtype', 'items_id', 'snapshot_name', 'snapshot_serial', 'snapshot_otherserial', 'snapshot_json'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_assets',
        'WHERE' => [
            'inventories_id' => $inventoryId,
            'sheets_id' => array_keys($accessibleSheets),
        ],
        'ORDER' => 'sheets_id ASC, snapshot_name ASC',
    ]) as $asset) {
        $snapshot = PluginDepartmentassetsInventory::decodeSnapshot($asset['snapshot_json'] ?? '');
        $asset['configuration'] = is_array($snapshot) ? (string) ($snapshot['configuration'] ?? '') : '';
        $asset['entity_label'] = plugin_departmentassets_post_sheet_label($accessibleSheets[(int) $asset['sheets_id']]['name'] ?? '—');
        $locationId = (int) ($snapshot['locations_id'] ?? 0);
        $asset['snapshot_location_id'] = $locationId;
        $asset['location_label'] = $locationId > 0 ? Dropdown::getDropdownName('glpi_locations', $locationId) : '—';
        $asset['is_present'] = 0;
        $asset['note'] = '';
        $assets[(int) $asset['id']] = $asset;
        $assetIds[] = (int) $asset['id'];
    }
}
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

$users = [];
foreach ($DB->request([
    'SELECT' => ['id', 'name', 'realname', 'firstname'],
    'FROM' => 'glpi_users',
    'WHERE' => ['is_active' => 1],
    'ORDER' => 'realname ASC, firstname ASC, name ASC',
]) as $user) {
    $userId = (int) $user['id'];
    $userLabel = trim((string) $user['realname'] . ' ' . (string) $user['firstname']);
    $users[$userId] = $userLabel !== '' ? $userLabel : (string) $user['name'];
}
$entityScope = getEntitiesRestrictCriteria('glpi_entities');
$entities = [];
foreach ($DB->request([
    'SELECT' => ['id', 'name', 'completename'],
    'FROM' => 'glpi_entities',
    'WHERE' => $entityScope,
    'ORDER' => 'completename ASC',
]) as $entity) {
    $entities[(int) $entity['id']] = (string) ($entity['completename'] ?: $entity['name']);
}
$presentCount = 0;
$absentCount = 0;
foreach ($assets as $asset) {
    if ((int) $asset['is_present'] === 1) {
        $presentCount++;
    } else {
        $absentCount++;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $transactionStarted = false;
    try {
        $DB->beginTransaction();
        $transactionStarted = true;
        $now = date('Y-m-d H:i:s');
        $operation = '';

        if (isset($_POST['create_bm08_issue'])) {
            if (!$canEditBm08) {
                throw new RuntimeException('Bạn không có quyền biên tập BM-08 Part II hoặc đợt đã khóa.');
            }
            $content = trim((string) ($_POST['bm08_issue_text'] ?? ''));
            if ($content === '') {
                throw new RuntimeException('Vui lòng nhập nội dung vấn đề BM-08.');
            }
            if (mb_strlen($content, 'UTF-8') > 20000) {
                throw new RuntimeException('Nội dung mỗi vấn đề BM-08 không được vượt quá 20.000 ký tự.');
            }
            if (!$DB->insert('glpi_plugin_departmentassets_inventory_notes', [
                'inventories_id' => $inventoryId,
                'note_text' => $content,
                'record_type' => 'bm08_part2',
                'updated_by' => $currentUserId,
                'date_mod' => $now,
            ])) {
                throw new RuntimeException('Không lưu được vấn đề BM-08: ' . $DB->error());
            }
            $operation = 'bm08_created';
        } elseif (isset($_POST['update_bm08_issue'])) {
            if (!$canEditBm08) {
                throw new RuntimeException('Bạn không có quyền biên tập BM-08 Part II hoặc đợt đã khóa.');
            }
            $issueId = (int) ($_POST['issue_id'] ?? 0);
            $content = trim((string) ($_POST['bm08_issue_text'] ?? ''));
            if ($issueId <= 0 || $content === '') {
                throw new RuntimeException('Vấn đề BM-08 và nội dung không hợp lệ.');
            }
            if (mb_strlen($content, 'UTF-8') > 20000) {
                throw new RuntimeException('Nội dung mỗi vấn đề BM-08 không được vượt quá 20.000 ký tự.');
            }
            $updated = $DB->update('glpi_plugin_departmentassets_inventory_notes', [
                'note_text' => $content,
                'updated_by' => $currentUserId,
                'date_mod' => $now,
            ], [
                'id' => $issueId,
                'inventories_id' => $inventoryId,
                'record_type' => 'bm08_part2',
            ]);
            if (!$updated) {
                throw new RuntimeException('Không cập nhật được vấn đề BM-08: ' . $DB->error());
            }
            $operation = 'bm08_updated';
        } elseif (isset($_POST['delete_bm08_issue'])) {
            if (!$canEditBm08) {
                throw new RuntimeException('Bạn không có quyền biên tập BM-08 Part II hoặc đợt đã khóa.');
            }
            $issueId = (int) ($_POST['issue_id'] ?? 0);
            if ($issueId <= 0 || !$DB->delete('glpi_plugin_departmentassets_inventory_notes', [
                'id' => $issueId,
                'inventories_id' => $inventoryId,
                'record_type' => 'bm08_part2',
            ])) {
                throw new RuntimeException('Không xóa được vấn đề BM-08.');
            }
            $operation = 'bm08_deleted';
        } elseif (isset($_POST['create_note'])) {
            if (!$canAddNote) {
                throw new RuntimeException('Bạn không có quyền tạo ý kiến phòng ban.');
            }
            $noteText = trim((string) ($_POST['note_text'] ?? ''));
            if (mb_strlen($noteText, 'UTF-8') > 6000) {
                throw new RuntimeException('Nội dung ghi chú không được vượt quá 6.000 ký tự.');
            }

            $assetIdsRequested = array_values(array_unique(array_filter(
                array_map('intval', (array) ($_POST['asset_ids'] ?? [])),
                function ($id) { return $id > 0; }
            )));
            $userIdsRequested = array_values(array_unique(array_filter(
                array_map('intval', (array) ($_POST['user_ids'] ?? [])),
                function ($id) { return $id > 0; }
            )));
            $entityIdsRequested = array_values(array_unique(array_filter(
                array_map('intval', (array) ($_POST['entity_ids'] ?? [])),
                function ($id) { return $id > 0; }
            )));
            foreach ($userIdsRequested as $userId) {
                if (!isset($users[$userId])) {
                    throw new RuntimeException('Nhân viên được chọn không tồn tại hoặc không còn hoạt động.');
                }
            }
            foreach ($entityIdsRequested as $entityId) {
                if (!isset($entities[$entityId])) {
                    throw new RuntimeException('Phòng ban được chọn nằm ngoài phạm vi Entity được phép truy cập.');
                }
            }
            $freeText = trim((string) ($_POST['object_text'] ?? ''));
            $freeObjects = [];
            if ($freeText !== '') {
                foreach (preg_split('/\R/u', $freeText) as $line) {
                    $line = trim($line);
                    if ($line !== '') {
                        if (mb_strlen($line, 'UTF-8') > 1000) {
                            throw new RuntimeException('Mỗi đối tượng nhập tự do không được vượt quá 1.000 ký tự.');
                        }
                        $freeObjects[] = $line;
                    }
                }
            }

            foreach ($assetIdsRequested as $assetId) {
                if (!isset($assets[$assetId])) {
                    throw new RuntimeException('Có tài sản được chọn nằm ngoài snapshot hoặc ngoài phạm vi Entity bạn được phép truy cập.');
                }
            }

            if (!$DB->insert('glpi_plugin_departmentassets_inventory_notes', [
                'inventories_id' => $inventoryId,
                'note_text' => $noteText,
                'record_type' => 'department_opinion',
                'created_by' => $currentUserId,
                'date_creation' => $now,
                'updated_by' => $currentUserId,
                'date_mod' => $now,
            ])) {
                throw new RuntimeException('Không tạo được ý kiến phòng ban: ' . $DB->error());
            }
            $noteId = (int) $DB->insertId();
            if ($noteId <= 0) {
                throw new RuntimeException('Không lấy được ID ý kiến phòng ban.');
            }

            foreach ($assetIdsRequested as $assetId) {
                if (!$DB->insert('glpi_plugin_departmentassets_note_items', [
                    'note_id' => $noteId,
                    'object_type' => 'asset',
                    'object_id' => $assetId,
                    'object_label' => $assets[$assetId]['snapshot_name'],
                ])) {
                    throw new RuntimeException('Không lưu được tài sản liên quan: ' . $DB->error());
                }
            }
            foreach ($userIdsRequested as $userId) {
                if (!$DB->insert('glpi_plugin_departmentassets_note_items', [
                    'note_id' => $noteId,
                    'object_type' => 'user',
                    'object_id' => $userId,
                    'object_label' => $users[$userId],
                ])) {
                    throw new RuntimeException('Không lưu được nhân viên liên quan: ' . $DB->error());
                }
            }
            foreach ($entityIdsRequested as $entityId) {
                if (!$DB->insert('glpi_plugin_departmentassets_note_items', [
                    'note_id' => $noteId,
                    'object_type' => 'entity',
                    'object_id' => $entityId,
                    'object_label' => $entities[$entityId],
                ])) {
                    throw new RuntimeException('Không lưu được phòng ban liên quan: ' . $DB->error());
                }
            }
            foreach ($freeObjects as $label) {
                if (!$DB->insert('glpi_plugin_departmentassets_note_items', [
                    'note_id' => $noteId,
                    'object_type' => 'text',
                    'object_id' => 0,
                    'object_label' => $label,
                ])) {
                    throw new RuntimeException('Không lưu được đối tượng nhập tự do: ' . $DB->error());
                }
            }
            if (!PluginDepartmentassetsInventory::log(
                $inventoryId,
                'post_note_created',
                'Tạo ý kiến phòng ban #' . $noteId . ' (' . count($assetIdsRequested) . ' tài sản, ' . count($freeObjects) . ' đối tượng nhập tự do).'
            )) {
                throw new RuntimeException('Không ghi được nhật ký tạo ý kiến phòng ban.');
            }
            $operation = 'created';
        } elseif (isset($_POST['update_note'])) {
            $noteId = (int) ($_POST['note_id'] ?? 0);
            $note = $DB->request([
                'SELECT' => ['id', 'created_by', 'updated_by', 'record_type'],
                'FROM' => 'glpi_plugin_departmentassets_inventory_notes',
                'WHERE' => ['id' => $noteId, 'inventories_id' => $inventoryId],
                'LIMIT' => 1,
            ])->current();
            if (!$note || $note['record_type'] !== 'department_opinion' || !PluginDepartmentassetsPermission::canManageOwnPostInventoryNote(
                ((int) ($note['created_by'] ?? 0) > 0
                    ? (int) $note['created_by']
                    : (int) ($note['updated_by'] ?? 0)),
                (int) $inventory['entities_id'],
                !empty($accessibleSheets),
                (string) $inventory['status']
            )) {
                throw new RuntimeException('Chỉ người tạo ghi nhận mới được sửa ghi nhận này.');
            }

            $noteText = trim((string) ($_POST['note_text'] ?? ''));
            if (mb_strlen($noteText, 'UTF-8') > 6000) {
                throw new RuntimeException('Nội dung ghi chú không được vượt quá 6.000 ký tự.');
            }
            $assetIdsRequested = array_values(array_unique(array_filter(
                array_map('intval', (array) ($_POST['asset_ids'] ?? [])),
                function ($id) { return $id > 0; }
            )));
            $userIdsRequested = array_values(array_unique(array_filter(
                array_map('intval', (array) ($_POST['user_ids'] ?? [])),
                function ($id) { return $id > 0; }
            )));
            $entityIdsRequested = array_values(array_unique(array_filter(
                array_map('intval', (array) ($_POST['entity_ids'] ?? [])),
                function ($id) { return $id > 0; }
            )));
            foreach ($userIdsRequested as $userId) {
                if (!isset($users[$userId])) {
                    throw new RuntimeException('Nhân viên được chọn không tồn tại hoặc không còn hoạt động.');
                }
            }
            foreach ($entityIdsRequested as $entityId) {
                if (!isset($entities[$entityId])) {
                    throw new RuntimeException('Phòng ban được chọn nằm ngoài phạm vi Entity được phép truy cập.');
                }
            }
            $freeText = trim((string) ($_POST['object_text'] ?? ''));
            $freeObjects = [];
            if ($freeText !== '') {
                foreach (preg_split('/\R/u', $freeText) as $line) {
                    $line = trim($line);
                    if ($line !== '') {
                        if (mb_strlen($line, 'UTF-8') > 1000) {
                            throw new RuntimeException('Mỗi đối tượng nhập tự do không được vượt quá 1.000 ký tự.');
                        }
                        $freeObjects[] = $line;
                    }
                }
            }
            foreach ($assetIdsRequested as $assetId) {
                if (!isset($assets[$assetId])) {
                    throw new RuntimeException('Có tài sản được chọn nằm ngoài snapshot hoặc ngoài phạm vi Entity bạn được phép truy cập.');
                }
            }

            if (!$DB->update('glpi_plugin_departmentassets_inventory_notes', [
                'note_text' => $noteText,
                'updated_by' => $currentUserId,
                'date_mod' => $now,
            ], ['id' => $noteId, 'inventories_id' => $inventoryId])) {
                throw new RuntimeException('Không cập nhật được nội dung ghi nhận: ' . $DB->error());
            }
            if (!$DB->delete('glpi_plugin_departmentassets_note_items', ['note_id' => $noteId])) {
                throw new RuntimeException('Không cập nhật được danh sách đối tượng liên quan: ' . $DB->error());
            }
            foreach ($assetIdsRequested as $assetId) {
                if (!$DB->insert('glpi_plugin_departmentassets_note_items', [
                    'note_id' => $noteId,
                    'object_type' => 'asset',
                    'object_id' => $assetId,
                    'object_label' => $assets[$assetId]['snapshot_name'],
                ])) {
                    throw new RuntimeException('Không lưu được tài sản liên quan: ' . $DB->error());
                }
            }
            foreach ($userIdsRequested as $userId) {
                if (!$DB->insert('glpi_plugin_departmentassets_note_items', [
                    'note_id' => $noteId,
                    'object_type' => 'user',
                    'object_id' => $userId,
                    'object_label' => $users[$userId],
                ])) {
                    throw new RuntimeException('Không lưu được nhân viên liên quan: ' . $DB->error());
                }
            }
            foreach ($entityIdsRequested as $entityId) {
                if (!$DB->insert('glpi_plugin_departmentassets_note_items', [
                    'note_id' => $noteId,
                    'object_type' => 'entity',
                    'object_id' => $entityId,
                    'object_label' => $entities[$entityId],
                ])) {
                    throw new RuntimeException('Không lưu được phòng ban liên quan: ' . $DB->error());
                }
            }
            foreach ($freeObjects as $label) {
                if (!$DB->insert('glpi_plugin_departmentassets_note_items', [
                    'note_id' => $noteId,
                    'object_type' => 'text',
                    'object_id' => 0,
                    'object_label' => $label,
                ])) {
                    throw new RuntimeException('Không lưu được đối tượng nhập tự do: ' . $DB->error());
                }
            }
            if (!PluginDepartmentassetsInventory::log($inventoryId, 'post_note_updated', 'Cập nhật ý kiến phòng ban #' . $noteId . '.')) {
                throw new RuntimeException('Không ghi được nhật ký cập nhật ý kiến phòng ban.');
            }
            $operation = 'updated';
        } elseif (isset($_POST['delete_note'])) {
            $noteId = (int) ($_POST['note_id'] ?? 0);
            $note = $DB->request([
                'SELECT' => ['id', 'created_by', 'updated_by', 'record_type'],
                'FROM' => 'glpi_plugin_departmentassets_inventory_notes',
                'WHERE' => ['id' => $noteId, 'inventories_id' => $inventoryId],
                'LIMIT' => 1,
            ])->current();
            if (!$note || $note['record_type'] !== 'department_opinion' || !PluginDepartmentassetsPermission::canManageOwnPostInventoryNote(
                ((int) ($note['created_by'] ?? 0) > 0
                    ? (int) $note['created_by']
                    : (int) ($note['updated_by'] ?? 0)),
                (int) $inventory['entities_id'],
                !empty($accessibleSheets),
                (string) $inventory['status']
            )) {
                throw new RuntimeException('Chỉ người tạo ghi nhận mới được xóa ghi nhận này.');
            }
            if (!PluginDepartmentassetsInventory::log($inventoryId, 'post_note_deleted', 'Xóa ý kiến phòng ban #' . $noteId . '.')) {
                throw new RuntimeException('Không ghi được nhật ký xóa ý kiến phòng ban.');
            }
            if (!$DB->delete('glpi_plugin_departmentassets_note_items', ['note_id' => $noteId])
                || !$DB->delete('glpi_plugin_departmentassets_inventory_notes', [
                    'id' => $noteId,
                    'inventories_id' => $inventoryId,
                ])) {
                throw new RuntimeException('Không xóa được ý kiến phòng ban: ' . $DB->error());
            }
            $operation = 'deleted';
        } else {
            throw new RuntimeException('Không nhận diện được thao tác ý kiến phòng ban.');
        }

        $DB->commit();
        $transactionStarted = false;
        Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/post_inventory.php?id=' . $inventoryId . '&note=' . $operation);
    } catch (Throwable $e) {
        if ($transactionStarted) {
            $DB->rollBack();
        }
        Toolbox::logInFile('departmentassets', 'Post-inventory note operation failed: ' . $e->getMessage() . PHP_EOL);
        $message = $e->getMessage();
        $messageType = 'warning';
    }
}

if (isset($_GET['note'])) {
    $labels = [
        'created' => 'Đã tạo ý kiến phòng ban.',
        'updated' => 'Đã cập nhật ý kiến phòng ban.',
        'deleted' => 'Đã xóa ý kiến phòng ban.',
        'bm08_created' => 'Đã thêm vấn đề vào BM-08 Part II.',
        'bm08_updated' => 'Đã cập nhật vấn đề BM-08.',
        'bm08_deleted' => 'Đã xóa vấn đề BM-08.',
    ];
    $message = $labels[(string) $_GET['note']] ?? '';
    if ($message !== '') {
        $messageType = 'success';
    }
}

$notes = [];
$noteItems = [];
$bm08Issues = [];
foreach ($DB->request([
    'SELECT' => ['id', 'note_text', 'updated_by', 'date_mod'],
    'FROM' => 'glpi_plugin_departmentassets_inventory_notes',
    'WHERE' => ['inventories_id' => $inventoryId, 'record_type' => 'bm08_part2'],
    'ORDER' => 'id ASC',
]) as $issue) {
    $bm08Issues[(int) $issue['id']] = $issue;
}
foreach ($DB->request([
    'SELECT' => ['id', 'note_text', 'created_by', 'date_creation', 'updated_by', 'date_mod'],
    'FROM' => 'glpi_plugin_departmentassets_inventory_notes',
    'WHERE' => ['inventories_id' => $inventoryId, 'record_type' => 'department_opinion'],
    'ORDER' => 'date_mod DESC, id DESC',
]) as $note) {
    $notes[(int) $note['id']] = $note;
}
if ($notes) {
    foreach ($DB->request([
        'SELECT' => ['id', 'note_id', 'object_type', 'object_id', 'object_label'],
        'FROM' => 'glpi_plugin_departmentassets_note_items',
        'WHERE' => ['note_id' => array_keys($notes)],
        'ORDER' => 'id ASC',
    ]) as $item) {
        $noteItems[(int) $item['note_id']][] = $item;
    }
}

// Keep pre-1.0.26 BM-09 task records available as a read-only archive.
$legacyActions = [];
$legacyWhere = ['inventories_id' => $inventoryId];
if ($accessibleSheets) {
    $legacyWhere['sheets_id'] = array_keys($accessibleSheets);
}
foreach ($DB->request([
    'SELECT' => ['id', 'sheets_id', 'inventory_assets_id', 'action_text', 'assigned_to', 'status', 'due_date', 'completed_at', 'created_by', 'date_creation'],
    'FROM' => 'glpi_plugin_departmentassets_inventory_actions',
    'WHERE' => $legacyWhere,
    'ORDER' => 'id DESC',
]) as $legacyAction) {
    $legacyActions[] = $legacyAction;
}

$baseUrl = $CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/';
Html::header('Ghi nhận và xử lý (Part II - BM08/QT-TSCĐ)', $_SERVER['PHP_SELF'], 'tools', 'departmentassets_inventory');
echo "<div class='container-fluid'>";
echo "<div class='d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3'>";
echo "<div><h2>Ghi nhận và xử lý (Part II - BM08/QT-TSCĐ)</h2><div class='text-muted'>" . plugin_departmentassets_post_escape($inventory['code']) . " · " . plugin_departmentassets_post_escape($inventory['name']) . "</div></div>";
echo "<div class='d-flex gap-2'><button class='btn btn-outline-secondary' type='button' onclick='window.print()'>In Part II - BM08</button><a class='btn btn-outline-primary' href='" . plugin_departmentassets_post_escape($baseUrl . 'report.php?id=' . $inventoryId) . "'>Báo cáo kiểm kê</a><a class='btn btn-secondary' href='" . plugin_departmentassets_post_escape($baseUrl . 'inventory.php?id=' . $inventoryId) . "'>Quay lại đợt</a></div></div>";

if ($message !== '') {
    echo "<div class='alert alert-" . plugin_departmentassets_post_escape($messageType) . "'>" . plugin_departmentassets_post_escape($message) . "</div>";
}
echo "<div class='alert alert-info'>Ý kiến phòng ban được ghi nhận trong quá trình kiểm kê. Ban kiểm kê sử dụng các ý kiến này để biên tập nội dung BM-08 Part II. Khi đợt ở trạng thái Đã lập Báo cáo kiểm kê BM-08, toàn bộ nội dung được khóa.</div>";

echo "<div class='row g-3 mb-3'>";
foreach ([['Tài sản trong phạm vi xem', count($assets)], ['Đã tìm thấy', $presentCount], ['Không tìm thấy', $absentCount], ['Ý kiến phòng ban', count($notes)]] as $metric) {
    echo "<div class='col-6 col-xl-3'><div class='card h-100'><div class='card-body'><div class='text-muted'>" . plugin_departmentassets_post_escape($metric[0]) . "</div><div class='fs-4 fw-semibold'>" . (int) $metric[1] . "</div></div></div></div>";
}
echo "</div>";

if ($canAddNote) {
    echo "<div class='card mb-3'><div class='card-header'><strong>A. Ý kiến phòng ban</strong></div><div class='card-body'>";
    echo "<form method='post' class='post-note-form'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
    echo Html::hidden('inventory_id', ['value' => $inventoryId]);
    echo "<div class='mb-3'><label class='form-label'>Nội dung ý kiến (không bắt buộc)</label><textarea class='form-control' name='note_text' rows='3' maxlength='6000' placeholder='Nhập ý kiến hoặc vấn đề cần ghi nhận...'></textarea></div>";
    echo "<div class='row g-3'><div class='col-lg-7'><label class='form-label'>Chọn tài sản trong snapshot (có thể chọn nhiều)</label>";
    echo "<input type='search' class='form-control form-control-sm mb-2' data-asset-filter placeholder='Tìm theo tên, mã tài sản hoặc serial...'>";
    echo "<select class='form-select' name='asset_ids[]' multiple size='9' data-asset-select aria-label='Chọn nhiều tài sản trong snapshot'>";
    plugin_departmentassets_post_asset_options($assets, $accessibleSheets);
    echo "</select><div class='text-muted'>Danh sách chia theo phòng ban (Sheet). Giữ Ctrl hoặc Shift để chọn nhiều tài sản.</div><div class='mt-2' data-asset-snapshot-info><div class='text-muted'>Entity và Location theo snapshot sẽ hiển thị khi chọn tài sản.</div></div></div>";
    echo "<div class='col-lg-5'><label class='form-label'>Nhân viên liên quan (có thể chọn nhiều)</label><select class='form-select mb-3' name='user_ids[]' multiple size='5'>";
            foreach ($users as $userId => $userLabel) {
                echo "<option value='" . (int) $userId . "'>" . plugin_departmentassets_post_escape($userLabel) . "</option>";
            }
            echo "</select><label class='form-label'>Phòng ban liên quan khác (có thể chọn nhiều)</label><select class='form-select mb-3' name='entity_ids[]' multiple size='5'>";
            foreach ($entities as $entityId => $entityLabel) {
                echo "<option value='" . (int) $entityId . "'>" . plugin_departmentassets_post_escape($entityLabel) . "</option>";
            }
            echo "</select><label class='form-label'>Đối tượng khác (nhập tự do, không bắt buộc)</label><textarea class='form-control' name='object_text' rows='3' placeholder='Mỗi dòng một đối tượng nếu cần...'></textarea></div></div>";
    echo "<button class='btn btn-primary mt-3' name='create_note' value='1'>LƯU Ý KIẾN</button></form></div></div>";
} else {
    echo "<div class='alert alert-secondary'>Tài khoản hiện tại chưa được cấp quyền tạo ý kiến phòng ban.</div>";
}

echo "<div class='card mb-3'><div class='card-header'><strong>Danh sách ý kiến phòng ban</strong><span class='text-muted ms-2'>" . count($notes) . " ý kiến</span></div><div class='card-body'>";
if (!$notes) {
    echo "<div class='text-muted'>Chưa có ý kiến phòng ban.</div>";
} else {
    foreach ($notes as $noteId => $note) {
        $noteOwnerId = (int) ($note['created_by'] ?? 0);
        if ($noteOwnerId <= 0) {
            $noteOwnerId = (int) ($note['updated_by'] ?? 0);
        }
        $canEdit = PluginDepartmentassetsPermission::canManageOwnPostInventoryNote(
            $noteOwnerId,
            (int) $inventory['entities_id'],
            !empty($accessibleSheets),
            (string) $inventory['status']
        );
        echo "<article class='border rounded p-3 mb-3 post-note'>";
        echo "<div class='d-flex justify-content-between align-items-start gap-2 flex-wrap'><div><strong>Ý kiến #" . (int) $noteId . "</strong><div class='text-muted'>Người ghi: " . plugin_departmentassets_post_escape(plugin_departmentassets_post_user($noteOwnerId)) . " · " . plugin_departmentassets_post_escape($note['date_mod']) . "</div></div>";
        if ($canEdit) {
            echo "<span class='badge text-bg-light'>Bạn có thể chỉnh sửa ý kiến này</span>";
        }
        echo "</div>";
        echo "<div class='mt-3'>" . nl2br(plugin_departmentassets_post_escape($note['note_text'])) . "</div>";
        $items = $noteItems[$noteId] ?? [];
        if ($items) {
            echo "<div class='mt-3'><div class='text-muted mb-1'>Đối tượng liên quan</div><ul class='mb-0'>";
            foreach ($items as $item) {
                $prefixes = ['asset' => 'Tài sản: ', 'user' => 'Nhân viên: ', 'entity' => 'Phòng ban liên quan: '];
                $prefix = $prefixes[$item['object_type']] ?? '';
                echo "<li>" . plugin_departmentassets_post_escape($prefix . $item['object_label']) . "</li>";
            }
            echo "</ul></div>";
        }
        if ($canEdit) {
            $selectedAssets = [];
            $selectedUsers = [];
            $selectedEntities = [];
            $freeLabels = [];
            foreach ($items as $item) {
                if ($item['object_type'] === 'asset') {
                    $selectedAssets[] = (int) $item['object_id'];
                } elseif ($item['object_type'] === 'user') {
                    $selectedUsers[] = (int) $item['object_id'];
                } elseif ($item['object_type'] === 'entity') {
                    $selectedEntities[] = (int) $item['object_id'];
                } else {
                    $freeLabels[] = (string) $item['object_label'];
                }
            }
            echo "<details class='mt-3'><summary class='btn btn-sm btn-outline-secondary d-inline-block'>Sửa ý kiến của tôi</summary>";
            echo "<form method='post' class='mt-3'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
            echo Html::hidden('inventory_id', ['value' => $inventoryId]);
            echo Html::hidden('note_id', ['value' => (int) $noteId]);
            echo "<div class='mb-2'><label class='form-label'>Nội dung ghi chú (không bắt buộc)</label><textarea class='form-control' name='note_text' rows='3' maxlength='6000'>" . plugin_departmentassets_post_escape($note['note_text']) . "</textarea></div>";
            echo "<div class='row g-3'><div class='col-lg-7'><label class='form-label'>Tài sản snapshot liên quan</label>";
            echo "<input type='search' class='form-control form-control-sm mb-2' data-asset-filter placeholder='Tìm tài sản...'>";
            echo "<select class='form-select' name='asset_ids[]' multiple size='8' data-asset-select>";
            plugin_departmentassets_post_asset_options($assets, $accessibleSheets, $selectedAssets);
            echo "</select><div class='text-muted'>Entity và Location theo snapshot, chỉ đọc.</div><div class='mt-2' data-asset-snapshot-info></div></div><div class='col-lg-5'><label class='form-label'>Nhân viên liên quan (có thể chọn nhiều)</label><select class='form-select mb-3' name='user_ids[]' multiple size='5'>";
            foreach ($users as $userId => $userLabel) {
                $selected = in_array((int) $userId, $selectedUsers, true) ? ' selected' : '';
                echo "<option value='" . (int) $userId . "'" . $selected . ">" . plugin_departmentassets_post_escape($userLabel) . "</option>";
            }
            echo "</select><label class='form-label'>Phòng ban liên quan khác (có thể chọn nhiều)</label><select class='form-select mb-3' name='entity_ids[]' multiple size='5'>";
            foreach ($entities as $entityId => $entityLabel) {
                $selected = in_array((int) $entityId, $selectedEntities, true) ? ' selected' : '';
                echo "<option value='" . (int) $entityId . "'" . $selected . ">" . plugin_departmentassets_post_escape($entityLabel) . "</option>";
            }
            echo "</select><label class='form-label'>Đối tượng khác (nhập tự do)</label><textarea class='form-control' name='object_text' rows='3'>" . plugin_departmentassets_post_escape(implode("\n", $freeLabels)) . "</textarea></div></div>";
            echo "<div class='d-flex gap-2 mt-3'><button class='btn btn-primary btn-sm' name='update_note' value='1'>Lưu</button></form>";
            echo "<form method='post' onsubmit=\"return confirm('Xóa ghi chú này?');\">" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
            echo Html::hidden('inventory_id', ['value' => $inventoryId]);
            echo Html::hidden('note_id', ['value' => (int) $noteId]);
            echo "<button class='btn btn-outline-danger btn-sm' name='delete_note' value='1'>Xóa ý kiến</button></form></div>";
        }
        echo "</article>";
    }
}
echo "</div></div>";

echo "<div class='card mb-3'><div class='card-header'><strong>B. BM-08 Part II · Ghi nhận và xử lý</strong><span class='text-muted ms-2'>" . count($bm08Issues) . " vấn đề</span></div><div class='card-body'>";
echo "<div class='text-muted mb-3'>Mỗi vấn đề được lưu riêng. Không cần liên kết tài sản, nhân viên hoặc phòng ban; Ban kiểm kê tự tổng hợp nội dung từ các ý kiến phòng ban.</div>";
if ($canEditBm08) {
    echo "<form method='post' class='mb-4'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
    echo Html::hidden('inventory_id', ['value' => $inventoryId]);
    echo "<label class='form-label'>Thêm vấn đề mới</label>";
    echo "<textarea class='form-control' name='bm08_issue_text' rows='4' maxlength='20000' required placeholder='Nhập một vấn đề cần ghi nhận và xử lý...'></textarea>";
    echo "<button class='btn btn-primary mt-3' name='create_bm08_issue' value='1'>THÊM VẤN ĐỀ</button></form>";
}
if (!$bm08Issues) {
    echo "<div class='text-muted'>Chưa có vấn đề nào trong BM-08 Part II.</div>";
} else {
    $issueNumber = 0;
    foreach ($bm08Issues as $issueId => $issue) {
        $issueNumber++;
        echo "<article class='border rounded p-3 mb-3'>";
        echo "<div class='d-flex justify-content-between align-items-center gap-2 flex-wrap'><strong>Vấn đề #" . $issueNumber . "</strong>";
        echo "<span class='text-muted'>Cập nhật: " . plugin_departmentassets_post_escape(plugin_departmentassets_post_user($issue['updated_by'])) . " · " . plugin_departmentassets_post_escape($issue['date_mod'] ?: '—') . "</span></div>";
        if ($canEditBm08) {
            echo "<form method='post' class='mt-3'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
            echo Html::hidden('inventory_id', ['value' => $inventoryId]);
            echo Html::hidden('issue_id', ['value' => (int) $issueId]);
            echo "<textarea class='form-control' name='bm08_issue_text' rows='4' maxlength='20000' required>" . plugin_departmentassets_post_escape($issue['note_text']) . "</textarea>";
            echo "<div class='d-flex gap-2 mt-2'><button class='btn btn-primary btn-sm' name='update_bm08_issue' value='1'>LƯU VẤN ĐỀ</button>";
            echo "<button class='btn btn-outline-danger btn-sm' name='delete_bm08_issue' value='1' formnovalidate onclick=\"return confirm('Xóa vấn đề BM-08 này?');\">XÓA VẤN ĐỀ</button></div></form>";
        } else {
            echo "<div class='mt-3'>" . nl2br(plugin_departmentassets_post_escape($issue['note_text'])) . "</div>";
        }
        echo "</article>";
    }
}
if (!$canEditBm08) {
    if (!$canEditData) {
        echo "<div class='text-muted mt-2'>Đợt đã khóa; nội dung chỉ được xem và xuất báo cáo.</div>";
    } else {
        echo "<div class='text-muted mt-2'>Chỉ tài khoản có quyền quản lý đợt kiểm kê được biên tập nội dung này.</div>";
    }
}
echo "</div></div>";

if ($legacyActions) {
    echo "<details class='card mb-3'><summary class='card-header'><strong>Dữ liệu BM-09 cũ (chỉ đọc)</strong><span class='text-muted ms-2'>" . count($legacyActions) . " bản ghi giao việc trước phiên bản 1.0.26</span></summary>";
    echo "<div class='table-responsive'><table class='table table-sm table-striped mb-0'><thead><tr><th>Phòng ban</th><th>Tài sản</th><th>Nội dung cũ</th><th>Người nhận</th><th>Hạn xử lý</th><th>Trạng thái cũ</th><th>Người tạo</th><th>Ngày tạo</th></tr></thead><tbody>";
    foreach ($legacyActions as $legacyAction) {
        $legacyAsset = $assets[(int) $legacyAction['inventory_assets_id']] ?? null;
        $legacyStatus = ['open' => 'Chưa thực hiện', 'in_progress' => 'Đang thực hiện', 'completed' => 'Hoàn tất'];
        echo "<tr><td>" . plugin_departmentassets_post_escape($accessibleSheets[(int) $legacyAction['sheets_id']]['name'] ?? '—') . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($legacyAsset['snapshot_name'] ?? '—') . "</td>";
        echo "<td>" . nl2br(plugin_departmentassets_post_escape($legacyAction['action_text'])) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape(plugin_departmentassets_post_user($legacyAction['assigned_to'])) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($legacyAction['due_date'] ?: '—') . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($legacyStatus[$legacyAction['status']] ?? $legacyAction['status']) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape(plugin_departmentassets_post_user($legacyAction['created_by'])) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($legacyAction['date_creation']) . "</td></tr>";
    }
    echo "</tbody></table></div></details>";
}

echo "<div class='card mb-3 post-inventory-reconciliation'><div class='card-header'><strong>Đối chiếu tài sản theo sổ sách và kết quả thực tế</strong></div>";
echo "<div class='table-responsive'><table class='table table-sm table-striped table-hover mb-0 departmentassets-tree-table'><thead><tr>";
echo "<th>STT</th><th>Loại</th><th>Phòng ban / Sheet</th><th>Tên tài sản</th><th>Cấu hình/Thông số</th><th>Serial</th><th>Mã tài sản</th><th>Kết quả</th><th>Ghi chú</th></tr></thead>";
echo plugin_departmentassets_post_asset_table_rows($assets, $snapshotRelations, function ($asset) use ($accessibleSheets) {
    $sheetName = plugin_departmentassets_post_sheet_label($accessibleSheets[(int) $asset['sheets_id']]['name'] ?? '—');
    $itemType = plugin_departmentassets_localized_itemtype_name($asset['itemtype']);
    $html = "<td>" . plugin_departmentassets_post_escape($itemType) . "</td>";
    $html .= "<td>" . plugin_departmentassets_post_escape($sheetName) . "</td>";
    $assetUrl = PluginDepartmentassetsAsset::getAssetUrl($asset['itemtype'], $asset['items_id']);
    $assetName = plugin_departmentassets_post_escape($asset['snapshot_name']);
    $assetNameHtml = $assetUrl !== ''
        ? "<a href='" . htmlspecialchars($assetUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "'>" . $assetName . "</a>"
        : $assetName;
    $html .= "<td><strong>" . $assetNameHtml . "</strong></td>";
    $html .= "<td style='white-space:normal;overflow-wrap:anywhere;word-break:break-word;'>"
        . nl2br(plugin_departmentassets_post_escape(plugin_departmentassets_post_format_configuration($asset['configuration'] ?: '—')))
        . "</td>";
    $html .= "<td>" . plugin_departmentassets_post_escape($asset['snapshot_serial'] ?: '—') . "</td>";
    $html .= "<td>" . plugin_departmentassets_post_escape($asset['snapshot_otherserial'] ?: '—') . "</td>";
    $html .= "<td>" . ((int) $asset['is_present'] === 1 ? 'Có' : '<span class="text-danger">Không</span>') . "</td>";
    $html .= "<td>" . nl2br(plugin_departmentassets_post_escape($asset['note'] ?: '—')) . "</td>";
    return $html;
});
echo "</table></div></div>";


echo "</div><br/><br/><br/><br/>";
echo <<<'HTML'
<style>
.post-inventory-reconciliation .table-responsive { max-height: 800px; overflow-y: auto; overflow-x: auto; }
.post-inventory-reconciliation thead th { position: sticky; top: 0; z-index: 2; background: var(--bs-table-bg, #fff); }
.post-note-form select, .post-note select { min-height: 12rem; }
.departmentassets-tree-toggle { border: 0; background: transparent; padding: 0 2px; cursor: pointer; color: inherit; font-weight: 700; }
.departmentassets-tree-indent { display: inline-block; padding-left: 8px; color: var(--bs-secondary-color, #6c757d); }
.departmentassets-tree-number { white-space: nowrap; }
.departmentassets-tree-table tr[hidden] { display: none !important; }
@media print {
    #header, .navbar, .page-header, .btn, form, details:not(.departmentassets-asset-tree-node) { display: none !important; }
    body { background: #fff !important; }
    .container-fluid { width: 100% !important; max-width: none !important; }
    .card, .post-note { border: 1px solid #bbb !important; break-inside: avoid; }
    .table-responsive { overflow: visible !important; max-height: none !important; }
    .departmentassets-tree-table tr[hidden] { display: table-row !important; }
    table { font-size: 9pt !important; }
}
</style>
<script>
document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-tree-toggle]');
    if (!button) return;
    var key = button.getAttribute('data-tree-toggle');
    var expanded = button.getAttribute('aria-expanded') === 'true';
    document.querySelectorAll('.departmentassets-tree-table [data-tree-parent="' + key + '"]').forEach(function (row) { row.hidden = expanded; });
    button.setAttribute('aria-expanded', expanded ? 'false' : 'true');
    button.textContent = expanded ? '▼' : '▲';
    button.setAttribute('aria-label', expanded ? 'Mở thiết bị liên kết' : 'Thu gọn thiết bị liên kết');
});
</script>
<script>
document.querySelectorAll('[data-asset-select]').forEach(function (select) {
    var form = select.closest('form');
    var info = form ? form.querySelector('[data-asset-snapshot-info]') : null;
    if (!info) return;
    function renderSnapshotInfo() {
        var selected = Array.prototype.filter.call(select.options, function (option) { return option.selected; });
        info.innerHTML = '';
        if (!selected.length) {
            info.textContent = 'Chưa chọn tài sản.';
            return;
        }
        selected.forEach(function (option) {
            var row = document.createElement('div');
            row.className = 'text-muted';
            row.textContent = option.textContent + ' — Entity: ' + (option.getAttribute('data-entity') || '—')
                + ' · Location (ID snapshot ' + (option.getAttribute('data-location-id') || '0') + '): ' + (option.getAttribute('data-location') || '—');
            info.appendChild(row);
        });
    }
    select.addEventListener('change', renderSnapshotInfo);
    renderSnapshotInfo();
});
document.querySelectorAll('[data-asset-filter]').forEach(function (filter) {
    var form = filter.closest('form');
    var select = form ? form.querySelector('[data-asset-select]') : null;
    if (!select) return;
    filter.addEventListener('input', function () {
        var term = filter.value.trim().toLocaleLowerCase();
        Array.prototype.forEach.call(select.querySelectorAll('optgroup'), function (group) {
            var visible = 0;
            Array.prototype.forEach.call(group.querySelectorAll('option'), function (option) {
                var show = !term || option.textContent.toLocaleLowerCase().indexOf(term) !== -1;
                option.hidden = !show;
                if (show) visible++;
            });
            group.hidden = visible === 0;
        });
    });
});
</script>
HTML;
Html::footer();
