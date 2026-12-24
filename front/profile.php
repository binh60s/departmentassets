<?php
include('../../../inc/includes.php');
Session::checkCentralAccess();
require_once __DIR__ . '/../inc/permission.class.php';

if (!Session::haveRight('profile', UPDATE)) {
    Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['save_departmentassets_rights'])) {
    Html::displayErrorAndDie(__('You do not have permission to perform this action.'));
}

// inc/includes.php already validates the CSRF token for POST requests.

global $DB, $CFG_GLPI;
$profilesId = (int) ($_POST['profiles_id'] ?? 0);
$profile = new Profile();
if ($profilesId <= 0 || !$profile->getFromDB($profilesId)) {
    Html::displayNotFoundError();
    exit;
}

$allowedBits = array_map('intval', array_keys(PluginDepartmentassetsPermission::getRightsDefinition()));
$rights = 0;
$submitted = $_POST['rights'] ?? [];
if (!is_array($submitted)) {
    Html::displayErrorAndDie('Dữ liệu quyền không hợp lệ.');
}

foreach ($submitted as $bit) {
    $bit = (int) $bit;
    if (in_array($bit, $allowedBits, true)) {
        $rights |= $bit;
    }
}

$criteria = [
    'profiles_id' => $profilesId,
    'name' => PluginDepartmentassetsPermission::RIGHT_NAME,
];
$existing = $DB->request([
    'SELECT' => ['id'],
    'FROM' => 'glpi_profilerights',
    'WHERE' => $criteria,
    'LIMIT' => 1,
])->current();

if ($existing) {
    $ok = $DB->update('glpi_profilerights', ['rights' => $rights], $criteria);
} else {
    $ok = $DB->insert('glpi_profilerights', $criteria + ['rights' => $rights]);
}

if (!$ok) {
    Html::displayErrorAndDie('Không lưu được quyền Quy trình tài sản.');
}

ProfileRight::cleanAllPossibleRights();
if ((int) ($_SESSION['glpiactiveprofile']['id'] ?? 0) === $profilesId) {
    $_SESSION['glpiactiveprofile'][PluginDepartmentassetsPermission::RIGHT_NAME] = $rights;
    unset($_SESSION['glpimenu']);
}

Html::redirect($CFG_GLPI['root_doc'] . '/front/profile.form.php?id=' . $profilesId);
