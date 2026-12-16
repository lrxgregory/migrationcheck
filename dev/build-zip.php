<?php
/**
 * Builds dist/glmigrationcheck.zip, ready to upload in the PrestaShop module manager.
 *
 * Only the entries listed here are added: tests, tools and private notes can never end up in it.
 *
 * Usage: php dev/build-zip.php
 */
if (PHP_SAPI !== 'cli') {
    exit;
}

// PrestaShop needs a folder named like the module, whatever the name of the cloned folder.
$module = 'glmigrationcheck';
$entries = array(
    'classes', 'data', 'translations', 'views',
    $module . '.php', 'index.php', 'logo.png', 'LICENSE', 'README.md', 'README_FR.md',
);

$root = dirname(__DIR__);
$files = array();
foreach ($entries as $entry) {
    $path = $root . '/' . $entry;
    if (is_file($path)) {
        $files[] = $entry;
        continue;
    }
    if (!is_dir($path)) {
        fwrite(STDERR, "Missing: $entry\n");
        exit(1);
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        $isHidden = strpos($file->getFilename(), '.') === 0; // .DS_Store
        if (!$isHidden) {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
}
sort($files);

$archive = $root . '/dist/' . $module . '.zip';
if (!is_dir(dirname($archive))) {
    mkdir(dirname($archive));
}
$zip = new ZipArchive();
if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    fwrite(STDERR, "Cannot write $archive\n");
    exit(1);
}
foreach ($files as $file) {
    $zip->addFile($root . '/' . $file, $module . '/' . $file);
}
if (!$zip->close()) {
    fwrite(STDERR, "Cannot write $archive\n");
    exit(1);
}

echo $archive . ': ' . count($files) . ' files, ' . round(filesize($archive) / 1024) . " KB\n";
