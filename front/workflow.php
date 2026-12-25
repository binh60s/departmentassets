<?php
include('../../../inc/includes.php');
Session::checkLoginUser();
require_once __DIR__ . '/../inc/workflow.class.php';

global $DB, $CFG_GLPI;

function plugin_departmentassets_workflow_e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$ticketsId = (int) ($_GET['tickets_id'] ?? $_POST['tickets_id'] ?? 0);
$ticket = new Ticket();
if ($ticketsId <= 0 || !$ticket->getFromDB($ticketsId)
    || !PluginDepartmentassetsWorkflow::canAccessTicket($ticket->fields)) {
    Html::displayNotFoundError();
    exit;
}

$workflow = PluginDepartmentassetsWorkflow::getByTicket($ticketsId);
if (!$workflow && isset($_POST['start_workflow'])) {
    $workflowId = PluginDepartmentassetsWorkflow::createForTicket($ticket->fields);
    if ($workflowId) {
        Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/workflow.php?tickets_id=' . $ticketsId);
    }
}
if (!$workflow) {
    // BM01 initiation is available to every user who can access this Ticket.
    Html::header('Quy trình BM01–BM03', $_SERVER['PHP_SELF'], 'tools', 'plugindepartmentassetsmenu');
    echo '<div class="center"><div class="alert alert-info">Ticket này chưa được khởi tạo quy trình BM01–BM03.</div>';
    echo '<form method="post">';
    echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
    echo Html::hidden('tickets_id', ['value' => $ticketsId]);
    echo '<button class="btn btn-primary" type="submit" name="start_workflow" value="1">Khởi tạo quy trình từ Ticket này</button></form></div>';
    Html::footer();
    exit;
}
if (!PluginDepartmentassetsWorkflow::hasRight(PluginDepartmentassetsWorkflow::RIGHT_VIEW)
    && !PluginDepartmentassetsWorkflow::hasRight(PluginDepartmentassetsWorkflow::RIGHT_ROUTE)
    && !PluginDepartmentassetsWorkflow::hasRight(PluginDepartmentassetsWorkflow::RIGHT_MANAGE)
    && (int) ($workflow['created_by'] ?? 0) !== (int) Session::getLoginUserID()) {
    Html::displayNotFoundError();
    exit;
}
$forms = PluginDepartmentassetsWorkflow::getForms((int) $workflow['id']);

