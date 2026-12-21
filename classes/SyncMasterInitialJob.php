<?php
/**
 * SyncMasterInitialJob
 * Gestiona la sincronización inicial masiva por lotes con punto de control.
 * Funciona tanto en el master (exporta) como en el slave (importa).
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SyncMasterInitialJob
{
    const PHASE_CATEGORIES    = 'categories';
    const PHASE_MANUFACTURERS = 'manufacturers';
    const PHASE_ATTRIBUTES    = 'attributes';
    const PHASE_FEATURES      = 'features';
    const PHASE_PRODUCTS      = 'products';
    const PHASE_IMAGES        = 'images';
    const PHASE_VERIFICATION  = 'verification';

    /** Orden de fases */
    const PHASES = [
        self::PHASE_CATEGORIES,
        self::PHASE_MANUFACTURERS,
        self::PHASE_ATTRIBUTES,
        self::PHASE_FEATURES,
        self::PHASE_PRODUCTS,
        self::PHASE_IMAGES,
        self::PHASE_VERIFICATION,
    ];

    // =========================================================================
    // MASTER: INICIAR / REANUDAR JOB
    // =========================================================================

    /**
     * Crea un nuevo job de sync inicial para una conexión.
     * Si ya existe uno pausado, lo reanuda.
     */
    public static function startOrResume($idConnection, $skipImages = false)
    {
        // Comprobar si hay un job pausado o en curso
        $existing = Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'sync_initial_job`
             WHERE id_connection = ' . (int)$idConnection . '
             AND status IN (\'pending\', \'running\', \'paused\')
             ORDER BY date_add DESC'
        );

        if ($existing) {
            // Reanudar desde donde se quedó
            Db::getInstance()->update('sync_initial_job', [
                'status'        => 'running',
                'last_activity' => date('Y-m-d H:i:s'),
            ], 'id_job = ' . (int)$existing['id_job']);
            return (int)$existing['id_job'];
        }

        // Contar entidades del master para calcular lotes
        $connection   = self::getConnection($idConnection);
        $batchSize    = (int)(isset($connection['batch_size']) ? $connection['batch_size'] : 50);
        $catFilter    = isset($connection['category_filter']) ? $connection['category_filter'] : '';
        $totalProds   = self::countProducts($catFilter);
        $totalBatches = ceil($totalProds / $batchSize)
            + ceil(self::countCategories($catFilter) / $batchSize)
            + ceil(self::countManufacturers() / $batchSize)
            + 2; // attributes + features (se cuenta al llegar)

        Db::getInstance()->insert('sync_initial_job', [
            'id_connection'   => (int)$idConnection,
            'status'          => 'running',
            'phase'           => self::PHASE_CATEGORIES,
            'total_items'     => $totalProds,
            'total_batches'   => (int)$totalBatches,
            'current_batch'   => 0,
            'processed_items' => 0,
            'failed_items'    => 0,
            'batch_size'      => $batchSize,
            'skip_images'     => $skipImages ? 1 : 0,
            'progress_pct'    => 0,
            'started_at'      => date('Y-m-d H:i:s'),
            'last_activity'   => date('Y-m-d H:i:s'),
            'date_add'        => date('Y-m-d H:i:s'),
        ]);

        return (int)Db::getInstance()->Insert_ID();
    }

    // =========================================================================
    // MASTER: PROCESAR UN LOTE
    // =========================================================================

    /**
     * Procesa el siguiente lote del job.
     * Llamado de forma iterativa desde AJAX o cron.
     *
     * @return array ['done'=>bool, 'progress'=>int, 'phase'=>str, 'batch'=>int, 'error'=>str|null]
     */
    public static function processNextBatch($idJob)
    {
        // Un solo proceso a la vez por trabajo (el panel y el cron pueden coincidir)
        Db::getInstance()->execute(
            'UPDATE `' . _DB_PREFIX_ . 'sync_initial_job`
             SET locked_until = DATE_ADD(NOW(), INTERVAL 300 SECOND)
             WHERE id_job = ' . (int)$idJob . ' AND (locked_until IS NULL OR locked_until < NOW())'
        );
        if (!Db::getInstance()->Affected_Rows()) {
            return ['done' => false, 'busy' => true, 'message' => 'Otro proceso está enviando un lote de este trabajo; se sigue en unos segundos.'];
        }
        try {
            return self::runBatch($idJob);
        } finally {
            Db::getInstance()->execute('UPDATE `' . _DB_PREFIX_ . 'sync_initial_job` SET locked_until = NULL WHERE id_job = ' . (int)$idJob);
        }
    }

    private static function runBatch($idJob)
    {
        $job = Db::getInstance()->getRow(
            'SELECT j.*, c.remote_url, c.api_key, c.api_secret, c.batch_size, c.timeout,
                    c.batch_delay, c.category_filter,
                    COALESCE(c.lang_filter, \'\') AS lang_filter
             FROM `' . _DB_PREFIX_ . 'sync_initial_job` j
             INNER JOIN `' . _DB_PREFIX_ . 'sync_connections` c
                 ON c.id_connection = j.id_connection
             WHERE j.id_job = ' . (int)$idJob
        );

        if (!$job) {
            return ['done' => true, 'error' => 'Job no encontrado'];
        }

        if ($job['status'] === 'done') {
            return ['done' => true, 'progress' => 100, 'phase' => $job['phase']];
        }

        // Si el job está pausado/fallido, auto-reanudar para que el admin
        // pueda reintentar con un solo clic (el botón "▶ Reanudar")
        if ($job['status'] === 'paused' || $job['status'] === 'failed') {
            Db::getInstance()->update('sync_initial_job', [
                'status'        => 'running',
                'error_log'     => null,
                'last_activity' => date('Y-m-d H:i:s'),
            ], 'id_job = ' . (int)$idJob);
            $job['status'] = 'running';
        }

        // Actualizar actividad
        Db::getInstance()->update('sync_initial_job', [
            'last_activity' => date('Y-m-d H:i:s'),
        ], 'id_job = ' . (int)$idJob);

        $phase       = $job['phase'];
        $batchSize   = (int)$job['batch_size'];
        $offset      = (int)$job['processed_items']; // dentro de la fase actual
        $skipImages  = !empty($job['skip_images']);
        $catFilter   = isset($job['category_filter']) ? $job['category_filter'] : '';
        $langFilter  = isset($job['lang_filter']) ? $job['lang_filter'] : '';

        $start = microtime(true);

        // Obtener el lote de entidades según la fase
        $items = self::getItemsBatch($phase, $offset, $batchSize, $catFilter);

        // Si no hay más items en esta fase → pasar a la siguiente
        if (empty($items)) {
            $nextPhase = self::getNextPhase($phase, $skipImages);

            if ($nextPhase === null) {
                // Todas las fases completadas
                Db::getInstance()->update('sync_initial_job', [
                    'status'       => 'done',
                    'progress_pct' => 100,
                    'completed_at' => date('Y-m-d H:i:s'),
                ], 'id_job = ' . (int)$idJob);

                return ['done' => true, 'progress' => 100, 'phase' => $phase];
            }

            // Siguiente fase: resetear processed_items
            Db::getInstance()->update('sync_initial_job', [
                'phase'           => $nextPhase,
                'processed_items' => 0,
            ], 'id_job = ' . (int)$idJob);

            return [
                'done'     => false,
                'progress' => self::calcProgress($job, $phase),
                'phase'    => $nextPhase,
                'batch'    => (int)$job['current_batch'],
                'message'  => 'Fase completada: ' . $phase . ' → ' . $nextPhase,
            ];
        }

        // Serializar el lote
        $serialized = self::serializeBatch($phase, $items, $job);

        // Enviar al slave — usar mínimo 120s para lotes del sync inicial
        $api    = new SyncMasterApi($job['remote_url'], $job['api_key'], $job['api_secret']);
        $result = $api->sendBatch(
            $serialized,
            $phase,
            (int)$job['current_batch'] + 1,
            $idJob,
            max((int)$job['timeout'], 120)
        );

        $durationMs = (int)((microtime(true) - $start) * 1000);
        $itemsSent  = count($items);

        // Leer el ok/fail real que devuelve el slave (207 = parcial, 200 = todo ok)
        $resp       = [];
        $respErrors = [];
        if ($result['success']) {
            $resp       = isset($result['response']) ? $result['response'] : [];
            $itemsOk    = isset($resp['ok'])     ? (int)$resp['ok']     : $itemsSent;
            $itemsFail  = isset($resp['failed']) ? (int)$resp['failed'] : 0;
            $respErrors = isset($resp['errors']) ? (array)$resp['errors'] : [];
        } else {
            $itemsOk   = 0;
            $itemsFail = $itemsSent;
        }

        // Construir mensaje de error para el log
        if (!$result['success']) {
            $batchErrorMsg = isset($result['error']) ? $result['error'] : 'la tienda hija no devolvió ningún motivo (revisa sus Registros)';
        } elseif (!empty($respErrors)) {
            $batchErrorMsg = implode(' | ', array_slice($respErrors, 0, 5));
        } else {
            $batchErrorMsg = null;
        }

        // Log del lote
        Db::getInstance()->insert('sync_initial_batch', [
            'id_job'       => (int)$idJob,
            'batch_number' => (int)$job['current_batch'] + 1,
            'phase'        => pSQL($phase),
            'offset'       => $offset,
            'limit_size'   => $batchSize,
            'items_sent'   => $itemsSent,
            'items_ok'     => $itemsOk,
            'items_failed' => $itemsFail,
            'status'       => $result['success'] ? 'done' : 'failed',
            'duration_ms'  => $durationMs,
            'error_msg'    => $batchErrorMsg ? pSQL(substr($batchErrorMsg, 0, 1000)) : null,
            'date_add'     => date('Y-m-d H:i:s'),
        ]);

        if (!$result['success']) {
            $errMsg = isset($result['error']) ? $result['error'] : 'la tienda hija no devolvió ningún motivo (revisa sus Registros)';

            // Distinguir error de red (timeout/cURL) de error de aplicación
            $isNetworkError = (
                stripos($errMsg, 'cURL') !== false ||
                stripos($errMsg, 'timed out') !== false ||
                stripos($errMsg, 'Connection') !== false ||
                stripos($errMsg, 'Could not resolve') !== false
            );

            if ($isNetworkError) {
                // Error de red: NO pausar — el siguiente cron reintentará el mismo lote
                // (processed_items no avanzó, por lo que el lote se volverá a intentar)
                return [
                    'done'   => false,
                    'error'  => $errMsg,
                    'retry'  => true,
                    'phase'  => $phase,
                    'batch'  => (int)$job['current_batch'] + 1,
                ];
            }

            // Error de aplicación → pausar el job
            Db::getInstance()->update('sync_initial_job', [
                'status'       => 'paused',
                'failed_items' => (int)$job['failed_items'] + $itemsFail,
                'error_log'    => pSQL('Lote ' . ((int)$job['current_batch'] + 1) . ': ' . $errMsg),
            ], 'id_job = ' . (int)$idJob);

            return [
                'done'    => false,
                'error'   => $errMsg,
                'phase'   => $phase,
                'batch'   => (int)$job['current_batch'] + 1,
                'paused'  => true,
            ];
        }

        // Actualizar progreso
        $newProcessed = $offset + $itemsSent;
        $newBatch     = (int)$job['current_batch'] + 1;
        $progress     = self::calcProgress(array_merge($job, [
            'processed_items' => $newProcessed,
        ]), $phase);

        Db::getInstance()->update('sync_initial_job', [
            'current_batch'   => $newBatch,
            'processed_items' => $newProcessed,
            'progress_pct'    => $progress,
            'last_activity'   => date('Y-m-d H:i:s'),
        ], 'id_job = ' . (int)$idJob);

        // Delay entre lotes si está configurado
        if (!empty($job['batch_delay']) && (int)$job['batch_delay'] > 0) {
            sleep((int)$job['batch_delay']);
        }

        return [
            'done'     => false,
            'progress' => $progress,
            'phase'    => $phase,
            'batch'    => $newBatch,
            'sent'     => $itemsSent,
        ];
    }

    // =========================================================================
    // OBTENER ITEMS POR FASE
    // =========================================================================

    private static function getItemsBatch($phase, $offset, $limit, $categoryFilter = '')
    {
        // Normalizar filtro de categorías
        $catIds = [];
        if (!empty($categoryFilter)) {
            foreach (explode(',', $categoryFilter) as $cid) {
                $cid = (int)$cid;
                if ($cid > 0) {
                    $catIds[] = $cid;
                }
            }
        }
        $hasCatFilter = !empty($catIds);
        $catIn        = $hasCatFilter ? implode(',', $catIds) : '';

        switch ($phase) {
            case self::PHASE_CATEGORIES:
                if ($hasCatFilter) {
                    // Exportar solo las categorías seleccionadas + sus ancestros
                    // (necesarios para que el slave pueda reconstruir el árbol correctamente)
                    return Db::getInstance()->executeS(
                        'SELECT DISTINCT c.id_category
                         FROM `' . _DB_PREFIX_ . 'category` c
                         WHERE c.id_category > 2
                           AND (
                             c.id_category IN (' . $catIn . ')
                             OR EXISTS (
                                 SELECT 1 FROM `' . _DB_PREFIX_ . 'category` sel
                                 WHERE sel.id_category IN (' . $catIn . ')
                                   AND c.nleft < sel.nleft
                                   AND c.nright > sel.nright
                                   AND c.id_category > 2
                             )
                           )
                         ORDER BY c.nleft ASC
                         LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
                    );
                }
                // Por nleft: el padre siempre llega antes que sus hijas
                return Db::getInstance()->executeS(
                    'SELECT id_category FROM `' . _DB_PREFIX_ . 'category`
                     WHERE id_category > 2
                     ORDER BY nleft ASC, id_category ASC
                     LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
                );

            case self::PHASE_MANUFACTURERS:
                return Db::getInstance()->executeS(
                    'SELECT id_manufacturer FROM `' . _DB_PREFIX_ . 'manufacturer`
                     WHERE active = 1
                     ORDER BY id_manufacturer ASC
                     LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
                );

            case self::PHASE_ATTRIBUTES:
                return Db::getInstance()->executeS(
                    'SELECT id_attribute_group FROM `' . _DB_PREFIX_ . 'attribute_group`
                     ORDER BY id_attribute_group ASC
                     LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
                );

            case self::PHASE_FEATURES:
                return Db::getInstance()->executeS(
                    'SELECT id_feature FROM `' . _DB_PREFIX_ . 'feature`
                     ORDER BY id_feature ASC
                     LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
                );

            case self::PHASE_PRODUCTS:
                if ($hasCatFilter) {
                    return Db::getInstance()->executeS(
                        'SELECT DISTINCT p.id_product
                         FROM `' . _DB_PREFIX_ . 'product` p
                         INNER JOIN `' . _DB_PREFIX_ . 'category_product` cp
                             ON cp.id_product = p.id_product
                         WHERE cp.id_category IN (' . $catIn . ')
                         ORDER BY p.id_product ASC
                         LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
                    );
                }
                return Db::getInstance()->executeS(
                    'SELECT id_product FROM `' . _DB_PREFIX_ . 'product`
                     ORDER BY id_product ASC
                     LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
                );

            case self::PHASE_IMAGES:
                // Imágenes: la slave las descarga directamente via URL
                // Aquí solo mandamos los metadatos + URL
                if ($hasCatFilter) {
                    return Db::getInstance()->executeS(
                        'SELECT i.id_image, i.id_product
                         FROM `' . _DB_PREFIX_ . 'image` i
                         INNER JOIN `' . _DB_PREFIX_ . 'category_product` cp
                             ON cp.id_product = i.id_product
                         WHERE cp.id_category IN (' . $catIn . ')
                         GROUP BY i.id_image
                         ORDER BY i.id_product ASC, i.position ASC
                         LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
                    );
                }
                return Db::getInstance()->executeS(
                    'SELECT id_image, id_product FROM `' . _DB_PREFIX_ . 'image`
                     ORDER BY id_product ASC, position ASC
                     LIMIT ' . (int)$limit . ' OFFSET ' . (int)$offset
                );

            case self::PHASE_VERIFICATION:
                // Un único "comando" que le dice al slave que enlace
                // las imágenes de combinaciones pendientes de la fase de productos
                return $offset === 0 ? [['cmd' => 'link_comb_images']] : [];

            default:
                return [];
        }
    }

    // =========================================================================
    // SERIALIZAR LOTE
    // =========================================================================

    private static function serializeBatch($phase, $items, $job)
    {
        $idLang      = SyncMasterVersionCompat::getDefaultLangId();
        $defaultIso  = Language::getIsoById($idLang);
        $languages   = SyncMasterVersionCompat::getSyncLanguages(isset($job['lang_filter']) ? $job['lang_filter'] : '');
        $fieldConfig = SyncMasterFieldConfig::getForConnection((int)$job['id_connection']);
        $serialized  = [];

        foreach ($items as $item) {
            switch ($phase) {
                case self::PHASE_CATEGORIES:
                    $langFilter = isset($job['lang_filter']) ? $job['lang_filter'] : '';
                    $data = SyncMasterSerializer::serializeCategory((int)$item['id_category'], $langFilter);
                    break;

                case self::PHASE_MANUFACTURERS:
                    $mfr  = new Manufacturer((int)$item['id_manufacturer'], $idLang);
                    $data = Validate::isLoadedObject($mfr) ? [
                        'entity'        => 'manufacturer',
                        'master_id'     => (int)$mfr->id,
                        'name'          => $mfr->name,
                        'description'   => $mfr->description,
                        'active'        => (bool)$mfr->active,
                    ] : null;
                    break;

                case self::PHASE_ATTRIBUTES:
                    $idGroup = (int)$item['id_attribute_group'];
                    $group = Db::getInstance()->getRow('SELECT is_color_group FROM `' . _DB_PREFIX_ . 'attribute_group` WHERE id_attribute_group = ' . $idGroup);
                    $attrs = Db::getInstance()->executeS(
                        'SELECT id_attribute, color FROM `' . _DB_PREFIX_ . 'attribute` WHERE id_attribute_group = ' . $idGroup
                    ) ?: [];
                    foreach ($attrs as &$a) {
                        $a['names'] = self::namesByIso('attribute_lang', 'id_attribute', (int)$a['id_attribute'], 'name', $languages);
                        $a['name']  = isset($a['names'][$defaultIso]) ? $a['names'][$defaultIso] : reset($a['names']);
                    }
                    unset($a);
                    $names = self::namesByIso('attribute_group_lang', 'id_attribute_group', $idGroup, 'name', $languages);
                    $data = [
                        'entity'     => 'attribute_group',
                        'master_id'  => $idGroup,
                        'name'       => isset($names[$defaultIso]) ? $names[$defaultIso] : reset($names),
                        'names'      => $names,
                        'is_color'   => $group ? (bool)$group['is_color_group'] : false,
                        'attributes' => $attrs,
                    ];
                    break;

                case self::PHASE_FEATURES:
                    $idFeature = (int)$item['id_feature'];
                    $values = Db::getInstance()->executeS(
                        'SELECT id_feature_value FROM `' . _DB_PREFIX_ . 'feature_value` WHERE id_feature = ' . $idFeature . ' AND custom = 0'
                    ) ?: [];
                    foreach ($values as &$v) {
                        $v['values'] = self::namesByIso('feature_value_lang', 'id_feature_value', (int)$v['id_feature_value'], 'value', $languages);
                        $v['value']  = isset($v['values'][$defaultIso]) ? $v['values'][$defaultIso] : reset($v['values']);
                    }
                    unset($v);
                    $names = self::namesByIso('feature_lang', 'id_feature', $idFeature, 'name', $languages);
                    $data = [
                        'entity'    => 'feature',
                        'master_id' => $idFeature,
                        'name'      => isset($names[$defaultIso]) ? $names[$defaultIso] : reset($names),
                        'names'     => $names,
                        'values'    => $values,
                    ];
                    break;

                case self::PHASE_PRODUCTS:
                    // Sin imágenes: van en su propia fase (o no van, si el trabajo es «sin imágenes»)
                    $data = SyncMasterSerializer::serializeProduct(
                        (int)$item['id_product'],
                        $fieldConfig,
                        isset($job['lang_filter']) ? $job['lang_filter'] : '',
                        isset($job['category_filter']) ? $job['category_filter'] : '',
                        false
                    );
                    if ($data) {
                        $data = SyncMasterPriceRule::apply($data, (int)$job['id_connection']);
                        $data['action'] = 'update';
                    }
                    break;

                case self::PHASE_IMAGES:
                    $data = SyncMasterSerializer::serializeImage((int)$item['id_image'], $languages);
                    break;

                case self::PHASE_VERIFICATION:
                    // Comando para que el slave resuelva los enlaces combinación→imagen
                    // que quedaron pendientes durante la fase de productos
                    $data = [
                        'entity' => 'command',
                        'cmd'    => $item['cmd'],
                    ];
                    break;

                default:
                    $data = null;
            }

            if ($data) {
                $serialized[] = $data;
            }
        }

        return $serialized;
    }

    // =========================================================================
    // HELPERS
    // =========================================================================

    /** Valor de un campo de una tabla _lang en cada idioma (ISO) */
    private static function namesByIso($table, $key, $id, $field, $languages)
    {
        $out = [];
        foreach ($languages as $lang) {
            $out[$lang['iso_code']] = (string)Db::getInstance()->getValue(
                'SELECT `' . bqSQL($field) . '` FROM `' . _DB_PREFIX_ . bqSQL($table) . '`
                 WHERE `' . bqSQL($key) . '` = ' . (int)$id . ' AND id_lang = ' . (int)$lang['id_lang']
            );
        }
        return $out;
    }

    private static function getNextPhase($currentPhase, $skipImages = false)
    {
        $phases = self::PHASES;
        if ($skipImages) {
            $phases = array_values(array_diff($phases, [self::PHASE_IMAGES, self::PHASE_VERIFICATION]));
        }
        $idx = array_search($currentPhase, $phases);
        if ($idx === false || $idx >= count($phases) - 1) {
            return null;
        }
        return $phases[$idx + 1];
    }

    private static function calcProgress($job, $currentPhase)
    {
        // Pesos de cada fase sobre el total (suma = 100)
        $phaseWeights = [
            self::PHASE_CATEGORIES    => 5,
            self::PHASE_MANUFACTURERS => 2,
            self::PHASE_ATTRIBUTES    => 3,
            self::PHASE_FEATURES      => 3,
            self::PHASE_PRODUCTS      => 50,
            self::PHASE_IMAGES        => 35,
            self::PHASE_VERIFICATION  => 2,
        ];

        $totalWeight   = array_sum($phaseWeights);
        $doneWeight    = 0;
        $currentWeight = 0;

        foreach (self::PHASES as $phase) {
            if ($phase === $currentPhase) {
                // Progreso dentro de la fase actual usando el total de esa fase
                $phaseTotal = self::countPhaseItems($phase, isset($job['category_filter']) ? $job['category_filter'] : '');
                $total      = max(1, $phaseTotal);
                $done       = min((int)$job['processed_items'], $total);
                $currentWeight = $phaseWeights[$phase] * ($done / $total);
                break;
            }
            $doneWeight += (isset($phaseWeights[$phase]) ? $phaseWeights[$phase] : 0);
        }

        // Nunca devolver 100 aquí (solo cuando done=true); cap a 99
        return min(99, (int)(($doneWeight + $currentWeight) / $totalWeight * 100));
    }

    private static function countPhaseItems($phase, $catFilter = '')
    {
        switch ($phase) {
            case self::PHASE_CATEGORIES:
                return self::countCategories($catFilter);
            case self::PHASE_MANUFACTURERS:
                return self::countManufacturers();
            case self::PHASE_PRODUCTS:
                return self::countProducts($catFilter);
            case self::PHASE_IMAGES:
                return (int)Db::getInstance()->getValue(
                    'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'image`'
                );
            case self::PHASE_VERIFICATION:
                return 1; // un único comando link_comb_images
            default:
                return 10; // attributes/features: tamaño estimado pequeño
        }
    }

    private static function countProducts($categoryFilter = '')
    {
        $catIds = [];
        if (!empty($categoryFilter)) {
            foreach (explode(',', $categoryFilter) as $cid) {
                $cid = (int)$cid;
                if ($cid > 0) {
                    $catIds[] = $cid;
                }
            }
        }
        if (!empty($catIds)) {
            return (int)Db::getInstance()->getValue(
                'SELECT COUNT(DISTINCT p.id_product)
                 FROM `' . _DB_PREFIX_ . 'product` p
                 INNER JOIN `' . _DB_PREFIX_ . 'category_product` cp
                     ON cp.id_product = p.id_product
                 WHERE cp.id_category IN (' . implode(',', $catIds) . ')'
            );
        }
        return (int)Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product`'
        );
    }

    private static function countCategories($categoryFilter = '')
    {
        $catIds = [];
        if (!empty($categoryFilter)) {
            foreach (explode(',', $categoryFilter) as $cid) {
                $cid = (int)$cid;
                if ($cid > 0) {
                    $catIds[] = $cid;
                }
            }
        }
        if (!empty($catIds)) {
            $catIn = implode(',', $catIds);
            return (int)Db::getInstance()->getValue(
                'SELECT COUNT(DISTINCT c.id_category)
                 FROM `' . _DB_PREFIX_ . 'category` c
                 WHERE c.id_category > 2
                   AND (
                     c.id_category IN (' . $catIn . ')
                     OR EXISTS (
                         SELECT 1 FROM `' . _DB_PREFIX_ . 'category` sel
                         WHERE sel.id_category IN (' . $catIn . ')
                           AND c.nleft < sel.nleft
                           AND c.nright > sel.nright
                           AND c.id_category > 2
                     )
                   )'
            );
        }
        return (int)Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'category` WHERE id_category > 2'
        );
    }

    private static function countManufacturers()
    {
        return (int)Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'manufacturer` WHERE active = 1'
        );
    }

    private static function getConnection($idConnection)
    {
        return Db::getInstance()->getRow(
            'SELECT * FROM `' . _DB_PREFIX_ . 'sync_connections`
             WHERE id_connection = ' . (int)$idConnection
        );
    }

    // =========================================================================
    // ESTADO DEL JOB (para el panel AJAX)
    // =========================================================================

    public static function getJobStatus($idJob)
    {
        return Db::getInstance()->getRow(
            'SELECT j.*, c.name AS connection_name
             FROM `' . _DB_PREFIX_ . 'sync_initial_job` j
             LEFT JOIN `' . _DB_PREFIX_ . 'sync_connections` c
                 ON c.id_connection = j.id_connection
             WHERE j.id_job = ' . (int)$idJob
        );
    }

    public static function pauseJob($idJob)
    {
        Db::getInstance()->update('sync_initial_job', [
            'status' => 'paused',
        ], 'id_job = ' . (int)$idJob);
    }

    public static function cancelJob($idJob)
    {
        Db::getInstance()->update('sync_initial_job', [
            'status' => 'failed',
            'error_log' => 'Cancelado manualmente',
        ], 'id_job = ' . (int)$idJob);
    }

    /**
     * Lista de jobs para el panel admin
     */
    public static function getJobsForConnection($idConnection)
    {
        return Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'sync_initial_job`
             WHERE id_connection = ' . (int)$idConnection . '
             ORDER BY date_add DESC
             LIMIT 10'
        );
    }
}
