<?php
include('../../../inc/includes.php');
require_once __DIR__ . '/../inc/inventory.class.php';
require_once __DIR__ . '/../inc/permission.class.php';
Session::checkCentralAccess();

if (!PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::RIGHT_VIEW)) {
    Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
}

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
    $value = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $parts = preg_split('/\s*>\s*/u', $value);
    $label = trim((string) end($parts));
    return $label !== '' ? $label : '—';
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
            echo "<option value='" . (int) $assetId . "'" . $selected . ">"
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
if ($inventory['status'] !== 'closed') {
    Html::displayErrorAndDie('Ghi nhận sau kiểm kê chỉ khả dụng sau khi đợt đã được chốt.');
}

$canAddNote = PluginDepartmentassetsPermission::canCreatePostInventoryNote(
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
        'SELECT' => ['id', 'sheets_id', 'itemtype', 'snapshot_name', 'snapshot_serial', 'snapshot_otherserial', 'snapshot_json'],
        'FROM' => 'glpi_plugin_departmentassets_inventory_assets',
        'WHERE' => [
            'inventories_id' => $inventoryId,
            'sheets_id' => array_keys($accessibleSheets),
        ],
        'ORDER' => 'sheets_id ASC, snapshot_name ASC',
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

        if (isset($_POST['create_note'])) {
            if (!$canAddNote) {
                throw new RuntimeException('Bạn không có quyền tạo ghi nhận BM-09.');
            }
            $noteText = trim((string) ($_POST['note_text'] ?? ''));
            if ($noteText === '' || mb_strlen($noteText, 'UTF-8') > 6000) {
                throw new RuntimeException('Nội dung ghi nhận phải có từ 1 đến 6.000 ký tự.');
            }

            $assetIdsRequested = array_values(array_unique(array_filter(
                array_map('intval', (array) ($_POST['asset_ids'] ?? [])),
                function ($id) { return $id > 0; }
            )));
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
                'created_by' => $currentUserId,
                'date_creation' => $now,
                'updated_by' => $currentUserId,
                'date_mod' => $now,
            ])) {
                throw new RuntimeException('Không tạo được ghi nhận BM-09: ' . $DB->error());
            }
            $noteId = (int) $DB->insertId();
            if ($noteId <= 0) {
                throw new RuntimeException('Không lấy được ID ghi nhận BM-09.');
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
                'Tạo ghi nhận BM-09 #' . $noteId . ' (' . count($assetIdsRequested) . ' tài sản, ' . count($freeObjects) . ' đối tượng nhập tự do).'
            )) {
                throw new RuntimeException('Không ghi được nhật ký tạo BM-09.');
            }
            $operation = 'created';
        } elseif (isset($_POST['update_note'])) {
            $noteId = (int) ($_POST['note_id'] ?? 0);
            $note = $DB->request([
                'SELECT' => ['id', 'created_by'],
                'FROM' => 'glpi_plugin_departmentassets_inventory_notes',
                'WHERE' => ['id' => $noteId, 'inventories_id' => $inventoryId],
                'LIMIT' => 1,
            ])->current();
            if (!$note || !PluginDepartmentassetsPermission::canEditOwnPostInventoryNote(
                (int) ($note['created_by'] ?? 0),
                (int) $inventory['entities_id'],
                !empty($accessibleSheets)
            )) {
                throw new RuntimeException('Chỉ người tạo ghi nhận mới được sửa ghi nhận này.');
            }

            $noteText = trim((string) ($_POST['note_text'] ?? ''));
            if ($noteText === '' || mb_strlen($noteText, 'UTF-8') > 6000) {
                throw new RuntimeException('Nội dung ghi nhận phải có từ 1 đến 6.000 ký tự.');
            }
            $assetIdsRequested = array_values(array_unique(array_filter(
                array_map('intval', (array) ($_POST['asset_ids'] ?? [])),
                function ($id) { return $id > 0; }
            )));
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
            if (!PluginDepartmentassetsInventory::log($inventoryId, 'post_note_updated', 'Cập nhật ghi nhận BM-09 #' . $noteId . '.')) {
                throw new RuntimeException('Không ghi được nhật ký cập nhật BM-09.');
            }
            $operation = 'updated';
        } elseif (isset($_POST['delete_note'])) {
            $noteId = (int) ($_POST['note_id'] ?? 0);
            $note = $DB->request([
                'SELECT' => ['id', 'created_by'],
                'FROM' => 'glpi_plugin_departmentassets_inventory_notes',
                'WHERE' => ['id' => $noteId, 'inventories_id' => $inventoryId],
                'LIMIT' => 1,
            ])->current();
            if (!$note || !PluginDepartmentassetsPermission::canEditOwnPostInventoryNote(
                (int) ($note['created_by'] ?? 0),
                (int) $inventory['entities_id'],
                !empty($accessibleSheets)
            )) {
                throw new RuntimeException('Chỉ người tạo ghi nhận mới được xóa ghi nhận này.');
            }
            if (!PluginDepartmentassetsInventory::log($inventoryId, 'post_note_deleted', 'Xóa ghi nhận BM-09 #' . $noteId . '.')) {
                throw new RuntimeException('Không ghi được nhật ký xóa BM-09.');
            }
            if (!$DB->delete('glpi_plugin_departmentassets_note_items', ['note_id' => $noteId])
                || !$DB->delete('glpi_plugin_departmentassets_inventory_notes', [
                    'id' => $noteId,
                    'inventories_id' => $inventoryId,
                ])) {
                throw new RuntimeException('Không xóa được ghi nhận BM-09: ' . $DB->error());
            }
            $operation = 'deleted';
        } else {
            throw new RuntimeException('Không nhận diện được thao tác BM-09.');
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
        'created' => 'Đã tạo ghi nhận BM-09.',
        'updated' => 'Đã cập nhật ghi nhận BM-09.',
        'deleted' => 'Đã xóa ghi nhận BM-09.',
    ];
    $message = $labels[(string) $_GET['note']] ?? '';
    if ($message !== '') {
        $messageType = 'success';
    }
}

