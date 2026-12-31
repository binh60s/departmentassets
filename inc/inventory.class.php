<?php
require_once __DIR__ . '/permission.class.php';

/**
 * Inventory data layer for GLPI 10.0.x.
 * Snapshots are immutable after creation.
 */
class PluginDepartmentassetsInventory
{
    /**
     * Decode inventory snapshot JSON. Older GLPI 10 snapshots may contain
     * literal control characters inside JSON strings because DB::insert()
     * does not escape arbitrary plugin-generated strings automatically.
     * Normalize only those control characters inside quoted strings.
     */
    public static function decodeSnapshot($json)
    {
        $json = (string) $json;
        $decoded = json_decode($json, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $normalized = '';
        $inString = false;
        $escaped = false;
        $length = strlen($json);

        for ($i = 0; $i < $length; $i++) {
            $char = $json[$i];

            if ($inString) {
                if ($escaped) {
                    $normalized .= $char;
                    $escaped = false;
                    continue;
                }
                if ($char === '\\') {
                    $normalized .= $char;
                    $escaped = true;
                    continue;
                }
                if ($char === '"') {
                    $normalized .= $char;
                    $inString = false;
                    continue;
                }

                $byte = ord($char);
                if ($byte < 0x20) {
                    if ($char === "\n") {
                        $normalized .= '\\n';
                    } elseif ($char === "\r") {
                        $normalized .= '\\r';
                    } elseif ($char === "\t") {
                        $normalized .= '\\t';
                    } else {
                        $normalized .= sprintf('\\u%04x', $byte);
                    }
                } else {
                    $normalized .= $char;
                }
                continue;
            }

            if ($char === '"') {
                $inString = true;
            }
            $normalized .= $char;
        }

        $decoded = json_decode($normalized, true);
        return is_array($decoded) ? $decoded : null;
    }

    public static function installSchema()
    {
        global $DB;
        $queries = [];
        $queries[] = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventories` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `name` varchar(255) NOT NULL,
            `code` varchar(64) NOT NULL,
            `entities_id` int unsigned NOT NULL DEFAULT 0,
            `bm07_plans_id` int unsigned NOT NULL DEFAULT 0,
            `status` varchar(20) NOT NULL DEFAULT 'draft',
            `planned_start` date DEFAULT NULL,
            `planned_end` date DEFAULT NULL,
            `snapshot_at` datetime DEFAULT NULL,
            `locked_at` datetime DEFAULT NULL,
            `closed_by` int unsigned NOT NULL DEFAULT 0,
            `closed_at` datetime DEFAULT NULL,
            `created_by` int unsigned NOT NULL DEFAULT 0,
            `date_creation` datetime DEFAULT NULL,
            `date_mod` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `uniq_code` (`code`),
            KEY `entities_id` (`entities_id`), KEY `status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $queries[] = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_sheets` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `inventories_id` int unsigned NOT NULL,
            `entities_id` int unsigned NOT NULL DEFAULT 0,
            `name` varchar(255) NOT NULL,
            `status` varchar(20) NOT NULL DEFAULT 'open',
            `assigned_to` int unsigned NOT NULL DEFAULT 0,
            `checked_by` int unsigned NOT NULL DEFAULT 0,
            `checked_at` datetime DEFAULT NULL,
            `confirmed_by` int unsigned NOT NULL DEFAULT 0,
            `confirmed_at` datetime DEFAULT NULL,
            `date_creation` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `uniq_inventory_entity` (`inventories_id`, `entities_id`),
            KEY `assigned_to` (`assigned_to`), KEY `entities_id` (`entities_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $queries[] = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_assets` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `inventories_id` int unsigned NOT NULL,
            `sheets_id` int unsigned NOT NULL DEFAULT 0,
            `itemtype` varchar(100) NOT NULL,
            `items_id` int unsigned NOT NULL,
            `asset_entities_id` int unsigned NOT NULL DEFAULT 0,
            `users_id` int unsigned NOT NULL DEFAULT 0,
            `locations_id` int unsigned NOT NULL DEFAULT 0,
            `snapshot_name` varchar(255) NOT NULL DEFAULT '',
            `snapshot_serial` varchar(255) NOT NULL DEFAULT '',
            `snapshot_otherserial` varchar(255) NOT NULL DEFAULT '',
            `snapshot_json` longtext,
            `date_creation` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `uniq_inventory_item` (`inventories_id`, `itemtype`, `items_id`),
            KEY `sheets_id` (`sheets_id`), KEY `asset_entities_id` (`asset_entities_id`), KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $queries[] = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_relations` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `inventories_id` int unsigned NOT NULL,
            `computer_itemtype` varchar(100) NOT NULL DEFAULT 'Computer',
            `computers_id` int unsigned NOT NULL,
            `linked_itemtype` varchar(100) NOT NULL,
            `linked_items_id` int unsigned NOT NULL,
            `relation_type` varchar(40) NOT NULL DEFAULT 'computer_peripheral',
            `snapshot_json` longtext,
            PRIMARY KEY (`id`), KEY `inventory_computer` (`inventories_id`, `computers_id`),
            KEY `linked_item` (`linked_itemtype`, `linked_items_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $queries[] = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_results` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `inventory_assets_id` int unsigned NOT NULL,
            `is_present` tinyint(1) NOT NULL DEFAULT 0,
            `condition_status` varchar(30) NOT NULL DEFAULT '',
            `actual_location` varchar(255) NOT NULL DEFAULT '',
            `actual_user` varchar(255) NOT NULL DEFAULT '',
            `note` text,
            `confirmed_by` int unsigned NOT NULL DEFAULT 0,
            `confirmed_at` datetime DEFAULT NULL,
            `date_mod` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `uniq_asset_result` (`inventory_assets_id`),
            KEY `is_present` (`is_present`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $queries[] = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_discoveries` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `inventories_id` int unsigned NOT NULL,
            `sheets_id` int unsigned NOT NULL DEFAULT 0,
            `name` varchar(255) NOT NULL,
            `description` text,
            `serial` varchar(255) NOT NULL DEFAULT '',
            `otherserial` varchar(255) NOT NULL DEFAULT '',
            `locations_id` int unsigned NOT NULL DEFAULT 0,
            `reported_by` int unsigned NOT NULL DEFAULT 0,
            `status` varchar(20) NOT NULL DEFAULT 'reported',
            `date_creation` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), KEY `inventories_id` (`inventories_id`), KEY `sheets_id` (`sheets_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $queries[] = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_documents` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `inventories_id` int unsigned NOT NULL,
            `record_type` varchar(30) NOT NULL,
            `record_id` int unsigned NOT NULL,
            `documents_id` int unsigned NOT NULL,
            `date_creation` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `uniq_record_document` (`record_type`, `record_id`, `documents_id`),
            KEY `inventories_id` (`inventories_id`), KEY `documents_id` (`documents_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $queries[] = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_approvals` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `inventories_id` int unsigned NOT NULL,
            `sheets_id` int unsigned NOT NULL DEFAULT 0,
            `approval_type` varchar(30) NOT NULL,
            `decision` varchar(20) NOT NULL,
            `note` text,
            `users_id` int unsigned NOT NULL DEFAULT 0,
            `date_creation` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), KEY `inventory_sheet` (`inventories_id`, `sheets_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $queries[] = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_actions` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `inventories_id` int unsigned NOT NULL,
            `sheets_id` int unsigned NOT NULL DEFAULT 0,
            `inventory_assets_id` int unsigned NOT NULL DEFAULT 0,
            `action_text` text NOT NULL,
            `assigned_to` int unsigned NOT NULL DEFAULT 0,
            `status` varchar(20) NOT NULL DEFAULT 'open',
            `due_date` date DEFAULT NULL,
            `completed_at` datetime DEFAULT NULL,
            `created_by` int unsigned NOT NULL DEFAULT 0,
            `date_creation` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), KEY `inventories_id` (`inventories_id`), KEY `assigned_to` (`assigned_to`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $queries[] = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_exclusions` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `inventories_id` int unsigned NOT NULL,
            `itemtype` varchar(100) NOT NULL,
            `items_id` int unsigned NOT NULL,
            `reason` text NOT NULL,
            `users_id` int unsigned NOT NULL DEFAULT 0,
            `date_creation` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `uniq_inventory_asset_exclusion` (`inventories_id`, `itemtype`, `items_id`),
            KEY `inventories_id` (`inventories_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $queries[] = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_sheet_exclusions` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `inventories_id` int unsigned NOT NULL,
            `entities_id` int unsigned NOT NULL,
            `reason` text NOT NULL,
            `users_id` int unsigned NOT NULL DEFAULT 0,
            `date_creation` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `uniq_inventory_sheet_exclusion` (`inventories_id`, `entities_id`),
            KEY `inventories_id` (`inventories_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        $queries[] = "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_logs` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `inventories_id` int unsigned NOT NULL,
            `sheets_id` int unsigned NOT NULL DEFAULT 0,
            `users_id` int unsigned NOT NULL DEFAULT 0,
            `action` varchar(60) NOT NULL,
            `details` text,
            `date_creation` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), KEY `inventory_date` (`inventories_id`, `date_creation`), KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        foreach ($queries as $query) {
            if (!$DB->queryOrDie($query, 'Create departmentassets inventory schema')) {
                return false;
            }
        }

        // Upgrade existing installations without dropping inventory history.
        $sheetTable = 'glpi_plugin_departmentassets_inventory_sheets';
        if (!$DB->fieldExists($sheetTable, 'checked_by')) {
            if (!$DB->queryOrDie(
                "ALTER TABLE `$sheetTable` ADD `checked_by` int unsigned NOT NULL DEFAULT 0 AFTER `assigned_to`",
                'Add sheet-level checker'
            )) {
                return false;
            }
        }
        if (!$DB->fieldExists($sheetTable, 'checked_at')) {
            if (!$DB->queryOrDie(
                "ALTER TABLE `$sheetTable` ADD `checked_at` datetime DEFAULT NULL AFTER `checked_by`",
                'Add sheet-level check time'
            )) {
                return false;
            }
        }

        $inventoryTable = 'glpi_plugin_departmentassets_inventories';
        if (!$DB->fieldExists($inventoryTable, 'closed_by')) {
            if (!$DB->queryOrDie(
                "ALTER TABLE `$inventoryTable` ADD `closed_by` int unsigned NOT NULL DEFAULT 0 AFTER `locked_at`",
                'Add inventory closing user'
            )) {
                return false;
            }
        }
        if (!$DB->fieldExists($inventoryTable, 'closed_at')) {
            if (!$DB->queryOrDie(
                "ALTER TABLE `$inventoryTable` ADD `closed_at` datetime DEFAULT NULL AFTER `closed_by`",
                'Add inventory closing time'
            )) {
                return false;
            }
        }

        $resultTable = 'glpi_plugin_departmentassets_inventory_results';
        if ($DB->fieldExists($resultTable, 'result_status')) {
            if (!$DB->fieldExists($resultTable, 'is_present')) {
                if (!$DB->queryOrDie(
                    "ALTER TABLE `$resultTable` ADD `is_present` tinyint(1) NOT NULL DEFAULT 0 AFTER `inventory_assets_id`",
                    'Add Boolean inventory result'
                )) {
                    return false;
                }
                // Legacy pending/missing/discrepancy values become 0 (Không);
                // found/checked become 1 (Có). The current production dataset
                // was verified to contain only pending rows.
                if (!$DB->queryOrDie(
                    "UPDATE `$resultTable` SET `is_present` = CASE
                        WHEN `result_status` IN ('found', 'checked') THEN 1
                        ELSE 0
                    END",
                    'Migrate legacy inventory results'
                )) {
                    return false;
                }
            }
            if (!$DB->queryOrDie(
                "ALTER TABLE `$resultTable` DROP INDEX `result_status`, DROP COLUMN `result_status`",
                'Remove legacy inventory result status'
            )) {
                return false;
            }
        } elseif (!$DB->fieldExists($resultTable, 'is_present')) {
            if (!$DB->queryOrDie(
                "ALTER TABLE `$resultTable` ADD `is_present` tinyint(1) NOT NULL DEFAULT 0 AFTER `inventory_assets_id`",
                'Add Boolean inventory result'
            )) {
                return false;
            }
        }

        foreach (['checked_by', 'checked_at'] as $legacyField) {
            if ($DB->fieldExists($resultTable, $legacyField)) {
                if (!$DB->queryOrDie(
                    "ALTER TABLE `$resultTable` DROP COLUMN `$legacyField`",
                    'Remove per-asset checker metadata'
                )) {
                    return false;
                }
            }
        }
        return true;
    }

    public static function log($inventoryId, $action, $details = '', $sheetId = 0)
    {
        global $DB;
        return $DB->insert('glpi_plugin_departmentassets_inventory_logs', [
            'inventories_id' => (int) $inventoryId,
            'sheets_id' => (int) $sheetId,
            'users_id' => (int) Session::getLoginUserID(),
            'action' => $action,
            'details' => $details,
            'date_creation' => date('Y-m-d H:i:s'),
        ]);
    }

    public static function createSnapshot($inventoryId, $expectedScopeHash)
    {
        global $DB;
        $inventoryId = (int) $inventoryId;
        if (
            $inventoryId <= 0
            || !is_string($expectedScopeHash) || !preg_match('/^[a-f0-9]{64}$/', $expectedScopeHash)
            || !Session::getLoginUserID()
        ) {
            return false;
        }

        $transactionStarted = false;
        try {
            $DB->beginTransaction();
            $transactionStarted = true;

            $inventory = $DB->request([
                'SELECT' => ['id', 'status', 'entities_id'],
                'FROM' => 'glpi_plugin_departmentassets_inventories',
                'WHERE' => ['id' => $inventoryId],
                'LIMIT' => 1,
            ])->current();

            if (
                !$inventory
                || $inventory['status'] !== 'draft'
                || (int) ($_SESSION['glpiactive_entity'] ?? -1) !== (int) $inventory['entities_id']
                || !PluginDepartmentassetsPermission::canManageInventory((int) $inventory['entities_id'])
            ) {
                $DB->rollBack();
                return false;
            }

            // Claim the draft row transactionally to prevent concurrent builds.
            $claimed = $DB->update(
                'glpi_plugin_departmentassets_inventories',
                ['status' => 'snapshotting', 'date_mod' => date('Y-m-d H:i:s')],
                ['id' => $inventoryId, 'status' => 'draft']
            );
            if (!$claimed || (int) $DB->affectedRows() !== 1) {
                $DB->rollBack();
                return false;
            }

            require_once __DIR__ . '/asset.class.php';
            $deniedCount = 0;
            $deniedByEntity = [];
            $assets = PluginDepartmentassetsAsset::getAssets(false, $deniedCount, $deniedByEntity);
            $readableAssetKeys = [];
            foreach ($assets as $readableAsset) {
                $readableAssetKeys[$readableAsset['itemtype'] . ':' . (int) $readableAsset['id']] = true;
            }
            $now = date('Y-m-d H:i:s');
            $excludedAssets = [];
            foreach ($DB->request([
                'SELECT' => ['itemtype', 'items_id', 'reason'],
                'FROM' => 'glpi_plugin_departmentassets_inventory_exclusions',
                'WHERE' => ['inventories_id' => $inventoryId],
            ]) as $excluded) {
                if ((string) $excluded['reason'] === '__RESTORED_AUTO_LINK_SCOPE__') {
                    continue;
                }
                $excludedAssets[$excluded['itemtype'] . ':' . (int) $excluded['items_id']] = true;
            }
            $excludedSheets = [];
            foreach ($DB->request([
                'SELECT' => ['entities_id'],
                'FROM' => 'glpi_plugin_departmentassets_inventory_sheet_exclusions',
                'WHERE' => ['inventories_id' => $inventoryId],
            ]) as $excluded) {
                $excludedSheets[(int) $excluded['entities_id']] = true;
            }
            // Individually auto-excluded unreadable assets are visible in Draft with
            // Restore controls and do not block Snapshot. Only unresolved unreadable
            // assets that are not individually excluded remain a blocker.
            foreach ($DB->request([
                'SELECT' => ['itemtype', 'items_id', 'reason'],
                'FROM' => 'glpi_plugin_departmentassets_inventory_exclusions',
                'WHERE' => ['inventories_id' => $inventoryId],
            ]) as $autoExclusion) {
                if (strpos((string) $autoExclusion['reason'], 'AUTO_LINK_SCOPE:') !== 0) continue;
                $autoKey = (string) $autoExclusion['itemtype'] . ':' . (int) $autoExclusion['items_id'];
                // Readable auto exclusions are not part of deniedByEntity.
                if (isset($readableAssetKeys[$autoKey])) continue;
                $autoItem = getItemForItemtype((string) $autoExclusion['itemtype']);
                if (!$autoItem || !method_exists($autoItem, 'getTable')) continue;
                $autoTable = (string) $autoItem->getTable();
                if (!preg_match('/^[a-zA-Z0-9_]+$/', $autoTable)
                    || !$DB->tableExists($autoTable)
                    || !$DB->fieldExists($autoTable, 'entities_id')) continue;
                $autoFields = ['entities_id'];
                if ($DB->fieldExists($autoTable, 'is_deleted')) $autoFields[] = 'is_deleted';
                $autoAsset = $DB->request([
                    'SELECT' => $autoFields, 'FROM' => $autoTable,
                    'WHERE' => ['id' => (int) $autoExclusion['items_id']], 'LIMIT' => 1,
                ])->current();
                if (!$autoAsset || (isset($autoAsset['is_deleted']) && (int) $autoAsset['is_deleted'] !== 0)) continue;
                $autoEntity = (int) $autoAsset['entities_id'];
                if (isset($deniedByEntity[$autoEntity]) && (int) $deniedByEntity[$autoEntity] > 0) {
                    $deniedByEntity[$autoEntity]--;
                }
            }
            foreach ($deniedByEntity as $deniedEntityId => $deniedCountForEntity) {
                if ((int) $deniedCountForEntity > 0 && !isset($excludedSheets[(int) $deniedEntityId])) {
                    throw new RuntimeException(
                        'Snapshot blocked: unreadable assets remain in Entity #' . (int) $deniedEntityId . '. Restore read permission or exclude the entire Entity Sheet with a reason.'
                    );
                }
            }
            $assetEntities = [];
            foreach ($assets as $asset) {
                $assetEntities[$asset['itemtype'] . ':' . (int) $asset['id']] = (int) $asset['entities_id'];
            }
            $links = [];
            if ($DB->tableExists('glpi_computers_items')) {
                foreach ($DB->request([
                    'SELECT' => ['computers_id', 'itemtype', 'items_id'],
                    'FROM' => 'glpi_computers_items',
                    'WHERE' => ['is_deleted' => 0],
                ]) as $link) {
                    $computerKey = 'Computer:' . (int) $link['computers_id'];
                    $linkedType = (string) $link['itemtype'];
                    $linkedId = (int) $link['items_id'];
                    $linkedKey = $linkedType . ':' . $linkedId;
                    if (!isset($assetEntities[$computerKey]) || !isset($assetEntities[$linkedKey])) {
                        continue;
                    }
                    if (
                        $assetEntities[$computerKey] !== $assetEntities[$linkedKey]
                        && !isset($excludedAssets[$computerKey])
                        && !isset($excludedAssets[$linkedKey])
                        && !isset($excludedSheets[$assetEntities[$computerKey]])
                        && !isset($excludedSheets[$assetEntities[$linkedKey]])
                    ) {
                        throw new RuntimeException('Linked computer and peripheral belong to different Entities. Correct GLPI assignment or explicitly exclude one before Snapshot.');
                    }
                    $links[] = [
                        'computers_id' => (int) $link['computers_id'],
                        'itemtype' => $linkedType,
                        'items_id' => $linkedId,
                    ];
                }
            }
            $actualScopeHash = self::buildScopeHash($assets, $excludedAssets, $excludedSheets, $links, $deniedByEntity);
            if (!hash_equals($expectedScopeHash, $actualScopeHash)) {
                throw new RuntimeException('The reviewed asset scope changed before Snapshot creation. Reload the preview and review it again.');
            }

            $sheets = [];
            foreach ($assets as $asset) {
                $assetEntity = (int) $asset['entities_id'];
                $assetKey = $asset['itemtype'] . ':' . (int) $asset['id'];
                $sheetEntity = $assetEntity;
                if (isset($excludedAssets[$assetKey]) || isset($excludedSheets[$sheetEntity])) {
                    continue;
                }

                if (!Session::haveAccessToEntity($sheetEntity)) {
                    throw new RuntimeException('Asset sheet Entity is outside the active access scope.');
                }

                if (!isset($sheets[$sheetEntity])) {
                    $sheetInsert = $DB->insert('glpi_plugin_departmentassets_inventory_sheets', [
                        'inventories_id' => $inventoryId,
                        'entities_id' => $sheetEntity,
                        'name' => Dropdown::getDropdownName('glpi_entities', $sheetEntity),
                        'status' => 'open',
                        'date_creation' => $now,
                    ]);
                    if (!$sheetInsert) {
                        throw new RuntimeException(
                            'Cannot create inventory sheet. MariaDB error '
                            . $DB->errno() . ': ' . $DB->error()
                        );
                    }

                    $sheetId = (int) $DB->insertId();
                    if ($sheetId <= 0) {
                        throw new RuntimeException('Cannot retrieve created inventory sheet ID.');
                    }
                    $sheets[$sheetEntity] = $sheetId;
                }

                $snapshot = [
                    'itemtype' => $asset['itemtype'],
                    'items_id' => (int) $asset['id'],
                    'name' => $asset['name'],
                    'serial' => $asset['serial'],
                    'otherserial' => $asset['otherserial'],
                    'configuration' => (string) ($asset['configuration'] ?? ''),
                    'entities_id' => $assetEntity,
                    'sheet_entities_id' => $sheetEntity,
                    'locations_id' => (int) $asset['locations_id'],
                    'users_id' => (int) $asset['users_id'],
                    'user_department_id' => (int) ($asset['user_department_id'] ?? 0),
                    'groups_id' => (int) $asset['groups_id'],
                    'states_id' => (int) $asset['states_id'],
                    'use_date' => $asset['use_date'],
                    'date_mod' => $asset['date_mod'],
                    'date_creation' => $asset['date_creation'],
                ];

                $snapshotJson = json_encode($snapshot, JSON_UNESCAPED_UNICODE);
                if ($snapshotJson === false) {
                    throw new RuntimeException('Cannot encode asset snapshot JSON: ' . json_last_error_msg());
                }
                $assetInsert = $DB->insert('glpi_plugin_departmentassets_inventory_assets', [
                    'inventories_id' => $inventoryId,
                    'sheets_id' => $sheets[$sheetEntity],
                    'itemtype' => $asset['itemtype'],
                    'items_id' => (int) $asset['id'],
                    'asset_entities_id' => $assetEntity,
                    'users_id' => (int) $asset['users_id'],
                    'locations_id' => (int) $asset['locations_id'],
                    'snapshot_name' => $asset['name'],
                    'snapshot_serial' => $asset['serial'],
                    'snapshot_otherserial' => $asset['otherserial'],
                    'snapshot_json' => $DB->escape($snapshotJson),
                    'date_creation' => $now,
                ]);

                if (!$assetInsert) {
                    throw new RuntimeException(
                        'Cannot insert asset snapshot. MariaDB error '
                        . $DB->errno() . ': ' . $DB->error()
                    );
                }

                $assetId = (int) $DB->insertId();

                if ($assetId <= 0) {
                    throw new RuntimeException(
                        'Cannot retrieve inserted asset snapshot ID.'
                    );
                }
                if (!$DB->insert('glpi_plugin_departmentassets_inventory_results', [
                    'inventory_assets_id' => (int) $assetId,
                    'is_present' => 0,
                    'date_mod' => $now,
                ])) {
                    $dbError = sprintf(
                        'MariaDB error %d: %s',
                        $DB->errno(),
                        $DB->error()
                    );

                    error_log(
                        '[departmentassets] Initial result INSERT failed'
                        . ' for inventory ' . (int) $inventoryId
                        . ', inventory asset ' . (int) $assetId
                        . ': ' . $dbError
                    );

                    throw new RuntimeException(
                        'Cannot create initial inventory result. ' . $dbError
                    );
                }
                $snapshotKeys[$assetKey] = true;
            }

            foreach ($links as $link) {
                $linkedKey = $link['itemtype'] . ':' . $link['items_id'];
                if (
                    isset($snapshotKeys['Computer:' . $link['computers_id']])
                    && isset($snapshotKeys[$linkedKey])
                ) {
                    if (!$DB->insert('glpi_plugin_departmentassets_inventory_relations', [
                        'inventories_id' => $inventoryId,
                        'computers_id' => $link['computers_id'],
                        'linked_itemtype' => $link['itemtype'],
                        'linked_items_id' => $link['items_id'],
                        'relation_type' => 'computer_peripheral',
                        'snapshot_json' => json_encode($link, JSON_UNESCAPED_UNICODE),
                    ])) {
                        throw new RuntimeException('Cannot insert computer-device relation.');
                    }
                }
            }

            if (!$DB->update('glpi_plugin_departmentassets_inventories', [
                'status' => 'open',
                'snapshot_at' => $now,
                'date_mod' => $now,
            ], ['id' => $inventoryId, 'status' => 'snapshotting'])) {
                throw new RuntimeException('Cannot finalize inventory snapshot.');
            }
            if (!self::log($inventoryId, 'snapshot_created', 'Đã chốt snapshot tài sản và quan hệ thiết bị.')) {
                throw new RuntimeException('Cannot write inventory audit log.');
            }

            $DB->commit();
            $transactionStarted = false;
            return true;
        } catch (Throwable $e) {
            if ($transactionStarted) {
                try {
                    $DB->rollBack();
                } catch (Throwable $rollbackError) {
                    Toolbox::logInFile('departmentassets', 'Rollback failed: ' . $rollbackError->getMessage() . PHP_EOL);
                }
            }
            Toolbox::logInFile(
                'departmentassets',
                'Snapshot failed for inventory ' . $inventoryId . ': ' . $e->getMessage() . PHP_EOL
            );
            return false;
        }
    }
    private static function buildScopeHash($assets, $excludedAssets, $excludedSheets, $links, $deniedByEntity)
    {
        $assetMap = [];
        foreach ($assets as $asset) {
            $assetMap[$asset['itemtype'] . ':' . (int) $asset['id']] = $asset;
        }
        ksort($assetMap);
        $assetExclusions = array_keys($excludedAssets);
        $sheetExclusions = array_map('intval', array_keys($excludedSheets));
        sort($assetExclusions);
        sort($sheetExclusions);
        $normalizedLinks = [];
        foreach ($links as $link) {
            $normalizedLinks[] = [
                'computers_id' => (int) $link['computers_id'],
                'itemtype' => (string) $link['itemtype'],
                'items_id' => (int) $link['items_id'],
            ];
        }
        usort($normalizedLinks, function ($a, $b) {
            return [$a['computers_id'], $a['itemtype'], $a['items_id']]
                <=> [$b['computers_id'], $b['itemtype'], $b['items_id']];
        });
        $deniedMap = [];
        foreach ($deniedByEntity as $entityId => $count) {
            $deniedMap[(int) $entityId] = (int) $count;
        }
        ksort($deniedMap);
        $payload = [
            'assets' => $assetMap,
            'excluded_assets' => $assetExclusions,
            'excluded_sheets' => $sheetExclusions,
            'denied_assets_by_entity' => $deniedMap,
            'links' => $normalizedLinks,
        ];
        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Non-destructive schema for private post-inventory management notes.
     * Notes are attached to an inventory; related assets reference immutable
     * inventory_assets rows, while other subjects are stored as plain text.
     */
    public static function installNotesSchema()
    {
        global $DB;
        $queries = [
            "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_notes` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `inventories_id` int unsigned NOT NULL,
                `note_text` text NOT NULL,
                `record_type` varchar(30) NOT NULL DEFAULT 'department_opinion',
                `bm08_inventory_id` int unsigned DEFAULT NULL,
                `created_by` int unsigned NOT NULL DEFAULT 0,
                `date_creation` datetime DEFAULT NULL,
                `updated_by` int unsigned NOT NULL DEFAULT 0,
                `date_mod` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_bm08_inventory` (`bm08_inventory_id`),
                KEY `inventory_notes` (`inventories_id`, `date_creation`),
                KEY `record_type` (`inventories_id`, `record_type`),
                KEY `created_by` (`created_by`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_note_items` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `note_id` int unsigned NOT NULL,
                `object_type` varchar(20) NOT NULL DEFAULT 'text',
                `object_id` int unsigned NOT NULL DEFAULT 0,
                `object_label` text NOT NULL,
                PRIMARY KEY (`id`),
                KEY `note_id` (`note_id`),
                KEY `snapshot_asset` (`object_type`, `object_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        ];
        foreach ($queries as $query) {
            if (!$DB->queryOrDie($query, 'Create departmentassets post-inventory notes schema')) {
                return false;
            }
        }

        // Upgrade existing notes in place. Preserve the original creator separately
        // from updated_by, which records the most recent editor.
        $notesTable = 'glpi_plugin_departmentassets_inventory_notes';
        if (!$DB->fieldExists($notesTable, 'record_type')) {
            if (!$DB->queryOrDie(
                "ALTER TABLE `$notesTable` ADD `record_type` varchar(30) NOT NULL DEFAULT 'department_opinion' AFTER `note_text`",
                'Add inventory note type'
            )) {
                return false;
            }
        }
        if (!$DB->fieldExists($notesTable, 'bm08_inventory_id')) {
            if (!$DB->queryOrDie(
                "ALTER TABLE `$notesTable` ADD `bm08_inventory_id` int unsigned DEFAULT NULL, ADD UNIQUE KEY `uniq_bm08_inventory` (`bm08_inventory_id`)",
                'Add unique BM-08 report reference'
            )) {
                return false;
            }
        }

        // Backfill legacy department opinions whose creator was previously
        // represented only by updated_by. This keeps ownership stable on edits.
        if (!$DB->queryOrDie(
            "UPDATE `$notesTable`
             SET `created_by` = `updated_by`
             WHERE `record_type` = 'department_opinion'
               AND `created_by` = 0
               AND `updated_by` > 0",
            'Backfill department opinion creators'
        )) {
            return false;
        }
        return true;
    }

    /**
     * Non-destructive schema migration for Draft scope exclusions.
     */
    public static function installScopeSchema()
    {
        global $DB;
        $queries = [
            "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_exclusions` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `inventories_id` int unsigned NOT NULL,
                `itemtype` varchar(100) NOT NULL,
                `items_id` int unsigned NOT NULL,
                `reason` text NOT NULL,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `date_creation` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `uniq_inventory_asset_exclusion` (`inventories_id`, `itemtype`, `items_id`),
                KEY `inventories_id` (`inventories_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS `glpi_plugin_departmentassets_inventory_sheet_exclusions` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `inventories_id` int unsigned NOT NULL,
                `entities_id` int unsigned NOT NULL,
                `reason` text NOT NULL,
                `users_id` int unsigned NOT NULL DEFAULT 0,
                `date_creation` datetime DEFAULT NULL,
                PRIMARY KEY (`id`), UNIQUE KEY `uniq_inventory_sheet_exclusion` (`inventories_id`, `entities_id`),
                KEY `inventories_id` (`inventories_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
        foreach ($queries as $query) {
            if (!$DB->queryOrDie($query, 'Create departmentassets Draft scope exclusion schema')) {
                return false;
            }
        }

        // Add the optional BM07 reference to existing inventory records without
        // changing their status or any existing snapshot data.
        $inventoryTable = 'glpi_plugin_departmentassets_inventories';
        if (!$DB->fieldExists($inventoryTable, 'bm07_plans_id')) {
            if (!$DB->queryOrDie(
                "ALTER TABLE `$inventoryTable` ADD `bm07_plans_id` int unsigned NOT NULL DEFAULT 0 AFTER `entities_id`",
                'Add optional BM07 basis to inventory'
            )) {
                return false;
            }
        }
        return true;
    }

    public static function getDraftPreview($inventoryId)
    {
        global $DB;
        $inventoryId = (int) $inventoryId;
        $inventory = $DB->request([
            'SELECT' => ['id', 'name', 'code', 'entities_id', 'status'],
            'FROM' => 'glpi_plugin_departmentassets_inventories',
            'WHERE' => ['id' => $inventoryId],
            'LIMIT' => 1,
        ])->current();
        if (!$inventory || $inventory['status'] !== 'draft'
            || (int) ($_SESSION['glpiactive_entity'] ?? -1) !== (int) $inventory['entities_id']
            || !PluginDepartmentassetsPermission::canManageInventory((int) $inventory['entities_id'])) {
            return false;
        }
        require_once __DIR__ . '/asset.class.php';
        $deniedCount = 0;
        $deniedByEntity = [];
        $assets = PluginDepartmentassetsAsset::getAssets(false, $deniedCount, $deniedByEntity);
        $excludedAssets = [];
        $autoExcludedAssets = [];
        $restoredAutoExclusions = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'itemtype', 'items_id', 'reason', 'users_id', 'date_creation'],
            'FROM' => 'glpi_plugin_departmentassets_inventory_exclusions',
            'WHERE' => ['inventories_id' => $inventoryId],
        ]) as $row) {
            $key = $row['itemtype'] . ':' . (int) $row['items_id'];
            if ((string) $row['reason'] === '__RESTORED_AUTO_LINK_SCOPE__') {
                $restoredAutoExclusions[$key] = true;
            } else {
                $excludedAssets[$key] = $row;
                if (strpos((string) $row['reason'], 'AUTO_LINK_SCOPE:') === 0) {
                    $autoExcludedAssets[$key] = true;
                }
            }
        }
        $excludedSheets = [];
        foreach ($DB->request([
            'SELECT' => ['entities_id', 'reason', 'users_id', 'date_creation'],
            'FROM' => 'glpi_plugin_departmentassets_inventory_sheet_exclusions',
            'WHERE' => ['inventories_id' => $inventoryId],
        ]) as $row) {
            $excludedSheets[(int) $row['entities_id']] = $row;
        }
        // Build the reviewed asset map and current in-scope Computer links before
        // classifying exclusions, so obsolete automatic exclusions do not leak
        // into the UI/export counters.
        $assetEntities = [];
        foreach ($assets as $asset) {
            $assetEntities[$asset['itemtype'] . ':' . (int) $asset['id']] = (int) $asset['entities_id'];
        }
        $conflicts = [];
        $links = [];
        $linkedComputerInScope = [];
        if ($DB->tableExists('glpi_computers_items')) {
            foreach ($DB->request([
                'SELECT' => ['computers_id', 'itemtype', 'items_id'],
                'FROM' => 'glpi_computers_items',
                'WHERE' => ['is_deleted' => 0],
            ]) as $link) {
                $computerKey = 'Computer:' . (int) $link['computers_id'];
                $linkedKey = (string) $link['itemtype'] . ':' . (int) $link['items_id'];
                if (isset($assetEntities[$computerKey], $assetEntities[$linkedKey])) {
                    // A linked Computer only qualifies when both assets and both
                    // Entity Sheets remain included in the reviewed scope.
                    if (!isset($excludedAssets[$computerKey])
                        && !isset($excludedAssets[$linkedKey])
                        && !isset($excludedSheets[$assetEntities[$computerKey]])
                        && !isset($excludedSheets[$assetEntities[$linkedKey]])) {
                        $linkedComputerInScope[$linkedKey] = true;
                    }
                    // Keep every readable active relation in the scope hash; snapshot
                    // creation uses the same relation set for concurrency validation.
                    $links[] = [
                        'computers_id' => (int) $link['computers_id'],
                        'itemtype' => (string) $link['itemtype'],
                        'items_id' => (int) $link['items_id'],
                    ];
                }
                if (isset($assetEntities[$computerKey], $assetEntities[$linkedKey])
                    && $assetEntities[$computerKey] !== $assetEntities[$linkedKey]) {
                    $conflicts[] = [
                        'computer_id' => (int) $link['computers_id'],
                        'itemtype' => (string) $link['itemtype'],
                        'items_id' => (int) $link['items_id'],
                        'computer_entity' => $assetEntities[$computerKey],
                        'asset_entity' => $assetEntities[$linkedKey],
                    ];
                }
            }
        }

        // Reconcile obsolete automatic exclusions before calculating preview counts.
        // Only Monitor and Peripheral require an in-scope Computer link. Independent
        // Generic Objects (for example CCDC desks, chairs and cabinets) remain eligible.
        foreach ($autoExcludedAssets as $key => $_) {
            $excludedRow = $excludedAssets[$key] ?? [];
            $itemtype = (string) ($excludedRow['itemtype'] ?? '');
            if (!in_array($itemtype, ['Monitor', 'Peripheral'], true)
                || isset($linkedComputerInScope[$key])) {
                $exclusionId = (int) ($excludedRow['id'] ?? 0);
                if ($exclusionId <= 0) {
                    continue;
                }
                $restored = $DB->update(
                    'glpi_plugin_departmentassets_inventory_exclusions',
                    [
                        'reason' => '__RESTORED_AUTO_LINK_SCOPE__',
                        'users_id' => (int) Session::getLoginUserID(),
                        'date_creation' => date('Y-m-d H:i:s'),
                    ],
                    ['id' => $exclusionId]
                );
                if ($restored) {
                    unset($excludedAssets[$key], $autoExcludedAssets[$key]);
                    $restoredAutoExclusions[$key] = true;
                }
            }
        }

        $byEntity = [];
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM' => 'glpi_entities',
            'WHERE' => getEntitiesRestrictCriteria('glpi_entities'),
            'ORDER' => 'completename ASC',
        ]) as $entityRow) {
            $entityId = (int) $entityRow['id'];
            if (Session::haveAccessToEntity($entityId)) {
                $byEntity[$entityId] = [
                    'entities_id' => $entityId,
                    'assets' => 0,
                    'included' => 0,
                    'excluded' => 0,
                    'denied' => 0,
                    'auto_unreadable' => 0,
                    'items' => [],
                ];
            }
        }
        foreach ($assets as $asset) {
            $entityId = (int) $asset['entities_id'];
            $key = $asset['itemtype'] . ':' . (int) $asset['id'];
            if (!isset($byEntity[$entityId])) {
                $byEntity[$entityId] = ['entities_id' => $entityId, 'assets' => 0, 'included' => 0, 'excluded' => 0, 'denied' => 0, 'auto_unreadable' => 0, 'items' => []];
            }
            $byEntity[$entityId]['assets']++;
            $sheetExcluded = isset($excludedSheets[$entityId]);
            $excluded = isset($excludedAssets[$key]) || $sheetExcluded;
            if ($excluded) {
                $byEntity[$entityId]['excluded']++;
            } else {
                $byEntity[$entityId]['included']++;
            }
            $asset['is_excluded'] = $excluded;
            $asset['exclusion_reason'] = $excludedAssets[$key]['reason'] ?? ($excludedSheets[$entityId]['reason'] ?? '');
            $byEntity[$entityId]['items'][] = $asset;
        }
        foreach ($deniedByEntity as $entityId => $count) {
            if (!isset($byEntity[(int) $entityId])) {
                $byEntity[(int) $entityId] = [
                    'entities_id' => (int) $entityId,
                    'assets' => 0,
                    'included' => 0,
                    'excluded' => 0,
                    'denied' => 0,
                    'auto_unreadable' => 0,
                    'items' => [],
                ];
            }
            $byEntity[(int) $entityId]['denied'] = (int) $count;
        }
        // Count active AUTO_LINK_SCOPE exclusions independently of the readable asset list.
        // These assets may be absent from getAssets() because the current GLPI profile cannot read them.
        foreach ($autoExcludedAssets as $key => $_) {
            $entityId = isset($assetEntities[$key]) ? (int) $assetEntities[$key] : 0;
            if ($entityId <= 0) {
                $excludedRow = $excludedAssets[$key] ?? [];
                $itemtype = (string) ($excludedRow['itemtype'] ?? '');
                $itemsId = (int) ($excludedRow['items_id'] ?? 0);
                if ($itemtype === '' || $itemsId <= 0) {
                    continue;
                }
                // GLPI item classes may not be preloaded for assets hidden from getAssets().
                // Resolve the itemtype through GLPI instead of requiring class_exists().
                $item = getItemForItemtype($itemtype);
                if (!$item || !method_exists($item, 'getTable')) {
                    continue;
                }
                $table = (string) $item->getTable();
                if (!preg_match('/^[a-zA-Z0-9_]+$/', $table)
                    || !$DB->tableExists($table)
                    || !$DB->fieldExists($table, 'entities_id')) {
                    continue;
                }
                $itemFields = ['entities_id'];
                if ($DB->fieldExists($table, 'is_deleted')) $itemFields[] = 'is_deleted';
                $itemRow = $DB->request([
                    'SELECT' => $itemFields,
                    'FROM' => $table,
                    'WHERE' => ['id' => $itemsId],
                    'LIMIT' => 1,
                ])->current();
                // Soft-deleted GLPI assets never appear in Draft.
                if (!$itemRow || (isset($itemRow['is_deleted']) && (int) $itemRow['is_deleted'] !== 0)) {
                    continue;
                }
                $entityId = (int) $itemRow['entities_id'];
            }
            if (!isset($byEntity[$entityId])) {
                $byEntity[$entityId] = [
                    'entities_id' => $entityId,
                    'assets' => 0,
                    'included' => 0,
                    'excluded' => 0,
                    'denied' => 0,
                    'auto_unreadable' => 0,
                    'items' => [],
                ];
            }
            // Keep non-deleted auto-excluded assets visible in Draft even when the
            // current GLPI profile cannot read their details. Use a neutral placeholder
            // and retain the Restore action without exposing protected asset fields.
            if (!isset($assetEntities[$key])) {
                $byEntity[$entityId]['items'][] = [
                    'id' => $itemsId,
                    'itemtype' => $itemtype,
                    'entities_id' => $entityId,
                    'name' => 'Tài sản không đọc được theo quyền GLPI',
                    'serial' => '',
                    'otherserial' => '',
                    'configuration' => '',
                    'is_excluded' => true,
                    'exclusion_reason' => (string) ($excludedRow['reason'] ?? 'AUTO_LINK_SCOPE'),
                    'is_unreadable_auto_exclusion' => true,
                ];
                $byEntity[$entityId]['assets']++;
                $byEntity[$entityId]['excluded']++;
                $byEntity[$entityId]['auto_unreadable']++;
                if (isset($deniedByEntity[$entityId]) && (int) $deniedByEntity[$entityId] > 0) {
                    $deniedByEntity[$entityId]--;
                }
            }
        }
        foreach ($byEntity as $entityId => &$entitySummary) {
            if (isset($excludedSheets[(int) $entityId])) {
                $entitySummary['included'] = 0;
                $entitySummary['excluded'] = $entitySummary['assets'] + $entitySummary['denied'];
            }
        }
        unset($entitySummary);
        // Automatically exclude unlinked Monitors and Peripherals outside the reviewed Computer scope.
        // A single in-scope Computer link is sufficient, even if other links are outside the scope.
        foreach ($assets as $asset) {
            $itemtype = (string) $asset['itemtype'];
            $assetId = (int) $asset['id'];
            if (!in_array($itemtype, ['Monitor', 'Peripheral'], true)) {
                continue;
            }
            $key = $itemtype . ':' . $assetId;
            $entityId = (int) $asset['entities_id'];
            if (isset($linkedComputerInScope[$key])
                || isset($restoredAutoExclusions[$key])
                || isset($excludedSheets[$entityId])
                || isset($excludedAssets[$key])) {
                continue;
            }
            $autoReason = 'AUTO_LINK_SCOPE: Không có máy tính liên kết trong phạm vi rà soát.';
            $inserted = $DB->insert(
                'glpi_plugin_departmentassets_inventory_exclusions',
                [
                    'inventories_id' => $inventoryId,
                    'itemtype' => $itemtype,
                    'items_id' => $assetId,
                    'reason' => $autoReason,
                    'users_id' => (int) Session::getLoginUserID(),
                    'date_creation' => date('Y-m-d H:i:s'),
                ]
            );
            if ($inserted) {
                $excludedAssets[$key] = [
                    'itemtype' => $itemtype,
                    'items_id' => $assetId,
                    'reason' => $autoReason,
                ];
                $byEntity[$entityId]['included'] = max(0, (int) $byEntity[$entityId]['included'] - 1);
                $byEntity[$entityId]['excluded'] = (int) ($byEntity[$entityId]['excluded'] ?? 0) + 1;
                foreach ($byEntity[$entityId]['items'] as &$previewItem) {
                    if ((string) $previewItem['itemtype'] === $itemtype && (int) $previewItem['id'] === $assetId) {
                        $previewItem['is_excluded'] = true;
                        $previewItem['exclusion_reason'] = $autoReason;
                        break;
                    }
                }
                unset($previewItem);
            }
        }
        ksort($byEntity);
        $scopeHash = self::buildScopeHash($assets, $excludedAssets, $excludedSheets, $links, $deniedByEntity);
        return [
            'inventory' => $inventory,
            'scope_hash' => $scopeHash,
            'links' => $links,
            'entities' => $byEntity,
            'assets' => $assets,
            'excluded_assets' => $excludedAssets,
            'excluded_sheets' => $excludedSheets,
            'denied_count' => $deniedCount,
            'denied_by_entity' => $deniedByEntity,
            'unresolved_denied_count' => array_sum(array_intersect_key(
                $deniedByEntity,
                array_flip(array_diff(array_keys($deniedByEntity), array_keys($excludedSheets)))
            )),
            'conflicts' => $conflicts,
        ];
    }

    public static function updateDraftExclusion($inventoryId, $type, $itemtype, $itemId, $entityId, $reason, $exclude)
    {
        global $DB;
        $inventoryId = (int) $inventoryId;
        $itemId = (int) $itemId;
        $entityId = (int) $entityId;
        $reason = trim((string) $reason);
        if ($inventoryId <= 0
            || $reason === '' || mb_strlen($reason, 'UTF-8') > 2000) {
            return false;
        }
        $inventory = $DB->request([
            'SELECT' => ['id', 'status', 'entities_id'],
            'FROM' => 'glpi_plugin_departmentassets_inventories',
            'WHERE' => ['id' => $inventoryId],
            'LIMIT' => 1,
        ])->current();
        if (!$inventory || $inventory['status'] !== 'draft'
            || (int) ($_SESSION['glpiactive_entity'] ?? -1) !== (int) $inventory['entities_id']
            || !PluginDepartmentassetsPermission::canManageInventory((int) $inventory['entities_id'])) {
            return false;
        }
        if ($type === 'asset' && $itemId > 0 && preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', (string) $itemtype)) {
            require_once __DIR__ . '/asset.class.php';
            $deniedCount = 0;
            $inScope = false;
            foreach (PluginDepartmentassetsAsset::getAssets(false, $deniedCount) as $candidate) {
                if ($candidate['itemtype'] === $itemtype && (int) $candidate['id'] === $itemId) {
                    $inScope = true;
                    break;
                }
            }
            // Restoring an unreadable automatic exclusion is allowed for inventory
            // managers, but protected asset details remain hidden. Verify the marker,
            // live GLPI record, soft-delete state and Entity access.
            if (!$inScope && !$exclude) {
                $autoRow = $DB->request([
                    'SELECT' => ['reason'],
                    'FROM' => 'glpi_plugin_departmentassets_inventory_exclusions',
                    'WHERE' => ['inventories_id' => $inventoryId, 'itemtype' => $itemtype, 'items_id' => $itemId],
                    'LIMIT' => 1,
                ])->current();
                $item = getItemForItemtype($itemtype);
                if ($autoRow && strpos((string) $autoRow['reason'], 'AUTO_LINK_SCOPE:') === 0
                    && $item && method_exists($item, 'getTable')) {
                    $assetTable = (string) $item->getTable();
                    if (preg_match('/^[a-zA-Z0-9_]+$/', $assetTable)
                        && $DB->tableExists($assetTable) && $DB->fieldExists($assetTable, 'entities_id')) {
                        $fields = ['entities_id'];
                        if ($DB->fieldExists($assetTable, 'is_deleted')) $fields[] = 'is_deleted';
                        $assetRow = $DB->request([
                            'SELECT' => $fields, 'FROM' => $assetTable,
                            'WHERE' => ['id' => $itemId], 'LIMIT' => 1,
                        ])->current();
                        $inScope = $assetRow
                            && (!isset($assetRow['is_deleted']) || (int) $assetRow['is_deleted'] === 0)
                            && Session::haveAccessToEntity((int) $assetRow['entities_id']);
                    }
                }
            }
            if (!$inScope) {
                return false;
            }
            $table = 'glpi_plugin_departmentassets_inventory_exclusions';
            $where = ['inventories_id' => $inventoryId, 'itemtype' => $itemtype, 'items_id' => $itemId];
            $values = $where;
            $description = 'Tài sản ' . $itemtype . ' #' . $itemId;
        } elseif ($type === 'sheet' && $entityId >= 0 && Session::haveAccessToEntity($entityId)) {
            $table = 'glpi_plugin_departmentassets_inventory_sheet_exclusions';
            $where = ['inventories_id' => $inventoryId, 'entities_id' => $entityId];
            $values = $where;
            $description = 'Sheet Entity #' . $entityId;
        } else {
            return false;
        }
        $started = false;
        try {
            $DB->beginTransaction();
            $started = true;
            // Claim a transient status so scope edits serialize against Snapshot creation.
            $draftClaim = $DB->update(
                'glpi_plugin_departmentassets_inventories',
                ['status' => 'scope_editing', 'date_mod' => date('Y-m-d H:i:s')],
                ['id' => $inventoryId, 'status' => 'draft']
            );
            if (!$draftClaim || (int) $DB->affectedRows() !== 1) {
                throw new RuntimeException('Đợt không còn ở trạng thái Nháp; phạm vi đã bị khóa.');
            }
            if ($exclude) {
                $existing = $DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => $where, 'LIMIT' => 1])->current();
                $data = [
                    'reason' => $reason,
                    'users_id' => (int) Session::getLoginUserID(),
                    'date_creation' => date('Y-m-d H:i:s'),
                ];
                if ($existing) {
                    $ok = $DB->update($table, $data, ['id' => (int) $existing['id']]);
                } else {
                    $ok = $DB->insert($table, $values + $data);
                }
                $action = 'draft_scope_excluded';
                $details = 'Loại ' . $description . '. Lý do: ' . $reason;
            } else {
                $existing = $DB->request(['SELECT' => ['id', 'reason'], 'FROM' => $table, 'WHERE' => $where, 'LIMIT' => 1])->current();
                if ($existing && strpos((string) $existing['reason'], 'AUTO_LINK_SCOPE:') === 0) {
                    $ok = $DB->update($table, [
                        'reason' => '__RESTORED_AUTO_LINK_SCOPE__',
                        'users_id' => (int) Session::getLoginUserID(),
                        'date_creation' => date('Y-m-d H:i:s'),
                    ], ['id' => (int) $existing['id']]);
                } else {
                    $ok = $DB->delete($table, $where);
                }
                $action = 'draft_scope_restored';
                $details = 'Khôi phục ' . $description . '. Lý do: ' . $reason;
            }
            if (!$ok || !self::log($inventoryId, $action, $details)) {
                throw new RuntimeException('Không lưu được thay đổi phạm vi Draft hoặc nhật ký.');
            }
            $restored = $DB->update(
                'glpi_plugin_departmentassets_inventories',
                ['status' => 'draft', 'date_mod' => date('Y-m-d H:i:s')],
                ['id' => $inventoryId, 'status' => 'scope_editing']
            );
            if (!$restored || (int) $DB->affectedRows() !== 1) {
                throw new RuntimeException('Không thể mở lại trạng thái Nháp sau khi cập nhật phạm vi.');
            }
            $DB->commit();
            $started = false;
            return true;
        } catch (Throwable $e) {
            if ($started) $DB->rollBack();
            Toolbox::logInFile('departmentassets', 'Draft scope update failed: ' . $e->getMessage() . PHP_EOL);
            return false;
        }
    }

    public static function canDeleteInventory($inventoryId)
    {
        global $DB;
        $inventory = $DB->request([
            'SELECT' => ['id', 'status', 'entities_id', 'closed_at'],
            'FROM' => 'glpi_plugin_departmentassets_inventories',
            'WHERE' => ['id' => (int) $inventoryId],
            'LIMIT' => 1,
        ])->current();
        if (!$inventory || !PluginDepartmentassetsPermission::canDeleteInventory((int) $inventory['entities_id'])
            || !in_array($inventory['status'], ['draft', 'open'], true)
            || !empty($inventory['closed_at'])) {
            return false;
        }
        if ($inventory['status'] === 'draft') return true;
        $count = 0;
        $confirmed = 0;
        foreach ($DB->request([
            'SELECT' => ['status'],
            'FROM' => 'glpi_plugin_departmentassets_inventory_sheets',
            'WHERE' => ['inventories_id' => (int) $inventoryId],
        ]) as $sheet) {
            $count++;
            if ($sheet['status'] === 'confirmed') $confirmed++;
        }
        return $count === 0 || $confirmed < $count;
    }

    public static function deleteInventory($inventoryId)
    {
        global $DB;
        $inventoryId = (int) $inventoryId;
        if ($inventoryId <= 0) return false;
        $started = false;
        try {
            $DB->beginTransaction();
            $started = true;
            if (!self::canDeleteInventory($inventoryId)) {
                throw new RuntimeException('Chỉ được xóa đợt khi chưa hoàn thành và chưa chốt.');
            }
            // Atomically claim only an incomplete inventory. The SQL condition is re-evaluated
            // after any concurrent Sheet confirmation releases its parent-row lock.
            $claimSql = "UPDATE `glpi_plugin_departmentassets_inventories` AS i
                SET `status` = 'deleting'
                WHERE i.`id` = " . $inventoryId . "
                  AND i.`status` IN ('draft', 'open')
                  AND (
                    i.`status` = 'draft'
                    OR NOT EXISTS (
                        SELECT 1 FROM `glpi_plugin_departmentassets_inventory_sheets` s
                        WHERE s.`inventories_id` = i.`id`
                    )
                    OR EXISTS (
                        SELECT 1 FROM `glpi_plugin_departmentassets_inventory_sheets` s
                        WHERE s.`inventories_id` = i.`id` AND s.`status` <> 'confirmed'
                    )
                  )";
            $claimed = $DB->queryOrDie($claimSql, 'Claim incomplete inventory for deletion');
            if (!$claimed || (int) $DB->affectedRows() !== 1) {
                throw new RuntimeException('Đợt đã hoàn thành, đã chốt hoặc đang được thao tác khác; không thể xóa.');
            }
            $assetIds = [];
            foreach ($DB->request([
                'SELECT' => ['id'],
                'FROM' => 'glpi_plugin_departmentassets_inventory_assets',
                'WHERE' => ['inventories_id' => $inventoryId],
            ]) as $asset) $assetIds[] = (int) $asset['id'];
            if ($assetIds) {
                $DB->delete('glpi_plugin_departmentassets_inventory_results', ['inventory_assets_id' => $assetIds]);
            }
            $tables = [
                'glpi_plugin_departmentassets_inventory_actions',
                'glpi_plugin_departmentassets_inventory_approvals',
                'glpi_plugin_departmentassets_inventory_documents',
                'glpi_plugin_departmentassets_inventory_discoveries',
                'glpi_plugin_departmentassets_inventory_relations',
                'glpi_plugin_departmentassets_inventory_logs',
                'glpi_plugin_departmentassets_inventory_exclusions',
                'glpi_plugin_departmentassets_inventory_sheet_exclusions',
                'glpi_plugin_departmentassets_inventory_assets',
                'glpi_plugin_departmentassets_inventory_sheets',
            ];
            foreach ($tables as $table) {
                if ($DB->tableExists($table) && !$DB->delete($table, ['inventories_id' => $inventoryId])) {
                    throw new RuntimeException('Không xóa được dữ liệu liên quan trong ' . $table);
                }
            }
            if (!$DB->delete('glpi_plugin_departmentassets_inventories', ['id' => $inventoryId])) {
                throw new RuntimeException('Không xóa được đợt kiểm kê.');
            }
            $DB->commit();
            $started = false;
            Toolbox::logInFile('departmentassets', 'Deleted incomplete inventory #' . $inventoryId . '; original GLPI assets and Documents were preserved.' . PHP_EOL);
            return true;
        } catch (Throwable $e) {
            if ($started) $DB->rollBack();
            Toolbox::logInFile('departmentassets', 'Inventory deletion failed for #' . $inventoryId . ': ' . $e->getMessage() . PHP_EOL);
            return false;
        }
    }

}
