<?php
/**
 * API entre tiendas: index.php?fc=module&module=syncmaster&controller=api&action=X
 *
 * En la HIJA:    ping, status, handshake, receive, batch
 * En la MAESTRA: ping, info, trigger_resync, request_resend
 *
 * Todas (menos ping) van firmadas con HMAC-SHA256 y ventana anti-repetición de 5 minutos.
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/../../classes/SyncMasterLoader.php';

class SyncmasterApiModuleFrontController extends ModuleFrontController
{
    public $ssl = false;

    public function init()
    {
        if (version_compare(_PS_VERSION_, '1.7.0', '>=')) {
            $this->ajax = true;
        }
        parent::init();
    }

    /** Debe responder aunque la tienda esté en mantenimiento (tiendas de desarrollo) o el país restringido */
    protected function displayMaintenancePage()
    {
    }

    protected function displayRestrictedCountryPage()
    {
    }

    public function initContent()
    {
        $this->handleRequest();
    }

    public function display()
    {
        $this->handleRequest();
    }

    private function handleRequest()
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache');
        header('X-Robots-Tag: noindex');
        SyncMasterSchema::upgrade();

        try {
            $this->dispatchAction();
        } catch (Exception $e) {
            $this->jsonExit(500, ['error' => 'Error en la tienda remota: ' . $e->getMessage()]);
        } catch (Error $e) {
            $this->jsonExit(500, ['error' => 'Error en la tienda remota: ' . $e->getMessage()]);
        }
    }

    private function dispatchAction()
    {
        $action = (string)Tools::getValue('action', '');
        $role   = (string)Configuration::get('SYNCMASTER_ROLE');

        $masterActions = ['info', 'trigger_resync', 'request_resend'];
        $slaveActions  = ['status', 'handshake', 'receive', 'batch'];

        if (in_array($action, $masterActions) && $role !== 'master') {
            $this->jsonExit(403, ['error' => 'Esta tienda no está configurada como maestra.']);
        }
        if (in_array($action, $slaveActions) && $role !== 'slave') {
            $this->jsonExit(403, ['error' => 'Esta tienda no está configurada como hija (rol actual: ' . ($role ?: 'sin elegir') . ').']);
        }

        switch ($action) {
            case 'ping':
                $this->jsonExit(200, ['status' => 'ok', 'module' => 'syncmaster', 'role' => $role]);
                break;
            case 'status':
                $this->handleStatus();
                break;
            case 'handshake':
                $this->handleHandshake();
                break;
            case 'receive':
                $this->handleReceive();
                break;
            case 'batch':
                $this->handleBatch();
                break;
            case 'info':
                $this->handleInfo();
                break;
            case 'trigger_resync':
                $this->handleTriggerResync();
                break;
            case 'request_resend':
                $this->handleRequestResend();
                break;
            default:
                $this->jsonExit(400, ['error' => 'Acción desconocida: ' . Tools::safeOutput($action)]);
        }
    }

    // =========================================================================
    // AUTENTICACIÓN
    // =========================================================================

    private function authenticate()
    {
        $apiKey = $this->getHeader('X-SyncMaster-Key');
        $sig    = $this->getHeader('X-SyncMaster-Sig');
        $ts     = $this->getHeader('X-SyncMaster-TS');
        if (!$apiKey || !$sig || !$ts) {
            $this->jsonExit(401, ['error' => 'Faltan las cabeceras de autenticación (¿un proxy las quita?).']);
        }
        $connection = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'sync_connections` WHERE api_key = \'' . pSQL($apiKey) . '\' AND active = 1'
        );
        if (!$connection) {
            $this->jsonExit(401, ['error' => 'La clave no corresponde a ninguna conexión activa de esta tienda.']);
        }
        $body = file_get_contents('php://input');
        if ($body === false || $body === '') {
            $this->jsonExit(400, ['error' => 'La petición llegó vacía (suele ser una redirección: revisa la URL de la conexión).']);
        }
        if (!SyncMasterApi::verifySignature($body, $ts, $sig, $connection['api_secret'])) {
            $this->jsonExit(401, ['error' => 'Firma no válida o reloj de los servidores desfasado más de 5 minutos.']);
        }
        $payload = json_decode($body, true);
        if (!is_array($payload)) {
            $this->jsonExit(400, ['error' => 'JSON no válido en la petición.']);
        }
        return ['payload' => $payload, 'connection' => $connection];
    }

    // =========================================================================
    // HIJA
    // =========================================================================

    private function handleStatus()
    {
        $this->authenticate();
        $this->jsonExit(200, [
            'status'        => 'ok',
            'ps_version'    => _PS_VERSION_,
            'php_version'   => PHP_VERSION,
            'sync_version'  => SyncMasterSerializer::PAYLOAD_VERSION,
            'product_count' => (int)Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product`'),
        ]);
    }

    private function handleHandshake()
    {
        $auth = $this->authenticate();
        $this->jsonExit(200, [
            'status'      => 'ready',
            'id_mode'     => $auth['connection']['id_mode'],
            'ps_version'  => _PS_VERSION_,
            'php_version' => PHP_VERSION,
        ]);
    }

    private function importer(array $connection)
    {
        return new SyncMasterImporter($connection, SyncMasterFieldConfig::getForConnection((int)$connection['id_connection']));
    }

    private function handleReceive()
    {
        $auth = $this->authenticate();
        $connection = $auth['connection'];
        $payload = $auth['payload'];
        $start = microtime(true);

        $result = $this->importer($connection)->import($payload);

        SyncMasterLogger::log(
            (int)$connection['id_connection'],
            isset($payload['entity']) ? $payload['entity'] : 'unknown',
            isset($payload['master_id']) ? (int)$payload['master_id'] : null,
            isset($payload['action']) ? $payload['action'] : 'update',
            !empty($result['success']) ? 'success' : 'error',
            isset($result['error']) ? $result['error'] : null,
            (int)((microtime(true) - $start) * 1000)
        );

        if (!empty($result['success'])) {
            $this->jsonExit(200, array_merge(['status' => 'ok'], $result));
        }
        $this->jsonExit(422, ['error' => isset($result['error']) ? $result['error'] : 'No se pudo importar y el importador no dio el motivo: revisa los Registros de esta tienda.']);
    }

    private function handleBatch()
    {
        @set_time_limit(300);
        $auth = $this->authenticate();
        $connection = $auth['connection'];
        $envelope = $auth['payload'];
        $start = microtime(true);

        $phase    = isset($envelope['phase']) ? (string)$envelope['phase'] : '';
        $batchNum = isset($envelope['batch_num']) ? (int)$envelope['batch_num'] : 0;
        $items    = isset($envelope['items']) && is_array($envelope['items']) ? $envelope['items'] : [];
        if (!$items) {
            $this->jsonExit(200, ['status' => 'ok', 'ok' => 0, 'failed' => 0]);
        }

        $results = $this->importer($connection)->importBatch($items, $phase);

        if ($phase !== 'stock' || $results['failed'] > 0) {
            SyncMasterLogger::log(
                (int)$connection['id_connection'], 'batch_' . $phase, null, 'batch_' . $batchNum,
                $results['failed'] === 0 ? 'success' : ($results['ok'] > 0 ? 'warning' : 'error'),
                'Lote ' . $batchNum . ': ' . $results['ok'] . ' bien, ' . $results['failed'] . ' con error'
                    . ($results['errors'] ? ' | ' . implode(' / ', array_slice($results['errors'], 0, 3)) : ''),
                (int)((microtime(true) - $start) * 1000)
            );
        }

        $this->jsonExit($results['failed'] === 0 ? 200 : 207, [
            'status'    => $results['failed'] === 0 ? 'ok' : 'partial',
            'phase'     => $phase,
            'batch_num' => $batchNum,
            'ok'        => $results['ok'],
            'failed'    => $results['failed'],
            'errors'    => array_slice($results['errors'], 0, 10),
        ]);
    }

    // =========================================================================
    // MAESTRA
    // =========================================================================

    /** Grupos de IVA e idiomas de la maestra, para que la hija haga sus mapeos */
    private function handleInfo()
    {
        $auth = $this->authenticate();
        $langs = [];
        foreach (SyncMasterVersionCompat::getSyncLanguages(isset($auth['connection']['lang_filter']) ? $auth['connection']['lang_filter'] : '') as $l) {
            $langs[] = ['iso' => $l['iso_code'], 'name' => $l['name']];
        }
        $this->jsonExit(200, [
            'status'      => 'ok',
            'tax_groups'  => SyncMasterVersionCompat::getTaxGroups(),
            'languages'   => $langs,
            'default_iso' => Language::getIsoById((int)Configuration::get('PS_LANG_DEFAULT')),
            'country'     => Country::getIsoById((int)Configuration::get('PS_COUNTRY_DEFAULT')),
            'ps_version'  => _PS_VERSION_,
        ]);
    }

    private function handleTriggerResync()
    {
        $auth = $this->authenticate();
        $jobId = SyncMasterInitialJob::startOrResume((int)$auth['connection']['id_connection'], !empty($auth['payload']['skip_images']));
        $this->jsonExit(200, ['success' => true, 'job_id' => $jobId]);
    }

    private function handleRequestResend()
    {
        $auth = $this->authenticate();
        $ids = isset($auth['payload']['ids']) && is_array($auth['payload']['ids']) ? array_slice($auth['payload']['ids'], 0, 500) : [];
        foreach ($ids as $id) {
            SyncMasterQueue::enqueue('product', (int)$id, 'update', (int)$auth['connection']['id_connection']);
        }
        $this->jsonExit(200, ['success' => true, 'queued' => count($ids)]);
    }

    // =========================================================================
    // UTILIDADES
    // =========================================================================

    private function getHeader($name)
    {
        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (!empty($_SERVER[$serverKey])) {
            return $_SERVER[$serverKey];
        }
        if (function_exists('getallheaders')) {
            foreach ((array)getallheaders() as $k => $v) {
                if (strcasecmp($k, $name) === 0) {
                    return $v;
                }
            }
        }
        return '';
    }

    private function jsonExit($code, array $data)
    {
        http_response_code($code);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
