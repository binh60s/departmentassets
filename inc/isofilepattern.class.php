<?php

/**
 * ISO document-name rules and links between ISO forms and GLPI Documents.
 * Patterns are checked against the GLPI Document display name, not the uploaded file name.
 */
class PluginDepartmentassetsIsoFilePattern
{
    const TABLE = 'glpi_plugin_departmentassets_iso_filepatterns';
    const DOCUMENTS_TABLE = 'glpi_plugin_departmentassets_iso_documents';
    const RIGHT_MANAGE = 262144;

    public static function installSchema()
    {
        global $DB;
        $queries = [
            "CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `form_type` varchar(20) NOT NULL,
                `pattern` varchar(1000) NOT NULL,
                `is_active` tinyint(1) NOT NULL DEFAULT 1,
                `sort_order` int NOT NULL DEFAULT 0,
                `comment` text,
                `created_by` int unsigned NOT NULL DEFAULT 0,
                `updated_by` int unsigned NOT NULL DEFAULT 0,
                `date_creation` datetime DEFAULT NULL,
                `date_mod` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `form_type_active` (`form_type`, `is_active`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `" . self::DOCUMENTS_TABLE . "` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `form_type` varchar(20) NOT NULL,
                `item_id` int unsigned NOT NULL,
                `documents_id` int unsigned NOT NULL,
                `entities_id` int unsigned NOT NULL DEFAULT 0,
                `created_by` int unsigned NOT NULL DEFAULT 0,
                `date_creation` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_form_document` (`form_type`, `item_id`, `documents_id`),
                KEY `form_record` (`form_type`, `item_id`),
                KEY `documents_id` (`documents_id`),
                KEY `entities_id` (`entities_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ];
        foreach ($queries as $sql) {
            if (!$DB->queryOrDie($sql, 'Install ISO attachment schema')) {
                return false;
            }
        }
        return true;
    }

    public static function formTypes()
    {
        return [
            'BM07' => 'BM-07 – Kế hoạch kiểm kê',
            'BM08' => 'BM-08 – Báo cáo kiểm kê',
            'BM09' => 'BM-09 – Ghi nhận và xử lý sau kiểm kê'
        ];
    }

    public static function getPatterns($formType, $activeOnly = false)
    {
        global $DB;
        $where = ['form_type' => (string) $formType];
        if ($activeOnly) {
            $where['is_active'] = 1;
        }
        $rows = [];
        foreach ($DB->request([
            'FROM' => self::TABLE,
            'WHERE' => $where,
            'ORDER' => ['sort_order ASC', 'id ASC']
        ]) as $row) {
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * # = one digit; repeated # = exact digit count.
     * <...> = one or more arbitrary characters.
     * Date tokens = fixed-width numeric text. * = any sequence.
     * All other characters are literal.
     */
    public static function patternToRegex($pattern)
    {
        $parts = preg_split('/(\\{(?:yyyy|yyyymmdd|mmyyyy)\\}|<[^<>]+>|#+|\\*)/u', (string) $pattern, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return null;
        }
        $regex = '';
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if ($part === '*') {
                $regex .= '.*';
            } elseif (preg_match('/^#+$/', $part)) {
                $regex .= '[0-9]{' . strlen($part) . '}';
            } elseif (preg_match('/^<[^<>]+>$/u', $part)) {
                $regex .= '.+?';
            } elseif ($part === '{yyyy}') {
                $regex .= '[0-9]{4}';
            } elseif ($part === '{yyyymmdd}') {
                $regex .= '[0-9]{8}';
            } elseif ($part === '{mmyyyy}') {
                $regex .= '[0-9]{6}';
            } else {
                $regex .= preg_quote($part, '~');
            }
        }
        return '~^' . $regex . '$~u';
    }

    public static function getActivePatternValues($formType)
    {
        $values = [];
        foreach (self::getPatterns($formType, true) as $row) {
            $values[] = (string) $row['pattern'];
        }
        return $values;
    }

    public static function validateDocumentName($formType, $documentName, &$matchedPattern = null)
    {
        $documentName = trim((string) $documentName);
        $matchedPattern = null;
        if ($documentName === '' || strpos($documentName, '/') !== false || strpos($documentName, chr(92)) !== false) {
            return false;
        }
        $patterns = self::getPatterns($formType, true);
        if (!$patterns) {
            return true;
        }
        foreach ($patterns as $row) {
            $regex = self::patternToRegex($row['pattern']);
            if ($regex !== null && @preg_match($regex, $documentName) === 1) {
                $matchedPattern = $row['pattern'];
                return true;
            }
        }
        return false;
    }

    public static function addDocumentLink($formType, $itemId, $documentId, $entityId)
    {
        global $DB;
        return $DB->insert(self::DOCUMENTS_TABLE, [
            'form_type' => (string) $formType,
            'item_id' => (int) $itemId,
            'documents_id' => (int) $documentId,
            'entities_id' => (int) $entityId,
            'created_by' => (int) Session::getLoginUserID(),
            'date_creation' => date('Y-m-d H:i:s')
        ]);
    }

    public static function getDocuments($formType, $itemId)
    {
        global $DB;
        $documents = [];
        foreach ($DB->request([
            'FROM' => self::DOCUMENTS_TABLE,
            'WHERE' => ['form_type' => (string) $formType, 'item_id' => (int) $itemId],
            'ORDER' => 'id DESC'
        ]) as $link) {
            $document = new Document();
            if ($document->getFromDB((int) $link['documents_id']) && empty($document->fields['is_deleted'])) {
                $documents[] = ['link' => $link, 'document' => $document->fields];
            }
        }
        return $documents;
    }

    public static function unlinkDocument($linkId, $formType, $itemId)
    {
        global $DB;
        // Remove only the form association. The GLPI Document itself remains intact.
        return $DB->delete(self::DOCUMENTS_TABLE, [
            'id' => (int) $linkId,
            'form_type' => (string) $formType,
            'item_id' => (int) $itemId
        ]);
    }

    public static function showSection($formType, $itemId, $canManage, $baseUrl)
    {
        $documents = self::getDocuments($formType, $itemId);
        echo "<div class='card mt-3 departmentassets-iso-documents'><div class='card-header'><strong>Tài liệu đính kèm " . htmlspecialchars($formType, ENT_QUOTES, 'UTF-8') . "</strong></div><div class='card-body'>";
        $canUpload = $canManage && Session::haveRight('document', CREATE);
        if ($canUpload) {
            echo "<form method='post' enctype='multipart/form-data' action='" . htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') . "' class='mb-3'>";
            echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
            echo Html::hidden('form_type', ['value' => $formType]);
            echo Html::hidden('record_id', ['value' => (int) $itemId]);
            $activePatterns = self::getActivePatternValues($formType);
            $defaultName = $activePatterns ? $activePatterns[0] : '';
            echo "<div class='row g-2'><div class='col-12'><label class='form-label' for='iso_document_name'>Tên tài liệu</label><input class='form-control' type='text' id='iso_document_name' name='name' maxlength='250' value='" . htmlspecialchars($defaultName, ENT_QUOTES, 'UTF-8') . "' required></div>";
            echo "<div class='col-12'>";
            Html::file(['name' => 'filename', 'multiple' => false, 'required' => true]);
            echo "</div><div class='col-12'><button class='btn btn-primary' type='submit' name='upload_iso_document' value='1'>Đính kèm tài liệu</button></div></div>";
            if ($activePatterns) {
                echo "<div class='form-text mt-2'><strong>Mẫu tên tài liệu đang áp dụng:</strong><ul class='mb-1'>";
                foreach ($activePatterns as $activePattern) {
                    echo "<li><code>" . htmlspecialchars($activePattern, ENT_QUOTES, 'UTF-8') . "</code></li>";
                }
                echo "</ul>Tên tài liệu trong GLPI phải khớp một trong các mẫu trên. Tên file gốc không bị kiểm tra theo pattern; dung lượng và loại file theo cấu hình GLPI.</div>";
            } else {
                echo "<div class='form-text mt-2'>Chưa có pattern đang kích hoạt cho biểu mẫu này. Tên tài liệu không bị giới hạn theo pattern; dung lượng và loại file theo cấu hình GLPI.</div>";
            }
            echo "</form>";
        }
        if ($canManage && !$canUpload) {
            echo "<div class='alert alert-warning'>Bạn có quyền quản lý biểu mẫu nhưng chưa có quyền tạo tài liệu trong GLPI (Documents).</div>";
        }
        if (!$documents) {
            echo "<div class='text-muted'>Chưa có tài liệu đính kèm.</div>";
        } else {
            echo "<div class='table-responsive'><table class='table table-sm table-striped mb-0'><thead><tr><th>Tên tài liệu</th><th>Tên file gốc</th><th>Người đính kèm</th><th>Thời điểm</th><th></th></tr></thead><tbody>";
            foreach ($documents as $entry) {
                $link = $entry['link'];
                $doc = $entry['document'];
                $download = $baseUrl . '?download=' . (int) $doc['id'] . '&form_type=' . rawurlencode($formType) . '&record_id=' . (int) $itemId;
                echo "<tr><td><a href='" . htmlspecialchars($download, ENT_QUOTES, 'UTF-8') . "' target='_blank' rel='noopener'>" . htmlspecialchars($doc['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</a></td>";
                echo "<td>" . htmlspecialchars($doc['filename'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</td>";
                echo "<td>" . htmlspecialchars(getUserName((int) $link['created_by']), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "</td>";
                echo "<td>" . htmlspecialchars($link['date_creation'], ENT_QUOTES, 'UTF-8') . "</td><td class='text-nowrap'>";
                if ($canManage) {
                    echo "<form method='post' action='" . htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8') . "' onsubmit='return confirm(&quot;Gỡ liên kết tài liệu khỏi biểu mẫu? File trong GLPI Documents sẽ được giữ nguyên.&quot;)' class='m-0'>";
                    echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken(true)]);
                    echo Html::hidden('form_type', ['value' => $formType]);
                    echo Html::hidden('record_id', ['value' => (int) $itemId]);
                    echo Html::hidden('link_id', ['value' => (int) $link['id']]);
                    echo "<button class='btn btn-sm btn-outline-danger' type='submit' name='unlink_iso_document' value='1'>Gỡ liên kết</button></form>";
                }
                echo "</td></tr>";
            }
            echo "</tbody></table></div>";
        }
        echo "</div></div>";
    }
}
