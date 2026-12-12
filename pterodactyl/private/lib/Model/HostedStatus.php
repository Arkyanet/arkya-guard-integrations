<?php

declare(strict_types=1);

namespace Arkya\Guard\Model;

enum HostedStatus: string
{
    case Active = 'ACTIVE';
    case Simulation = 'SIMULATION';
    case Paused = 'PAUSED';
    case Suspended = 'SUSPENDED';
    case Deleted = 'DELETED';
}
