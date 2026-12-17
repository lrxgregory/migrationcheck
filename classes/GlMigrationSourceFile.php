<?php
/**
 * What one PHP file really references, read from its tokens: comments and strings are ignored,
 * class names are resolved through the namespace and the "use" imports of the file.
 *
 * Nothing is executed. Written for PHP 5.6+.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/GlMigrationSignature.php';

class GlMigrationSourceFile
{
    const NAME = '\\\\?[A-Za-z_]\w*(?:\\\\[A-Za-z_]\w*)*';

    // Characters read before a use to find a version test, about 25 lines.
    const GUARD_DISTANCE = 1500;

    private $code = '';
    private $namespace = '';
    private $imports = array();

    // Lowercase sets (name => true): PHP class and method names are case-insensitive.
    private $classes = array();
    private $staticCalls = array();
    private $methodCalls = array();

    // Lowercase symbol => symbol as written, see requiredApis().
    private $requiredApis = array();

    // Member name ("method", "$property" or "CONSTANT") => module named in the comment PrestaShop
    // writes above it, null if none.
    private $members = array();

    // Lowercase set of the method names.
    private $methods = array();

    public function __construct($source)
    {
        $this->readTokens((string) $source);
        $this->readImports();
        $this->readClassReferences();
        $this->readCalls();
    }

    /**
     * @param string $symbol "Class::method(", "->method(", "_CONSTANT_" or a full class name
     */
    public function uses($symbol)
    {
        $name = strtolower(rtrim($symbol, '('));
        if (strpos($name, '->') === 0) {
            return isset($this->methodCalls[substr($name, 2)]);
        }
        if (strpos($name, '::') !== false) {
            return isset($this->staticCalls[$name]);
        }
        if (strpos($symbol, '_') === 0) {
            return (bool) preg_match('/\b' . preg_quote($symbol, '/') . '\b/', $this->code);
        }

        return isset($this->classes[$name]);
    }

    /**
     * Classes and static methods this code cannot run without. An import, a parameter type, instanceof
     * or Name::class break nothing when the class is missing. Parent classes: see declarations().
     *
     * @return array lowercase symbol => symbol, "Class::method(" or a full class name
     */
    public function requiredApis()
    {
        return $this->requiredApis;
    }

    /**
     * Is every use of this symbol preceded, in the same function, by a test on the PrestaShop version
     * or on the existence of the API? A hint, not a proof: the branches are not followed.
     *
     * @param string $symbol    see uses()
     * @param string $removedIn version that removed it, e.g. "9.0"
     */
    public function isGuarded($symbol, $removedIn)
    {
        // An import runs nothing: only the places that use the symbol need a test.
        $code = preg_replace('/\buse\s+[^;()]+;/', '', $this->code);
        $positions = $this->usePositions($symbol, $code);

        foreach ($positions as $position) {
            $start = max(0, $position - self::GUARD_DISTANCE);
            $before = substr($code, $start, $position - $start);
            // Named functions only: a closure runs under the tests of the function around it.
            preg_match_all('/\bfunction\s+&?\s*\w+\s*\(/i', $before, $functions, PREG_OFFSET_CAPTURE);
            $lastFunction = end($functions[0]);
            if ($lastFunction !== false) {
                $before = substr($before, $lastFunction[1]);
            }
            if (!$this->hasUsefulGuard($before, $removedIn)) {
                return false;
            }
        }

        return !empty($positions);
    }

    /**
     * Same rules as uses(): a method of the same name in another class is not a use of the symbol.
     *
     * @return array offsets in $code
     */
    private function usePositions($symbol, $code)
    {
        $name = strtolower(rtrim($symbol, '('));
        $isMethod = strpos($name, '->') === 0;
        $isStaticCall = strpos($name, '::') !== false;
        if ($isMethod) {
            $method = substr($name, 2);
            $pattern = '/(\$this\s*)?->\s*' . preg_quote($method, '/') . '\s*\(/i';
        } elseif ($isStaticCall) {
            list($class, $method) = explode('::', $name);
            $pattern = '/(?<![\w\\\\$])(' . self::NAME . ')\s*::\s*' . preg_quote($method, '/') . '\s*\(/i';
        } else {
            $segments = explode('\\', $name);
            $names = array(preg_quote(end($segments), '/'));
            foreach ($this->imports as $alias => $fullName) {
                if (strtolower($fullName) === $name) {
                    $names[] = preg_quote($alias, '/'); // use Name as Alias;
                }
            }
            // Neither a method of that name, nor a class of the same name in another namespace.
            $otherNamespace = count($segments) === 1 ? '(?<!\w\\\\)' : '';
            $pattern = '/(?<![\w$>:])(?<!function )' . $otherNamespace . '(?:' . implode('|', $names) . ')(?:Core)?\b'
                . '(?!\s+&?\s*(?:\.\.\.)?\$)/i'; // a parameter type runs nothing
        }
        preg_match_all($pattern, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $positions = array();
        foreach ($matches as $match) {
            $isOwnMethod = $isMethod && isset($match[1]) && $match[1][0] !== '' && isset($this->methods[$method]);
            $isOtherClass = $isStaticCall && $this->resolve($match[1][0]) !== $class;
            if (!$isOwnMethod && !$isOtherClass) {
                $positions[] = $match[0][1];
            }
        }

        return $positions;
    }

    /**
     * @param string $before    code of the function, up to the use of the API
     * @param string $removedIn see isGuarded()
     */
    private function hasUsefulGuard($before, $removedIn)
    {
        $guard = '/version_compare\s*\(|_PS_VERSION_|compare_?\d{2}|(?:method|class)_exists\s*\(|is_callable\s*\(/i';
        $comparison = '/version_compare\s*\(\s*_PS_VERSION_\s*,\s*[\'"]([\d.]+)[\'"]\s*,\s*[\'"]([<>]=?|lt|le|gt|ge)[\'"]\s*\)/i';
        preg_match_all($comparison, $before, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $match) {
            $afterTest = substr($before, $match[0][1] + strlen($match[0][0]));
            if (!$this->alwaysRunsAfter($removedIn, $match[1][0], $match[2][0], $afterTest)) {
                return true;
            }
        }
        $otherCode = preg_replace($comparison, '', $before);

        return preg_match($guard, $otherCode) === 1;
    }

    /**
     * "if (version >= 1.7) { here }" and "if (version < 1.4) {...} else { here }" protect nothing:
     * this code also runs in the version that removed the API. Neither does "if (version >= 8) { here }"
     * for an API removed in 9.
     *
     * @param string $removedIn see isGuarded()
     * @param string $version   version written in the test
     * @param string $afterTest code between the version test and the use of the API
     */
    private function alwaysRunsAfter($removedIn, $version, $operator, $afterTest)
    {
        // Major only: for PHP, "8" is lower than "8.0".
        $removedInMajor = (string) (int) $removedIn;
        if (version_compare($version, $removedInMajor, '>=')) {
            return false;
        }
        $depth = substr_count($afterTest, '{') - substr_count($afterTest, '}');
        $hasElse = preg_match('/\belse\b/i', $afterTest) === 1;
        $isLowerBound = in_array(strtolower($operator), array('>', '>=', 'gt', 'ge'), true);

        return $isLowerBound ? $depth > 0 && !$hasElse : $depth === 1 && $hasElse;
    }

    /**
     * Same source without its comments, strings kept.
     */
    public static function withoutComments($source)
    {
        $code = '';
        $tokens = @token_get_all($source); // @: see readTokens()
        foreach ($tokens as $token) {
            $isComment = is_array($token) && in_array($token[0], array(T_COMMENT, T_DOC_COMMENT), true);
            $text = is_array($token) ? $token[1] : $token;
            $code .= $isComment ? ' ' : $text;
        }

        return $code;
    }

    /**
     * @return array "method", "$property" or "CONSTANT" => module that installed it, or null
     */
    public function members()
    {
        return $this->members;
    }

    /**
     * Classes declared in the file with the signature of their methods. The same class can be
     * declared twice, in the two branches of a version test.
     *
     * @return array list of array(class: short name, name: with its namespace, parent: full name or '',
     *               methods: name => text readable by GlMigrationSignature)
     */
    public function declarations()
    {
        $classPattern = '/(?<![:\w$])(?:class|trait|interface)\s+(?!extends\b|implements\b)(\w+)(?:\s+extends\s+(' . self::NAME . '))?/i';
        $methodPattern = '/((?:\b(?:abstract|final|public|protected|private|static)\s+)*)function\s+&?\s*(\w+)\s*\(/i';
        preg_match_all($classPattern, $this->code, $classes, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        preg_match_all($methodPattern, $this->code, $methods, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $declarations = array();
        foreach ($classes as $index => $class) {
            $start = $class[0][1];
            $end = isset($classes[$index + 1]) ? $classes[$index + 1][0][1] : strlen($this->code);
            $signatures = array();
            foreach ($methods as $method) {
                $position = $method[0][1];
                $name = $method[2][0];
                if ($position > $start && $position < $end && !isset($signatures[$name])) {
                    $afterParenthesis = $position + strlen($method[0][0]);
                    $signatures[$name] = $this->signatureText($method[1][0], $afterParenthesis);
                }
            }
            $shortName = $class[1][0];
            $declarations[] = array(
                'class' => $shortName,
                'name' => $this->namespace === '' ? $shortName : $this->namespace . '\\' . $shortName,
                'parent' => isset($class[2]) ? $this->fullName($class[2][0]) : '',
                'methods' => $signatures,
            );
        }

        return $declarations;
    }

    /**
     * @param int $start position just after the opening parenthesis of the parameters
     */
    private function signatureText($modifiers, $start)
    {
        $parameters = array();
        $current = '';
        $depth = 1;
        $length = strlen($this->code);
        for ($position = $start; $position < $length && $depth > 0; ++$position) {
            $character = $this->code[$position];
            if (strpos('([{', $character) !== false) {
                ++$depth;
            } elseif (strpos(')]}', $character) !== false) {
                --$depth;
            }
            if ($depth === 0 || ($depth === 1 && $character === ',')) {
                $parameters[] = $this->parameterText($current);
                $current = '';
            } else {
                $current .= $character;
            }
        }

        $returnType = '';
        if (preg_match('/\G\s*:\s*([^{;]+)/', $this->code, $match, 0, $position)) {
            $returnType = ': ' . $this->typeText($match[1]);
        }
        $modifiers = strtolower(trim(preg_replace('/\s+/', ' ', $modifiers)));

        return $modifiers . ' (' . implode(', ', array_filter($parameters)) . ')' . $returnType;
    }

    private function parameterText($parameter)
    {
        $pattern = '/^\s*(?:(?:public|protected|private|readonly)\s+)*([^$&.=]*?)\s*(&?)\s*((?:\.\.\.)?)\s*\$(\w+)\s*(?:=\s*(.*))?$/is';
        if (!preg_match($pattern, $parameter, $match)) {
            return ''; // trailing comma
        }
        $type = $this->typeText($match[1]);
        $text = ($type === '' ? '' : $type . ' ') . $match[2] . $match[3] . '$' . $match[4];
        if (!isset($match[5])) {
            return $text;
        }

        return $text . (strtolower(trim($match[5])) === 'null' ? ' = null' : ' = default');
    }

    private function typeText($type)
    {
        $type = preg_replace('/[\s()]+/', '', $type);
        $parts = preg_split('/([|&?])/', $type, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        foreach ($parts as $index => $part) {
            if (strpos('|&?', $part) === false && !GlMigrationSignature::isBuiltInType($part)) {
                $parts[$index] = $this->fullName($part);
            }
        }

        return implode('', $parts);
    }

    /**
     * Rebuilds the code without comments nor string contents, and lists the members on the way.
     */
    private function readTokens($source)
    {
        $marker = null;
        $inSignature = false;
        $inProperty = false;
        $inConstant = false;
        $propertyKeywords = array(T_PUBLIC, T_PROTECTED, T_PRIVATE, T_VAR);

        // @: code written for another PHP version may raise compile warnings.
        $tokens = @token_get_all($source);
        foreach ($tokens as $token) {
            $type = is_array($token) ? $token[0] : null;
            $text = is_array($token) ? $token[1] : $token;

            if ($type === T_COMMENT || $type === T_DOC_COMMENT) {
                if (preg_match('/^\s*\*?\s*module:\s*(\w+)/m', $text, $match)) {
                    $marker = $match[1];
                }
                $this->code .= ' ';
                continue;
            }
            // Versions and operators are kept: version tests are read by hasUsefulGuard().
            $isVersionTest = $type === T_CONSTANT_ENCAPSED_STRING
                && preg_match('/^[\'"](?:[\d.]+|[<>]=?|lt|le|gt|ge)[\'"]$/i', $text);
            if ($isVersionTest) {
                $this->code .= $text;
                continue;
            }
            if ($type === T_CONSTANT_ENCAPSED_STRING ||$type === T_ENCAPSED_AND_WHITESPACE || $type === T_INLINE_HTML) {
                $this->code .= "''";
                continue;
            }

            $this->code .= $text;

            if (in_array($type, $propertyKeywords, true)) {
                $inProperty = true; // until a function or a constant follows
            } elseif ($type === T_FUNCTION) {
                $inSignature = true;
                $inProperty = false;
            } elseif ($type === T_CONST) {
                $inConstant = true;
                $inProperty = false;
            } elseif ($inSignature && $type === T_STRING) {
                $this->members[$text] = $marker;
                $this->methods[strtolower($text)] = true;
                $marker = null;
                $inSignature = false;
            } elseif ($inConstant && $type === T_STRING) {
                $this->members[$text] = $marker;
                $inConstant = false;
            } elseif ($inProperty && $type === T_VARIABLE) {
                $this->members[$text] = $marker;
                $inProperty = false;
            } elseif ($text === '(') {
                $inSignature = false; // closure: no name
            } elseif ($text === ';') {
                $marker = null; // the comment was about a property or a constant
            }
        }
    }

    private function readImports()
    {
        if (preg_match('/\bnamespace\s+([\w\\\\]+)\s*[;{]/', $this->code, $match)) {
            $this->namespace = $match[1];
        }

        preg_match_all('/\buse\s+([^;()]+);/', $this->code, $statements);
        foreach ($statements[1] as $statement) {
            if (preg_match('/^(function|const)\s/', $statement)) {
                continue;
            }
            $prefix = '';
            if (preg_match('/^([\w\\\\]+\\\\)\s*\{(.*)\}\s*$/s', $statement, $group)) {
                $prefix = $group[1];
                $statement = $group[2];
            }
            foreach (explode(',', $statement) as $import) {
                $this->addImport($prefix . trim($import));
            }
        }
    }

    private function addImport($import)
    {
        if (!preg_match('/^(' . self::NAME . ')(?:\s+as\s+(\w+))?$/i', $import, $match)) {
            return;
        }
        $fullName = ltrim($match[1], '\\');
        $segments = explode('\\', $fullName);
        $alias = isset($match[2]) ? $match[2] : end($segments);
        $this->imports[strtolower($alias)] = $fullName;

        // A global class only counts where it is used: "use Attribute;" also imports the PHP 8 one.
        if (count($segments) > 1) {
            $this->classes[strtolower($fullName)] = true;
        }
    }

    private function readClassReferences()
    {
        $patterns = array(
            '/\b(?:new|extends|instanceof)\s+(' . self::NAME . ')/i',
            '/[(,|?]\s*(' . self::NAME . ')\s+&?\s*\$\w/', // parameter types and catch
        );
        foreach ($patterns as $pattern) {
            preg_match_all($pattern, $this->code, $matches);
            foreach ($matches[1] as $name) {
                $this->classes[$this->resolve($name)] = true;
            }
        }

        $namePattern = self::NAME;
        preg_match_all('/\b(?:new|implements)\s+(' . $namePattern . '(?:\s*,\s*' . $namePattern . ')*)/i', $this->code, $matches);
        foreach ($matches[1] as $names) {
            foreach (preg_split('/\s*,\s*/', $names) as $name) {
                $this->addRequiredApi($this->withoutCore($this->fullName($name)));
            }
        }
    }

    private function readCalls()
    {
        $staticPattern = '/(?<![\w\\\\$])(' . self::NAME . ')\s*::\s*(\$?\w+)\s*(\(?)/';
        preg_match_all($staticPattern, $this->code, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $class = $this->resolve($match[1]);
            $isNativeAttribute = $class === 'attribute' && preg_match('/^(TARGET_\w+|IS_REPEATABLE)$/', $match[2]);
            if (!$isNativeAttribute) {
                $this->classes[$class] = true;
            }
            $className = $this->withoutCore($this->fullName($match[1]));
            if (!$isNativeAttribute && strtolower($match[2]) !== 'class') {
                $this->addRequiredApi($className);
            }
            if ($match[3] === '(') {
                $this->addRequiredApi($className . '::' . $match[2] . '(');
                $this->staticCalls[$class . '::' . strtolower($match[2])] = true;
            }
        }

        preg_match_all('/(\$this\s*)?->\s*(\w+)\s*\(/', $this->code, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $method = strtolower($match[2]);
            $isOwnMethod = $match[1] !== '' && isset($this->methods[$method]);
            if (!$isOwnMethod) {
                $this->methodCalls[$method] = true;
            }
        }
    }

    private function addRequiredApi($symbol)
    {
        $this->requiredApis[strtolower($symbol)] = $symbol;
    }

    private function resolve($name)
    {
        return strtolower($this->withoutCore($this->fullName($name)));
    }

    /**
     * "ToolsCore" is the same API as "Tools".
     */
    private function withoutCore($fullName)
    {
        return strpos($fullName, '\\') === false ? preg_replace('/Core$/', '', $fullName) : $fullName;
    }

    private function fullName($name)
    {
        if ($name[0] === '\\') {
            return substr($name, 1);
        }
        $segments = explode('\\', $name, 2);
        $alias = strtolower($segments[0]);
        if (isset($this->imports[$alias])) {
            $rest = isset($segments[1]) ? '\\' . $segments[1] : '';

            return $this->imports[$alias] . $rest;
        }

        return $this->namespace === '' ? $name : $this->namespace . '\\' . $name;
    }
}
