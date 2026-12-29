<?php
include('../../../inc/includes.php');
Session::checkCentralAccess();
require_once __DIR__ . '/../inc/isofilepattern.class.php';
require_once __DIR__ . '/../inc/permission.class.php';

if (!PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsIsoFilePattern::RIGHT_MANAGE)) {
    Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
}

global $DB, $CFG_GLPI;
$types = PluginDepartmentassetsIsoFilePattern::formTypes();
$selectedType = (string) ($_GET['form_type'] ?? $_POST['form_type'] ?? 'BM07');
if (!isset($types[$selectedType])) {
    $selectedType = 'BM07';
}
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['save_pattern'])) {
        $id = (int) ($_POST['id'] ?? 0);
        $pattern = trim((string) ($_POST['pattern'] ?? ''));
        // Normalize both single- and double-encoded angle brackets.
        for ($i = 0; $i < 3; $i++) {
            $decoded = html_entity_decode($pattern, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $pattern) {
                break;
            }
            $pattern = $decoded;
        }
        $comment = trim((string) ($_POST['comment'] ?? ''));
        $sortOrder = (int) ($_POST['sort_order'] ?? 0);
        $active = isset($_POST['is_active']) ? 1 : 0;
        $regex = PluginDepartmentassetsIsoFilePattern::patternToRegex($pattern);
        if ($pattern === '' || strlen($pattern) > 1000 || $regex === null || @preg_match($regex, '') === false) {
            $error = 'Quy tắc không hợp lệ hoặc vượt quá 1.000 ký tự.';
        } else {
            $now = date('Y-m-d H:i:s');
            $values = [
                'form_type' => $selectedType,
                'pattern' => $pattern,
                'is_active' => $active,
                'sort_order' => $sortOrder,
                'comment' => $comment,
                'updated_by' => (int) Session::getLoginUserID(),
                'date_mod' => $now
            ];
            if ($id > 0) {
                $ok = $DB->update(PluginDepartmentassetsIsoFilePattern::TABLE, $values, ['id' => $id, 'form_type' => $selectedType]);
            } else {
                $values['created_by'] = (int) Session::getLoginUserID();
                $values['date_creation'] = $now;
                $ok = $DB->insert(PluginDepartmentassetsIsoFilePattern::TABLE, $values);
            }
            if ($ok) {
                Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/iso_filepatterns.php?form_type=' . rawurlencode($selectedType) . '&saved=1');
            }
            $error = 'Không lưu được quy tắc tên file.';
        }
    } elseif (isset($_POST['delete_pattern'])) {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0 && $DB->delete(PluginDepartmentassetsIsoFilePattern::TABLE, ['id' => $id, 'form_type' => $selectedType])) {
            Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/iso_filepatterns.php?form_type=' . rawurlencode($selectedType) . '&deleted=1');
        }
        $error = 'Không xóa được quy tắc.';
    }
}
if (isset($_GET['saved'])) $message = 'Đã lưu quy tắc tên file.';
if (isset($_GET['deleted'])) $message = 'Đã xóa quy tắc tên file.';
if ($error !== '') $message = $error;

Html::header('Quy tắc tên file ISO', $_SERVER['PHP_SELF'], 'tools', 'departmentassets_inventory');
echo "<div class='container-fluid'><h2>Quy tắc tên file ISO</h2>";
if ($message !== '') {
    echo "<div class='alert alert-" . ($error !== '' ? 'danger' : 'success') . "'>" . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</div>";
}
echo "<div class='alert alert-info'>Các quy tắc đang kích hoạt được áp dụng theo từng biểu mẫu. Tên file phải khớp ít nhất một quy tắc. Nếu biểu mẫu chưa có quy tắc kích hoạt thì chấp nhận mọi tên file. Dấu * cũng có nghĩa là chấp nhận mọi tên file.</div>";
echo "<div class='card mb-3'><div class='card-body'><form method='get' class='row g-2 align-items-end'><div class='col-md-5'><label class='form-label'>Biểu mẫu</label><select class='form-select' name='form_type'>";
foreach ($types as $code => $label) {
    echo "<option value='" . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . "'" . ($selectedType === $code ? ' selected' : '') . ">" . htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</option>";
}
echo "</select></div><div class='col-md-3'><button class='btn btn-secondary' type='submit'>Xem quy tắc</button></div></form></div></div>";

