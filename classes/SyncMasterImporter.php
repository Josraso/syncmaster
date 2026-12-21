<?php
/**
 * SyncMasterImporter
 * Lado HIJA: recibe el payload de la maestra y lo escribe en esta tienda.
 *
 * - ID compartido: réplica exacta, la maestra sobrescribe ese mismo ID sin preguntar.
 * - ID libre: cada producto de la maestra se empareja con uno de la hija (mapa, referencia o EAN13)
 *   y se respeta lo que la hija haya cambiado según la política de cada campo.
 * - Políticas (solo al ACTUALIZAR; un producto nuevo se crea con todo):
 *     always       → siempre manda la maestra
 *     if_untouched → se actualiza solo si en la hija no se ha cambiado desde la última sincronización
 *     never        → no se toca
 * - IVA: el grupo de la maestra se traduce con el mapeo de la conexión (nada de adivinar por porcentaje).
 * - Idiomas: cada idioma de la hija se rellena desde el idioma de la maestra que se haya elegido.
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SyncMasterImporter
{
    /** Código de error: el producto queda retenido (falta un mapeo, etc.) */
    const ERR_HOLD = 'hold';

    private $idConnection;
    private $idMode;
    private $fieldConfig;
    private $connection;
    private $defaultLang;
    /** @var array id_lang de la hija => iso de la maestra ('' = no tocar) */
    private $langTargets = [];

    /** Tipo de cada propiedad simple del producto (para comparar valores) */
    private $propTypes = [];

    private static $sharedIdEntities = ['product', 'category', 'manufacturer'];
    private static $entityTables = ['product' => 'product', 'category' => 'category', 'manufacturer' => 'manufacturer'];

    public function __construct(array $connection, array $fieldConfig)
    {
        $this->connection   = $connection;
        $this->idConnection = (int)$connection['id_connection'];
        $this->idMode       = $connection['id_mode'] === 'shared' ? 'shared' : 'free';
        $this->fieldConfig  = $fieldConfig;
        $this->defaultLang  = (int)Configuration::get('PS_LANG_DEFAULT');
        $this->langTargets  = self::langTargets($connection);
    }

    /**
     * Idioma de la maestra para cada idioma de esta tienda.
     * lang_map (JSON): {"id_lang_hija": "iso_maestra" | ""}. Sin configurar: el mismo ISO.
     */
    public static function langTargets(array $connection)
    {
        $map = json_decode(isset($connection['lang_map']) ? (string)$connection['lang_map'] : '', true);
        $targets = [];
        foreach (Language::getLanguages(false) as $lang) {
            $id = (int)$lang['id_lang'];
            if (is_array($map) && array_key_exists((string)$id, $map)) {
                $targets[$id] = (string)$map[(string)$id];
            } else {
                $targets[$id] = $lang['iso_code'];
            }
        }
        return $targets;
    }

    // =========================================================================
    // ROUTER
    // =========================================================================

    public function import(array $payload)
    {
        $entity = isset($payload['entity']) ? $payload['entity'] : null;
        $action = isset($payload['action']) ? $payload['action'] : 'update';

        try {
            switch ($entity) {
                case 'product':
                    return $this->importProduct($payload, $action);
                case 'category':
                    return $this->importCategory($payload, $action);
                case 'stock':
                    return $this->importStock($payload);
                case 'manufacturer':
                    return $this->importManufacturer($payload);
                case 'attribute_group':
                    return $this->importAttributeGroup($payload);
                case 'feature':
                    return $this->importFeature($payload);
                case 'image':
                    return $this->importImage($payload);
                case 'command':
                    return $this->handleCommand($payload);
                default:
                    return ['success' => false, 'error' => 'Entidad desconocida: ' . $entity];
            }
        } catch (PrestaShopException $e) {
            return ['success' => false, 'error' => 'PrestaShop rechazó los datos: ' . $e->getMessage()];
        }
    }

    public function importBatch(array $items, $phase)
    {
        $results = ['ok' => 0, 'failed' => 0, 'errors' => []];
        foreach ($items as $item) {
            try {
                $result = $this->import($item);
            } catch (Exception $e) {
                $result = ['success' => false, 'error' => $e->getMessage()];
            }
            if (!empty($result['success'])) {
                $results['ok']++;
            } else {
                $results['failed']++;
                $results['errors'][] = (isset($item['entity']) ? $item['entity'] : '?') . ' #'
                    . (isset($item['master_id']) ? $item['master_id'] : (isset($item['id_image']) ? $item['id_image'] : '?'))
                    . ': ' . (isset($result['error']) ? $result['error'] : 'error desconocido');
            }
        }
        return $results;
    }

    // =========================================================================
    // PRODUCTO
    // =========================================================================

    private function importProduct(array $data, $action)
    {
        $masterId = (int)$data['master_id'];

        if ($action === 'delete') {
            return $this->deleteProduct($masterId);
        }

        // ---------- Localizar el producto en esta tienda ----------
        $localId = $this->resolveLocalId('product', $masterId);
        if (!$localId && $this->idMode === 'free') {
            $localId = $this->matchExistingProduct($data);
            if ($localId) {
                $this->saveIdMap('product', $masterId, $localId, null, null);
            }
        }
        $isNew = !$localId;

        // ---------- IVA (antes de tocar nada: si falta el mapeo se retiene) ----------
        $taxSync    = isset($data['tax']) && empty($data['tax']['no_sync']);
        $localTax   = null;
        if ($taxSync) {
            $localTax = $this->resolveTaxGroup($data['tax']);
            if ($localTax === null) {
                return [
                    'success' => false,
                    'hold'    => true,
                    'error'   => 'El grupo de IVA «' . $data['tax']['name'] . '» (' . (float)$data['tax']['rate'] . ' %) de la maestra no tiene equivalencia en esta tienda. '
                        . 'Configúralo en SyncMaster > Conexión > IVA. El producto queda pendiente.',
                ];
            }
        }

        if ($isNew) {
            $product = new Product();
            if ($this->idMode === 'shared') {
                $product->force_id = true;
                $product->id       = $masterId;
            }
        } else {
            $product = new Product($localId);
        }

        $state     = $isNew ? ['hashes' => [], 'protected' => []] : $this->getMapState('product', $masterId);
        $written   = [];
        $protected = [];
        // $hashKey: dónde se guarda lo último escrito; $policyField: el campo de la configuración
        $decide = function ($hashKey, $policyField, $current, $idLang = null) use ($isNew, $state, &$protected) {
            return $this->decide($hashKey, $policyField, $current, $idLang, $isNew, $state, $protected);
        };

        // ---------- Factor de precio (mantener precio final con otro IVA) ----------
        $groupForRate = $localTax !== null ? $localTax : (int)$product->id_tax_rules_group;
        $factor = 1.0;
        if (isset($this->connection['price_mode']) && $this->connection['price_mode'] === 'incl' && isset($data['tax']['rate'])) {
            $rs = SyncMasterVersionCompat::getTaxGroupRate($groupForRate);
            $factor = (1 + (float)$data['tax']['rate'] / 100) / (1 + $rs / 100);
        }

        // ---------- Campos simples ----------
        $scalar = [
            // clave del payload => [propiedad, campo de config, tipo]
            'reference'                => ['reference', 'reference', 's'],
            'supplier_reference'       => ['supplier_reference', 'supplier_reference', 's'],
            'ean13'                    => ['ean13', 'ean13', 's'],
            'upc'                      => ['upc', 'upc', 's'],
            'condition'                => ['condition', 'condition', 's'],
            'visibility'               => ['visibility', 'visibility', 's'],
            'active'                   => ['active', 'active', 'i'],
            'online_only'              => ['online_only', 'online_only', 'i'],
            'available_for_order'      => ['available_for_order', 'available_for_order', 'i'],
            'on_sale'                  => ['on_sale', 'on_sale', 'i'],
            'width'                    => ['width', 'width', 'f'],
            'height'                   => ['height', 'height', 'f'],
            'depth'                    => ['depth', 'depth', 'f'],
            'weight'                   => ['weight', 'weight', 'f'],
            'additional_shipping_cost' => ['additional_shipping_cost', 'add_shipping_cost', 'f'],
            'wholesale_price'          => ['wholesale_price', 'wholesale_price', 'f'],
            'ecotax'                   => ['ecotax', 'ecotax', 'f'],
            'unit_price_ratio'         => ['unit_price_ratio', 'unit_price', 'f'],
            'unity'                    => ['unity', 'unit_price', 's'],
            'customizable'             => ['customizable', 'customizable', 'i'],
            'uploadable_files'         => ['uploadable_files', 'customizable', 'i'],
            'text_fields'              => ['text_fields', 'customizable', 'i'],
            'is_virtual'               => ['is_virtual', 'virtual_products', 'i'],
        ];
        $this->propTypes = ['price' => 'f', 'unit_price' => 'f', 'id_tax_rules_group' => 'i', 'id_manufacturer' => 'i', 'id_supplier' => 'i'];
        foreach ($scalar as $def) {
            $this->propTypes[$def[0]] = $def[2];
        }
        foreach ($scalar as $key => $def) {
            if (!array_key_exists($key, $data) || !property_exists($product, $def[0])) {
                continue;
            }
            if ($decide($def[0], $def[1], self::norm($product->{$def[0]}, $def[2]))) {
                $product->{$def[0]} = $def[2] === 'i' ? (int)$data[$key] : ($def[2] === 'f' ? (float)$data[$key] : (string)$data[$key]);
                $written[$def[0]] = true;
            }
        }
        if (!empty($data['product_type']) && property_exists($product, 'product_type')) {
            $product->product_type = $data['product_type'];
        }

        if (isset($data['price']) && $decide('price', 'price', self::norm($product->price, 'f'))) {
            $product->price = round((float)$data['price'] * $factor, 6);
            $written['price'] = true;
        }
        if (isset($data['unit_price']) && property_exists($product, 'unit_price') && $decide('unit_price', 'unit_price', self::norm($product->unit_price, 'f'))) {
            $product->unit_price = round((float)$data['unit_price'] * $factor, 6);
            $written['unit_price'] = true;
        }

        if ($localTax !== null && $decide('id_tax_rules_group', 'tax_rate', (string)(int)$product->id_tax_rules_group)) {
            $product->id_tax_rules_group = (int)$localTax;
            $written['id_tax_rules_group'] = true;
        }

        if (isset($data['manufacturer']) && $decide('id_manufacturer', 'manufacturer', (string)(int)$product->id_manufacturer)) {
            $product->id_manufacturer = $this->findOrCreateManufacturer($data['manufacturer']['name']);
            $written['id_manufacturer'] = true;
        }
        $newSupplier = null;
        if (isset($data['supplier']) && $decide('id_supplier', 'supplier', (string)(int)$product->id_supplier)) {
            $newSupplier = $this->findOrCreateSupplier($data['supplier']['name']);
            $product->id_supplier = $newSupplier;
            $written['id_supplier'] = true;
        }

        // ---------- Categoría por defecto ----------
        $localCats = null;
        $writeCats = false;
        if (isset($data['categories'])) {
            // Se decide una sola vez, antes de guardar (guardar cambia la categoría por defecto)
            $writeCats = $isNew || $decide('categories', 'categories', $this->snapshot('categories', $product));
            $localCats = [];
            foreach ($data['categories'] as $masterCatId) {
                $lc = $this->resolveLocalId('category', (int)$masterCatId);
                if ($lc) {
                    $localCats[] = $lc;
                }
            }
            $localDefault = isset($data['id_category_default']) ? $this->resolveLocalId('category', (int)$data['id_category_default']) : 0;
            if (!$localDefault && $localCats) {
                $localDefault = $localCats[0];
            }
            if ($writeCats) {
                $product->id_category_default = $localDefault ?: (int)Configuration::get('PS_HOME_CATEGORY');
            }
        } elseif ($isNew) {
            $product->id_category_default = (int)Configuration::get('PS_HOME_CATEGORY');
        }

        // ---------- Textos por idioma ----------
        $textFields = ['name', 'link_rewrite', 'description', 'description_short', 'available_now', 'available_later',
            'meta_title', 'meta_description', 'meta_keywords'];
        $translations = isset($data['translations']) && is_array($data['translations']) ? $data['translations'] : [];
        $defaultIso   = isset($data['default_iso']) ? $data['default_iso'] : '';
        foreach ($textFields as $tf) {
            foreach ($this->langTargets as $idLang => $iso) {
                $trans = ($iso !== '' && isset($translations[$iso])) ? $translations[$iso] : null;
                if ($trans === null || !array_key_exists($tf, $trans)) {
                    continue;
                }
                $current = is_array($product->$tf) && isset($product->{$tf}[$idLang]) ? $product->{$tf}[$idLang] : '';
                if ($decide($tf, $tf, self::norm($current, 's'), $idLang)) {
                    $value = (string)$trans[$tf];
                    if ($tf === 'link_rewrite') {
                        $value = Tools::str2url($value !== '' ? $value : (isset($trans['name']) ? $trans['name'] : ''));
                    }
                    if (!is_array($product->$tf)) {
                        $product->$tf = [];
                    }
                    $product->{$tf}[$idLang] = $value;
                    $written[$tf . '#' . $idLang] = true;
                }
            }
        }
        if ($isNew) {
            // Un producto nuevo necesita nombre y URL en todos los idiomas: los «no tocar» copian el idioma por defecto
            $fallbackTrans = isset($translations[$defaultIso]) ? $translations[$defaultIso] : reset($translations);
            foreach (Language::getLanguages(false) as $lang) {
                $idLang = (int)$lang['id_lang'];
                foreach ($textFields as $tf) {
                    if (!empty($product->{$tf}[$idLang])) {
                        continue;
                    }
                    if (!empty($product->{$tf}[$this->defaultLang])) {
                        $product->{$tf}[$idLang] = $product->{$tf}[$this->defaultLang];
                    } elseif (is_array($fallbackTrans) && !empty($fallbackTrans[$tf])) {
                        $product->{$tf}[$idLang] = $tf === 'link_rewrite' ? Tools::str2url($fallbackTrans[$tf]) : $fallbackTrans[$tf];
                    }
                }
                if (empty($product->link_rewrite[$idLang]) && !empty($product->name[$idLang])) {
                    $product->link_rewrite[$idLang] = Tools::str2url($product->name[$idLang]);
                }
            }
            if (empty($product->name[$this->defaultLang])) {
                return ['success' => false, 'error' => 'El producto llega sin nombre: activa el campo «Nombre» en la maestra.'];
            }
        }

        // ---------- Guardar ----------
        if ($isNew) {
            $saved   = $product->add();
            $localId = (int)$product->id;
            if ($saved && $this->idMode === 'shared' && $localId !== $masterId) {
                Db::getInstance()->delete('product', 'id_product = ' . (int)$localId);
                Db::getInstance()->delete('product_shop', 'id_product = ' . (int)$localId);
                Db::getInstance()->delete('product_lang', 'id_product = ' . (int)$localId);
                return ['success' => false, 'error' => 'No se pudo crear el producto con el ID ' . $masterId . ' (PrestaShop dio el ' . $localId . '). No se ha creado nada.'];
            }
        } else {
            $saved = $product->update();
        }
        if (!$saved || !$localId) {
            return ['success' => false, 'error' => 'PrestaShop no guardó el producto #' . $masterId . ' (revisa que los datos sean válidos en esta tienda).'];
        }

        // ---------- Bloques ----------
        if ($localCats !== null && $writeCats) {
            if (!$localCats) {
                $localCats = [(int)$product->id_category_default];
            }
            if (!in_array((int)$product->id_category_default, $localCats)) {
                $localCats[] = (int)$product->id_category_default;
            }
            $product->updateCategories(array_values(array_unique($localCats)));
            $written['categories'] = true;
        }

        if ($newSupplier) {
            $exists = (int)Db::getInstance()->getValue(
                'SELECT id_product_supplier FROM `' . _DB_PREFIX_ . 'product_supplier`
                 WHERE id_product = ' . (int)$localId . ' AND id_product_attribute = 0 AND id_supplier = ' . (int)$newSupplier
            );
            if (!$exists && method_exists($product, 'addSupplierReference')) {
                $product->addSupplierReference($newSupplier, 0);
            }
        }

        if (isset($data['features']) && ($isNew || $decide('features', 'features', $this->snapshot('features', $product)))) {
            $this->importProductFeatures($localId, $data['features']);
            $written['features'] = true;
        }

        if (isset($data['images']) && ($isNew || $decide('images', 'images', $this->snapshot('images', $product)))) {
            $this->importProductImagesInline($masterId, $localId, $data['images']);
            $written['images'] = true;
        }

        if (isset($data['combinations']) && ($isNew || $decide('attributes', 'attributes', $this->snapshot('attributes', $product)))) {
            try {
                if ($data['combinations']) {
                    $this->importCombinations($product, $data['combinations'], $factor);
                    SyncMasterVersionCompat::setProductTypeCombinations($localId);
                }
                $written['attributes'] = true;
            } catch (Exception $e) {
                SyncMasterLogger::log($this->idConnection, 'combination', $localId, 'import', 'error', 'Combinaciones: ' . $e->getMessage());
            }
        }

        // Stock: siempre manda la maestra
        if (isset($data['stock']['quantity'])) {
            SyncMasterVersionCompat::setProductStock($localId, 0, (int)$data['stock']['quantity']);
        }
        if (isset($data['stock']['out_of_stock'])) {
            StockAvailable::setProductOutOfStock($localId, (int)$data['stock']['out_of_stock']);
        }

        if ($this->hasTags($translations) && ($isNew || $decide('tags', 'tags', $this->snapshot('tags', $product)))) {
            Tag::deleteTagsForProduct($localId);
            foreach ($this->langTargets as $idLang => $iso) {
                if ($iso !== '' && !empty($translations[$iso]['tags'])) {
                    Tag::addTags($idLang, $localId, $translations[$iso]['tags']);
                }
            }
            $written['tags'] = true;
        }

        if (isset($data['accessories']) && ($isNew || $decide('product_accessories', 'product_accessories', $this->snapshot('product_accessories', $product)))) {
            $acc = [];
            foreach ($data['accessories'] as $masterAcc) {
                $la = $this->resolveLocalId('product', (int)$masterAcc);
                if ($la && $la !== $localId) {
                    $acc[] = $la;
                }
            }
            $product->deleteAccessories();
            if ($acc) {
                $product->changeAccessories(array_values(array_unique($acc)));
            }
            $written['product_accessories'] = true;
        }

        if (isset($data['specific_prices']) || !empty($data['specific_prices_off'])) {
            if ($isNew || $decide('discounts', 'discounts', $this->snapshot('discounts', $product))) {
                $this->importSpecificPrices($localId, isset($data['specific_prices']) ? $data['specific_prices'] : [], $factor);
                $written['discounts'] = true;
            }
        }

        // ---------- Guardar estado (hashes de lo escrito, leídos de la BD tal como quedó) ----------
        $fresh  = new Product($localId);
        $hashes = isset($state['hashes']) ? $state['hashes'] : [];
        foreach (array_keys($written) as $key) {
            if (strpos($key, '#') !== false) {
                list($field, $idLang) = explode('#', $key);
                $current = is_array($fresh->$field) && isset($fresh->{$field}[$idLang]) ? $fresh->{$field}[$idLang] : '';
                $hashes[$field][(int)$idLang] = md5(self::norm($current, 's'));
            } else {
                $hashes[$key] = md5($this->snapshot($key, $fresh));
            }
        }
        $prevProtected = isset($state['protected']) ? $state['protected'] : [];
        $writtenFields = [];
        $propToField = ['id_tax_rules_group' => 'tax_rate', 'id_manufacturer' => 'manufacturer', 'id_supplier' => 'supplier'];
        foreach ($scalar as $def) {
            $propToField[$def[0]] = $def[1];
        }
        foreach (array_keys($written) as $k) {
            $base = explode('#', $k);
            $writtenFields[] = isset($propToField[$base[0]]) ? $propToField[$base[0]] : $base[0];
        }
        $newProtected = array_values(array_unique(array_merge(array_diff($prevProtected, $writtenFields), array_keys($protected))));
        $this->saveIdMap('product', $masterId, $localId, $hashes, $newProtected);

        if ($protected) {
            $labels = array_map(['SyncMasterFieldConfig', 'getLabel'], array_keys($protected));
            SyncMasterLogger::log($this->idConnection, 'product', $localId, 'protected', 'warning',
                'No se actualizan porque se cambiaron en esta tienda: ' . implode(', ', $labels));
        }

        return ['success' => true, 'local_id' => $localId, 'master_id' => $masterId, 'protected' => array_keys($protected)];
    }

    /**
     * ¿Se escribe el campo? Producto nuevo: sí. Si no, según la política de la hija.
     */
    private function decide($hashKey, $field, $current, $idLang, $isNew, array $state, array &$protected)
    {
        if ($isNew) {
            return true;
        }
        if (in_array($field, SyncMasterFieldConfig::alwaysFields())) {
            return true;
        }
        $policy = isset($this->fieldConfig[$field]['overwrite_policy']) ? $this->fieldConfig[$field]['overwrite_policy'] : 'always';
        if ($policy === 'never') {
            return false;
        }
        if ($policy !== 'if_untouched') {
            return true;
        }
        $hashes = isset($state['hashes']) ? $state['hashes'] : [];
        if ($idLang !== null) {
            $saved = isset($hashes[$hashKey][(int)$idLang]) ? $hashes[$hashKey][(int)$idLang] : null;
        } else {
            $saved = isset($hashes[$hashKey]) && !is_array($hashes[$hashKey]) ? $hashes[$hashKey] : null;
        }
        if ($saved === null) {
            // Primera vez que se controla este campo: si la hija ya está protegida por un reseteo, manda la maestra
            return true;
        }
        if (md5($current) === $saved) {
            return true;
        }
        $protected[$field] = true;
        return false;
    }

    /** Valor normalizado para comparar */
    private static function norm($value, $type)
    {
        if ($type === 'f') {
            return sprintf('%.6f', (float)$value);
        }
        if ($type === 'i') {
            return (string)(int)$value;
        }
        return trim((string)$value);
    }

    /** Estado actual de un campo «bloque» (o simple) en esta tienda, como cadena comparable */
    private function snapshot($field, Product $product)
    {
        $db = Db::getInstance();
        $id = (int)$product->id;
        switch ($field) {
            case 'categories':
                $rows = $id ? ($db->executeS('SELECT id_category FROM `' . _DB_PREFIX_ . 'category_product` WHERE id_product = ' . $id . ' ORDER BY id_category') ?: []) : [];
                return (int)$product->id_category_default . '|' . implode(',', array_column($rows, 'id_category'));
            case 'features':
                $rows = $id ? ($db->executeS('SELECT id_feature, id_feature_value FROM `' . _DB_PREFIX_ . 'feature_product` WHERE id_product = ' . $id . ' ORDER BY id_feature, id_feature_value') ?: []) : [];
                $out = [];
                foreach ($rows as $r) {
                    $out[] = $r['id_feature'] . ':' . $r['id_feature_value'];
                }
                return implode(',', $out);
            case 'images':
                $rows = $id ? ($db->executeS('SELECT id_image, cover FROM `' . _DB_PREFIX_ . 'image` WHERE id_product = ' . $id . ' ORDER BY id_image') ?: []) : [];
                $out = [];
                foreach ($rows as $r) {
                    $out[] = $r['id_image'] . ((int)$r['cover'] ? '*' : '');
                }
                return implode(',', $out);
            case 'attributes':
                $rows = $id ? ($db->executeS(
                    'SELECT pa.id_product_attribute, pa.reference, pa.ean13, pa.price, pa.weight,
                            GROUP_CONCAT(pac.id_attribute ORDER BY pac.id_attribute) AS attrs
                     FROM `' . _DB_PREFIX_ . 'product_attribute` pa
                     LEFT JOIN `' . _DB_PREFIX_ . 'product_attribute_combination` pac ON pac.id_product_attribute = pa.id_product_attribute
                     WHERE pa.id_product = ' . $id . '
                     GROUP BY pa.id_product_attribute ORDER BY attrs'
                ) ?: []) : [];
                $out = [];
                foreach ($rows as $r) {
                    $out[] = $r['attrs'] . '|' . $r['reference'] . '|' . $r['ean13'] . '|' . sprintf('%.6f', $r['price']) . '|' . sprintf('%.6f', $r['weight']);
                }
                return implode(';', $out);
            case 'tags':
                $rows = $id ? ($db->executeS(
                    'SELECT t.id_lang, t.name FROM `' . _DB_PREFIX_ . 'product_tag` pt
                     INNER JOIN `' . _DB_PREFIX_ . 'tag` t ON t.id_tag = pt.id_tag
                     WHERE pt.id_product = ' . $id . ' ORDER BY t.id_lang, t.name'
                ) ?: []) : [];
                $out = [];
                foreach ($rows as $r) {
                    $out[] = $r['id_lang'] . ':' . $r['name'];
                }
                return implode(',', $out);
            case 'product_accessories':
                $rows = $id ? ($db->executeS('SELECT id_product_2 FROM `' . _DB_PREFIX_ . 'accessory` WHERE id_product_1 = ' . $id . ' ORDER BY id_product_2') ?: []) : [];
                return implode(',', array_column($rows, 'id_product_2'));
            case 'discounts':
                $ids = $this->mappedSpecificPrices($id);
                if (!$ids) {
                    return '';
                }
                $rows = $db->executeS(
                    'SELECT id_product_attribute, id_group, id_country, from_quantity, price, reduction, reduction_type, `from`, `to`
                     FROM `' . _DB_PREFIX_ . 'specific_price` WHERE id_specific_price IN (' . implode(',', $ids) . ') ORDER BY id_specific_price'
                ) ?: [];
                return md5(json_encode($rows));
        }
        if (isset($this->propTypes[$field]) && property_exists($product, $field)) {
            return self::norm($product->$field, $this->propTypes[$field]);
        }
        if (property_exists($product, $field) && !is_array($product->$field)) {
            return self::norm($product->$field, 's');
        }
        return '';
    }

    private function hasTags(array $translations)
    {
        foreach ($translations as $t) {
            if (isset($t['tags'])) {
                return true;
            }
        }
        return false;
    }

    /** ID libre: producto ya existente en la hija con la misma referencia (única) o el mismo EAN13 (único), sin emparejar */
    private function matchExistingProduct(array $data)
    {
        foreach (['reference', 'ean13'] as $field) {
            if (empty($data[$field])) {
                continue;
            }
            $rows = Db::getInstance()->executeS(
                'SELECT id_product FROM `' . _DB_PREFIX_ . 'product`
                 WHERE `' . $field . '` = \'' . pSQL($data[$field]) . '\' LIMIT 2'
            ) ?: [];
            if (count($rows) !== 1) {
                continue;
            }
            $localId = (int)$rows[0]['id_product'];
            $taken = Db::getInstance()->getValue(
                'SELECT master_id FROM `' . _DB_PREFIX_ . 'sync_id_map`
                 WHERE id_connection = ' . $this->idConnection . ' AND entity_type = \'product\' AND local_id = ' . $localId
            );
            if (!$taken) {
                return $localId;
            }
        }
        return 0;
    }

    /** Grupo de IVA de esta tienda para el de la maestra: mapeo de la conexión o mismo nombre exacto. null = sin equivalencia */
    private function resolveTaxGroup(array $tax)
    {
        $masterGroup = (int)$tax['id'];
        if (!$masterGroup) {
            return 0; // sin IVA en la maestra
        }
        $map = json_decode(isset($this->connection['tax_map']) ? (string)$this->connection['tax_map'] : '', true);
        if (is_array($map) && isset($map[(string)$masterGroup]) && (int)$map[(string)$masterGroup] >= 0) {
            return (int)$map[(string)$masterGroup];
        }
        if (!empty($tax['name'])) {
            $id = (int)Db::getInstance()->getValue(
                'SELECT id_tax_rules_group FROM `' . _DB_PREFIX_ . 'tax_rules_group`
                 WHERE LOWER(name) = \'' . pSQL(Tools::strtolower($tax['name'])) . '\' AND active = 1'
            );
            if ($id) {
                return $id;
            }
        }
        return null;
    }

    private function findOrCreateManufacturer($name)
    {
        $name = trim((string)$name);
        if ($name === '') {
            return 0;
        }
        $id = (int)Manufacturer::getIdByName($name);
        if ($id) {
            return $id;
        }
        $mfr = new Manufacturer();
        $mfr->name   = $name;
        $mfr->active = 1;
        return $mfr->add() ? (int)$mfr->id : 0;
    }

    private function findOrCreateSupplier($name)
    {
        $name = trim((string)$name);
        if ($name === '') {
            return 0;
        }
        $id = (int)Supplier::getIdByName($name);
        if ($id) {
            return $id;
        }
        $sup = new Supplier();
        $sup->name   = $name;
        $sup->active = 1;
        return $sup->add() ? (int)$sup->id : 0;
    }

    // =========================================================================
    // COMBINACIONES
    // =========================================================================

    private function importCombinations(Product $product, array $combinations, $factor)
    {
        $db = Db::getInstance();
        $processed = [];

        foreach ($combinations as $combIdx => $comb) {
            try {
                if (empty($comb['attributes'])) {
                    continue;
                }
                $attributeIds = [];
                foreach ($comb['attributes'] as $attr) {
                    $groupNames = $this->namesByLang(isset($attr['group_names']) ? $attr['group_names'] : [], $attr['group_name']);
                    $attrNames  = $this->namesByLang(isset($attr['attr_names']) ? $attr['attr_names'] : [], $attr['attr_name']);
                    $idGroup = SyncMasterVersionCompat::findOrCreateAttributeGroup(
                        $groupNames[$this->defaultLang], $this->defaultLang, $groupNames, !empty($attr['is_color_group'])
                    );
                    if (!$idGroup) {
                        continue;
                    }
                    $idAttr = SyncMasterVersionCompat::findOrCreateAttribute(
                        $idGroup, $attrNames[$this->defaultLang], $this->defaultLang, $attrNames, isset($attr['color']) ? $attr['color'] : ''
                    );
                    if ($idAttr) {
                        $attributeIds[] = $idAttr;
                    }
                }
                $attributeIds = array_values(array_unique(array_filter($attributeIds)));
                if (!$attributeIds) {
                    continue;
                }

                $comb['price'] = round((float)(isset($comb['price']) ? $comb['price'] : 0) * $factor, 6);

                $idPA = SyncMasterVersionCompat::findCombinationByAttributes($product->id, $attributeIds);
                if (!$idPA) {
                    $idPA = SyncMasterVersionCompat::addProductAttributeCompat($product, $comb);
                    if ($idPA) {
                        SyncMasterVersionCompat::addAttributeCombinationsSql($idPA, $attributeIds);
                    }
                } else {
                    SyncMasterVersionCompat::updateProductAttributeSql($idPA, $comb);
                }
                if (!$idPA) {
                    SyncMasterLogger::log($this->idConnection, 'combination', (int)$product->id, 'import', 'error',
                        'No se pudo crear la combinación «' . (isset($comb['reference']) ? $comb['reference'] : '#' . $combIdx) . '»');
                    continue;
                }
                $processed[] = (int)$idPA;

                $masterAttrId = (int)$comb['id_product_attribute'];
                if ($masterAttrId) {
                    $pending = !empty($comb['images']) ? array_map('intval', $comb['images']) : [];
                    $this->saveIdMap('product_attribute', $masterAttrId, $idPA, $pending ? ['master_images' => $pending] : null, null);
                }
                if (isset($comb['quantity'])) {
                    SyncMasterVersionCompat::setProductStock((int)$product->id, (int)$idPA, (int)$comb['quantity']);
                }
                $this->linkCombinationImages($idPA, !empty($comb['images']) ? $comb['images'] : []);
            } catch (Exception $e) {
                SyncMasterLogger::log($this->idConnection, 'combination', (int)$product->id, 'import', 'error',
                    'Combinación ' . (isset($comb['reference']) ? $comb['reference'] : '#' . $combIdx) . ': ' . $e->getMessage());
            }
        }

        if ($processed) {
            $orphans = $db->executeS(
                'SELECT id_product_attribute FROM `' . _DB_PREFIX_ . 'product_attribute`
                 WHERE id_product = ' . (int)$product->id . ' AND id_product_attribute NOT IN (' . implode(',', $processed) . ')'
            ) ?: [];
            foreach ($orphans as $row) {
                $this->deleteProductAttribute((int)$product->id, (int)$row['id_product_attribute']);
            }
        }

        SyncMasterVersionCompat::postProcessCombinations($product);
    }

    /** Nombre en cada idioma de esta tienda según los destinos de idioma */
    private function namesByLang(array $byIso, $fallback)
    {
        $out = [];
        foreach (Language::getLanguages(false) as $lang) {
            $idLang = (int)$lang['id_lang'];
            $iso = isset($this->langTargets[$idLang]) ? $this->langTargets[$idLang] : '';
            $out[$idLang] = ($iso !== '' && !empty($byIso[$iso])) ? $byIso[$iso] : '';
        }
        if ($out[$this->defaultLang] === '') {
            $out[$this->defaultLang] = (string)$fallback;
        }
        foreach ($out as $idLang => $name) {
            if ($name === '') {
                $out[$idLang] = $out[$this->defaultLang];
            }
        }
        return $out;
    }

    private function handleCommand(array $data)
    {
        if (isset($data['cmd']) && $data['cmd'] === 'link_comb_images') {
            $this->resolvePendingCombinationImages();
        }
        return ['success' => true];
    }

    public function resolvePendingCombinationImages()
    {
        $rows = Db::getInstance()->executeS(
            'SELECT local_id, field_hashes FROM `' . _DB_PREFIX_ . 'sync_id_map`
             WHERE id_connection = ' . $this->idConnection . ' AND entity_type = \'product_attribute\' AND field_hashes IS NOT NULL'
        ) ?: [];
        foreach ($rows as $row) {
            $hashes = json_decode($row['field_hashes'], true);
            if (!empty($hashes['master_images'])) {
                $this->linkCombinationImages((int)$row['local_id'], $hashes['master_images']);
            }
        }
    }

    private function deleteProductAttribute($idProduct, $idPA)
    {
        $db = Db::getInstance();
        foreach (['product_attribute_combination', 'product_attribute_image', 'product_attribute_shop'] as $t) {
            $db->delete($t, 'id_product_attribute = ' . (int)$idPA);
        }
        $db->delete('stock_available', 'id_product_attribute = ' . (int)$idPA . ' AND id_product = ' . (int)$idProduct);
        $db->delete('product_attribute', 'id_product_attribute = ' . (int)$idPA);
        $db->delete('sync_id_map', 'id_connection = ' . $this->idConnection . ' AND entity_type = \'product_attribute\' AND local_id = ' . (int)$idPA);
    }

    private function linkCombinationImages($idProductAttribute, array $masterImageIds)
    {
        $db = Db::getInstance();
        $db->delete('product_attribute_image', 'id_product_attribute = ' . (int)$idProductAttribute);
        foreach ($masterImageIds as $masterImgId) {
            $localImgId = $this->resolveLocalId('image', (int)$masterImgId);
            if ($localImgId) {
                $db->insert('product_attribute_image', [
                    'id_product_attribute' => (int)$idProductAttribute,
                    'id_image'             => (int)$localImgId,
                ], false, false, Db::INSERT_IGNORE);
            }
        }
    }

    // =========================================================================
    // IMÁGENES
    // =========================================================================

    private function importProductImagesInline($masterProductId, $localProductId, array $images)
    {
        $masterImgIds = array_map(function ($img) {
            return (int)$img['id_image'];
        }, $images);

        // Las que la maestra ya no tiene se borran (solo las que vinieron de la maestra)
        $mapped = Db::getInstance()->executeS(
            'SELECT m.master_id, m.local_id FROM `' . _DB_PREFIX_ . 'sync_id_map` m
             INNER JOIN `' . _DB_PREFIX_ . 'image` i ON i.id_image = m.local_id
             WHERE m.id_connection = ' . $this->idConnection . ' AND m.entity_type = \'image\' AND i.id_product = ' . (int)$localProductId
        ) ?: [];
        foreach ($mapped as $row) {
            if (!in_array((int)$row['master_id'], $masterImgIds, true)) {
                $img = new Image((int)$row['local_id']);
                if (Validate::isLoadedObject($img)) {
                    $img->delete();
                }
                Db::getInstance()->delete('sync_id_map', 'id_connection = ' . $this->idConnection . ' AND entity_type = \'image\' AND local_id = ' . (int)$row['local_id']);
            }
        }

        foreach ($images as $imgData) {
            $imgData['id_product'] = $masterProductId;
            $this->importImage($imgData);
        }
    }

    /**
     * Importa una imagen o actualiza la que ya existe (portada y leyendas). Nunca duplica.
     */
    private function importImage(array $data)
    {
        $masterImgId = (int)$data['id_image'];
        $url         = isset($data['url']) ? $data['url'] : '';

        $localProductId = $this->resolveLocalId('product', (int)$data['id_product']);
        if (!$localProductId) {
            return ['success' => false, 'error' => 'El producto #' . (int)$data['id_product'] . ' de la imagen aún no está en esta tienda'];
        }

        $existing = $this->resolveLocalId('image', $masterImgId);
        if ($existing) {
            $image = new Image($existing);
            if (Validate::isLoadedObject($image) && (int)$image->id_product === (int)$localProductId) {
                $this->applyImageMeta($image, $data);
                return ['success' => true, 'local_image_id' => $existing, 'skipped' => true];
            }
            Db::getInstance()->delete('sync_id_map', 'id_connection = ' . $this->idConnection . ' AND entity_type = \'image\' AND master_id = ' . $masterImgId);
        }

        if ($url === '') {
            return ['success' => false, 'error' => 'La imagen #' . $masterImgId . ' llega sin URL'];
        }
        $tmpFile = tempnam(_PS_TMP_IMG_DIR_ ?: sys_get_temp_dir(), 'smimg_');
        if (!$this->downloadFile($url, $tmpFile) || !SyncMasterVersionCompat::isRealImage($tmpFile)) {
            @unlink($tmpFile);
            return ['success' => false, 'error' => 'No se pudo descargar una imagen válida de ' . $url];
        }

        $image = new Image();
        $image->id_product = (int)$localProductId;
        $image->position   = Image::getHighestPosition($localProductId) + 1;
        $isCover = !empty($data['is_cover']) || !Image::getCover($localProductId);
        if ($isCover) {
            Image::deleteCover($localProductId);
        }
        $image->cover = $isCover ? 1 : (version_compare(_PS_VERSION_, '1.6.1.0', '<') ? 0 : null);
        $image->legend = $this->legends($data, $localProductId);
        if (!$image->add()) {
            @unlink($tmpFile);
            return ['success' => false, 'error' => 'PrestaShop no creó la imagen del producto #' . $localProductId];
        }

        $base = $image->getPathForCreation();
        if (!$base || !@copy($tmpFile, $base . '.jpg')) {
            @unlink($tmpFile);
            $image->delete();
            return ['success' => false, 'error' => 'No se pudo escribir la imagen en img/p (permisos)'];
        }
        @unlink($tmpFile);
        @chmod($base . '.jpg', 0644);
        SyncMasterVersionCompat::generateImageTypes($base . '.jpg', $base, 'products');

        $this->saveIdMap('image', $masterImgId, (int)$image->id, null, null);
        return ['success' => true, 'local_image_id' => (int)$image->id];
    }

    private function legends(array $data, $localProductId)
    {
        $out = [];
        $name = Db::getInstance()->getValue(
            'SELECT name FROM `' . _DB_PREFIX_ . 'product_lang` WHERE id_product = ' . (int)$localProductId . ' AND id_lang = ' . $this->defaultLang
        );
        foreach ($this->langTargets as $idLang => $iso) {
            $legend = ($iso !== '' && !empty($data['legends'][$iso])) ? $data['legends'][$iso] : '';
            $out[$idLang] = Tools::substr($legend !== '' ? $legend : (string)$name, 0, 128);
        }
        return $out;
    }

    private function applyImageMeta(Image $image, array $data)
    {
        if (!empty($data['is_cover']) && !(int)$image->cover) {
            Image::deleteCover((int)$image->id_product);
            $image->cover = 1;
        }
        if (isset($data['legends'])) {
            $image->legend = $this->legends($data, (int)$image->id_product);
        }
        $image->update();
    }

    // =========================================================================
    // CARACTERÍSTICAS
    // =========================================================================

    private function importProductFeatures($idProduct, array $features)
    {
        $product = new Product($idProduct);
        $product->deleteFeatures();

        foreach ($features as $feature) {
            $langs = isset($feature['langs']) ? $feature['langs'] : [];
            $names = [];
            $values = [];
            foreach ($langs as $iso => $fl) {
                $names[$iso]  = $fl['feature_name'];
                $values[$iso] = $fl['value'];
            }
            $first = reset($langs);
            $nameByLang  = $this->namesByLang($names, $first ? $first['feature_name'] : '');
            $valueByLang = $this->namesByLang($values, $first ? $first['value'] : '');
            if ($nameByLang[$this->defaultLang] === '' || $valueByLang[$this->defaultLang] === '') {
                continue;
            }
            $idFeature = SyncMasterVersionCompat::findOrCreateFeature($nameByLang[$this->defaultLang], $this->defaultLang, $nameByLang);
            $idFV = SyncMasterVersionCompat::findOrCreateFeatureValue($idFeature, $valueByLang[$this->defaultLang], $this->defaultLang, $valueByLang);
            if ($idFeature && $idFV) {
                Db::getInstance()->insert('feature_product', [
                    'id_feature'       => (int)$idFeature,
                    'id_product'       => (int)$idProduct,
                    'id_feature_value' => (int)$idFV,
                ], false, false, Db::INSERT_IGNORE);
            }
        }
    }

    // =========================================================================
    // PRECIOS ESPECIALES
    // =========================================================================

    private function mappedSpecificPrices($localProductId)
    {
        if (!$localProductId) {
            return [];
        }
        $rows = Db::getInstance()->executeS(
            'SELECT m.local_id FROM `' . _DB_PREFIX_ . 'sync_id_map` m
             INNER JOIN `' . _DB_PREFIX_ . 'specific_price` sp ON sp.id_specific_price = m.local_id
             WHERE m.id_connection = ' . $this->idConnection . ' AND m.entity_type = \'specific_price\' AND sp.id_product = ' . (int)$localProductId
        ) ?: [];
        return array_map('intval', array_column($rows, 'local_id'));
    }

    /** Sustituye los precios especiales que vinieron de la maestra; los creados en la hija no se tocan */
    private function importSpecificPrices($localProductId, array $prices, $factor)
    {
        $db = Db::getInstance();
        foreach ($this->mappedSpecificPrices($localProductId) as $idSp) {
            $db->delete('specific_price', 'id_specific_price = ' . (int)$idSp);
        }
        $db->delete('sync_id_map', 'id_connection = ' . $this->idConnection . ' AND entity_type = \'specific_price\'
            AND local_id NOT IN (SELECT id_specific_price FROM `' . _DB_PREFIX_ . 'specific_price`)');

        $idLang = $this->defaultLang;
        foreach ($prices as $p) {
            $idGroup = 0;
            if (!empty($p['group'])) {
                $idGroup = (int)$db->getValue(
                    'SELECT id_group FROM `' . _DB_PREFIX_ . 'group_lang` WHERE name = \'' . pSQL($p['group']) . '\' AND id_lang = ' . (int)$idLang
                );
                if (!$idGroup) {
                    continue; // ese grupo no existe aquí
                }
            }
            $idCountry = 0;
            if (!empty($p['country'])) {
                $idCountry = (int)Country::getByIso($p['country']);
                if (!$idCountry) {
                    continue;
                }
            }
            $idCurrency = !empty($p['currency']) ? (int)Currency::getIdByIsoCode($p['currency']) : 0;
            $idPA = 0;
            if (!empty($p['id_product_attribute'])) {
                $idPA = $this->resolveLocalId('product_attribute', (int)$p['id_product_attribute']);
                if (!$idPA) {
                    continue;
                }
            }
            $sp = new SpecificPrice();
            $sp->id_product = (int)$localProductId;
            $sp->id_product_attribute = $idPA;
            $sp->id_shop = 0;
            $sp->id_shop_group = 0;
            $sp->id_currency = $idCurrency;
            $sp->id_country = $idCountry;
            $sp->id_group = $idGroup;
            $sp->id_customer = 0;
            $sp->id_specific_price_rule = 0;
            if (property_exists($sp, 'id_cart')) {
                $sp->id_cart = 0;
            }
            $sp->from_quantity = max(1, (int)$p['from_quantity']);
            $sp->price = (float)$p['price'] >= 0 ? round((float)$p['price'] * $factor, 6) : -1;
            $sp->reduction_type = $p['reduction_type'] === 'percentage' ? 'percentage' : 'amount';
            $sp->reduction = $sp->reduction_type === 'amount' && empty($p['reduction_tax'])
                ? round((float)$p['reduction'] * $factor, 6) : (float)$p['reduction'];
            if (property_exists($sp, 'reduction_tax')) {
                $sp->reduction_tax = isset($p['reduction_tax']) ? (int)$p['reduction_tax'] : 1;
            }
            $sp->from = $p['from'] ?: '0000-00-00 00:00:00';
            $sp->to   = $p['to'] ?: '0000-00-00 00:00:00';
            try {
                if ($sp->add()) {
                    $this->saveIdMap('specific_price', (int)$p['id'], (int)$sp->id, null, null);
                }
            } catch (Exception $e) {
                SyncMasterLogger::log($this->idConnection, 'specific_price', $localProductId, 'import', 'error', $e->getMessage());
            }
        }
        if (method_exists('SpecificPrice', 'flushCache')) {
            SpecificPrice::flushCache();
        }
    }

    // =========================================================================
    // CATEGORÍA
    // =========================================================================

    private function importCategory(array $data, $action)
    {
        $masterId = (int)$data['master_id'];
        $localId  = $this->resolveLocalId('category', $masterId);

        if ($action === 'delete') {
            if ($localId && !in_array($localId, [(int)Configuration::get('PS_HOME_CATEGORY'), (int)Configuration::get('PS_ROOT_CATEGORY')])) {
                $cat = new Category($localId);
                if (Validate::isLoadedObject($cat)) {
                    $cat->delete();
                }
            }
            Db::getInstance()->delete('sync_id_map', 'id_connection = ' . $this->idConnection . ' AND entity_type = \'category\' AND master_id = ' . $masterId);
            return ['success' => true];
        }

        // Padre: la raíz/inicio de la maestra es el inicio de esta tienda
        $masterParentId = (int)$data['id_parent'];
        $home = (int)Configuration::get('PS_HOME_CATEGORY');
        $localParent = $masterParentId > 2 ? $this->resolveLocalId('category', $masterParentId) : 0;
        if (!$localParent) {
            $localParent = $home;
        }

        // ID libre: si no está emparejada, buscar una con el mismo nombre bajo el mismo padre
        if (!$localId && $this->idMode === 'free') {
            $name = $this->valueForLang($data['translations'], $this->defaultLang, 'name', isset($data['name']) ? $data['name'] : '');
            if ($name !== '') {
                $localId = (int)Db::getInstance()->getValue(
                    'SELECT c.id_category FROM `' . _DB_PREFIX_ . 'category` c
                     INNER JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON cl.id_category = c.id_category AND cl.id_lang = ' . $this->defaultLang . '
                     WHERE c.id_parent = ' . (int)$localParent . ' AND cl.name = \'' . pSQL($name) . '\''
                );
            }
        }
        $isNew = !$localId;

        if ($isNew) {
            $category = new Category();
            if ($this->idMode === 'shared') {
                $category->force_id = true;
                $category->id = $masterId;
            }
        } else {
            $category = new Category($localId);
        }
        $category->id_parent = $localParent;
        $category->active = (int)$data['active'];

        foreach (['name', 'description', 'link_rewrite', 'meta_title', 'meta_description', 'meta_keywords'] as $field) {
            foreach ($this->langTargets as $idLang => $iso) {
                if ($iso === '' || !isset($data['translations'][$iso][$field])) {
                    continue;
                }
                $value = (string)$data['translations'][$iso][$field];
                if ($field === 'link_rewrite') {
                    $value = Tools::str2url($value !== '' ? $value : (string)$data['translations'][$iso]['name']);
                }
                if (!is_array($category->$field)) {
                    $category->$field = [];
                }
                $category->{$field}[$idLang] = $value;
            }
        }
        if ($isNew) {
            foreach (Language::getLanguages(false) as $lang) {
                $idLang = (int)$lang['id_lang'];
                foreach (['name', 'link_rewrite'] as $field) {
                    if (empty($category->{$field}[$idLang])) {
                        $category->{$field}[$idLang] = !empty($category->{$field}[$this->defaultLang])
                            ? $category->{$field}[$this->defaultLang]
                            : ($field === 'name' ? (string)$data['name'] : Tools::str2url((string)$data['name']));
                    }
                }
            }
        }

        $saved   = $isNew ? $category->add() : $category->update();
        $localId = (int)$category->id;
        if (!$saved || !$localId) {
            return ['success' => false, 'error' => 'PrestaShop no guardó la categoría #' . $masterId];
        }

        $state = $this->getMapState('category', $masterId);
        $hashes = $state['hashes'];
        if (!empty($data['image_url']) && (empty($hashes['image']) || $hashes['image'] !== $data['image_hash'])) {
            if ($this->downloadCategoryImage($localId, $data['image_url'], isset($data['thumb_url']) ? $data['thumb_url'] : '')) {
                $hashes['image'] = $data['image_hash'];
            }
        }
        $this->saveIdMap('category', $masterId, $localId, $hashes, null);

        return ['success' => true, 'local_id' => $localId];
    }

    private function valueForLang($translations, $idLang, $field, $fallback)
    {
        $iso = isset($this->langTargets[$idLang]) ? $this->langTargets[$idLang] : '';
        if ($iso !== '' && !empty($translations[$iso][$field])) {
            return (string)$translations[$iso][$field];
        }
        return (string)$fallback;
    }

    /** Imagen de categoría con sus tamaños y, en PS 8+, la miniatura (ID_thumb.jpg) que usan subcategorías y menú */
    private function downloadCategoryImage($idCategory, $url, $thumbUrl)
    {
        $dest = _PS_CAT_IMG_DIR_ . (int)$idCategory . '.jpg';
        $tmp  = $dest . '.tmp';
        if (!$this->downloadFile($url, $tmp) || !SyncMasterVersionCompat::isRealImage($tmp)) {
            @unlink($tmp);
            return false;
        }
        @rename($tmp, $dest);
        SyncMasterVersionCompat::generateImageTypes($dest, _PS_CAT_IMG_DIR_ . (int)$idCategory, 'categories');

        if (SyncMasterVersionCompat::isPS8Plus()) {
            $thumb = _PS_CAT_IMG_DIR_ . (int)$idCategory . '_thumb.jpg';
            $ok = false;
            if ($thumbUrl) {
                $ok = $this->downloadFile($thumbUrl, $thumb . '.tmp') && SyncMasterVersionCompat::isRealImage($thumb . '.tmp');
                if ($ok) {
                    @rename($thumb . '.tmp', $thumb);
                } else {
                    @unlink($thumb . '.tmp');
                }
            }
            if (!$ok) {
                @copy($dest, $thumb);
            }
            SyncMasterVersionCompat::generateImageTypes($thumb, _PS_CAT_IMG_DIR_ . (int)$idCategory . '_thumb', 'categories');
        }
        return true;
    }

    // =========================================================================
    // STOCK
    // =========================================================================

    private function importStock(array $data)
    {
        $localId = $this->resolveLocalId('product', (int)$data['master_id']);
        if (!$localId) {
            return ['success' => true, 'skipped' => true]; // aún no está en esta tienda
        }
        $localAttrId = 0;
        if ((int)$data['id_product_attribute']) {
            $localAttrId = $this->resolveLocalId('product_attribute', (int)$data['id_product_attribute']);
            if (!$localAttrId) {
                return ['success' => true, 'skipped' => true];
            }
        }
        SyncMasterVersionCompat::setProductStock($localId, $localAttrId, (int)$data['quantity']);
        return ['success' => true];
    }

    // =========================================================================
    // FABRICANTES, ATRIBUTOS Y CARACTERÍSTICAS (carga inicial)
    // =========================================================================

    private function importManufacturer(array $data)
    {
        $masterId = (int)$data['master_id'];
        $localId  = $this->resolveLocalId('manufacturer', $masterId);
        if (!$localId && $this->idMode === 'free') {
            $localId = (int)Manufacturer::getIdByName($data['name']);
        }

        $mfr = $localId ? new Manufacturer($localId) : new Manufacturer();
        if (!$localId && $this->idMode === 'shared') {
            $mfr->force_id = true;
            $mfr->id = $masterId;
        }
        $mfr->name   = $data['name'];
        $mfr->active = 1;
        if (!$localId) {
            foreach (Language::getLanguages(false) as $lang) {
                $mfr->description[(int)$lang['id_lang']] = isset($data['description']) ? (string)$data['description'] : '';
            }
        }
        $saved   = $localId ? $mfr->update() : $mfr->add();
        $localId = (int)$mfr->id;
        if ($saved && $localId) {
            $this->saveIdMap('manufacturer', $masterId, $localId, null, null);
        }
        return ['success' => (bool)$saved, 'error' => $saved ? null : 'PrestaShop no guardó la marca «' . $data['name'] . '»'];
    }

    private function importAttributeGroup(array $data)
    {
        $groupNames = $this->namesByLang(isset($data['names']) ? $data['names'] : [], $data['name']);
        $localId = $this->resolveLocalId('attribute_group', (int)$data['master_id']);
        if (!$localId) {
            $localId = SyncMasterVersionCompat::findOrCreateAttributeGroup($groupNames[$this->defaultLang], $this->defaultLang, $groupNames, !empty($data['is_color']));
            $this->saveIdMap('attribute_group', (int)$data['master_id'], $localId, null, null);
        }
        foreach (isset($data['attributes']) ? $data['attributes'] : [] as $attr) {
            if ($this->resolveLocalId('attribute', (int)$attr['id_attribute'])) {
                continue;
            }
            $names = $this->namesByLang(isset($attr['names']) ? $attr['names'] : [], $attr['name']);
            $localAttr = SyncMasterVersionCompat::findOrCreateAttribute($localId, $names[$this->defaultLang], $this->defaultLang, $names, isset($attr['color']) ? $attr['color'] : '');
            $this->saveIdMap('attribute', (int)$attr['id_attribute'], $localAttr, null, null);
        }
        return ['success' => (bool)$localId];
    }

    private function importFeature(array $data)
    {
        $names = $this->namesByLang(isset($data['names']) ? $data['names'] : [], $data['name']);
        $localId = $this->resolveLocalId('feature', (int)$data['master_id']);
        if (!$localId) {
            $localId = SyncMasterVersionCompat::findOrCreateFeature($names[$this->defaultLang], $this->defaultLang, $names);
            $this->saveIdMap('feature', (int)$data['master_id'], $localId, null, null);
        }
        foreach (isset($data['values']) ? $data['values'] : [] as $fv) {
            if ($this->resolveLocalId('feature_value', (int)$fv['id_feature_value'])) {
                continue;
            }
            $values = $this->namesByLang(isset($fv['values']) ? $fv['values'] : [], $fv['value']);
            $localFv = SyncMasterVersionCompat::findOrCreateFeatureValue($localId, $values[$this->defaultLang], $this->defaultLang, $values);
            $this->saveIdMap('feature_value', (int)$fv['id_feature_value'], $localFv, null, null);
        }
        return ['success' => (bool)$localId];
    }

    // =========================================================================
    // BORRADO DE PRODUCTO (ID compartido: ese ID; ID libre: el emparejado)
    // =========================================================================

    private function deleteProduct($masterId)
    {
        $localId = $this->resolveLocalId('product', $masterId);
        if ($localId) {
            $product = new Product($localId);
            if (Validate::isLoadedObject($product)) {
                $product->delete();
            }
        }
        $db = Db::getInstance();
        if ($localId) {
            $db->execute(
                'DELETE m FROM `' . _DB_PREFIX_ . 'sync_id_map` m
                 LEFT JOIN `' . _DB_PREFIX_ . 'image` i ON i.id_image = m.local_id
                 WHERE m.id_connection = ' . $this->idConnection . ' AND m.entity_type = \'image\' AND i.id_image IS NULL'
            );
        }
        $db->delete('sync_id_map', 'id_connection = ' . $this->idConnection . ' AND entity_type = \'product\' AND master_id = ' . (int)$masterId);
        return ['success' => true, 'deleted' => (bool)$localId];
    }

    // =========================================================================
    // MAPA DE IDs Y ESTADO
    // =========================================================================

    /** ID local. En ID compartido, producto/categoría/marca tienen el mismo ID (si existe aquí) */
    private function resolveLocalId($entityType, $masterId)
    {
        $masterId = (int)$masterId;
        if ($this->idMode === 'shared' && in_array($entityType, self::$sharedIdEntities, true)) {
            $table = self::$entityTables[$entityType];
            $exists = (int)Db::getInstance()->getValue(
                'SELECT `id_' . $table . '` FROM `' . _DB_PREFIX_ . $table . '` WHERE `id_' . $table . '` = ' . $masterId
            );
            return $exists ? $masterId : 0;
        }

        $localId = (int)Db::getInstance()->getValue(
            'SELECT local_id FROM `' . _DB_PREFIX_ . 'sync_id_map`
             WHERE id_connection = ' . $this->idConnection . '
               AND entity_type = \'' . pSQL($entityType) . '\' AND master_id = ' . $masterId
        );
        if (!$localId) {
            return 0;
        }
        if (isset(self::$entityTables[$entityType])) {
            $table = self::$entityTables[$entityType];
            $exists = (int)Db::getInstance()->getValue(
                'SELECT `id_' . $table . '` FROM `' . _DB_PREFIX_ . $table . '` WHERE `id_' . $table . '` = ' . $localId
            );
            if (!$exists) {
                // Se borró a mano en la hija: se olvida el emparejamiento y se vuelve a crear
                Db::getInstance()->delete('sync_id_map', 'id_connection = ' . $this->idConnection
                    . ' AND entity_type = \'' . pSQL($entityType) . '\' AND master_id = ' . $masterId);
                return 0;
            }
        }
        return $localId;
    }

    private function getMapState($entityType, $masterId)
    {
        $row = Db::getInstance()->getRow(
            'SELECT field_hashes, protected_fields FROM `' . _DB_PREFIX_ . 'sync_id_map`
             WHERE id_connection = ' . $this->idConnection . '
               AND entity_type = \'' . pSQL($entityType) . '\' AND master_id = ' . (int)$masterId
        );
        $hashes = $row && $row['field_hashes'] ? json_decode($row['field_hashes'], true) : [];
        $prot   = $row && !empty($row['protected_fields']) ? json_decode($row['protected_fields'], true) : [];
        return ['hashes' => is_array($hashes) ? $hashes : [], 'protected' => is_array($prot) ? $prot : []];
    }

    /** Guarda el emparejamiento (también en ID compartido: así se sabe qué vino de la maestra) */
    private function saveIdMap($entityType, $masterId, $localId, $hashes, $protected)
    {
        $db = Db::getInstance();
        $existing = (int)$db->getValue(
            'SELECT id_map FROM `' . _DB_PREFIX_ . 'sync_id_map`
             WHERE id_connection = ' . $this->idConnection . '
               AND entity_type = \'' . pSQL($entityType) . '\' AND master_id = ' . (int)$masterId
        );
        $data = [
            'id_connection' => $this->idConnection,
            'entity_type'   => pSQL($entityType),
            'master_id'     => (int)$masterId,
            'local_id'      => (int)$localId,
            'last_sync'     => date('Y-m-d H:i:s'),
        ];
        if ($hashes !== null) {
            $data['field_hashes'] = pSQL(json_encode($hashes), true);
        }
        if ($protected !== null) {
            $data['protected_fields'] = $protected ? pSQL(json_encode(array_values($protected))) : '';
        }
        if ($existing) {
            $db->update('sync_id_map', $data, 'id_map = ' . $existing);
        } else {
            $db->insert('sync_id_map', $data);
        }
    }

    /**
     * Quitar la protección: se acepta lo que haya ahora como «sin tocar», así la próxima
     * sincronización de la maestra vuelve a escribir esos campos.
     */
    public static function resetProtection($idConnection, $masterId, $field = null)
    {
        $row = Db::getInstance()->getRow(
            'SELECT id_map, local_id, field_hashes, protected_fields FROM `' . _DB_PREFIX_ . 'sync_id_map`
             WHERE id_connection = ' . (int)$idConnection . ' AND entity_type = \'product\' AND master_id = ' . (int)$masterId
        );
        if (!$row) {
            return false;
        }
        $hashes = json_decode((string)$row['field_hashes'], true) ?: [];
        $prot   = json_decode((string)$row['protected_fields'], true) ?: [];
        $fields = $field ? [$field] : $prot;
        $keys = [
            'tax_rate' => ['id_tax_rules_group'], 'manufacturer' => ['id_manufacturer'], 'supplier' => ['id_supplier'],
            'add_shipping_cost' => ['additional_shipping_cost'], 'unit_price' => ['unit_price_ratio', 'unity', 'unit_price'],
            'customizable' => ['customizable', 'uploadable_files', 'text_fields'], 'virtual_products' => ['is_virtual'],
        ];
        foreach ($fields as $f) {
            foreach (isset($keys[$f]) ? $keys[$f] : [$f] as $k) {
                unset($hashes[$k]); // sin hash guardado → la próxima vez manda la maestra
            }
        }
        $prot = array_values(array_diff($prot, $fields));
        return Db::getInstance()->update('sync_id_map', [
            'field_hashes'     => pSQL(json_encode($hashes), true),
            'protected_fields' => $prot ? pSQL(json_encode($prot)) : '',
        ], 'id_map = ' . (int)$row['id_map']);
    }

    // =========================================================================
    // HTTP
    // =========================================================================

    private function downloadFile($url, $dest)
    {
        if (!extension_loaded('curl')) {
            return (bool)@copy($url, $dest);
        }
        $fp = @fopen($dest, 'wb');
        if (!$fp) {
            return false;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT      => 'SyncMaster/2.0',
        ]);
        $ok   = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);
        return $ok && $code === 200;
    }
}
