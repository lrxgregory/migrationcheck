<?php
/**
 * Core files changed by hand: compares them with the MD5 lists PrestaShop publishes for each version.
 *
 * The lists are shipped in data/core-files.txt: nothing is downloaded, nothing is sent.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GlMigrationCoreFiles
{
    // Enough to see a change (1 chance in 16 million to miss one), and half the weight of the module.
    const HASH_LENGTH = 6;

    // Replaced by the tests.
    public static $listFile = __DIR__ . '/../data/core-files.txt';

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
     * @return array|null path => short hash, null when the module does not know this version
     */
    public static function reference($version)
    {
        $handle = is_readable(self::$listFile) ? fopen(self::$listFile, 'r') : false;
        if (!$handle) {
            return null;
        }
        // Read line by line: the list holds every version, only the hashes of one are kept in memory.
        $versionNumber = self::versionNumber($handle, $version);
        $hashes = array();
        while ($versionNumber !== false && ($line = fgets($handle)) !== false) {
            $fields = explode("\t", rtrim($line, "\n"));
            $path = array_shift($fields);
            $hash = self::hashForVersion($fields, $versionNumber);
            if ($hash !== null) {
                $hashes[$path] = $hash;
            }
        }
        fclose($handle);

        return empty($hashes) ? null : $hashes;
    }

    /**
     * @param array  $reference   see reference()
     * @param string $adminFolder current name of the admin folder, renamed on every shop
     *
     * @return array modified, missing, unreadable: paths in this shop, count: number of files compared
     */
    public static function compare(array $reference, $rootDir, $adminFolder)
    {
        $result = array('modified' => array(), 'missing' => array(), 'unreadable' => array(), 'count' => 0);
        foreach ($reference as $path => $hash) {
            $shopPath = self::shopPath($path, $adminFolder);
            $file = $rootDir . '/' . $shopPath;
            if (!is_file($file)) {
                if (self::isCodeFile($path)) {
                    ++$result['count'];
                    $result['missing'][] = $shopPath;
                }
                continue;
            }
            if (!is_readable($file)) {
                $result['unreadable'][] = $shopPath;
                continue;
            }
            ++$result['count'];
            if (!self::isSameFile($file, $hash)) {
                $result['modified'][] = $shopPath;
            }
        }

        return $result;
    }

    /**
     * Position of the version in the first line of the list, false when the module does not know it.
     */
    private static function versionNumber($handle, $version)
    {
        $header = rtrim(fgets($handle), "\n");
        $versions = explode("\t", $header);

        return array_search($version, $versions, true);
    }

    /**
     * @param array $fields "hash ranges" of one file, e.g. array("98055f 0-59", "f9801a 60-96")
     *
     * @return string|null null when the file is not part of this version
     */
    private static function hashForVersion(array $fields, $versionNumber)
    {
        foreach ($fields as $field) {
            list($hash, $ranges) = explode(' ', $field);
            if (self::isInRanges($versionNumber, $ranges)) {
                return $hash;
            }
        }

        return null;
    }

    /**
     * The lists say "admin/": every shop renames this folder.
     */
    private static function shopPath($path, $adminFolder)
    {
        $isAdminFile = strpos($path, 'admin/') === 0;

        return $isAdminFile ? $adminFolder . substr($path, strlen('admin')) : $path;
    }

    /**
     * A missing composer.lock, .project or *.dist is common after a deployment and does not matter.
     */
    private static function isCodeFile($path)
    {
        return preg_match('/\.(php|tpl|twig|js|css|xml|xlf|yml|yaml)$/', $path) === 1;
    }

    /**
     * @param string $ranges e.g. "0-12,15-15"
     */
    private static function isInRanges($number, $ranges)
    {
        foreach (explode(',', $ranges) as $range) {
            list($first, $last) = explode('-', $range);
            if ($number >= (int) $first && $number <= (int) $last) {
                return true;
            }
        }

        return false;
    }

    public static function shortHash($md5)
    {
        return substr($md5, 0, self::HASH_LENGTH);
    }

    /**
     * Used to generate the list: it only holds the files to check.
     */
    public static function isChecked($path)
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
        if (self::shortHash(md5_file($file)) === $hash) {
            return true;
        }
        $content = file_get_contents($file);
        $unixContent = str_replace("\r\n", "\n", $content);

        return self::shortHash(md5($unixContent)) === $hash;
    }
}
