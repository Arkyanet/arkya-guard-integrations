<?php

declare(strict_types=1);

namespace Pterodactyl\BlueprintFramework\Extensions\ipguard\Services;

final class PortInRange extends \DomainException
{
    public function __construct(public readonly array $row)
    {
        parent::__construct('The port belongs to the range ' . $row['from'] . '-' . $row['to'] . '.');
    }
}
