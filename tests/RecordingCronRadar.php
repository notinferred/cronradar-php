<?php

namespace CronRadar\Tests;

use CronRadar\CronRadar;

/** Records sync requests and answers them with queued HTTP statuses (200 once the queue is empty). */
final class RecordingCronRadar extends CronRadar
{
    /** @var array<int, array> */
    public static array $requests = [];

    /** @var array<int, int> */
    public static array $statuses = [];

    protected static function postSync(array $syncRequest, string $apiKey): int
    {
        self::$requests[] = $syncRequest;
        return array_shift(self::$statuses) ?? 200;
    }
}
