<?php

/**
 * Filename-pattern configuration for ISO asset forms.
 *
 * The table is intentionally independent from GLPI Documents: it only stores
 * the filename rules used by form upload handlers.
 */
class PluginDepartmentassetsIsoFilePattern
{
    const TABLE = 'glpi_plugin_departmentassets_iso_filepatterns';

    public static function installSchema()
    {
        global $DB;

        $sql = "CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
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
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        return (bool) $DB->queryOrDie($sql, 'Install ISO filename-pattern schema');
    }
}
