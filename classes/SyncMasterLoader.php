<?php
/**
 * Carga de las clases del módulo (los controladores y el cron pueden ejecutarse antes que el módulo)
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

foreach (['SyncMasterSchema', 'SyncMasterVersionCompat', 'SyncMasterHelpers', 'SyncMasterSerializer', 'SyncMasterApi',
    'SyncMasterQueue', 'SyncMasterImporter', 'SyncMasterInitialJob', 'SyncMasterCron'] as $_smCls) {
    $_smFile = dirname(__FILE__) . '/' . $_smCls . '.php';
    $_smCheck = $_smCls === 'SyncMasterHelpers' ? 'SyncMasterFieldConfig' : $_smCls;
    if (!class_exists($_smCheck, false) && file_exists($_smFile)) {
        require_once $_smFile;
    }
}
unset($_smCls, $_smFile, $_smCheck);
