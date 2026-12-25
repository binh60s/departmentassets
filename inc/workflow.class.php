<?php

if (!defined('GLPI_ROOT')) {
    die('Direct access not allowed');
}

/**
 * Flexible BM01-BM03 workflow attached to one existing GLPI Ticket.
 * Routed form versions are immutable; returned forms are continued as a new version.
 */
class PluginDepartmentassetsWorkflow
{
    const TABLE = 'glpi_plugin_departmentassets_workflows';
    const FORMS = 'glpi_plugin_departmentassets_workflow_forms';
    const EVENTS = 'glpi_plugin_departmentassets_workflow_events';

    const RIGHT_VIEW = 524288;
    const RIGHT_CREATE = 1048576;
    const RIGHT_ROUTE = 2097152;
    const RIGHT_MANAGE = 4194304;

    public static function installSchema()
    {
        global $DB;
        $queries = [
            "CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `tickets_id` int unsigned NOT NULL,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `status` varchar(24) NOT NULL DEFAULT 'in_progress',
                `current_users_id` int unsigned DEFAULT NULL,
                `created_by` int unsigned NOT NULL,
                `date_creation` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `date_mod` timestamp NULL DEFAULT NULL,
                `completed_by` int unsigned DEFAULT NULL,
                `completed_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `tickets_id` (`tickets_id`),
                KEY `entities_id` (`entities_id`),
                KEY `current_users_id` (`current_users_id`),
                KEY `status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `" . self::FORMS . "` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `workflows_id` int unsigned NOT NULL,
                `form_type` varchar(8) NOT NULL,
                `version` int unsigned NOT NULL DEFAULT 1,
                `content_html` mediumtext,
                `status` varchar(24) NOT NULL DEFAULT 'draft',
                `created_by` int unsigned NOT NULL,
                `date_creation` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `submitted_by` int unsigned DEFAULT NULL,
                `submitted_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `workflow_form_version` (`workflows_id`,`form_type`,`version`),
                KEY `workflows_id` (`workflows_id`),
                KEY `form_type_status` (`form_type`,`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `" . self::EVENTS . "` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `workflows_id` int unsigned NOT NULL,
                `forms_id` int unsigned DEFAULT NULL,
                `action` varchar(24) NOT NULL,
                `from_users_id` int unsigned DEFAULT NULL,
                `to_users_id` int unsigned DEFAULT NULL,
                `note` text,
                `date_creation` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `workflows_id` (`workflows_id`),
                KEY `forms_id` (`forms_id`),
                KEY `to_users_id` (`to_users_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ];
        foreach ($queries as $query) {
            if (!$DB->queryOrDie($query, 'Install BM01-BM03 workflow schema')) {
                return false;
            }
        }
        return true;
    }

    public static function getDefaultTemplate($formType, $ticketId)
    {
        $ticketCode = 'BM01-' . (int) $ticketId;
        $style = 'font-family:Times New Roman,serif;font-size:12pt;color:#000;';
        if ($formType === 'BM02') {
            return '<div style="' . $style . '">'
                . '<h3 style="text-align:center">KẾ HOẠCH BẢO TRÌ / SỬA CHỮA / NÂNG CẤP</h3>'
                . '<p style="text-align:center"><strong>BM02/QT-TSCĐ</strong></p>'
                . '<table style="width:100%;border-collapse:collapse" border="1" cellpadding="6">'
                . '<tr><td style="width:30%"><strong>Mã yêu cầu</strong></td><td>' . $ticketCode . '</td></tr>'
                . '<tr><td><strong>Mô tả công việc</strong></td><td>&nbsp;</td></tr>'
                . '<tr><td><strong>Thời gian dự kiến</strong></td><td>Từ ngày: ............ &nbsp; Đến ngày: ............</td></tr>'
                . '<tr><td><strong>Nhân sự phụ trách</strong></td><td>&nbsp;</td></tr>'
                . '<tr><td><strong>Nguồn lực cần thiết</strong></td><td>&nbsp;</td></tr>'
                . '</table><br><table style="width:100%;border-collapse:collapse;text-align:center" cellpadding="6">'
                . '<tr><td><strong>PHÒNG NHÂN SỰ</strong></td><td><strong>PHÒNG IT</strong></td></tr>'
                . '<tr><td style="height:95px;vertical-align:bottom">Ký, ghi rõ họ tên</td><td style="vertical-align:bottom">Ký, ghi rõ họ tên</td></tr>'
                . '<tr><td><strong>PHÒNG KẾ TOÁN</strong></td><td><strong>LÃNH ĐẠO</strong></td></tr>'
                . '<tr><td style="height:95px;vertical-align:bottom">Ký, ghi rõ họ tên</td><td style="vertical-align:bottom">Ký, ghi rõ họ tên</td></tr>'
                . '</table></div>';
        }
        if ($formType === 'BM03') {
            return '<div style="' . $style . '">'
                . '<h3 style="text-align:center">BIÊN BẢN NGHIỆM THU</h3>'
                . '<p style="text-align:center"><strong>BM03/QT-TSCĐ</strong></p>'
                . '<table style="width:100%;border-collapse:collapse" border="1" cellpadding="6">'
                . '<tr><td style="width:30%"><strong>Mã yêu cầu</strong></td><td>' . $ticketCode . '</td></tr>'
                . '<tr><td><strong>Ngày nghiệm thu</strong></td><td>...... / ...... / ............</td></tr>'
                . '<tr><td><strong>Kết quả</strong></td><td>☐ Đạt yêu cầu &nbsp;&nbsp;&nbsp; ☐ Không đạt yêu cầu</td></tr>'
                . '<tr><td><strong>Mô tả vấn đề phát sinh (nếu có)</strong></td><td style="height:65px">&nbsp;</td></tr>'
                . '<tr><td><strong>Biện pháp khắc phục (nếu có)</strong></td><td style="height:65px">&nbsp;</td></tr>'
                . '</table><br><table style="width:100%;border-collapse:collapse;text-align:center" cellpadding="6">'
                . '<tr><td><strong>NGƯỜI THỰC HIỆN</strong></td><td><strong>PHÒNG IT / NHÂN SỰ</strong></td><td><strong>PHÒNG KẾ TOÁN</strong></td></tr>'
                . '<tr><td style="height:105px;vertical-align:bottom">Ký, ghi rõ họ tên</td><td style="vertical-align:bottom">Ký, ghi rõ họ tên</td><td style="vertical-align:bottom">Ký, ghi rõ họ tên</td></tr>'
                . '</table></div>';
        }
        return '';
    }

    public static function getRights()
    {
        return [
            self::RIGHT_VIEW => 'Xem quy trình BM01-BM03',
            self::RIGHT_CREATE => 'Khởi tạo quy trình từ Ticket',
            self::RIGHT_ROUTE => 'Chuyển tiếp, trả lại hoặc giao lại quy trình',
            self::RIGHT_MANAGE => 'Quản trị và hoàn tất quy trình BM01-BM03',
        ];
    }

    public static function hasRight($right)
    {
        return Session::haveRight(PluginDepartmentassetsPermission::RIGHT_NAME, (int) $right);
    }

    public static function getByTicket($ticketId)
    {
        global $DB;
        return $DB->request([
            'FROM' => self::TABLE,
            'WHERE' => ['tickets_id' => (int) $ticketId],
            'LIMIT' => 1
        ])->current();
    }

    public static function getForms($workflowId)
    {
        global $DB;
        $forms = [];
        foreach ($DB->request([
            'FROM' => self::FORMS,
            'WHERE' => ['workflows_id' => (int) $workflowId],
            'ORDER' => ['form_type ASC', 'version DESC']
        ]) as $row) {
            if (!isset($forms[$row['form_type']])) {
                $forms[$row['form_type']] = $row;
            }
        }
        return $forms;
    }

    public static function canAccessTicket($ticket)
    {
        // Use GLPI's item-level Ticket authorization. The generic READ bit is
        // not a Ticket visibility right: GLPI uses READALL, READMY,
        // READGROUP, READASSIGN and actor/validation checks instead.
        if ($ticket instanceof Ticket) {
            return $ticket->getID() > 0 && $ticket->canViewItem();
        }

        // Keep array compatibility for workflow creation callers, but reload
        // the Ticket so GLPI can evaluate its actors and current visibility.
        if (!is_array($ticket) || empty($ticket['id'])) {
            return false;
        }

        $ticketItem = new Ticket();
        return $ticketItem->getFromDB((int) $ticket['id'])
            && $ticketItem->canViewItem();
    }

    public static function canEditForm($workflow, $form)
    {
        if (!$workflow || !$form || $workflow['status'] !== 'in_progress'
            || !in_array($form['status'], ['draft', 'returned'], true)) {
            return false;
        }
        $userId = (int) Session::getLoginUserID();
        $isCurrent = (int) ($workflow['current_users_id'] ?? 0) === $userId;
        $isAuthor = (int) $form['created_by'] === $userId;
        return $isCurrent || $isAuthor || self::hasRight(self::RIGHT_MANAGE);
    }

    public static function createForTicket($ticket)
    {
        global $DB;
        // Any GLPI user who can view this Ticket may initiate its BM01.
        // Plugin workflow rights remain reserved for viewing/coordination/management.
        if (!self::canAccessTicket($ticket)) {
            return false;
        }
        $existing = self::getByTicket((int) $ticket['id']);
        if ($existing) {
            return (int) $existing['id'];
        }
        $DB->beginTransaction();
        try {
            $ok = $DB->insert(self::TABLE, [
                'tickets_id' => (int) $ticket['id'],
                'entities_id' => (int) $ticket['entities_id'],
                'status' => 'in_progress',
                'current_users_id' => (int) Session::getLoginUserID(),
                'created_by' => (int) Session::getLoginUserID(),
                'date_mod' => date('Y-m-d H:i:s')
            ]);
            if (!$ok) {
                throw new RuntimeException('Không tạo được hồ sơ workflow.');
            }
            $workflowId = (int) $DB->insertId();
            $description = (string) ($ticket['content'] ?? '');
            if (!$DB->insert(self::FORMS, [
                'workflows_id' => $workflowId,
                'form_type' => 'BM01',
                'version' => 1,
                'content_html' => $description,
                'status' => 'draft',
                'created_by' => (int) Session::getLoginUserID()
            ]) || !self::addEvent($workflowId, null, 'created', null,
                (int) Session::getLoginUserID(), 'Khởi tạo quy trình từ Ticket GLPI.')) {
                throw new RuntimeException('Không khởi tạo được biểu mẫu BM01 hoặc nhật ký.');
            }
            $DB->commit();
            return $workflowId;
        } catch (Throwable $e) {
            $DB->rollBack();
            return false;
        }
    }

    public static function addEvent($workflowId, $formId, $action, $toUserId, $fromUserId, $note)
    {
        global $DB;
        return $DB->insert(self::EVENTS, [
            'workflows_id' => (int) $workflowId,
            'forms_id' => $formId ? (int) $formId : null,
            'action' => $action,
            'from_users_id' => $fromUserId ? (int) $fromUserId : null,
            'to_users_id' => $toUserId ? (int) $toUserId : null,
            'note' => trim((string) $note)
        ]);
    }

    public static function saveDraft($workflow, $formType, $content)
    {
        global $DB;
        $forms = self::getForms((int) $workflow['id']);
        $form = $forms[$formType] ?? null;
        if ($form && !self::canEditForm($workflow, $form)) {
            return false;
        }
        if (!$form) {
            if (!self::hasRight(self::RIGHT_MANAGE)
                || !in_array($formType, ['BM02', 'BM03'], true)) {
                return false;
            }
            $version = 1;
            $status = 'draft';
        } elseif ($form['status'] === 'returned') {
            $version = (int) $form['version'] + 1;
            $status = 'draft';
        } else {
            $version = (int) $form['version'];
            $status = 'draft';
        }
        if ($form && $form['status'] === 'draft') {
            $ok = $DB->update(self::FORMS, ['content_html' => $content], ['id' => (int) $form['id'], 'status' => 'draft']);
            if ($ok) {
                self::addEvent((int) $workflow['id'], (int) $form['id'], 'draft_saved', null,
                    (int) Session::getLoginUserID(), 'Lưu bản nháp ' . $formType . ' phiên bản ' . (int) $form['version'] . '.');
            }
            return (bool) $ok;
        }
        $ok = $DB->insert(self::FORMS, [
            'workflows_id' => (int) $workflow['id'],
            'form_type' => $formType,
            'version' => $version,
            'content_html' => $content,
            'status' => $status,
            'created_by' => (int) Session::getLoginUserID()
        ]);
        if ($ok) {
            self::addEvent((int) $workflow['id'], (int) $DB->insertId(), 'draft_saved', null,
                (int) Session::getLoginUserID(), 'Tạo bản nháp ' . $formType . ' phiên bản ' . $version . '.');
        }
        return (bool) $ok;
    }

    public static function route($workflow, $form, $action, $targetUserId, $note)
    {
        global $DB;
        if (!$workflow || !$form || !self::hasRight(self::RIGHT_ROUTE)
            || $workflow['status'] !== 'in_progress'
            || !in_array($action, ['forward', 'return', 'reassign', 'approve'], true)
            || trim((string) $note) === ''
            || !in_array($form['status'], ['draft', 'submitted', 'approved'], true)) {
            return false;
        }
        $currentUserId = (int) Session::getLoginUserID();
        if ((int) ($workflow['current_users_id'] ?? 0) !== $currentUserId
            && !self::hasRight(self::RIGHT_MANAGE)) {
            return false;
        }
        $targetUserId = (int) $targetUserId;
        if ($targetUserId <= 0 || $targetUserId === (int) Session::getLoginUserID()) {
            return false;
        }
        $target = $DB->request([
            'SELECT' => ['id'],
            'FROM' => 'glpi_users',
            'WHERE' => ['id' => $targetUserId, 'is_active' => 1],
            'LIMIT' => 1
        ])->current();
        if (!$target) {
            return false;
        }
        $formStatus = $action === 'return' ? 'returned'
            : ($action === 'approve' ? 'approved'
                : ($form['status'] === 'approved' ? 'approved' : 'submitted'));
        $DB->beginTransaction();
        try {
            $ok = $DB->update(self::FORMS, [
                'status' => $formStatus,
                'submitted_by' => (int) Session::getLoginUserID(),
                'submitted_at' => date('Y-m-d H:i:s')
            ], ['id' => (int) $form['id'], 'status' => $form['status']]);
            if (!$ok) {
                throw new RuntimeException('Không thể khóa phiên bản biểu mẫu đã chuyển.');
            }
            $ok = $DB->update(self::TABLE, [
                'current_users_id' => $targetUserId,
                'date_mod' => date('Y-m-d H:i:s')
            ], ['id' => (int) $workflow['id'], 'status' => 'in_progress']);
            if (!$ok || !self::addEvent((int) $workflow['id'], (int) $form['id'], $action,
                $targetUserId, (int) Session::getLoginUserID(), $note)) {
                throw new RuntimeException('Không thể ghi nhận lần chuyển giao.');
            }
            $DB->commit();
            return true;
        } catch (Throwable $e) {
            $DB->rollBack();
            return false;
        }
    }

    public static function complete($workflow, $note)
    {
        global $DB;
        if (!$workflow || !self::hasRight(self::RIGHT_MANAGE)
            || $workflow['status'] !== 'in_progress') {
            return false;
        }
        $forms = self::getForms((int) $workflow['id']);
        if (!isset($forms['BM03']) || !in_array($forms['BM03']['status'], ['submitted', 'approved'], true)) {
            return false;
        }
        $ok = $DB->update(self::TABLE, [
            'status' => 'completed',
            'completed_by' => (int) Session::getLoginUserID(),
            'completed_at' => date('Y-m-d H:i:s'),
            'date_mod' => date('Y-m-d H:i:s')
        ], ['id' => (int) $workflow['id'], 'status' => 'in_progress']);
        if ($ok) {
            self::addEvent((int) $workflow['id'], null, 'completed', null,
                (int) Session::getLoginUserID(), $note);
        }
        return (bool) $ok;
    }
}
