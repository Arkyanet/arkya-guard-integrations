<?php

declare(strict_types=1);

namespace Arkya\Guard\Model;

enum OverageMode: string
{
    case Throttle = 'throttle';
    case Overage = 'overage';
}
