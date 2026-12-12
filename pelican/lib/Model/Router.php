<?php

declare(strict_types=1);

namespace Arkya\Guard\Model;

enum Router: string
{
    case Linux = 'linux';
    case Mikrotik = 'mikrotik';
    case Vyos = 'vyos';
}
