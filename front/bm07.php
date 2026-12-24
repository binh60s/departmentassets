<?php
include('../../../inc/includes.php');
Session::checkCentralAccess();
require_once __DIR__ . '/../inc/bm07.class.php';
global $DB, $CFG_GLPI;

function plugin_departmentassets_bm07_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$base = $CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/bm07.php';
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$row = $id ? PluginDepartmentassetsBm07::get($id) : null;
if ($id && !PluginDepartmentassetsBm07::canView($row)) {
    Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
}

$message = '';
$error = '';
$activeEntity = (int) ($_SESSION['glpiactive_entity'] ?? -1);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $now = date('Y-m-d H:i:s');
    if (isset($_POST['save_bm07'])) {
        $isEdit = $id > 0;
        if ($isEdit ? !PluginDepartmentassetsBm07::canEdit($row) : !PluginDepartmentassetsBm07::canCreate($activeEntity)) {
            Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
        }
        $code = strtoupper(trim((string) ($_POST['code'] ?? '')));
        $origin = trim((string) ($_POST['originating_department'] ?? ''));
        $planDate = trim((string) ($_POST['plan_date'] ?? ''));
        $start = trim((string) ($_POST['start_date'] ?? ''));
        $end = trim((string) ($_POST['end_date'] ?? ''));
        $scope = trim((string) ($_POST['scope_text'] ?? ''));
        $method = trim((string) ($_POST['method_text'] ?? ''));
        $committee = trim((string) ($_POST['committee_text'] ?? ''));
        $inventoryId = max(0, (int) ($_POST['inventories_id'] ?? 0));
        $validDate = function ($v) {
            return $v === '' || (DateTime::createFromFormat('!Y-m-d', $v)
                && DateTime::createFromFormat('!Y-m-d', $v)->format('Y-m-d') === $v);
        };
        if (!preg_match('/^[A-Z0-9_-]{3,64}$/', $code) || $origin === ''
            || !$validDate($planDate) || !$validDate($start) || !$validDate($end)
            || ($start !== '' && $end !== '' && $end < $start)) {
            $error = 'Vui lòng kiểm tra mã BM-07, Phòng khởi xướng và các ngày.';
        } else {
            $values = [
                'code' => $code,
                'originating_department' => $origin,
                'plan_date' => $planDate !== '' ? $planDate : null,
                'scope_text' => $scope,
                'method_text' => $method,
                'start_date' => $start !== '' ? $start : null,
                'end_date' => $end !== '' ? $end : null,
                'committee_text' => $committee,
                'inventories_id' => $inventoryId,
                'date_mod' => $now
            ];
            if ($isEdit) {
                $ok = $DB->update(PluginDepartmentassetsBm07::TABLE, $values, ['id' => $id, 'status' => $row['status']]);
                if ($ok && $row['status'] === 'rejected') {
                    $DB->update(PluginDepartmentassetsBm07::TABLE, ['status' => 'draft'], ['id' => $id]);
                }
            } else {
                $values += [
                    'title' => 'KẾ HOẠCH KIỂM KÊ TÀI SẢN',
                    'entities_id' => $activeEntity,
                    'status' => 'draft',
                    'created_by' => (int) Session::getLoginUserID(),
                    'date_creation' => $now
                ];
                $ok = $DB->insert(PluginDepartmentassetsBm07::TABLE, $values);
                if ($ok) {
                    $id = (int) $DB->insertId();
                    PluginDepartmentassetsBm07::addApproval($id, 'created');
                }
            }
            if ($ok) {
                Html::redirect($base . '?id=' . $id . '&saved=1');
            }
            $error = 'Không lưu được BM-07. Có thể mã biểu mẫu đã tồn tại.';
        }
    } elseif (isset($_POST['submit_bm07'])) {
        if (!PluginDepartmentassetsBm07::canSubmit($row)) {
            Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
        }
        $ok = $DB->update(PluginDepartmentassetsBm07::TABLE, [
            'status' => 'pending',
            'submitted_by' => (int) Session::getLoginUserID(),
            'submitted_at' => $now,
            'date_mod' => $now
        ], ['id' => $id, 'status' => 'draft']);
        if ($ok) {
            PluginDepartmentassetsBm07::addApproval($id, 'submitted');
            Html::redirect($base . '?id=' . $id . '&submitted=1');
        }
        $error = 'Không thể trình duyệt BM-07.';
    } elseif (isset($_POST['approve_bm07']) || isset($_POST['reject_bm07'])) {
        $isReject = isset($_POST['reject_bm07']);
        $allowed = $isReject
            ? PluginDepartmentassetsBm07::canReject($row)
            : PluginDepartmentassetsBm07::canApprove($row);
        if (!$allowed) {
            Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
        }
        $decision = $isReject ? 'rejected' : 'approved';
        $note = trim((string) ($_POST['approval_note'] ?? ''));
        {
            $DB->beginTransaction();
            try {
                $ok = $DB->update(PluginDepartmentassetsBm07::TABLE, [
                    'status' => $decision,
                    'approved_by' => (int) Session::getLoginUserID(),
                    'approved_at' => $now,
                    'date_mod' => $now
                ], ['id' => $id, 'status' => 'pending']);
                if (!$ok || !PluginDepartmentassetsBm07::addApproval($id, $decision, $note)) {
                    throw new RuntimeException('Không ghi được quyết định BM07.');
                }
                $DB->commit();
                Html::redirect($base . '?id=' . $id . '&decision=' . $decision);
            } catch (Throwable $e) {
                $DB->rollBack();
                $error = $e->getMessage();
            }
        }
    } elseif (isset($_POST['delete_bm07'])) {
        if (!PluginDepartmentassetsBm07::canDelete($row)) {
            Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
        }
        $DB->delete(PluginDepartmentassetsBm07::APPROVALS, ['bm07_plans_id' => $id]);
        $DB->delete(PluginDepartmentassetsBm07::TABLE, ['id' => $id, 'status' => 'draft']);
        Html::redirect($base);
    }
}

