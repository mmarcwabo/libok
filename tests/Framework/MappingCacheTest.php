<?php

declare(strict_types=1);

namespace Tests\Framework;

use Tests\Support\Command;

/**
 * Deploys a new version over an older one that has filled the real file cache.
 */
final class MappingCacheTest extends KernelTestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/libok-deployment-' . bin2hex(random_bytes(6));
        $project = dirname(__DIR__, 2);
        foreach (['src', 'config'] as $directory) {
            $this->copy($project . '/' . $directory, $this->root . '/' . $directory);
        }
        mkdir($this->root . '/vendor');
        mkdir($this->root . '/storage');
        // The dependencies of the project, with the classes of the copy.
        file_put_contents($this->root . '/vendor/autoload.php', '<?php
            $loader = require ' . var_export($project . '/vendor/autoload.php', true) . ';
            spl_autoload_register(static function (string $class): void {
                $file = dirname(__DIR__) . "/src/" . str_replace("\\\\", "/", substr($class, 6)) . ".php";
                if (str_starts_with($class, "Libok\\\\") && is_file($file)) {
                    require_once $file;
                }
            }, true, true);

            return $loader;');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
        parent::tearDown();
    }

    public function testAnOrganizationWriteWorksAfterTheMappingChanged(): void
    {
        $this->ensureSchema();
        $environment = ['APP_ENV' => 'production', 'APP_DEBUG' => 'false'];
        if (isMemorySqlite()) {
            $environment['DB_PATH'] = $this->root . '/storage/test.sqlite';
            Command::migrate($environment);
        }
        $auditLog = $this->makeOlder('AuditLog', "#[ORM\\Column(name: 'organization_id', type: 'string', length: 36, nullable: true)]", '');
        $user = $this->makeOlder('User', 'function getEmail(', 'function getAddress(');
        $script = dirname(__DIR__) . '/Support/deployment.php';
        Command::php([$script, $this->root, 'warm'], $environment);
        self::assertSame([1, 1], [$this->folders('doctrine'), $this->folders('proxies')], 'The older version must fill the cache.');

        file_put_contents($this->root . '/src/Domain/Entities/User.php', $user);
        Command::php([$script, $this->root, 'warm'], $environment);
        self::assertSame([2, 2], [$this->folders('doctrine'), $this->folders('proxies')]);

        // Only an attribute differs from the version before.
        file_put_contents($this->root . '/src/Domain/Entities/AuditLog.php', $auditLog);
        self::assertSame(
            ['status' => 201, 'audited' => true, 'email' => 'ada@example.test'],
            $this->decode(Command::php([$script, $this->root, 'write'], $environment)),
        );
        self::assertSame([3, 3], [$this->folders('doctrine'), $this->folders('proxies')]);

        Command::php([$script, $this->root, 'warm'], $environment);
        self::assertSame([3, 3], [$this->folders('doctrine'), $this->folders('proxies')], 'An unchanged mapping must keep its cache.');
    }

    /** Returns the current source. */
    private function makeOlder(string $entity, string $current, string $older): string
    {
        $file = $this->root . '/src/Domain/Entities/' . $entity . '.php';
        $source = (string) file_get_contents($file);
        self::assertSame(1, substr_count($source, $current));
        file_put_contents($file, str_replace($current, $older, $source));

        return $source;
    }

    private function folders(string $cache): int
    {
        return count(glob($this->root . '/storage/cache/' . $cache . '/*', GLOB_ONLYDIR) ?: []);
    }

    private function copy(string $from, string $to): void
    {
        mkdir($to, 0777, true);
        foreach (new \FilesystemIterator($from) as $entry) {
            $target = $to . '/' . $entry->getFilename();
            $entry->isDir() ? $this->copy((string) $entry, $target) : copy((string) $entry, $target);
        }
    }

    private function remove(string $directory): void
    {
        foreach (new \FilesystemIterator($directory) as $entry) {
            $entry->isDir() ? $this->remove((string) $entry) : unlink((string) $entry);
        }
        rmdir($directory);
    }
}
