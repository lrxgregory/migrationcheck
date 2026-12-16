<?php
/**
 * Core files changed by hand: compares them with the MD5 list PrestaShop publishes for each version.
 *
 * The list is downloaded when the diagnostic runs (1 to 4 MB, too heavy to ship for every version).
 * Only the PrestaShop version number is sent.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GlMigrationCoreFiles
{
    const LIST_URL = 'https://api.prestashop.com/xml/md5/%s.xml';
    const TIMEOUT_SECONDS = 30;

    // The other folders hold content, modules, themes or generated files: they differ on every shop.
    private static $checkedFolders = array(
        'admin', 'app', 'bin', 'classes', 'config', 'controllers', 'js', 'pdf', 'src', 'tools', 'vendor', 'webservice',
    );

    // Written by PrestaShop itself. defines.inc.php: the debug mode switch of the back office edits it.
    private static $ignoredPaths = array(
        'admin/autoupgrade/', 'admin/backups/', 'admin/export/', 'admin/import/',
        'config/defines.inc.php', 'config/themes/', 'config/xml/',
    );

    /**
     * @return array|null path => MD5, null when the list cannot be downloaded or read
     */
    public static function reference($version)
    {
        if (!preg_match('/^\d+(\.\d+)+$/', $version)) {
            return null;
        }
        $url = sprintf(self::LIST_URL, $version);
        try {
            $content = Tools::file_get_contents($url, false, null, self::TIMEOUT_SECONDS);
        } catch (Exception $exception) {
            $content = false; // PrestaShop throws in debug mode: the rest of the report must survive
        }
        if (!$content) {
            return null;
        }

        $previousSetting = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($content, 'SimpleXMLElement', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previousSetting);
        if ($xml === false || !isset($xml->ps_root_dir)) {
            return null;
        }

        $hashes = array();
        self::collect($xml->ps_root_dir, '', $hashes);

        return empty($hashes) ? null : $hashes;
    }

    /**
     * @param array  $reference   see reference()
     * @param string $adminFolder current name of the admin folder, renamed on every shop
     *
     * @return array modified: paths, missing: paths, count: number of files compared
     */
    public static function compare(array $reference, $rootDir, $adminFolder)
    {
        $result = array('modified' => array(), 'missing' => array(), 'count' => 0);
        foreach ($reference as $path => $hash) {
            if (!self::isChecked($path)) {
                continue;
            }
            $isAdminFile = strpos($path, 'admin/') === 0;
            $shopPath = $isAdminFile ? $adminFolder . substr($path, strlen('admin')) : $path;
            $file = $rootDir . '/' . $shopPath;
            if (!is_file($file)) {
                // Often left out by Git or a deployment: composer.lock, .project, *.dist…
                if (preg_match('/\.(php|tpl|twig|js|css|xml|xlf|yml|yaml)$/', $path)) {
                    ++$result['count'];
                    $result['missing'][] = $shopPath;
                }
            } elseif (is_readable($file)) {
                ++$result['count'];
                if (!self::isSameFile($file, $hash)) {
                    $result['modified'][] = $shopPath;
                }
            }
        }

        return $result;
    }

    private static function collect(SimpleXMLElement $folder, $prefix, array &$hashes)
    {
        foreach ($folder->children() as $node) {
            $path = $prefix . $node['name'];
            if ($node->getName() === 'md5file') {
                $hashes[$path] = strtolower(trim((string) $node));
            } else {
                self::collect($node, $path . '/', $hashes);
            }
        }
    }

    private static function isChecked($path)
    {
        foreach (self::$ignoredPaths as $ignored) {
            if (strpos($path, $ignored) === 0) {
                return false;
            }
        }
        $slash = strpos($path, '/');
        if ($slash === false) {
            return substr($path, -4) === '.php'; // root: licences and text files do not matter
        }

        return in_array(substr($path, 0, $slash), self::$checkedFolders, true);
    }

    /**
     * An FTP transfer in text mode changes the line endings only: not a modification.
     */
    private static function isSameFile($file, $hash)
    {
        if (md5_file($file) === $hash) {
            return true;
        }
        $content = file_get_contents($file);
        $unixContent = str_replace("\r\n", "\n", $content);

        return md5($unixContent) === $hash;
    }
}