if (isset($_GET['saved'])) $message = 'Đã lưu bản nháp BM-07.';
if (isset($_GET['submitted'])) $message = 'BM07 đã được trình duyệt và chuyển sang trạng thái Chờ phê duyệt.';
if (isset($_GET['decision'])) $message = $_GET['decision'] === 'approved' ? 'BM-07 đã được phê duyệt.' : 'BM-07 đã bị từ chối.';
if ($error) $message = $error;

Html::header('Kế hoạch kiểm kê tài sản (BM-07)', $_SERVER['PHP_SELF'], 'tools', 'departmentassets_bm07');
echo "<div class='container-fluid'>";
echo "<div class='d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3'><h2>Kế hoạch kiểm kê tài sản (BM-07)</h2><a class='btn btn-secondary' href='inventories.php'>Quản lý kiểm kê</a></div>";
if ($message) echo "<div class='alert alert-" . ($error ? 'danger' : 'info') . "'>" . plugin_departmentassets_bm07_e($message) . "</div>";

if (!$id && !isset($_GET['new'])) {
    if (PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::BM07_CREATE)
        && Session::haveAccessToEntity($activeEntity)) {
        echo "<a class='btn btn-primary mb-3' href='" . plugin_departmentassets_bm07_e($base . '?new=1') . "'>Tạo BM-07</a>";
    }
    echo "<div class='table-responsive'><table class='table table-hover table-striped'><thead><tr><th>Mã BM-07</th><th>Phòng khởi xướng</th><th>Ngày lập</th><th>Entity</th><th>Trạng thái</th><th></th></tr></thead><tbody>";
    $found = false;
    foreach ($DB->request(['FROM' => PluginDepartmentassetsBm07::TABLE, 'ORDER' => 'id DESC']) as $item) {
        if (!Session::haveAccessToEntity((int) $item['entities_id'])
            || !PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::BM07_VIEW)) continue;
        $found = true;
        $labels = ['draft' => 'Bản nháp', 'pending' => 'Chờ phê duyệt', 'approved' => 'Đã phê duyệt', 'rejected' => 'Bị từ chối'];
        echo "<tr><td><a href='" . plugin_departmentassets_bm07_e($base . '?id=' . (int) $item['id']) . "'>" . plugin_departmentassets_bm07_e($item['code']) . "</a></td>";
        echo "<td>" . plugin_departmentassets_bm07_e($item['originating_department']) . "</td><td>" . plugin_departmentassets_bm07_e($item['plan_date'] ?: '—') . "</td>";
        echo "<td>" . plugin_departmentassets_bm07_e(Dropdown::getDropdownName('glpi_entities', (int) $item['entities_id'])) . "</td><td>" . plugin_departmentassets_bm07_e($labels[$item['status']] ?? $item['status']) . "</td><td><a class='btn btn-sm btn-outline-primary' href='" . plugin_departmentassets_bm07_e($base . '?id=' . (int) $item['id']) . "'>Mở</a></td></tr>";
    }
    if (!$found) echo "<tr><td colspan='6' class='text-center text-muted'>Chưa có kế hoạch BM-07 trong Entity được phép truy cập.</td></tr>";
    echo "</tbody></table></div>";
} else {
    $row = PluginDepartmentassetsBm07::get($id);
    $isNew = isset($_GET['new']) && !$row;
    $editable = $isNew ? PluginDepartmentassetsBm07::canCreate($activeEntity) : PluginDepartmentassetsBm07::canEdit($row);
    if (!$row && !$isNew) Html::displayNotFoundError();
    if ($row) {
        $statusLabels = ['draft' => 'Bản nháp', 'pending' => 'Chờ phê duyệt', 'approved' => 'Đã phê duyệt', 'rejected' => 'Bị từ chối'];
        echo "<div class='card mb-3'><div class='card-body'><div class='d-flex justify-content-between flex-wrap'><div><h3>KẾ HOẠCH KIỂM KÊ TÀI SẢN</h3><div>(BM07/QT-TSCĐ)</div></div><strong>" . plugin_departmentassets_bm07_e($statusLabels[$row['status']] ?? $row['status']) . "</strong></div>";
        echo "<div class='row mt-3'><div class='col-md-4'><strong>Người tạo:</strong> " . plugin_departmentassets_bm07_e(getUserName((int) $row['created_by'])) . "<br><strong>Ngày tạo:</strong> " . plugin_departmentassets_bm07_e($row['date_creation']) . "</div>";
        if (!empty($row['submitted_by'])) {
            echo "<div class='col-md-4'><strong>Người trình duyệt:</strong> " . plugin_departmentassets_bm07_e(getUserName((int) $row['submitted_by'])) . "<br><strong>Ngày trình:</strong> " . plugin_departmentassets_bm07_e($row['submitted_at']) . "</div>";
        }
        if (!empty($row['approved_by'])) {
            echo "<div class='col-md-4'><strong>Người duyệt/từ chối:</strong> " . plugin_departmentassets_bm07_e(getUserName((int) $row['approved_by'])) . "<br><strong>Ngày quyết định:</strong> " . plugin_departmentassets_bm07_e($row['approved_at']) . "</div>";
        }
        echo "</div></div></div>";
    }
    $postedForm = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_bm07']);
    $v = function($key, $default = '') use ($row, $postedForm) {
        $value = $postedForm && array_key_exists($key, $_POST)
            ? $_POST[$key]
            : ($row[$key] ?? $default);
        return plugin_departmentassets_bm07_e(is_scalar($value) ? $value : $default);
    };
    $selectedInventoryId = $postedForm
        ? (int) ($_POST['inventories_id'] ?? 0)
        : (int) ($row['inventories_id'] ?? 0);
    if ($editable) {
        echo "<div class='card mb-3'><div class='card-body'><form method='post'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('id', ['value' => $id]);
        echo "<div class='row g-3'><div class='col-md-4'><label class='form-label'>Mã BM-07</label><input class='form-control' name='code' required maxlength='64' pattern='[A-Za-z0-9_-]{3,64}' value='" . $v('code') . "' placeholder='BM07-2027-01'></div>";
        echo "<div class='col-md-4'><label class='form-label'>Phòng khởi xướng</label><input class='form-control' name='originating_department' required value='" . $v('originating_department', 'Phòng Kế toán') . "'></div>";
        echo "<div class='col-md-4'><label class='form-label'>Ngày lập kế hoạch</label><input class='form-control' type='date' name='plan_date' value='" . $v('plan_date') . "'></div>";
        echo "<div class='col-12'><label class='form-label'>Phạm vi kiểm kê</label><textarea class='form-control' name='scope_text' rows='2'>" . $v('scope_text') . "</textarea></div>";
        echo "<div class='col-12'><label class='form-label'>Phương pháp kiểm kê</label><textarea class='form-control' name='method_text' rows='2'>" . $v('method_text') . "</textarea></div>";
        echo "<div class='col-md-3'><label class='form-label'>Thời gian thực hiện - Từ</label><input class='form-control' type='date' name='start_date' value='" . $v('start_date') . "'></div>";
        echo "<div class='col-md-3'><label class='form-label'>Đến</label><input class='form-control' type='date' name='end_date' value='" . $v('end_date') . "'></div>";
        echo "<div class='col-md-6'><label class='form-label'>Ban kiểm kê</label><textarea class='form-control' name='committee_text' rows='2' placeholder='Thành phần Ban kiểm kê (nếu cần)'>" . $v('committee_text') . "</textarea></div>";
        echo "<div class='col-md-6'><label class='form-label'>Liên kết đợt kiểm kê (không bắt buộc)</label><select class='form-select' name='inventories_id'><option value='0'>Không liên kết</option>";
        foreach ($DB->request(['FROM' => 'glpi_plugin_departmentassets_inventories', 'ORDER' => 'id DESC']) as $inv) {
            if (!Session::haveAccessToEntity((int) $inv['entities_id'])) continue;
            $sel = $selectedInventoryId === (int) $inv['id'] ? ' selected' : '';
            echo "<option value='" . (int) $inv['id'] . "'" . $sel . ">" . plugin_departmentassets_bm07_e($inv['code'] . ' – ' . $inv['name']) . "</option>";
        }
        echo "</select><small class='form-text text-muted'>Liên kết chỉ để tham chiếu, không thay đổi Snapshot hoặc phạm vi tài sản.</small></div>";
        echo "<div class='col-12'><button class='btn btn-primary' name='save_bm07' value='1'>Lưu bản nháp</button> <a class='btn btn-secondary' href='" . plugin_departmentassets_bm07_e($base . ($id ? '?id=' . $id : '')) . "'>Hủy</a></div></div></form></div></div>";
    } elseif ($row) {
        $fields = ['Phòng khởi xướng' => $row['originating_department'], 'Ngày lập kế hoạch' => $row['plan_date'], 'Phạm vi kiểm kê' => $row['scope_text'], 'Phương pháp kiểm kê' => $row['method_text'], 'Thời gian thực hiện' => ($row['start_date'] ?: '—') . ' đến ' . ($row['end_date'] ?: '—'), 'Ban kiểm kê' => $row['committee_text']];
        echo "<div class='card mb-3'><div class='card-body'><h3 class='text-center'>KẾ HOẠCH KIỂM KÊ TÀI SẢN</h3><p class='text-center'>(BM07/QT-TSCĐ)</p><hr>";
        foreach ($fields as $label => $value) echo "<p><strong>" . plugin_departmentassets_bm07_e($label) . ":</strong><br>" . nl2br(plugin_departmentassets_bm07_e($value ?: '—')) . "</p>";
        echo "<div class='row mt-5'><div class='col-6 text-center'><strong>Ban kiểm kê</strong><p class='mt-5'>(Chữ ký)</p></div><div class='col-6 text-center'><strong>Phê duyệt</strong><p class='mt-5'>(Chữ ký Lãnh đạo) &nbsp;&nbsp; (Ngày)</p></div></div></div></div>";
    }
    if ($row) {
        echo "<div class='card mb-3'><div class='card-header'><strong>Các đợt kiểm kê liên kết</strong></div><div class='table-responsive'><table class='table table-sm mb-0'><thead><tr><th>Mã đợt</th><th>Tên đợt</th><th>BM08</th></tr></thead><tbody>";
        $linkedRounds = $DB->request(['SELECT' => ['id', 'code', 'name'], 'FROM' => 'glpi_plugin_departmentassets_inventories', 'WHERE' => ['bm07_plans_id' => $id], 'ORDER' => 'id ASC']);
        $hasLinkedRounds = false;
        foreach ($linkedRounds as $round) {
            $hasLinkedRounds = true;
            echo "<tr><td>" . plugin_departmentassets_bm07_e($round['code']) . "</td><td><a href='" . $CFG_GLPI['root_doc'] . "/plugins/departmentassets/front/inventory.php?id=" . (int) $round['id'] . "'>" . plugin_departmentassets_bm07_e($round['name']) . "</a></td><td><a href='" . $CFG_GLPI['root_doc'] . "/plugins/departmentassets/front/report.php?id=" . (int) $round['id'] . "'>Mở BM08</a></td></tr>";
        }
        if (!$hasLinkedRounds) echo "<tr><td colspan='3'>Chưa có đợt kiểm kê liên kết.</td></tr>";
        echo "</tbody></table></div></div>";
        echo "<div class='d-flex flex-wrap gap-2 mb-3'>";
        if (PluginDepartmentassetsBm07::canSubmit($row)) echo "<form method='post'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('id', ['value' => $id]) . "<button class='btn btn-warning' name='submit_bm07' value='1'>Trình duyệt</button></form>";
        if (PluginDepartmentassetsBm07::canApprove($row)) echo "<form method='post' class='d-flex gap-2'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('id', ['value' => $id]) . "<input class='form-control' name='approval_note' placeholder='Ý kiến phê duyệt (không bắt buộc)'><button class='btn btn-success' name='approve_bm07' value='1'>Phê duyệt</button></form>";
        if (PluginDepartmentassetsBm07::canReject($row)) echo "<form method='post' class='d-flex gap-2'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('id', ['value' => $id]) . "<input class='form-control' name='approval_note' placeholder='Ghi chú khi từ chối (không bắt buộc)'><button class='btn btn-outline-danger' name='reject_bm07' value='1'>Từ chối</button></form>";
        if (PluginDepartmentassetsBm07::canDelete($row)) echo "<form method='post' onsubmit=\"return confirm('Xóa bản nháp BM-07 này?');\">" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('id', ['value' => $id]) . "<button class='btn btn-danger' name='delete_bm07' value='1'>Xóa bản nháp</button></form>";
        echo "<a class='btn btn-secondary' href='" . plugin_departmentassets_bm07_e($base) . "'>Danh sách BM-07</a></div>";
        echo "<div class='card'><div class='card-header'><strong>Lịch sử trình và phê duyệt</strong></div><div class='table-responsive'><table class='table mb-0'><thead><tr><th>Thời điểm</th><th>Người thực hiện</th><th>Thao tác</th><th>Ý kiến</th></tr></thead><tbody>";
        $historyLabels = ['created' => 'Tạo kế hoạch', 'submitted' => 'Trình duyệt', 'approved' => 'Phê duyệt', 'rejected' => 'Từ chối'];
        foreach ($DB->request(['FROM' => PluginDepartmentassetsBm07::APPROVALS, 'WHERE' => ['bm07_plans_id' => $id], 'ORDER' => 'id ASC']) as $a) {
            echo "<tr><td>" . plugin_departmentassets_bm07_e($a['date_creation']) . "</td><td>" . plugin_departmentassets_bm07_e(getUserName((int) $a['users_id'])) . "</td><td>" . plugin_departmentassets_bm07_e($historyLabels[$a['decision']] ?? $a['decision']) . "</td><td>" . plugin_departmentassets_bm07_e($a['note']) . "</td></tr>";
        }
        echo "</tbody></table></div></div>";
    }
}
echo "</div>";
Html::footer();
