<?php

/**
 * Xuất workbook Excel XML 2003 (SpreadsheetML), không phụ thuộc thư viện ngoài.
 *
 * Mỗi worksheet có cấu trúc:
 * [
 *   'name' => 'Tên sheet',
 *   'widths' => [120, 180, ...],
 *   'rows' => [
 *     ['style' => 'title|meta|header|body|alt', 'cells' => [
 *       'Nội dung',
 *       ['value' => 'Nội dung', 'style' => 'label|title|header|body|alt|number']
 *     ]]
 *   ]
 * ]
 */
class PluginDepartmentassetsSpreadsheetML
{
    private static function xml($value)
    {
        $value = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function cell($cell, $rowStyle, $mergeAcross = 0)
    {
        if (is_array($cell)) {
            $value = $cell['value'] ?? '';
            $style = $cell['style'] ?? $rowStyle;
            $type = $cell['type'] ?? 'String';
            $formula = isset($cell['formula']) ? (string) $cell['formula'] : '';
        } else {
            $value = $cell;
            $style = $rowStyle;
            $type = 'String';
            $formula = '';
        }

        $allowedStyles = ['title', 'meta', 'label', 'header', 'body', 'alt', 'number'];
        if (!in_array($style, $allowedStyles, true)) {
            $style = 'body';
        }
        if ($type !== 'Number') {
            $type = 'String';
        }

        return '<Cell' . ($mergeAcross > 0 ? ' ss:MergeAcross="' . (int) $mergeAcross . '"' : '')
            . ($formula !== '' ? ' ss:Formula="' . self::xml($formula) . '"' : '')
            . ' ss:StyleID="' . $style . '"><Data ss:Type="' . $type . '">'
            . self::xml($value) . '</Data></Cell>';
    }

    public static function output($filename, array $sheets)
    {
        if (headers_sent()) {
            throw new RuntimeException('Không thể xuất Excel vì HTTP headers đã được gửi.');
        }

        $filename = preg_replace('/[^A-Za-z0-9_.-]/', '-', (string) $filename);
        header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: private, max-age=0');
        header('Pragma: public');

        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        echo '<?mso-application progid="Excel.Sheet"?>' . "\n";
        echo '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" '
            . 'xmlns:o="urn:schemas-microsoft-com:office:office" '
            . 'xmlns:x="urn:schemas-microsoft-com:office:excel" '
            . 'xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet" '
            . 'xmlns:html="http://www.w3.org/TR/REC-html40">' . "\n";
        echo '<Styles>'
            . '<Style ss:ID="Default" ss:Name="Normal"><Alignment ss:Vertical="Center"/>'
            . '<Font ss:FontName="Arial" ss:Size="10"/>'
            . '<Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#D9E2F3"/>'
            . '<Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#D9E2F3"/>'
            . '<Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#D9E2F3"/>'
            . '<Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#D9E2F3"/></Borders></Style>'
            . '<Style ss:ID="title" ss:Parent="Default"><Alignment ss:Vertical="Center" ss:WrapText="1"/>'
            . '<Font ss:FontName="Arial" ss:Size="15" ss:Bold="1" ss:Color="#FFFFFF"/>'
            . '<Interior ss:Color="#1F4E78" ss:Pattern="Solid"/></Style>'
            . '<Style ss:ID="meta" ss:Parent="Default"><Alignment ss:Vertical="Center" ss:WrapText="1"/>'
            . '<Font ss:FontName="Arial" ss:Size="10" ss:Bold="1" ss:Color="#1F1F1F"/>'
            . '<Interior ss:Color="#D9EAF7" ss:Pattern="Solid"/>'
            . '<Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#B4C7E7"/>'
            . '<Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#B4C7E7"/>'
            . '<Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#B4C7E7"/>'
            . '<Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#B4C7E7"/></Borders></Style>'
            . '<Style ss:ID="label" ss:Parent="Default"><Alignment ss:Vertical="Center" ss:WrapText="1"/>'
            . '<Font ss:FontName="Arial" ss:Size="10" ss:Bold="1"/>'
            . '<Interior ss:Color="#EAF2F8" ss:Pattern="Solid"/></Style>'
            . '<Style ss:ID="header" ss:Parent="Default"><Alignment ss:Horizontal="Center" ss:Vertical="Center" ss:WrapText="1"/>'
            . '<Font ss:FontName="Arial" ss:Size="10" ss:Bold="1" ss:Color="#FFFFFF"/>'
            . '<Interior ss:Color="#4472C4" ss:Pattern="Solid"/>'
            . '<Borders><Border ss:Position="Bottom" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#2F5597"/>'
            . '<Border ss:Position="Left" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#2F5597"/>'
            . '<Border ss:Position="Right" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#2F5597"/>'
            . '<Border ss:Position="Top" ss:LineStyle="Continuous" ss:Weight="1" ss:Color="#2F5597"/></Borders></Style>'
            . '<Style ss:ID="body" ss:Parent="Default"><Alignment ss:Vertical="Top" ss:WrapText="1"/></Style>'
            . '<Style ss:ID="alt" ss:Parent="Default"><Alignment ss:Vertical="Top" ss:WrapText="1"/>'
            . '<Interior ss:Color="#F3F6FA" ss:Pattern="Solid"/></Style>'
            . '<Style ss:ID="number" ss:Parent="Default"><Alignment ss:Horizontal="Right" ss:Vertical="Center"/>'
            . '<NumberFormat ss:Format="0"/>'
            . '</Style>'
            . '</Styles>' . "\n";

        foreach ($sheets as $sheetIndex => $sheet) {
            $name = isset($sheet['name']) ? $sheet['name'] : 'Sheet ' . ($sheetIndex + 1);
            $name = preg_replace('/[\\[\\]:*?\\/\\\\]/u', ' ', (string) $name);
            $name = function_exists('mb_substr') ? mb_substr($name, 0, 31, 'UTF-8') : substr($name, 0, 31);
            $rows = isset($sheet['rows']) && is_array($sheet['rows']) ? $sheet['rows'] : [];
            $maxColumns = 1;
            foreach ($rows as $row) {
                $cells = isset($row['cells']) && is_array($row['cells']) ? $row['cells'] : [];
                $maxColumns = max($maxColumns, count($cells));
            }

            echo '<Worksheet ss:Name="' . self::xml($name) . '"><Table ss:ExpandedColumnCount="'
                . $maxColumns . '" ss:ExpandedRowCount="' . count($rows) . '" x:FullColumns="1" x:FullRows="1">';
            $widths = isset($sheet['widths']) && is_array($sheet['widths']) ? $sheet['widths'] : [];
            for ($column = 0; $column < $maxColumns; $column++) {
                $width = isset($widths[$column]) ? max(40, min(500, (int) $widths[$column])) : 130;
                echo '<Column ss:AutoFitWidth="0" ss:Width="' . $width . '"/>';
            }

            foreach ($rows as $row) {
                $rowStyle = isset($row['style']) ? $row['style'] : 'body';
                if (!in_array($rowStyle, ['title', 'meta', 'label', 'header', 'body', 'alt', 'number'], true)) {
                    $rowStyle = 'body';
                }
                $height = isset($row['height']) ? max(18, (int) $row['height']) : null;
                echo '<Row' . ($height ? ' ss:Height="' . $height . '"' : '') . '>';
                $rowCells = $row['cells'] ?? [];
                $cellCount = count($rowCells);
                foreach ($rowCells as $cellIndex => $cell) {
                    $mergeAcross = ($rowStyle === 'title' && $cellIndex === 0 && $cellCount === 1)
                        ? max(0, $maxColumns - 1) : 0;
                    echo self::cell($cell, $rowStyle, $mergeAcross);
                }
                echo '</Row>';
            }

            echo '</Table><WorksheetOptions xmlns="urn:schemas-microsoft-com:office:excel">'
                . '<PageSetup><Layout x:Orientation="Landscape"/>'
                . '<PageMargins x:Bottom="0.5" x:Left="0.3" x:Right="0.3" x:Top="0.5"/></PageSetup>'
                . '<FitToPage/><Print><ValidPrinterInfo/><PaperSizeIndex>9</PaperSizeIndex>'
                . '<HorizontalResolution>600</HorizontalResolution><VerticalResolution>600</VerticalResolution></Print>'
                . '<Selected/><Panes><Pane><Number>3</Number><ActiveRow>1</ActiveRow><ActiveCol>0</ActiveCol></Pane></Panes>'
                . '<ProtectObjects>False</ProtectObjects><ProtectScenarios>False</ProtectScenarios>'
                . '</WorksheetOptions></Worksheet>' . "\n";
        }

        echo '</Workbook>';
        exit;
    }
}
