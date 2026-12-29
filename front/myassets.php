<?php

include('../../../inc/includes.php');


Session::checkCentralAccess();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
}

require_once(__DIR__ . '/../inc/asset.class.php');
require_once(__DIR__ . '/../inc/preference.class.php');
require_once(__DIR__ . '/../inc/spreadsheetml.class.php');

global $DB;

function plugin_departmentassets_decode_entities($value)
{
    $value = (string) $value;
    for ($i = 0; $i < 3; $i++) {
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $value) {
            break;
        }
        $value = $decoded;
    }
    return $value;
}

function plugin_departmentassets_escape($value)
{
    return htmlspecialchars(
        plugin_departmentassets_decode_entities($value),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function plugin_departmentassets_format_configuration($value)
{
    return preg_replace('/\\s*;\\s*/u', ";\\n", (string) $value);
}

function plugin_departmentassets_dropdown($table, $id)
{
    if (!$id) {
        return '';
    }

    return Dropdown::getDropdownName($table, $id);
}

function plugin_departmentassets_username($id)
{
    if (!$id) {
        return '';
    }

    return getUserName($id);
}

function plugin_departmentassets_entity_label($value)
{
    $value = plugin_departmentassets_decode_entities($value);
    $parts = preg_split('/\\s*>\\s*/u', $value);
    $label = trim((string) end($parts));
    return $label !== '' ? $label : '—';
}

function plugin_departmentassets_itemtype_name($itemtype)
{
    $item = getItemForItemtype($itemtype);

    if ($item && method_exists($item, 'getTypeName')) {
        return $item->getTypeName(1);
    }

    return $itemtype;
}

function plugin_departmentassets_cell($column, $asset)
{

    switch ($column) {
        case 'itemtype':
            return plugin_departmentassets_itemtype_name($asset['itemtype']);

        case 'name':
            return $asset['name'];

        case 'serial':
            return $asset['serial'];

        case 'otherserial':
            return $asset['otherserial'];

        case 'configuration':
            return $asset['configuration'] ?? '';

        case 'locations_id':
            return plugin_departmentassets_dropdown(
                'glpi_locations',
                $asset['locations_id']
            );

        case 'users_id':
            return plugin_departmentassets_username($asset['users_id']);

        case 'user_department':
            return plugin_departmentassets_entity_label(
                plugin_departmentassets_dropdown(
                    'glpi_entities',
                    $asset['user_department_id']
                )
            );

        case 'groups_id':
            return plugin_departmentassets_dropdown(
                'glpi_groups',
                $asset['groups_id']
            );

        case 'states_id':
            return plugin_departmentassets_dropdown(
                'glpi_states',
                $asset['states_id']
            );

        case 'use_date':
            $useDate = $asset['use_date'] ?? '';

            if (
                !$useDate
                || $useDate === '0000-00-00'
                || !preg_match('/^\\d{4}-\\d{2}-\\d{2}$/', $useDate)
            ) {
                return '';
            }

            $timestamp = strtotime($useDate);

            return $timestamp !== false
                ? date('d/m/Y', $timestamp)
                : '';

        default:
            return '';
    }
}

$availableColumns = PluginDepartmentassetsPreference::getAvailableColumns();
$defaultColumns = PluginDepartmentassetsPreference::getDefaults();
$preferenceTable = 'glpi_plugin_departmentassets_preferences';

// Đọc cấu hình cột riêng của tài khoản hiện tại.
$columns = $defaultColumns;

if ($DB->tableExists($preferenceTable)) {
    $columns = PluginDepartmentassetsPreference::getForUser(
        Session::getLoginUserID()
    );
}

$message = '';
/*
 * Lưu cấu hình cột của tài khoản hiện tại.
 */

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_columns'])) {

    if (!$DB->tableExists($preferenceTable)) {
        $message = 'Bảng cấu hình chưa được tạo. Hãy cài đặt plugin trước.';
    } else {
        $submitted = $_POST['columns'] ?? [];
        $orderedColumns = [];

        foreach ($availableColumns as $column => $label) {
            if (
                isset($submitted[$column])
                && isset($submitted[$column]['enabled'])
            ) {
                $orderedColumns[] = [
                    'column'   => $column,
                    'order'    => isset($submitted[$column]['order'])
                        ? (int) $submitted[$column]['order']
                        : 999,
                    'position' => count($orderedColumns),
                ];
            }
        }

        usort($orderedColumns, function ($a, $b) {
            if ($a['order'] === $b['order']) {
                return $a['position'] <=> $b['position'];
            }

            return $a['order'] <=> $b['order'];
        });

        $columnsToSave = array_column($orderedColumns, 'column');

        if (empty($columnsToSave)) {
            $message = 'Bạn cần chọn ít nhất một cột.';
        } else {
            $saved = PluginDepartmentassetsPreference::saveForUser(
                Session::getLoginUserID(),
                $columnsToSave
            );

            if ($saved) {
                Html::redirect(
                    $CFG_GLPI['root_doc']
                    . '/plugins/departmentassets/front/myassets.php'
                );
            } else {
                $message = 'Không thể lưu cấu hình. Vui lòng thử lại.';
            }
        }
    }
}


/*
 * Lấy dữ liệu tài sản.
 */

function plugin_departmentassets_csv_value($value)
{
    $value = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
}

$assets = PluginDepartmentassetsAsset::getAssets();

if (($_GET['export'] ?? '') === 'xls') {
    $exportRows = [];
    $exportRows[] = ['style' => 'title', 'height' => 30, 'cells' => ['DANH SÁCH TÀI SẢN PHÒNG BAN']];
    $exportRows[] = ['style' => 'meta', 'cells' => [
        ['value' => 'Thời điểm xuất', 'style' => 'label'],
        date('d/m/Y H:i:s'),
        ['value' => 'Tổng số bản ghi', 'style' => 'label'],
        ['value' => count($assets), 'type' => 'Number', 'style' => 'number']
    ]];
    $exportRows[] = ['style' => 'header', 'height' => 32, 'cells' => array_map(function ($column) use ($availableColumns) {
        return $availableColumns[$column] ?? $column;
    }, $columns)];
    foreach ($assets as $index => $asset) {
        $cells = [];
        foreach ($columns as $column) {
            $cells[] = plugin_departmentassets_cell($column, $asset);
        }
        $exportRows[] = ['style' => ($index % 2 === 0 ? 'body' : 'alt'), 'cells' => $cells];
    }
    PluginDepartmentassetsSpreadsheetML::output('tai-san-phong-ban.xls', [[
        'name' => 'Tai san phong ban',
        'widths' => array_fill(0, count($columns), 150),
        'rows' => $exportRows
    ]]);
}

if (($_GET['export'] ?? '') === 'csv') {
    $filename = 'tai-san-phong-ban.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, array_map(function ($column) use ($availableColumns) {
        return $availableColumns[$column] ?? $column;
    }, $columns));
    foreach ($assets as $asset) {
        $row = [];
        foreach ($columns as $column) {
            $row[] = plugin_departmentassets_csv_value(
                plugin_departmentassets_cell($column, $asset)
            );
        }
        fputcsv($out, $row);
    }
    fclose($out);
    exit;
}


