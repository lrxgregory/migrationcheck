<?php
/**
 * Fixture: everything the scanner must report as blocking. The removed APIs are never executed.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/LabBlockingExport.php';

class Labblocking extends Module
{
    public function __construct()
    {
        $this->name = 'labblocking';
        $this->tab = 'administration';
        $this->version = '1.0.0';
        $this->author = 'Lab';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = array('min' => '1.7.0.0', 'max' => '1.7.99.99');

        parent::__construct();

        $this->displayName = 'Lab: blocking findings';
        $this->description = 'Fixture for glmigrationcheck.';
    }

    public function install()
    {
        return parent::install() && $this->registerHook('actionAdminLoginControllerBefore');
    }

    public function hookActionAdminLoginControllerBefore($params)
    {
    }

    public function removedApis(array $data)
    {
        $minimalQuantity = Attribute::getAttributeMinimalQty(1);

        return Tools::jsonEncode($data) . Tools::displayPrice($minimalQuantity);
    }
}
