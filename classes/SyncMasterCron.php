<?php
/**
 * SyncMasterCron
 * Tarea programada común (controlador de cron del módulo y script de línea de comandos).
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SyncMasterCron
{
    /** @return string resumen de una línea */
    public static function run()
    {
        @set_time_limit(300);
        SyncMasterSchema::upgrade();

        $role = Configuration::get('SYNCMASTER_ROLE');
        $out  = date('d/m/Y H:i:s') . ' | ';

        if ($role !== 'master') {
            // En la hija solo hay mantenimiento de registros
            SyncMasterLogger::cleanup((int)Configuration::get('SYNCMASTER_LOG_RETENTION') ?: 30);
            return $out . 'Tienda hija: no hay nada que enviar.';
        }

        $stats = SyncMasterQueue::processQueue(100);
        SyncMasterQueue::cleanup(7);
        SyncMasterLogger::cleanup((int)Configuration::get('SYNCMASTER_LOG_RETENTION') ?: 30);

        $batches = 0;
        $errors  = 0;
        $start   = time();
        $jobs = Db::getInstance()->executeS(
            'SELECT id_job FROM `' . _DB_PREFIX_ . 'sync_initial_job` WHERE status = \'running\' ORDER BY last_activity ASC'
        ) ?: [];
        foreach ($jobs as $job) {
            while (time() - $start < 50) {
                try {
                    $r = SyncMasterInitialJob::processNextBatch((int)$job['id_job']);
                } catch (Exception $e) {
                    $errors++;
                    break;
                }
                $batches++;
                if (!empty($r['error'])) {
                    $errors++;
                }
                if (!empty($r['done']) || !empty($r['paused']) || !empty($r['retry']) || !empty($r['busy'])) {
                    break;
                }
            }
            if (time() - $start >= 50) {
                break;
            }
        }

        return $out . 'Cola: enviados ' . $stats['processed'] . ', fallidos ' . $stats['failed'] . ', omitidos ' . $stats['skipped']
            . ' | Carga inicial: ' . $batches . ' lotes' . ($errors ? ', ' . $errors . ' con error' : '');
    }

    public static function token()
    {
        $token = Configuration::get('SYNCMASTER_CRON_TOKEN');
        if (!$token) {
            $token = Tools::substr(md5(_COOKIE_KEY_ . 'syncmaster_cron'), 0, 24);
            Configuration::updateValue('SYNCMASTER_CRON_TOKEN', $token);
        }
        return $token;
    }
}