Html::header(
    'Tài sản phòng ban',
    $_SERVER['PHP_SELF'],
    'tools',
    'plugindepartmentassetsmenu'
);

echo "<div class='container-fluid' style='padding-left: 24px;'>";
echo "<div class='page-header mb-3'>";
echo "<h2>Tài sản phòng ban</h2>";
echo "</div>";

if ($message !== '') {
    echo "<div class='alert alert-info'>";
    echo plugin_departmentassets_escape($message);
    echo "</div>";
}

/* 
 * Bộ chọn cột theo kiểu thêm/bỏ trường của GLPI.
 */
echo "<div class='card mb-3'>";
echo "<div class='card-header p-0'>";
echo "<button type='button' class='btn btn-link text-decoration-none text-start w-100 px-3 py-2' "
    . "id='departmentassets-column-toggle' aria-expanded='false' "
    . "aria-controls='departmentassets-column-panel'>"
    . "<strong>Tùy chỉnh cột hiển thị</strong> "
    . "<span class='float-end' id='departmentassets-column-toggle-icon' aria-hidden='true'>▾</span>"
    . "</button>";
echo "</div>";
echo "<div id='departmentassets-column-panel' hidden>";
echo "<div class='card-body'>";
echo "<form method='post' id='departmentassets-column-form'>";
echo Html::hidden('_glpi_csrf_token', ['value' => Session::getNewCSRFToken()]);
echo "<div class='row g-2 align-items-end mb-3'>";
echo "<div class='col-md-6'><label class='form-label' for='departmentassets-add-column'>Thêm cột</label>";
echo "<select class='form-select' id='departmentassets-add-column'><option value=''>Chọn trường cần hiển thị...</option>";
foreach ($availableColumns as $column => $label) {
    echo "<option value='" . plugin_departmentassets_escape($column) . "'>" . plugin_departmentassets_escape($label) . "</option>";
}
echo "</select></div>";
echo "<div class='col-md-auto'><button type='button' class='btn btn-outline-primary' id='departmentassets-add-column-btn'>Thêm cột</button></div>";
echo "</div>";
echo "<div class='text-muted mb-2'>Các cột đang hiển thị. Có thể bỏ cột hoặc thay đổi thứ tự bằng nút lên/xuống.</div>";
echo "<ol class='list-group mb-3' id='departmentassets-selected-columns'>";
foreach ($columns as $column) {
    if (!isset($availableColumns[$column])) {
        continue;
    }
    echo "<li class='list-group-item d-flex align-items-center gap-2' data-column='" . plugin_departmentassets_escape($column) . "'>";
    echo "<span class='flex-grow-1'>" . plugin_departmentassets_escape($availableColumns[$column]) . "</span>";
    echo "<input type='hidden' name='columns[" . plugin_departmentassets_escape($column) . "][enabled]' value='1'>";
    echo "<input type='hidden' class='column-order' name='columns[" . plugin_departmentassets_escape($column) . "][order]' value=''>";
    echo "<button type='button' class='btn btn-sm btn-outline-secondary column-up' aria-label='Đưa lên'>↑</button>";
    echo "<button type='button' class='btn btn-sm btn-outline-secondary column-down' aria-label='Đưa xuống'>↓</button>";
    echo "<button type='button' class='btn btn-sm btn-outline-danger column-remove'>Bỏ</button>";
    echo "</li>";
}
echo "</ol>";
echo "<button type='submit' name='save_columns' value='1' class='btn btn-primary'>Lưu cấu hình cột</button>";
echo "</form></div></div></div>";

