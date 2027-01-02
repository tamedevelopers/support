<?php

declare(strict_types=1);

namespace Tamedevelopers\Support;

use FilesystemIterator;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use Tamedevelopers\Support\Capsule\File;
use Tamedevelopers\Support\Traits\ServerTrait;


/**
 * Autoloader and file loader.
 *
 * - Supports class, trait, interface, and enum (PHP 8.1+)
 * - Supports namespaced and global (legacy) declarations
 * - Supports several declarations in one file
 * - Loads plain files and files that declare functions immediately
 * - A namespaced class can be used by its short name when that name is unique
 * - Safe to call load() more than once
 */
class AutoloadRegister
{
    use ServerTrait;

    /** @var array<string,string> lowercase FQN => file path */
    private static array $classMap = [];

    /** @var array<string,array<string,string>> lowercase short name => [lowercase FQN => FQN] */
    private static array $shortMap = [];

    /** @var array<string,string> file path => file path (loaded immediately) */
    private static array $fileMap = [];

    /** Ensure we only register spl_autoload once. */
    private static bool $registered = false;

    /**
     * Autoload classes and files in the given folder(s).
     *
     * @param string|array $baseDirectory Directory path relative to application base.
     * - Do not include the root path. e.g. 'classes' or 'app/main'
     */
    public static function load(string|array $baseDirectory): void
    {
        foreach ((array) $baseDirectory as $directory) {
            $path = self::formatWithBaseDirectory($directory);
            if (File::isDirectory($path)) {
                self::scan($path);
            }
        }

        // register BEFORE loading files, since a file may use a class
        if (!self::$registered) {
            spl_autoload_register([self::class, 'loadClass']);
            self::$registered = true;
        }

        self::loadFiles();
    }

    /**
     * Autoload callback.
     */
    public static function loadClass(string $className): void
    {
        $key = strtolower(ltrim($className, '\\'));

        // exact match (namespaced or global)
        if (isset(self::$classMap[$key])) {
            require_once self::$classMap[$key];
            return;
        }

        // short name of a namespaced class, only when unambiguous
        $matches = self::$shortMap[$key] ?? [];
        if (count($matches) === 1) {
            $fqn = reset($matches);
            require_once self::$classMap[key($matches)];

            if (class_exists($fqn, false) || interface_exists($fqn, false) || trait_exists($fqn, false)) {
                class_alias($fqn, $className);
            }
        }
    }

    /**
     * Discovered classes (useful for debugging).
     *
     * @return array<string,string>
     */
    public static function getClassMap(): array
    {
        return self::$classMap;
    }

    /**
     * Load plain files and files that declare functions.
     */
    private static function loadFiles(): void
    {
        foreach (self::$fileMap as $filePath) {
            require_once $filePath;
        }
    }

    /**
     * Scan a directory once and fill the class and file maps.
     */
    private static function scan(string $base): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
        );

        $paths = [];
        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                $paths[] = $file->getPathname();
            }
        }
        sort($paths); // same order on every system

        foreach ($paths as $path) {
            [$classes, $hasFunctions] = self::parseFile($path);
            $filePath = self::pathReplacer($path);

            foreach ($classes as $fqn) {
                $key = strtolower($fqn);
                self::$classMap[$key] ??= $filePath;

                $position = strrpos($fqn, '\\');
                if ($position !== false) {
                    self::$shortMap[strtolower(substr($fqn, $position + 1))][$key] = $fqn;
                }
            }

            if (empty($classes) || $hasFunctions) {
                self::$fileMap[$filePath] = $filePath;
            }
        }
    }

    /**
     * Read the declarations in a PHP file.
     *
     * @return array{0: array<string>, 1: bool} [class names, declares functions]
     */
    private static function parseFile(string $filePath): array
    {
        // drop whitespace and comments so neighbours are easy to check
        $tokens = array_values(array_filter(
            token_get_all((string) File::get($filePath)),
            fn($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));

        $targets = [T_CLASS, T_TRAIT, T_INTERFACE];
        if (defined('T_ENUM')) {
            $targets[] = T_ENUM;
        }

        $namespace = '';
        $classes = [];
        $hasFunctions = false;
        $depth = 0;
        $classDepth = null;   // brace depth where the current class body began
        $classPending = false;

        foreach ($tokens as $i => $token) {
            $id   = is_array($token) ? $token[0] : $token;
            $next = $tokens[$i + 1] ?? null;
            $prev = $tokens[$i - 1] ?? null;
            $prevId = is_array($prev) ? $prev[0] : $prev;

            if ($id === '{' || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
                if ($classPending && $id === '{') {
                    $classDepth = $depth;
                    $classPending = false;
                }
            } elseif ($id === '}') {
                if ($classDepth === $depth) {
                    $classDepth = null;
                }
                $depth--;
            } elseif ($id === T_NAMESPACE) {
                // PHP 8 returns "App\Models" as one token, PHP 7 as several
                $namespace = '';
                for ($j = $i + 1; isset($tokens[$j]) && is_array($tokens[$j]); $j++) {
                    $namespace .= $tokens[$j][1];
                }
            } elseif (in_array($id, $targets, true) && $prevId !== T_DOUBLE_COLON) {
                // "Foo::class" is skipped above; anonymous classes have no name
                if (is_array($next) && $next[0] === T_STRING && $prevId !== T_NEW) {
                    $classes[] = ltrim($namespace . '\\' . $next[1], '\\');
                }
                $classPending = true;
            } elseif ($id === T_FUNCTION && $classDepth === null && $prevId !== T_USE) {
                // named function (not a closure), including "function &name"
                $name = (is_array($next) ? $next[0] === T_STRING : $next !== '(')
                    ? $next : ($tokens[$i + 2] ?? null);
                if (is_array($name) && $name[0] === T_STRING) {
                    $hasFunctions = true;
                }
            }
        }

        return [$classes, $hasFunctions];
    }

}