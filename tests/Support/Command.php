<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Runs a PHP script in a process of its own and returns its output.
 */
final class Command
{
    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment Added to the one of the test.
     */
    public static function php(array $arguments, array $environment = []): string
    {
        return self::start($arguments, $environment)();
    }

    /**
     * Returns at once. Call the result to wait for the end and get the output.
     *
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @return \Closure(): string
     */
    public static function start(array $arguments, array $environment = []): \Closure
    {
        $environment += array_filter($_ENV, 'is_string') + getenv();
        $process = proc_open(
            [PHP_BINARY, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            dirname(__DIR__, 2),
            $environment,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start PHP.');
        }

        return static function () use ($process, $pipes, $arguments): string {
            $output = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            if (proc_close($process) !== 0) {
                throw new \RuntimeException($arguments[0] . ' failed: ' . $output);
            }

            return $output;
        };
    }

    /** @param array<string, string> $environment */
    public static function migrate(array $environment = []): void
    {
        self::php(['vendor/bin/doctrine-migrations', 'migrations:migrate', '--no-interaction'], $environment);
    }
}
