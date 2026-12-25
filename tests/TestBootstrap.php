<?php declare(strict_types=1);

use Shopware\Core\TestBootstrapper;
use Symfony\Component\Dotenv\Dotenv;

function getProjectDir(): string
{
    if (isset($_SERVER['PROJECT_ROOT']) && file_exists($_SERVER['PROJECT_ROOT'])) {
        return $_SERVER['PROJECT_ROOT'];
    }
    if (isset($_ENV['PROJECT_ROOT']) && file_exists($_ENV['PROJECT_ROOT'])) {
        return $_ENV['PROJECT_ROOT'];
    }

    $rootDir = __DIR__;
    $dir = $rootDir;
    while (!file_exists($dir . '/.env')) {
        if ($dir === dirname($dir)) {
            return $rootDir;
        }
        $dir = dirname($dir);
    }

    return $dir;
}

// The bootstrapper drops the database it is given, so never fall back to DATABASE_URL.
$testDatabaseUrl = getenv('TEST_DATABASE_URL');
if ($testDatabaseUrl === false || $testDatabaseUrl === '') {
    throw new RuntimeException('TEST_DATABASE_URL must point to a disposable test database.');
}
if (!str_ends_with((string) parse_url($testDatabaseUrl, PHP_URL_PATH), '_test')) {
    throw new RuntimeException('The database name in TEST_DATABASE_URL must end in "_test", it gets dropped.');
}

(new Dotenv())->usePutenv()->load(getProjectDir() . '/.env');

$loader = (new TestBootstrapper())
    ->addCallingPlugin()
    ->addActivePlugins('MuckiTeamsPlugin')
    ->setDatabaseUrl($testDatabaseUrl)
    ->setForceInstallPlugins(true)
    ->bootstrap()
    ->getClassLoader()
;

$loader->addPsr4('MuckiTeamsPlugin\\tests\\', __DIR__);
