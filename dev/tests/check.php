<?php
/**
 * Runs the real GlMigrationScanner on the fixtures, without Docker or PrestaShop: only the few
 * core classes it calls are stubbed. Does not cover the back-office page nor the hook SQL query.
 *
 * Usage: php dev/tests/check.php
 */
if (PHP_SAPI !== 'cli') {
    exit;
}
error_reporting(E_ALL);

$modulePath = dirname(dirname(__DIR__));
$scannerFile = $modulePath . '/classes/GlMigrationScanner.php';

/** Same result as a shop after install: manual override + the ones shipped by the modules. */
function buildShopRoot()
{
    $root = sys_get_temp_dir() . '/glmc-check-' . getmypid();
    $overrideDir = $root . '/override/classes';
    mkdir($overrideDir, 0777, true);
    $manual = glob(__DIR__ . '/override/classes/*.php');
    $shipped = glob(__DIR__ . '/modules/*/override/classes/*.php');
    foreach (array_merge($manual, $shipped) as $source) {
        copy($source, $overrideDir . '/' . basename($source));
    }
    mkdir($root . '/classes');
    mkdir($root . '/admin-lab');
    file_put_contents($root . '/classes/LabSame.php', "same\n");
    file_put_contents($root . '/classes/LabLineEndings.php', "same\r\n");
    file_put_contents($root . '/classes/LabModified.php', "modified\n");
    file_put_contents($root . '/admin-lab/functions.php', "same\n");

    return $root;
}

function removeShopRoot($root)
{
    foreach (array('/override/classes', '/override', '/classes', '/admin-lab', '') as $folder) {
        $files = glob($root . $folder . '/*.php');
        array_map('unlink', $files);
        rmdir($root . $folder);
    }
}

/** Same format as data/core-files.txt, with another version that must not be mixed up. */
function writeFileList($file, $damaged)
{
    $same = GlMigrationCoreFiles::shortHash(md5("same\n"));
    $lines = GlMigrationCoreFiles::$header;
    $lines = array_merge($lines, array(
        "1.7.0.0\t1.7.8.10\t1.7.8.11",
        "admin/functions.php\t$same 0-2",
        "classes/LabSame.php\tffffff 0-1\t$same 2-2",
        "classes/LabLineEndings.php\tffffff 1-1\t$same 0-0,2-2",
        "classes/LabOldVersion.php\t$same 0-1",
    ));
    if ($damaged) {
        $lines[] = "classes/LabModified.php\t$same 0-2";
        $lines[] = "classes/LabMissing.php\t$same 0-2";
    }
    file_put_contents($file, implode("\n", $lines) . "\n");
}

$shopRoot = buildShopRoot();
register_shutdown_function('removeShopRoot', $shopRoot);

define('_PS_VERSION_', '1.7.8.11');
define('_PS_ROOT_DIR_', $shopRoot);
define('_PS_ADMIN_DIR_', $shopRoot . '/admin-lab');
define('_PS_MODULE_DIR_', __DIR__ . '/modules/');
define('_DB_PREFIX_', 'ps_');

class Module
{
    public static function getModulesInstalled()
    {
        return array(array('name' => 'labblocking'), array('name' => 'labwarning'), array('name' => 'labclean'));
    }
}

class Tools
{
    public static function file_get_contents($file)
    {
        if (strpos($file, '://') !== false) {
            throw new Exception("The module must never go online: $file");
        }

        return file_get_contents($file);
    }
}

class Db
{
    public static $damaged = true;
    public static $themes = array('classic');

    public static function getInstance()
    {
        return new self();
    }

    public function executeS($sql)
    {
        if (strpos($sql, 'information_schema') !== false) {
            return shopColumns(self::$damaged);
        }
        if (strpos($sql, 'theme_name') !== false) {
            $rows = array();
            foreach (self::$themes as $theme) {
                $rows[] = array('theme_name' => $theme);
            }

            return $rows;
        }

        return array(array('module' => 'labblocking', 'hook' => 'actionAdminLoginControllerBefore'));
    }
}

function pSQL($value)
{
    return addslashes($value);
}

