<?php
include('../../../inc/includes.php');
Session::checkLoginUser();
require_once __DIR__ . '/../inc/workflow.class.php';
global $DB, $CFG_GLPI;

if (!PluginDepartmentassetsWorkflow::hasRight(PluginDepartmentassetsWorkflow::RIGHT_VIEW)
    && !PluginDepartmentassetsWorkflow::hasRight(PluginDepartmentassetsWorkflow::RIGHT_MANAGE)) {
    Html::displayNotFoundError();
    exit;
}

Html::header('Quy trình BM01–BM03', $_SERVER['PHP_SELF'], 'tools', 'plugindepartmentassetsmenu');
echo '<div class="container-fluid"><h2>Danh sách quy trình BM01–BM03</h2>';
echo '<table class="table table-hover"><thead><tr><th>Ticket</th><th>Tiêu đề</th><th>Trạng thái</th><th>Người đang xử lý</th><th>Ngày tạo</th></tr></thead><tbody>';
foreach ($DB->request([
    'SELECT' => ['id', 'tickets_id', 'entities_id', 'status', 'current_users_id', 'date_creation'],
    'FROM' => PluginDepartmentassetsWorkflow::TABLE,
    'ORDER' => 'w.date_creation DESC',
    'LIMIT' => 500
]) as $row) {
    $ticketItem = new Ticket();
    if (!$ticketItem->getFromDB((int) $row['tickets_id'])
        || !PluginDepartmentassetsWorkflow::canAccessTicket($ticketItem->fields)) continue;
    $url = $CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/workflow.php?tickets_id=' . (int) $row['tickets_id'];
    echo '<tr><td><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">#' . (int) $row['tickets_id'] . '</a></td><td>'
        . htmlspecialchars((string) $ticketItem->fields['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td><td>'
        . htmlspecialchars((string) $row['status'], ENT_QUOTES, 'UTF-8') . '</td><td>'
        . htmlspecialchars($row['current_users_id'] ? getUserName((int) $row['current_users_id']) : '—', ENT_QUOTES, 'UTF-8')
        . '</td><td>' . htmlspecialchars((string) $row['date_creation'], ENT_QUOTES, 'UTF-8') . '</td></tr>';
}
echo '</tbody></table></div>';
Html::footer();
