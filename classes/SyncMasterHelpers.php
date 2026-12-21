<?php
/**
 * SyncMasterFieldConfig + SyncMasterPriceRule + SyncMasterLogger
 *
 * @author    josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Configuración de campos por conexión.
 * - En la MAESTRA: qué campos se envían (sync_enabled) y la regla de precio de cada tienda hija.
 * - En la HIJA: qué hacer con cada campo al actualizar (overwrite_policy).
 */
class SyncMasterFieldConfig
{
    /** Campos sincronizables agrupados */
    public static function getAllFields()
    {
        return [
            'basic' => [
                'label'  => 'Datos básicos',
                'fields' => [
                    'name', 'reference', 'supplier_reference', 'ean13', 'upc',
                    'condition', 'active', 'visibility', 'online_only',
                    'available_for_order', 'on_sale', 'manufacturer', 'supplier',
                ],
            ],
            'texts' => [
                'label'  => 'Textos y SEO',
                'fields' => [
                    'description', 'description_short', 'available_now', 'available_later',
                    'tags', 'link_rewrite', 'meta_title', 'meta_description', 'meta_keywords',
                ],
            ],
            'prices' => [
                'label'  => 'Precios e IVA',
                'fields' => [
                    'price', 'wholesale_price', 'ecotax', 'unit_price',
                    'add_shipping_cost', 'tax_rate', 'discounts',
                ],
            ],
            'dimensions' => [
                'label'  => 'Dimensiones y peso',
                'fields' => ['width', 'height', 'depth', 'weight'],
            ],
            'stock' => [
                'label'  => 'Stock',
                'fields' => ['quantity', 'out_of_stock'],
            ],
            'classification' => [
                'label'  => 'Clasificación',
                'fields' => ['categories', 'features'],
            ],
            'media' => [
                'label'  => 'Imágenes',
                'fields' => ['images'],
            ],
            'relations' => [
                'label'  => 'Combinaciones y relaciones',
                'fields' => ['attributes', 'product_accessories', 'virtual_products'],
            ],
            'customization' => [
                'label'  => 'Personalización',
                'fields' => ['customizable'],
            ],
        ];
    }

    /** Nombre visible de cada campo */
    public static function getLabel($field)
    {
        $labels = [
            'name' => 'Nombre', 'reference' => 'Referencia', 'supplier_reference' => 'Referencia del proveedor',
            'ean13' => 'EAN13', 'upc' => 'UPC', 'condition' => 'Estado (nuevo, usado…)', 'active' => 'Activo',
            'visibility' => 'Visibilidad', 'online_only' => 'Solo en internet', 'available_for_order' => 'Disponible para pedir',
            'on_sale' => 'Etiqueta «en oferta»', 'manufacturer' => 'Marca', 'supplier' => 'Proveedor',
            'description' => 'Descripción', 'description_short' => 'Resumen', 'available_now' => 'Texto «en stock»',
            'available_later' => 'Texto «sin stock»', 'tags' => 'Etiquetas', 'link_rewrite' => 'URL amigable',
            'meta_title' => 'Meta título', 'meta_description' => 'Meta descripción', 'meta_keywords' => 'Meta palabras clave',
            'price' => 'Precio (sin IVA)', 'wholesale_price' => 'Precio de coste', 'ecotax' => 'Ecotasa',
            'unit_price' => 'Precio por unidad', 'add_shipping_cost' => 'Coste de envío adicional',
            'tax_rate' => 'Grupo de IVA', 'discounts' => 'Precios especiales (descuentos del producto)',
            'width' => 'Ancho', 'height' => 'Alto', 'depth' => 'Profundidad', 'weight' => 'Peso',
            'quantity' => 'Cantidad en stock', 'out_of_stock' => 'Comportamiento sin stock',
            'categories' => 'Categorías', 'features' => 'Características', 'images' => 'Imágenes',
            'attributes' => 'Combinaciones', 'product_accessories' => 'Accesorios (productos relacionados)',
            'virtual_products' => 'Producto virtual', 'customizable' => 'Personalización',
        ];
        return isset($labels[$field]) ? $labels[$field] : $field;
    }