/** The reference structure with harmless differences, plus one real difference of each kind if damaged. */
function shopColumns($damaged)
{
    $tables = GlMigrationSchema::reference(_PS_VERSION_);
    if ($damaged) {
        unset($tables['alias'], $tables['cart']['secure_key']);
        $tables['product']['lab_note'] = 'text';
        $tables['address']['lastname'] = 'varchar(32)';
        $tables['cart']['gift_message'] = 'longtext';
    }
    $tables['cart']['id_cart'] = 'int(10) unsigned'; // same type: ignored
    $tables['lab_module_table']['id'] = 'int'; // not a core table: ignored

    $rows = array();
    foreach ($tables as $table => $columns) {
        foreach ($columns as $column => $type) {
            $rows[] = array('table_name' => 'ps_' . $table, 'column_name' => $column, 'column_type' => $type);
        }
    }

    return $rows;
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

require_once $scannerFile;

$failures = 0;

function check($label, $passed)
{
    global $failures;
    $failures += $passed ? 0 : 1;
    echo ($passed ? '  ok    ' : '  FAIL  ') . $label . "\n";
}

$shippedList = GlMigrationCoreFiles::$listFile;
$testList = $shopRoot . '/classes/core-files.php'; // .php: removed with the test shop
GlMigrationCoreFiles::$listFile = $testList;
writeFileList($testList, true);

$common = array(
    '1 core file(s) modified' => 'blocking',
    '1 core file(s) missing' => 'warning',
    'Manual override of Meta' => 'warning', // compatible: to move to a module
    'Override of Cart by module labblocking' => 'warning',
    'Override of PaymentModule by module labblocking' => 'blocking',
    'Override of Tag by module labwarning' => 'warning',
    'Module labblocking declares support up to 1.7.99.99' => 'warning',
    '1 module(s) without declared compatibility' => 'warning',
    'Newer versions of your modules not checked' => 'info',
    'Files of the default theme not checked: classic' => 'info',
);
if (GlMigrationSchema::reference(_PS_VERSION_) === null) {
    echo "Database structures not generated yet (make schemas): comparison not tested\n";
    $common['Database structure not checked'] = 'info';
} else {
    $common += array(
        '1 core table(s) missing' => 'blocking',
        '1 core column(s) missing' => 'blocking',
        '1 column(s) added to core tables' => 'warning',
        '1 core column(s) with a smaller or different type' => 'warning',
        '1 core column(s) enlarged' => 'warning',
    );
}
$expectedByTarget = array(
    '8' => $common + array('Module labblocking uses 2 removed API(s)' => 'blocking'),
    '9' => $common + array(
        'Module labblocking uses 3 removed API(s)' => 'blocking',
        'Module labclean may use 1 removed API(s)' => 'warning',
        'Module labblocking uses removed hook actionAdminLoginControllerBefore' => 'blocking',
    ),
);

foreach ($expectedByTarget as $target => $expected) {
    $targetCore = new GlMigrationCoreClasses((string) $target);
    $expected['Module labblocking: 1 class(es) incompatible with PrestaShop ' . $targetCore->version()] = 'blocking';
    echo "Target $target\n";
    $scanner = new GlMigrationScanner((string) $target);
    $report = $scanner->run();

    $actual = array();
    foreach ($report['findings'] as $finding) {
        // Depends on the PHP running this script, not on the fixtures.
        if ($finding['category'] !== 'environment') {
            $actual[$finding['title']] = $finding;
        }
    }

    foreach ($expected as $title => $severity) {
        check("$severity: $title", isset($actual[$title]) && $actual[$title]['severity'] === $severity);
    }
    foreach (array_diff_key($actual, $expected) as $title => $finding) {
        check("unexpected: $title | " . $finding['detail'], false);
    }

    $groups = array();
    foreach ($report['findings'] as $finding) {
        $groups[$finding['group']] = true;
    }
    check('groups in order: ' . implode(', ', array_keys($groups)), array_keys($groups) === array('blocking', 'move', 'warning', 'info'));
    $metaGroup = isset($actual['Manual override of Meta']) ? $actual['Manual override of Meta']['group'] : '';
    check('the manual override is to move to a module', $metaGroup === 'move');

    $apiTitle = 'Module labblocking uses '.($target == 8 ? 2 : 3) . ' removed API(s)';
    $location = isset($actual[$apiTitle]) ? $actual[$apiTitle]['location'] : '';
    $bothFiles = strpos($location, 'labblocking.php') !== false && strpos($location, 'LabBlockingExport.php') !== false;
    check("both files calling Tools::jsonEncode are listed (got: $location)", $bothFiles);

    $apiDetail = isset($actual[$apiTitle]) ? $actual[$apiTitle]['detail'] : '';
    check('API names end with ()', strpos($apiDetail, 'Tools::jsonEncode() (8.0)') !== false);

    $paymentTitle = 'Override of PaymentModule by module labblocking';
    $paymentDetail = isset($actual[$paymentTitle]) ? $actual[$paymentTitle]['detail'] : '';
    $signatureProblem = 'Incompatible with PrestaShop ' . $targetCore->version() . ': validateOrder(): ';
    check('the PaymentModule finding gives the signature problem', strpos($paymentDetail, $signatureProblem) !== false);
}

echo "Target 1.7\n";
$scanner = new GlMigrationScanner('1.7');
$report = $scanner->run();
$severities = array();
foreach ($report['findings'] as $finding) {
    $severities[$finding['title']] = $finding['severity'];
}
unset($severities['PHP ' . PHP_VERSION . ' is not supported by PrestaShop 1.7']);
$expected17 = array(
    'Manual override of Meta' => 'warning',
    'Override of Cart by module labblocking' => 'warning',
    'Override of PaymentModule by module labblocking' => 'warning',
    'Override of Tag by module labwarning' => 'warning',
    '1 module(s) without declared compatibility' => 'warning',
    'Newer versions of your modules not checked' => 'info',
    'Files of the default theme not checked: classic' => 'info',
    '1 core table(s) missing' => 'blocking',
    '1 core column(s) missing' => 'blocking',
    '1 column(s) added to core tables' => 'warning',
    '1 core column(s) with a smaller or different type' => 'warning',
    '1 core column(s) enlarged' => 'warning',
    '1 core file(s) modified' => 'blocking',
    '1 core file(s) missing' => 'warning',
);
ksort($severities);
ksort($expected17);
check('overrides are only to check: ' . json_encode(array_diff_assoc($severities, $expected17)), $severities === $expected17);
check('area: override to check', $report['areas']['override'] === array('state' => 'warning', 'count' => 4));
check('area: database blocked', $report['areas']['database'] === array('state' => 'blocked', 'count' => 2));
check('area: theme validated', $report['areas']['theme']['state'] === 'ok');

echo "Overrides a module can install\n";
$canBeShipped = new ReflectionMethod('GlMigrationScanner', 'canBeShippedByModule');
if (PHP_VERSION_ID < 80100) {
    $canBeShipped->setAccessible(true);
}
$overridePaths = array(
    'classes/Meta.php' => true,
    'modules/blog/blog.php' => true,
    'modules/blog/controllers/front/blog.php' => false,
);
foreach ($overridePaths as $path => $expectedAnswer) {
    check($path, $canBeShipped->invoke($scanner, $path) === $expectedAnswer);
}

echo "Version tests around removed APIs\n";
$samples = array(
    array(true, 'function a() { if (version_compare(_PS_VERSION_, "8.0", ">=")) { return 1; } return Tools::jsonEncode(1); }'),
    array(true, 'function a() { if (version_compare(_PS_VERSION_, "1.7", "<")) { Tools::jsonEncode(1); } }'),
    array(true, 'function a() { if (version_compare(_PS_VERSION_, "1.7.6", ">=")) { return 1; } else { Tools::jsonEncode(1); } }'),
    array(true, 'function a() { if (version_compare(_PS_VERSION_, "1.7.6", ">=")) { return 1; } return Tools::jsonEncode(1); }'),
    array(false, 'function a() { if (version_compare(_PS_VERSION_, "1.7.0.0", ">=")) { Tools::jsonEncode(1); } }'),
    array(false, 'function a() { if (version_compare(_PS_VERSION_, "1.4", "<")) { return 1; } else { return Tools::jsonEncode(1); } }'),
    array(true, 'function a() { if (empty($bCompare80)) { return Tools::jsonEncode(1); } }'),
    array(false, 'function a() { return Tools::jsonEncode(1); }'),
    array(false, 'function a() { return version_compare(1, 2); } function b() { return Tools::jsonEncode(1); }'),
    array(false, 'function a() { if (_PS_VERSION_) { Tools::jsonEncode(1); } } function b() { Tools::jsonEncode(1); }'),
);
foreach ($samples as $sample) {
    list($expectedGuard, $code) = $sample;
    $source = new GlMigrationSourceFile('<?php class Lab { ' . $code . ' }');
    check($code, $source->isGuarded('Tools::jsonEncode(', '8.0') === $expectedGuard);
}

echo "Version tests depend on the version that removed the API\n";
$samples = array(
    array(false, 'function a() { if (version_compare(_PS_VERSION_, "8.0", ">=")) { return Tools::encrypt(1); } }'),
    array(false, 'function a() { if (version_compare(_PS_VERSION_, "8", "<")) { return 1; } else { return Tools::encrypt(1); } }'),
    array(true, 'function a() { if (version_compare(_PS_VERSION_, "9", "<")) { return Tools::encrypt(1); } }'),
    array(true, 'function a() { if (version_compare(_PS_VERSION_, "9.0.0", ">=")) { return 1; } else { return Tools::encrypt(1); } }'),
    // Same method name in another class.
    array(true, 'function a() { if (version_compare(_PS_VERSION_, "9.0", "<")) { return Tools::encrypt(1); } } function b($cipher) { return $cipher->encrypt(1); }'),
    array(true, 'function encrypt() { if (version_compare(_PS_VERSION_, "9.0", "<")) { return Tools::encrypt(1); } } function b() { return self::encrypt(); }'),
    array(false, 'function a() { if (version_compare(_PS_VERSION_, "9.0", "<")) { return Tools::encrypt(1); } } function b() { return ToolsCore::encrypt(1); }'),
    // The test is outside the closure.
    array(true, 'function a($list) { if (version_compare(_PS_VERSION_, "9.0", "<")) { return array_map(function ($item) { return Tools::encrypt($item); }, $list); } }'),
);
foreach ($samples as $sample) {
    list($expectedGuard, $code) = $sample;
    $source = new GlMigrationSourceFile('<?php class Lab { ' . $code . ' }');
    check($code, $source->isGuarded('Tools::encrypt(', '9.0') === $expectedGuard);
}

$aliased = new GlMigrationSourceFile('<?php use Lab\Removed as Old; class Lab { function a() { if (version_compare(_PS_VERSION_, "8.0", "<")) { return new Old(); } } function b(Old $old) {} }');
check('aliased class under a test, type elsewhere', $aliased->isGuarded('Lab\Removed', '8'));

echo "Calls to self::, static::, parent:: and \$this->\n";
$samples = array(
    array('Tools::encrypt(', 'class Tools extends ToolsCore { function a() { return self::encrypt(1); } }'),
    array('Tools::encrypt(', 'class Tools extends ToolsCore { function a() { return static::encrypt(1); } }'),
    array('Tools::encrypt(', 'class Tools extends ToolsCore { static function encrypt($a) { return parent::encrypt($a); } }'),
    array('Tools::encrypt(', 'namespace Lab; class Sub extends \Tools { function a() { return self::encrypt(1); } }'),
    array('Tools::encrypt(', 'class Tools extends ToolsCore { function a() { return $this->encrypt(1); } }'),
    array('', 'class Tools extends ToolsCore { function encrypt($a) { return $a; } function a() { return $this->encrypt(1); } }'),
    array('', 'class Tools extends ToolsCore { function a() { return $this->cipher->encrypt(1); } }'),
    array('', 'class Tools extends ToolsCore { static function encrypt($a) { return $a; } function a() { return self::encrypt(1); } }'),
    array('', 'class Lab { function a() { return self::encrypt(1); } }'),
    array('', 'class First extends ToolsCore {} class Second extends LabParent { function a() { return self::encrypt(1); } }'),
);
foreach ($samples as $sample) {
    list($expectedSymbol, $code) = $sample;
    $source = new GlMigrationSourceFile('<?php ' . $code);
    $isExpected = $expectedSymbol !== '';
    $isRequired = in_array('Tools::encrypt(', $source->requiredApis(), true);
    check($code, $source->uses('Tools::encrypt(') === $isExpected && $isRequired === $isExpected);
}
$code = 'class Tools extends ToolsCore { function a() { if (version_compare(_PS_VERSION_, "9.0", "<")) { return self::encrypt(1); } } }';
$guarded = new GlMigrationSourceFile('<?php use Lab\SomethingLong; ' . $code);
check('self:: under a version test', $guarded->isGuarded('Tools::encrypt(', '9.0'));

$code = 'class Tools extends ToolsCore { function a() { if (version_compare(_PS_VERSION_, "9.0", "<")) { return $this->encrypt(1); } } }';
$guarded = new GlMigrationSourceFile('<?php ' . $code);
check('$this-> under a version test', $guarded->isGuarded('Tools::encrypt(', '9.0'));

echo "List of removed APIs\n";
$removedLists = array('8' => array('1.7', '8.0'), '9' => array('8', '9.0'));
foreach ($removedLists as $target => $definition) {
    list($previousMajor, $version) = $definition;
    $previousCore = new GlMigrationCoreClasses($previousMajor);
    $nextCore = new GlMigrationCoreClasses((string) $target);
    $removedApis = new GlMigrationRemovedApis(array($previousMajor => $previousCore, $target => $nextCore));
    $wrong = array();
    foreach (GlMigrationKnowledgeBase::removedSymbols((string) $target) as $symbol => $removedIn) {
        $isComparable = $removedIn === $version && strpos($symbol, '->') !== 0 && strpos($symbol, '_') !== 0;
        if ($isComparable && $removedApis->removedIn($symbol) !== (string) $target) {
            $wrong[] = $symbol;
        }
    }
    check("removed in $target, as in the core classes " . implode(', ', $wrong), empty($wrong));
}

echo "Route\n";
$routes = array(
    '1.6.1.24' => array('8', '9'),
    '1.7.6.9' => array('1.7', '8', '9'),
    '1.7.8.11' => array('8', '9'),
    '8.1.0' => array('8', '9'),
    '8.2.9' => array('9'),
    '9.2.1' => array('9'),
    '9.2.2' => array(),
);
foreach ($routes as $version => $expectedRoute) {
    $route = GlMigrationKnowledgeBase::route($version);
    $targets = array_map('strval', array_keys($route));
    check($version . ' → ' . implode(' → ', $route), $targets === $expectedRoute);
}
foreach (GlMigrationKnowledgeBase::route('1.7.0.0') as $target => $version) {
    $core = new GlMigrationCoreClasses((string) $target);
    check("data/core-$target.php is $version", $core->version() === $version);
}

/** "severity: title" of the findings of one category. */
function findingsOf($category)
{
    $scanner = new GlMigrationScanner('9');
    $report = $scanner->run();
    $titles = array();
    foreach ($report['findings'] as $finding) {
        if ($finding['category'] === $category) {
            $titles[] = $finding['severity'] . ': ' . $finding['title'];
        }
    }

    return $titles;
}

echo "Healthy shop\n";
Db::$damaged = false;
writeFileList($testList, false);
if (GlMigrationSchema::reference(_PS_VERSION_) !== null) {
    $expectedDatabase = 'info: Database structure consistent with PrestaShop ' . _PS_VERSION_;
    check($expectedDatabase, findingsOf('database') === array($expectedDatabase));
}
$expectedFiles = 'info: Core files identical to PrestaShop ' . _PS_VERSION_;
check($expectedFiles, findingsOf('files') === array($expectedFiles));

echo "Themes of every shop\n";
$themeFiles = 'info: Files of the default theme not checked: classic';
check($themeFiles, findingsOf('theme') === array($themeFiles));
Db::$themes = array('classic', 'labtheme');
$customTheme = 'warning: Custom theme: labtheme';
check($customTheme, in_array($customTheme, findingsOf('theme'), true));
Db::$themes = array();
check('no row: theme of the current shop', findingsOf('theme') === array($themeFiles));

echo "List of core files\n";
GlMigrationCoreFiles::$listFile = $shopRoot . '/absent.txt';
check('list absent: not checked', findingsOf('files') === array('info: Core files not checked'));
GlMigrationCoreFiles::$listFile = $shippedList;
check('unknown version: no reference', GlMigrationCoreFiles::reference('1.7.99.0') === null);
$schemaVersions = array_keys(require $modulePath . '/data/schema/versions.php');
foreach (array($schemaVersions[0], '1.7.8.11', end($schemaVersions)) as $version) {
    $files = GlMigrationCoreFiles::reference($version);
    check("shipped list of $version", count($files) > 10000 && isset($files['classes/Product.php']));
}

$sameHash = GlMigrationCoreFiles::shortHash(md5("same\n"));
$unreadableReference = array('classes/LabSame.php' => $sameHash, 'admin/functions.php' => $sameHash);
$unreadableFile = $shopRoot . '/classes/LabSame.php';
chmod($unreadableFile, 0);
clearstatcache();
if (is_readable($unreadableFile)) {
    // root reads every file: the case cannot happen here.
    echo "  skip  unreadable core file: this user reads every file\n";
} else {
    $unreadableResult = GlMigrationCoreFiles::compare($unreadableReference, $shopRoot, 'admin-lab');
    $expectedResult = array('modified' => array(), 'missing' => array(), 'unreadable' => array('classes/LabSame.php'), 'count' => 1);
    check('unreadable core file: reported, not compared, not counted', $unreadableResult === $expectedResult);
}
chmod($unreadableFile, 0644);

$edgeCases = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/check-edge-cases.php');
passthru($edgeCases, $edgeCasesStatus);
$failures += $edgeCasesStatus === 0 ? 0 : 1;

echo $failures ? "\n$failures check(s) failed\n" : "\nAll checks passed\n";
exit($failures ? 1 : 0);
