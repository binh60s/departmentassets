<?php

class PluginDepartmentassetsAsset
{
    /**
     * Build a native GLPI item URL for a snapshot asset, only when the item
     * class exposes the standard form URL and the item still exists.
     */
    public static function getAssetUrl($itemtype, $itemsId)
    {
        $itemtype = (string) $itemtype;
        $itemsId = (int) $itemsId;
        if ($itemsId <= 0 || !class_exists($itemtype)
            || !is_subclass_of($itemtype, 'CommonDBTM')) {
            return '';
        }
        $item = new $itemtype();
        if (!method_exists($item, 'getFormURLWithID')) {
            return '';
        }
        return (string) $item->getFormURLWithID($itemsId);
    }

    /**
     * Các loại tài sản GLPI Core được đưa vào danh sách.
     */
    private static function getCoreItemtypes()
    {
        return [
            'Computer',
            'Monitor',
            'NetworkEquipment',
            'Peripheral',
            'Printer',
            'CartridgeItem',
            'ConsumableItem',
            'Phone',
            'Rack',
            'Enclosure',
            'PDU',
            'PassiveDCEquipment',
            'Unmanaged',
            'Cable',
            'SoftwareLicense',
            'Certificate',
            'Appliance',
        ];
    }

    /**
     * Lấy thêm các Itemtype Generic Objects đang được kích hoạt.
     */
    private static function getGenericObjectItemtypes()
    {
        global $DB;

        $itemtypes = [];

        if (!$DB->tableExists('glpi_plugin_genericobject_types')) {
            return $itemtypes;
        }

        $iterator = $DB->request([
            'SELECT' => ['itemtype'],
            'FROM'   => 'glpi_plugin_genericobject_types',
            'WHERE'  => ['is_active' => 1],
        ]);

        foreach ($iterator as $row) {
            if (!empty($row['itemtype'])) {
                $itemtypes[] = $row['itemtype'];
            }
        }

        return $itemtypes;
    }

    /**
     * Lấy bảng dữ liệu tương ứng với Itemtype.
     */
    private static function getTableForItemtype($itemtype)
    {
        if (!class_exists($itemtype)) {
            return null;
        }

        $item = getItemForItemtype($itemtype);

        if (!$item || !method_exists($item, 'getTable')) {
            return null;
        }

        $table = $item->getTable();

        if (!$table || !preg_match('/^[a-zA-Z0-9_]+$/', $table)) {
            return null;
        }

        return $table;
    }

