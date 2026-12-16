<?php
/**
 * Fixture: override of a sensitive class, shipped by a module. Adds a method, changes no behaviour.
 */
class Cart extends CartCore
{
    public function labBlockingMarker()
    {
        return true;
    }
}