echo "<script>
(function () {
    const toggle = document.getElementById('departmentassets-column-toggle');
    const panel = document.getElementById('departmentassets-column-panel');
    const toggleIcon = document.getElementById('departmentassets-column-toggle-icon');

    if (toggle && panel) {
        toggle.addEventListener('click', function () {
            const isExpanded = toggle.getAttribute('aria-expanded') === 'true';
            toggle.setAttribute('aria-expanded', isExpanded ? 'false' : 'true');
            panel.hidden = isExpanded;
            if (toggleIcon) {
                toggleIcon.textContent = isExpanded ? '▾' : '▴';
            }
        });
    }

    const available = " . json_encode($availableColumns, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) . ";
    const list = document.getElementById('departmentassets-selected-columns');
    const select = document.getElementById('departmentassets-add-column');
    const addButton = document.getElementById('departmentassets-add-column-btn');
    const form = document.getElementById('departmentassets-column-form');
    if (!list || !select || !addButton || !form) return;

    function refresh() {
        const selected = Array.from(list.children).map(function (li) {
            return li.dataset.column;
        });
        Array.from(select.options).forEach(function (option) {
            if (option.value) option.disabled = selected.includes(option.value);
        });
        list.querySelectorAll('li').forEach(function (li, index) {
            li.querySelector('.column-order').value = index + 1;
            li.querySelector('.column-up').disabled = index === 0;
            li.querySelector('.column-down').disabled = index === list.children.length - 1;
        });
    }

    function addColumn(key) {
        if (!available[key] || Array.from(list.children).some(function (item) { return item.dataset.column === key; })) return;
        const li = document.createElement('li');
        li.className = 'list-group-item d-flex align-items-center gap-2';
        li.dataset.column = key;
        const label = document.createElement('span');
        label.className = 'flex-grow-1';
        label.textContent = available[key];
        li.appendChild(label);
        const enabled = document.createElement('input');
        enabled.type = 'hidden';
        enabled.name = 'columns[' + key + '][enabled]';
        enabled.value = '1';
        li.appendChild(enabled);
        const order = document.createElement('input');
        order.type = 'hidden';
        order.className = 'column-order';
        order.name = 'columns[' + key + '][order]';
        li.appendChild(order);
        [['↑','column-up','Đưa lên'],['↓','column-down','Đưa xuống'],['Bỏ','column-remove','Bỏ']].forEach(function (spec) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm ' + (spec[1] === 'column-remove' ? 'btn-outline-danger ' : 'btn-outline-secondary ') + spec[1];
            button.textContent = spec[0];
            button.setAttribute('aria-label', spec[2]);
            li.appendChild(button);
        });
        list.appendChild(li);
        refresh();
    }

    addButton.addEventListener('click', function () {
        if (select.value) addColumn(select.value);
        select.value = '';
    });
    list.addEventListener('click', function (event) {
        const button = event.target.closest('button');
        if (!button) return;
        const li = button.closest('li');
        if (button.classList.contains('column-remove')) li.remove();
        if (button.classList.contains('column-up') && li.previousElementSibling) {
            list.insertBefore(li, li.previousElementSibling);
        }
        if (button.classList.contains('column-down') && li.nextElementSibling) {
            list.insertBefore(li.nextElementSibling, li);
        }
        refresh();
    });
    form.addEventListener('submit', function (event) {
        refresh();
        if (!list.children.length) {
            event.preventDefault();
            alert('Bạn cần chọn ít nhất một cột.');
        }
    });
    refresh();
})();
</script>";

