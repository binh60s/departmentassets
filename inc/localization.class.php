<?php
/**
 * Resolve an asset itemtype to the display name supplied by GLPI or Generic Objects.
 *
 * getTypeName() uses GLPI's active language for the current session, so the same
 * itemtype can be displayed in Vietnamese, English, or another configured language.
 * Keep the technical itemtype unchanged for database keys and relationships.
 */
function plugin_departmentassets_localized_itemtype_name($itemtype)
{
    static $cache = [];

    $itemtype = trim((string) $itemtype);
    if ($itemtype === '') {
        return '';
    }
    if (array_key_exists($itemtype, $cache)) {
        return $cache[$itemtype];
    }

    $item = getItemForItemtype($itemtype);
    if ($item && method_exists($item, 'getTypeName')) {
        $label = trim((string) $item->getTypeName(1));
        if ($label !== '' && $label !== $itemtype) {
            $cache[$itemtype] = $label;
            return $label;
        }
    }

    // Generic Objects legacy locale fallback. Its locale file is selected from
    // the language already chosen by the logged-in GLPI user.
    if (strpos($itemtype, 'PluginGenericobject') === 0) {
        global $LANG, $CFG_GLPI;
        $language = (string) ($_SESSION['glpilanguage'] ?? ($CFG_GLPI['language'] ?? ''));
        $language = preg_replace('/[^A-Za-z0-9_]/', '', $language);
        $identifier = '';
        if ($itemtype === 'PluginGenericobjectCcdcbanghe') {
            $identifier = 'ccdcbanghe';
        }
        if ($identifier !== '' && $language !== '') {
            $localeFile = GLPI_ROOT . '/files/_plugins/genericobject/locales/'
                . $identifier . '/' . $identifier . '.' . $language . '.php';
            if (is_file($localeFile) && !isset($LANG['genericobject'][$itemtype][0])) {
                include_once $localeFile;
            }
            $label = trim((string) ($LANG['genericobject'][$itemtype][0] ?? ''));
            if ($label !== '') {
                $cache[$itemtype] = $label;
                return $label;
            }
        }
    }

    $cache[$itemtype] = $itemtype;
    return $itemtype;
}
