<?php
/**
 * SyncMasterSchema
 * Tablas del módulo y migraciones automáticas (se ejecutan al abrir la configuración y en cada cron,
 * así una actualización subida por FTP sin reinstalar se repara sola).
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SyncMasterSchema
{
    public static function tables()
    {
        return ['sync_connections', 'sync_field_config', 'sync_queue', 'sync_log', 'sync_id_map', 'sync_initial_job', 'sync_initial_batch'];
    }

    public static function create()
    {
        $e = _MYSQL_ENGINE_;
        $p = _DB_PREFIX_;
        $charset = 'DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        $queries = [
            "CREATE TABLE IF NOT EXISTS `{$p}sync_connections` (
                `id_connection` INT(11) NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(128) NOT NULL,
                `remote_url` VARCHAR(512) NOT NULL,
                `api_key` VARCHAR(64) NOT NULL,
                `api_secret` VARCHAR(128) NOT NULL,
                `id_mode` ENUM('shared','free') NOT NULL DEFAULT 'free',
                `active` TINYINT(1) NOT NULL DEFAULT 1,
                `sync_stock` TINYINT(1) NOT NULL DEFAULT 1,
                `sync_prices` TINYINT(1) NOT NULL DEFAULT 1,
                `sync_images` TINYINT(1) NOT NULL DEFAULT 1,
                `delete_on_slave` TINYINT(1) NOT NULL DEFAULT 1,
                `category_filter` TEXT DEFAULT NULL,
                `lang_filter` VARCHAR(255) DEFAULT NULL,
                `lang_map` TEXT DEFAULT NULL,
                `tax_map` TEXT DEFAULT NULL,
                `price_mode` VARCHAR(8) NOT NULL DEFAULT 'excl',
                `batch_size` SMALLINT(5) NOT NULL DEFAULT 50,
                `batch_delay` SMALLINT(5) NOT NULL DEFAULT 1,
                `timeout` SMALLINT(5) NOT NULL DEFAULT 30,
                `last_sync` DATETIME DEFAULT NULL,
                `last_error` TEXT DEFAULT NULL,
                `date_add` DATETIME NOT NULL,
                `date_upd` DATETIME NOT NULL,
                PRIMARY KEY (`id_connection`)
            ) ENGINE={$e} {$charset}",

            "CREATE TABLE IF NOT EXISTS `{$p}sync_field_config` (
                `id_config` INT(11) NOT NULL AUTO_INCREMENT,
                `id_connection` INT(11) NOT NULL,
                `field_group` VARCHAR(64) NOT NULL,
                `field_name` VARCHAR(64) NOT NULL,
                `sync_enabled` TINYINT(1) NOT NULL DEFAULT 1,
                `overwrite_policy` ENUM('always','if_untouched','never') NOT NULL DEFAULT 'always',
                `price_rule` ENUM('none','percent_inc','percent_dec','fixed_inc','fixed_dec') NOT NULL DEFAULT 'none',
                `price_value` DECIMAL(10,4) NOT NULL DEFAULT 0.0000,
                PRIMARY KEY (`id_config`),
                UNIQUE KEY `uq_connection_field` (`id_connection`, `field_name`),
                KEY `idx_connection` (`id_connection`)
            ) ENGINE={$e} {$charset}",

            "CREATE TABLE IF NOT EXISTS `{$p}sync_queue` (
                `id_queue` INT(11) NOT NULL AUTO_INCREMENT,
                `id_connection` INT(11) NOT NULL,
                `entity_type` VARCHAR(32) NOT NULL,
                `entity_id` INT(11) NOT NULL,
                `id_product_attribute` INT(11) NOT NULL DEFAULT 0,
                `action` ENUM('create','update','delete') NOT NULL,
                `payload` LONGTEXT NOT NULL,
                `status` ENUM('pending','processing','done','failed') NOT NULL DEFAULT 'pending',
                `attempts` TINYINT(3) NOT NULL DEFAULT 0,
                `next_retry` DATETIME DEFAULT NULL,
                `locked_at` DATETIME DEFAULT NULL,
                `error_msg` TEXT DEFAULT NULL,
                `date_add` DATETIME NOT NULL,
                `date_done` DATETIME DEFAULT NULL,
                PRIMARY KEY (`id_queue`),
                KEY `idx_status_retry` (`status`, `next_retry`),
                KEY `idx_connection` (`id_connection`),
                KEY `idx_stock_dedup` (`id_connection`, `entity_type`, `entity_id`, `id_product_attribute`, `status`)
            ) ENGINE={$e} {$charset}",

            "CREATE TABLE IF NOT EXISTS `{$p}sync_log` (
                `id_log` INT(11) NOT NULL AUTO_INCREMENT,
                `id_connection` INT(11) NOT NULL,
                `entity_type` VARCHAR(32) NOT NULL,
                `entity_id` INT(11) DEFAULT NULL,
                `action` VARCHAR(32) NOT NULL,
                `status` ENUM('success','warning','error') NOT NULL,
                `message` TEXT DEFAULT NULL,
                `duration_ms` INT(11) DEFAULT NULL,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_log`),
                KEY `idx_connection_date` (`id_connection`, `date_add`),
                KEY `idx_status` (`status`)
            ) ENGINE={$e} {$charset}",

            "CREATE TABLE IF NOT EXISTS `{$p}sync_id_map` (
                `id_map` INT(11) NOT NULL AUTO_INCREMENT,
                `id_connection` INT(11) NOT NULL,
                `entity_type` VARCHAR(32) NOT NULL,
                `master_id` INT(11) NOT NULL,
                `local_id` INT(11) NOT NULL,
                `field_hashes` MEDIUMTEXT DEFAULT NULL,
                `protected_fields` TEXT DEFAULT NULL,
                `last_sync` DATETIME DEFAULT NULL,
                PRIMARY KEY (`id_map`),
                UNIQUE KEY `uq_map` (`id_connection`, `entity_type`, `master_id`),
                KEY `idx_local` (`id_connection`, `entity_type`, `local_id`)
            ) ENGINE={$e} {$charset}",

            "CREATE TABLE IF NOT EXISTS `{$p}sync_initial_job` (
                `id_job` INT(11) NOT NULL AUTO_INCREMENT,
                `id_connection` INT(11) NOT NULL,
                `status` ENUM('pending','running','paused','done','failed') NOT NULL DEFAULT 'pending',
                `phase` ENUM('categories','manufacturers','attributes','features','products','images','verification') NOT NULL DEFAULT 'categories',
                `total_items` INT(11) NOT NULL DEFAULT 0,
                `total_batches` INT(11) NOT NULL DEFAULT 0,
                `current_batch` INT(11) NOT NULL DEFAULT 0,
                `processed_items` INT(11) NOT NULL DEFAULT 0,
                `failed_items` INT(11) NOT NULL DEFAULT 0,
                `batch_size` SMALLINT(5) NOT NULL DEFAULT 50,
                `skip_images` TINYINT(1) NOT NULL DEFAULT 0,
                `progress_pct` TINYINT(3) NOT NULL DEFAULT 0,
                `locked_until` DATETIME DEFAULT NULL,
                `started_at` DATETIME DEFAULT NULL,
                `last_activity` DATETIME DEFAULT NULL,
                `completed_at` DATETIME DEFAULT NULL,
                `error_log` TEXT DEFAULT NULL,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_job`),
                KEY `idx_connection_status` (`id_connection`, `status`)
            ) ENGINE={$e} {$charset}",

            "CREATE TABLE IF NOT EXISTS `{$p}sync_initial_batch` (
                `id_batch` INT(11) NOT NULL AUTO_INCREMENT,
                `id_job` INT(11) NOT NULL,
                `batch_number` INT(11) NOT NULL,
                `phase` VARCHAR(32) NOT NULL,
                `offset` INT(11) NOT NULL DEFAULT 0,
                `limit_size` INT(11) NOT NULL DEFAULT 50,
                `items_sent` INT(11) NOT NULL DEFAULT 0,
                `items_ok` INT(11) NOT NULL DEFAULT 0,
                `items_failed` INT(11) NOT NULL DEFAULT 0,
                `status` ENUM('pending','done','failed') NOT NULL DEFAULT 'pending',
                `duration_ms` INT(11) DEFAULT NULL,
                `error_msg` TEXT DEFAULT NULL,
                `date_add` DATETIME NOT NULL,
                PRIMARY KEY (`id_batch`),
                KEY `idx_job_batch` (`id_job`, `batch_number`)
            ) ENGINE={$e} {$charset}",
        ];

        foreach ($queries as $query) {
            if (!Db::getInstance()->execute($query)) {
                return false;
            }
        }
        return true;
    }

    public static function drop()
    {
        foreach (self::tables() as $t) {
            Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . $t . '`');
        }
    }

    /** Columnas que faltan en instalaciones anteriores (una sola vez por petición) */
    public static function upgrade()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        self::create();

        $p = _DB_PREFIX_;
        $add = [
            'sync_connections' => [
                'delete_on_slave' => "ADD COLUMN `delete_on_slave` TINYINT(1) NOT NULL DEFAULT 1",
                'category_filter' => "ADD COLUMN `category_filter` TEXT DEFAULT NULL",
                'lang_filter'     => "ADD COLUMN `lang_filter` VARCHAR(255) DEFAULT NULL",
                'lang_map'        => "ADD COLUMN `lang_map` TEXT DEFAULT NULL",
                'tax_map'         => "ADD COLUMN `tax_map` TEXT DEFAULT NULL",
                'price_mode'      => "ADD COLUMN `price_mode` VARCHAR(8) NOT NULL DEFAULT 'excl'",
            ],
            'sync_queue' => [
                'id_product_attribute' => "ADD COLUMN `id_product_attribute` INT(11) NOT NULL DEFAULT 0 AFTER `entity_id`",
                'locked_at'            => "ADD COLUMN `locked_at` DATETIME DEFAULT NULL",
            ],
            'sync_id_map' => [
                'protected_fields' => "ADD COLUMN `protected_fields` TEXT DEFAULT NULL",
            ],
            'sync_initial_job' => [
                'skip_images'  => "ADD COLUMN `skip_images` TINYINT(1) NOT NULL DEFAULT 0",
                'locked_until' => "ADD COLUMN `locked_until` DATETIME DEFAULT NULL",
            ],
        ];
        foreach ($add as $table => $columns) {
            $existing = self::columns($p . $table);
            foreach ($columns as $col => $sql) {
                if (!in_array($col, $existing)) {
                    Db::getInstance()->execute("ALTER TABLE `{$p}{$table}` " . $sql);
                }
            }
        }

        // lang_map era VARCHAR(500) y field_hashes TEXT: se amplían
        $types = self::columnTypes($p . 'sync_connections');
        if (isset($types['lang_map']) && strpos($types['lang_map'], 'varchar') === 0) {
            Db::getInstance()->execute("ALTER TABLE `{$p}sync_connections` MODIFY `lang_map` TEXT DEFAULT NULL");
        }
        $types = self::columnTypes($p . 'sync_id_map');
        if (isset($types['field_hashes']) && $types['field_hashes'] === 'text') {
            Db::getInstance()->execute("ALTER TABLE `{$p}sync_id_map` MODIFY `field_hashes` MEDIUMTEXT DEFAULT NULL");
        }
        $idx = Db::getInstance()->executeS("SHOW INDEX FROM `{$p}sync_queue` WHERE Key_name = 'idx_stock_dedup'");
        if (!$idx) {
            Db::getInstance()->execute("ALTER TABLE `{$p}sync_queue` ADD KEY `idx_stock_dedup` (`id_connection`, `entity_type`, `entity_id`, `id_product_attribute`, `status`)");
        }
    }

    public static function columns($table)
    {
        $rows = Db::getInstance()->executeS(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . pSQL($table) . "'"
        ) ?: [];
        return array_map('strtolower', array_column($rows, 'COLUMN_NAME'));
    }

    private static function columnTypes($table)
    {
        $rows = Db::getInstance()->executeS(
            "SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . pSQL($table) . "'"
        ) ?: [];
        $out = [];
        foreach ($rows as $r) {
            $out[strtolower($r['COLUMN_NAME'])] = strtolower($r['DATA_TYPE']);
        }
        return $out;
    }
}