$printType = (string) ($_GET['print'] ?? '');
if (in_array($printType, ['BM01', 'BM02', 'BM03'], true) && isset($forms[$printType])) {
    $printForm = $forms[$printType];
    if ($printType === 'BM01' && strpos((string) $printForm['content_html'], 'BM01/QT-TSCĐ') === false) {
        $printForm['content_html'] = PluginDepartmentassetsWorkflow::buildBm01Html($ticket->fields);
    }
    echo '<!doctype html><html lang="vi"><head><meta charset="utf-8"><title>'
        . plugin_departmentassets_workflow_e($printType . ' - Ticket #' . $ticketsId)
        . '</title><style>
        @page { size: A4 portrait; margin: 20mm 22mm; }
        body { margin: 0; color: #000; background: #fff; font-family: "Times New Roman", Times, serif; font-size: 12pt; line-height: 1.35; }
        .print-actions { margin: 12px auto; text-align: center; }
        .paper { width: 100%; max-width: 166mm; margin: 0 auto; }
        .bm-document { font-family: "Times New Roman", Times, serif; font-size: 12pt; line-height: 1.35; color: #000; }
        .bm-document table { border-collapse: collapse; }
        .bm-document td { vertical-align: top; }
        @media print { .print-actions { display: none; } }
        </style></head><body><div class="print-actions"><button onclick="window.print()">In / Lưu PDF</button></div><main class="paper">'
        . ($printType === 'BM01'
            ? PluginDepartmentassetsWorkflow::buildBm01Html($ticket->fields)
            : Html::clean((string) $printForm['content_html']))
        . '</main></body></html>';
    exit;
}

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_form'])) {
    $formType = (string) ($_POST['form_type'] ?? '');
    $content = (string) ($_POST['content_html'] ?? '');
    if (!in_array($formType, ['BM01', 'BM02', 'BM03'], true)) {
        $error = 'Loại biểu mẫu không hợp lệ.';
    } elseif (PluginDepartmentassetsWorkflow::saveDraft($workflow, $formType, $content)) {
        Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/workflow.php?tickets_id=' . $ticketsId . '&saved=1');
    } else {
        $error = 'Không thể lưu bản nháp. Kiểm tra quyền hoặc trạng thái biểu mẫu.';
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['route_workflow'])) {
    $formId = (int) ($_POST['forms_id'] ?? 0);
    $form = null;
    foreach ($forms as $candidate) {
        if ((int) $candidate['id'] === $formId) $form = $candidate;
    }
    $action = (string) ($_POST['route_action'] ?? 'forward');
    $targetUser = (int) ($_POST['target_users_id'] ?? 0);
    $note = trim((string) ($_POST['note'] ?? ''));
    if ($note === '' || !$form || !PluginDepartmentassetsWorkflow::route($workflow, $form, $action, $targetUser, $note)) {
        $error = 'Không thể chuyển giao. Cần có người nhận, ý kiến và quyền điều phối phù hợp.';
    } else {
        Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/workflow.php?tickets_id=' . $ticketsId . '&routed=1');
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['complete_workflow'])) {
    if (PluginDepartmentassetsWorkflow::complete($workflow, (string) ($_POST['note'] ?? ''))) {
        Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/workflow.php?tickets_id=' . $ticketsId . '&completed=1');
    }
    $error = 'Không thể hoàn tất quy trình.';
}

$workflow = PluginDepartmentassetsWorkflow::getByTicket($ticketsId);
$forms = PluginDepartmentassetsWorkflow::getForms((int) $workflow['id']);
$events = [];
foreach ($DB->request([
    'FROM' => PluginDepartmentassetsWorkflow::EVENTS,
    'WHERE' => ['workflows_id' => (int) $workflow['id']],
    'ORDER' => 'date_creation DESC'
]) as $event) $events[] = $event;

if (isset($_GET['saved'])) $message = 'Đã lưu bản nháp biểu mẫu.';
if (isset($_GET['routed'])) $message = 'Đã chuyển giao và khóa phiên bản biểu mẫu vừa trình.';
if (isset($_GET['completed'])) $message = 'Đã hoàn tất quy trình.';
if ($error !== '') $message = $error;

Html::header('Quy trình BM01–BM03', $_SERVER['PHP_SELF'], 'tools', 'plugindepartmentassetsmenu');
echo '<div class="container-fluid">';
echo '<h2>Quy trình bảo trì / sửa chữa / nâng cấp</h2>';
echo '<p><strong>Ticket #' . $ticketsId . '</strong> — ' . plugin_departmentassets_workflow_e($ticket->fields['name'] ?? '') . '</p>';
if ($message !== '') echo '<div class="alert alert-info">' . plugin_departmentassets_workflow_e($message) . '</div>';
echo '<p>Trạng thái quy trình: <strong>' . plugin_departmentassets_workflow_e($workflow['status']) . '</strong>';
if (!empty($workflow['current_users_id'])) echo ' · Người đang xử lý: ' . plugin_departmentassets_workflow_e(getUserName((int) $workflow['current_users_id']));
echo '</p>';

foreach (['BM01' => 'Phiếu yêu cầu bảo trì / sửa chữa / nâng cấp', 'BM02' => 'Kế hoạch bảo trì / sửa chữa / nâng cấp', 'BM03' => 'Biên bản nghiệm thu'] as $type => $title) {
    $form = $forms[$type] ?? null;
    $printUrl = $CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/workflow.php?tickets_id=' . $ticketsId . '&print=' . $type;
    echo '<section class="card mb-3"><div class="card-header"><strong>' . $type . ' — ' . plugin_departmentassets_workflow_e($title) . '</strong> <a class="btn btn-sm btn-outline-secondary" target="_blank" href="' . plugin_departmentassets_workflow_e($printUrl) . '">In / Lưu PDF</a>';
    if ($form) echo ' · Phiên bản ' . (int) $form['version'] . ' · ' . plugin_departmentassets_workflow_e($form['status']);
    echo '</div><div class="card-body">';
    if ($form && $form['status'] === 'submitted') {
        echo '<div class="alert alert-secondary">Phiên bản đã trình được khóa để bảo toàn lịch sử.</div>';
        $submittedContent = (string) $form['content_html'];
        if ($type === 'BM01' && strpos($submittedContent, 'BM01/QT-TSCĐ') === false) {
            $submittedContent = PluginDepartmentassetsWorkflow::buildBm01Html($ticket->fields);
        }
        if ($type === 'BM01') {
            // buildBm01Html escapes every Ticket-derived value and emits fixed markup.
            // Do not pass this trusted document through Html::clean(), which strips
            // presentation markup (tables, line breaks and inline layout styles).
            echo '<div class="departmentassets-workflow-content bm-document">'
                . PluginDepartmentassetsWorkflow::buildBm01Html($ticket->fields)
                . '</div>';
        } else {
            echo '<div class="departmentassets-workflow-content">' . Html::clean($submittedContent) . '</div>';
        }
    } else {
        $content = $form ? (string) $form['content_html'] : '';
        if ($type === 'BM01') {
            if (!$form || strpos($content, 'BM01/QT-TSCĐ') === false) {
                $content = PluginDepartmentassetsWorkflow::buildBm01Html($ticket->fields);
            }
        }
        if (!$form && in_array($type, ['BM02', 'BM03'], true)) {
            $content = PluginDepartmentassetsWorkflow::getDefaultTemplate($type, $ticketsId);
        }
        // BM01 is a read-only rendering of the native GLPI Ticket and its Ticket Template content.
        // BM02/BM03 remain editable in their own rich-text form pages.
        $canEdit = $type !== 'BM01' && (!$form
            ? PluginDepartmentassetsWorkflow::hasRight(PluginDepartmentassetsWorkflow::RIGHT_MANAGE)
            : PluginDepartmentassetsWorkflow::canEditForm($workflow, $form));
        if ($canEdit) {
            echo '<form method="post">';
            echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
            echo Html::hidden('tickets_id', ['value' => $ticketsId]);
            echo Html::hidden('form_type', ['value' => $type]);
            Html::textarea([
                'name' => 'content_html',
                'value' => $content,
                'enable_richtext' => true,
                'enable_fileupload' => false,
                'enable_images' => false,
                'cols' => 12,
                'rows' => 24,
            ]);
            echo '<p class="text-muted">Mẫu biểu đã được điền sẵn. Nhập hoặc chỉnh sửa nội dung trực tiếp trong biểu mẫu; bản trình sẽ được khóa và lưu phiên bản.</p>';
            echo '<button class="btn btn-primary" type="submit" name="save_form" value="1">Lưu bản nháp ' . $type . '</button>';
            echo '</form>';
        } elseif ($form || $type === 'BM01') {
            if ($type === 'BM01') {
                // This renderer escapes all dynamic Ticket values; preserve its ISO layout.
                echo '<div class="departmentassets-workflow-content bm-document">'
                    . PluginDepartmentassetsWorkflow::buildBm01Html($ticket->fields)
                    . '</div>';
                echo '<p class="text-muted">BM01 được dựng từ thông tin Ticket GLPI. Các trường nhập liệu ban đầu do Ticket Template của GLPI quản lý.</p>';
            } else {
                echo '<div class="departmentassets-workflow-content">' . Html::clean($content) . '</div>';
            }
        } else {
            echo '<p class="text-muted">Chưa tạo biểu mẫu này.</p>';
        }
    }
    if ($form && in_array($form['status'], ['draft', 'submitted', 'approved'], true)
        && PluginDepartmentassetsWorkflow::hasRight(PluginDepartmentassetsWorkflow::RIGHT_ROUTE)) {
        echo '<form method="post" class="mt-3">';
        echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
        echo Html::hidden('tickets_id', ['value' => $ticketsId]);
        echo Html::hidden('forms_id', ['value' => (int) $form['id']]);
        echo '<div class="row"><div class="col-md-3"><select class="form-select" name="route_action"><option value="forward">Chuyển tiếp</option><option value="return">Trả lại</option><option value="reassign">Giao lại</option><option value="approve">Xác nhận / Phê duyệt</option></select></div>';
        echo '<div class="col-md-3"><select class="form-select" name="target_users_id" required><option value="">Chọn người nhận</option>';
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_users', 'WHERE' => ['is_active' => 1], 'ORDER' => 'name ASC', 'LIMIT' => 500]) as $user) {
            echo '<option value="' . (int) $user['id'] . '">' . plugin_departmentassets_workflow_e(getUserName((int) $user['id'])) . '</option>';
        }
        echo '</select></div><div class="col-md-4"><input class="form-control" name="note" required placeholder="Ý kiến / nội dung chuyển giao"></div>';
        echo '<div class="col-md-2"><button class="btn btn-outline-primary" type="submit" name="route_workflow" value="1">Chuyển</button></div></div></form>';
    }
    echo '</div></section>';
}

