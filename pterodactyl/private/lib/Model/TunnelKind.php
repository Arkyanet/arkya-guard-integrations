<?php

declare(strict_types=1);

namespace Arkya\Guard\Model;

enum TunnelKind: string
{
    case Wireguard = 'wireguard';
    case Gre = 'gre';
}
