<?php

namespace CronRadar\Tests;

use CronRadar\CronRadar;

/** Records sync requests and waits, answering requests with queued responses (200 once the queue is empty). */
final class RecordingCronRadar extends CronRadar
{
    /** @var array<int, array> */
    public static array $requests = [];

    /** @var array<int, int|array{0: int, 1: int|null}> A status, or a status and its Retry-After seconds. */
    public static array $statuses = [];

    /** @var array<int, int> */
    public static array $waits = [];

    protected static function postSync(array $syncRequest, string $apiKey): array
    {
        self::$requests[] = $syncRequest;
        $response = array_shift(self::$statuses) ?? 200;
        return is_array($response) ? $response : [$response, null];
    }

    protected static function wait(int $seconds): void
    {
        self::$waits[] = $seconds;
    }
}
