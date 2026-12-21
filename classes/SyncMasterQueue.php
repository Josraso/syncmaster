<?php
/**
 * SyncMasterQueue (lado MAESTRA)
 * Cola de envíos con reintentos: pending → processing → done | failed
 * Reintentos: 1m → 5m → 15m → 1h → 6h → 24h
 *
 * - Productos y categorías se serializan EN EL MOMENTO de enviar: un reintento nunca manda datos viejos.
 * - Un elemento que se queda en «processing» (PHP cortado por tiempo) vuelve a la cola a los 15 minutos.
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

$_smQueueDir = dirname(__FILE__) . '/';
foreach (['SyncMasterHelpers', 'SyncMasterVersionCompat', 'SyncMasterSerializer', 'SyncMasterApi', 'SyncMasterSchema'] as $_cls) {
    if (!class_exists($_cls, false) && file_exists($_smQueueDir . $_cls . '.php')) {
        require_once $_smQueueDir . $_cls . '.php';
    }
}
unset($_smQueueDir, $_cls);

class SyncMasterQueue
{
    const STATUS_PENDING    = 'pending';
    const STATUS_PROCESSING = 'processing';
    const STATUS_DONE       = 'done';
    const STATUS_FAILED     = 'failed';

    /** Minutos que puede estar un elemento en «processing» antes de darlo por atascado */
    const STUCK_MINUTES = 15;

    public static function retryDelays()
    {
        return [60, 300, 900, 3600, 21600, 86400];
    }

    // =========================================================================
    // ENCOLAR
    // =========================================================================

    /**
     * Encola un producto o una categoría para todas las conexiones activas.
     * $onlyConnection: solo para esa conexión (reenvíos).
     */
    public static function enqueue($entityType, $entityId, $action, $onlyConnection = 0)
    {
        $db = Db::getInstance();
        $p  = _DB_PREFIX_;
        foreach (self::getActiveConnections(null, $onlyConnection) as $connection) {
            $idConn = (int)$connection['id_connection'];
            $where  = 'id_connection = ' . $idConn . ' AND entity_type = \'' . pSQL($entityType) . '\' AND entity_id = ' . (int)$entityId;

            if ($action === 'delete') {
                // Lo que estuviera pendiente de crear/actualizar ya no sirve
                $db->delete('sync_queue', $where . ' AND status = \'pending\' AND action <> \'delete\'');
                if ($db->getValue('SELECT id_queue FROM `' . $p . 'sync_queue` WHERE ' . $where . ' AND status = \'pending\' AND action = \'delete\'')) {
                    continue;
                }
            } else {
                $pending = $db->getRow('SELECT id_queue, action FROM `' . $p . 'sync_queue` WHERE ' . $where . ' AND status = \'pending\'');
                if ($pending) {
                    if ($pending['action'] !== 'delete') {
                        // Ya está en cola: se manda en cuanto toque con los datos de ese momento
                        $db->update('sync_queue', ['next_retry' => date('Y-m-d H:i:s'), 'attempts' => 0], 'id_queue = ' . (int)$pending['id_queue']);
                    }
                    continue;
                }
            }

            $db->insert('sync_queue', [
                'id_connection' => $idConn,
                'entity_type'   => pSQL($entityType),
                'entity_id'     => (int)$entityId,
                'action'        => pSQL($action),
                'payload'       => '',
                'status'        => self::STATUS_PENDING,
                'attempts'      => 0,
                'next_retry'    => date('Y-m-d H:i:s'),
                'date_add'      => date('Y-m-d H:i:s'),
            ]);
        }
    }

    /** Reenviar todos los productos (de su filtro de categorías) a una conexión */
    public static function enqueueAll($idConnection)
    {
        $conn = Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'sync_connections` WHERE id_connection = ' . (int)$idConnection);
        if (!$conn) {
            return 0;
        }
        $p = _DB_PREFIX_;
        $catIds = array_filter(array_map('intval', explode(',', (string)$conn['category_filter'])));
        $from = $catIds
            ? 'FROM `' . $p . 'product` pr INNER JOIN `' . $p . 'category_product` cp ON cp.id_product = pr.id_product AND cp.id_category IN (' . implode(',', $catIds) . ')'
            : 'FROM `' . $p . 'product` pr';
        Db::getInstance()->execute(
            'INSERT INTO `' . $p . 'sync_queue` (id_connection, entity_type, entity_id, id_product_attribute, action, payload, status, attempts, next_retry, date_add)
             SELECT DISTINCT ' . (int)$idConnection . ', \'product\', pr.id_product, 0, \'update\', \'\', \'pending\', 0, NOW(), NOW()
             ' . $from . '
             WHERE NOT EXISTS (
                 SELECT 1 FROM `' . $p . 'sync_queue` q
                 WHERE q.id_connection = ' . (int)$idConnection . ' AND q.entity_type = \'product\'
                   AND q.entity_id = pr.id_product AND q.status = \'pending\'
             )'
        );
        return (int)Db::getInstance()->Affected_Rows();
    }

    /** Stock: una sola fila pendiente por producto/combinación con la última cantidad */
    public static function enqueueStock($idProduct, $idProductAttribute, $quantity)
    {
        $connections = self::getActiveConnections('sync_stock');
        if (empty($connections)) {
            return;
        }
        $payload = json_encode(SyncMasterSerializer::serializeStock((int)$idProduct, (int)$idProductAttribute, (int)$quantity));
        $p = _DB_PREFIX_;
        foreach ($connections as $connection) {
            $idConn = (int)$connection['id_connection'];
            Db::getInstance()->execute(
                'UPDATE `' . $p . 'sync_queue`
                 SET `payload` = \'' . pSQL($payload, true) . '\', `attempts` = 0, `next_retry` = NOW(), `error_msg` = NULL
                 WHERE `id_connection` = ' . $idConn . ' AND `entity_type` = \'stock\'
                   AND `entity_id` = ' . (int)$idProduct . ' AND `id_product_attribute` = ' . (int)$idProductAttribute . '
                   AND `status` = \'' . self::STATUS_PENDING . '\''
            );
            if (!Db::getInstance()->Affected_Rows()) {
                Db::getInstance()->insert('sync_queue', [
                    'id_connection'        => $idConn,
                    'entity_type'          => 'stock',
                    'entity_id'            => (int)$idProduct,
                    'id_product_attribute' => (int)$idProductAttribute,
                    'action'               => 'update',
                    'payload'              => pSQL($payload, true),
                    'status'               => self::STATUS_PENDING,
                    'attempts'             => 0,
                    'next_retry'           => date('Y-m-d H:i:s'),
                    'date_add'             => date('Y-m-d H:i:s'),
                ]);
            }
        }
    }

    // =========================================================================
    // PROCESAR
    // =========================================================================

    public static function processQueue($limit = 50)
    {
        $stats = ['processed' => 0, 'failed' => 0, 'skipped' => 0];
        SyncMasterSchema::upgrade();
        self::recoverStuck();

        $stock = self::processStockBatch();
        foreach ($stock as $k => $v) {
            $stats[$k] += $v;
        }

        $p = _DB_PREFIX_;
        $items = Db::getInstance()->executeS(
            'SELECT q.*, c.remote_url, c.api_key, c.api_secret, c.timeout, c.id_mode,
                    COALESCE(c.delete_on_slave, 1) AS delete_on_slave,
                    COALESCE(c.lang_filter, \'\') AS lang_filter,
                    COALESCE(c.category_filter, \'\') AS category_filter
             FROM `' . $p . 'sync_queue` q
             INNER JOIN `' . $p . 'sync_connections` c ON c.id_connection = q.id_connection AND c.active = 1
             WHERE q.status = \'' . self::STATUS_PENDING . '\' AND q.entity_type <> \'stock\' AND q.next_retry <= NOW()
             ORDER BY FIELD(q.entity_type, \'category\', \'product\'), q.date_add ASC
             LIMIT ' . (int)$limit
        ) ?: [];

        foreach ($items as $item) {
            Db::getInstance()->update('sync_queue', [
                'status'    => self::STATUS_PROCESSING,
                'locked_at' => date('Y-m-d H:i:s'),
            ], 'id_queue = ' . (int)$item['id_queue'] . ' AND status = \'' . self::STATUS_PENDING . '\'');
            if (!Db::getInstance()->Affected_Rows()) {
                $stats['skipped']++;
                continue; // otro proceso se lo ha llevado
            }

            if ($item['action'] === 'delete' && !(int)$item['delete_on_slave']) {
                self::markDone($item);
                $stats['skipped']++;
                continue;
            }

            if (!empty($item['category_filter']) && $item['entity_type'] === 'product' && $item['action'] !== 'delete') {
                $catIds = array_filter(array_map('intval', explode(',', $item['category_filter'])));
                if ($catIds && !(int)Db::getInstance()->getValue(
                    'SELECT COUNT(*) FROM `' . $p . 'category_product`
                     WHERE id_product = ' . (int)$item['entity_id'] . ' AND id_category IN (' . implode(',', $catIds) . ')'
                )) {
                    self::markDone($item);
                    $stats['skipped']++;
                    continue;
                }
            }

            $start = microtime(true);
            try {
                $result = self::processItem($item);
            } catch (Exception $e) {
                $result = ['success' => false, 'error' => $e->getMessage()];
            }

            if (!empty($result['success'])) {
                self::markDone($item);
                Db::getInstance()->update('sync_connections', [
                    'last_sync'  => date('Y-m-d H:i:s'),
                    'last_error' => null,
                ], 'id_connection = ' . (int)$item['id_connection'], 0, true);
                $remote = isset($result['response']) ? $result['response'] : [];
                $msg = !empty($remote['protected']) ? 'La hija respetó sus cambios en: ' . implode(', ', array_map(['SyncMasterFieldConfig', 'getLabel'], $remote['protected'])) : null;
                SyncMasterLogger::log((int)$item['id_connection'], $item['entity_type'], (int)$item['entity_id'], $item['action'],
                    $msg ? 'warning' : 'success', $msg, (int)((microtime(true) - $start) * 1000));
                $stats['processed']++;
            } else {
                self::handleFailure($item, isset($result['error']) ? $result['error'] : 'la tienda remota no devolvió ningún motivo (revisa sus Registros)');
                $stats['failed']++;
            }
        }

        return $stats;
    }

    private static function markDone(array $item)
    {
        Db::getInstance()->update('sync_queue', [
            'status'    => self::STATUS_DONE,
            'date_done' => date('Y-m-d H:i:s'),
            'locked_at' => null,
        ], 'id_queue = ' . (int)$item['id_queue'], 0, true);
    }

    /** Elementos atascados en «processing» → vuelven a pendientes */
    public static function recoverStuck()
    {
        Db::getInstance()->execute(
            'UPDATE `' . _DB_PREFIX_ . 'sync_queue` SET status = \'' . self::STATUS_PENDING . '\', locked_at = NULL, next_retry = NOW()
             WHERE status = \'' . self::STATUS_PROCESSING . '\'
               AND (locked_at IS NULL OR locked_at < DATE_SUB(NOW(), INTERVAL ' . self::STUCK_MINUTES . ' MINUTE))'
        );
    }

    private static function processItem(array $item)
    {
        $payload = self::buildPayload($item);
        if (!$payload) {
            return ['success' => false, 'error' => 'No se pudo preparar ' . $item['entity_type'] . ' #' . $item['entity_id'] . ' (¿se borró antes de enviarse?)'];
        }
        $payloadArray = json_decode($payload, true);
        if ($payloadArray && isset($payloadArray['entity']) && $payloadArray['entity'] === 'product' && $item['action'] !== 'delete') {
            $payload = json_encode(SyncMasterPriceRule::apply($payloadArray, (int)$item['id_connection']));
        }
        $api = new SyncMasterApi($item['remote_url'], $item['api_key'], $item['api_secret']);
        return $api->sendPayload($payload, (int)(isset($item['timeout']) ? $item['timeout'] : 30));
    }

    private static function buildPayload(array $item)
    {
        $base = [
            'sync_version' => SyncMasterSerializer::PAYLOAD_VERSION,
            'entity'       => $item['entity_type'],
            'action'       => 'delete',
            'master_id'    => (int)$item['entity_id'],
            'timestamp'    => date('c'),
        ];
        switch ($item['entity_type']) {
            case 'product':
                if ($item['action'] === 'delete') {
                    return json_encode($base);
                }
                $data = SyncMasterSerializer::serializeProduct(
                    (int)$item['entity_id'],
                    SyncMasterFieldConfig::getForConnection((int)$item['id_connection']),
                    isset($item['lang_filter']) ? $item['lang_filter'] : '',
                    isset($item['category_filter']) ? $item['category_filter'] : ''
                );
                if (!$data) {
                    return null;
                }
                $data['action'] = $item['action'];
                return json_encode($data);

            case 'category':
                if ($item['action'] === 'delete') {
                    return json_encode($base);
                }
                $data = SyncMasterSerializer::serializeCategory((int)$item['entity_id'], isset($item['lang_filter']) ? $item['lang_filter'] : '');
                if (!$data) {
                    return null;
                }
                $data['action'] = $item['action'];
                return json_encode($data);

            default:
                return !empty($item['payload']) ? $item['payload'] : null;
        }
    }

    /** Stock: todos los pendientes en lotes de 200 por conexión */
    private static function processStockBatch()
    {
        $stats = ['processed' => 0, 'failed' => 0, 'skipped' => 0];
        $p = _DB_PREFIX_;
        $items = Db::getInstance()->executeS(
            'SELECT q.id_queue, q.id_connection, q.entity_type, q.entity_id, q.id_product_attribute,
                    q.payload, q.attempts, q.action, c.remote_url, c.api_key, c.api_secret, c.timeout
             FROM `' . $p . 'sync_queue` q
             INNER JOIN `' . $p . 'sync_connections` c ON c.id_connection = q.id_connection AND c.active = 1
             WHERE q.status = \'' . self::STATUS_PENDING . '\' AND q.entity_type = \'stock\' AND q.next_retry <= NOW()
             ORDER BY q.id_connection ASC, q.date_add ASC
             LIMIT 5000'
        ) ?: [];
        if (!$items) {
            return $stats;
        }

        $byConn = [];
        foreach ($items as $item) {
            $byConn[(int)$item['id_connection']][] = $item;
        }
        foreach ($byConn as $idConn => $connItems) {
            $ref = $connItems[0];
            $api = new SyncMasterApi($ref['remote_url'], $ref['api_key'], $ref['api_secret']);
            $timeout = max((int)$ref['timeout'], 30);
            $num = 1;
            foreach (array_chunk($connItems, 200) as $chunk) {
                $ids = array_map(function ($i) {
                    return (int)$i['id_queue'];
                }, $chunk);
                Db::getInstance()->execute(
                    'UPDATE `' . $p . 'sync_queue` SET status = \'' . self::STATUS_PROCESSING . '\', locked_at = NOW()
                     WHERE id_queue IN (' . implode(',', $ids) . ') AND status = \'' . self::STATUS_PENDING . '\''
                );
                $payloads = [];
                foreach ($chunk as $item) {
                    $decoded = json_decode($item['payload'], true);
                    if ($decoded) {
                        $payloads[] = $decoded;
                    }
                }
                if (!$payloads) {
                    Db::getInstance()->execute('UPDATE `' . $p . 'sync_queue` SET status = \'done\', date_done = NOW(), locked_at = NULL WHERE id_queue IN (' . implode(',', $ids) . ')');
                    $stats['skipped'] += count($chunk);
                    continue;
                }
                $result = $api->sendBatch($payloads, 'stock', $num++, 0, $timeout);
                if (!empty($result['success'])) {
                    Db::getInstance()->execute('UPDATE `' . $p . 'sync_queue` SET status = \'done\', date_done = NOW(), locked_at = NULL WHERE id_queue IN (' . implode(',', $ids) . ')');
                    Db::getInstance()->update('sync_connections', ['last_sync' => date('Y-m-d H:i:s'), 'last_error' => null], 'id_connection = ' . (int)$idConn, 0, true);
                    $stats['processed'] += count($chunk);
                } else {
                    foreach ($chunk as $item) {
                        self::handleFailure($item, !empty($result['error']) ? $result['error'] : 'Error al enviar el lote de stock');
                    }
                    $stats['failed'] += count($chunk);
                }
            }
        }
        return $stats;
    }

    private static function handleFailure(array $item, $errorMsg)
    {
        $attempts = (int)$item['attempts'] + 1;
        $delays   = self::retryDelays();
        if ($attempts >= count($delays)) {
            Db::getInstance()->update('sync_queue', [
                'status'     => self::STATUS_FAILED,
                'attempts'   => $attempts,
                'error_msg'  => pSQL(Tools::substr($errorMsg, 0, 500)),
                'next_retry' => null,
                'locked_at'  => null,
            ], 'id_queue = ' . (int)$item['id_queue'], 0, true);
            Db::getInstance()->update('sync_connections', [
                'last_error' => pSQL(Tools::substr($errorMsg, 0, 500)),
            ], 'id_connection = ' . (int)$item['id_connection']);
        } else {
            Db::getInstance()->update('sync_queue', [
                'status'     => self::STATUS_PENDING,
                'attempts'   => $attempts,
                'error_msg'  => pSQL(Tools::substr($errorMsg, 0, 500)),
                'next_retry' => date('Y-m-d H:i:s', time() + $delays[$attempts - 1]),
                'locked_at'  => null,
            ], 'id_queue = ' . (int)$item['id_queue'], 0, true);
        }
        SyncMasterLogger::log((int)$item['id_connection'], $item['entity_type'], (int)$item['entity_id'], $item['action'], 'error',
            'Intento ' . $attempts . ' de ' . count($delays) . ': ' . $errorMsg);
    }

    // =========================================================================
    // CONSULTAS
    // =========================================================================

    private static function getActiveConnections($requiredFlag = null, $onlyConnection = 0)
    {
        $where = 'active = 1';
        if ($requiredFlag) {
            $where .= ' AND `' . bqSQL($requiredFlag) . '` = 1';
        }
        if ($onlyConnection) {
            $where .= ' AND id_connection = ' . (int)$onlyConnection;
        }
        return Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'sync_connections` WHERE ' . $where) ?: [];
    }

    public static function getStats()
    {
        $row = Db::getInstance()->getRow(
            'SELECT
                SUM(status = \'pending\') AS pending,
                SUM(status = \'processing\') AS processing,
                SUM(status = \'done\') AS done,
                SUM(status = \'failed\') AS failed
             FROM `' . _DB_PREFIX_ . 'sync_queue`'
        );
        return [
            'pending'    => (int)($row ? $row['pending'] : 0),
            'processing' => (int)($row ? $row['processing'] : 0),
            'done'       => (int)($row ? $row['done'] : 0),
            'failed'     => (int)($row ? $row['failed'] : 0),
        ];
    }

    public static function cleanup($daysOld = 7)
    {
        Db::getInstance()->execute(
            'DELETE FROM `' . _DB_PREFIX_ . 'sync_queue`
             WHERE status IN (\'done\', \'failed\') AND date_add < DATE_SUB(NOW(), INTERVAL ' . (int)$daysOld . ' DAY)'
        );
    }

    public static function retryAll()
    {
        Db::getInstance()->update('sync_queue', [
            'status'     => self::STATUS_PENDING,
            'attempts'   => 0,
            'next_retry' => date('Y-m-d H:i:s'),
            'error_msg'  => null,
        ], 'status = \'failed\'', 0, true);
    }
}
