<?php
include('../../../inc/includes.php');
Session::checkCentralAccess();
require_once __DIR__ . '/../inc/inventory.class.php';
require_once __DIR__ . '/../inc/localization.class.php';
require_once __DIR__ . '/../inc/permission.class.php';
global $DB, $CFG_GLPI;

$isAjaxRequest = isset($_SERVER['HTTP_X_REQUESTED_WITH'])
    && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';

function plugin_departmentassets_review_format_configuration($value)
{
    return preg_replace('/\\s*;\\s*/u', ";\n", (string) $value);
}

function plugin_departmentassets_review_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function plugin_departmentassets_review_entity_leaf($entityId)
{
    $name = (string) Dropdown::getDropdownName('glpi_entities', (int) $entityId);
    for ($i = 0; $i < 3; $i++) {
        $decoded = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $name) {
            break;
        }
        $name = $decoded;
    }
    $parts = explode('>', $name);
    return trim((string) end($parts));
}

$inventoryId = (int) ($_GET['id'] ?? $_POST['inventory_id'] ?? 0);
$preview = PluginDepartmentassetsInventory::getDraftPreview($inventoryId);
if (!$preview) {
    Html::displayNotFoundError();
    exit;
}

if (!PluginDepartmentassetsPermission::canManageInventory((int) $preview['inventory']['entities_id'])) {
    Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
}

$message = '';
$messageType = 'info';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['exclude_asset']) || isset($_POST['restore_asset'])) {
        $exclude = isset($_POST['exclude_asset']);
        $ok = PluginDepartmentassetsInventory::updateDraftExclusion(
            $inventoryId,
            'asset',
            (string) ($_POST['itemtype'] ?? ''),
            (int) ($_POST['items_id'] ?? 0),
            0,
            (string) ($_POST['reason'] ?? ''),
            $exclude
        );
        if ($ok) {
            if ($isAjaxRequest) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => true, 'message' => $exclude ? 'Đã loại tài sản khỏi phạm vi.' : 'Đã khôi phục tài sản vào phạm vi.']);
                exit;
            }
            Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/review.php?id=' . $inventoryId);
        }
        $message = 'Không lưu được thay đổi. Hãy kiểm tra đợt vẫn ở trạng thái Nháp, quyền quản lý và lý do loại trừ.';
        $messageType = 'danger';
    } elseif (isset($_POST['exclude_sheet']) || isset($_POST['restore_sheet'])) {
        $exclude = isset($_POST['exclude_sheet']);
        $ok = PluginDepartmentassetsInventory::updateDraftExclusion(
            $inventoryId,
            'sheet',
            '',
            0,
            (int) ($_POST['entities_id'] ?? -1),
            (string) ($_POST['reason'] ?? ''),
            $exclude
        );
        if ($ok) {
            if ($isAjaxRequest) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['success' => true, 'message' => $exclude ? 'Đã loại Sheet khỏi phạm vi.' : 'Đã khôi phục Sheet vào phạm vi.']);
                exit;
            }
            Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/review.php?id=' . $inventoryId);
        }
        $message = 'Không lưu được thay đổi Sheet. Hãy kiểm tra trạng thái Nháp và lý do thao tác.';
        $messageType = 'danger';
    } elseif (isset($_POST['create_snapshot'])) {
        if ((int) $preview['unresolved_denied_count'] > 0 || empty($preview['assets'])) {
            $message = 'Chưa thể tạo Snapshot: cần xử lý quyền đọc tài sản hoặc phạm vi không có tài sản được đưa vào.';
            $messageType = 'danger';
        } else {
            $unresolved = [];
            foreach ($preview['conflicts'] as $conflict) {
                $computerKey = 'Computer:' . (int) $conflict['computer_id'];
                $linkedKey = $conflict['itemtype'] . ':' . (int) $conflict['items_id'];
                $computerExcluded = isset($preview['excluded_assets'][$computerKey])
                    || isset($preview['excluded_sheets'][(int) $conflict['computer_entity']]);
                $linkedExcluded = isset($preview['excluded_assets'][$linkedKey])
                    || isset($preview['excluded_sheets'][(int) $conflict['asset_entity']]);
                if (!$computerExcluded && !$linkedExcluded) {
                    $unresolved[] = $conflict;
                }
            }
            $included = 0;
            foreach ($preview['entities'] as $entity) {
                $sheetExcluded = isset($preview['excluded_sheets'][(int) $entity['entities_id']]);
                if (!$sheetExcluded) $included += (int) $entity['included'];
            }
            if ($unresolved) {
                $message = 'Chưa thể tạo Snapshot: còn ' . count($unresolved) . ' quan hệ máy tính–thiết bị ngoại vi khác Entity chưa được xử lý.';
                $messageType = 'danger';
            } elseif ($included <= 0) {
                $message = 'Chưa thể tạo Snapshot vì không còn tài sản nào trong phạm vi được duyệt.';
                $messageType = 'danger';
            } elseif (PluginDepartmentassetsInventory::createSnapshot($inventoryId, (string) ($_POST['scope_hash'] ?? ''))) {
                Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/inventory.php?id=' . $inventoryId);
            } else {
                $message = 'Tạo Snapshot thất bại. Dữ liệu Draft vẫn được giữ nguyên; kiểm tra nhật ký GLPI để biết nguyên nhân.';
                $messageType = 'danger';
            }
        }
    }
}

