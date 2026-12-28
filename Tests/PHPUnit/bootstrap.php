<?php

$appRoot = dirname(__DIR__, 2);
$autoloadPaths = [
    $appRoot . '/vendor/autoload.php',
    dirname($appRoot, 2) . '/autoload.php'
];

foreach ($autoloadPaths as $autoloadPath) {
    if (is_file($autoloadPath)) {
        require_once $autoloadPath;
        // The app may not be registered in the installation's Composer autoloader if it was not installed
        // via Composer (e.g. created locally). Register its namespace explicitly in that case.
        $loader = null;
        foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $vendorDir => $registered) {
            if (realpath($vendorDir) === realpath(dirname($autoloadPath))) {
                $loader = $registered;
            }
        }
        if ($loader instanceof \Composer\Autoload\ClassLoader && ! array_key_exists('kabachello\\Shopper\\', $loader->getPrefixesPsr4())) {
            $loader->addPsr4('kabachello\\Shopper\\', $appRoot . '/');
        }
        return;
    }
}

throw new \RuntimeException('Composer autoloader not found. Install the app or host dependencies before running PHPUnit.');
