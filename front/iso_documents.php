<?php
include('../../../inc/includes.php');
Session::checkCentralAccess();
require_once __DIR__ . '/../inc/isofilepattern.class.php';
require_once __DIR__ . '/../inc/permission.class.php';
require_once __DIR__ . '/../inc/bm07.class.php';

global $DB, $CFG_GLPI;

function plugin_departmentassets_iso_resolve_record($formType, $recordId)
{
    global $DB;
    $formType = (string) $formType;
    $recordId = (int) $recordId;

    if ($formType === 'BM07') {
        $row = PluginDepartmentassetsBm07::get($recordId);
        if (!$row || !PluginDepartmentassetsBm07::canView($row)) {
            return null;
        }
        // BM-07 attachments may be replaced by Head-Manager / department heads
        // while the plan is editable. An approved plan is treated as formally locked.
        $canManage = Session::haveAccessToEntity((int) $row['entities_id'])
            && $row['status'] !== 'approved'
            && (
                PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::RIGHT_MANAGE)
                || PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::BM07_UPDATE)
            );
        return ['entity_id' => (int) $row['entities_id'], 'can_manage' => $canManage, 'row' => $row];
    }

    if ($formType === 'BM08') {
        $row = $DB->request([
            'FROM' => 'glpi_plugin_departmentassets_inventories',
            'WHERE' => ['id' => $recordId],
            'LIMIT' => 1
        ])->current();
        if (!$row) {
            return null;
        }
        $hasSheetAccess = false;
        $sheetScope = getEntitiesRestrictCriteria('glpi_plugin_departmentassets_inventory_sheets');
        $sheetScope['inventories_id'] = $recordId;
        $sheet = $DB->request([
            'SELECT' => ['id'],
            'FROM' => 'glpi_plugin_departmentassets_inventory_sheets',
            'WHERE' => $sheetScope,
            'LIMIT' => 1
        ])->current();
        $hasSheetAccess = (bool) $sheet;
        $canView = PluginDepartmentassetsPermission::canViewInventory((int) $row['entities_id'])
            || PluginDepartmentassetsPermission::canManageInventory((int) $row['entities_id'])
            || $hasSheetAccess;
        if (!$canView) {
            return null;
        }
        // Head-Manager (inventory manage) and department heads (BM07 update)
        // can replace the linked Document, but never after the formal BM-08 lock.
        $canManage = (
            PluginDepartmentassetsPermission::canManageInventory((int) $row['entities_id'])
            || (
                PluginDepartmentassetsPermission::hasRight(PluginDepartmentassetsPermission::BM07_UPDATE)
                && Session::haveAccessToEntity((int) $row['entities_id'])
            )
        ) && $row['status'] !== 'locked';
        return ['entity_id' => (int) $row['entities_id'], 'can_manage' => $canManage, 'row' => $row];
    }

    // BM09 storage/workflow is not implemented yet; do not accept arbitrary record IDs.
    return null;
}

$formType = (string) ($_GET['form_type'] ?? $_POST['form_type'] ?? '');
$recordId = (int) ($_GET['record_id'] ?? $_POST['record_id'] ?? 0);
if (!isset(PluginDepartmentassetsIsoFilePattern::formTypes()[$formType]) || $recordId <= 0) {
    Html::displayNotFoundError();
    exit;
}
$record = plugin_departmentassets_iso_resolve_record($formType, $recordId);
if (!$record) {
    Html::displayNotFoundError();
    exit;
}
$baseUrl = $CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/iso_documents.php';

