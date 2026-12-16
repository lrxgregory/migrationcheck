<?php
/**
 * Fixture: override of a non-sensitive class, shipped by a module.
 */
class Tag extends TagCore
{
    public function labWarningMarker()
    {
        return true;
    }
}
