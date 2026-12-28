<?php
/**
 * Read-only diagnostic: environment, overrides, third-party modules, database, core files, theme.
 *
 * Never writes to the database or the filesystem. Written for PHP 5.6+ (no scalar type
 * hints, no ??) because the shops that need it run old stacks.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/GlMigrationKnowledgeBase.php';
require_once dirname(__FILE__) . '/GlMigrationSourceFile.php';
require_once dirname(__FILE__) . '/GlMigrationCoreClasses.php';
require_once dirname(__FILE__) . '/GlMigrationRemovedApis.php';
require_once dirname(__FILE__) . '/GlMigrationSchema.php';
require_once dirname(__FILE__) . '/GlMigrationCoreFiles.php';

class GlMigrationScanner
{
    const SEVERITY_BLOCKING = 'blocking';
    const SEVERITY_WARNING = 'warning';
    const SEVERITY_INFO = 'info';

    // Group of the working overrides to move to a module. The other findings are grouped by severity.
    const GROUP_MOVE = 'move';

    // Limits so a huge shop never times out the back office.
    const MAX_FILES_PER_MODULE = 400;
    const MAX_FILE_BYTES = 500000;
    const MAX_LISTED_FILES = 50;

    // Groups, then finding categories, in the order of the report.
    private static $groups = array(self::SEVERITY_BLOCKING, self::GROUP_MOVE, self::SEVERITY_WARNING, self::SEVERITY_INFO);
    private static $areas = array('environment', 'override', 'module', 'database', 'files', 'theme');

    private $target;
    private $cores = array(); // major version => GlMigrationCoreClasses, see core()
    private $removedApis;
    private $uncheckedAreas = array();
    private $translator;
    private $findings = array();
    private $modulesWithoutCompliancy = array();
    private $truncatedModules = array();
    private $oversizedFiles = array();
    private $unreadablePaths = array();

    /**
     * @param string        $target     one of the GlMigrationKnowledgeBase::TARGET_* constants
     * @param callable|null $translator function (string $text, string $source): string, e.g.
     *                                  array($module, 'l'). English texts without it.
     */
    public function __construct($target, $translator = null)
    {
        $this->target = $target;
        $this->translator = $translator;
        $this->removedApis = new GlMigrationRemovedApis($this->coresToTarget());
    }

    /**
     * @return array summary + findings sorted by group
     */
    public function run()
    {
        $this->findings = array();
        $this->uncheckedAreas = array();
        $this->modulesWithoutCompliancy = array();
        $this->truncatedModules = array();
        $this->oversizedFiles = array();
        $this->unreadablePaths = array();
        $this->checkEnvironment();
        $overrides = $this->checkOverrides();
        $modules = $this->checkModules();
        $this->addPartialScanFindings();
        $this->checkDatabase();
        $this->checkCoreFiles();
        $this->checkTheme();

        return array(
            'target' => $this->target,
            'ps_version' => _PS_VERSION_,
            'php_version' => PHP_VERSION,
            'overrides_count' => $overrides,
            'modules_count' => $modules,
            'status' => $this->globalStatus(),
            'counts' => $this->countBySeverity(),
            'areas' => $this->areaResults(),
            'findings' => $this->sortedFindings(),
        );
    }

    /**
     * By group, then in the order they were found. "is_first_of_area": row the area cards link to.
     */
    private function sortedFindings()
    {
        $sorted = array();
        $seenAreas = array();
        foreach (self::$groups as $group) {
            foreach ($this->findings as $finding) {
                if ($finding['group'] !== $group) {
                    continue;
                }
                $area = $finding['category'];
                $finding['is_first_of_area'] = !isset($seenAreas[$area]);
                $seenAreas[$area] = true;
                $sorted[] = $finding;
            }
        }

        return $sorted;
    }

    /**
     * @param string|null $group null = same as the severity
     */
    private function add($severity, $category, $title, $detail, $location = '', $group = null)
    {
        $this->findings[] = array(
            'severity' => $severity,
            'group' => $group === null ? $severity : $group,
            'category' => $category,
            'title' => $title,
            'detail' => $detail,
            'location' => $location,
        );
    }

    /**
     * Named l() like Module::l() so the PrestaShop translation tools find the texts. The values
     * are inserted after the translation, which escapes HTML: the template escapes them once.
     */
    private function l($text, array $parameters = array(), $source = 'glmigrationscanner')
    {
        if ($this->translator !== null) {
            $text = call_user_func($this->translator, $text, $source);
        }

        return strtr($text, $parameters);
    }

    private function checkEnvironment()
    {
        $range = GlMigrationKnowledgeBase::phpRange($this->target);
        $phpOk = version_compare(PHP_VERSION, $range[0], '>=') && version_compare(PHP_VERSION, $range[1], '<');
        if (!$phpOk) {
            $parameters = array('{min}' => $range[0], '{max}' => $range[1]);
            $currentRange = GlMigrationKnowledgeBase::phpRange($this->currentMajor());
            $hasCommonVersion = version_compare($currentRange[1], $range[0], '>');
            $this->add(
                self::SEVERITY_BLOCKING,
                'environment',
                $this->l('PHP {php} is not supported by PrestaShop {target}', array('{php}' => PHP_VERSION, '{target}' => $this->target)),
                $hasCommonVersion
                    ? $this->l('Supported range: PHP {min} to below {max}. Choose a version that your current PrestaShop also supports, and test every module with it on a copy before changing the hosting.', $parameters)
                    : $this->l('Supported range: PHP {min} to below {max}. Do not change PHP on this shop now: no PHP version runs both your current PrestaShop and this one. Go through the previous level first.', $parameters)
            );
        }

        if (version_compare(_PS_VERSION_, '1.7.0.0', '<')) {
            $this->add(
                self::SEVERITY_BLOCKING,
                'environment',
                $this->l('PrestaShop {version} cannot be updated in place', array('{version}' => _PS_VERSION_)),
                $this->l('From 1.6, the usual path is a fresh install of the target version with a data migration.')
            );
        }
    }

    /**
     * @return int number of overridden classes found
     */
    private function checkOverrides()
    {
        $overrideDir = _PS_ROOT_DIR_ . '/override';
        if (!is_dir($overrideDir)) {
            return 0;
        }

        $installed = $this->installedModuleNames();
        // Inventory of what the installed modules put in /override at install, built once:
        // 'classes/Cart.php' => 'getordertotal' => array('mypayment'). A member nobody ships was added by hand.
        $shippedMembers = $this->shippedOverrideMembers($installed);
        $targetCore = $this->core($this->target);
        $count = 0;

        foreach ($this->phpFiles($overrideDir, 0) as $file) {
            $relative = ltrim(str_replace($overrideDir, '', $file), '/');
            $source = new GlMigrationSourceFile(Tools::file_get_contents($file));
            $members = $source->members();
            if (empty($members)) {
                continue; // empty class left by an uninstalled module
            }
            ++$count;

            $shipped = isset($shippedMembers[$relative]) ? $shippedMembers[$relative] : array();
            $origins = $this->overrideOrigins($members, $shipped, $installed);
            $isCoreOverride = strpos($relative, 'modules/') !== 0; // the others extend a module
            $coreProblems = $isCoreOverride
                ? $this->problemsWithTargetCore($relative, $source, $targetCore)
                : array('blocking' => false, 'details' => array());
            $this->addOverrideFinding($relative, array_keys($members), $origins, $coreProblems);

            foreach ($this->removedSymbolsIn($source, $file) as $symbol => $usage) {
                $version = $usage['version'];
                $severity = $usage['kind'] === 'certain' ? self::SEVERITY_BLOCKING : self::SEVERITY_WARNING;
                $this->add($severity, 'override', $this->l('Removed API used: {api}', array('{api}' => $this->symbolLabel($symbol))), $this->l('Removed in PrestaShop {version}.', array('{version}' => $version)), 'override/' . $relative);
            }
        }

        return $count;
    }

    /**
     * Compares the overridden methods with the same methods in the target version.
     *
     * @return array blocking: bool, details: list of texts for the finding of this override
     */
    private function problemsWithTargetCore($relative, GlMigrationSourceFile $source, GlMigrationCoreClasses $targetCore)
    {
        $isBlocking = false;
        $details = array();
        $coreLabel = 'PrestaShop ' . $targetCore->version();
        $currentMethods = $this->currentCoreMethods($relative);

        foreach ($source->declarations() as $declaration) {
            $class = $declaration['class'];
            $parentClass = $declaration['parent'];
            // "Tag extends TagCore", not a helper class written in the same file.
            $isOverride = GlMigrationCoreClasses::key($parentClass) === GlMigrationCoreClasses::key($class);
            if (!$targetCore->hasClass($parentClass)) {
                if ($isOverride && $currentMethods !== null) {
                    $isBlocking = true;
                    $details[] = $this->l('Class {class} no longer exists in {core}.', array('{class}' => $class, '{core}' => $coreLabel));
                    $details[] = $this->l('Its override will never be used: the behaviour must be rewritten.');
                }
                continue;
            }

            $unused = array();
            foreach ($declaration['methods'] as $method => $text) {
                $isRemoved = $targetCore->method($parentClass, $method) === null;
                if ($isOverride && $isRemoved && isset($currentMethods[strtolower($method)])) {
                    $unused[] = $method;
                }
            }
            $problems = $this->signatureProblems($declaration, $targetCore);
            $compatible = $problems['compatible'];

            $incompatibilities = array_merge($problems['fatal'], $problems['php8']);
            if (!empty($incompatibilities)) {
                $details[] = $this->l('Incompatible with {core}: {problems}.', array('{core}' => $coreLabel, '{problems}' => implode('; ', $incompatibilities)));
                // PrestaShop 1.7 runs on PHP 7, which tolerates different parameters.
                $isTolerated = $this->isSameMajorStep() && empty($problems['fatal']);
                $isBlocking = $isBlocking || !$isTolerated;
                $details[] = $isTolerated
                    ? $this->l('PHP 7 only shows a warning, but PHP 8 will stop with a fatal error: fix it before PrestaShop 8.')
                    : $this->l('PHP 8 stops with a fatal error as soon as this class is loaded.');
            }
            if (!empty($problems['uncertain'])) {
                $details[] = $this->l('Types to compare with {core}: {problems}.', array('{core}' => $coreLabel, '{problems}' => implode('; ', $problems['uncertain'])));
            }
            if (!empty($unused)) {
                $isBlocking = true;
                $details[] = $this->l('Methods removed from {core}: {methods}.', array('{core}' => $coreLabel, '{methods}' => implode(', ', $unused)));
                $details[] = $this->l('The core no longer calls them: this behaviour will silently stop.');
            }
            if (!empty($compatible)) {
                $details[] = $this->l('Still in {core} with compatible parameters: {methods}. Their code may have changed: compare it with the override.', array('{core}' => $coreLabel, '{methods}' => implode(', ', $compatible)));
            }
        }

        return array('blocking' => $isBlocking, 'details' => $details);
    }

    /**
     * Compares the methods of a class with the ones of its core parent in the target version.
     *
     * @param array $declaration see GlMigrationSourceFile::declarations()
     *
     * @return array fatal, php8, uncertain: texts, see GlMigrationSignature::problemsAgainst();
     *               compatible: method names
     */
    private function signatureProblems(array $declaration, GlMigrationCoreClasses $targetCore)
    {
        $problems = array('fatal' => array(), 'php8' => array(), 'uncertain' => array(), 'compatible' => array());
        foreach ($declaration['methods'] as $method => $text) {
            $expected = $targetCore->method($declaration['parent'], $method);
            if (!$expected) {
                continue;
            }
            $signature = new GlMigrationSignature($text);
            $isConstructor = strtolower($method) === '__construct';
            $methodProblems = $signature->problemsAgainst($expected, $isConstructor);
            $foundProblems = array_filter($methodProblems);
            if (empty($foundProblems)) {
                $problems['compatible'][] = $method;
            }
            foreach ($foundProblems as $level => $reasons) {
                $texts = array();
                foreach ($reasons as $reason) {
                    $texts[] = $this->l($reason['text'], $reason['parameters'], 'glmigrationsignature');
                }
                $problems[$level][] = $method . '(): ' . implode(', ', $texts);
            }
        }

        return $problems;
    }

    /**
     * Non-private methods of the core file overridden, in the version of this shop.
     *
     * @return array|null lowercase method => true, null when the override adds a new class
     */
    private function currentCoreMethods($relative)
    {
        $file = _PS_ROOT_DIR_ . '/' . $relative;
        if (!is_file($file)) {
            return null;
        }
        $source = new GlMigrationSourceFile(Tools::file_get_contents($file));
        $methods = array();
        foreach ($source->declarations() as $declaration) {
            foreach ($declaration['methods'] as $method => $text) {
                if (!GlMigrationSignature::isPrivate($text)) {
                    $methods[strtolower($method)] = true;
                }
            }
        }

        return $methods;
    }

    /**
     * One finding per override file, which can mix code from several modules and code added by hand.
     *
     * @param array $origins      see overrideOrigins()
     * @param array $coreProblems see problemsWithTargetCore()
     */
    private function addOverrideFinding($relative, array $members, array $origins, array $coreProblems)
    {
        $class = basename($relative, '.php');
        $where = 'override/' . $relative . ' (' . implode(', ', $members) . ')';
        $hasManualCode = !empty($origins['manual']);
        $canBeShipped = $this->canBeShippedByModule($relative);
        $details = array();

        if (empty($origins['modules'])) {
            $title = $this->l('Manual override of {class}', array('{class}' => $class));
        } else {
            $titleParameters = array('{class}' => $class, '{modules}' => implode(', ', $origins['modules']));
            $title = $hasManualCode
                ? $this->l('Override of {class} by module {modules} and manual code', $titleParameters)
                : $this->l('Override of {class} by module {modules}', $titleParameters);
        }
        $details[] = $this->l('If you choose to disable overrides for the update, this one stops until you enable them again.');
        if ($hasManualCode) {
            $manualParameters = array('{methods}' => implode(', ', $origins['manual']));
            $details[] = $this->l('No installed module ships {methods}: nobody will provide an update. Test this code on a copy of the updated shop.', $manualParameters);
            $details[] = $canBeShipped
                ? $this->l('Move it to a module, or replace it with a hook when there is one.')
                : $this->l('A module cannot install this kind of override: write down why it exists, and compare it with each new version of the overridden module.');
        }
        if (!empty($origins['missing'])) {
            $details[] = $this->l('Part of it was installed by a module that is no longer there: {modules}.', array('{modules}' => implode(', ', $origins['missing'])));
        }

        $sensitiveClasses = GlMigrationKnowledgeBase::sensitiveOverrides($this->target);
        $isSensitive = in_array(strtolower($class), $sensitiveClasses, true);
        if ($isSensitive) {
            $details[] = $this->l('This core class changed a lot in recent versions: test this override first.');
        }
        $details = array_merge($details, $coreProblems['details']);

        // Only a proven incompatibility is blocking: a compatible override still runs after the update.
        if ($coreProblems['blocking']) {
            $this->add(self::SEVERITY_BLOCKING, 'override', $title, implode(' ', $details), $where);

            return;
        }
        $group = $hasManualCode && $canBeShipped ? self::GROUP_MOVE : null;
        $this->add(self::SEVERITY_WARNING, 'override', $title, implode(' ', $details), $where, $group);
    }

    /**
     * Module::getOverrides() only installs the overrides of core classes and of a module's main file.
     */
    private function canBeShippedByModule($relative)
    {
        $isModuleOverride = strpos($relative, 'modules/') === 0;
        $isMainFile = preg_match('#^modules/([^/]+)/\1\.php$#', $relative) === 1;

        return !$isModuleOverride || $isMainFile;
    }

    /**
     * The comment PrestaShop writes above each member it installs comes first. The files shipped
     * by the modules cover the members without a comment.
     *
     * @param array $members see GlMigrationSourceFile::members()
     * @param array $shipped member (lowercase) => modules shipping it in the same override file
     *
     * @return array modules: installed modules, missing: modules no longer installed,
     *               manual: members no installed module accounts for
     */
    private function overrideOrigins(array $members, array $shipped, array $installed)
    {
        $modules = array();
        $missing = array();
        $manual = array();
        foreach ($members as $member => $marker) {
            $key = strtolower($member);
            if ($marker !== null && in_array($marker, $installed, true)) {
                $modules[] = $marker;
            } elseif (isset($shipped[$key])) {
                $modules = array_merge($modules, $shipped[$key]);
            } else {
                $manual[] = $member;
                if ($marker !== null) {
                    $missing[] = $marker;
                }
            }
        }

        return array(
            'modules' => array_unique($modules),
            'missing' => array_unique($missing),
            'manual' => $manual,
        );
    }

    /**
     * @return array "classes/Product.php" => member (lowercase) => modules shipping it
     */
    private function shippedOverrideMembers(array $installed)
    {
        $shipped = array();
        foreach ($installed as $name) {
            $moduleOverrideDir = _PS_MODULE_DIR_ . $name . '/override';
            if (!is_dir($moduleOverrideDir)) {
                continue;
            }
            foreach ($this->phpFiles($moduleOverrideDir, 0) as $file) {
                $relative = ltrim(str_replace($moduleOverrideDir, '', $file), '/');
                $source = new GlMigrationSourceFile(Tools::file_get_contents($file));
                foreach ($source->members() as $member => $marker) {
                    $shipped[$relative][strtolower($member)][] = $name;
                }
            }
        }

        return $shipped;
    }

    private function installedModuleNames()
    {
        $names = array();
        foreach (Module::getModulesInstalled() as $row) {
            $names[] = $row['name'];
        }

        return $names;
    }

    /**
     * @return int number of third-party modules audited
     */
    private function checkModules()
    {
        $targetCore = $this->core($this->target);
        $currentCore = $this->core($this->currentMajor());
        $hooksByModule = $this->registeredHooks();
        $count = 0;

        $pendingUpgrades = array();

        foreach (Module::getModulesInstalled() as $row) {
            $name = $row['name'];
            $moduleDir = _PS_MODULE_DIR_ . $name;
            $installedVersion = isset($row['version']) ? (string) $row['version'] : '';
            $filesVersion = $this->moduleFilesVersion($name, $moduleDir);
            if ($installedVersion !== '' && version_compare($installedVersion, $filesVersion, '<')) {
                $pendingUpgrades[] = $name . ' (' . $installedVersion . ' → ' . $filesVersion . ')';
            }
            if ($name === 'glmigrationcheck' || !is_dir($moduleDir) || $this->isPrestaShopModule($name, $moduleDir)) {
                continue;
            }
            ++$count;

            $this->checkCompliancy($name, $moduleDir);

            $hooks = isset($hooksByModule[$name]) ? $hooksByModule[$name] : array();
            foreach ($hooks as $hook) {
                $this->checkHook($name, $hook, $targetCore);
            }

            $this->checkModuleCode($name, $moduleDir, $currentCore, $targetCore);
        }
        $this->addCompliancySummary();
        $this->addUpgradeFindings($pendingUpgrades, $count);

        return $count;
    }

    /**
     * Version written in the main file, read as text. Empty when it is not a plain string.
     */
    private function moduleFilesVersion($name, $moduleDir)
    {
        $mainFile = $moduleDir . '/' . $name . '.php';
        if (!is_file($mainFile) || !is_readable($mainFile)) {
            return '';
        }
        $source = GlMigrationSourceFile::withoutComments(Tools::file_get_contents($mainFile));
        $isFound = preg_match("/->version\s*=\s*['\"]v?(\d[\w.\-]*)['\"]/", $source, $match);

        return $isFound ? $match[1] : '';
    }

    /**
     * Upgrades started but not finished concern every module, the ones of PrestaShop included.
     *
     * @param array $pendingUpgrades "name (installed version → version of the files)"
     */
    private function addUpgradeFindings(array $pendingUpgrades, $thirdPartyCount)
    {
        if (!empty($pendingUpgrades)) {
            $this->add(
                self::SEVERITY_WARNING,
                'module',
                $this->l('{count} module(s) with an unfinished update', array('{count}' => count($pendingUpgrades))),
                $this->l('Their files are newer than the version installed in the shop. Upgrade them in the module manager before updating PrestaShop. Format: installed version → version of the files.'),
                implode(', ', $pendingUpgrades)
            );
        }
        if ($thirdPartyCount > 0) {
            $this->add(
                self::SEVERITY_INFO,
                'module',
                $this->l('Newer versions of your modules not checked'),
                $this->l('This diagnostic does not know whether newer versions exist. Look in the module manager, then on the website of each publisher.')
            );
        }
    }

    private function checkHook($moduleName, $hook, GlMigrationCoreClasses $targetCore)
    {
        $key = strtolower($hook);
        $location = 'modules/' . $moduleName;
        $removedHooks = GlMigrationKnowledgeBase::removedHooks($this->target);
        $partlyRemovedHooks = GlMigrationKnowledgeBase::partlyRemovedHooks($this->target);

        if (in_array($key, $removedHooks, true) || $this->isHookOfRemovedController($hook, $targetCore)) {
            $this->add(self::SEVERITY_BLOCKING, 'module', $this->l('Module {module} uses removed hook {hook}', array('{module}' => $moduleName, '{hook}' => $hook)), $this->l('This hook no longer exists in PrestaShop {target}: the feature tied to it will stop.', array('{target}' => $this->target)), $location);
        } elseif (in_array($key, $partlyRemovedHooks, true)) {
            $this->add(self::SEVERITY_WARNING, 'module', $this->l('Module {module} uses hook {hook}', array('{module}' => $moduleName, '{hook}' => $hook)), $this->l('Still run by the legacy admin pages of PrestaShop {target}, but no longer by the product page.', array('{target}' => $this->target)), $location);
        }
    }

    /**
     * Legacy admin controllers build hook names from their own name: those hooks go with them.
     * e.g. actionAdminCartsListingFieldsModifier, actionAdminCartsControllerDeleteBefore
     */
    private function isHookOfRemovedController($hook, GlMigrationCoreClasses $targetCore)
    {
        $pattern = '/^action(Admin\w+?)(?:Controller\w+(?:Before|After)|(?:ListingFields|ListingResults|Form|Options)Modifier)$/i';
        if (!preg_match($pattern, $hook, $match)) {
            return false;
        }
        $controller = $match[1] . 'Controller';
        // Not a core controller of this shop: the hook belongs to a module or to a Symfony page.
        $isCurrentController = is_file(_PS_ROOT_DIR_ . '/controllers/admin/' . $controller . '.php');

        return $isCurrentController && !$targetCore->hasClass($controller);
    }

    /**
     * One finding per kind of usage, see removedSymbolsIn(): only the certain ones are blocking.
     */
    private function checkModuleCode($name, $moduleDir, GlMigrationCoreClasses $currentCore, GlMigrationCoreClasses $targetCore)
    {
        $usagesByFile = array();
        $classProblems = array();
        $moduleFiles = $this->phpFiles($moduleDir, self::MAX_FILES_PER_MODULE + 1);
        if (count($moduleFiles) > self::MAX_FILES_PER_MODULE) {
            array_pop($moduleFiles);
            $this->truncatedModules[] = $name;
        }
        foreach ($moduleFiles as $file) {
            $relative = ltrim(str_replace(_PS_MODULE_DIR_, '', $file), '/');
            if (filesize($file) > self::MAX_FILE_BYTES) {
                $this->oversizedFiles[] = $relative;
                continue;
            }
            // Read the file once, without running it: what it calls, declares and tests.
            $source = new GlMigrationSourceFile(Tools::file_get_contents($file));
            $usagesByFile[$relative] = $this->removedSymbolsIn($source, $file);
            // The overrides shipped by the module are compared once installed, in /override.
            if (strpos($relative, $name . '/override/') !== 0) {
                $problems = $this->moduleClassProblems($source, $relative, $currentCore, $targetCore);
                $classProblems = array_merge($classProblems, $problems);
            }
        }
        $this->addModuleClassFindings($name, $classProblems, $targetCore);

        $ownClasses = array();
        foreach ($classProblems as $classProblem) {
            $ownClasses[strtolower($classProblem['name'])] = true;
        }
        $symbols = array();
        $files = array();
        foreach ($usagesByFile as $relative => $usages) {
            foreach ($usages as $symbol => $usage) {
                $symbolParts = explode('::', strtolower($symbol));
                if (isset($ownClasses[$symbolParts[0]])) {
                    continue; // the module ships its own class of this name, e.g. FileUploader
                }
                $kind = $usage['kind'];
                $symbols[$kind][$symbol] = $this->symbolLabel($symbol) . ' (' . $usage['version'] . ')';
                $files[$kind][$relative] = $relative;
            }
        }

        $advices = array(
            'certain' => $this->l('Look for a newer version of the module first: it is often enough. Otherwise its code must be fixed.'),
            'guarded' => $this->l('The module seems to use different code depending on the PrestaShop version: test it, and look for a newer version.'),
            'trait' => $this->l('Called on a class that also uses traits: check that one of them provides this method.'),
            'ambiguous' => $this->l('Common method name: check that the object is the PrestaShop one.'),
        );
        foreach ($symbols as $kind => $labels) {
            $isBlocking = $kind === 'certain';
            $titleParameters = array('{module}' => $name, '{count}' => count($labels));
            $title = $isBlocking
                ? $this->l('Module {module} uses {count} removed API(s)', $titleParameters)
                : $this->l('Module {module} may use {count} removed API(s)', $titleParameters);
            $this->add(
                $isBlocking ? self::SEVERITY_BLOCKING : self::SEVERITY_WARNING,
                'module',
                $title,
                implode(', ', $labels) . '. ' . $advices[$kind],
                implode(' · ', $files[$kind])
            );
        }
    }

    /**
     * Classes extending a core class that the target version removed, or whose methods no longer
     * match the core ones. Only the direct children of a core class are compared.
     *
     * @return array list of array(class, name: with its namespace, file, problem: text or '',
     *               certain: bool), one for each class declared in the file
     */
    private function moduleClassProblems(GlMigrationSourceFile $source, $relative, GlMigrationCoreClasses $currentCore, GlMigrationCoreClasses $targetCore)
    {
        $found = array();
        foreach ($source->declarations() as $declaration) {
            $parentClass = $declaration['parent'];
            $isCertain = !$this->isFileFor17($relative);
            if ($parentClass === '' || !$currentCore->hasClass($parentClass)) {
                $texts = array(); // the parent is not a core class
            } elseif ($targetCore->hasClass($parentClass)) {
                $problems = $this->signatureProblems($declaration, $targetCore);
                $texts = array_merge($problems['fatal'], $problems['php8']);
                $isTolerated = $this->isSameMajorStep() && empty($problems['fatal']);
                $isCertain = $isCertain && !$isTolerated;
            } else {
                $texts = array($this->l('extends {parent}, which no longer exists', array('{parent}' => $parentClass)));
            }
            $found[] = array(
                'class' => $declaration['class'],
                'name' => $declaration['name'],
                'file' => $relative,
                'problem' => implode(', ', $texts),
                'certain' => $isCertain,
            );
        }

        return $found;
    }

    /**
     * @param array $classProblems see moduleClassProblems()
     */
    private function addModuleClassFindings($name, array $classProblems, GlMigrationCoreClasses $targetCore)
    {
        // The module also ships a valid version of these classes: it probably loads the right one.
        $validNames = array();
        foreach ($classProblems as $classProblem) {
            if ($classProblem['problem'] === '') {
                $validNames[$classProblem['name']] = true;
            }
        }

        foreach (array(true, false) as $isCertain) {
            $texts = array();
            $files = array();
            foreach ($classProblems as $classProblem) {
                $isBlocking = $classProblem['certain'] && !isset($validNames[$classProblem['name']]);
                if ($classProblem['problem'] !== '' && $isBlocking === $isCertain) {
                    $texts[] = $classProblem['class'] . ' : ' . $classProblem['problem'];
                    $files[$classProblem['file']] = $classProblem['file'];
                }
            }
            if (empty($texts)) {
                continue;
            }
            $parameters = array('{module}' => $name, '{count}' => count($texts), '{core}' => 'PrestaShop ' . $targetCore->version());
            $title = $isCertain
                ? $this->l('Module {module}: {count} class(es) incompatible with {core}', $parameters)
                : $this->l('Module {module}: {count} class(es) to compare with {core}', $parameters);
            $advice = $isCertain
                ? $this->l('PHP 8 stops with a fatal error as soon as one of these classes is loaded. Look for a newer version of the module first, otherwise its code must be fixed.')
                : $this->l('No effect if this code only runs on PrestaShop 1.7 with PHP 7. Look for a newer version of the module.');
            $this->add(
                $isCertain ? self::SEVERITY_BLOCKING : self::SEVERITY_WARNING,
                'module',
                $title,
                implode('; ', $texts) . '. ' . $advice,
                $this->fileList($files)
            );
        }
    }

    /**
     * One finding for all of them: one per module would bury the real problems.
     */
    private function addCompliancySummary()
    {
        $count = count($this->modulesWithoutCompliancy);
        if ($count === 0) {
            return;
        }
        $this->add(
            self::SEVERITY_WARNING,
            'module',
            $this->l('{count} module(s) without declared compatibility', array('{count}' => $count)),
            $this->l('They do not state which PrestaShop versions they support: test them on a copy.'),
            implode(', ', $this->modulesWithoutCompliancy)
        );
    }

    /**
     * What could not be read must be said: otherwise "no problem found" would be misleading.
     */
    private function addPartialScanFindings()
    {
        if (!empty($this->truncatedModules)) {
            $this->add(
                self::SEVERITY_WARNING,
                'module',
                $this->l('{count} module(s) too large to be fully checked', array('{count}' => count($this->truncatedModules))),
                $this->l('Only {max} PHP files of each one were read: test them on a copy.', array('{max}' => self::MAX_FILES_PER_MODULE)),
                implode(', ', $this->truncatedModules)
            );
        }
        if (!empty($this->oversizedFiles)) {
            $this->add(
                self::SEVERITY_WARNING,
                'module',
                $this->l('{count} module file(s) too large to be checked', array('{count}' => count($this->oversizedFiles))),
                $this->l('PHP files over {size} KB are not read: test these modules on a copy.', array('{size}' => self::MAX_FILE_BYTES / 1000)),
                $this->fileList($this->oversizedFiles)
            );
        }
        if (!empty($this->unreadablePaths)) {
            $this->add(
                self::SEVERITY_WARNING,
                'environment',
                $this->l('{count} file(s) or folder(s) not readable', array('{count}' => count($this->unreadablePaths))),
                $this->l('They were not checked. Fix their permissions on the server, then run the diagnostic again.'),
                $this->fileList($this->unreadablePaths)
            );
        }
    }

    /**
     * The patterns of the knowledge base stop at the opening parenthesis.
     */
    private function symbolLabel($symbol)
    {
        return substr($symbol, -1) === '(' ? $symbol . ')' : $symbol;
    }

    /**
     * Compare the version range declared in the module's main file with the target.
     * Read as text: instantiating a broken third-party module could crash the page.
     */
    private function checkCompliancy($name, $moduleDir)
    {
        $mainFile = $moduleDir . '/' . $name . '.php';
        if (!is_file($mainFile)) {
            return;
        }
        $source = GlMigrationSourceFile::withoutComments(Tools::file_get_contents($mainFile));
        if (!preg_match("/ps_versions_compliancy\s*=\s*(?:array\s*\(|\[)(.*?)(?:\)|\])\s*;/s", $source, $match)) {
            $this->modulesWithoutCompliancy[] = $name;

            return;
        }
        if (!preg_match("/['\"]max['\"]\s*=>\s*(?:['\"]([0-9.]+)['\"]|_PS_VERSION_)/", $match[1], $max)) {
            return;
        }
        if (empty($max[1])) {
            return; // max = _PS_VERSION_: declares itself compatible with everything
        }
        $targetVersion = $this->core($this->target)->version();
        if (version_compare($targetVersion, $this->paddedMaxVersion($max[1]), '>')) {
            $this->add(self::SEVERITY_WARNING, 'module', $this->l('Module {module} declares support up to {version}', array('{module}' => $name, '{version}' => $max[1])), $this->l('Look for a version compatible with PrestaShop {target} before updating.', array('{target}' => $targetVersion)), 'modules/' . $name);
        }
    }

    /**
     * Same rule as the constructor of Module: "8.0" covers every 8.0.x, "8.0.0" stops before 8.0.1.
     */
    private function paddedMaxVersion($version)
    {
        $parts = explode('.', trim($version, '.'));

        return implode('.', array_pad($parts, 4, '999'));
    }

    /**
     * Modules authored by PrestaShop are updated with the core by the update assistant.
     */
    private function isPrestaShopModule($name, $moduleDir)
    {
        $mainFile = $moduleDir . '/' . $name . '.php';
        if (!is_file($mainFile)) {
            return false;
        }

        return (bool) preg_match("/->author\\s*=\\s*['\"]PrestaShop['\"]/i", Tools::file_get_contents($mainFile));
    }

    /**
     * Compares the core tables with a fresh PrestaShop of the same version as the shop.
     */
    private function checkDatabase()
    {
        $reference = GlMigrationSchema::reference(_PS_VERSION_);
        $current = $reference === null ? array() : GlMigrationSchema::current();
        if (empty($current)) {
            $this->uncheckedAreas[] = 'database';
            $this->add(
                self::SEVERITY_INFO,
                'database',
                $this->l('Database structure not checked'),
                $reference === null
                    ? $this->l('The module has no reference for PrestaShop {version}.', array('{version}' => _PS_VERSION_))
                    : $this->l('The database server did not give the structure of the tables.')
            );

            return;
        }

        $differences = GlMigrationSchema::compare($reference, $current);
        $foundDifferences = array_filter($differences);
        if (empty($foundDifferences)) {
            $this->add(
                self::SEVERITY_INFO,
                'database',
                $this->l('Database structure consistent with PrestaShop {version}', array('{version}' => _PS_VERSION_)),
                $this->l('No difference found in the core tables checked. About fifteen tables (languages, shops, back office menu, attributes, stock movements…) are not covered by this check.')
            );

            return;
        }
        if (!empty($differences['missingTables'])) {
            $this->add(
                self::SEVERITY_BLOCKING,
                'database',
                $this->l('{count} core table(s) missing', array('{count}' => count($differences['missingTables']))),
                $this->l('The update will fail if it has to change them. They must be created again first.'),
                implode(', ', $differences['missingTables'])
            );
        }
        if (!empty($differences['missingColumns'])) {
            $this->add(
                self::SEVERITY_BLOCKING,
                'database',
                $this->l('{count} core column(s) missing', array('{count}' => count($differences['missingColumns']))),
                $this->l('An earlier update probably stopped halfway. They must be added again first.'),
                implode(', ', $differences['missingColumns'])
            );
        }
        if (!empty($differences['addedColumns'])) {
            $this->add(
                self::SEVERITY_WARNING,
                'database',
                $this->l('{count} column(s) added to core tables', array('{count}' => count($differences['addedColumns']))),
                $this->l('Added by a module, an override or by hand. Find the code that uses them and check that it still works after the update.'),
                implode(', ', $differences['addedColumns'])
            );
        }
        if (!empty($differences['enlargedColumns'])) {
            $this->add(
                self::SEVERITY_WARNING,
                'database',
                $this->l('{count} core column(s) enlarged', array('{count}' => count($differences['enlargedColumns']))),
                $this->l('The update may put the original size back and cut the longest values. Check them after a test update. Format: original type → type in this shop.'),
                implode(', ', $differences['enlargedColumns'])
            );
        }
        if (!empty($differences['reducedColumns'])) {
            $this->add(
                self::SEVERITY_WARNING,
                'database',
                $this->l('{count} core column(s) with a smaller or different type', array('{count}' => count($differences['reducedColumns']))),
                $this->l('Long values may be cut or refused. Format: expected type → type in this shop.'),
                implode(', ', $differences['reducedColumns'])
            );
        }
    }

    /**
     * Compares the core files with the original ones of the same version as the shop.
     */
    private function checkCoreFiles()
    {
        $reference = GlMigrationCoreFiles::reference(_PS_VERSION_);
        if ($reference === null) {
            $this->uncheckedAreas[] = 'files';
            $this->add(
                self::SEVERITY_INFO,
                'files',
                $this->l('Core files not checked'),
                $this->l('The module has no reference for PrestaShop {version}.', array('{version}' => _PS_VERSION_))
            );

            return;
        }

        $adminFolder = basename(_PS_ADMIN_DIR_);
        $result = GlMigrationCoreFiles::compare($reference, _PS_ROOT_DIR_, $adminFolder);
        $hasDifference = !empty($result['modified']) || !empty($result['missing']);
        if (!$hasDifference && empty($result['unreadable'])) {
            $this->add(
                self::SEVERITY_INFO,
                'files',
                $this->l('Core files identical to PrestaShop {version}', array('{version}' => _PS_VERSION_)),
                $this->l('{count} files compared.', array('{count}' => $result['count']))
            );

            return;
        }
        if (!empty($result['modified'])) {
            $this->add(
                self::SEVERITY_BLOCKING,
                'files',
                $this->l('{count} core file(s) modified', array('{count}' => count($result['modified']))),
                $this->l('The update replaces them: these changes will be lost. Compare them with the original files, then move what is still needed to a module.'),
                $this->fileList($result['modified'])
            );
        }
        if (!empty($result['missing'])) {
            $this->add(
                self::SEVERITY_WARNING,
                'files',
                $this->l('{count} core file(s) missing', array('{count}' => count($result['missing']))),
                $this->l('Deleted by hand, or left out by an incomplete update or transfer.'),
                $this->fileList($result['missing'])
            );
        }
        if (!empty($result['unreadable'])) {
            $this->add(
                self::SEVERITY_WARNING,
                'files',
                $this->l('{count} core file(s) not readable', array('{count}' => count($result['unreadable']))),
                $this->l('The web server cannot read them, so they were not compared. Check their permissions.'),
                $this->fileList($result['unreadable'])
            );
        }
    }

    private function fileList(array $files)
    {
        $listedFiles = array_slice($files, 0, self::MAX_LISTED_FILES);
        $hiddenCount = count($files) - count($listedFiles);
        if ($hiddenCount > 0) {
            $listedFiles[] = $this->l('and {count} more', array('{count}' => $hiddenCount));
        }

        return implode(' · ', $listedFiles);
    }

    private function checkTheme()
    {
        $themeNames = $this->activeThemeNames();
        $defaultThemes = array_intersect($themeNames, array('classic', 'hummingbird'));
        $customThemes = array_diff($themeNames, $defaultThemes);
        if (!empty($defaultThemes)) {
            $this->add(
                self::SEVERITY_INFO,
                'theme',
                $this->l('Files of the default theme not checked: {theme}', array('{theme}' => implode(', ', $defaultThemes))),
                $this->l('Only its name was read. Changes made by hand in its files are not detected, and an update can overwrite them: compare them with the original theme.')
            );
        }
        if (empty($customThemes)) {
            return;
        }
        $this->add(
            self::SEVERITY_WARNING,
            'theme',
            $this->l('Custom theme: {theme}', array('{theme}' => implode(', ', $customThemes))),
            $this->l('Themes are not updated by the update assistant. Templates relying on removed Smarty variables or on the legacy category, brand and store controllers must be checked.')
        );
    }

    /**
     * @return array themes of all the active shops, the current one if the database gives none
     */
    private function activeThemeNames()
    {
        $rows = Db::getInstance()->executeS(
            'SELECT DISTINCT theme_name FROM `' . _DB_PREFIX_ . 'shop` WHERE active = 1 AND deleted = 0 ORDER BY theme_name'
        );
        $names = array();
        foreach ((array) $rows as $row) {
            if (!empty($row['theme_name'])) {
                $names[] = $row['theme_name'];
            }
        }

        return empty($names) ? array(Context::getContext()->shop->theme_name) : $names;
    }

    /**
     * @return array module name => list of hook names
     */
    private function registeredHooks()
    {
        $rows = Db::getInstance()->executeS(
            'SELECT m.name AS module, h.name AS hook FROM `' . _DB_PREFIX_ . 'hook_module` hm
            INNER JOIN `' . _DB_PREFIX_ . 'module` m ON m.id_module = hm.id_module
            INNER JOIN `' . _DB_PREFIX_ . 'hook` h ON h.id_hook = hm.id_hook
            GROUP BY m.name, h.name'
        );
        $byModule = array();
        foreach ((array) $rows as $row) {
            $byModule[$row['module']][] = $row['hook'];
        }

        return $byModule;
    }

    /**
     * @return array symbol => array(version: that removed it, kind: certain, guarded by a version test,
     *               ambiguous name, or maybe provided by a trait), for the symbols found in this file
     */
    private function removedSymbolsIn(GlMigrationSourceFile $source, $file)
    {
        $ambiguousSymbols = GlMigrationKnowledgeBase::ambiguousSymbols();
        $isFileFor17 = $this->isFileFor17($file);
        $found = array();
        foreach ($this->removedSymbolsUsed($source) as $symbol => $version) {
            $kind = 'certain';
            if (in_array($symbol, $ambiguousSymbols, true)) {
                $kind = 'ambiguous';
            } elseif ($isFileFor17 || $source->isGuarded($symbol, $version)) {
                $kind = 'guarded';
            } elseif ($source->mayComeFromTrait($symbol)) {
                $kind = 'trait';
            }
            $found[$symbol] = array('version' => $version, 'kind' => $kind);
        }

        // "->addJquery(" and "FrontController::addJquery(" can be the same call: keep the precise one.
        foreach ($found as $symbol => $usage) {
            $symbolParts = explode('::', $symbol);
            $objectSymbol = isset($symbolParts[1]) ? '->' . $symbolParts[1] : '';
            if (!isset($found[$objectSymbol])) {
                continue;
            }
            $isClassCallCertain = $usage['kind'] === 'certain';
            $isObjectCallCertain = $found[$objectSymbol]['kind'] === 'certain';
            // Keep the object call only when it is the single certain one of the two.
            if ($isClassCallCertain || !$isObjectCallCertain) {
                unset($found[$objectSymbol]);
            }
        }

        return $found;
    }

    /**
     * The list written by hand first, it gives the exact version. Then the comparison of the core classes.
     *
     * @return array symbol => version that removed it
     */
    private function removedSymbolsUsed(GlMigrationSourceFile $source)
    {
        $used = array();
        $listed = array();
        foreach (GlMigrationKnowledgeBase::removedSymbols($this->target) as $symbol => $version) {
            $listed[strtolower($symbol)] = true;
            if ($source->uses($symbol)) {
                $used[$symbol] = $version;
            }
        }
        foreach ($source->requiredApis() as $key => $symbol) {
            $version = isset($listed[$key]) ? null : $this->removedApis->removedIn($symbol);
            if ($version !== null) {
                $used[$symbol] = $version;
            }
        }

        return $used;
    }

    /**
     * e.g. SetupPS17.php, next to SetupPS8.php
     */
    private function isFileFor17($file)
    {
        return (bool) preg_match('/(?:ps|prestashop)_?1_?[67]/i', basename($file));
    }

    /**
     * PHP files under a directory, skipping vendor code and security index.php files, and
     * backward_compatibility: the PrestaShop library for shops in 1.4, not loaded by later versions.
     *
     * @param int $limit 0 = no limit
     */
    private function phpFiles($dir, $limit)
    {
        $files = array();
        if (!is_readable($dir)) {
            $this->addUnreadablePath($dir);

            return $files;
        }
        // Folders are listed too, to notice the ones CATCH_GET_CHILD skips because they cannot be opened.
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($iterator as $file) {
            $path = $file->getPathname();
            $isFolder = $file->isDir();
            // Below $dir only: the shop itself may be stored in a folder named "tests".
            $relative = substr($path, strlen($dir)) . ($isFolder ? '/' : '');
            $isSkippedFolder = preg_match('#/(?:vendor|tests|backward_compatibility)/#', $relative) === 1;
            $isCode = $file->getExtension() === 'php' && $file->getFilename() !== 'index.php';
            if ($isSkippedFolder || (!$isFolder && !$isCode)) {
                continue;
            }
            if (!$file->isReadable()) {
                $this->addUnreadablePath($path);
                continue;
            }
            if ($isFolder) {
                continue;
            }
            $files[] = $path;
            if ($limit && count($files) >= $limit) {
                break;
            }
        }

        return $files;
    }

    private function addUnreadablePath($path)
    {
        $relative = ltrim(str_replace(_PS_ROOT_DIR_, '', $path), '/');
        $this->unreadablePaths[$relative] = $relative; // a folder can be read by several checks
    }

    /**
     * @param string $major one of the GlMigrationKnowledgeBase::TARGET_* constants
     */
    private function core($major)
    {
        if (!isset($this->cores[$major])) {
            $this->cores[$major] = new GlMigrationCoreClasses($major);
        }

        return $this->cores[$major];
    }

    /**
     * @return array major version => GlMigrationCoreClasses, from the one of this shop to the target
     */
    private function coresToTarget()
    {
        $majors = array(GlMigrationKnowledgeBase::TARGET_17, GlMigrationKnowledgeBase::TARGET_8, GlMigrationKnowledgeBase::TARGET_9);
        $cores = array();
        foreach ($majors as $major) {
            $isBeforeShop = version_compare($major, $this->currentMajor(), '<');
            $isAfterTarget = version_compare($major, $this->target, '>');
            if (!$isBeforeShop && !$isAfterTarget) {
                $cores[$major] = $this->core($major);
            }
        }

        return $cores;
    }

    /**
     * Key of this shop in the knowledge base and in data/core-*.php.
     */
    private function currentMajor()
    {
        $isBefore8 = version_compare(_PS_VERSION_, '8.0.0', '<');

        return $isBefore8 ? GlMigrationKnowledgeBase::TARGET_17 : $this->majorOf(_PS_VERSION_);
    }

    private function majorOf($version)
    {
        $parts = explode('.', $version);
        // 1.7.8.11 => "1.7", 8.2.9 => "8"
        $isVersionOne = $parts[0] === '1' && isset($parts[1]);

        return $isVersionOne ? '1.' . $parts[1] : $parts[0];
    }

    private function countBySeverity()
    {
        $counts = array(self::SEVERITY_BLOCKING => 0, self::SEVERITY_WARNING => 0, self::SEVERITY_INFO => 0);
        foreach ($this->findings as $finding) {
            ++$counts[$finding['severity']];
        }

        return $counts;
    }

    /**
     * @return array area => array(state: ok, warning, blocked or unknown, count: findings of that state)
     */
    private function areaResults()
    {
        $results = array();
        foreach (self::$areas as $area) {
            $counts = array(self::SEVERITY_BLOCKING => 0, self::SEVERITY_WARNING => 0, self::SEVERITY_INFO => 0);
            foreach ($this->findings as $finding) {
                if ($finding['category'] === $area) {
                    ++$counts[$finding['severity']];
                }
            }
            if ($counts[self::SEVERITY_BLOCKING] > 0) {
                $results[$area] = array('state' => 'blocked', 'count' => $counts[self::SEVERITY_BLOCKING]);
            } elseif ($counts[self::SEVERITY_WARNING] > 0) {
                $results[$area] = array('state' => 'warning', 'count' => $counts[self::SEVERITY_WARNING]);
            } else {
                $isUnchecked = in_array($area, $this->uncheckedAreas, true);
                $results[$area] = array('state' => $isUnchecked ? 'unknown' : 'ok', 'count' => 0);
            }
        }

        return $results;
    }

    /**
     * Update to the last 1.7: same major version, still on PHP 7.
     */
    private function isSameMajorStep()
    {
        return $this->target === GlMigrationKnowledgeBase::TARGET_17;
    }

    private function globalStatus()
    {
        $counts = $this->countBySeverity();
        if ($counts[self::SEVERITY_BLOCKING] > 0) {
            return 'blocked';
        }

        return $counts[self::SEVERITY_WARNING] > 0 ? 'prepare' : 'ready';
    }
}
