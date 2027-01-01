<?php

declare(strict_types=1);

namespace Libok\Infrastructure\Persistence;

use Composer\InstalledVersions;
use Doctrine\Persistence\Mapping\Driver\MappingDriver;

/**
 * A name for the Doctrine caches that changes with the entity mapping, so that a new
 * version never reads the metadata, SQL or proxies of the one before.
 */
final class MappingFingerprint
{
    private const PACKAGES = ['doctrine/orm', 'doctrine/dbal', 'doctrine/common', 'doctrine/persistence'];

    /**
     * It describes the classes as loaded, not their files: while files are being replaced, a
     * process that still runs the old code must not store its mapping under the new name.
     *
     * @param list<class-string> $sqlClasses Classes whose code ends up in cached SQL, such as filters.
     */
    public static function of(MappingDriver $driver, array $sqlClasses = []): string
    {
        $hash = hash_init('xxh128');
        foreach (self::PACKAGES as $package) {
            hash_update($hash, $package . InstalledVersions::getReference($package));
        }
        foreach ($sqlClasses as $class) {
            hash_update($hash, (string) hash_file('xxh128', (string) (new \ReflectionClass($class))->getFileName()));
        }
        $classes = $driver->getAllClassNames();
        sort($classes);
        foreach ($classes as $name) {
            for ($class = new \ReflectionClass($name); $class !== false; $class = $class->getParentClass()) {
                // Properties and methods, without attributes.
                hash_update($hash, (string) $class);
                foreach ([$class, ...$class->getProperties(), ...$class->getMethods()] as $element) {
                    foreach ($element->getAttributes() as $attribute) {
                        hash_update($hash, $attribute->getName() . serialize($attribute->getArguments()));
                    }
                }
            }
        }

        return hash_final($hash);
    }
}