if ($isAjaxRequest && $_SERVER['REQUEST_METHOD'] === 'POST') {
    http_response_code(400);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'success' => false,
        'message' => $message !== '' ? $message : 'Không thể cập nhật phạm vi kiểm kê.',
    ]);
    exit;
}

$preview = PluginDepartmentassetsInventory::getDraftPreview($inventoryId);
if (!$preview) {
    Html::displayNotFoundError();
    exit;
}
$unresolvedConflicts = [];
foreach ($preview['conflicts'] as $conflict) {
    $computerKey = 'Computer:' . (int) $conflict['computer_id'];
    $linkedKey = $conflict['itemtype'] . ':' . (int) $conflict['items_id'];
    $computerExcluded = isset($preview['excluded_assets'][$computerKey])
        || isset($preview['excluded_sheets'][(int) $conflict['computer_entity']]);
    $linkedExcluded = isset($preview['excluded_assets'][$linkedKey])
        || isset($preview['excluded_sheets'][(int) $conflict['asset_entity']]);
    if (!$computerExcluded && !$linkedExcluded) $unresolvedConflicts[] = $conflict;
}
$totalAssets = 0;
$totalIncluded = 0;
$totalExcluded = 0;
$totalDenied = 0;
foreach ($preview['entities'] as $entity) {
    $totalAssets += (int) $entity['assets'];
    $totalIncluded += (int) $entity['included'];
    $totalExcluded += (int) $entity['excluded'];
    $totalDenied += (int) $entity['denied'] + (int) ($entity['auto_unreadable'] ?? 0);
}
$canSnapshot = (int) $preview['unresolved_denied_count'] === 0
    && $totalIncluded > 0 && !$unresolvedConflicts;