    /** Campos que en la hija siempre manda la maestra (sin protección) */
    public static function alwaysFields()
    {
        return ['quantity', 'out_of_stock'];
    }

    /** Campos que admiten regla de precio (en la maestra) */
    public static function priceFields()
    {
        return ['price', 'wholesale_price'];
    }

    /** Config de una conexión, indexada por field_name */
    public static function getForConnection($idConnection)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'sync_field_config`
             WHERE id_connection = ' . (int)$idConnection
        ) ?: [];

        $config = [];
        foreach ($rows as $row) {
            $config[$row['field_name']] = $row;
        }
        return $config;
    }

    /** Guarda (upsert) la configuración de un campo */
    public static function saveField($idConnection, $fieldGroup, $fieldName, $data)
    {
        $existing = Db::getInstance()->getValue(
            'SELECT id_config FROM `' . _DB_PREFIX_ . 'sync_field_config`
             WHERE id_connection = ' . (int)$idConnection . '
             AND field_name = \'' . pSQL($fieldName) . '\''
        );

        $row = [
            'id_connection'    => (int)$idConnection,
            'field_group'      => pSQL($fieldGroup),
            'field_name'       => pSQL($fieldName),
            'sync_enabled'     => isset($data['sync_enabled']) ? (int)$data['sync_enabled'] : 1,
            'overwrite_policy' => isset($data['overwrite_policy']) ? pSQL($data['overwrite_policy']) : 'always',
            'price_rule'       => isset($data['price_rule']) ? pSQL($data['price_rule']) : 'none',
            'price_value'      => isset($data['price_value']) ? (float)$data['price_value'] : 0.0,
        ];

        if ($existing) {
            return Db::getInstance()->update('sync_field_config', $row, 'id_config = ' . (int)$existing);
        }
        return Db::getInstance()->insert('sync_field_config', $row);
    }

    /**
     * Config por defecto de una conexión nueva.
     * Hija en ID libre: se respeta lo que cambie la hija («si no se tocó»), salvo precio y stock.
     * Hija en ID compartido o maestra: todo «siempre».
     */
    public static function initDefaults($idConnection, $idMode = 'free', $isSlave = false)
    {
        $respect = $isSlave && $idMode === 'free';
        foreach (self::getAllFields() as $group => $groupData) {
            foreach ($groupData['fields'] as $field) {
                $policy = 'always';
                if ($respect && !in_array($field, ['price', 'quantity', 'out_of_stock'])) {
                    $policy = 'if_untouched';
                }
                self::saveField($idConnection, $group, $field, [
                    'sync_enabled'     => $field === 'discounts' ? 0 : 1,
                    'overwrite_policy' => $policy,
                    'price_rule'       => 'none',
                    'price_value'      => 0.0,
                ]);
            }
        }
    }

    /** Añade a una conexión los campos nuevos que no tenga (al actualizar el módulo) */
    public static function ensureFields($idConnection)
    {
        $saved = self::getForConnection($idConnection);
        foreach (self::getAllFields() as $group => $groupData) {
            foreach ($groupData['fields'] as $field) {
                if (!isset($saved[$field])) {
                    self::saveField($idConnection, $group, $field, [
                        'sync_enabled' => $field === 'discounts' ? 0 : 1,
                        'overwrite_policy' => 'always',
                    ]);
                }
            }
        }
    }
}


/**
 * Reglas de precio de la maestra para cada tienda hija.
 * Solo se aplican en la maestra (antes se aplicaban también en la hija y se duplicaban).
 */