/*
 * Danh sách tài sản.
 */

echo "<div class='mb-3' style='padding-left: 24px;'>";
echo "<div class='d-flex align-items-center justify-content-between flex-wrap gap-2'><strong id='departmentassets-count'>Tổng số bản ghi: "
    . count($assets) . "</strong><div class='d-flex gap-2'><a class='btn btn-outline-success btn-sm' href='"
    . plugin_departmentassets_escape($_SERVER['PHP_SELF'] . '?export=xls') . "'>Xuất Excel (.xls)</a><a class='btn btn-outline-secondary btn-sm' href='"
    . plugin_departmentassets_escape($_SERVER['PHP_SELF'] . '?export=csv') . "'>Xuất CSV</a></div></div>";
echo "</div>";

echo "<div class='table-responsive' style='padding-left: 24px;'>";
echo "<table id='departmentassets-table' class='table table-hover table-striped table-bordered'>";

// Tiêu đề cột
echo "<thead><tr>";

foreach ($columns as $index => $column) {
    echo "<th data-sort-index='" . (int) $index . "' "
        . "style='cursor:pointer; white-space:nowrap;'>";

    echo plugin_departmentassets_escape($availableColumns[$column]);

    echo " <span class='sort-indicator' style='font-size:11px;'>↕</span>";
    echo "</th>";
}

echo "</tr>";


// Hàng lọc
echo "<tr class='departmentassets-filter-row'>";

