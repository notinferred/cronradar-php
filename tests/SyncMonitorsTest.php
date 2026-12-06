<?php

namespace CronRadar\Tests;

use PHPUnit\Framework\TestCase;

class SyncMonitorsTest extends TestCase
{
    private $originalApiKey;
    private $originalErrorLog;
    private $errorLogFile;

    protected function setUp(): void
    {
        $this->originalApiKey = getenv('CRONRADAR_API_KEY');
        putenv('CRONRADAR_API_KEY=test-api-key-123');
        $this->originalErrorLog = ini_get('error_log');
        $this->errorLogFile = tempnam(sys_get_temp_dir(), 'cronradar-tests-');
        ini_set('error_log', $this->errorLogFile);
        RecordingCronRadar::$requests = [];
        RecordingCronRadar::$statuses = [];
        RecordingCronRadar::$waits = [];
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->originalErrorLog);
        if ($this->errorLogFile !== false && file_exists($this->errorLogFile)) {
            unlink($this->errorLogFile);
        }

        if ($this->originalApiKey !== false) {
            putenv("CRONRADAR_API_KEY={$this->originalApiKey}");
        } else {
            putenv('CRONRADAR_API_KEY');
        }
    }

    private static function monitors(int $count): array
    {
        $monitors = [];
        for ($i = 0; $i < $count; $i++) {
            $monitors[] = ['key' => "job-{$i}", 'schedule' => '0 2 * * *'];
        }
        return $monitors;
    }

    public function testUpToTheRequestLimitReconcilesInOneRequestWithoutPartFields(): void
    {
        $this->assertTrue(RecordingCronRadar::syncMonitors(self::monitors(1000), 'laravel'));

        $this->assertCount(1, RecordingCronRadar::$requests);
        $request = RecordingCronRadar::$requests[0];
        $this->assertSame('reconcile', $request['mode']);
        $this->assertCount(1000, $request['monitors']);
        $this->assertArrayNotHasKey('syncId', $request);
    }

    public function testAboveTheRequestLimitSendsOneReconcileInParts(): void
    {
        $this->assertTrue(RecordingCronRadar::syncMonitors(self::monitors(2500), 'laravel'));

        $requests = RecordingCronRadar::$requests;
        $this->assertSame([1000, 1000, 500], array_map(fn ($r) => count($r['monitors']), $requests));
        $this->assertSame([1, 2, 3], array_column($requests, 'part'));
        $this->assertSame([3, 3, 3], array_column($requests, 'parts'));
        $this->assertSame(['reconcile-part'], array_values(array_unique(array_column($requests, 'mode'))));
        $this->assertCount(1, array_unique(array_column($requests, 'syncId')));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $requests[0]['syncId']);
        $keys = array_merge(...array_map(fn ($r) => array_column($r['monitors'], 'key'), $requests));
        $this->assertSame(array_column(self::monitors(2500), 'key'), $keys);
    }

    public function testEachSyncUsesANewSyncId(): void
    {
        RecordingCronRadar::syncMonitors(self::monitors(1500), 'laravel');
        RecordingCronRadar::syncMonitors(self::monitors(1500), 'laravel');

        $this->assertCount(2, array_unique(array_column(RecordingCronRadar::$requests, 'syncId')));
    }

    public function testRejectedPartStopsTheSyncAndReportsFailure(): void
    {
        RecordingCronRadar::$statuses = [200, 429];

        $this->assertFalse(RecordingCronRadar::syncMonitors(self::monitors(2500), 'laravel'));

        $this->assertCount(2, RecordingCronRadar::$requests);
        $this->assertStringContainsString('HTTP 429 on part 2 of 3', file_get_contents($this->errorLogFile));
    }

    public function testRateLimitedPartIsResentAfterItsRetryAfter(): void
    {
        RecordingCronRadar::$statuses = [200, [429, 20]];

        $this->assertTrue(RecordingCronRadar::syncMonitors(self::monitors(2500), 'laravel'));

        $this->assertSame([20], RecordingCronRadar::$waits);
        $this->assertSame([1, 2, 2, 3], array_column(RecordingCronRadar::$requests, 'part'));
    }

    public function testRateLimitWaitsBeyondTheBudgetStopTheSync(): void
    {
        RecordingCronRadar::$statuses = [[429, 60], [429, 50], [429, 30]];

        $this->assertFalse(RecordingCronRadar::syncMonitors(self::monitors(2500), 'laravel'));

        $this->assertSame([60, 50], RecordingCronRadar::$waits);
        $this->assertCount(3, RecordingCronRadar::$requests);
    }

    public function testRateLimitedSingleRequestIsNotRetried(): void
    {
        RecordingCronRadar::$statuses = [[429, 20]];

        $this->assertFalse(RecordingCronRadar::syncMonitors(self::monitors(3), 'laravel'));

        $this->assertSame([], RecordingCronRadar::$waits);
        $this->assertCount(1, RecordingCronRadar::$requests);
    }

    public function testRejectedSingleRequestReportsFailure(): void
    {
        RecordingCronRadar::$statuses = [500];

        $this->assertFalse(RecordingCronRadar::syncMonitors(self::monitors(3), 'laravel'));
    }

    public function testNoResponseReportsFailure(): void
    {
        RecordingCronRadar::$statuses = [0];

        $this->assertFalse(RecordingCronRadar::syncMonitors(self::monitors(3), 'laravel'));
    }

    public function testAnInvalidEntryStopsTheReconcileSoNoMonitorIsPausedForIt(): void
    {
        $monitors = self::monitors(3);
        $monitors[] = ['key' => str_repeat('k', 101), 'schedule' => '0 2 * * *'];
        $monitors[] = ['key' => 'no-schedule'];
        $monitors[] = 'not an entry';

        $this->assertFalse(RecordingCronRadar::syncMonitors($monitors, 'laravel'));

        $this->assertSame([], RecordingCronRadar::$requests);
        $this->assertStringContainsString('Reconciliation skipped: 3 discovered monitor(s)', file_get_contents($this->errorLogFile));
    }

    public function testAboveWhatOneReconcileCanCarrySendsNothing(): void
    {
        $this->assertFalse(RecordingCronRadar::syncMonitors(self::monitors(100001), 'laravel'));

        $this->assertSame([], RecordingCronRadar::$requests);
    }

    public function testAnEmptyRegistryIsStillOneReconcile(): void
    {
        $this->assertTrue(RecordingCronRadar::syncMonitors([], 'laravel'));

        $this->assertCount(1, RecordingCronRadar::$requests);
        $this->assertSame([], RecordingCronRadar::$requests[0]['monitors']);
    }

    public function testMissingApiKeyReportsFailureWithoutSending(): void
    {
        putenv('CRONRADAR_API_KEY');

        $this->assertFalse(RecordingCronRadar::syncMonitors(self::monitors(3), 'laravel'));
        $this->assertSame([], RecordingCronRadar::$requests);
    }
}
