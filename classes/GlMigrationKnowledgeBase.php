<?php
/**
 * Breaking changes between PrestaShop 1.7 and 8.x / 9.x, used by the checks.
 *
 * Sources (fetched 2026-12-14, keep this list in sync with them):
 *  - https://devdocs.prestashop-project.org/8/modules/core-updates/8.0/
 *  - https://devdocs.prestashop-project.org/9/modules/core-updates/9.0/
 *  - https://devdocs.prestashop-project.org/8/basics/installation/system-requirements/
 *  - https://devdocs.prestashop-project.org/9/basics/installation/system-requirements/
 *
 * Written for PHP 5.6+ on purpose: the module must install on old 1.7 shops.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GlMigrationKnowledgeBase
{
    const TARGET_17 = '1.7';
    const TARGET_8 = '8';
    const TARGET_9 = '9';

    /**
     * Steps left for a shop, in order: last 1.7, last 8, last 9. A 1.6 shop skips the 1.7 step,
     * it goes to a fresh install of 8 or 9. The versions are the ones of the data/core-*.php files.
     *
     * @return array target => exact version, empty when the shop is already on the last version
     */
    public static function route($currentVersion)
    {
        $steps = array(
            self::TARGET_17 => '1.7.8.11',
            self::TARGET_8 => '8.2.9',
            self::TARGET_9 => '9.2.1',
        );
        if (version_compare($currentVersion, '1.7.0.0', '<')) {
            unset($steps[self::TARGET_17]);
        }
        foreach ($steps as $target => $version) {
            if (version_compare($currentVersion, $version, '>=')) {
                unset($steps[$target]);
            }
        }

        return $steps;
    }

    /**
     * Supported PHP range per target major version: array(min, max excluded).
     */
    public static function phpRange($target)
    {
        $ranges = array(
            self::TARGET_17 => array('7.1.3', '8.0.0'),
            self::TARGET_8 => array('7.2.5', '8.2.0'),
            self::TARGET_9 => array('8.1.0', '8.6.0'),
        );

        return $ranges[$target];
    }

    /**
     * Hooks of 1.7.8 that the target version never runs (lowercase for comparison).
     * Checked against the 1.7.8.11, 8.2.9 and 9.2.1 sources on 2026-12-16. The hooks named after
     * a removed admin controller are deduced by the scanner, not listed here.
     */
    public static function removedHooks($target)
    {
        if ($target === self::TARGET_17) {
            return array();
        }
        // Named after the Attribute class, renamed ProductAttribute in 8.0.
        $removedIn8 = array(
            'actionObjectAttributeAddAfter',
            'actionObjectAttributeUpdateBefore', 'actionObjectAttributeUpdateAfter',
            'actionObjectAttributeDeleteBefore', 'actionObjectAttributeDeleteAfter',
        );
        $removedIn9 = array(
            'actionObjectAttributeAddBefore', 'actionAjaxDieBefore', 'actionProductActivation',
            'actionAdminProductsListingFieldsModifier', 'actionAdminProductsListingResultsModifier',
            'actionAdminActivateBefore', 'actionAdminActivateAfter',
            'actionAdminDeactivateBefore', 'actionAdminDeactivateAfter',
            'actionAdminSortBefore', 'actionAdminSortAfter',
            'actionAdminProductsControllerActivateBefore', 'actionAdminProductsControllerActivateAfter',
            'actionAdminProductsControllerDeactivateBefore', 'actionAdminProductsControllerDeactivateAfter',
            'actionAdminProductsControllerDeleteBefore', 'actionAdminProductsControllerDeleteAfter',
            'actionAdminProductsControllerDuplicateBefore', 'actionAdminProductsControllerDuplicateAfter',
            'actionAdminProductsControllerSortBefore', 'actionAdminProductsControllerSortAfter',
            'actionAdminLoginControllerBefore',
            'actionAdminLoginControllerLoginBefore', 'actionAdminLoginControllerLoginAfter',
            'actionAdminLoginControllerForgotBefore', 'actionAdminLoginControllerForgotAfter',
            'actionAdminLoginControllerResetBefore', 'actionAdminLoginControllerResetAfter',
        );

        $hooks = $target === self::TARGET_9 ? array_merge($removedIn8, $removedIn9) : $removedIn8;

        return array_map('strtolower', $hooks);
    }

    /**
     * Hooks still run by the remaining legacy admin pages, but no longer by the product page.
     */
    public static function partlyRemovedHooks($target)
    {
        return $target === self::TARGET_9 ? array('actionadmindeletebefore', 'actionadmindeleteafter') : array();
    }

    /**
     * Code patterns removed in each version. A target inherits the removals of earlier
     * versions (a 1.7 shop going to 9 hits both lists).
     *
     * The classes and static methods missing here are found by GlMigrationRemovedApis, which only knows
     * the major version. This list is needed for the object methods and the constants.
     *
     * Key = symbol looked up by GlMigrationSourceFile::uses(), value = version that removed it:
     * "Class::method(", "->method(", "_CONSTANT_", or a class name with its full namespace.
     * List checked against the 1.7.8, 8.0.0 and 9.0.0 sources on 2026-12-16.
     */
    public static function removedSymbols($target)
    {
        if ($target === self::TARGET_17) {
            return array();
        }
        $removedIn8 = array(
            'Tools::jsonEncode(' => '8.0', 'Tools::jsonDecode(' => '8.0',
            'Tools::array_replace(' => '8.0', 'Tools::display404Error(' => '8.0',
            'Tools::getCldr(' => '8.0', 'Tools::getSafeModeStatus(' => '8.0',
            'Tools::addonsRequest(' => '8.0',
            'Translate::getGenericAdminTranslation(' => '8.0',
            'Module::isModuleTrusted(' => '8.0', 'Module::generateTrustedXml(' => '8.0',
            'Module::checkModuleFromAddonsApi(' => '8.0',
            'Helper::renderModulesList(' => '8.0', 'Validate::isPasswd(' => '8.0',
            'Configuration::getInt(' => '8.0',
            'Product::getAttributesImpacts(' => '8.0', 'Product::deleteAttributesImpacts(' => '8.0',
            'Media::getJqueryPath(' => '8.0', '_PS_SMARTY_DIR_' => '8.0',
            'Referrer' => '8.0', 'OrderDiscount' => '8.0',
            'Attribute' => '8.0', // renamed ProductAttribute: PHP 8 has its own Attribute class
            'PrestaShop\\PrestaShop\\Core\\Addon\\Module\\ModuleManager' => '8.0',
            'PrestaShop\\PrestaShop\\Core\\Addon\\Module\\ModuleRepository' => '8.0',
            'PrestaShop\\PrestaShop\\Adapter\\Addons\\AddonsDataProvider' => '8.0',
        );

        $removedIn9 = array(
            'Tools::encrypt(' => '9.0', 'Tools::encryptIV(' => '9.0', 'Tools::displayPrice(' => '9.0',
            'Tools::displayNumber(' => '9.0', 'Tools::link_rewrite(' => '9.0',
            'Tools::stripslashes(' => '9.0', 'Tools::safePostVars(' => '9.0',
            'Tools::getBytes(' => '9.0', 'Tools::redirectLink(' => '9.0',
            'Tools::replaceByAbsoluteURL(' => '9.0', 'Tools::getDescriptionClean(' => '9.0',
            'Tools::isBright(' => '9.0', 'Tools::getBrightness(' => '9.0',
            'Tools::cleanNonUnicodeSupport(' => '9.0', 'Tools::arrayReplaceRecursive(' => '9.0',
            'Tools::clearColorListCache(' => '9.0',
            'Translate::getAdminTranslation(' => '9.0', 'Translate::smartyPostProcessTranslation(' => '9.0',
            'Validate::isAnything(' => '9.0', 'Validate::isPlaintextPassword(' => '9.0',
            'Validate::isPasswdAdmin(' => '9.0',
            '->addJquery(' => '9.0', '->addColorsToProductList(' => '9.0',
            'Cart::containsProduct(' => '9.0', '->containsProduct(' => '9.0',
            'Order::getDiscounts(' => '9.0', '->getDiscounts(' => '9.0',
            'Order::getOrderByCartId(' => '9.0', 'Order::getOrderIdsByStatus(' => '9.0',
            'Currency::getConversationRate(' => '9.0', 'SpecificPrice::setPriorities(' => '9.0',
            'Tab::getTabByIdProfile(' => '9.0',
            'PrestaShopAutoload' => '9.0',
            // The classes of the same name in Adapter\Presenter\Product are still valid.
            'PrestaShop\\PrestaShop\\Core\\Product\\ProductPresenter' => '9.0',
            'PrestaShop\\PrestaShop\\Core\\Product\\ProductListingPresenter' => '9.0',
            'PrestaShop\\PrestaShop\\Core\\Hook\\HookDispatcherAwareTrait' => '9.0',
        );

        if ($target === self::TARGET_8) {
            return $removedIn8;
        }

        return array_merge($removedIn8, $removedIn9);
    }

    /**
     * Method names too common to be sure the object is the PrestaShop one: reported as "to check".
     */
    public static function ambiguousSymbols()
    {
        return array('->containsProduct(', '->getDiscounts(');
    }

    /**
     * Core classes most often overridden whose behaviour changed a lot: the report advises to test
     * their overrides first, even when the signatures are compatible.
     */
    public static function sensitiveOverrides($target)
    {
        if ($target === self::TARGET_17) {
            return array(); // same major version: the signature comparison is enough
        }
        return array('product', 'cart', 'order', 'carrier', 'productcontroller', 'categorycontroller',
            'tools', 'link', 'dispatcher', 'frontcontroller', 'admincontroller', 'search', 'specificprice');
    }
}