echo '<h3>Lịch sử điều phối</h3><table class="table table-bordered"><thead><tr><th>Thời điểm</th><th>Thao tác</th><th>Người thực hiện</th><th>Người nhận</th><th>Ý kiến</th></tr></thead><tbody>';
$eventLabels = [
    'created' => 'Khởi tạo quy trình',
    'draft_saved' => 'Lưu bản nháp',
    'forward' => 'Chuyển tiếp',
    'return' => 'Trả lại',
    'reassign' => 'Giao lại',
    'approve' => 'Xác nhận / Phê duyệt',
    'completed' => 'Hoàn tất quy trình',
];
foreach ($events as $event) {
    $eventLabel = $eventLabels[$event['action']] ?? $event['action'];
    echo '<tr><td>' . plugin_departmentassets_workflow_e($event['date_creation']) . '</td><td>'
        . plugin_departmentassets_workflow_e($eventLabel) . '</td><td>'
        . plugin_departmentassets_workflow_e($event['from_users_id'] ? getUserName((int) $event['from_users_id']) : '—')
        . '</td><td>' . plugin_departmentassets_workflow_e($event['to_users_id'] ? getUserName((int) $event['to_users_id']) : '—')
        . '</td><td>' . nl2br(plugin_departmentassets_workflow_e($event['note'])) . '</td></tr>';
}
echo '</tbody></table>';
if ($workflow['status'] === 'in_progress' && PluginDepartmentassetsWorkflow::hasRight(PluginDepartmentassetsWorkflow::RIGHT_MANAGE)) {
    echo '<form method="post">' . Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)])
        . Html::hidden('tickets_id', ['value' => $ticketsId])
        . '<button class="btn btn-success" type="submit" name="complete_workflow" value="1">Hoàn tất quy trình</button></form>';
}
echo '</div>';
Html::footer();
