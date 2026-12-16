<?php
/**
 * Fixture: compatible child of a core class, and a class that only shares its short name with a core one.
 * Nothing here may be reported.
 */
namespace LabClean;

use PrestaShop\PrestaShop\Adapter\Presenter\Cart\CartPresenter;

class LabCleanPresenter extends CartPresenter
{
    public function labMarker()
    {
        return true;
    }
}

class LabCleanCart extends Cart
{
    public function add()
    {
        return true;
    }
}
