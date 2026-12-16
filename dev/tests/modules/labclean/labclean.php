<?php
/**
 * Fixture: valid code that looks like removed APIs. Nothing here may be blocking.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

use PrestaShop\PrestaShop\Adapter\Presenter\Product\ProductPresenter;

class Labclean extends Module
{
    public function __construct()
    {
        $this->name = 'labclean';
        $this->tab = 'administration';
        $this->version = '1.0.0';
        $this->author = 'Lab';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = array('min' => '1.7.0.0', 'max' => _PS_VERSION_);

        parent::__construct();

        $this->displayName = 'Lab: no blocking finding expected';
        $this->description = 'Fixture for glmigrationcheck.';
    }

    /**
     * Current presenter (Adapter namespace), not the deprecated Core\Product one.
     */
    public function presenterClass()
    {
        return ProductPresenter::class;
    }

    public function encode(array $data)
    {
        // Was Tools::jsonEncode($data) before the PrestaShop 8 cleanup.
        return json_encode($data);
    }

    /**
     * Own class whose name ends like a core one.
     */
    public function encodeWithOwnClass(array $data)
    {
        return LabTools::jsonEncode($data);
    }

    /**
     * Not the Order method, but the code alone cannot tell: expected as "to check", never blocking.
     */
    public function discountsOf($loyaltyAccount)
    {
        return $loyaltyAccount->getDiscounts();
    }
}
