<?php

declare(strict_types=1);

namespace Arkya\Guard\Model;

enum Scope: string
{
    case IpsRead = 'guard.ips:read';
    case IpsWrite = 'guard.ips:write';
    case TunnelsWrite = 'guard.tunnels:write';
    case StatsRead = 'guard.stats:read';
    case WhitelabelRead = 'guard.whitelabel:read';
}