$notes = [];
$noteItems = [];
foreach ($DB->request([
    'SELECT' => ['id', 'note_text', 'created_by', 'date_creation', 'updated_by', 'date_mod'],
    'FROM' => 'glpi_plugin_departmentassets_inventory_notes',
    'WHERE' => ['inventories_id' => $inventoryId],
    'ORDER' => 'date_creation DESC, id DESC',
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
Html::header('Ghi nhận sau kiểm kê', $_SERVER['PHP_SELF'], 'tools', 'departmentassets_inventory');
echo "<div class='container-fluid'>";
echo "<div class='d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3'>";
echo "<div><h2>Ghi nhận sau kiểm kê (BM-09)</h2><div class='text-muted'>" . plugin_departmentassets_post_escape($inventory['code']) . " · " . plugin_departmentassets_post_escape($inventory['name']) . "</div></div>";
echo "<div class='d-flex gap-2'><button class='btn btn-outline-secondary' type='button' onclick='window.print()'>In BM-09</button><a class='btn btn-outline-primary' href='" . plugin_departmentassets_post_escape($baseUrl . 'report.php?id=' . $inventoryId) . "'>Báo cáo kiểm kê</a><a class='btn btn-secondary' href='" . plugin_departmentassets_post_escape($baseUrl . 'inventory.php?id=' . $inventoryId) . "'>Quay lại đợt</a></div></div>";

if ($message !== '') {
    echo "<div class='alert alert-" . plugin_departmentassets_post_escape($messageType) . "'>" . plugin_departmentassets_post_escape($message) . "</div>";
}
echo "<div class='alert alert-info'>Đợt đã chốt lúc " . plugin_departmentassets_post_escape($inventory['closed_at'] ?: '—') . ". Snapshot và BM-08 không thay đổi. BM-09 là ghi chú quản lý sau kiểm kê; nội dung này không tạo hoặc giao công việc.</div>";

echo "<div class='row g-3 mb-3'>";
foreach ([['Tài sản trong phạm vi xem', count($assets)], ['Đã tìm thấy', $presentCount], ['Không tìm thấy', $absentCount], ['Ghi nhận BM-09', count($notes)]] as $metric) {
    echo "<div class='col-6 col-xl-3'><div class='card h-100'><div class='card-body'><div class='text-muted'>" . plugin_departmentassets_post_escape($metric[0]) . "</div><div class='fs-4 fw-semibold'>" . (int) $metric[1] . "</div></div></div></div>";
}
echo "</div>";

if ($canAddNote) {
    echo "<div class='card mb-3'><div class='card-header'><strong>Thêm ghi nhận</strong></div><div class='card-body'>";
    echo "<form method='post' class='post-note-form'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
    echo Html::hidden('inventory_id', ['value' => $inventoryId]);
    echo "<div class='mb-3'><label class='form-label'>Nội dung ghi nhận</label><textarea class='form-control' name='note_text' rows='3' maxlength='6000' required placeholder='Nhập nhận xét, vấn đề cần lưu ý hoặc nội dung cần xem xét sau kiểm kê...'></textarea></div>";
    echo "<div class='row g-3'><div class='col-lg-7'><label class='form-label'>Chọn tài sản trong snapshot (có thể chọn nhiều)</label>";
    echo "<input type='search' class='form-control form-control-sm mb-2' data-asset-filter placeholder='Tìm theo tên, mã tài sản hoặc serial...'>";
    echo "<select class='form-select' name='asset_ids[]' multiple size='9' data-asset-select aria-label='Chọn nhiều tài sản trong snapshot'>";
    plugin_departmentassets_post_asset_options($assets, $accessibleSheets);
    echo "</select><small class='form-text text-muted'>Danh sách được chia theo phòng ban (Sheet). Giữ Ctrl hoặc Shift để chọn nhiều tài sản.</small></div>";
    echo "<div class='col-lg-5'><label class='form-label'>Đối tượng khác (nhập tự do)</label><textarea class='form-control' name='object_text' rows='5' placeholder=\"Mỗi dòng là một đối tượng, ví dụ:\\nPhòng Kế toán\\nNguyễn Văn A\\nBàn nhỏ góc cầu thang P. Kế toán\"></textarea><small class='form-text text-muted'>Không cần chọn từ danh mục GLPI. Có thể để trống.</small></div></div>";
    echo "<button class='btn btn-primary mt-3' name='create_note' value='1'>LƯU GHI NHẬN</button></form></div></div>";
} else {
    echo "<div class='alert alert-secondary'>Tài khoản hiện tại có quyền xem trong phạm vi Entity nhưng chưa được cấp quyền tạo ghi nhận BM-09.</div>";
}

echo "<div class='card mb-3'><div class='card-header'><strong>Danh sách ghi nhận BM-09</strong><span class='text-muted ms-2'>" . count($notes) . " ghi nhận</span></div><div class='card-body'>";
if (!$notes) {
    echo "<div class='text-muted'>Chưa có ghi nhận sau kiểm kê.</div>";
} else {
    foreach ($notes as $noteId => $note) {
        $isOwner = (int) $note['created_by'] === $currentUserId;
        $canEdit = PluginDepartmentassetsPermission::canEditOwnPostInventoryNote(
            (int) $note['created_by'],
            (int) $inventory['entities_id'],
            !empty($accessibleSheets)
        );
        echo "<article class='border rounded p-3 mb-3 post-note'>";
        echo "<div class='d-flex justify-content-between align-items-start gap-2 flex-wrap'><div><strong>Ghi nhận #" . (int) $noteId . "</strong><div class='small text-muted'>Người ghi: " . plugin_departmentassets_post_escape(plugin_departmentassets_post_user($note['created_by'])) . " · " . plugin_departmentassets_post_escape($note['date_creation']) . "</div></div>";
        if ($canEdit) {
            echo "<span class='badge text-bg-light'>Bạn là người tạo</span>";
        }
        echo "</div>";
        echo "<div class='mt-3'>" . nl2br(plugin_departmentassets_post_escape($note['note_text'])) . "</div>";
        $items = $noteItems[$noteId] ?? [];
        if ($items) {
            echo "<div class='mt-3'><div class='small text-muted mb-1'>Đối tượng liên quan</div><ul class='mb-0'>";
            foreach ($items as $item) {
                $prefix = $item['object_type'] === 'asset' ? 'Tài sản snapshot: ' : '';
                echo "<li>" . plugin_departmentassets_post_escape($prefix . $item['object_label']) . "</li>";
            }
            echo "</ul></div>";
        }
        if ($canEdit) {
            $selectedAssets = [];
            $freeLabels = [];
            foreach ($items as $item) {
                if ($item['object_type'] === 'asset') {
                    $selectedAssets[] = (int) $item['object_id'];
                } else {
                    $freeLabels[] = (string) $item['object_label'];
                }
            }
            echo "<details class='mt-3'><summary class='btn btn-sm btn-outline-secondary d-inline-block'>Sửa ghi nhận của tôi</summary>";
            echo "<form method='post' class='mt-3'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
            echo Html::hidden('inventory_id', ['value' => $inventoryId]);
            echo Html::hidden('note_id', ['value' => (int) $noteId]);
            echo "<div class='mb-2'><label class='form-label'>Nội dung ghi nhận</label><textarea class='form-control' name='note_text' rows='3' maxlength='6000' required>" . plugin_departmentassets_post_escape($note['note_text']) . "</textarea></div>";
            echo "<div class='row g-3'><div class='col-lg-7'><label class='form-label'>Tài sản snapshot liên quan</label>";
            echo "<input type='search' class='form-control form-control-sm mb-2' data-asset-filter placeholder='Tìm tài sản...'>";
            echo "<select class='form-select' name='asset_ids[]' multiple size='8' data-asset-select>";
            plugin_departmentassets_post_asset_options($assets, $accessibleSheets, $selectedAssets);
            echo "</select></div><div class='col-lg-5'><label class='form-label'>Đối tượng nhập tự do (mỗi dòng một mục)</label><textarea class='form-control' name='object_text' rows='5'>" . plugin_departmentassets_post_escape(implode("\n", $freeLabels)) . "</textarea></div></div>";
            echo "<div class='d-flex gap-2 mt-3'><button class='btn btn-primary btn-sm' name='update_note' value='1'>Lưu thay đổi</button></form>";
            echo "<form method='post' onsubmit=\"return confirm('Xóa ghi nhận này?');\">" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
            echo Html::hidden('inventory_id', ['value' => $inventoryId]);
            echo Html::hidden('note_id', ['value' => (int) $noteId]);
            echo "<button class='btn btn-outline-danger btn-sm' name='delete_note' value='1'>Xóa ghi nhận</button></form></div>";
        }
        echo "</article>";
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

echo "<div class='card mb-3 post-inventory-reconciliation'><div class='card-header'><strong>Đối chiếu snapshot và kết quả thực tế</strong></div><div class='table-responsive'><table class='table table-striped table-hover mb-0' style='min-width:1050px'><thead><tr><th>Phòng ban</th><th>Loại</th><th>Tên tài sản</th><th>Cấu hình/Thông số</th><th>Serial</th><th>Mã tài sản (ezBook)</th><th>Kết quả</th><th>Ghi chú</th></tr></thead><tbody>";
if (!$assets) {
    echo "<tr><td colspan='8' class='text-center text-muted'>Không có tài sản trong phạm vi được phép xem.</td></tr>";
} else {
    foreach ($assets as $asset) {
        $sheetName = plugin_departmentassets_post_sheet_label($accessibleSheets[(int) $asset['sheets_id']]['name'] ?? '—');
        echo "<tr><td>" . plugin_departmentassets_post_escape($sheetName) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($asset['itemtype']) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($asset['snapshot_name']) . "</td>";
        echo "<td>" . nl2br(plugin_departmentassets_post_escape($asset['configuration'] ?: '—')) . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($asset['snapshot_serial'] ?: '—') . "</td>";
        echo "<td>" . plugin_departmentassets_post_escape($asset['snapshot_otherserial'] ?: '—') . "</td>";
        echo "<td>" . ((int) $asset['is_present'] === 1 ? 'Có' : '<strong class="text-danger">Không tìm thấy</strong>') . "</td>";
        echo "<td>" . nl2br(plugin_departmentassets_post_escape($asset['note'] ?: '—')) . "</td></tr>";
    }
}
echo "</tbody></table></div></div>";

echo "</div><br/><br/><br/><br/>";
echo <<<'HTML'
<style>
.post-inventory-reconciliation .table-responsive { max-height: 800px; overflow-y: auto; overflow-x: auto; }
.post-inventory-reconciliation .table-responsive thead th { position: sticky; top: 0; z-index: 2; background: var(--bs-table-bg, #fff); }
.post-note-form select, .post-note select { min-height: 12rem; }
@media print {
    #header, .navbar, .page-header, .btn, form, details { display: none !important; }
    body { background: #fff !important; }
    .container-fluid { width: 100% !important; max-width: none !important; }
    .card, .post-note { border: 1px solid #bbb !important; break-inside: avoid; }
    .table-responsive { overflow: visible !important; max-height: none !important; }
    table { font-size: 9pt !important; }
}
</style>
<script>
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