Html::header('Rà soát phạm vi kiểm kê', $_SERVER['PHP_SELF'], 'tools', 'departmentassets_inventory');
echo "<div class='container-fluid'>";
echo "<div class='d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3'><div><h2>Rà soát phạm vi kiểm kê</h2><div class='text-muted'>" . plugin_departmentassets_review_escape($preview['inventory']['code'] . ' · ' . $preview['inventory']['name']) . "</div></div><div class='d-flex gap-2'><a class='btn btn-success' href='draft_export.php?id=" . $inventoryId . "'>Xuất danh sách dự kiến</a><a class='btn btn-secondary' href='inventory.php?id=" . $inventoryId . "'>Chi tiết đợt</a></div></div>";
if ($message !== '') echo "<div class='alert alert-" . plugin_departmentassets_review_escape($messageType) . "'>" . plugin_departmentassets_review_escape($message) . "</div>";
echo "<div id='scope-review-feedback' class='mb-2' role='status' aria-live='polite'></div>";
echo "<div id='scope-review-content'>";
echo "<div class='row g-3 mb-3'>";
foreach ([['Tài sản đọc được', $totalAssets], ['Đưa vào danh sách kiểm kê', $totalIncluded], ['Loại trừ', $totalExcluded], ['Không đọc được', $totalDenied]] as $metric) {
    echo "<div class='col-md-3'><div class='card'><div class='card-body'><div class='text-muted'>" . plugin_departmentassets_review_escape($metric[0]) . "</div><div class='fs-4 fw-semibold'>" . (int) $metric[1] . "</div></div></div></div>";
}
echo "</div>";
if ((int) $preview['unresolved_denied_count'] > 0) {
    echo "<div class='alert alert-danger'>Còn " . (int) $preview['unresolved_denied_count'] . " tài sản không đọc được trong Entity chưa bị loại trừ. Hãy điều chỉnh quyền GLPI hoặc loại toàn bộ Sheet/Entity có liên quan với lý do trước Snapshot.</div>";
} elseif ($totalDenied > 0) {
    echo "<div class='alert alert-info'>Có " . $totalDenied . " tài sản không đọc được, nhưng chúng thuộc Entity/Sheet đã bị loại trừ nên sẽ không đi vào Snapshot.</div>";
}
if ($unresolvedConflicts) {
    echo "<div class='alert alert-warning'><strong>Quan hệ khác Entity cần xử lý:</strong> " . count($unresolvedConflicts) . " cặp máy tính–thiết bị ngoại vi có Entity khác nhau. Không tự chuyển tài sản sang Sheet của máy tính. Hãy sửa Entity gốc trong GLPI hoặc loại trừ có lý do trước Snapshot.</div>";
}
$assetLabels = [];
foreach ($preview['assets'] as $assetRow) {
    $assetLabels[$assetRow['itemtype'] . ':' . (int) $assetRow['id']] = $assetRow;
}
$computerNodes = [];
$linkedAssetKeys = [];
foreach ($preview['assets'] as $assetRow) {
    if ($assetRow['itemtype'] === 'Computer') $computerNodes[(int) $assetRow['id']] = ['asset' => $assetRow, 'items' => []];
}
foreach ($preview['links'] as $link) {
    $computerId = (int) $link['computers_id'];
    $linkedKey = $link['itemtype'] . ':' . (int) $link['items_id'];
    if (isset($computerNodes[$computerId], $assetLabels[$linkedKey])) {
        $computerNodes[$computerId]['items'][] = $assetLabels[$linkedKey];
        $linkedAssetKeys[$linkedKey] = true;
    }
}
$allLinkedAssetKeys = [];
if ($DB->tableExists('glpi_computers_items')) {
    foreach ($DB->request([
        'SELECT' => ['itemtype', 'items_id'],
        'FROM' => 'glpi_computers_items',
        'WHERE' => ['is_deleted' => 0],
    ]) as $globalLink) {
        $allLinkedAssetKeys[$globalLink['itemtype'] . ':' . (int) $globalLink['items_id']] = true;
    }
}
$unlinkedPeripherals = [];
$peripheralsLinkedOutsideScope = [];
foreach ($preview['assets'] as $assetRow) {
    $key = $assetRow['itemtype'] . ':' . (int) $assetRow['id'];
    if ($assetRow['itemtype'] === 'Computer' || isset($linkedAssetKeys[$key])) continue;
    if (isset($allLinkedAssetKeys[$key])) {
        $peripheralsLinkedOutsideScope[] = $assetRow;
    } else {
        $unlinkedPeripherals[] = $assetRow;
    }
}
echo "<div class='card mb-3'><div class='card-header'><button type='button' class='btn btn-link p-0 text-decoration-none text-body fw-semibold w-100 text-start' data-scope-collapse aria-expanded='true' aria-controls='scope-links-body'><strong>Quan hệ máy tính – thiết bị ngoại vi</strong><span class='text-muted ms-2'>" . count($preview['links']) . " liên kết trong phạm vi có thể đọc</span><span class='float-end' aria-hidden='true'>▾</span></button></div><div id='scope-links-body' class='scope-tree-body'>";
if (!$computerNodes && !$unlinkedPeripherals) echo "<div class='p-3 text-center text-muted'>Không có máy tính hoặc thiết bị ngoại vi trong phạm vi này.</div>";
foreach ($computerNodes as $computerId => $node) {
    $computer = $node['asset'];
    $computerKey = 'Computer:' . (int) $computerId;
    $computerExcluded = isset($preview['excluded_assets'][$computerKey]) || isset($preview['excluded_sheets'][(int) $computer['entities_id']]);
    echo "<details class='scope-tree-node' data-tree-key='computer-" . (int) $computerId . "'><summary><strong>"
        . plugin_departmentassets_review_escape($computer['name']) . " - " . plugin_departmentassets_review_escape(plugin_departmentassets_review_entity_leaf($computer['entities_id']))
        . "</strong> <span class='text-muted'>(#" . (int) $computerId . ") · " . count($node['items']) . " thiết bị liên kết</span>"
        . ($computerExcluded ? " <span class='badge bg-secondary'>Máy tính đã loại trừ</span>" : "") . "</summary>";
    if (!$node['items']) echo "<div class='scope-tree-leaf text-muted'>Không có thiết bị ngoại vi liên kết trong phạm vi này.</div>";
    foreach ($node['items'] as $linked) {
        $linkedKey = $linked['itemtype'] . ':' . (int) $linked['id'];
        $linkedExcluded = isset($preview['excluded_assets'][$linkedKey]) || isset($preview['excluded_sheets'][(int) $linked['entities_id']]);
        $differentEntity = (int) $computer['entities_id'] !== (int) $linked['entities_id'];
        $reviewStatus = $differentEntity
            ? (($computerExcluded || $linkedExcluded) ? 'Khác Entity – đã loại trừ ít nhất một phía' : 'Khác Entity – cần xử lý')
            : (($computerExcluded || $linkedExcluded) ? 'Cùng Entity – có tài sản bị loại trừ' : '');
        echo "<div class='scope-tree-leaf'><span>" . plugin_departmentassets_review_escape(plugin_departmentassets_localized_itemtype_name($linked['itemtype'])) . " (#" . (int) $linked['id'] . ") - " . plugin_departmentassets_review_escape($linked['name']) . "</span>"
            . " <span class='text-muted'>· " . plugin_departmentassets_review_escape(plugin_departmentassets_review_entity_leaf($linked['entities_id'])) . "</span>"
            . ($linkedExcluded ? " <span class='badge bg-secondary'>Loại trừ</span>" : "")
            . ($reviewStatus !== '' ? " <span class='text-muted'>· " . plugin_departmentassets_review_escape($reviewStatus) . "</span>" : "") . "</div>";
    }
    echo "</details>";
}
if ($peripheralsLinkedOutsideScope) {
    echo "<details class='scope-tree-node' data-tree-key='peripherals-outside-scope'><summary><strong>Thiết bị có liên kết máy tính ngoài phạm vi rà soát</strong> <span class='text-muted'>(" . count($peripheralsLinkedOutsideScope) . ")</span></summary>";
    foreach ($peripheralsLinkedOutsideScope as $asset) {
        $key = $asset['itemtype'] . ':' . (int) $asset['id'];
        $excluded = isset($preview['excluded_assets'][$key]) || isset($preview['excluded_sheets'][(int) $asset['entities_id']]);
        echo "<div class='scope-tree-leaf'><span>" . plugin_departmentassets_review_escape(plugin_departmentassets_localized_itemtype_name($asset['itemtype'])) . " (#" . (int) $asset['id'] . ") - " . plugin_departmentassets_review_escape($asset['name']) . "</span>"
            . " <span class='text-muted'>· " . plugin_departmentassets_review_escape(plugin_departmentassets_review_entity_leaf($asset['entities_id'])) . "</span>"
            . ($excluded ? " <span class='badge bg-secondary'>Loại trừ</span>" : "") . "</div>";
    }
    echo "</details>";
}
if ($unlinkedPeripherals) {
    echo "<details class='scope-tree-node' data-tree-key='peripherals-unlinked'><summary><strong>Thiết bị ngoại vi chưa có liên kết máy tính</strong> <span class='text-muted'>(" . count($unlinkedPeripherals) . ")</span></summary>";
    foreach ($unlinkedPeripherals as $asset) {
        $key = $asset['itemtype'] . ':' . (int) $asset['id'];
        $excluded = isset($preview['excluded_assets'][$key]) || isset($preview['excluded_sheets'][(int) $asset['entities_id']]);
        echo "<div class='scope-tree-leaf'><span>" . plugin_departmentassets_review_escape(plugin_departmentassets_localized_itemtype_name($asset['itemtype'])) . " (#" . (int) $asset['id'] . ") - " . plugin_departmentassets_review_escape($asset['name']) . "</span>"
            . " <span class='text-muted'>· " . plugin_departmentassets_review_escape(plugin_departmentassets_review_entity_leaf($asset['entities_id'])) . "</span>"
            . ($excluded ? " <span class='badge bg-secondary'>Loại trừ</span>" : "") . "</div>";
    }
    echo "</details>";
}
echo "</div></div>";
echo "<br/><br/>";
echo "<div class='card mb-3'><div class='card-header'><button type='button' class='btn btn-link p-0 text-decoration-none text-body fw-semibold w-100 text-start' data-scope-collapse aria-expanded='true' aria-controls='scope-assets-body'><strong>Chi tiết tài sản và phạm vi dự kiến</strong><span class='float-end' aria-hidden='true'>▾</span></button></div><div id='scope-assets-body' class='scope-tree-body'>";
if (!$preview['entities']) echo "<div class='p-3 text-center text-muted'>Không có tài sản đọc được trong phạm vi hiện tại.</div>";
foreach ($preview['entities'] as $entityId => $entity) {
    $entityKey = 'asset-entity-' . (int) $entityId;
    $sheetExcluded = isset($preview['excluded_sheets'][(int) $entityId]);
    $byType = [];
    foreach ($entity['items'] as $asset) $byType[$asset['itemtype']][] = $asset;
    echo "<details class='scope-tree-node scope-asset-entity' data-tree-key='" . $entityKey . "'><summary><strong>" . plugin_departmentassets_review_escape(plugin_departmentassets_review_entity_leaf($entityId))
        . "</strong> <span class='text-muted'>· " . count($entity['items']) . " tài sản · Đưa vào: " . (int) $entity['included'] . " · Loại trừ: " . (int) $entity['excluded'] . " · Không đọc được: " . ((int) $entity['denied'] + (int) ($entity['auto_unreadable'] ?? 0)) . "</span>"
        . ($sheetExcluded ? " <span class='badge bg-secondary'>Đã loại Sheet</span>" : "") . "</summary>";
    if ($sheetExcluded) echo "<div class='scope-tree-leaf text-muted'>Sheet đã bị loại: " . plugin_departmentassets_review_escape($preview['excluded_sheets'][(int) $entityId]['reason']) . ". Khôi phục Sheet ở bảng Tổng hợp theo Phòng ban để thao tác từng tài sản.</div>";
    foreach ($byType as $itemtype => $typeAssets) {
        $typeKey = $entityKey . '-type-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $itemtype);
        echo "<details class='scope-tree-node scope-asset-type' data-tree-key='" . plugin_departmentassets_review_escape($typeKey) . "'><summary><strong>" . plugin_departmentassets_review_escape(plugin_departmentassets_localized_itemtype_name($itemtype)) . "</strong> <span class='text-muted'>(" . count($typeAssets) . ")</span></summary>";
        foreach ($typeAssets as $asset) {
            $key = $asset['itemtype'] . ':' . (int) $asset['id'];
            $excluded = $asset['is_excluded'] || $sheetExcluded;
            echo "<div class='scope-tree-leaf scope-asset-leaf'><div class='scope-asset-description'><strong>" . plugin_departmentassets_review_escape($asset['name']) . "</strong> <span class='text-muted'>(#" . (int) $asset['id'] . ") · Serial: " . plugin_departmentassets_review_escape($asset['serial'] ?: '—') . " · Mã tài sản (ezBook): " . plugin_departmentassets_review_escape($asset['otherserial'] ?: '—') . "</span><div class='text-muted'>Cấu hình/Thông số: " . nl2br(plugin_departmentassets_review_escape(plugin_departmentassets_review_format_configuration($asset['configuration'] ?? ''))) . "</div> " . ($excluded ? "<span class='badge bg-secondary'>Loại trừ</span>" : "<span class='badge bg-success'>Đưa vào danh sách kiểm kê</span>") . "</div><div class='scope-asset-action'>";
            if ($sheetExcluded) echo "<span class='text-muted'>Sheet đã bị loại.</span>";
            elseif (isset($preview['excluded_assets'][$key])) {
                echo "<div class='mb-1'>" . plugin_departmentassets_review_escape($preview['excluded_assets'][$key]['reason']) . "</div><form method='post' data-scope-ajax data-tree-target-key='" . plugin_departmentassets_review_escape($typeKey) . "'>"
                    . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('inventory_id', ['value' => $inventoryId]) . Html::hidden('itemtype', ['value' => $asset['itemtype']]) . Html::hidden('items_id', ['value' => (int) $asset['id']])
                    . "<input type='hidden' name='reason' value='Khôi phục tài sản vào phạm vi Draft'><button class='btn btn-sm btn-outline-success' name='restore_asset' value='1'>Khôi phục</button></form>";
            } else {
                echo "<form method='post' class='d-flex gap-1' data-scope-ajax data-tree-target-key='" . plugin_departmentassets_review_escape($typeKey) . "'>"
                    . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('inventory_id', ['value' => $inventoryId]) . Html::hidden('itemtype', ['value' => $asset['itemtype']]) . Html::hidden('items_id', ['value' => (int) $asset['id']])
                    . "<input class='form-control form-control-sm' name='reason' required maxlength='2000' placeholder='Lý do loại tài sản'><button class='btn btn-sm btn-outline-danger text-nowrap' name='exclude_asset' value='1'>Loại</button></form>";
            }
            echo "</div></div>";
        }
        echo "</details>";
    }
    echo "</details>";
}
echo "</div></div>";
echo "<br/><br/>";
echo "<div class='card mb-3'><div class='card-header'><button type='button' class='btn btn-link p-0 text-decoration-none text-body fw-semibold w-100 text-start' data-scope-collapse aria-expanded='true' aria-controls='scope-summary-body'><strong>Tổng hợp theo Phòng ban</strong><span class='float-end' aria-hidden='true'>▾</span></button></div><div id='scope-summary-body' class='scope-table-scroll' style='overflow-x:auto'><table class='table table-striped mb-0'><thead><tr><th class='text-center'>Phòng ban / Sheet dự kiến</th><th class='text-center'>Tổng</th><th class='text-center'>Đưa vào</th><th class='text-center'>Loại trừ</th><th class='text-center'>Không đọc được</th><th class='text-center'>Thao tác</th></tr></thead><tbody>";
if (!$preview['entities']) {
    echo "<tr><td colspan='6' class='text-center text-muted'>Không có tài sản đọc được trong phạm vi hiện tại.</td></tr>";
}
foreach ($preview['entities'] as $entityId => $entity) {
    $sheetExcluded = isset($preview['excluded_sheets'][$entityId]);
    $entityName = Dropdown::getDropdownName('glpi_entities', (int) $entityId);
    echo "<tr><td><strong>" . plugin_departmentassets_review_escape(plugin_departmentassets_review_entity_leaf($entityId)) . "</strong>" . ($sheetExcluded ? " <span class='badge bg-secondary'>Đã loại Sheet</span><div class='text-muted'>" . plugin_departmentassets_review_escape($preview['excluded_sheets'][$entityId]['reason']) . "</div>" : "") . "</td><td class='text-end'>" . ((int) $entity['assets'] + (int) $entity['denied']) . "</td><td class='text-end'>" . (int) $entity['included'] . "</td><td class='text-end'>" . (int) $entity['excluded'] . "</td><td class='text-end'>" . ((int) $entity['denied'] + (int) ($entity['auto_unreadable'] ?? 0)) . "</td><td>";
    if ($sheetExcluded) {
        echo "<form method='post' class='d-inline' data-scope-ajax data-tree-target-key='asset-entity-" . (int) $entityId . "'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('inventory_id', ['value' => $inventoryId]) . Html::hidden('entities_id', ['value' => (int) $entityId]) . "<input type='hidden' name='reason' value='Khôi phục Sheet vào phạm vi Draft'><button class='btn btn-sm btn-outline-success' name='restore_sheet' value='1'>Khôi phục Sheet</button></form>";
    } else {
        echo "<form method='post' class='d-inline' data-scope-ajax data-tree-target-key='asset-entity-" . (int) $entityId . "' onsubmit=\"return confirm('Loại toàn bộ Sheet này khỏi đợt kiểm kê? Tài sản GLPI không bị xóa.');\">" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('inventory_id', ['value' => $inventoryId]) . Html::hidden('entities_id', ['value' => (int) $entityId]) . "<input class='form-control form-control-sm d-inline-block' style='max-width:220px' name='reason' required maxlength='2000' placeholder='Lý do loại Sheet'><button class='btn btn-sm btn-outline-danger ms-1' name='exclude_sheet' value='1'>Loại Sheet</button></form>";
    }
    echo "</td></tr>";
}
echo "</tbody></table></div></div>";

