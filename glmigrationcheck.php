<?php
/**
 * Migration readiness check: what blocks an update to the last PrestaShop 1.7, 8 or 9.
 *
 * Read-only: no hook, no override, no table. Runs only when a back-office user clicks
 * "Run the diagnostic" on the module configuration page.
 *
 * @author    Grégory Leroux
 * @copyright 2026 Grégory Leroux
 * @license   Licensed under the Open Software License version 3.0 (OSL-3.0), see LICENSE
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/GlMigrationKnowledgeBase.php';
require_once dirname(__FILE__) . '/classes/GlMigrationScanner.php';

class Glmigrationcheck extends Module
{
    const BOOKING_URL = 'https://cal.com/gregory-leroux/appel-decouverte';
    const SUPPORT_EMAIL = 'gregory@gregoryleroux.com';

    public function __construct()
    {
        $this->name = 'glmigrationcheck';
        $this->tab = 'administration';
        $this->version = '1.0.0';
        $this->author = 'Grégory Leroux';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = array('min' => '1.7.0.0', 'max' => _PS_VERSION_);
        $this->bootstrap = true;

        parent::__construct();

        // l() rather than trans(): PrestaShop 1.7.6 does not read the .xlf files shipped by a module.
        $this->displayName = $this->l('Migration check for PrestaShop 8 and 9');
        $this->description = $this->l('Lists what blocks an update: overrides, third-party modules, removed hooks and APIs, PHP version, theme.');
    }

    public function getContent()
    {
        $route = GlMigrationKnowledgeBase::route(_PS_VERSION_);
        $target = $this->requestedTarget($route);
        $report = null;
        $error = null;

        if ($target !== null) {
            try {
                $scanner = new GlMigrationScanner($target, array($this, 'l'));
                $report = $scanner->run();
            } catch (Exception $exception) {
                // A filesystem or database error must not break the back office page.
                $error = $exception->getMessage();
            } catch (Throwable $throwable) {
                // PHP 7+ errors (TypeError...) are not exceptions. PHP 5.6 ignores this unknown class.
                $error = $throwable->getMessage();
            }
        }

        $this->context->controller->addCSS($this->_path . 'views/css/admin.css');
        $this->context->controller->addJS($this->_path . 'views/js/admin.js');
        $this->context->smarty->assign(array(
            'glmc_action' => $this->context->link->getAdminLink('AdminModules', true) . '&configure=' . $this->name,
            'glmc_current_version' => _PS_VERSION_,
            'glmc_levels' => $this->levels($route, $target),
            'glmc_report' => $report,
            'glmc_target_version' => $target === null ? '' : $route[$target],
            'glmc_heading' => $report === null ? '' : $this->reportHeading($report, $route),
            'glmc_areas' => $report === null ? array() : $this->areaCards($report['areas']),
            'glmc_progress' => $report === null ? array() : $this->progress($report['areas']),
            'glmc_error' => $error,
            'glmc_booking_url' => self::BOOKING_URL,
            'glmc_support_url' => $this->supportUrl($report, $route),
        ));

        return $this->display(__FILE__, 'views/templates/admin/report.tpl');
    }

    /**
     * Opens the mail app of the merchant: the module sends nothing. Only versions and counts are
     * filled in, the names of the modules and overrides are left out.
     *
     * @param array|null $report see GlMigrationScanner::run()
     */
    private function supportUrl($report, array $route)
    {
        $subject = $this->l('Migration check: PrestaShop {version}');
        $lines = array($this->l('Hello,'), '', 'PrestaShop ' . _PS_VERSION_ . ', PHP ' . PHP_VERSION);
        if ($report !== null) {
            $subject .= ' → ' . $route[$report['target']];
            $lines[] = strtr($this->l('Diagnostic for PrestaShop {target}: {blocking} blocking, {warning} to check.'), array(
                '{target}' => $route[$report['target']],
                '{blocking}' => $report['counts']['blocking'],
                '{warning}' => $report['counts']['warning'],
            ));
        }
        $lines[] = '';
        $lines[] = $this->l('My question:');
        $subject = strtr($subject, array('{version}' => _PS_VERSION_));
        $body = implode("\r\n", $lines) . "\r\n";

        return 'mailto:' . self::SUPPORT_EMAIL . '?subject=' . rawurlencode($subject) . '&body=' . rawurlencode($body);
    }

    private function reportHeading(array $report, array $route)
    {
        $headings = array(
            'blocked' => $this->l('Level {level} locked: blocking points to fix before PrestaShop {version}'),
            'prepare' => $this->l('Level {level} almost unlocked: points to check before PrestaShop {version}'),
            'ready' => $this->l('Level {level} unlocked: no problem detected for PrestaShop {version}'),
        );

        return strtr($headings[$report['status']], array(
            '{level}' => $this->levelNumber($route, $report['target']),
            '{version}' => $route[$report['target']],
        ));
    }

    /**
     * @param array       $route  see GlMigrationKnowledgeBase::route()
     * @param string|null $target level of the current report
     */
    private function levels(array $route, $target)
    {
        $levels = array();
        foreach ($route as $major => $version) {
            $major = (string) $major; // PHP turns the keys '8' and '9' into integers
            $levels[] = array(
                'target' => $major,
                'version' => $version,
                'number' => $this->levelNumber($route, $major),
                'is_selected' => $major === $target,
            );
        }

        return $levels;
    }

    private function levelNumber(array $route, $target)
    {
        $targets = array_map('strval', array_keys($route));

        return array_search($target, $targets, true) + 1;
    }

    /**
     * @param array $areas see GlMigrationScanner::areaResults()
     */
    private function areaCards(array $areas)
    {
        $names = array(
            'environment' => $this->l('Environment'),
            'override' => $this->l('Overrides'),
            'module' => $this->l('Modules'),
            'database' => $this->l('Database'),
            'files' => $this->l('Core files'),
            'theme' => $this->l('Theme'),
        );
        $results = array(
            'ok' => $this->l('Validated'),
            'warning' => $this->l('{count} to check'),
            'blocked' => $this->l('{count} blocking'),
            'unknown' => $this->l('Not checked'),
        );
        $icons = array('ok' => '✓', 'warning' => '!', 'blocked' => '✕', 'unknown' => '?');

        $cards = array();
        foreach ($areas as $area => $result) {
            $state = $result['state'];
            $cards[] = array(
                'id' => $area,
                'name' => $names[$area],
                'state' => $state,
                'icon' => $icons[$state],
                'result' => str_replace('{count}', $result['count'], $results[$state]),
            );
        }

        return $cards;
    }

    private function progress(array $areas)
    {
        $validated = 0;
        foreach ($areas as $result) {
            $validated += $result['state'] === 'ok' ? 1 : 0;
        }
        $total = count($areas);
        $label = $this->l('{validated} of {total} areas validated');

        return array(
            'validated' => $validated,
            'total' => $total,
            'label' => strtr($label, array('{validated}' => $validated, '{total}' => $total)),
        );
    }

    /**
     * Level chosen in the form, only among the steps left for this shop.
     *
     * @return string|null null when no level was submitted
     */
    private function requestedTarget(array $route)
    {
        $target = (string) Tools::getValue('glmc_target', '');

        return Tools::isSubmit('submitGlMigrationCheck') && isset($route[$target]) ? $target : null;
    }
}
