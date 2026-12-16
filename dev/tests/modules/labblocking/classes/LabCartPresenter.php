<?php
/**
 * Fixture: extends a core class of src/. Valid in 1.7, fatal error in 8: the core method has a return type.
 * Never loaded by the module, so the lab shops keep working.
 */
use PrestaShop\PrestaShop\Adapter\Presenter\Cart\CartPresenter;

class LabCartPresenter extends CartPresenter
{
    public function present($cart, $shouldSeparateGifts = false)
    {
        return parent::present($cart, $shouldSeparateGifts);
    }
}