echo "<div class='card'><div class='card-body d-flex align-items-center justify-content-between flex-wrap gap-3'><div><strong>Xác nhận phạm vi và tạo Snapshot</strong><div class='text-muted'>Snapshot sẽ khóa danh sách tài sản và tạo Sheet theo Entity gốc. Sau khi tạo, không thể thêm, xóa hoặc chuyển tài sản trong Snapshot.</div><div class='text-muted'>(Snapshot: Danh sách tài sản theo sổ sách cần kiểm kê<br>Entity: Phạm vi theo phòng ban)</div></div>";
if ($canSnapshot) {
    echo "<form method='post' onsubmit=\"return confirm('Tôi đã rà soát số lượng, Entity, tài sản loại trừ và các quan hệ liên kết. Tạo Snapshot bất biến theo phạm vi hiện tại?');\">" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('inventory_id', ['value' => $inventoryId]) . Html::hidden('scope_hash', ['value' => $preview['scope_hash']]) . "<button class='btn btn-primary' name='create_snapshot' value='1'>XÁC NHẬN PHẠM VI & TẠO SNAPSHOT</button></form>";
} else {
    echo "<button class='btn btn-secondary' disabled>Chưa đủ điều kiện tạo Snapshot</button>";
}
echo "</div></div></div>";
echo "</div>";
echo "<style>
.scope-tree-body { padding: .5rem 1rem 1rem; max-height: 500px; overflow-y: auto; overflow-x: auto; }
.scope-tree-node { margin: .2rem 0; }
.scope-tree-node > summary { cursor: pointer; padding: .45rem .35rem; border-radius: .25rem; }
.scope-tree-node > summary:hover { background: rgba(127,127,127,.08); }
.scope-tree-node[open] > summary { margin-bottom: .2rem; }
.scope-tree-leaf { margin: .25rem 0 .25rem 1.6rem; padding: .35rem .5rem; border-left: 2px solid var(--bs-border-color); }
.scope-asset-entity { border-bottom: 1px solid var(--bs-border-color); padding-bottom: .35rem; margin-bottom: .45rem; }
.scope-asset-type { margin-left: 1.1rem; }
.scope-asset-leaf { margin-left: 2.4rem; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem; }
.scope-asset-description { min-width: 260px; }
.scope-asset-action { min-width: 240px; }
.scope-asset-action form { align-items: center; }
</style>";
echo <<<'JS'
<script>
(function () {
    var feedback = document.getElementById("scope-review-feedback");

    function showFeedback(message, type) {
        if (!feedback) return;
        feedback.className = "alert alert-" + type + " mb-3";
        feedback.textContent = message;
    }

    document.addEventListener("click", function (event) {
        var collapseButton = event.target.closest("button[data-scope-collapse]");
        if (!collapseButton) return;
        var targetId = collapseButton.getAttribute("aria-controls");
        var target = targetId ? document.getElementById(targetId) : null;
        if (!target) return;
        target.hidden = !target.hidden;
        collapseButton.setAttribute("aria-expanded", target.hidden ? "false" : "true");
    });

    document.addEventListener("submit", async function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute("data-scope-ajax")) return;

        event.preventDefault();
        var submitter = event.submitter || null;
        var formData = new FormData(form);
        if (submitter && submitter.name) {
            formData.append(submitter.name, submitter.value);
        }
        var buttons = form.querySelectorAll("button");
        buttons.forEach(function (button) { button.disabled = true; });

        try {
            var response = await fetch(window.location.href, {
                method: "POST",
                body: formData,
                credentials: "same-origin",
                headers: {
                    "X-Requested-With": "XMLHttpRequest",
                    "Accept": "application/json"
                }
            });
            var result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.message || "Không thể cập nhật phạm vi kiểm kê.");
            }

            var refresh = await fetch(window.location.href, {
                method: "GET",
                credentials: "same-origin",
                headers: { "X-Requested-With": "XMLHttpRequest" }
            });
            if (!refresh.ok) throw new Error("Đã lưu thay đổi nhưng không tải lại được dữ liệu phạm vi.");

            var html = await refresh.text();
            var parsed = new DOMParser().parseFromString(html, "text/html");
            var nextContent = parsed.querySelector("#scope-review-content");
            var currentContent = document.querySelector("#scope-review-content");
            if (!nextContent || !currentContent) {
                throw new Error("Không tìm thấy vùng dữ liệu để cập nhật.");
            }

            // Keep only the branch containing the edited asset/Entity expanded after AJAX refresh.
            var targetKeys = [];
            if (form.dataset.treeTargetKey) {
                targetKeys.push(form.dataset.treeTargetKey);
                if (form.dataset.treeTargetKey.indexOf("-type-") !== -1) {
                    targetKeys.push(form.dataset.treeTargetKey.split("-type-")[0]);
                }
            } else {
                var parentNode = form.closest("details[data-tree-key]");
                while (parentNode) {
                    targetKeys.push(parentNode.dataset.treeKey);
                    parentNode = parentNode.parentElement.closest("details[data-tree-key]");
                }
            }
            nextContent.querySelectorAll("details[data-tree-key]").forEach(function (node) {
                node.open = targetKeys.indexOf(node.dataset.treeKey) !== -1;
            });
            var sectionStates = {};
            currentContent.querySelectorAll("button[data-scope-collapse]").forEach(function (button) {
                var targetId = button.getAttribute("aria-controls");
                sectionStates[targetId] = button.getAttribute("aria-expanded") === "true";
            });
            nextContent.querySelectorAll("button[data-scope-collapse]").forEach(function (button) {
                var targetId = button.getAttribute("aria-controls");
                var target = targetId ? nextContent.querySelector("#" + targetId) : null;
                var expanded = Object.prototype.hasOwnProperty.call(sectionStates, targetId)
                    ? sectionStates[targetId]
                    : true;
                if (target) target.hidden = !expanded;
                button.setAttribute("aria-expanded", expanded ? "true" : "false");
            });
            if (targetKeys.length && targetKeys[0].indexOf("asset-entity-") === 0) {
                var assetsSection = nextContent.querySelector("#scope-assets-body");
                var assetsButton = nextContent.querySelector('button[data-scope-collapse][aria-controls="scope-assets-body"]');
                if (assetsSection) assetsSection.hidden = false;
                if (assetsButton) assetsButton.setAttribute("aria-expanded", "true");
            }
            var pageScrollY = window.scrollY;
            currentContent.replaceWith(nextContent);
            window.scrollTo(window.scrollX, pageScrollY);
            showFeedback(result.message || "Đã cập nhật phạm vi.", "success");
        } catch (error) {
            showFeedback(error.message || "Có lỗi khi cập nhật phạm vi.", "danger");
        } finally {
            buttons.forEach(function (button) { button.disabled = false; });
        }
    });
})();
</script>
JS;
echo "<br><br><br>";
Html::footer();