foreach ($columns as $index => $column) {
    echo "<th>";

    $filterMode = in_array(
        $column,
        ['itemtype', 'locations_id', 'user_department'],
        true
    ) ? 'select' : 'text';

    echo "<input type='search' "
        . "class='form-control form-control-sm' "
        . "data-filter-index='" . (int) $index . "' "
        . "data-filter-mode='" . $filterMode . "' "
        . "placeholder='Lọc...' "
        . "aria-label='Lọc "
        . plugin_departmentassets_escape($availableColumns[$column])
        . "'>";

    echo "</th>";
}

echo "</tr></thead><tbody>";

if (empty($assets)) {
    echo "<tr><td colspan='" . count($columns) . "'>";
    echo "Chưa có tài sản trong phạm vi phòng ban được phân quyền.";
    echo "</td></tr>";
} else {
    foreach ($assets as $asset) {
        echo "<tr data-asset-row='1'>";

        foreach ($columns as $column) {
            $value = plugin_departmentassets_cell($column, $asset);
            $escapedValue = plugin_departmentassets_escape($value);
            if ($column === 'name') {
                $assetUrl = PluginDepartmentassetsAsset::getAssetUrl($asset['itemtype'], $asset['id']);
                if ($assetUrl !== '') {
                    $escapedValue = "<a href='" . htmlspecialchars($assetUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "'>" . $escapedValue . "</a>";
                }
            }
            echo "<td" . ($column === 'configuration' ? " style='white-space:normal;overflow-wrap:anywhere;word-break:break-word;'" : "") . ">"
                . ($column === 'configuration'
                    ? nl2br(plugin_departmentassets_escape(plugin_departmentassets_format_configuration($value)))
                    : $escapedValue)
                . "</td>";
        }

        echo "</tr>";
    }
}

echo "</tbody></table>";
echo "</div>";

// JavaScript sắp xếp và lọc
echo <<<'HTML'
<script>

document.addEventListener('DOMContentLoaded', function () {
    const table = document.getElementById('departmentassets-table');

    if (!table) {
        return;
    }

    const tbody = table.querySelector('tbody');

    const headers = Array.from(
        table.querySelectorAll('thead tr:first-child th')
    );

    const countElement = document.getElementById(
        'departmentassets-count'
    );

    const rows = Array.from(
        tbody.querySelectorAll('tr[data-asset-row="1"]')
    );

    // Chuẩn hóa chữ để so sánh tiếng Việt
    function normalizeText(value) {
        return value
            .trim()
            .toLocaleLowerCase('vi-VN');
    }

    // Tạo dropdown từ các giá trị thực tế trong bảng
    function initializeDropdownFilters() {
        const filterInputs = Array.from(
            table.querySelectorAll('[data-filter-mode="select"]')
        );

        filterInputs.forEach(function (input) {
            const index = Number(input.dataset.filterIndex);

            const values = new Map();

            rows.forEach(function (row) {
                const cell = row.cells[index];

                if (!cell) {
                    return;
                }

                const value = cell.textContent.trim();

                if (value !== '') {
                    const key = normalizeText(value);

                    if (!values.has(key)) {
                        values.set(key, value);
                    }
                }
            });

            const select = document.createElement('select');

            select.className = input.className;
            select.dataset.filterIndex = input.dataset.filterIndex;
            select.dataset.filterMode = 'select';
            select.setAttribute(
                'aria-label',
                input.getAttribute('aria-label') || 'Lọc'
            );

            // Lựa chọn mặc định
            const allOption = document.createElement('option');
            allOption.value = '';
            allOption.textContent = 'Tất cả';

            select.appendChild(allOption);

            // Sắp xếp các giá trị theo tiếng Việt
            const sortedValues = Array.from(values.values()).sort(
                function (a, b) {
                    return a.localeCompare(b, 'vi', {
                        sensitivity: 'base',
                        numeric: true
                    });
                }
            );

            sortedValues.forEach(function (value) {
                const option = document.createElement('option');

                option.value = value;
                option.textContent = value;

                select.appendChild(option);
            });

            // Thay ô nhập chữ bằng dropdown
            input.replaceWith(select);
        });
    }

    // Khởi tạo dropdown trước khi lấy danh sách bộ lọc
    initializeDropdownFilters();

    const filters = Array.from(
        table.querySelectorAll('[data-filter-index]')
    );

    // Lọc dữ liệu theo tất cả các điều kiện
    function applyFilters() {
        let visibleCount = 0;

        rows.forEach(function (row) {
            let matches = true;

            filters.forEach(function (filter) {
                if (!matches) {
                    return;
                }

                const index = Number(filter.dataset.filterIndex);
                const cell = row.cells[index];

                if (!cell) {
                    return;
                }

                const keyword = filter.value.trim();

                // Không có điều kiện lọc
                if (keyword === '') {
                    return;
                }

                const cellText = cell.textContent.trim();

                if (filter.dataset.filterMode === 'select') {
                    // Dropdown: so khớp chính xác
                    if (
                        normalizeText(cellText) !==
                        normalizeText(keyword)
                    ) {
                        matches = false;
                    }
                } else {
                    // Ô nhập chữ: tìm kiếm một phần nội dung
                    if (
                        !normalizeText(cellText).includes(
                            normalizeText(keyword)
                        )
                    ) {
                        matches = false;
                    }
                }
            });

            row.hidden = !matches;

            if (matches) {
                visibleCount++;
            }
        });

        if (countElement) {
            countElement.textContent =
                'Đang hiển thị ' + visibleCount + ' / ' +
                rows.length + ' bản ghi';
        }

        // Hiển thị thông báo khi không có kết quả
        let noResultsRow = tbody.querySelector(
            'tr[data-no-results="1"]'
        );

        if (visibleCount === 0 && rows.length > 0) {
            if (!noResultsRow) {
                noResultsRow = document.createElement('tr');
                noResultsRow.dataset.noResults = '1';

                const cell = document.createElement('td');
                cell.colSpan = headers.length;
                cell.textContent =
                    'Không tìm thấy tài sản phù hợp.';

                noResultsRow.appendChild(cell);
                tbody.appendChild(noResultsRow);
            }
        } else if (noResultsRow) {
            noResultsRow.remove();
        }
    }

    // Gắn sự kiện lọc
    filters.forEach(function (filter) {
        if (filter.tagName === 'SELECT') {
            filter.addEventListener('change', applyFilters);
        } else {
            filter.addEventListener('input', applyFilters);
        }
    });

    // Gắn sự kiện sắp xếp
    headers.forEach(function (header) {
        header.addEventListener('click', function () {
            const index = Number(header.dataset.sortIndex);

            const direction =
                header.dataset.sortDirection === 'asc'
                    ? 'desc'
                    : 'asc';

            headers.forEach(function (item) {
                item.dataset.sortDirection = '';

                const indicator = item.querySelector(
                    '.sort-indicator'
                );

                if (indicator) {
                    indicator.textContent = '↕';
                }
            });

            header.dataset.sortDirection = direction;

            const indicator = header.querySelector(
                '.sort-indicator'
            );

            if (indicator) {
                indicator.textContent =
                    direction === 'asc' ? '↑' : '↓';
            }

            rows.sort(function (a, b) {
                const aText = a.cells[index].textContent.trim();
                const bText = b.cells[index].textContent.trim();

                const result = aText.localeCompare(
                    bText,
                    'vi',
                    {
                        numeric: true,
                        sensitivity: 'base'
                    }
                );

                return direction === 'asc' ? result : -result;
            });

            rows.forEach(function (row) {
                tbody.appendChild(row);
            });

            applyFilters();
        });
    });

    // Cập nhật trạng thái ban đầu
    applyFilters();
});
</script>
HTML;

echo "<br/><br/><br/><br/>";

Html::footer();
