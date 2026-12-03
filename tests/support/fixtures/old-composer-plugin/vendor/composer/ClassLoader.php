<?php

/**
 * Test fixture for issue #1348: the class loader of an old Composer.
 *
 * Plugins built with Composer 1.x ship a Composer\Autoload\ClassLoader with
 * no constructor argument, no registry of loaders and so no
 * getRegisteredLoaders(). PHP keeps the first declaration of a class, so when
 * such a plugin loads before WPMCP, every later vendor/autoload.php in the
 * request, ours included, builds its loader from this class.
 *
 * Written for the tests after the shape of the Composer 1.x loader (the same
 * private properties, which the autoload_static.php of a current Composer
 * writes into, and the same public methods), cut down to class map and PSR-4
 * lookups. It must never gain getRegisteredLoaders(): its absence is the
 * point of the fixture.
 */

// phpcs:disable -- a test fixture standing in for third-party code.

namespace Composer\Autoload;

class ClassLoader
{
    // PSR-4
    private $prefixLengthsPsr4 = array();
    private $prefixDirsPsr4 = array();
    private $fallbackDirsPsr4 = array();

    // PSR-0
    private $prefixesPsr0 = array();
    private $fallbackDirsPsr0 = array();

    private $useIncludePath = false;
    private $classMap = array();
    private $classMapAuthoritative = false;
    private $missingClasses = array();
    private $apcuPrefix;

    public function getPrefixesPsr4()
    {
        return $this->prefixDirsPsr4;
    }

    public function getClassMap()
    {
        return $this->classMap;
    }

    public function addClassMap(array $classMap)
    {
        $this->classMap = $this->classMap ? array_merge($this->classMap, $classMap) : $classMap;
    }

    public function setPsr4($prefix, $paths)
    {
        if (! $prefix) {
            $this->fallbackDirsPsr4 = (array) $paths;

            return;
        }
        $length = strlen($prefix);
        if ('\\' !== $prefix[ $length - 1 ]) {
            throw new \InvalidArgumentException('A non-empty PSR-4 prefix must end with a namespace separator.');
        }
        $this->prefixLengthsPsr4[ $prefix[0] ][ $prefix ] = $length;
        $this->prefixDirsPsr4[ $prefix ]                  = (array) $paths;
    }

    public function register($prepend = false)
    {
        spl_autoload_register(array($this, 'loadClass'), true, $prepend);
    }

    public function unregister()
    {
        spl_autoload_unregister(array($this, 'loadClass'));
    }

    public function loadClass($class)
    {
        if ($file = $this->findFile($class)) {
            includeFile($file);

            return true;
        }
    }

    public function findFile($class)
    {
        if (isset($this->classMap[ $class ])) {
            return $this->classMap[ $class ];
        }
        if ($this->classMapAuthoritative || isset($this->missingClasses[ $class ])) {
            return false;
        }

        $logical = strtr($class, '\\', DIRECTORY_SEPARATOR) . '.php';
        $first   = $class[0];
        if (isset($this->prefixLengthsPsr4[ $first ])) {
            $sub = $class;
            while (false !== $last = strrpos($sub, '\\')) {
                $sub    = substr($sub, 0, $last);
                $search = $sub . '\\';
                if (isset($this->prefixDirsPsr4[ $search ])) {
                    $end = DIRECTORY_SEPARATOR . substr($logical, $last + 1);
                    foreach ($this->prefixDirsPsr4[ $search ] as $dir) {
                        if (file_exists($file = $dir . $end)) {
                            return $file;
                        }
                    }
                }
            }
        }
        foreach ($this->fallbackDirsPsr4 as $dir) {
            if (file_exists($file = $dir . DIRECTORY_SEPARATOR . $logical)) {
                return $file;
            }
        }

        // Like the original: a class this loader could not find is not looked up again.
        $this->missingClasses[ $class ] = true;

        return false;
    }
}

/**
 * Scope isolated include, as in the original: the included file sees no $this.
 */
function includeFile($file)
{
    include $file;
}