    /**
     * Lấy danh sách trường có thể hiển thị.
     */
    private static function getAvailableFields($table, $itemtype)
    {
        global $DB;

        $candidates = [
            'id',
            'name',
            'serial',
            'otherserial',
            'entities_id',
            'locations_id',
            'users_id',
            'groups_id',
            'users_id_tech',
            'groups_id_tech',
            'states_id',
            'date_mod',
            'date_creation',
            'date_expiration',
            'ref',
            'is_deleted',
            'is_template',
        ];

        $fields = [];

        if ($itemtype === 'Monitor') {
            $candidates = array_merge($candidates, [
                'monitortypes_id',
                'monitormodels_id',
                'manufacturers_id',
                'brand',
                'comment',
            ]);
        } elseif ($table === 'glpi_plugin_genericobject_ccdcbanghes') {
            $candidates[] = 'comment';
        }

        if ($itemtype === 'Peripheral') {
            $candidates = array_merge($candidates, [
                'peripheraltypes_id',
                'peripheralmodels_id',
                'manufacturers_id',
                'brand',
                'comment',
            ]);
        }

        foreach ($candidates as $field) {
            if ($DB->fieldExists($table, $field)) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * Build the hardware summary using the same model/CPU/RAM/HDD/SSD logic as Computer Summary.
     * IDs are integer-normalized before being used in the IN clause.
     */
    private static function getComputerConfigurations($computerIds)
    {
        global $DB;
        $computerIds = array_values(array_unique(array_filter(array_map('intval', $computerIds))));
        if (!$computerIds || !$DB->tableExists('glpi_computers')) {
            return [];
        }
        $sql = "SELECT c.id, CONCAT(\n"
            . "  'Mainboard: ', COALESCE(NULLIF((SELECT cm.name FROM glpi_computermodels cm WHERE cm.id = c.computermodels_id), ''), ''), CHAR(10),\n"
            . "  'CPU: ', COALESCE((SELECT GROUP_CONCAT(DISTINCT CONCAT(dp.designation, IF(ip.frequency > 0, CONCAT(' @ ', FORMAT(ip.frequency / 1000, 2), 'GHz'), '')) ORDER BY dp.designation SEPARATOR ', ') FROM glpi_items_deviceprocessors ip INNER JOIN glpi_deviceprocessors dp ON dp.id = ip.deviceprocessors_id WHERE ip.items_id = c.id AND ip.itemtype = 'Computer' AND ip.is_deleted = 0 AND NULLIF(TRIM(dp.designation), '') IS NOT NULL), ''), CHAR(10),\n"
            . "  'RAM: ', COALESCE((SELECT CASE WHEN SUM(im.size) >= 1024 THEN CONCAT(FORMAT(SUM(im.size) / 1024, IF(MOD(SUM(im.size), 1024) = 0, 0, 1)), ' GB') ELSE CONCAT(SUM(im.size), ' MB') END FROM glpi_items_devicememories im INNER JOIN glpi_devicememories dm ON dm.id = im.devicememories_id WHERE im.items_id = c.id AND im.itemtype = 'Computer' AND im.is_deleted = 0 AND im.size > 0), ''), CHAR(10),\n"
            . "  'Ổ cứng: ', COALESCE((SELECT GROUP_CONCAT(DISTINCT CONCAT('- ', TRIM(dh.designation)) ORDER BY dh.designation SEPARATOR '\\n') FROM glpi_items_deviceharddrives ih INNER JOIN glpi_deviceharddrives dh ON dh.id = ih.deviceharddrives_id WHERE ih.items_id = c.id AND ih.itemtype = 'Computer' AND ih.is_deleted = 0 AND NULLIF(TRIM(dh.designation), '') IS NOT NULL), '')\n"
            . ") AS configuration FROM glpi_computers c WHERE c.id IN (" . implode(',', $computerIds) . ")";
        $configurations = [];
        foreach ($DB->request($sql) as $row) {
            $configurations[(int) $row['id']] = (string) ($row['configuration'] ?? '');
        }
        return $configurations;
    }

    /**
     * Đếm số bản ghi vật tư đã nhập theo danh mục và Entity.
     * Không phân biệt vật tư đang có hay đã cấp phát.
     */
    private static function getEnteredQuantity($itemtype, $id, $entities_id)
    {
        if ($itemtype === 'CartridgeItem') {
            $table = 'glpi_cartridges';
            $foreignKey = 'cartridgeitems_id';
        } elseif ($itemtype === 'ConsumableItem') {
            $table = 'glpi_consumables';
            $foreignKey = 'consumableitems_id';
        } else {
            return null;
        }

        global $DB;

        if (!$DB->tableExists($table)) {
            return 0;
        }

        return countElementsInTable(
            [$table],
            [
                $table . '.' . $foreignKey => $id,
                $table . '.entities_id'   => $entities_id,
            ]
        );
    }

    /**
     * Apply the item's own GLPI read permission, not only its Entity scope.
     */
    private static function canReadItem($itemtype, $id)
    {
        if (!class_exists($itemtype) || !is_subclass_of($itemtype, 'CommonDBTM')) {
            return false;
        }
        $item = new $itemtype();
        return method_exists($item, 'can') && $item->can((int) $id, READ);
    }

    /**
     * Build a concise configuration for every Peripheral:
     * Device Type - Manufacturer - Model. Missing values are omitted.
     */
    private static function getPeripheralConfigurations($rows)
    {
        global $DB;

        $typeIds = [];
        $modelIds = [];
        $manufacturerIds = [];

        foreach ($rows as $row) {
            if ((int) ($row['peripheraltypes_id'] ?? 0) > 0) {
                $typeIds[] = (int) $row['peripheraltypes_id'];
            }
            if ((int) ($row['peripheralmodels_id'] ?? 0) > 0) {
                $modelIds[] = (int) $row['peripheralmodels_id'];
            }
            if ((int) ($row['manufacturers_id'] ?? 0) > 0) {
                $manufacturerIds[] = (int) $row['manufacturers_id'];
            }
        }

        $loadNames = static function ($table, $ids) use ($DB) {
            $names = [];
            $ids = array_values(array_unique($ids));
            if (!$ids || !$DB->tableExists($table)) {
                return $names;
            }
            foreach ($DB->request([
                'SELECT' => ['id', 'name'],
                'FROM' => $table,
                'WHERE' => ['id' => $ids],
            ]) as $entry) {
                $names[(int) $entry['id']] = trim((string) ($entry['name'] ?? ''));
            }
            return $names;
        };

        $types = $loadNames('glpi_peripheraltypes', $typeIds);
        $models = $loadNames('glpi_peripheralmodels', $modelIds);
        $manufacturers = $loadNames('glpi_manufacturers', $manufacturerIds);

        $configurations = [];
        foreach ($rows as $row) {
            $assetId = (int) $row['id'];
            $parts = [];

            $typeName = $types[(int) ($row['peripheraltypes_id'] ?? 0)] ?? '';
            if ($typeName !== '') {
                $parts[] = $typeName;
            }

            $manufacturer = $manufacturers[(int) ($row['manufacturers_id'] ?? 0)] ?? '';
            if ($manufacturer === '') {
                $manufacturer = trim((string) ($row['brand'] ?? ''));
            }
            if ($manufacturer !== '') {
                $parts[] = $manufacturer;
            }

            $model = $models[(int) ($row['peripheralmodels_id'] ?? 0)] ?? '';
            if ($model !== '') {
                $parts[] = $model;
            }

            $configurations[$assetId] = implode(' - ', $parts);
        }

        return $configurations;
    }

    /**
     * Build Monitor configuration:
     * Device Type - Manufacturer - Model - Comment.
     * Missing and duplicate values are omitted; comment is appended last.
     */
    private static function getMonitorConfigurations($rows)
    {
        global $DB;

        $typeIds = [];
        $modelIds = [];
        $manufacturerIds = [];

        foreach ($rows as $row) {
            if ((int) ($row['monitortypes_id'] ?? 0) > 0) {
                $typeIds[] = (int) $row['monitortypes_id'];
            }
            if ((int) ($row['monitormodels_id'] ?? 0) > 0) {
                $modelIds[] = (int) $row['monitormodels_id'];
            }
            if ((int) ($row['manufacturers_id'] ?? 0) > 0) {
                $manufacturerIds[] = (int) $row['manufacturers_id'];
            }
        }

        $loadNames = static function ($table, $ids) use ($DB) {
            $names = [];
            $ids = array_values(array_unique($ids));
            if (!$ids || !$DB->tableExists($table)) {
                return $names;
            }
            foreach ($DB->request([
                'SELECT' => ['id', 'name'],
                'FROM' => $table,
                'WHERE' => ['id' => $ids],
            ]) as $entry) {
                $names[(int) $entry['id']] = trim((string) ($entry['name'] ?? ''));
            }
            return $names;
        };

        $types = $loadNames('glpi_monitortypes', $typeIds);
        $models = $loadNames('glpi_monitormodels', $modelIds);
        $manufacturers = $loadNames('glpi_manufacturers', $manufacturerIds);

        $configurations = [];
        foreach ($rows as $row) {
            $candidates = [
                $types[(int) ($row['monitortypes_id'] ?? 0)] ?? '',
                $manufacturers[(int) ($row['manufacturers_id'] ?? 0)] ?? '',
                trim((string) ($row['brand'] ?? '')),
                $models[(int) ($row['monitormodels_id'] ?? 0)] ?? '',
                trim((string) ($row['comment'] ?? '')),
            ];

            // Avoid repeating identical values (case-insensitive), while
            // preserving the original Type - Manufacturer - Model - Comment order.
            $parts = [];
            $seen = [];
            foreach ($candidates as $candidate) {
                $candidate = trim((string) $candidate);
                if ($candidate === '') {
                    continue;
                }
                $key = strtolower($candidate);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $parts[] = $candidate;
            }

            $configurations[(int) $row['id']] = implode(' - ', $parts);
        }

        return $configurations;
    }

    /**
     * Đọc tài sản thuộc các Entity mà người dùng được phép truy cập.
     */
    private static function getRowsForItemtype($itemtype, &$deniedCount = null, &$deniedByEntity = null)
    {
        global $DB;

        $table = self::getTableForItemtype($itemtype);

        if (!$table || !$DB->tableExists($table)) {
            return [];
        }

        if (!$DB->fieldExists($table, 'entities_id')) {
            return [];
        }

        $fields = self::getAvailableFields($table, $itemtype);

        if (!in_array('id', $fields, true)
            || !in_array('name', $fields, true)) {
            return [];
        }

        $where = getEntitiesRestrictCriteria($table);

        if (!is_array($where)) {
            return [];
        }

        if ($DB->fieldExists($table, 'is_deleted')) {
            $where['is_deleted'] = 0;
        }

        if ($DB->fieldExists($table, 'is_template')) {
            $where['is_template'] = 0;
        }

        $iterator = $DB->request([
            'SELECT' => $fields,
            'FROM'   => $table,
            'WHERE'  => $where,
            'ORDER'  => 'name ASC',
        ]);

        $rows = [];

        foreach ($iterator as $row) {
            if (!self::canReadItem($itemtype, (int) $row['id'])) {
                if ($deniedCount !== null) {
                    $deniedCount++;
                }
                if ($deniedByEntity !== null) {
                    $entityId = (int) ($row['entities_id'] ?? 0);
                    $deniedByEntity[$entityId] = ($deniedByEntity[$entityId] ?? 0) + 1;
                }
                continue;
            }
            $rows[] = [
                'itemtype' => $itemtype,
                'table'    => $table,
                'id'       => (int) $row['id'],
                'name'     => $row['name'] ?? '',
                'peripheraltypes_id' => (int) ($row['peripheraltypes_id'] ?? 0),
                'peripheralmodels_id' => (int) ($row['peripheralmodels_id'] ?? 0),
                'manufacturers_id' => (int) ($row['manufacturers_id'] ?? 0),
                'brand' => $row['brand'] ?? '',
                'monitortypes_id' => (int) ($row['monitortypes_id'] ?? 0),
                'monitormodels_id' => (int) ($row['monitormodels_id'] ?? 0),
                'comment' => $row['comment'] ?? '',
                'configuration' => ($itemtype === 'Monitor' || $table === 'glpi_plugin_genericobject_ccdcbanghes')
                    ? (string) ($row['comment'] ?? '')
                    : '',
                'serial'   => $row['serial'] ?? '',
                'otherserial' => $row['otherserial'] ?? '',
                'entities_id' => (int) ($row['entities_id'] ?? 0),
                'locations_id' => (int) ($row['locations_id'] ?? 0),
                'users_id' => (int) ($row['users_id'] ?? 0),
                'user_department_id' => 0,
                'groups_id' => (int) ($row['groups_id'] ?? 0),
                'users_id_tech' => (int) ($row['users_id_tech'] ?? 0),
                'groups_id_tech' => (int) ($row['groups_id_tech'] ?? 0),
                'states_id' => (int) ($row['states_id'] ?? 0),
                'use_date' => null,
                'date_mod' => $row['date_mod'] ?? null,
                'date_creation' => $row['date_creation'] ?? null,
                'date_expiration' => $row['date_expiration'] ?? null,
                'ref' => $row['ref'] ?? '',
                'entered_quantity' => self::getEnteredQuantity(
                    $itemtype,
                    (int) $row['id'],
                    (int) $row['entities_id']
                ),
            ];
        }

        if ($itemtype === 'Computer' && !empty($rows)) {
            $computerConfigurations = self::getComputerConfigurations(array_column($rows, 'id'));
            foreach ($rows as &$computerRow) {
                $computerRow['configuration'] = $computerConfigurations[(int) $computerRow['id']] ?? '';
            }
            unset($computerRow);
        }

        if ($itemtype === 'Peripheral' && !empty($rows)) {
            $peripheralConfigurations = self::getPeripheralConfigurations($rows);
            foreach ($rows as &$peripheralRow) {
                $peripheralRow['configuration'] = $peripheralConfigurations[(int) $peripheralRow['id']] ?? '';
            }
            unset($peripheralRow);
        }

        if ($itemtype === 'Monitor' && !empty($rows)) {
            $monitorConfigurations = self::getMonitorConfigurations($rows);
            foreach ($rows as &$monitorRow) {
                $monitorRow['configuration'] = $monitorConfigurations[(int) $monitorRow['id']] ?? '';
            }
            unset($monitorRow);
        }

        // Resolve department from the assigned User's Entity, not the asset or Location.
        if (!empty($rows) && $DB->tableExists('glpi_users')) {
            $userIds = array_values(array_unique(array_filter(array_column($rows, 'users_id'))));
            if ($userIds) {
                $userEntities = [];
                foreach ($DB->request([
                    'SELECT' => ['id', 'entities_id'],
                    'FROM' => 'glpi_users',
                    'WHERE' => ['id' => $userIds],
                ]) as $userRow) {
                    $userEntities[(int) $userRow['id']] = (int) $userRow['entities_id'];
                }
                foreach ($rows as &$assetRow) {
                    $assetRow['user_department_id'] = $userEntities[(int) $assetRow['users_id']] ?? 0;
                }
                unset($assetRow);
            }
        }

        // Đọc ngày bắt đầu sử dụng từ hồ sơ tài chính GLPI.
        // Truy vấn theo từng Itemtype để không ghép nhầm tài sản cùng ID
        // giữa các bảng khác nhau.
        if (!empty($rows) && $DB->tableExists('glpi_infocoms')) {
            $assetIds = array_column($rows, 'id');
            $useDates = [];

            $infocomIterator = $DB->request([
                'SELECT' => ['items_id', 'use_date'],
                'FROM'   => 'glpi_infocoms',
                'WHERE'  => [
                    'itemtype' => $itemtype,
                    'items_id' => $assetIds,
                ],
            ]);

            foreach ($infocomIterator as $infocom) {
                $useDates[(int) $infocom['items_id']] = $infocom['use_date'] ?? null;
            }

            foreach ($rows as &$assetRow) {
                $assetRow['use_date'] = $useDates[$assetRow['id']] ?? null;
            }
            unset($assetRow);
        }

        return $rows;
    }

    /**
     * Lấy toàn bộ tài sản Core và Generic Objects.
     */
    public static function getAssets($requireAllReadable = false, &$deniedCountOut = null, &$deniedByEntityOut = null)
    {
        $itemtypes = array_unique(array_merge(
            self::getCoreItemtypes(),
            self::getGenericObjectItemtypes()
        ));

        $assets = [];
        $deniedCount = 0;
        $deniedByEntity = [];

        foreach ($itemtypes as $itemtype) {
            $rows = self::getRowsForItemtype($itemtype, $deniedCount, $deniedByEntity);

            foreach ($rows as $row) {
                $assets[] = $row;
            }
        }

        $deniedCountOut = $deniedCount;
        $deniedByEntityOut = $deniedByEntity;

        if ($requireAllReadable && $deniedCount > 0) {
            throw new RuntimeException(
                'Inventory snapshot blocked: one or more assets are not readable under the active GLPI profile.'
            );
        }

        usort($assets, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });

        return $assets;
    }
}
