<?php
/**
 * Fixture: only warnings (no declared compatibility, override of a non-sensitive class).
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class Labwarning extends Module
{
    public function __construct()
    {
        $this->name = 'labwarning';
        $this->tab = 'administration';
        $this->version = '1.0.0';
        $this->author = 'Lab';
        $this->need_instance = 0;

        parent::__construct();

        $this->displayName = 'Lab: warnings';
        $this->description = 'Fixture for glmigrationcheck.';
    }
}
