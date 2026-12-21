<?php
/**
 * SyncMaster — cron (nombre antiguo, hace lo mismo que retry_queue.php) (Plesk > Tareas programadas > Ejecutar un comando):
 *   php /ruta/a/la/tienda/modules/syncmaster/cron/retry_queue.php
 *
 * Por URL usa el del panel del módulo (index.php?fc=module&module=syncmaster&controller=cron&token=…):
 * PrestaShop 8.1/9 bloquea los .php sueltos dentro de modules/.
 *
 * @author    josra
 */

$psRoot = realpath(dirname(__FILE__) . '/../../../');
if (!$psRoot || !file_exists($psRoot . '/config/config.inc.php')) {
    die('No se encuentra la instalación de PrestaShop.' . PHP_EOL);
}
require_once $psRoot . '/config/config.inc.php';
require_once _PS_MODULE_DIR_ . 'syncmaster/classes/SyncMasterLoader.php';

// Desactivado (a mano o por falta de licencia) no debe hacer nada: PrestaShop no para los .php sueltos
if (!Module::isEnabled('syncmaster')) {
    if (php_sapi_name() !== 'cli') {
        header('HTTP/1.1 503 Service Unavailable');
    }
    die('SyncMaster está desactivado en esta tienda: no se procesa la cola.' . PHP_EOL);
}

if (php_sapi_name() !== 'cli') {
    // Versiones antiguas que aún permiten la URL directa: se exige el token
    if (!hash_equals(SyncMasterCron::token(), (string)Tools::getValue('token'))) {
        header('HTTP/1.1 403 Forbidden');
        die('Token no válido.');
    }
    header('Content-Type: text/plain; charset=utf-8');
}

echo SyncMasterCron::run() . PHP_EOL;
