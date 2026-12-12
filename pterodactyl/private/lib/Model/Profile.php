<?php

declare(strict_types=1);

namespace Arkya\Guard\Model;

enum Profile: string
{
    case Generic = 'generic';
    case MinecraftJava = 'minecraft-java';
    case Fivem = 'fivem';
    case Novalife = 'novalife';
}
