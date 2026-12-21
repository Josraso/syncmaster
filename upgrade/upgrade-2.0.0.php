<?php
/**
 * SyncMaster Pro 1.x → 2.0.0
 *  - Tablas nuevas/columnas (lang_map JSON, tax_map, price_mode, protección por campo…)
 *  - Papel «ambos» → maestra
 *  - lang_map antiguo «iso_maestra:iso_local,…» → JSON {id_lang_local: iso_maestra}
 *  - Quita las pestañas laterales antiguas, registra solo los hooks del papel y borra ficheros viejos
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_0_0($module)
{
    require_once dirname(__FILE__) . '/../classes/SyncMasterLoader.php';

    SyncMasterSchema::create();
    SyncMasterSchema::upgrade();

    $role = (string)Configuration::get('SYNCMASTER_ROLE');
    if ($role === 'both') {
        Configuration::updateValue('SYNCMASTER_ROLE', 'master');
    }

    // lang_map antiguo → JSON
    $localByIso = [];
    foreach (Language::getLanguages(false) as $l) {
        $localByIso[$l['iso_code']] = (int)$l['id_lang'];
    }
    $rows = Db::getInstance()->executeS('SELECT id_connection, lang_map FROM `' . _DB_PREFIX_ . 'sync_connections`') ?: [];
    foreach ($rows as $r) {
        $raw = trim((string)$r['lang_map']);
        if ($raw === '' || $raw[0] === '{') {
            continue;
        }
        $map = [];
        foreach (explode(',', $raw) as $pair) {
            $parts = array_map('trim', explode(':', $pair));
            if (count($parts) === 2 && $parts[0] !== '' && isset($localByIso[$parts[1]])) {
                $map[(string)$localByIso[$parts[1]]] = $parts[0];
            }
        }
        Db::getInstance()->update('sync_connections', ['lang_map' => pSQL($map ? json_encode($map) : '')], 'id_connection = ' . (int)$r['id_connection']);
    }

    // Campos nuevos para cada conexión
    foreach ($rows as $r) {
        SyncMasterFieldConfig::ensureFields((int)$r['id_connection']);
    }

    SyncMasterCron::token();
    if (!Configuration::get('SYNCMASTER_LOG_RETENTION')) {
        Configuration::updateValue('SYNCMASTER_LOG_RETENTION', 30);
    }

    SyncMaster::removeLegacyTabs();
    $module->syncHooks();

    // Ficheros de la 1.x que ya no se usan (si quedaran, PS 9 cargaría controladores antiguos)
    $dir = dirname(__FILE__) . '/../';
    $old = [
        'controllers/admin/AdminSyncBaseController.php',
        'controllers/admin/AdminSyncConnectionsController.php',
        'controllers/admin/AdminSyncDashboardController.php',
        'controllers/admin/AdminSyncFieldsController.php',
        'controllers/admin/AdminSyncInitialSyncController.php',
        'controllers/admin/AdminSyncLogsController.php',
        'controllers/admin/index.php',
        'views/css/syncmaster-admin.css',
        'views/css/index.php',
        'views/templates/admin/connection_form.tpl',
        'views/templates/admin/connections_list.tpl',
        'views/templates/admin/fields_config.tpl',
        'views/templates/admin/initial_sync.tpl',
        'translations/es.php',
    ];
    foreach ($old as $f) {
        if (is_file($dir . $f)) {
            @unlink($dir . $f);
        }
    }
    foreach (['controllers/admin', 'views/css'] as $d) {
        if (is_dir($dir . $d) && count(glob($dir . $d . '/*')) === 0) {
            @rmdir($dir . $d);
        }
    }

    // Plantillas compiladas antiguas
    if (method_exists('Tools', 'clearSmartyCache')) {
        Tools::clearSmartyCache();
    }

    return true;
}
