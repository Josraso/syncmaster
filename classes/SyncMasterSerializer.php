<?php
/**
 * SyncMasterSerializer
 * Convierte las entidades de la tienda MAESTRA a un JSON normalizado.
 * Compatible PS 1.6 → 9
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SyncMasterSerializer
{
    const PAYLOAD_VERSION = '2.0';

    // =========================================================================
    // PRODUCTO
    // =========================================================================

    /**
     * @param int    $idProduct
     * @param array  $fieldConfig  config de la conexión (sync_field_config)
     * @param string $langFilter   CSV de ISO a enviar (vacío = todos)
     * @param string $catFilter    CSV de categorías permitidas
     * @param bool   $withImages   false en la carga inicial (las imágenes van en su propia fase)
     */
    public static function serializeProduct($idProduct, array $fieldConfig = [], $langFilter = '', $catFilter = '', $withImages = true)
    {
        $idLang    = SyncMasterVersionCompat::getDefaultLangId();
        $languages = SyncMasterVersionCompat::getSyncLanguages($langFilter);

        $product = new Product((int)$idProduct, true, $idLang);
        if (!Validate::isLoadedObject($product)) {
            return null;
        }

        $data = [
            'sync_version' => self::PAYLOAD_VERSION,
            'entity'       => 'product',
            'master_id'    => (int)$idProduct,
            'default_iso'  => Language::getIsoById($idLang),
            'timestamp'    => date('c'),
        ];

        foreach (['reference', 'supplier_reference', 'ean13', 'upc', 'condition', 'visibility'] as $f) {
            if (self::fieldEnabled($f, $fieldConfig)) {
                $data[$f] = (string)$product->$f;
            }
        }
        foreach (['active', 'online_only', 'available_for_order', 'on_sale'] as $f) {
            if (self::fieldEnabled($f, $fieldConfig)) {
                $data[$f] = (int)(bool)$product->$f;
            }
        }
        if (isset($product->product_type) && $product->product_type) {
            $data['product_type'] = $product->product_type;
        }
        foreach (['width', 'height', 'depth', 'weight'] as $f) {
            if (self::fieldEnabled($f, $fieldConfig)) {
                $data[$f] = (float)$product->$f;
            }
        }

        // Precios (sin IVA; el precio base se lee de la BD para no arrastrar descuentos)
        if (self::fieldEnabled('price', $fieldConfig)) {
            $data['price'] = (float)Db::getInstance()->getValue(
                'SELECT price FROM `' . _DB_PREFIX_ . 'product_shop`
                 WHERE id_product = ' . (int)$idProduct . ' AND id_shop = ' . (int)SyncMasterVersionCompat::getShopId()
            );
            if (!$data['price']) {
                $data['price'] = (float)Db::getInstance()->getValue(
                    'SELECT price FROM `' . _DB_PREFIX_ . 'product` WHERE id_product = ' . (int)$idProduct
                );
            }
        }
        if (self::fieldEnabled('wholesale_price', $fieldConfig)) {
            $data['wholesale_price'] = (float)$product->wholesale_price;
        }
        if (self::fieldEnabled('ecotax', $fieldConfig)) {
            $data['ecotax'] = (float)$product->ecotax;
        }
        if (self::fieldEnabled('unit_price', $fieldConfig)) {
            $data['unit_price_ratio'] = (float)$product->unit_price_ratio;
            if (property_exists($product, 'unit_price')) {
                $data['unit_price'] = (float)$product->unit_price;
            }
            $data['unity'] = (string)$product->unity;
        }
        if (self::fieldEnabled('add_shipping_cost', $fieldConfig)) {
            $data['additional_shipping_cost'] = (float)$product->additional_shipping_cost;
        }
        // Grupo de IVA: id, nombre y porcentaje en el país de la maestra (la hija lo mapea)
        $data['tax'] = [
            'id'   => (int)$product->id_tax_rules_group,
            'name' => (string)Db::getInstance()->getValue(
                'SELECT name FROM `' . _DB_PREFIX_ . 'tax_rules_group` WHERE id_tax_rules_group = ' . (int)$product->id_tax_rules_group
            ),
            'rate' => SyncMasterVersionCompat::getTaxGroupRate((int)$product->id_tax_rules_group),
        ];
        if (!self::fieldEnabled('tax_rate', $fieldConfig)) {
            $data['tax']['no_sync'] = true; // solo informativo (para el modo «mantener precio final»)
        }

        if (self::fieldEnabled('manufacturer', $fieldConfig)) {
            $data['manufacturer'] = [
                'id'   => (int)$product->id_manufacturer,
                'name' => $product->id_manufacturer ? (string)Manufacturer::getNameById((int)$product->id_manufacturer) : '',
            ];
        }
        if (self::fieldEnabled('supplier', $fieldConfig)) {
            $data['supplier'] = [
                'id'   => (int)$product->id_supplier,
                'name' => $product->id_supplier ? (string)Supplier::getNameById((int)$product->id_supplier) : '',
            ];
        }

        // Textos por idioma (ISO)
        $textFields = ['name', 'description', 'description_short', 'available_now', 'available_later',
            'meta_title', 'meta_description', 'meta_keywords', 'link_rewrite'];
        $tagsByLang = self::fieldEnabled('tags', $fieldConfig) ? (Tag::getProductTags((int)$idProduct) ?: []) : null;
        $translations = [];
        foreach ($languages as $lang) {
            $productLang = new Product((int)$idProduct, false, (int)$lang['id_lang']);
            $trans = [];
            foreach ($textFields as $tf) {
                if (self::fieldEnabled($tf, $fieldConfig)) {
                    $trans[$tf] = (string)$productLang->$tf;
                }
            }
            if ($tagsByLang !== null) {
                $trans['tags'] = isset($tagsByLang[(int)$lang['id_lang']]) ? array_values($tagsByLang[(int)$lang['id_lang']]) : [];
            }
            if ($trans) {
                $translations[$lang['iso_code']] = $trans;
            }
        }
        if ($translations) {
            $data['translations'] = $translations;
        }

        // Categorías
        if (self::fieldEnabled('categories', $fieldConfig)) {
            $cats = array_map('intval', SyncMasterVersionCompat::getProductCategories($idProduct));
            if (!empty($catFilter)) {
                $allowed = array_filter(array_map('intval', explode(',', $catFilter)));
                $cats = array_values(array_filter($cats, function ($cid) use ($allowed) {
                    return in_array($cid, $allowed);
                }));
            }
            $data['categories'] = $cats;
            $defaultCat = (int)$product->id_category_default;
            if (!empty($cats) && !in_array($defaultCat, $cats)) {
                $defaultCat = $cats[0];
            }
            $data['id_category_default'] = $defaultCat;
        }

        // Características (con nombre y valor en cada idioma)
        if (self::fieldEnabled('features', $fieldConfig)) {
            $serialized = [];
            foreach (SyncMasterVersionCompat::getProductFeatures($idProduct, $idLang) as $feature) {
                $langs = [];
                foreach ($languages as $lang) {
                    $row = Db::getInstance()->getRow(
                        'SELECT fvl.value, fl.name AS feature_name
                         FROM `' . _DB_PREFIX_ . 'feature_value_lang` fvl
                         LEFT JOIN `' . _DB_PREFIX_ . 'feature_lang` fl
                             ON fl.id_feature = ' . (int)$feature['id_feature'] . ' AND fl.id_lang = ' . (int)$lang['id_lang'] . '
                         WHERE fvl.id_feature_value = ' . (int)$feature['id_feature_value'] . '
                           AND fvl.id_lang = ' . (int)$lang['id_lang']
                    );
                    if ($row) {
                        $langs[$lang['iso_code']] = ['feature_name' => $row['feature_name'], 'value' => $row['value']];
                    }
                }
                $serialized[] = [
                    'id_feature'       => (int)$feature['id_feature'],
                    'id_feature_value' => (int)$feature['id_feature_value'],
                    'langs'            => $langs,
                ];
            }
            $data['features'] = $serialized;
        }

        if (self::fieldEnabled('attributes', $fieldConfig)) {
            $data['combinations'] = self::serializeCombinations($idProduct, $idLang, $languages);
        }

        if ($withImages && self::fieldEnabled('images', $fieldConfig)) {
            $data['images'] = self::serializeImages($idProduct, $languages);
        }

        if (self::fieldEnabled('quantity', $fieldConfig)) {
            $data['stock'] = ['quantity' => SyncMasterVersionCompat::getProductStock($idProduct, 0)];
        }
        if (self::fieldEnabled('out_of_stock', $fieldConfig)) {
            $data['stock']['out_of_stock'] = (int)SyncMasterVersionCompat::getProductOutOfStock($idProduct);
        }

        if (self::fieldEnabled('virtual_products', $fieldConfig)) {
            $data['is_virtual'] = (int)(bool)$product->is_virtual;
        }

        if (self::fieldEnabled('product_accessories', $fieldConfig)) {
            $accessories = Db::getInstance()->executeS(
                'SELECT id_product_2 FROM `' . _DB_PREFIX_ . 'accessory` WHERE id_product_1 = ' . (int)$idProduct
            ) ?: [];
            $data['accessories'] = array_map('intval', array_column($accessories, 'id_product_2'));
        }

        if (self::fieldEnabled('customizable', $fieldConfig)) {
            $data['customizable']     = (int)$product->customizable;
            $data['uploadable_files'] = (int)$product->uploadable_files;
            $data['text_fields']      = (int)$product->text_fields;
        }

        // Precios especiales: si la casilla está desactivada, la hija borra los que recibió antes
        if (self::fieldEnabled('discounts', $fieldConfig)) {
            $data['specific_prices'] = self::serializeSpecificPrices($idProduct);
        } else {
            $data['specific_prices_off'] = true;
        }

        return $data;
    }

    // =========================================================================
    // COMBINACIONES
    // =========================================================================

    private static function serializeCombinations($idProduct, $idLang, $languages)
    {
        $combinations = SyncMasterVersionCompat::getProductCombinations($idProduct, $idLang);
        if (empty($combinations)) {
            return [];
        }

        $result = [];
        $seen   = [];
        foreach ($combinations as $comb) {
            $idComb = (int)$comb['id_product_attribute'];
            if (isset($seen[$idComb])) {
                continue;
            }
            $seen[$idComb] = true;

            $combData = [
                'id_product_attribute' => $idComb,
                'reference'  => isset($comb['reference']) ? $comb['reference'] : '',
                'ean13'      => isset($comb['ean13']) ? $comb['ean13'] : '',
                'upc'        => isset($comb['upc']) ? $comb['upc'] : '',
                'price'      => (float)(isset($comb['price']) ? $comb['price'] : 0),
                'weight'     => (float)(isset($comb['weight']) ? $comb['weight'] : 0),
                'is_default' => !empty($comb['default_on']),
                'quantity'   => SyncMasterVersionCompat::getProductStock($idProduct, $idComb),
                'attributes' => [],
            ];

            $attrs = Db::getInstance()->executeS(
                'SELECT a.id_attribute, ag.id_attribute_group, al.name AS attr_name, agl.name AS group_name,
                        ag.is_color_group, a.color
                 FROM `' . _DB_PREFIX_ . 'product_attribute_combination` pac
                 INNER JOIN `' . _DB_PREFIX_ . 'attribute` a ON a.id_attribute = pac.id_attribute
                 INNER JOIN `' . _DB_PREFIX_ . 'attribute_group` ag ON ag.id_attribute_group = a.id_attribute_group
                 LEFT JOIN `' . _DB_PREFIX_ . 'attribute_lang` al ON al.id_attribute = a.id_attribute AND al.id_lang = ' . (int)$idLang . '
                 LEFT JOIN `' . _DB_PREFIX_ . 'attribute_group_lang` agl ON agl.id_attribute_group = ag.id_attribute_group AND agl.id_lang = ' . (int)$idLang . '
                 WHERE pac.id_product_attribute = ' . (int)$idComb
            ) ?: [];

            foreach ($attrs as $attr) {
                $groupNames = [];
                $attrNames  = [];
                foreach ($languages as $lang) {
                    $groupNames[$lang['iso_code']] = (string)Db::getInstance()->getValue(
                        'SELECT name FROM `' . _DB_PREFIX_ . 'attribute_group_lang`
                         WHERE id_attribute_group = ' . (int)$attr['id_attribute_group'] . ' AND id_lang = ' . (int)$lang['id_lang']
                    );
                    $attrNames[$lang['iso_code']] = (string)Db::getInstance()->getValue(
                        'SELECT name FROM `' . _DB_PREFIX_ . 'attribute_lang`
                         WHERE id_attribute = ' . (int)$attr['id_attribute'] . ' AND id_lang = ' . (int)$lang['id_lang']
                    );
                }
                $combData['attributes'][] = [
                    'id_attribute_group' => (int)$attr['id_attribute_group'],
                    'id_attribute'       => (int)$attr['id_attribute'],
                    'group_name'         => $attr['group_name'],
                    'attr_name'          => $attr['attr_name'],
                    'group_names'        => $groupNames,
                    'attr_names'         => $attrNames,
                    'is_color_group'     => (bool)$attr['is_color_group'],
                    'color'              => $attr['color'],
                ];
            }

            $combImages = Db::getInstance()->executeS(
                'SELECT id_image FROM `' . _DB_PREFIX_ . 'product_attribute_image` WHERE id_product_attribute = ' . (int)$idComb
            ) ?: [];
            $combData['images'] = array_map('intval', array_column($combImages, 'id_image'));

            $result[] = $combData;
        }
        return $result;
    }

    // =========================================================================
    // IMÁGENES
    // =========================================================================

    private static function serializeImages($idProduct, $languages)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT id_image, position, cover FROM `' . _DB_PREFIX_ . 'image`
             WHERE id_product = ' . (int)$idProduct . ' ORDER BY position ASC'
        ) ?: [];
        $result = [];
        foreach ($rows as $img) {
            $item = self::serializeImage((int)$img['id_image'], $languages);
            if ($item) {
                $result[] = $item;
            }
        }
        return $result;
    }

    /** Una imagen: URL del original (también con carpetas antiguas), portada, posición y leyendas */
    public static function serializeImage($idImage, $languages = null)
    {
        $image = new Image((int)$idImage);
        if (!Validate::isLoadedObject($image)) {
            return null;
        }
        if ($languages === null) {
            $languages = SyncMasterVersionCompat::getSyncLanguages('');
        }
        $legends = [];
        foreach ($languages as $lang) {
            $legends[$lang['iso_code']] = (string)Db::getInstance()->getValue(
                'SELECT legend FROM `' . _DB_PREFIX_ . 'image_lang` WHERE id_image = ' . (int)$idImage . ' AND id_lang = ' . (int)$lang['id_lang']
            );
        }
        return [
            'entity'     => 'image',
            'id_image'   => (int)$idImage,
            'id_product' => (int)$image->id_product,
            'position'   => (int)$image->position,
            'is_cover'   => (bool)$image->cover,
            'legends'    => $legends,
            'url'        => SyncMasterVersionCompat::getShopBaseUrl() . '/img/p/' . $image->getExistingImgPath() . '.jpg',
        ];
    }

    // =========================================================================
    // PRECIOS ESPECIALES
    // =========================================================================

    /** Solo los generales (sin cliente ni carrito ni regla de catálogo); grupo y país por nombre/ISO */
    private static function serializeSpecificPrices($idProduct)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'specific_price`
             WHERE id_product = ' . (int)$idProduct . '
               AND id_customer = 0 AND id_cart = 0 AND id_specific_price_rule = 0'
        ) ?: [];
        $idLang = SyncMasterVersionCompat::getDefaultLangId();
        $out = [];
        foreach ($rows as $r) {
            $out[] = [
                'id'                   => (int)$r['id_specific_price'],
                'id_product_attribute' => (int)$r['id_product_attribute'],
                'group'                => (int)$r['id_group'] ? (string)Db::getInstance()->getValue(
                    'SELECT name FROM `' . _DB_PREFIX_ . 'group_lang` WHERE id_group = ' . (int)$r['id_group'] . ' AND id_lang = ' . (int)$idLang
                ) : '',
                'country'              => (int)$r['id_country'] ? (string)Country::getIsoById((int)$r['id_country']) : '',
                'currency'             => (int)$r['id_currency'] ? (string)Db::getInstance()->getValue(
                    'SELECT iso_code FROM `' . _DB_PREFIX_ . 'currency` WHERE id_currency = ' . (int)$r['id_currency']
                ) : '',
                'from_quantity'        => (int)$r['from_quantity'],
                'price'                => (float)$r['price'],
                'reduction'            => (float)$r['reduction'],
                'reduction_tax'        => isset($r['reduction_tax']) ? (int)$r['reduction_tax'] : 1,
                'reduction_type'       => $r['reduction_type'],
                'from'                 => $r['from'],
                'to'                   => $r['to'],
            ];
        }
        return $out;
    }

    // =========================================================================
    // CATEGORÍA
    // =========================================================================

    public static function serializeCategory($idCategory, $langFilter = '')
    {
        $languages = SyncMasterVersionCompat::getSyncLanguages($langFilter);
        $idLang    = SyncMasterVersionCompat::getDefaultLangId();

        $category = new Category((int)$idCategory, $idLang);
        if (!Validate::isLoadedObject($category)) {
            return null;
        }

        $data = [
            'sync_version' => self::PAYLOAD_VERSION,
            'entity'       => 'category',
            'master_id'    => (int)$idCategory,
            'default_iso'  => Language::getIsoById($idLang),
            'timestamp'    => date('c'),
            'id_parent'    => (int)$category->id_parent,
            'active'       => (int)(bool)$category->active,
            'name'         => (string)$category->name,
            'translations' => [],
        ];
        foreach ($languages as $lang) {
            $catLang = new Category((int)$idCategory, (int)$lang['id_lang']);
            $data['translations'][$lang['iso_code']] = [
                'name'             => (string)$catLang->name,
                'description'      => (string)$catLang->description,
                'link_rewrite'     => (string)$catLang->link_rewrite,
                'meta_title'       => (string)$catLang->meta_title,
                'meta_description' => (string)$catLang->meta_description,
                'meta_keywords'    => (string)$catLang->meta_keywords,
            ];
        }

        $imgPath = _PS_CAT_IMG_DIR_ . (int)$idCategory . '.jpg';
        if (file_exists($imgPath)) {
            $data['image_url']  = SyncMasterVersionCompat::getShopBaseUrl() . '/img/c/' . (int)$idCategory . '.jpg';
            $data['image_hash'] = md5_file($imgPath);
        }
        $thumbPath = _PS_CAT_IMG_DIR_ . (int)$idCategory . '_thumb.jpg';
        if (file_exists($thumbPath)) {
            $data['thumb_url'] = SyncMasterVersionCompat::getShopBaseUrl() . '/img/c/' . (int)$idCategory . '_thumb.jpg';
        }
        return $data;
    }

    // =========================================================================
    // STOCK
    // =========================================================================

    public static function serializeStock($idProduct, $idProductAttribute, $quantity)
    {
        return [
            'sync_version'         => self::PAYLOAD_VERSION,
            'entity'               => 'stock',
            'master_id'            => (int)$idProduct,
            'id_product_attribute' => (int)$idProductAttribute,
            'quantity'             => (int)$quantity,
            'timestamp'            => date('c'),
        ];
    }

    // =========================================================================
    // UTILIDADES
    // =========================================================================

    /** Sin config (conexión antigua sin filas) → todo menos los precios especiales */
    private static function fieldEnabled($fieldName, array $fieldConfig)
    {
        if (empty($fieldConfig)) {
            return $fieldName !== 'discounts';
        }
        return !empty($fieldConfig[$fieldName]) && (bool)$fieldConfig[$fieldName]['sync_enabled'];
    }

    public static function hashField($value)
    {
        return md5(serialize($value));
    }

    public static function _toInt($v)
    {
        return (int)$v;
    }
}
