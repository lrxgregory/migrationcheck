<?php
/**
 * Core classes and static methods that disappear between the version of the shop and the target,
 * found by comparing the data/core-*.php files.
 *
 * Methods called on an object are not covered: the class of the object is unknown. They are listed
 * by hand in GlMigrationKnowledgeBase::removedSymbols(), like the constants.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/GlMigrationCoreClasses.php';

class GlMigrationRemovedApis
{
    private $cores;

    /**
     * @param array $cores major version => GlMigrationCoreClasses, from the one of the shop to the target
     */
    public function __construct(array $cores)
    {
        $this->cores = $cores;
    }

    /**
     * @param string $symbol "Class::method(" or a full class name
     *
     * @return string|null major version that removed it. Null when the target still has it, when this
     *                     shop does not have it either, or when its whole class is gone: the class is
     *                     the one to report.
     */
    public function removedIn($symbol)
    {
        $parts = explode('::', rtrim($symbol, '('));
        $class = $parts[0];
        $method = isset($parts[1]) ? $parts[1] : null;
        $shopCore = reset($this->cores);
        $targetCore = end($this->cores);

        $isInShop = $this->has($shopCore, $class, $method);
        $isInTarget = $this->has($targetCore, $class, $method);
        $isClassGone = $method !== null && !$targetCore->hasClass($class);
        if (!$isInShop || $isInTarget || $isClassGone) {
            return null;
        }
        foreach ($this->cores as $major => $core) {
            if (!$this->has($core, $class, $method)) {
                return (string) $major;
            }
        }

        return null;
    }

    /**
     * A method that may come from a parent outside the list counts as present: no proof, no finding.
     */
    private function has(GlMigrationCoreClasses $core, $class, $method)
    {
        if (!$core->hasClass($class)) {
            return false;
        }

        return $method === null || $core->method($class, $method) !== null;
    }
}
