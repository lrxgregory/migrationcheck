<?php
/**
 * Cases that gave a wrong report once, on a fake shop built in the temp folder. Run by check.php:
 * they need their own process, the paths of the shop are constants.
 *
 * Usage: php dev/tests/check-edge-cases.php
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
error_reporting(E_ALL);

$workDir = sys_get_temp_dir() . '/glmc-edge-' . getmypid();
$shopRoot = $workDir . '/tests/shop'; // "tests" in the path of the shop: it must still be scanned

define('_PS_VERSION_', '1.7.8.11');
define('_PS_ROOT_DIR_', $shopRoot);
define('_PS_MODULE_DIR_', $shopRoot . '/modules/');
define('_PS_ADMIN_DIR_', $shopRoot . '/admin-lab');
define('_DB_PREFIX_', 'ps_');

function put($path, $code)
{
    $file = _PS_ROOT_DIR_ . '/' . $path;
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, "<?php\n" . $code);
}

function removeFolder($folder)
{
    chmod($folder, 0755);
    foreach (new FilesystemIterator($folder) as $item) {
        $item->isDir() ? removeFolder($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($folder);
}

put('classes/Tag.php', 'class TagCore extends ObjectModel { public static function deleteTagsForProduct($idProduct) {} }');
put('override/classes/Tag.php', 'class Tag extends TagCore { public function lab() {} } class TagHelper { public function help() {} }');
put('override/classes/Meta.php', 'class Meta extends MetaCore { const LAB = 1; public $lab_field; public static $definition = array(); }');
put('override/classes/Contact.php', "class Contact extends ContactCore {\n/*\n* module: labguard\n* date: 2026-01-01\n* version: 1.0.0\n*/\npublic \$lab_field; }");
put('override/classes/Tools.php', 'class Tools extends ToolsCore { public static function lab() { return self::displayPrice(1); } }');
put('override/classes/Alias.php', 'class Alias extends AliasCore { }');

put('modules/labguard/labguard.php', 'class Labguard extends Module { public function __construct() {
    // $this->ps_versions_compliancy = array("min" => "1.6", "max" => "1.6.9");
    // $this->version = "2.0.0";
    $this->version = "1.10.0";
    $this->ps_versions_compliancy = array("min" => "1.7", "max" => "9.9.9"); } }');
put('modules/labguard/Mixed.php', 'class LabMixed {
    function guarded() { if (version_compare(_PS_VERSION_, "8.0", "<")) { return Attribute::getAttributes(1); } }
    function unguarded() { return new Attribute(3); } }');
put('modules/labguard/Huge.php', 'class LabHuge {} // ' . str_repeat('x', 500000));
put('modules/labguard/vendor/lib/Skipped.php', 'class LabSkipped { function a() { return Tools::jsonDecode(1); } }');

$valid = 'class LabTwice extends CartPresenter { public function present($cart, bool $s = false): CartLazyArray {} }';
$old = 'class LabTwice extends CartPresenter { public function present($cart, $s = false) {} }';
put('modules/labtwice/labtwice.php', 'class Labtwice extends Module { public function __construct() { $this->version = "1.10.0"; } }');
put('modules/labnative/labnative.php', 'class Labnative extends Module { public function __construct() {
    $this->author = "PrestaShop"; $this->version = "2.1.0"; } }');
put('modules/labtwice/Twice.php', 'use PrestaShop\PrestaShop\Adapter\Presenter\Cart\CartPresenter;
use PrestaShop\PrestaShop\Adapter\Presenter\Cart\CartLazyArray;
if (version_compare(_PS_VERSION_, "8.0", ">=")) { ' . $valid . ' } else { ' . $old . ' }');

put('modules/labversion/labversion.php', 'class Labversion extends Module {
    function price() { if (version_compare(_PS_VERSION_, "8.0", ">=")) { return Tools::displayPrice(1); } } }');
put('modules/labcipher/labcipher.php', 'class Labcipher extends Module {
    function hash() { if (version_compare(_PS_VERSION_, "9.0", "<")) { return Tools::encrypt(1); } }
    function other($cipher) { return $cipher->encrypt(1); } }');

// Removed APIs that are not in the list written by hand.
put('modules/labremoved/labremoved.php', 'use PrestaShop\PrestaShop\Adapter\Addons\AddonsDataProvider;
class Labremoved extends Module {
    function a() { ImageType::getFormatedName("home"); ProductCore::updateQuantity(1); }
    function b() { return StockAvailable::dependsOnStock(1); }
    function c() { return new AdminReferrersController(); } }');
put('modules/labharmless/labharmless.php', 'class Labharmless extends Module {
    function a(AdminReferrersController $x) { return $x instanceof Windows || AdminReferrersController::class; }
    function b() { return Product::getProductName(1) . ImageType::labUnknown(); } }');
// Methods inherited from a core controller.
put('modules/labajax/labajax.php', 'class Labajax extends Module {}');
put('modules/labajax/controllers/front/ajax.php', 'class LabajaxAjaxModuleFrontController extends ModuleFrontController {
    function initContent() { $this->addJquery(); $this->ajaxDie("{}"); } }');
put('modules/labtrait/labtrait.php', 'class Labtrait extends Module {}');
put('modules/labtrait/controllers/front/ajax.php', 'class LabtraitAjaxModuleFrontController extends ModuleFrontController {
    use LabAjaxTrait;
    function initContent() { $this->ajaxDie("{}"); } }');
// Declared compatibility, compared with the exact version: 8.2.9.
put('modules/labmax80/labmax80.php', 'class Labmax80 extends Module { public function __construct() {
    $this->ps_versions_compliancy = array("min" => "1.7", "max" => "8.0.0"); } }');
put('modules/labmax8only/labmax8only.php', 'class Labmax8only extends Module { public function __construct() {
    $this->ps_versions_compliancy = array("min" => "1.7", "max" => "8.0"); } }');
