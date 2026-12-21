<?php
/**
 * SyncMaster Pro 2.1.0
 *  - Actualizaciones desde el servidor de josra: registra los hooks del actualizador
 *    (actionAdminControllerSetMedia y, en 8.1+, actionListModules).
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_2_1_0($module)
{
    if (method_exists($module, 'syncHooks')) {
        $module->syncHooks();
    }

    return $module->getUpdater()->registerHooks();
}
