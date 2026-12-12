<?php

declare(strict_types=1);

namespace Arkya\Guard\Model;

enum PortProto: string
{
    case Tcp = 'tcp';
    case Udp = 'udp';
    case Both = 'both';
}
