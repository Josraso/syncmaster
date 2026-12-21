<?php
/**
 * SyncMaster Pro
 * Copia los productos de una tienda MAESTRA a sus tiendas HIJAS (PrestaShop 1.6 → 9).
 *
 * Este archivo se mantiene compatible con PHP 5.6 para poder avisar si la PHP de la tienda
 * es demasiado antigua; el resto de clases necesita PHP 7.1 o superior.
 *
 * @author    josra
 * @version   2.1.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/SyncmasterUpdater.php';

class SyncMaster extends Module
{
    const ROLE_MASTER = 'master';
    const ROLE_SLAVE  = 'slave';
    const MIN_PHP     = '7.1.0';

    private $smMessages = array('ok' => array(), 'error' => array(), 'warning' => array());

    public function __construct()
    {
        $this->name          = 'syncmaster';
        $this->tab           = 'administration';
        $this->version       = '2.1.0';
        $this->author        = 'josra';
        $this->need_instance = 0;
        $this->bootstrap     = true;
        $this->ps_versions_compliancy = array('min' => '1.6.0.4', 'max' => _PS_VERSION_);

        parent::__construct();

        $this->displayName = $this->l('SyncMaster Pro');
        $this->description = $this->l('Copia los productos de la tienda maestra a sus tiendas hijas, con ID compartido o libre, IVA e idiomas por tienda.');
        $this->confirmUninstall = $this->l('Se borrarán las conexiones, la cola y los emparejamientos de productos. ¿Seguro?');
    }

    public static function phpOk()
    {
        return version_compare(PHP_VERSION, self::MIN_PHP, '>=');
    }

    /** Fecha en dd/mm/aaaa hh:mm */
    public static function fmtDate($date)
    {
        $t = strtotime((string)$date);
        return $t ? date('d/m/Y H:i', $t) : '';
    }

    private function loadClasses()
    {
        require_once dirname(__FILE__) . '/classes/SyncMasterLoader.php';
    }

    // =========================================================================
    // INSTALACIÓN
    // =========================================================================

    public function install()
    {
        if (!self::phpOk()) {
            $this->_errors[] = sprintf('SyncMaster necesita PHP %s o superior y esta tienda tiene PHP %s. Súbela en Plesk (Configuración de PHP del dominio) y vuelve a instalar.', self::MIN_PHP, PHP_VERSION);
            return false;
        }
        if (!parent::install()) {
            return false;
        }
        $this->loadClasses();
        if (!SyncMasterSchema::create()) {
            $this->_errors[] = 'No se pudieron crear las tablas del módulo en la base de datos.';
            return false;
        }
        if (!Configuration::get('SYNCMASTER_ROLE')) {
            Configuration::updateValue('SYNCMASTER_ROLE', '');
        }
        Configuration::updateValue('SYNCMASTER_LOG_RETENTION', (int)Configuration::get('SYNCMASTER_LOG_RETENTION') ?: 30);
        SyncMasterCron::token();
        $this->syncHooks();
        $this->getUpdater()->registerHooks();
        return true;
    }

    public function uninstall()
    {
        $this->getUpdater()->notifyUninstall();
        if (self::phpOk()) {
            $this->loadClasses();
            SyncMasterSchema::drop();
        }
        foreach (array('SYNCMASTER_ROLE', 'SYNCMASTER_SYNC_STOCK', 'SYNCMASTER_SYNC_IMAGES', 'SYNCMASTER_CRON_TOKEN',
            'SYNCMASTER_QUEUE_WORKER', 'SYNCMASTER_LOG_RETENTION',
            'SYNCMASTER_UPD_TS', 'SYNCMASTER_UPD_INFO', 'SYNCMASTER_UPD_SU', 'SYNCMASTER_UPD_LT') as $key) {
            Configuration::deleteByName($key);
        }
        self::removeLegacyTabs();
        return parent::uninstall();
    }

    /** Pestañas ocultas de la 1.x (ya no se usan: todo va en Configurar) */
    public static function removeLegacyTabs()
    {
        foreach (array('AdminSyncDashboard', 'AdminSyncConnections', 'AdminSyncFields', 'AdminSyncInitialSync', 'AdminSyncLogs') as $class) {
            $id = (int)Tab::getIdFromClassName($class);
            if ($id) {
                $tab = new Tab($id);
                $tab->delete();
            }
        }
    }

    // =========================================================================
    // HOOKS: solo la maestra escucha cambios de productos
    // =========================================================================

    public static function masterHooks()
    {
        return array(
            'actionProductAdd', 'actionProductUpdate', 'actionProductDelete',
            'actionObjectProductAddAfter', 'actionObjectProductUpdateAfter', 'actionObjectProductDeleteAfter',
            'actionUpdateQuantity',
            'actionCategoryAdd', 'actionCategoryUpdate', 'actionCategoryDelete',
            'actionObjectCombinationAddAfter', 'actionObjectCombinationUpdateAfter', 'actionObjectCombinationDeleteAfter',
            'actionObjectImageAddAfter', 'actionObjectImageDeleteAfter',
            'actionObjectSpecificPriceAddAfter', 'actionObjectSpecificPriceUpdateAfter', 'actionObjectSpecificPriceDeleteAfter',
        );
    }

    /** Hooks de la 1.x que ya no se usan */
    public static function legacyHooks()
    {
        return array('displayBackOfficeHeader', 'actionAttributeGroupSave', 'actionAttributeSave',
            'actionFeatureSave', 'actionFeatureValueSave', 'actionProductSave', 'actionProductDuplicate');
    }

    /** Deja registrados exactamente los hooks del rol actual (se repara solo tras subir por FTP) */
    public function syncHooks()
    {
        $isMaster = Configuration::get('SYNCMASTER_ROLE') === self::ROLE_MASTER;
        foreach (self::masterHooks() as $hook) {
            $registered = $this->isRegisteredInHook($hook);
            if ($isMaster && !$registered) {
                $this->registerHook($hook);
            } elseif (!$isMaster && $registered) {
                $this->unregisterHook($hook);
            }
        }
        foreach (self::legacyHooks() as $hook) {
            if ($this->isRegisteredInHook($hook)) {
                $this->unregisterHook($hook);
            }
        }
    }

    private function isMaster()
    {
        return Configuration::get('SYNCMASTER_ROLE') === self::ROLE_MASTER && self::phpOk();
    }

    private function queueProduct($action, $params)
    {
        if (!$this->isMaster()) {
            return;
        }
        $id = 0;
        foreach (array('id_product', 'id_product_new') as $k) {
            if (!$id && !empty($params[$k])) {
                $id = (int)$params[$k];
            }
        }
        foreach (array('object', 'product') as $k) {
            if (!$id && isset($params[$k]) && is_object($params[$k]) && !empty($params[$k]->id)) {
                $id = (int)$params[$k]->id;
            }
        }
        if ($id) {
            $this->loadClasses();
            SyncMasterQueue::enqueue('product', $id, $action);
        }
    }

    /** Combinación, imagen o precio especial: se reenvía su producto */
    private function queueParentProduct($params)
    {
        if (!$this->isMaster() || !isset($params['object']) || !is_object($params['object'])) {
            return;
        }
        $id = isset($params['object']->id_product) ? (int)$params['object']->id_product : 0;
        if ($id) {
            $this->loadClasses();
            SyncMasterQueue::enqueue('product', $id, 'update');
        }
    }

    private function queueCategory($action, $params)
    {
        if (!$this->isMaster()) {
            return;
        }
        $id = !empty($params['id_category']) ? (int)$params['id_category']
            : (isset($params['category']) && is_object($params['category']) ? (int)$params['category']->id
            : (isset($params['object']) && is_object($params['object']) ? (int)$params['object']->id : 0));
        if ($id > 2) {
            $this->loadClasses();
            SyncMasterQueue::enqueue('category', $id, $action);
        }
    }

    public function hookActionProductAdd($params)
    {
        $this->queueProduct('create', $params);
    }

    public function hookActionProductUpdate($params)
    {
        $this->queueProduct('update', $params);
    }

    public function hookActionProductDelete($params)
    {
        $this->queueProduct('delete', $params);
    }

    public function hookActionObjectProductAddAfter($params)
    {
        $this->queueProduct('create', $params);
    }

    public function hookActionObjectProductUpdateAfter($params)
    {
        $this->queueProduct('update', $params);
    }

    public function hookActionObjectProductDeleteAfter($params)
    {
        $this->queueProduct('delete', $params);
    }

    public function hookActionUpdateQuantity($params)
    {
        if (!$this->isMaster() || empty($params['id_product'])) {
            return;
        }
        $this->loadClasses();
        SyncMasterQueue::enqueueStock(
            (int)$params['id_product'],
            isset($params['id_product_attribute']) ? (int)$params['id_product_attribute'] : 0,
            isset($params['quantity']) ? (int)$params['quantity'] : 0
        );
    }

    public function hookActionCategoryAdd($params)
    {
        $this->queueCategory('create', $params);
    }

    public function hookActionCategoryUpdate($params)
    {
        $this->queueCategory('update', $params);
    }

    public function hookActionCategoryDelete($params)
    {
        $this->queueCategory('delete', $params);
    }

    public function hookActionObjectCombinationAddAfter($params)
    {
        $this->queueParentProduct($params);
    }

    public function hookActionObjectCombinationUpdateAfter($params)
    {
        $this->queueParentProduct($params);
    }

    public function hookActionObjectCombinationDeleteAfter($params)
    {
        $this->queueParentProduct($params);
    }

    public function hookActionObjectImageAddAfter($params)
    {
        $this->queueParentProduct($params);
    }

    public function hookActionObjectImageDeleteAfter($params)
    {
        $this->queueParentProduct($params);
    }

    public function hookActionObjectSpecificPriceAddAfter($params)
    {
        $this->queueParentProduct($params);
    }

    public function hookActionObjectSpecificPriceUpdateAfter($params)
    {
        $this->queueParentProduct($params);
    }

    public function hookActionObjectSpecificPriceDeleteAfter($params)
    {
        $this->queueParentProduct($params);
    }

    // =========================================================================
    // ACTUALIZACIONES (servidor de josra)
    // =========================================================================

    public function getUpdater()
    {
        return new SyncmasterUpdater($this);
    }

    /** Aviso periódico al servidor de actualizaciones (solo en el back-office) */
    public function hookActionAdminControllerSetMedia($params)
    {
        $this->getUpdater()->maybePing();
    }

    /** PS 8.1+: la versión nueva aparece en Gestor de módulos > Actualizaciones */
    public function hookActionListModules($params)
    {
        return $this->getUpdater()->getNativeModuleList();
    }

    // =========================================================================
    // CONFIGURACIÓN
    // =========================================================================

    /**
     * URL completa de la configuración del módulo, válida para GET y POST.
     * PS 9: ruta Symfony admin_module_configure_action (la URL clásica solo sirve en GET y un POST acaba en AdminNotFound).
     * 1.6/1.7/8: URL clásica completa (en 8 la configuración se abre por ruta Symfony y una relativa daría 404).
     */
    private function baseUrl()
    {
        if (version_compare(_PS_VERSION_, '9.0.0', '>=')) {
            try {
                $url = $this->context->link->getAdminLink('AdminModules', true, array(
                    'route' => 'admin_module_configure_action',
                    'module_name' => $this->name,
                ));
                if ($url && strpos($url, 'configure') !== false) {
                    return $url . (strpos($url, '?') === false ? '?' : '&') . 'configure=' . $this->name;
                }
            } catch (Exception $e) {
            } catch (Throwable $e) {
            }
        }
        $adminDir = defined('_PS_ADMIN_DIR_') ? basename(_PS_ADMIN_DIR_) . '/' : '';
        return Tools::getShopDomainSsl(true) . __PS_BASE_URI__ . $adminDir
            . 'index.php?controller=AdminModules&configure=' . $this->name
            . '&token=' . Tools::getAdminTokenLite('AdminModules');
    }

    private function role()
    {
        $role = (string)Configuration::get('SYNCMASTER_ROLE');
        return in_array($role, array(self::ROLE_MASTER, self::ROLE_SLAVE)) ? $role : '';
    }

    public function getContent()
    {
        if (!self::phpOk()) {
            return $this->displayError(sprintf('SyncMaster necesita PHP %s o superior y esta tienda tiene PHP %s. Súbela en Plesk (Configuración de PHP del dominio): con esta versión el módulo no puede funcionar.', self::MIN_PHP, PHP_VERSION));
        }
        $this->loadClasses();
        SyncMasterSchema::upgrade();
        SyncMasterCron::token();
        $this->syncHooks();

        if (Tools::getValue('sm_ajax')) {
            $this->ajaxDispatch((string)Tools::getValue('sm_ajax'));
        }

        $updater = $this->getUpdater();
        $updOutput = $updater->processRequest();

        $this->context->controller->addJS($this->_path . 'views/js/syncmaster-admin.js?v=' . $this->version);

        $role = $this->role();
        if (!$role) {
            return $this->withUpdater($updater, $updOutput, $this->renderRoleChoice());
        }

        $section = (string)Tools::getValue('sm_section', 'dashboard');
        $html = '';
        switch ($section) {
            case 'connections':
                $html = $this->pageConnections();
                break;
            case 'fields':
                $html = $this->pageFields();
                break;
            case 'sync':
                $html = $role === self::ROLE_MASTER ? $this->pageSync() : '';
                break;
            case 'tax':
                $html = $role === self::ROLE_SLAVE ? $this->pageTax() : '';
                break;
            case 'langs':
                $html = $role === self::ROLE_SLAVE ? $this->pageLangs() : '';
                break;
            case 'protected':
                $html = $role === self::ROLE_SLAVE ? $this->pageProtected() : '';
                break;
            case 'logs':
                $html = $this->pageLogs();
                break;
            case 'settings':
                $html = $this->pageSettings();
                break;
            default:
                $section = 'dashboard';
                $html = $this->pageDashboard();
        }
        if ($html === null) {
            return ''; // redirección hecha
        }

        return $this->withUpdater($updater, $updOutput, $this->renderNav($section) . $this->renderMessages() . $html);
    }

    /** Panel de actualizaciones: arriba si hay versión nueva, abajo si no */
    private function withUpdater($updater, $output, $html)
    {
        $info = $updater->getInfo();
        $panel = $updater->renderPanel();
        return !empty($info['update_available']) ? $output . $panel . $html : $output . $html . $panel;
    }

    private function ajaxDispatch($action)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/json; charset=utf-8');
        $out = array('success' => false, 'error' => 'Acción desconocida');
        switch ($action) {
            case 'runQueue':
                $out = array('success' => true, 'stats' => SyncMasterQueue::processQueue(50), 'queue' => SyncMasterQueue::getStats());
                break;
            case 'ping':
                $conn = $this->getConnection((int)Tools::getValue('id_connection'));
                if (!$conn) {
                    $out = array('success' => false, 'error' => 'Conexión no encontrada');
                    break;
                }
                $api = new SyncMasterApi($conn['remote_url'], $conn['api_key'], $conn['api_secret']);
                $r = $this->role() === self::ROLE_MASTER ? $api->handshake(array('ping' => 1)) : $api->getMasterInfo();
                $out = array(
                    'success' => !empty($r['success']),
                    'error'   => isset($r['error']) ? $r['error'] : null,
                    'message' => !empty($r['success'])
                        ? 'Conexión correcta' . (!empty($r['response']['ps_version']) ? ' (PrestaShop ' . $r['response']['ps_version'] . (!empty($r['response']['php_version']) ? ', PHP ' . $r['response']['php_version'] : '') . ')' : '')
                        : null,
                );
                break;
            case 'nextBatch':
                $out = SyncMasterInitialJob::processNextBatch((int)Tools::getValue('id_job'));
                $job = SyncMasterInitialJob::getJobStatus((int)Tools::getValue('id_job'));
                $out['job'] = $job ? array(
                    'status' => $job['status'], 'phase' => $job['phase'], 'progress' => (int)$job['progress_pct'],
                    'processed' => (int)$job['processed_items'], 'failed' => (int)$job['failed_items'], 'error' => $job['error_log'],
                ) : null;
                break;
        }
        die(json_encode($out));
    }

    // =========================================================================
    // PIEZAS COMUNES
    // =========================================================================

    private function fetchTpl($name, array $vars)
    {
        $this->context->smarty->assign(array_merge(array(
            'sm_base'    => $this->baseUrl(),
            'sm_role'    => $this->role(),
            'sm_version' => $this->version,
            'sm_section' => (string)Tools::getValue('sm_section', 'dashboard'),
            'sm_tpl_dir' => dirname(__FILE__) . '/views/templates/admin/',
        ), $vars));
        return $this->context->smarty->fetch(dirname(__FILE__) . '/views/templates/admin/' . $name);
    }

    private function renderNav($current)
    {
        $tabs = array('dashboard' => 'Panel', 'connections' => $this->role() === self::ROLE_MASTER ? 'Tiendas hijas' : 'Conexión con la maestra',
            'fields' => 'Campos');
        if ($this->role() === self::ROLE_MASTER) {
            $tabs['sync'] = 'Carga inicial';
        } else {
            $tabs['tax'] = 'IVA y precio';
            $tabs['langs'] = 'Idiomas';
            $tabs['protected'] = 'Protegidos';
        }
        $tabs['logs'] = 'Registros';
        $tabs['settings'] = 'Ajustes';
        return $this->fetchTpl('nav.tpl', array('sm_tabs' => $tabs, 'sm_current' => $current));
    }

    private function msg($type, $text)
    {
        $this->smMessages[$type][] = $text;
    }

    private function renderMessages()
    {
        $html = '';
        $conf = Tools::getValue('sm_ok');
        if ($conf) {
            $this->smMessages['ok'][] = Tools::safeOutput($conf);
        }
        foreach ($this->smMessages['ok'] as $m) {
            $html .= $this->displayConfirmation($m);
        }
        foreach ($this->smMessages['warning'] as $m) {
            $html .= '<div class="alert alert-warning">' . $m . '</div>';
        }
        foreach ($this->smMessages['error'] as $m) {
            $html .= $this->displayError($m);
        }
        return $html;
    }

    private function redirect($section, $extra = '', $ok = '')
    {
        Tools::redirectAdmin($this->baseUrl() . '&sm_section=' . $section . $extra . ($ok !== '' ? '&sm_ok=' . urlencode($ok) : ''));
        return null;
    }

    private function getConnection($id)
    {
        return $id ? Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'sync_connections` WHERE id_connection = ' . (int)$id) : false;
    }

    private function getConnections($onlyActive = false)
    {
        return Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'sync_connections`' . ($onlyActive ? ' WHERE active = 1' : '') . ' ORDER BY name ASC'
        ) ?: array();
    }

    private function newHelperForm($section, $submit, array $values, $extraIndex = '')
    {
        $helper = new HelperForm();
        $helper->module = $this;
        $helper->name_controller = $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        // URL completa (ver baseUrl): con una relativa, en PS 8/9 el formulario acaba en 404 o en AdminNotFound
        $helper->currentIndex = $this->baseUrl()
            . '&tab_module=' . $this->tab . '&module_name=' . $this->name
            . '&sm_section=' . $section . $extraIndex;
        $helper->default_form_language = (int)Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang = (int)Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->show_toolbar = false;
        $helper->submit_action = $submit;
        $helper->fields_value = $values;
        $helper->tpl_vars = array(
            'fields_value' => $values,
            'languages'    => $this->context->controller->getLanguages(),
            'id_language'  => $this->context->language->id,
        );
        return $helper;
    }

    private function switchInput($name, $label, $desc = '')
    {
        return array(
            'type'    => 'switch',
            'label'   => $label,
            'name'    => $name,
            'is_bool' => true,
            'desc'    => $desc,
            'values'  => array(
                array('id' => $name . '_on', 'value' => 1, 'label' => 'Sí'),
                array('id' => $name . '_off', 'value' => 0, 'label' => 'No'),
            ),
        );
    }

    // =========================================================================
    // ROL
    // =========================================================================

    private function renderRoleChoice()
    {
        if (Tools::isSubmit('submitSmRole')) {
            $role = Tools::getValue('SYNCMASTER_ROLE');
            if (in_array($role, array(self::ROLE_MASTER, self::ROLE_SLAVE))) {
                Configuration::updateValue('SYNCMASTER_ROLE', $role);
                $this->syncHooks();
                return $this->redirect('connections', '', $role === self::ROLE_MASTER
                    ? 'Esta tienda es la MAESTRA. Añade sus tiendas hijas.'
                    : 'Esta tienda es una HIJA. Pega el código de conexión que te da la maestra.');
            }
            $this->msg('error', 'Elige si esta tienda es la maestra o una hija.');
        }
        $form = array('form' => array(
            'legend' => array('title' => '¿Qué papel tiene esta tienda?', 'icon' => 'icon-sitemap'),
            'description' => 'La MAESTRA es la tienda donde se crean y editan los productos; los envía a sus hijas. '
                . 'Una HIJA recibe los productos de la maestra. Instala este mismo módulo en todas las tiendas y elige aquí su papel.',
            'input' => array(array(
                'type'   => 'radio',
                'label'  => 'Esta tienda es',
                'name'   => 'SYNCMASTER_ROLE',
                'values' => array(
                    array('id' => 'role_master', 'value' => self::ROLE_MASTER, 'label' => 'Maestra (envía los productos)'),
                    array('id' => 'role_slave', 'value' => self::ROLE_SLAVE, 'label' => 'Hija (recibe los productos)'),
                ),
            )),
            'submit' => array('title' => 'Guardar'),
        ));
        $helper = $this->newHelperForm('dashboard', 'submitSmRole', array('SYNCMASTER_ROLE' => ''));
        return $this->renderMessages() . $helper->generateForm(array($form));
    }

    // =========================================================================
    // PANEL
    // =========================================================================

    private function pageDashboard()
    {
        $token = SyncMasterCron::token();
        $cronUrl = $this->context->link->getModuleLink($this->name, 'cron', array('token' => $token));
        $recent = SyncMasterLogger::getRecent(10, null, 'error');
        foreach ($recent as &$r) {
            $r['date'] = self::fmtDate($r['date_add']);
        }
        unset($r);
        $connections = $this->getConnections();
        foreach ($connections as &$c) {
            $c['last_sync_fmt'] = $c['last_sync'] ? self::fmtDate($c['last_sync']) : 'Nunca';
        }
        unset($c);
        $protectedCount = $this->role() === self::ROLE_SLAVE ? (int)Db::getInstance()->getValue(
            'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'sync_id_map` WHERE entity_type = \'product\' AND protected_fields IS NOT NULL AND protected_fields <> \'\''
        ) : 0;
        $lastReceived = $this->role() === self::ROLE_SLAVE ? Db::getInstance()->getValue(
            'SELECT MAX(date_add) FROM `' . _DB_PREFIX_ . 'sync_log` WHERE status = \'success\''
        ) : null;

        return $this->fetchTpl('dashboard.tpl', array(
            'sm_connections'   => $connections,
            'sm_queue'         => SyncMasterQueue::getStats(),
            'sm_errors'        => $recent,
            'sm_cron_url'      => $cronUrl,
            'sm_cron_cli'      => 'php ' . _PS_MODULE_DIR_ . $this->name . '/cron/retry_queue.php',
            'sm_ps_version'    => _PS_VERSION_,
            'sm_php_version'   => PHP_VERSION,
            'sm_protected'     => $protectedCount,
            'sm_last_received' => $lastReceived ? self::fmtDate($lastReceived) : 'Nunca',
        ));
    }

    // =========================================================================
    // CONEXIONES
    // =========================================================================

    private function pageConnections()
    {
        $action = (string)Tools::getValue('sm_action');
        $id = (int)Tools::getValue('id_connection');
        $isMaster = $this->role() === self::ROLE_MASTER;

        if (Tools::isSubmit('submitSmConnection')) {
            $saved = $isMaster ? $this->saveMasterConnection($id) : $this->saveSlaveConnection($id);
            if ($saved) {
                return $this->redirect('connections', '&sm_action=edit&id_connection=' . (int)$saved, 'Conexión guardada.');
            }
            $action = $id ? 'edit' : 'add';
        }

        switch ($action) {
            case 'add':
            case 'edit':
                return $this->renderConnectionForm($id);
            case 'delete':
                if ($id) {
                    foreach (array('sync_connections', 'sync_field_config', 'sync_queue', 'sync_id_map', 'sync_initial_job') as $t) {
                        Db::getInstance()->delete($t, 'id_connection = ' . $id);
                    }
                }
                return $this->redirect('connections', '', 'Conexión borrada.');
            case 'toggle':
                if ($c = $this->getConnection($id)) {
                    Db::getInstance()->update('sync_connections', array('active' => $c['active'] ? 0 : 1, 'date_upd' => date('Y-m-d H:i:s')), 'id_connection = ' . $id);
                }
                return $this->redirect('connections');
            case 'resend_all':
                $n = $isMaster ? SyncMasterQueue::enqueueAll($id) : 0;
                return $this->redirect('connections', '', $n . ' productos puestos en cola para reenviar. Se envían con el cron o con «Procesar cola ahora».');
            case 'request_resync':
                if (!$isMaster && ($c = $this->getConnection($id))) {
                    $api = new SyncMasterApi($c['remote_url'], $c['api_key'], $c['api_secret']);
                    $r = $api->requestResync((bool)Tools::getValue('skip_images'));
                    if (!empty($r['success'])) {
                        return $this->redirect('connections', '', 'La maestra ha empezado la carga completa hacia esta tienda.');
                    }
                    $this->msg('error', 'La maestra no aceptó la petición: ' . Tools::safeOutput($r['error']));
                }
                break;
        }

        $connections = $this->getConnections();
        foreach ($connections as &$c) {
            $c['pending'] = (int)Db::getInstance()->getValue(
                'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'sync_queue` WHERE id_connection = ' . (int)$c['id_connection'] . ' AND status = \'pending\''
            );
            $c['failed'] = (int)Db::getInstance()->getValue(
                'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'sync_queue` WHERE id_connection = ' . (int)$c['id_connection'] . ' AND status = \'failed\''
            );
            $c['last_sync_fmt'] = $c['last_sync'] ? self::fmtDate($c['last_sync']) : 'Nunca';
        }
        unset($c);
        return $this->fetchTpl('connections.tpl', array('sm_connections' => $connections));
    }

    private function renderConnectionForm($id)
    {
        $isMaster = $this->role() === self::ROLE_MASTER;
        $conn = $this->getConnection($id);
        $values = array(
            'name' => '', 'remote_url' => '', 'id_mode' => 'free', 'active' => 1, 'sync_stock' => 1, 'delete_on_slave' => 1,
            'batch_size' => 50, 'batch_delay' => 1, 'timeout' => 30, 'lang_filter[]' => array(), 'category_filter[]' => array(),
            'connection_code' => '', 'api_key' => '', 'api_secret' => '',
        );
        if ($conn) {
            foreach ($values as $k => $v) {
                if (isset($conn[$k])) {
                    $values[$k] = $conn[$k];
                }
            }
            $values['lang_filter[]'] = array_filter(array_map('trim', explode(',', (string)$conn['lang_filter'])));
            $values['category_filter[]'] = array_filter(array_map('intval', explode(',', (string)$conn['category_filter'])));
        }
        foreach (array_keys($values) as $k) {
            if (Tools::getIsset(str_replace('[]', '', $k))) {
                $values[$k] = Tools::getValue(str_replace('[]', '', $k));
            }
        }

        $modes = array('query' => array(
            array('id' => 'free', 'name' => 'ID libre — la hija tiene su propio catálogo; se respeta lo que cambie la hija'),
            array('id' => 'shared', 'name' => 'ID compartido — réplica exacta: la maestra sobrescribe ese mismo ID siempre, sin avisar'),
        ), 'id' => 'id', 'name' => 'name');

        if ($isMaster) {
            $languages = array();
            foreach (Language::getLanguages(false) as $l) {
                $languages[] = array('id' => $l['iso_code'], 'name' => $l['name']);
            }
            $cats = Db::getInstance()->executeS(
                'SELECT c.id_category, c.level_depth, cl.name FROM `' . _DB_PREFIX_ . 'category` c
                 INNER JOIN `' . _DB_PREFIX_ . 'category_lang` cl ON cl.id_category = c.id_category AND cl.id_lang = ' . (int)Configuration::get('PS_LANG_DEFAULT') . '
                 WHERE c.id_category > 2 GROUP BY c.id_category ORDER BY c.nleft ASC'
            ) ?: array();
            $catOptions = array();
            foreach ($cats as $cat) {
                $catOptions[] = array('id' => (int)$cat['id_category'], 'name' => str_repeat('— ', max(0, (int)$cat['level_depth'] - 2)) . $cat['name']);
            }
            $inputs = array(
                array('type' => 'text', 'label' => 'Nombre', 'name' => 'name', 'required' => true, 'col' => 6),
                array('type' => 'text', 'label' => 'Dirección de la tienda hija', 'name' => 'remote_url', 'required' => true, 'col' => 6,
                    'desc' => 'Con https y exactamente como abre la tienda (con o sin www). Ejemplo: https://www.mitienda.pt'),
                array('type' => 'select', 'label' => 'Modo de ID', 'name' => 'id_mode', 'options' => $modes),
                $this->switchInput('active', 'Activa'),
                $this->switchInput('sync_stock', 'Enviar el stock al momento', 'Cada cambio de stock de la maestra se envía a la hija (en lotes).'),
                $this->switchInput('delete_on_slave', 'Borrar en la hija lo que se borre aquí', 'Solo se borran productos que vinieron de esta tienda (en ID libre, el emparejado).'),
                array('type' => 'select', 'label' => 'Idiomas que se envían', 'name' => 'lang_filter[]', 'multiple' => true, 'size' => 5,
                    'options' => array('query' => $languages, 'id' => 'id', 'name' => 'name'),
                    'desc' => 'Ninguno marcado = todos. Cada hija decide en qué idioma suyo guarda cada uno.'),
                array('type' => 'select', 'label' => 'Solo estas categorías', 'name' => 'category_filter[]', 'multiple' => true, 'size' => 12,
                    'options' => array('query' => $catOptions, 'id' => 'id', 'name' => 'name'),
                    'desc' => 'Ninguna marcada = todo el catálogo. Ctrl+clic para marcar varias.'),
                array('type' => 'text', 'label' => 'Productos por lote (carga inicial)', 'name' => 'batch_size', 'col' => 2),
                array('type' => 'text', 'label' => 'Pausa entre lotes (segundos)', 'name' => 'batch_delay', 'col' => 2),
                array('type' => 'text', 'label' => 'Tiempo máximo de espera (segundos)', 'name' => 'timeout', 'col' => 2),
            );
        } else {
            $inputs = array(
                array('type' => 'textarea', 'label' => 'Código de conexión', 'name' => 'connection_code', 'rows' => 3, 'col' => 8,
                    'desc' => $conn ? 'Déjalo vacío para mantener la conexión actual, o pega un código nuevo para cambiarla.'
                        : 'Cópialo en la maestra: SyncMaster > Tiendas hijas > Editar la tienda > Código de conexión.'),
                array('type' => 'text', 'label' => 'Nombre', 'name' => 'name', 'col' => 6, 'desc' => 'Si lo dejas vacío se usa el que trae el código.'),
                $this->switchInput('active', 'Activa'),
            );
        }

        $form = array('form' => array(
            'legend' => array('title' => $conn ? 'Editar conexión «' . $conn['name'] . '»' : ($isMaster ? 'Nueva tienda hija' : 'Conectar con la maestra'), 'icon' => 'icon-link'),
            'input' => $inputs,
            'submit' => array('title' => 'Guardar'),
            'buttons' => array(array('href' => $this->baseUrl() . '&sm_section=connections', 'title' => 'Volver', 'icon' => 'process-icon-back')),
        ));
        $helper = $this->newHelperForm('connections', 'submitSmConnection', $values, $id ? '&id_connection=' . $id : '');
        $html = $helper->generateForm(array($form));

        if ($conn) {
            $html .= $this->fetchTpl('connection_extra.tpl', array(
                'sm_conn' => $conn,
                'sm_code' => $isMaster ? SyncMasterApi::buildConnectionCode(SyncMasterVersionCompat::getShopBaseUrl(), $conn['api_key'], $conn['api_secret'], $conn['id_mode'], Configuration::get('PS_SHOP_NAME')) : '',
            ));
        }
        return $html;
    }

    private function saveMasterConnection($id)
    {
        $name = trim((string)Tools::getValue('name'));
        $url  = rtrim(trim((string)Tools::getValue('remote_url')), '/');
        if ($name === '' || $url === '') {
            $this->msg('error', 'Rellena el nombre y la dirección de la tienda hija.');
            return false;
        }
        if (!Validate::isAbsoluteUrl($url) || strpos($url, 'http') !== 0) {
            $this->msg('error', 'La dirección no es válida: tiene que empezar por https://');
            return false;
        }
        // Sin ningún idioma marcado, el multiselect no se envía y getValue() da false: (array)false = array(false),
        // y en PS 8/9 Language::getIdByIso() lanza «Invalid language ISO code». Se valida antes de buscarlo.
        $langs = array();
        $postedLangs = Tools::getValue('lang_filter');
        foreach (is_array($postedLangs) ? $postedLangs : array() as $iso) {
            $iso = Tools::strtolower(trim((string)$iso));
            if ($iso !== '' && Validate::isLanguageIsoCode($iso) && Language::getIdByIso($iso) && !in_array($iso, $langs)) {
                $langs[] = $iso;
            }
        }
        $postedCats = Tools::getValue('category_filter');
        $cats = array_values(array_unique(array_filter(array_map('intval', is_array($postedCats) ? $postedCats : array()))));
        $idMode = Tools::getValue('id_mode') === 'shared' ? 'shared' : 'free';
        $data = array(
            'name'            => pSQL($name),
            'remote_url'      => pSQL($url),
            'id_mode'         => $idMode,
            'active'          => (int)(bool)Tools::getValue('active'),
            'sync_stock'      => (int)(bool)Tools::getValue('sync_stock'),
            'delete_on_slave' => (int)(bool)Tools::getValue('delete_on_slave'),
            'lang_filter'     => pSQL(implode(',', $langs)),
            'category_filter' => pSQL(implode(',', $cats)),
            'batch_size'      => max(5, min(200, (int)Tools::getValue('batch_size'))),
            'batch_delay'     => max(0, min(30, (int)Tools::getValue('batch_delay'))),
            'timeout'         => max(10, min(300, (int)Tools::getValue('timeout'))),
            'date_upd'        => date('Y-m-d H:i:s'),
        );
        if ($id) {
            Db::getInstance()->update('sync_connections', $data, 'id_connection = ' . (int)$id);
            return $id;
        }
        $cred = SyncMasterApi::generateCredentials();
        $data['api_key'] = pSQL($cred['api_key']);
        $data['api_secret'] = pSQL($cred['api_secret']);
        $data['date_add'] = date('Y-m-d H:i:s');
        Db::getInstance()->insert('sync_connections', $data);
        $newId = (int)Db::getInstance()->Insert_ID();
        SyncMasterFieldConfig::initDefaults($newId, $idMode, false);
        return $newId;
    }

    private function saveSlaveConnection($id)
    {
        $code = trim((string)Tools::getValue('connection_code'));
        $name = trim((string)Tools::getValue('name'));
        $data = array('active' => (int)(bool)Tools::getValue('active'), 'date_upd' => date('Y-m-d H:i:s'));
        $parsed = null;
        if ($code !== '') {
            $parsed = SyncMasterApi::parseConnectionCode($code);
            if (!$parsed) {
                $this->msg('error', 'El código de conexión no es válido. Cópialo entero desde la maestra (empieza por SM2.).');
                return false;
            }
            $data['remote_url'] = pSQL($parsed['remote_url']);
            $data['api_key']    = pSQL($parsed['api_key']);
            $data['api_secret'] = pSQL($parsed['api_secret']);
            $data['id_mode']    = $parsed['id_mode'];
        } elseif (!$id) {
            $this->msg('error', 'Pega el código de conexión que te da la maestra.');
            return false;
        }
        if ($name !== '' || $parsed) {
            $data['name'] = pSQL($name !== '' ? $name : ($parsed['name'] ?: 'Maestra'));
        }
        if ($id) {
            Db::getInstance()->update('sync_connections', $data, 'id_connection = ' . (int)$id);
            return $id;
        }
        $data['date_add'] = date('Y-m-d H:i:s');
        Db::getInstance()->insert('sync_connections', $data);
        $newId = (int)Db::getInstance()->Insert_ID();
        SyncMasterFieldConfig::initDefaults($newId, $parsed['id_mode'], true);
        return $newId;
    }

    private function pickConnection()
    {
        $connections = $this->getConnections();
        $id = (int)Tools::getValue('id_connection');
        if (!$id && $connections) {
            $id = (int)$connections[0]['id_connection'];
        }
        return array($connections, $id ? $this->getConnection($id) : false);
    }

    // =========================================================================
    // CAMPOS
    // =========================================================================

    private function pageFields()
    {
        list($connections, $conn) = $this->pickConnection();
        if (!$conn) {
            $this->msg('warning', 'Primero crea una conexión.');
            return '';
        }
        $id = (int)$conn['id_connection'];
        SyncMasterFieldConfig::ensureFields($id);
        $isMaster = $this->role() === self::ROLE_MASTER;

        if (Tools::isSubmit('submitSmFields')) {
            $before = SyncMasterFieldConfig::getForConnection($id);
            foreach (SyncMasterFieldConfig::getAllFields() as $group => $g) {
                foreach ($g['fields'] as $field) {
                    $row = $before[$field];
                    if ($isMaster) {
                        $row['sync_enabled'] = Tools::getValue('field_' . $field) ? 1 : 0;
                        if (in_array($field, SyncMasterFieldConfig::priceFields())) {
                            $rule = Tools::getValue('price_rule_' . $field);
                            $row['price_rule'] = in_array($rule, array('none', 'percent_inc', 'percent_dec', 'fixed_inc', 'fixed_dec')) ? $rule : 'none';
                            $row['price_value'] = (float)str_replace(',', '.', Tools::getValue('price_value_' . $field));
                        }
                    } else {
                        $policy = Tools::getValue('policy_' . $field);
                        $row['overwrite_policy'] = in_array($policy, array('always', 'if_untouched', 'never')) ? $policy : 'always';
                    }
                    SyncMasterFieldConfig::saveField($id, $group, $field, $row);
                }
            }
            $msg = 'Campos guardados.';
            if ($isMaster) {
                $after = SyncMasterFieldConfig::getForConnection($id);
                $changed = (int)$before['discounts']['sync_enabled'] !== (int)$after['discounts']['sync_enabled']
                    || $before['price']['price_rule'] !== $after['price']['price_rule']
                    || (float)$before['price']['price_value'] !== (float)$after['price']['price_value'];
                if ($changed) {
                    $n = SyncMasterQueue::enqueueAll($id);
                    $msg .= ' Como han cambiado los precios especiales o la regla de precio, ' . $n . ' productos se van a reenviar a esta tienda.';
                }
            }
            return $this->redirect('fields', '&id_connection=' . $id, $msg);
        }

        $config = SyncMasterFieldConfig::getForConnection($id);
        $groups = array();
        foreach (SyncMasterFieldConfig::getAllFields() as $group => $g) {
            $rows = array();
            foreach ($g['fields'] as $field) {
                $rows[] = array(
                    'field'   => $field,
                    'label'   => SyncMasterFieldConfig::getLabel($field),
                    'config'  => isset($config[$field]) ? $config[$field] : array(),
                    'always'  => in_array($field, SyncMasterFieldConfig::alwaysFields()),
                    'pricing' => in_array($field, SyncMasterFieldConfig::priceFields()),
                );
            }
            $groups[] = array('label' => $g['label'], 'rows' => $rows);
        }
        return $this->fetchTpl('fields.tpl', array(
            'sm_connections' => $connections,
            'sm_conn'        => $conn,
            'sm_groups'      => $groups,
            'sm_rules'       => array('none' => 'Precio de la maestra', 'percent_inc' => 'Subir un %', 'percent_dec' => 'Bajar un %',
                'fixed_inc' => 'Sumar un importe (€)', 'fixed_dec' => 'Restar un importe (€)'),
        ));
    }

    // =========================================================================
    // HIJA: IVA, IDIOMAS Y PROTEGIDOS
    // =========================================================================

    /** Grupos de IVA e idiomas de la maestra (se guardan para poder trabajar si no responde) */
    private function masterInfo(array $conn, $refresh = false)
    {
        $key = 'SYNCMASTER_INFO_' . (int)$conn['id_connection'];
        $cached = json_decode((string)Configuration::get($key), true);
        if (!$refresh && is_array($cached) && !empty($cached['at']) && $cached['at'] > time() - 3600) {
            return $cached;
        }
        $api = new SyncMasterApi($conn['remote_url'], $conn['api_key'], $conn['api_secret']);
        $r = $api->getMasterInfo();
        if (!empty($r['success']) && !empty($r['response']['tax_groups'])) {
            $info = $r['response'];
            $info['at'] = time();
            Configuration::updateValue($key, json_encode($info));
            return $info;
        }
        $this->msg('warning', 'No se pudo leer la maestra ahora mismo' . (!empty($r['error']) ? ' (' . Tools::safeOutput($r['error']) . ')' : '')
            . (is_array($cached) ? '. Se muestran los datos que se guardaron la última vez.' : '.'));
        return is_array($cached) ? $cached : array('tax_groups' => array(), 'languages' => array(), 'default_iso' => '');
    }

    private function pageTax()
    {
        list($connections, $conn) = $this->pickConnection();
        if (!$conn) {
            $this->msg('warning', 'Primero conecta esta tienda con la maestra.');
            return '';
        }
        $id = (int)$conn['id_connection'];
        if (Tools::isSubmit('submitSmTax')) {
            $map = array();
            $postedTax = Tools::getValue('tax_map');
            foreach (is_array($postedTax) ? $postedTax : array() as $masterId => $localId) {
                if ((string)$localId !== '') {
                    $map[(string)(int)$masterId] = (int)$localId;
                }
            }
            Db::getInstance()->update('sync_connections', array(
                'tax_map'    => pSQL(json_encode($map)),
                'price_mode' => Tools::getValue('price_mode') === 'incl' ? 'incl' : 'excl',
            ), 'id_connection = ' . $id);
            return $this->redirect('tax', '&id_connection=' . $id, 'IVA guardado. Los productos que estaban retenidos por el IVA entran en la próxima sincronización.');
        }

        $info = $this->masterInfo($conn, (bool)Tools::getValue('refresh'));
        $local = SyncMasterVersionCompat::getTaxGroups();
        $saved = json_decode((string)$conn['tax_map'], true);
        $saved = is_array($saved) ? $saved : array();
        $rows = array();
        foreach ($info['tax_groups'] as $mg) {
            $selected = isset($saved[(string)$mg['id']]) ? (string)$saved[(string)$mg['id']] : '';
            $suggested = '';
            if ($selected === '') {
                foreach ($local as $lg) {
                    if (Tools::strtolower($lg['name']) === Tools::strtolower($mg['name'])) {
                        $suggested = (string)$lg['id'];
                    }
                }
            }
            $rows[] = array('master' => $mg, 'selected' => $selected, 'suggested' => $suggested);
        }
        return $this->fetchTpl('tax.tpl', array(
            'sm_connections' => $connections,
            'sm_conn'        => $conn,
            'sm_rows'        => $rows,
            'sm_local'       => $local,
            'sm_country'     => Country::getNameById((int)$this->context->language->id, (int)Configuration::get('PS_COUNTRY_DEFAULT')),
            'sm_master_country' => isset($info['country']) ? $info['country'] : '',
        ));
    }

    private function pageLangs()
    {
        list($connections, $conn) = $this->pickConnection();
        if (!$conn) {
            $this->msg('warning', 'Primero conecta esta tienda con la maestra.');
            return '';
        }
        $id = (int)$conn['id_connection'];
        if (Tools::isSubmit('submitSmLangs')) {
            $map = array();
            $postedMap = Tools::getValue('lang_map');
            foreach (is_array($postedMap) ? $postedMap : array() as $idLang => $iso) {
                $map[(string)(int)$idLang] = preg_replace('/[^a-z\-]/', '', Tools::strtolower((string)$iso));
            }
            Db::getInstance()->update('sync_connections', array('lang_map' => pSQL(json_encode($map))), 'id_connection = ' . $id);
            return $this->redirect('langs', '&id_connection=' . $id, 'Idiomas guardados. Se aplican en los próximos envíos de la maestra.');
        }
        $info = $this->masterInfo($conn, (bool)Tools::getValue('refresh'));
        $targets = SyncMasterImporter::langTargets($conn);
        $rows = array();
        foreach (Language::getLanguages(false) as $l) {
            $rows[] = array('lang' => $l, 'selected' => isset($targets[(int)$l['id_lang']]) ? $targets[(int)$l['id_lang']] : '');
        }
        return $this->fetchTpl('langs.tpl', array(
            'sm_connections'  => $connections,
            'sm_conn'         => $conn,
            'sm_rows'         => $rows,
            'sm_master_langs' => $info['languages'],
            'sm_default_lang' => (int)Configuration::get('PS_LANG_DEFAULT'),
        ));
    }

    private function pageProtected()
    {
        list($connections, $conn) = $this->pickConnection();
        if (!$conn) {
            $this->msg('warning', 'Primero conecta esta tienda con la maestra.');
            return '';
        }
        $id = (int)$conn['id_connection'];
        $action = (string)Tools::getValue('sm_action');
        if ($action === 'reset' || $action === 'reset_resend') {
            $masterIds = array_filter(array_map('intval', (array)Tools::getValue('master_ids', Tools::getValue('master_id') ? array(Tools::getValue('master_id')) : array())));
            if (Tools::getValue('all')) {
                $rows = Db::getInstance()->executeS(
                    'SELECT master_id FROM `' . _DB_PREFIX_ . 'sync_id_map` WHERE id_connection = ' . $id . ' AND entity_type = \'product\' AND protected_fields <> \'\''
                ) ?: array();
                $masterIds = array_map('intval', array_column($rows, 'master_id'));
            }
            $field = Tools::getValue('field') ?: null;
            foreach ($masterIds as $mid) {
                SyncMasterImporter::resetProtection($id, $mid, $field);
            }
            $msg = count($masterIds) . ' producto(s) sin protección: la próxima vez que la maestra los envíe se actualizarán.';
            if ($action === 'reset_resend' && $masterIds) {
                $api = new SyncMasterApi($conn['remote_url'], $conn['api_key'], $conn['api_secret']);
                $r = $api->requestResend($masterIds);
                $msg = !empty($r['success']) ? count($masterIds) . ' producto(s) sin protección y pedidos de nuevo a la maestra.'
                    : $msg . ' No se pudo pedir el reenvío a la maestra: ' . $r['error'];
            }
            return $this->redirect('protected', '&id_connection=' . $id, $msg);
        }

        $rows = Db::getInstance()->executeS(
            'SELECT m.master_id, m.local_id, m.protected_fields, m.last_sync, pl.name
             FROM `' . _DB_PREFIX_ . 'sync_id_map` m
             LEFT JOIN `' . _DB_PREFIX_ . 'product_lang` pl ON pl.id_product = m.local_id AND pl.id_lang = ' . (int)$this->context->language->id . '
             WHERE m.id_connection = ' . $id . ' AND m.entity_type = \'product\' AND m.protected_fields IS NOT NULL AND m.protected_fields <> \'\'
             GROUP BY m.id_map ORDER BY m.last_sync DESC LIMIT 300'
        ) ?: array();
        foreach ($rows as &$r) {
            $fields = json_decode($r['protected_fields'], true) ?: array();
            $r['fields'] = array();
            foreach ($fields as $f) {
                $r['fields'][] = array('field' => $f, 'label' => SyncMasterFieldConfig::getLabel($f));
            }
            $r['last_sync_fmt'] = $r['last_sync'] ? self::fmtDate($r['last_sync']) : '';
            $r['edit_url'] = $this->productAdminUrl((int)$r['local_id']);
        }
        unset($r);
        return $this->fetchTpl('protected.tpl', array('sm_connections' => $connections, 'sm_conn' => $conn, 'sm_rows' => $rows));
    }

    private function productAdminUrl($idProduct)
    {
        if (version_compare(_PS_VERSION_, '1.7.0', '>=')) {
            try {
                return $this->context->link->getAdminLink('AdminProducts', true, array('id_product' => (int)$idProduct));
            } catch (Exception $e) {
            }
        }
        return $this->context->link->getAdminLink('AdminProducts') . '&id_product=' . (int)$idProduct . '&updateproduct';
    }

    // =========================================================================
    // CARGA INICIAL (maestra)
    // =========================================================================

    private function pageSync()
    {
        $action = (string)Tools::getValue('sm_action');
        $idConn = (int)Tools::getValue('id_connection');
        $idJob  = (int)Tools::getValue('id_job');
        switch ($action) {
            case 'start':
                $conn = $this->getConnection($idConn);
                if (!$conn || !$conn['active']) {
                    $this->msg('error', 'La conexión no existe o está desactivada.');
                    break;
                }
                $api = new SyncMasterApi($conn['remote_url'], $conn['api_key'], $conn['api_secret']);
                $shake = $api->handshake(array('batch_size' => (int)$conn['batch_size']));
                if (empty($shake['success'])) {
                    $this->msg('error', 'No se puede conectar con la tienda hija: ' . Tools::safeOutput($shake['error']));
                    break;
                }
                SyncMasterInitialJob::startOrResume($idConn, (bool)Tools::getValue('skip_images'));
                return $this->redirect('sync', '', 'Carga iniciada. Puedes seguirla aquí o dejar que la haga el cron.');
            case 'pause':
                SyncMasterInitialJob::pauseJob($idJob);
                return $this->redirect('sync');
            case 'resume':
                Db::getInstance()->update('sync_initial_job', array('status' => 'running', 'last_activity' => date('Y-m-d H:i:s')), 'id_job = ' . $idJob);
                return $this->redirect('sync');
            case 'cancel':
                SyncMasterInitialJob::cancelJob($idJob);
                return $this->redirect('sync');
        }

        $jobs = Db::getInstance()->executeS(
            'SELECT j.*, c.name AS connection_name FROM `' . _DB_PREFIX_ . 'sync_initial_job` j
             LEFT JOIN `' . _DB_PREFIX_ . 'sync_connections` c ON c.id_connection = j.id_connection
             ORDER BY j.date_add DESC LIMIT 20'
        ) ?: array();
        $phases = array('categories' => 'Categorías', 'manufacturers' => 'Marcas', 'attributes' => 'Atributos', 'features' => 'Características',
            'products' => 'Productos', 'images' => 'Imágenes', 'verification' => 'Comprobación final');
        $statuses = array('pending' => 'Pendiente', 'running' => 'En marcha', 'paused' => 'Pausada', 'done' => 'Terminada', 'failed' => 'Cancelada');
        foreach ($jobs as &$j) {
            $j['phase_label'] = isset($phases[$j['phase']]) ? $phases[$j['phase']] : $j['phase'];
            $j['status_label'] = isset($statuses[$j['status']]) ? $statuses[$j['status']] : $j['status'];
            $j['date_fmt'] = self::fmtDate($j['date_add']);
            $j['done_fmt'] = $j['completed_at'] ? self::fmtDate($j['completed_at']) : '';
        }
        unset($j);
        return $this->fetchTpl('sync.tpl', array(
            'sm_connections' => $this->getConnections(true),
            'sm_jobs'        => $jobs,
            'sm_phases'      => $phases,
            'sm_counts'      => array(
                'products'   => (int)Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'product`'),
                'categories' => (int)Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'category` WHERE id_category > 2'),
                'images'     => (int)Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'image`'),
            ),
        ));
    }

    // =========================================================================
    // REGISTROS
    // =========================================================================

    private function pageLogs()
    {
        $action = (string)Tools::getValue('sm_action');
        switch ($action) {
            case 'clear':
                Db::getInstance()->execute('TRUNCATE `' . _DB_PREFIX_ . 'sync_log`');
                return $this->redirect('logs', '', 'Registros borrados.');
            case 'clear_failed':
                Db::getInstance()->delete('sync_queue', 'status = \'failed\'');
                return $this->redirect('logs', '', 'Fallidos borrados de la cola.');
            case 'retry_all':
                SyncMasterQueue::retryAll();
                return $this->redirect('logs', '', 'Los fallidos vuelven a la cola.');
        }
        $idConn = (int)Tools::getValue('filter_connection');
        $status = (string)Tools::getValue('filter_status');
        if (!in_array($status, array('success', 'warning', 'error'))) {
            $status = '';
        }
        $logs = SyncMasterLogger::getRecent(300, $idConn ?: null, $status ?: null);
        foreach ($logs as &$l) {
            $l['date'] = self::fmtDate($l['date_add']);
        }
        unset($l);
        $failed = Db::getInstance()->executeS(
            'SELECT q.*, c.name AS connection_name FROM `' . _DB_PREFIX_ . 'sync_queue` q
             LEFT JOIN `' . _DB_PREFIX_ . 'sync_connections` c ON c.id_connection = q.id_connection
             WHERE q.status = \'failed\' ORDER BY q.date_add DESC LIMIT 100'
        ) ?: array();
        foreach ($failed as &$f) {
            $f['date'] = self::fmtDate($f['date_add']);
        }
        unset($f);
        return $this->fetchTpl('logs.tpl', array(
            'sm_logs'        => $logs,
            'sm_failed'      => $failed,
            'sm_connections' => $this->getConnections(),
            'sm_filter_conn' => $idConn,
            'sm_filter_status' => $status,
            'sm_queue'       => SyncMasterQueue::getStats(),
        ));
    }

    // =========================================================================
    // AJUSTES
    // =========================================================================

    private function pageSettings()
    {
        if (Tools::isSubmit('submitSmSettings')) {
            $role = Tools::getValue('SYNCMASTER_ROLE');
            if (in_array($role, array(self::ROLE_MASTER, self::ROLE_SLAVE)) && $role !== $this->role()) {
                if ($this->getConnections() && !Tools::getValue('confirm_role')) {
                    $this->msg('error', 'Esta tienda tiene conexiones creadas. Para cambiar el papel marca «Sí, cambiar el papel» (las conexiones del papel anterior dejarán de funcionar: bórralas y créalas de nuevo).');
                } else {
                    Configuration::updateValue('SYNCMASTER_ROLE', $role);
                    $this->syncHooks();
                }
            }
            Configuration::updateValue('SYNCMASTER_LOG_RETENTION', max(1, min(365, (int)Tools::getValue('SYNCMASTER_LOG_RETENTION'))));
            if (!$this->smMessages['error']) {
                return $this->redirect('settings', '', 'Ajustes guardados.');
            }
        }
        if (Tools::getValue('sm_action') === 'reset' && Tools::getValue('sm_reset_confirm') === '1') {
            SyncMasterSchema::drop();
            SyncMasterSchema::create();
            Configuration::updateValue('SYNCMASTER_ROLE', '');
            $this->syncHooks();
            return $this->redirect('dashboard', '', 'Módulo puesto a cero: conexiones, cola, registros y emparejamientos borrados.');
        }

        $form = array('form' => array(
            'legend' => array('title' => 'Ajustes', 'icon' => 'icon-cogs'),
            'input' => array(
                array('type' => 'radio', 'label' => 'Esta tienda es', 'name' => 'SYNCMASTER_ROLE', 'values' => array(
                    array('id' => 'r_master', 'value' => self::ROLE_MASTER, 'label' => 'Maestra (envía los productos)'),
                    array('id' => 'r_slave', 'value' => self::ROLE_SLAVE, 'label' => 'Hija (recibe los productos)'),
                )),
                array('type' => 'checkbox', 'label' => '', 'name' => 'confirm', 'values' => array(
                    'query' => array(array('id' => 'role', 'name' => 'Sí, cambiar el papel aunque haya conexiones')), 'id' => 'id', 'name' => 'name',
                )),
                array('type' => 'text', 'label' => 'Días que se guardan los registros', 'name' => 'SYNCMASTER_LOG_RETENTION', 'col' => 2),
            ),
            'submit' => array('title' => 'Guardar'),
        ));
        $helper = $this->newHelperForm('settings', 'submitSmSettings', array(
            'SYNCMASTER_ROLE' => $this->role(),
            'confirm_role' => 0,
            'SYNCMASTER_LOG_RETENTION' => (int)Configuration::get('SYNCMASTER_LOG_RETENTION') ?: 30,
        ));
        return $helper->generateForm(array($form)) . $this->fetchTpl('settings_reset.tpl', array());
    }
}
