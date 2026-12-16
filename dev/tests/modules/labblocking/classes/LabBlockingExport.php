<?php
if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Second file calling the same removed API: the report must list both files.
 */
class LabBlockingExport
{
    public function export(array $data)
    {
        return Tools::jsonEncode($data);
    }
}