if (isset($_GET['download'])) {
    $documentId = (int) $_GET['download'];
    $link = $DB->request([
        'FROM' => PluginDepartmentassetsIsoFilePattern::DOCUMENTS_TABLE,
        'WHERE' => [
            'form_type' => $formType,
            'item_id' => $recordId,
            'documents_id' => $documentId
        ],
        'LIMIT' => 1
    ])->current();
    $document = new Document();
    if (!$link || !$document->getFromDB($documentId) || !empty($document->fields['is_deleted'])) {
        Html::displayNotFoundError();
        exit;
    }
    $storedPath = GLPI_DOC_DIR . '/' . (string) $document->fields['filepath'];
    if (
        empty($document->fields['filepath'])
        || !is_file($storedPath)
        || !is_readable($storedPath)
        || (int) @filesize($storedPath) <= 0
    ) {
        trigger_error(
            'ISO attachment is missing, unreadable, or empty for GLPI document ID ' . $documentId,
            E_USER_WARNING
        );
        Html::displayErrorAndDie('Tệp đính kèm trong GLPI đang bị thiếu hoặc có dung lượng 0 byte. Vui lòng đính kèm lại tệp gốc.');
        exit;
    }
    $document->send();
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['upload_iso_document'])) {
        if (!$record['can_manage']) {
            Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
        }
        $uploads = $_POST['_filename'] ?? [];
        $prefixes = $_POST['_prefix_filename'] ?? [];
        $tags = $_POST['_tag_filename'] ?? [];
        $documentName = trim((string) ($_POST['name'] ?? ''));
        if (!is_array($uploads) || count($uploads) !== 1) {
            Session::addMessageAfterRedirect('Vui lòng chọn đúng một file để đính kèm.', false, ERROR);
        } elseif ($documentName === '' || Toolbox::strlen($documentName) > 250) {
            Session::addMessageAfterRedirect('Vui lòng nhập tên tài liệu (tối đa 250 ký tự).', false, ERROR);
        } elseif (!Session::haveRight('document', CREATE)) {
            Session::addMessageAfterRedirect('Tài khoản chưa có quyền tạo tài liệu trong GLPI (Documents).', false, ERROR);
        } else {
            $uploadKey = array_key_first($uploads);
            $uploadToken = (string) $uploads[$uploadKey];
            $uploadPrefix = (string) ($prefixes[$uploadKey] ?? substr($uploadToken, 0, 23));
            $filename = substr($uploadToken, strlen($uploadPrefix));
            $tempPath = GLPI_TMP_DIR . '/' . $uploadToken;
            $matchedPattern = null;
            if (
                $uploadToken === ''
                || basename($uploadToken) !== $uploadToken
                || strpos($uploadToken, chr(92)) !== false
                || strlen($uploadPrefix) !== 23
                || substr($uploadToken, 0, 23) !== $uploadPrefix
                || !is_file($tempPath)
                || (int) @filesize($tempPath) <= 0
                || $filename === ''
            ) {
                Session::addMessageAfterRedirect('Tệp tải lên không hợp lệ hoặc có dung lượng 0 byte. Vui lòng chọn lại tệp gốc.', false, ERROR);
            } elseif (!PluginDepartmentassetsIsoFilePattern::validateDocumentName($formType, $documentName, $matchedPattern)) {
                $allowed = PluginDepartmentassetsIsoFilePattern::getActivePatternValues($formType);
                Session::addMessageAfterRedirect(
                    'Tên tài liệu không khớp quy tắc đang kích hoạt. Quy tắc được chấp nhận: ' . implode('; ', $allowed),
                    false,
                    ERROR
                );
            } else {
                $input = [
                    'name' => Html::resume_text($documentName, 250),
                    'comment' => 'Tài liệu đính kèm biểu mẫu ' . $formType,
                    'entities_id' => (int) $record['entity_id'],
                    'is_recursive' => 0,
                    '_filename' => [$uploadKey => $uploadToken],
                    '_prefix_filename' => [$uploadKey => $uploadPrefix],
                    '_tag_filename' => [$uploadKey => (string) ($tags[$uploadKey] ?? '')],
                    '_only_if_upload_succeed' => true
                ];
                $document = new Document();
                $document->check(-1, CREATE, $input);
                $documentId = $document->add($input);
                $storedDocument = new Document();
                $documentIsValid = $documentId
                    && $storedDocument->getFromDB((int) $documentId)
                    && !empty($storedDocument->fields['filepath'])
                    && is_file(GLPI_DOC_DIR . '/' . $storedDocument->fields['filepath'])
                    && (int) @filesize(GLPI_DOC_DIR . '/' . $storedDocument->fields['filepath']) > 0;
                if ($documentIsValid && PluginDepartmentassetsIsoFilePattern::addDocumentLink(
                    $formType,
                    $recordId,
                    (int) $documentId,
                    (int) $record['entity_id']
                )) {
                    Html::redirect($baseUrl . '?form_type=' . rawurlencode($formType) . '&record_id=' . $recordId . '&uploaded=1');
                }
                if ($documentId && !$documentIsValid) {
                    $storedDocument->delete(['id' => (int) $documentId], true);
                    Session::addMessageAfterRedirect('GLPI đã tạo thông tin tài liệu nhưng không xác nhận được file đã lưu. Vui lòng kiểm tra quyền ghi thư mục lưu Documents.', false, ERROR);
                } elseif ($documentIsValid) {
                    Session::addMessageAfterRedirect('File đã được lưu trong GLPI Documents nhưng chưa liên kết được với biểu mẫu.', false, ERROR);
                } else {
                    Session::addMessageAfterRedirect('GLPI không tạo được tài liệu. Vui lòng kiểm tra file đã tải lên và quyền Documents.', false, ERROR);
                }
            }
        }
    } elseif (isset($_POST['unlink_iso_document'])) {
        if (!$record['can_manage']) {
            Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
        }
        $linkId = (int) ($_POST['link_id'] ?? 0);
        if ($linkId > 0 && PluginDepartmentassetsIsoFilePattern::unlinkDocument($linkId, $formType, $recordId)) {
            Html::redirect($baseUrl . '?form_type=' . rawurlencode($formType) . '&record_id=' . $recordId . '&unlinked=1');
        }
        Session::addMessageAfterRedirect('Không gỡ được liên kết tài liệu.', false, ERROR);
    }
}

if (isset($_GET['uploaded'])) {
    Session::addMessageAfterRedirect('Đã đính kèm tài liệu.', true, INFO);
}
if (isset($_GET['unlinked'])) {
    Session::addMessageAfterRedirect('Đã gỡ liên kết. Tài liệu gốc vẫn được lưu trong GLPI Documents.', true, INFO);
}
Html::redirect($CFG_GLPI['root_doc'] . '/plugins/departmentassets/front/' . ($formType === 'BM07' ? 'bm07.php?id=' : 'report.php?id=') . $recordId);