echo "<div class='card mb-3'><div class='card-header'><strong>Thêm quy tắc</strong></div><div class='card-body'><form method='post'>";
echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
echo Html::hidden('form_type', ['value' => $selectedType]);
echo "<div class='row g-2'><div class='col-md-6'><label class='form-label'>Mẫu tên file</label><input class='form-control' name='pattern' maxlength='1000' required placeholder='BM07_<username>_{yyyymmdd}_###.pdf'></div>";
echo "<div class='col-md-2'><label class='form-label'>Thứ tự</label><input class='form-control' type='number' name='sort_order' value='0'></div>";
echo "<div class='col-md-2'><label class='form-label'>Ghi chú</label><input class='form-control' name='comment'></div>";
echo "<div class='col-md-2 d-flex align-items-end'><label class='form-check'><input class='form-check-input' type='checkbox' name='is_active' value='1' checked> Kích hoạt</label></div></div>";
echo "<div class='mt-3'><button class='btn btn-primary' type='submit' name='save_pattern' value='1'>Thêm quy tắc</button></div></form></div></div>";

echo "<div class='card mb-3'><div class='card-header'><strong>Quy tắc hiện có – " . htmlspecialchars($types[$selectedType], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</strong></div><div class='table-responsive'><table class='table table-striped mb-0'><thead><tr><th>Mẫu tên file</th><th>Thứ tự</th><th>Trạng thái</th><th>Ghi chú</th><th>Thao tác</th></tr></thead><tbody>";
$rows = PluginDepartmentassetsIsoFilePattern::getPatterns($selectedType);
if (!$rows) {
    echo "<tr><td colspan='5' class='text-muted text-center'>Chưa cấu hình quy tắc. Hiện tại mọi tên file đều được chấp nhận.</td></tr>";
}
foreach ($rows as $row) {
    echo "<tr><td colspan='5'><form method='post' class='row g-2 align-items-center'>";
    echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
    echo Html::hidden('form_type', ['value' => $selectedType]);
    echo Html::hidden('id', ['value' => (int) $row['id']]);
    $displayPattern = (string) $row['pattern'];
    for ($i = 0; $i < 3; $i++) {
        $decoded = html_entity_decode($displayPattern, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $displayPattern) {
            break;
        }
        $displayPattern = $decoded;
    }
    echo "<div class='col-md-5'><input class='form-control' name='pattern' maxlength='1000' required value='" . htmlspecialchars($displayPattern, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "'></div>";
    echo "<div class='col-md-1'><input class='form-control' type='number' name='sort_order' value='" . (int) $row['sort_order'] . "'></div>";
    echo "<div class='col-md-2'><label class='form-check'><input class='form-check-input' type='checkbox' name='is_active' value='1'" . ((int) $row['is_active'] ? ' checked' : '') . "> Kích hoạt</label></div>";
    echo "<div class='col-md-2'><input class='form-control' name='comment' value='" . htmlspecialchars($row['comment'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "' placeholder='Ghi chú'></div>";
    echo "<div class='col-md-2 d-flex gap-1'><button class='btn btn-sm btn-primary' name='save_pattern' value='1'>Lưu</button><button class='btn btn-sm btn-outline-danger' name='delete_pattern' value='1' onclick='return confirm(&quot;Xóa quy tắc này?&quot;)'>Xóa</button></div></form></td></tr>";
}
echo "</tbody></table></div></div>";

echo "<div class='card'><div class='card-header'><strong>Cú pháp quy tắc</strong></div><div class='card-body'><ul class='mb-0'>";
echo "<li><code>#</code>: một chữ số; <code>###</code>: đúng ba chữ số.</li>";
echo "<li><code>&lt;username&gt;</code>: một chuỗi ký tự bất kỳ, không đối chiếu tài khoản GLPI hoặc Windows.</li>";
echo "<li><code>{yyyy}</code>, <code>{yyyymmdd}</code>, <code>{mmyyyy}</code>: lần lượt 4, 8, 6 chữ số.</li>";
echo "<li><code>*</code>: mọi chuỗi ký tự. Ký tự khác được so khớp nguyên văn.</li>";
echo "<li>Quy tắc áp dụng cho toàn bộ tên file, bao gồm phần mở rộng. Các quy tắc kích hoạt được kiểm tra theo thứ tự; chỉ cần khớp một quy tắc.</li>";
echo "</ul></div></div></div>";
Html::footer();
