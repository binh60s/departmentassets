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
        return is_array($ticket)
            && isset($ticket['id'], $ticket['entities_id'])
            && Session::haveRight('ticket', READ)
            && Session::haveAccessToEntity((int) $ticket['entities_id']);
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
        if (!self::canAccessTicket($ticket) || !self::hasRight(self::RIGHT_CREATE)) {
            return false;
        }
        $existing = self::getByTicket((int) $ticket['id']);
        if ($existing) {
            return (int) $existing['id'];
        }
        $ok = $DB->insert(self::TABLE, [
            'tickets_id' => (int) $ticket['id'],
            'entities_id' => (int) $ticket['entities_id'],
            'status' => 'in_progress',
            'current_users_id' => (int) Session::getLoginUserID(),
            'created_by' => (int) Session::getLoginUserID(),
            'date_mod' => date('Y-m-d H:i:s')
        ]);
        if (!$ok) {
            return false;
        }
        $workflowId = (int) $DB->insertId();
        $description = (string) ($ticket['content'] ?? '');
        $DB->insert(self::FORMS, [
            'workflows_id' => $workflowId,
            'form_type' => 'BM01',
            'version' => 1,
            'content_html' => $description,
            'status' => 'draft',
            'created_by' => (int) Session::getLoginUserID()
        ]);
        self::addEvent($workflowId, null, 'created', null, (int) Session::getLoginUserID(), 'Khởi tạo quy trình từ Ticket GLPI.');
        return $workflowId;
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
            return $DB->update(self::FORMS, ['content_html' => $content], ['id' => (int) $form['id'], 'status' => 'draft']);
        }
        return (bool) $DB->insert(self::FORMS, [
            'workflows_id' => (int) $workflow['id'],
            'form_type' => $formType,
            'version' => $version,
            'content_html' => $content,
            'status' => $status,
            'created_by' => (int) Session::getLoginUserID()
        ]);
    }

    public static function route($workflow, $form, $action, $targetUserId, $note)
    {
        global $DB;
        if (!$workflow || !$form || !self::hasRight(self::RIGHT_ROUTE)
            || $workflow['status'] !== 'in_progress'
            || !in_array($action, ['forward', 'return', 'reassign', 'approve'], true)
            || trim((string) $note) === ''
            || !in_array($form['status'], ['draft', 'submitted'], true)) {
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
            : ($action === 'approve' ? 'approved' : 'submitted');
        if (!in_array($form['status'], ['draft', 'submitted'], true)) {
            return false;
        }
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
