<?php

class PluginDepartmentassetsPreference
{
    public static function getAvailableColumns()
    {
  	return [
   	     'itemtype'          => 'Loại tài sản',
   	     'name'              => 'Tên tài sản',
   	     'serial'            => 'Số sê-ri',
   	     'otherserial'       => 'Mã tài sản (ezBook)',
           'configuration'     => 'Cấu hình/Thông số',
   	     'locations_id'      => 'Vị trí',
   	     'users_id'          => 'Người sử dụng',
   	     'user_department'   => 'Phòng ban người sử dụng',
   	     'groups_id'         => 'Nhóm',
   	     'states_id'         => 'Tình trạng',
   	     'use_date'           => 'Ngày bắt đầu đưa vào sử dụng',
    	];
    }

    public static function getDefaults()
    {
        return [
   	     'itemtype',
   	     'name',
   	     'serial',
   	     'otherserial',
   	     'configuration',
   	     'locations_id',
   	     'users_id',
   	     'user_department',
   	     'groups_id',
   	     'states_id',
   	     'use_date',
        ];
    }

    public static function getForUser($users_id)
    {
        global $DB;

        $defaults = self::getDefaults();

        $iterator = $DB->request([
            'SELECT' => ['columns_order', 'columns_visible'],
            'FROM'   => 'glpi_plugin_departmentassets_preferences',
            'WHERE'  => ['users_id' => (int) $users_id],
            'LIMIT'  => 1,
        ]);

        $row = $iterator->current();

        if (!$row) {
            return $defaults;
        }

        $order = json_decode($row['columns_order'] ?? '', true);
        $visible = json_decode($row['columns_visible'] ?? '', true);

        if (!is_array($order) || !is_array($visible)) {
            return $defaults;
        }

        $available = self::getAvailableColumns();

        // Nâng cấp cấu hình đã lưu trước đây:
        // tự bật cột ngày bắt đầu sử dụng cho người dùng hiện hữu
        // mà không thay đổi các cột hoặc thứ tự họ đã chọn.
        $needsUpdate = false;

        if (!in_array('use_date', $order, true)) {
            $order[] = 'use_date';
            $needsUpdate = true;
        }

        if (!in_array('use_date', $visible, true)) {
            $visible[] = 'use_date';
            $needsUpdate = true;
        }

        // Bổ sung Mã tài sản (ezBook) cho cấu hình được tạo trước khi
        // có cột này. Nếu cột đã có trong thứ tự nhưng đang bị ẩn,
        // giữ nguyên lựa chọn ẩn của người dùng.
        if (!in_array('otherserial', $order, true)) {
            $order[] = 'otherserial';
            $visible[] = 'otherserial';
            $needsUpdate = true;
        }

        // Make the new column visible for existing users without changing other preferences.
        if (!in_array('configuration', $order, true)) {
            $order[] = 'configuration';
            $visible[] = 'configuration';
            $needsUpdate = true;
        }

        if ($needsUpdate) {
            $DB->update(
                'glpi_plugin_departmentassets_preferences',
                [
                    'columns_order'   => json_encode(
                        $order,
                        JSON_UNESCAPED_UNICODE
                    ),
                    'columns_visible' => json_encode(
                        $visible,
                        JSON_UNESCAPED_UNICODE
                    ),
                    'date_mod' => date('Y-m-d H:i:s'),
                ],
                ['users_id' => (int) $users_id]
            );
        }

        $result = [];

        foreach ($order as $column) {
            if (
                is_string($column)
                && isset($available[$column])
                && in_array($column, $visible, true)
                && !in_array($column, $result, true)
            ) {
                $result[] = $column;
            }
        }

        return $result ?: $defaults;
    }

    public static function saveForUser($users_id, $columns)
    {
        global $DB;

        $available = self::getAvailableColumns();
        $clean = [];

        if (is_array($columns)) {
            foreach ($columns as $column) {
                if (
                    is_string($column)
                    && isset($available[$column])
                    && !in_array($column, $clean, true)
                ) {
                    $clean[] = $column;
                }
            }
        }

        if (!$clean) {
            $clean = self::getDefaults();
        }

        $users_id = (int) $users_id;
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE);

        $iterator = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_plugin_departmentassets_preferences',
            'WHERE'  => ['users_id' => $users_id],
            'LIMIT'  => 1,
        ]);

        $row = $iterator->current();

        $data = [
            'columns_order'   => $json,
            'columns_visible' => $json,
            'date_mod'        => date('Y-m-d H:i:s'),
        ];

        if ($row) {
            return $DB->update(
                'glpi_plugin_departmentassets_preferences',
                $data,
                ['id' => (int) $row['id']]
            );
        }

        $data['users_id'] = $users_id;

        return $DB->insert(
            'glpi_plugin_departmentassets_preferences',
            $data
        );
    }
}
