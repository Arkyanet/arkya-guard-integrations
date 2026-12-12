<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

final class AllocationNotProtected extends \DomainException
{
    public function __construct()
    {
        parent::__construct('The allocation does not use a protected IP of the account.');
    }
}