put('modules/labmax82/labmax82.php', 'class Labmax82 extends Module { public function __construct() {
    $this->ps_versions_compliancy = array("min" => "1.7", "max" => "8.2.9"); } }');
put('modules/labmax8/labmax8.php', 'class Labmax8 extends Module { public function __construct() {
    $this->ps_versions_compliancy = array("min" => "1.7", "max" => "8"); } }');

put('modules/labown/labown.php', 'class Labown extends Module { function a() { return new FileUploader(); } }');
put('modules/labown/classes/FileUploader.php', 'class FileUploader {}');

put('modules/labbig/labbig.php', 'class Labbig extends Module {}');
for ($index = 0; $index < 400; ++$index) {
    put('modules/labbig/src/File' . $index . '.php', 'class File' . $index . ' {}');
}
// In a small module: labbig stops at the file limit, maybe before reaching this folder (the order depends on the filesystem).
put('modules/labown/locked/Hidden.php', 'class Hidden {}');
chmod(_PS_MODULE_DIR_ . 'labown/locked', 0);

class Module
{
    public static function getModulesInstalled()
    {
        return array(
            array('name' => 'labguard', 'version' => '1.10.0'),
            array('name' => 'labtwice', 'version' => '1.9.0'),
            array('name' => 'labbig', 'version' => '1.0.0'), // no version in its file
            array('name' => 'labnative', 'version' => '2.0.0'),
            array('name' => 'labversion', 'version' => '1.0.0'),
            array('name' => 'labcipher', 'version' => '1.0.0'),
            array('name' => 'labremoved', 'version' => '1.0.0'),
            array('name' => 'labharmless', 'version' => '1.0.0'),
            array('name' => 'labown', 'version' => '1.0.0'),
            array('name' => 'labmax80', 'version' => '1.0.0'),
            array('name' => 'labmax8only', 'version' => '1.0.0'),
            array('name' => 'labmax82', 'version' => '1.0.0'),
            array('name' => 'labmax8', 'version' => '1.0.0'),
            array('name' => 'labajax', 'version' => '1.0.0'),
            array('name' => 'labtrait', 'version' => '1.0.0'),
        );
    }
}

class Tools
{
    public static function file_get_contents($file)
    {
        return strpos($file, 'https://') === 0 ? false : file_get_contents($file);
    }
}

class Db
{
    public static function getInstance()
    {
        return new self();
    }

    public function executeS($sql)
    {
        return array();
    }
}

class Context
{
    public $shop;

    public static function getContext()
    {
        $context = new self();
        $context->shop = (object) array('theme_name' => 'classic');

        return $context;
    }
}

function pSQL($value)
{
    return addslashes($value);
}

$failures = 0;

function check($label, $passed)
{
    global $failures;
    $failures += $passed ? 0 : 1;
    echo ($passed ? '  ok    ' : '  FAIL  ') . $label . "\n";
}

require_once dirname(dirname(__DIR__)) . '/classes/GlMigrationScanner.php';

/** title => finding */
function reportFor($target)
{
    $scanner = new GlMigrationScanner($target);
    $report = $scanner->run();
    $findings = array();
    foreach ($report['findings'] as $finding) {
        $findings[$finding['title']] = $finding;
    }

    return $findings;
}

function severityOf(array $findings, $title)
{
    return isset($findings[$title]) ? $findings[$title]['severity'] : 'absent';
}

