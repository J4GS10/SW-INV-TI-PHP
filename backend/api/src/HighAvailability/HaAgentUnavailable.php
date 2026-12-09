<?php

declare(strict_types=1);

namespace App\HighAvailability;

/** The ha_agente container is not running or stopped writing its status. */
final class HaAgentUnavailable extends \RuntimeException
{
}