class SyncMasterPriceRule
{
    public static function apply(array $payload, $idConnection)
    {
        $config = SyncMasterFieldConfig::getForConnection($idConnection);

        foreach (SyncMasterFieldConfig::priceFields() as $field) {
            if (!isset($payload[$field]) || !isset($config[$field])) {
                continue;
            }
            $payload[$field] = self::applyRule($payload[$field], $config[$field]['price_rule'], (float)$config[$field]['price_value']);
        }

        if (!isset($config['price'])) {
            return $payload;
        }
        $rule  = $config['price']['price_rule'];
        $value = (float)$config['price']['price_value'];
        // En los impactos de las combinaciones solo se aplican los porcentajes:
        // un importe fijo ya va sumado al precio base y se duplicaría en cada combinación
        $percent = in_array($rule, ['percent_inc', 'percent_dec']);

        if ($percent && !empty($payload['combinations'])) {
            foreach ($payload['combinations'] as &$comb) {
                if (isset($comb['price'])) {
                    $comb['price'] = self::applyRule($comb['price'], $rule, $value, true);
                }
            }
            unset($comb);
        }
        // Precios especiales con precio fijo: misma regla que el precio base
        if (!empty($payload['specific_prices'])) {
            foreach ($payload['specific_prices'] as &$sp) {
                if (isset($sp['price']) && (float)$sp['price'] >= 0) {
                    $sp['price'] = self::applyRule($sp['price'], $rule, $value);
                }
            }
            unset($sp);
        }

        return $payload;
    }

    private static function applyRule($price, $rule, $value, $allowNegative = false)
    {
        $price = (float)$price;
        switch ($rule) {
            case 'percent_inc':
                return round($price * (1 + $value / 100), 6);
            case 'percent_dec':
                return round($price * (1 - $value / 100), 6);
            case 'fixed_inc':
                return round($price + $value, 6);
            case 'fixed_dec':
                return round($allowNegative ? $price - $value : max(0, $price - $value), 6);
            default:
                return $price;
        }
    }

    public static function getRuleLabel($rule)
    {
        $labels = [
            'none'        => 'Precio de la maestra',
            'percent_inc' => 'Subir un %',
            'percent_dec' => 'Bajar un %',
            'fixed_inc'   => 'Sumar un importe (€)',
            'fixed_dec'   => 'Restar un importe (€)',
        ];
        return isset($labels[$rule]) ? $labels[$rule] : $rule;
    }
}


/**
 * Registro de actividad
 */
class SyncMasterLogger
{
    public static function log($idConnection, $entityType, $entityId, $action, $status, $message = null, $durationMs = null)
    {
        Db::getInstance()->insert('sync_log', [
            'id_connection' => (int)$idConnection,
            'entity_type'   => pSQL($entityType),
            'entity_id'     => $entityId ? (int)$entityId : null,
            'action'        => pSQL($action),
            'status'        => pSQL($status),
            'message'       => $message ? pSQL(Tools::substr($message, 0, 1000)) : null,
            'duration_ms'   => $durationMs ? (int)$durationMs : null,
            'date_add'      => date('Y-m-d H:i:s'),
        ], true);
    }

    public static function getRecent($limit = 50, $idConnection = null, $status = null)
    {
        $where = '1=1';
        if ($idConnection) {
            $where .= ' AND l.id_connection = ' . (int)$idConnection;
        }
        if ($status) {
            $where .= ' AND l.status = \'' . pSQL($status) . '\'';
        }
        return Db::getInstance()->executeS(
            'SELECT l.*, c.name AS connection_name
             FROM `' . _DB_PREFIX_ . 'sync_log` l
             LEFT JOIN `' . _DB_PREFIX_ . 'sync_connections` c ON c.id_connection = l.id_connection
             WHERE ' . $where . '
             ORDER BY l.date_add DESC, l.id_log DESC
             LIMIT ' . (int)$limit
        ) ?: [];
    }

    public static function cleanup($daysOld = 30)
    {
        Db::getInstance()->execute(
            'DELETE FROM `' . _DB_PREFIX_ . 'sync_log`
             WHERE date_add < DATE_SUB(NOW(), INTERVAL ' . (int)$daysOld . ' DAY)'
        );
    }
}
