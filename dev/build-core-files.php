<?php
/**
 * Generates data/core-files.txt from the MD5 lists PrestaShop publishes for each version.
 *
 * One line per file: path, then each different content with the versions that share it. Most files
 * do not change between two versions, so all the lists together weigh about as much as two of them.
 *
 * Usage: php dev/build-core-files.php <folder that keeps the downloaded lists, outside the module>
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
ini_set('memory_limit', '2G');

const LIST_URL = 'https://api.prestashop.com/xml/md5/%s.xml';

$downloadDirectory = isset($argv[1]) ? rtrim($argv[1], '/') : '';
if ($downloadDirectory === '' || !is_dir($downloadDirectory)) {
    fwrite(STDERR, "Usage: php dev/build-core-files.php <existing folder for the downloaded lists>\n");
    exit(1);
}

define('_PS_VERSION_', 'dev');
$root = dirname(__DIR__);
require $root . '/classes/GlMigrationCoreFiles.php';

function fail($message)
{
    fwrite(STDERR, $message . ", nothing written\n");
    exit(1);
}

function downloadedList($version, $directory)
{
    $file = $directory . '/' . $version . '.xml';
    if (!is_file($file)) {
        $context = stream_context_create(array('http' => array('timeout' => 60)));
        $content = @file_get_contents(sprintf(LIST_URL, $version), false, $context);
        if (!$content) {
            fail("No list for PrestaShop $version");
        }
        file_put_contents($file, $content);
    }

    return file_get_contents($file);
}

/** Adds the files of a folder of the XML list to $hashes (path => MD5). */
function collectHashes(SimpleXMLElement $folder, $prefix, array &$hashes)
{
    foreach ($folder->children() as $node) {
        $path = $prefix . $node['name'];
        if ($node->getName() === 'md5file') {
            $hashes[$path] = strtolower(trim((string) $node));
        } else {
            collectHashes($node, $path . '/', $hashes);
        }
    }
}

/** 0,1,2,5 => "0-2,5-5" */
function ranges(array $numbers)
{
    $ranges = array();
    $start = $previous = array_shift($numbers);
    foreach ($numbers as $number) {
        if ($number !== $previous + 1) {
            $ranges[] = $start . '-' . $previous;
            $start = $number;
        }
        $previous = $number;
    }
    $ranges[] = $start . '-' . $previous;

    return implode(',', $ranges);
}

// Same versions as the database structures.
$schemas = require $root . '/data/schema/versions.php';
$versions = array_keys($schemas);

$contents = array(); // path => short hash => version numbers
foreach ($versions as $number => $version) {
    $xml = simplexml_load_string(downloadedList($version, $downloadDirectory), 'SimpleXMLElement', LIBXML_NONET);
    if ($xml === false || !isset($xml->ps_root_dir)) {
        fail("Unreadable list for PrestaShop $version");
    }
    $hashes = array();
    collectHashes($xml->ps_root_dir, '', $hashes);

    $checkedCount = 0;
    foreach ($hashes as $path => $hash) {
        if (!GlMigrationCoreFiles::isChecked($path)) {
            continue;
        }
        if (!preg_match('/^[0-9a-f]{32}$/', $hash) || preg_match('/[\t\r\n]/', $path)) {
            fail("Unexpected entry for PrestaShop $version: $path");
        }
        ++$checkedCount;
        $contents[$path][GlMigrationCoreFiles::shortHash($hash)][] = $number;
    }
    // Every PrestaShop since 1.7 has more than 10,000 core files: fewer means a broken list.
    if ($checkedCount < 10000) {
        fail("Only $checkedCount files for PrestaShop $version");
    }
}
ksort($contents);

$lines = GlMigrationCoreFiles::$header;
$lines[] = implode("\t", $versions);
foreach ($contents as $path => $hashes) {
    $line = $path;
    foreach ($hashes as $hash => $numbers) {
        $line .= "\t" . $hash . ' ' . ranges($numbers);
    }
    $lines[] = $line;
}
$target = $root . '/data/core-files.txt';
file_put_contents($target, implode("\n", $lines) . "\n");

echo count($versions) . ' versions, ' . count($contents) . ' files, ' . round(filesize($target) / 1e6, 1) . " MB\n";
