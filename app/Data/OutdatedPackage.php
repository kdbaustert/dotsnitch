<?php

declare(strict_types=1);

namespace App\Data;

/**
 * A package with a newer version out, as a ListsOutdated check reports it.
 */
final readonly class OutdatedPackage
{
    /**
     * @param  Package  $package  with the version installed now
     */
    public function __construct(
        public Package $package,
        public string $latest,
    ) {}
}