echo "Edge cases\n";
$findings = array();
$error = '';
try {
    $findings = reportFor('8');
    $findings9 = reportFor('9');
} catch (Exception $exception) {
    $error = $exception->getMessage();
}
removeFolder($workDir);
check('one unreadable folder does not lose the report ' . $error, $error === '');

$isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0; // root reads every folder
$expected = array(
    'Manual override of Tag' => 'warning', // its helper class is not a removed core class
    'Manual override of Meta' => 'warning', // properties and constants only
    'Override of Contact by module labguard' => 'warning',
    'Manual override of Alias' => 'absent', // empty class
    'Module labguard uses 1 removed API(s)' => 'blocking', // one use out of two has no version test
    'Module labguard declares support up to 1.6.9' => 'absent', // only in a comment
    'Module labmax80 declares support up to 8.0.0' => 'warning',
    'Module labmax8only declares support up to 8.0' => 'warning',
    'Module labmax82 declares support up to 8.2.9' => 'absent',
    'Module labmax8 declares support up to 8' => 'absent', // every 8.x
    'Module labtwice: 1 class(es) to compare with PrestaShop 8.2.9' => 'warning',
    'Module labtwice: 1 class(es) incompatible with PrestaShop 8.2.9' => 'absent',
    '1 module(s) too large to be fully checked' => 'warning',
    '1 module file(s) too large to be checked' => 'warning',
    '2 module(s) with an unfinished update' => 'warning',
    'Newer versions of your modules not checked' => 'info',
    '1 file(s) or folder(s) not readable' => $isRoot ? 'absent' : 'warning',
);
foreach ($expected as $title => $severity) {
    $actual = severityOf($findings, $title);
    check("$severity: $title" . ($actual === $severity ? '' : " (got: $actual)"), $actual === $severity);
}
$removedTitles = array(
    '8' => array($findings, 'Module labremoved uses 4 removed API(s)', 'ImageType::getFormatedName() (8), Product::updateQuantity() (8)'),
    '9' => array($findings9, 'Module labremoved uses 5 removed API(s)', 'StockAvailable::dependsOnStock() (9)'),
);
foreach ($removedTitles as $target => $definition) {
    list($targetFindings, $title, $expectedText) = $definition;
    $detail = isset($targetFindings[$title]) ? $targetFindings[$title]['detail'] : 'absent';
    check("to $target: $expectedText", strpos($detail, $expectedText) !== false);
}
$harmlessTitles = preg_grep('/lab(harmless|own) (may use|uses)/', array_merge(array_keys($findings), array_keys($findings9)));
check('no finding for a type, instanceof, ::class, or a class of the module', empty($harmlessTitles));

$expected9 = array(
    'Module labajax uses 2 removed API(s)' => 'blocking', // addJquery() is counted once
    'Module labtrait may use 1 removed API(s)' => 'warning', // the trait may provide it
    'Removed API used: Tools::displayPrice()' => 'blocking', // called with self:: in an override
    'Module labversion uses 1 removed API(s)' => 'blocking', // its test keeps 9, which removed the API
    'Module labcipher may use 1 removed API(s)' => 'warning', // the call without a test is not the one of Tools
);
foreach ($expected9 as $title => $severity) {
    $actual = severityOf($findings9, $title);
    check("to 9, $severity: $title" . ($actual === $severity ? '' : " (got: $actual)"), $actual === $severity);
}
$metaTitle = 'Manual override of Meta';
$metaLocation = isset($findings[$metaTitle]) ? $findings[$metaTitle]['location'] : '';
check($metaLocation, $metaLocation === 'override/classes/Meta.php (LAB, $lab_field, $definition)');

$upgradeTitle = '2 module(s) with an unfinished update';
$upgradeLocation = isset($findings[$upgradeTitle]) ? $findings[$upgradeTitle]['location'] : '';
check($upgradeLocation, $upgradeLocation === 'labtwice (1.9.0 → 1.10.0), labnative (2.0.0 → 2.1.0)');

// Only visible when the PHP running this script is outside the range of PrestaShop 9.
$phpTitle = 'PHP ' . PHP_VERSION . ' is not supported by PrestaShop 9';
if (isset($findings9[$phpTitle])) {
    check('1.7 to 9: do not change PHP now', strpos($findings9[$phpTitle]['detail'], 'Do not change PHP') !== false);
}
check('$private is a parameter, not a modifier', !GlMigrationSignature::isPrivate('public static ($idOrder, $private = default)'));
check('private method', GlMigrationSignature::isPrivate('private static ($idOrder)'));

exit($failures ? 1 : 0);
