<?php
include('../../../inc/includes.php');
Session::checkCentralAccess();
require_once __DIR__ . '/../inc/bm07.class.php';
require_once __DIR__ . '/../inc/isofilepattern.class.php';
global $DB, $CFG_GLPI;

function plugin_departmentassets_bm07_e($value)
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

$base = $CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/bm07.php';
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$row = $id ? PluginDepartmentassetsBm07::get($id) : null;
if ($id && !PluginDepartmentassetsBm07::canView($row)) {
    Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
}

$message = '';
$error = '';
$activeEntity = (int) ($_SESSION['glpiactive_entity'] ?? -1);
$creatorId = (int) Session::getLoginUserID();
$defaultOrigin = Dropdown::getDropdownName('glpi_entities', $activeEntity);
$defaultCreatorName = getUserName($creatorId);
$today = date('Y-m-d');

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
        if (!$isEdit) {
            $origin = $origin !== '' ? $origin : $defaultOrigin;
            $planDate = $planDate !== '' ? $planDate : $today;
            $committee = $committee !== '' ? $committee : $defaultCreatorName;
        }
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

if ($row && isset($_GET['print'])) {
        $dateText = function ($value) {
            if (!$value || $value === '0000-00-00') return '____ / ____ / ______';
            $time = strtotime($value);
            return $time ? date('d / m / Y', $time) : '____ / ____ / ______';
        };
        $scopeHtml = trim((string) $row['scope_text']) !== '' ? nl2br(plugin_departmentassets_bm07_e($row['scope_text'])) : '&nbsp;';
        $methodHtml = trim((string) $row['method_text']) !== '' ? nl2br(plugin_departmentassets_bm07_e($row['method_text'])) : '&nbsp;';
        echo '<!doctype html><html lang="vi"><head><meta charset="utf-8"><title>' . plugin_departmentassets_bm07_e($row['code']) . ' - BM07</title><style>
        @page { size: A4 portrait; margin: 0; }
        * { box-sizing: border-box; }
        .bm07-logo { display:block; width:100%; max-height:35mm; object-fit:contain; margin:0 auto 4mm; }
        body { margin: 0; color: #000; background: #fff; font-family: "Times New Roman", Times, serif; font-size: 12pt; line-height: 1.45; }
        .paper { width: 210mm; min-height: 297mm; margin: 0 auto; padding: 25mm 25mm 20mm; background: #fff; }
        .rule { width: 62%; margin: 0 auto; border-top: 1px dashed #222; height: 0; }
        .title { margin: 4mm 0 0; text-align: center; font-size: 14pt; font-weight: bold; }
        .code { margin: 0 0 4mm; text-align: center; font-weight: bold; }
        .field { margin-top: 5mm; }
        .writing { min-height: 16mm; margin-top: 4mm; border-bottom: 1px solid #111; padding-bottom: 2mm; }
        .signatures { margin-top: 5mm; }
        .sign-left { width: 52%; }
        .sign-line { width: 48%; border-bottom: 1px solid #111; margin-top: 18mm; }
        .caption { font-style: italic; margin-top: 1mm; }
        .approval { margin-top: 12mm; }
        .sign-row { display: flex; justify-content: space-between; margin: 27mm 8mm 0 12mm; text-align: center; }
        .sign-cell { width: 42%; }
        .sign-cell .line { border-bottom: 1px solid #111; height: 1px; margin-bottom: 1mm; }
        .toolbar { padding: 12px; text-align: center; font-family: Arial, sans-serif; }
        @media print { .toolbar { display: none; } .paper { margin: 0; } }
        @media screen { body { background: #e9ecef; } .paper { box-shadow: 0 1px 8px #999; } }
        </style></head><body><div class="toolbar"><button onclick="window.print()">In / Lưu thành PDF</button></div><main class="paper">'
        . '<img class="bm07-logo" src="' . plugin_departmentassets_bm07_e($CFG_GLPI['root_doc'] . '/plugins/departmentassets/doc/TieudeBM07.png') . '" alt="Tiêu đề BM-07"><div class="rule"></div><h1 class="title">KẾ HOẠCH KIỂM KÊ TÀI SẢN</h1><div class="code">(BM07/QT-TSCĐ)</div><div class="rule"></div>'
        . '<div class="field"><strong>Mã BM-07:</strong> ' . plugin_departmentassets_bm07_e($row['code']) . '</div>'
        . '<div class="field"><strong>Phòng khởi xướng:</strong> ' . plugin_departmentassets_bm07_e($row['originating_department']) . '</div>'
        . '<div class="field"><strong>Ngày lập kế hoạch:</strong> ' . $dateText($row['plan_date']) . '</div>'
        . '<div class="field"><strong>Phạm vi kiểm kê:</strong><div class="writing">' . $scopeHtml . '</div></div>'
        . '<div class="field"><strong>Phương pháp kiểm kê:</strong><div class="writing">' . $methodHtml . '</div></div>'
        . '<div class="field"><strong>Thời gian thực hiện:</strong><div style="margin-top:4mm">Từ ' . $dateText($row['start_date']) . ' đến ' . $dateText($row['end_date']) . '</div></div>'
        . '<div class="signatures"><div class="sign-left"><strong>Ban kiểm kê:</strong> ' . plugin_departmentassets_bm07_e($row['committee_text'] ?: getUserName((int) $row['created_by'])) . '<div class="sign-line"></div><div class="caption">(Chữ ký)</div></div>'
        . '<div class="approval"><strong>Phê duyệt:</strong><div class="sign-row"><div class="sign-cell"><div class="line"></div><div class="caption">(Chữ ký Lãnh đạo)</div></div><div class="sign-cell"><div class="line"></div><div class="caption">(Ngày)</div></div></div></div></div>'
        . '</main><script>window.addEventListener("load", function(){ window.print(); });</script></body></html>';
        exit;
    }

Html::header('Kế hoạch kiểm kê tài sản (BM-07)', $_SERVER['PHP_SELF'], 'tools', 'departmentassets_bm07');
echo "<div class='container-fluid'>";
echo "<div class='d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3'><h2>Kế hoạch kiểm kê tài sản (BM-07)</h2><div class='d-flex flex-wrap align-items-center gap-2'>";
if ($row) {
    if (PluginDepartmentassetsBm07::canSubmit($row)) echo "<form method='post' class='m-0'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('id', ['value' => $id]) . "<button class='btn btn-warning' name='submit_bm07' value='1'>Trình duyệt</button></form>";
    if (PluginDepartmentassetsBm07::canApprove($row)) echo "<form method='post' class='d-flex gap-2 m-0'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('id', ['value' => $id]) . "<input class='form-control' name='approval_note' placeholder='Ý kiến phê duyệt (không bắt buộc)'><button class='btn btn-success' name='approve_bm07' value='1'>Phê duyệt</button></form>";
    if (PluginDepartmentassetsBm07::canReject($row)) echo "<form method='post' class='d-flex gap-2 m-0'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('id', ['value' => $id]) . "<input class='form-control' name='approval_note' placeholder='Ghi chú khi từ chối (không bắt buộc)'><button class='btn btn-outline-danger' name='reject_bm07' value='1'>Từ chối</button></form>";
    if (PluginDepartmentassetsBm07::canDelete($row)) echo "<form method='post' class='m-0' onsubmit='return confirm(&quot;Xóa bản nháp BM-07 này?&quot;)'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('id', ['value' => $id]) . "<button class='btn btn-danger' name='delete_bm07' value='1'>Xóa bản nháp</button></form>";
    echo "<a class='btn btn-secondary' href='" . plugin_departmentassets_bm07_e($base) . "'>Danh sách BM-07</a>";
    echo "<a class='btn btn-secondary' href='inventories.php'>Danh sách đợt kiểm kê</a>";
}
echo "</div></div>";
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
        echo "<td>" . plugin_departmentassets_bm07_e($item['originating_department']) . "</td><td>" . plugin_departmentassets_bm07_e(!empty($item['plan_date']) ? date('d/m/Y', strtotime($item['plan_date'])) : '—') . "</td>";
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
        echo "<div class='card mb-3'><div class='card-body'><div class='d-flex justify-content-between flex-wrap align-items-center'><strong>Trạng thái: " . plugin_departmentassets_bm07_e($statusLabels[$row['status']] ?? $row['status']) . "</strong><a class='btn btn-outline-primary btn-sm' href='" . plugin_departmentassets_bm07_e($base . '?id=' . $id . '&print=1') . "' target='_blank' rel='noopener'>Xuất PDF</a></div>";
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
    if ($editable) {
        echo "<style>
        .bm07-editor .bm07-logo { display:block; width:100%; max-height:35mm; object-fit:contain; margin:0 auto 4mm; }
        .bm07-editor { width:210mm; max-width:100%; min-height:297mm; margin:0 auto; padding:22mm 25mm; background:#fff; color:#000; font-family:'Times New Roman',Times,serif; font-size:12pt; line-height:1.45; box-shadow:0 1px 8px #bbb; }
        .bm07-editor .rule { width:62%; margin:0 auto; border-top:1px dashed #222; }
        .bm07-editor h3 { margin:4mm 0 0; text-align:center; font-size:14pt; font-weight:bold; }
        .bm07-editor .form-code { text-align:center; font-weight:bold; margin-bottom:4mm; }
        .bm07-editor .row.g-3 { display:block; }
        .bm07-editor .row.g-3 > [class*='col-'] { width:100%; max-width:100%; margin:5mm 0 0; }
        .bm07-editor .form-label { display:block; margin-bottom:1mm; font-weight:bold; }
        .bm07-editor .form-control { border:0; border-bottom:1px solid #111; border-radius:0; background:transparent; color:#000; box-shadow:none; font-family:inherit; font-size:12pt; padding:1mm 0; }
        .bm07-editor textarea.form-control { min-height:16mm; }
        .bm07-editor .editor-actions { margin-top:10mm; }
        @media screen { .bm07-editor { margin-bottom:20px; } }
        </style><div class='bm07-editor'><form method='post'>" . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]) . Html::hidden('id', ['value' => $id]);
        echo "<img class='bm07-logo' src='" . plugin_departmentassets_bm07_e($CFG_GLPI['root_doc'] . '/plugins/departmentassets/doc/TieudeBM07.png') . "' alt='Tiêu đề BM-07'><div class='rule'></div><h3>KẾ HOẠCH KIỂM KÊ TÀI SẢN</h3><div class='form-code'>(BM07/QT-TSCĐ)</div><div class='rule'></div>";
        echo "<div class='row g-3'><div class='col-md-4'><label class='form-label'>Mã BM-07:</label><input class='form-control' name='code' required maxlength='64' pattern='[A-Za-z0-9_-]{3,64}' value='" . $v('code') . "' placeholder='BM07-2027-01'></div>";
        echo "<div class='col-md-4'><label class='form-label'>Phòng khởi xướng:</label><input class='form-control' name='originating_department' required value='" . $v('originating_department', $defaultOrigin) . "'></div>";
        echo "<div class='col-md-4'><label class='form-label'>Ngày lập kế hoạch:</label><input class='form-control' type='date' name='plan_date' value='" . $v('plan_date', $today) . "'></div>";
        echo "<div class='col-12'><label class='form-label'>Phạm vi kiểm kê:</label><textarea class='form-control' name='scope_text' rows='2'>" . $v('scope_text') . "</textarea></div>";
        echo "<div class='col-12'><label class='form-label'>Phương pháp kiểm kê:</label><textarea class='form-control' name='method_text' rows='2'>" . $v('method_text') . "</textarea></div>";
        echo "<div class='col-md-3'><label class='form-label'>Thời gian thực hiện - Từ:</label><input class='form-control' type='date' name='start_date' value='" . $v('start_date') . "'></div>";
        echo "<div class='col-md-3'><label class='form-label'>Đến:</label><input class='form-control' type='date' name='end_date' value='" . $v('end_date') . "'></div>";
        echo "<div class='col-md-6'><label class='form-label'>Ban kiểm kê:</label><input class='form-control' name='committee_text' value='" . $v('committee_text', $defaultCreatorName) . "'></div>";
        echo "<div class='col-12 editor-actions'><button class='btn btn-primary' name='save_bm07' value='1'>Lưu bản nháp</button> <a class='btn btn-secondary' href='" . plugin_departmentassets_bm07_e($base . ($id ? '?id=' . $id : '')) . "'>Hủy</a></div></div></form></div>";
    } elseif ($row) {
        $dateText = function ($value) {
            if (!$value || $value === '0000-00-00') return '____ / ____ / ______';
            $time = strtotime($value);
            return $time ? date('d / m / Y', $time) : '____ / ____ / ______';
        };
        echo "<style>
        .bm07-paper-preview .bm07-logo { display:block; width:100%; max-height:35mm; object-fit:contain; margin:0 auto 4mm; }
        .bm07-paper-preview { width: 210mm; max-width: 100%; min-height: 297mm; margin: 0 auto; padding: 22mm 25mm; background: #fff; color: #000; font-family: 'Times New Roman', Times, serif; font-size: 12pt; line-height: 1.45; box-shadow: 0 1px 8px #bbb; }
        .bm07-paper-preview .rule { width: 62%; margin: 0 auto; border-top: 1px dashed #222; }
        .bm07-paper-preview h3 { margin: 4mm 0 0; text-align: center; font-size: 14pt; font-weight: bold; }
        .bm07-paper-preview .form-code { text-align: center; font-weight: bold; margin-bottom: 4mm; }
        .bm07-paper-preview .field { margin-top: 5mm; }
        .bm07-paper-preview .writing { min-height: 16mm; border-bottom: 1px solid #111; margin-top: 4mm; }
        .bm07-paper-preview .signature { margin-top: 5mm; }
        .bm07-paper-preview .signature-line { width: 48%; border-bottom: 1px solid #111; margin-top: 18mm; }
        .bm07-paper-preview .signature-caption { margin-top: 1mm; font-style: italic; }
        </style>";
        echo "<div class='bm07-paper-preview'><img class='bm07-logo' src='" . plugin_departmentassets_bm07_e($CFG_GLPI['root_doc'] . '/plugins/departmentassets/doc/TieudeBM07.png') . "' alt='Tiêu đề BM-07'><div class='rule'></div><h3>KẾ HOẠCH KIỂM KÊ TÀI SẢN</h3><div class='form-code'>(BM07/QT-TSCĐ)</div><div class='rule'></div>";
        echo "<div class='field'><strong>Mã BM-07:</strong> " . plugin_departmentassets_bm07_e($row['code']) . "</div>";
        echo "<div class='field'><strong>Phòng khởi xướng:</strong> " . plugin_departmentassets_bm07_e($row['originating_department']) . "</div>";
        echo "<div class='field'><strong>Ngày lập kế hoạch:</strong> " . $dateText($row['plan_date']) . "</div>";
        echo "<div class='field'><strong>Phạm vi kiểm kê:</strong><div class='writing'>" . (trim((string) $row['scope_text']) !== '' ? nl2br(plugin_departmentassets_bm07_e($row['scope_text'])) : '&nbsp;') . "</div></div>";
        echo "<div class='field'><strong>Phương pháp kiểm kê:</strong><div class='writing'>" . (trim((string) $row['method_text']) !== '' ? nl2br(plugin_departmentassets_bm07_e($row['method_text'])) : '&nbsp;') . "</div></div>";
        echo "<div class='field'><strong>Thời gian thực hiện:</strong><div style='margin-top:4mm'>Từ " . $dateText($row['start_date']) . " đến " . $dateText($row['end_date']) . "</div></div>";
        echo "<div class='signature'><strong>Ban kiểm kê:</strong> " . plugin_departmentassets_bm07_e($row['committee_text'] ?: getUserName((int) $row['created_by'])) . "<div class='signature-line'></div><div class='signature-caption'>(Chữ ký)</div><div style='margin-top:12mm'><strong>Phê duyệt:</strong><div class='row' style='margin:27mm 8mm 0 12mm;text-align:center'><div class='col-6'><div style='border-bottom:1px solid #111'></div><em>(Chữ ký Lãnh đạo)</em></div><div class='col-6'><div style='border-bottom:1px solid #111'></div><em>(Ngày)</em></div></div></div></div></div>";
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
        $isBm07Locked = $row['status'] === 'approved';
        PluginDepartmentassetsIsoFilePattern::showSection(
            'BM07',
            $id,
            $isBm07Locked,
            $CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/iso_documents.php'
        );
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
