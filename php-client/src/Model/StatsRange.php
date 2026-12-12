<?php

declare(strict_types=1);

namespace Arkya\Guard\Model;

enum StatsRange: string
{
    case OneHour = '1h';
    case OneDay = '24h';
    case SevenDays = '7d';
    case ThirtyDays = '30d';
}
