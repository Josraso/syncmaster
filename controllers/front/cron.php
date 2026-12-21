<?php
/**
 * Cron por URL (PrestaShop 8.1/9 bloquea los .php sueltos dentro de modules/):
 *   index.php?fc=module&module=syncmaster&controller=cron&token=XXXX
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/../../classes/SyncMasterLoader.php';

class SyncmasterCronModuleFrontController extends ModuleFrontController
{
    public $ssl = false;

    public function init()
    {
        if (version_compare(_PS_VERSION_, '1.7.0', '>=')) {
            $this->ajax = true;
        }
        parent::init();
    }

    /** El cron funciona aunque la tienda esté en mantenimiento o el país esté restringido */
    protected function displayMaintenancePage()
    {
    }

    protected function displayRestrictedCountryPage()
    {
    }

    public function initContent()
    {
        $this->runCron();
    }

    public function display()
    {
        $this->runCron();
    }

    private function runCron()
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');
        if (!hash_equals(SyncMasterCron::token(), (string)Tools::getValue('token'))) {
            http_response_code(403);
            die('Token no válido.');
        }
        die(SyncMasterCron::run());
    }
}
