<?php
/**
 * One method signature, and the inheritance rules PHP 8 enforces with a fatal error.
 *
 * Built from the text produced by GlMigrationSourceFile, for example:
 * "public static (int $id, ?CartCore $cart = null, &$total, ...$rest): array"
 * Any default value other than null is written "= default".
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class GlMigrationSignature
{
    private static $builtInTypes = array(
        'int', 'float', 'string', 'bool', 'false', 'true', 'null', 'array', 'callable',
        'iterable', 'object', 'mixed', 'void', 'never', 'self', 'static',
    );

    public $isStatic;
    public $isFinal;
    public $visibility = 'public';
    public $returnType = '';
    // List of array(name, type, byReference, variadic, optional)
    public $parameters = array();

    public function __construct($text)
    {
        $open = strpos($text, '(');
        $close = strrpos($text, ')');
        $modifiers = explode(' ', trim(substr($text, 0, $open)));
        $this->isStatic = in_array('static', $modifiers, true);
        $this->isFinal = in_array('final', $modifiers, true);
        foreach (array('protected', 'private') as $visibility) {
            if (in_array($visibility, $modifiers, true)) {
                $this->visibility = $visibility;
            }
        }
        $this->returnType = trim(substr($text, $close + 1), ': ');

        $parameters = substr($text, $open + 1, $close - $open - 1);
        foreach (array_filter(explode(', ', $parameters)) as $parameter) {
            preg_match('/^([^$&.]*)(&?)((?:\.\.\.)?)\$(\w+)( = (null|default))?$/', $parameter, $match);
            $type = trim($match[1]);
            $hasNullDefault = isset($match[6]) && $match[6] === 'null';
            $this->parameters[] = array(
                'name' => $match[4],
                // "Cart $cart = null" also accepts null.
                'type' => $hasNullDefault && $type !== '' ? ltrim($type, '?') . '|null' : $type,
                'byReference' => $match[2] !== '',
                'variadic' => $match[3] !== '',
                'optional' => isset($match[5]) || $match[3] !== '',
            );
        }
    }

    /**
     * @param string $text see __construct(). A parameter can be named $private: only the modifiers count.
     */
    public static function isPrivate($text)
    {
        $modifiers = substr($text, 0, strpos($text, '('));

        return strpos($modifiers, 'private') !== false;
    }

    public static function isBuiltInType($type)
    {
        return in_array(strtolower($type), self::$builtInTypes, true);
    }

    /**
     * Can this method override $parent?
     *
     * @return array fatal: reasons that stop PHP, uncertain: types that cannot be compared from here.
     *               php8: parameter reasons, fatal in PHP 8 but only a warning in PHP 7.
     *               A reason = array(text: to translate, parameters: values to insert)
     */
    public function problemsAgainst(GlMigrationSignature $parent, $isConstructor)
    {
        $problems = array('fatal' => array(), 'php8' => array(), 'uncertain' => array());
        $ranks = array('public' => 0, 'protected' => 1, 'private' => 2);

        if ($parent->isFinal) {
            $problems['fatal'][] = $this->reason('the core method is now final');
        }
        if ($ranks[$this->visibility] > $ranks[$parent->visibility]) {
            $problems['fatal'][] = $this->reason('must be {visibility}', array('{visibility}' => $parent->visibility));
        }
        if ($isConstructor) {
            return $problems; // PHP does not compare constructor parameters
        }
        if ($this->isStatic !== $parent->isStatic) {
            $problems['fatal'][] = $parent->isStatic
                ? $this->reason('must be static')
                : $this->reason('must not be static');
        }

        $this->compareParameters($parent, $problems);
        $this->compareReturnType($parent, $problems);

        return $problems;
    }

    private function reason($text, array $parameters = array())
    {
        return array('text' => $text, 'parameters' => $parameters);
    }

    private function compareParameters(GlMigrationSignature $parent, array &$problems)
    {
        $own = $this->parameters;
        $last = end($own);
        $variadic = $last !== false && $last['variadic'] ? $last : null;

        foreach ($parent->parameters as $index => $expected) {
            $actual = isset($own[$index]) ? $own[$index] : $variadic;
            $name = array('{name}' => '$' . $expected['name']);
            if ($actual === null) {
                $problems['php8'][] = $this->reason('parameter {name} is missing', $name);
                continue;
            }
            if ($expected['variadic'] && !$actual['variadic']) {
                $problems['php8'][] = $this->reason('parameter {name} must be variadic', $name);
            }
            if ($actual['byReference'] !== $expected['byReference']) {
                $problems['php8'][] = $expected['byReference']
                    ? $this->reason('parameter {name} must be passed by reference', $name)
                    : $this->reason('parameter {name} must not be passed by reference', $name);
            }
            $isAccepted = $this->covers($actual['type'], $expected['type']);
            if ($isAccepted !== true) {
                $level = $isAccepted === false ? 'php8' : 'uncertain';
                $problems[$level][] = $this->reason('parameter {name}: core type {core}, override type {override}', $name + array(
                    '{core}' => $this->label($expected['type']),
                    '{override}' => $this->label($actual['type']),
                ));
            }
        }

        $required = $this->requiredCount();
        for ($index = $parent->requiredCount(); $index < $required; ++$index) {
            $problems['php8'][] = $this->reason('parameter {name} must be optional', array('{name}' => '$' . $own[$index]['name']));
        }
    }

    private function compareReturnType(GlMigrationSignature $parent, array &$problems)
    {
        if ($parent->returnType === '') {
            return;
        }
        if ($this->returnType === '') {
            $problems['fatal'][] = $this->reason('return type {type} is missing', array('{type}' => $parent->returnType));

            return;
        }
        $isAccepted = $this->returnType === 'never' ? true : $this->covers($parent->returnType, $this->returnType);
        if ($isAccepted !== true) {
            $level = $isAccepted === false ? 'fatal' : 'uncertain';
            $problems[$level][] = $this->reason('return type: core {core}, override {override}', array(
                '{core}' => $parent->returnType,
                '{override}' => $this->returnType,
            ));
        }
    }

    /**
     * A parameter with a default value placed before a required one is required too.
     */
    private function requiredCount()
    {
        $count = 0;
        foreach ($this->parameters as $index => $parameter) {
            if (!$parameter['optional']) {
                $count = $index + 1;
            }
        }

        return $count;
    }

    /**
     * Does $wide accept every value of $narrow?
     *
     * @return bool|null null when it depends on a class hierarchy unknown here
     */
    private function covers($wide, $narrow)
    {
        $wideTypes = $this->typeList($wide);
        if (in_array('mixed', $wideTypes, true)) {
            return true;
        }
        $result = true;
        foreach ($this->typeList($narrow) as $type) {
            $accepted = $this->listCovers($wideTypes, $type);
            if ($accepted === false) {
                return false;
            }
            if ($accepted === null) {
                $result = null;
            }
        }

        return $result;
    }

    private function listCovers(array $wideTypes, $type)
    {
        $isClass = !self::isBuiltInType($type) || $type === 'self' || $type === 'static';
        $result = false;
        foreach ($wideTypes as $wide) {
            // "Cart" extends "CartCore", never the other way round.
            $isSame = $wide === $type || $wide === $type . 'core';
            $isSubset = ($wide === 'bool' && in_array($type, array('false', 'true'), true))
                || ($wide === 'object' && $isClass);
            if ($isSame || $isSubset) {
                return true;
            }
            $isWideClass = !self::isBuiltInType($wide) || $wide === 'self' || $wide === 'static';
            if ($isClass && $isWideClass && $type !== $wide . 'core') {
                $result = null;
            }
        }

        return $result;
    }

    private function typeList($type)
    {
        $type = strtolower($type);
        if ($type === '') {
            return array('mixed');
        }
        if ($type[0] === '?') {
            $type = substr($type, 1) . '|null';
        }
        $type = str_replace('iterable', 'traversable|array', $type);

        return array_unique(explode('|', $type));
    }

    private function label($type)
    {
        return $type === '' ? '(none)' : $type;
    }
}
