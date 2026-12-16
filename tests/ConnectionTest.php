<?php

namespace CronRadar;

use PHPUnit\Framework\TestCase;

// Exercise the real SDK up to cURL, without contacting a monitoring account.
function curl_init($url) { return (object) ['url' => $url, 'options' => []]; }
function curl_setopt($curl, $name, $value) { $curl->options[$name] = $value; }
function curl_getinfo($curl, $name) { return $curl->status; }
function curl_exec($curl)
{
    ConnectionTest::$requests[] = $curl;
    [$curl->status, $body] = array_shift(ConnectionTest::$responses) ?? [500, []];
    return json_encode($body);
}

class ConnectionTest extends TestCase
{
    public static array $requests = [];
    public static array $responses = [];

    protected function setUp(): void
    {
        self::$requests = self::$responses = [];
        CronRadar::configure('ck_app_fixture');
    }

    protected function tearDown(): void
    {
        CronRadar::configure(null);
    }

    public function testConnectionOnlyAcceptsAValidRegistryAndNeverWrites(): void
    {
        self::$responses = [
            [200, ['applicationId' => 'one', 'monitors' => [], 'totalMonitors' => 0]],
            [200, ['applicationId' => 'one', 'monitors' => [], 'totalMonitors' => 2]],
            [401, []],
        ];
        self::assertTrue(CronRadar::checkConnection());
        self::assertFalse(CronRadar::checkConnection());
        self::assertFalse(CronRadar::checkConnection());
        foreach (self::$requests as $request) {
            self::assertSame('https://cron.life/api/v1/sync/status', $request->url);
            self::assertSame('GET', $request->options[CURLOPT_CUSTOMREQUEST]);
            self::assertSame(['Authorization: Basic '.base64_encode('ck_app_fixture:')], $request->options[CURLOPT_HTTPHEADER]);
        }
    }

    public function testHeartbeatConfirmsTheRightMonitorAndRejectsWarnings(): void
    {
        $ack = ['monitor' => 'good', 'status' => 'ok'];
        self::$responses = [[200, $ack], [200, $ack], [200, $ack + ['warning'=>'limited']], [401, $ack]];
        self::assertTrue(CronRadar::heartbeat('good'));
        self::assertFalse(CronRadar::heartbeat('other'));
        self::assertFalse(CronRadar::heartbeat('good'));
        self::assertFalse(CronRadar::heartbeat('good'));
        CronRadar::configure('');
        self::assertFalse(CronRadar::checkConnection());
        self::assertFalse(CronRadar::heartbeat('good'));
        self::assertCount(4, self::$requests);
    }

    public function testWrapperMatchesRunIdsPreservesExceptionsAndKeepsDetailsLocal(): void
    {
        $job = CronRadar::wrap('job', fn ($value) => $value * 2, '@daily');
        self::assertSame(4, $job(2));
        $original = new \RuntimeException('private details');
        try {
            CronRadar::wrap('job', fn () => throw $original)();
            self::fail('Expected job failure');
        } catch (\RuntimeException $error) {
            self::assertSame($original, $error);
        }
        $runs = [];
        $paths = [];
        foreach (self::$requests as $request) {
            self::assertStringNotContainsString('ck_app_', $request->url);
            self::assertStringNotContainsString('private', $request->url);
            self::assertSame('POST', $request->options[CURLOPT_CUSTOMREQUEST]);
            parse_str(parse_url($request->url, PHP_URL_QUERY), $query);
            $runs[] = $query['run_id'];
            $paths[] = basename(parse_url($request->url, PHP_URL_PATH));
        }
        self::assertSame(['start','complete','start','fail'], $paths);
        self::assertSame($runs[0], $runs[1]);
        self::assertSame($runs[2], $runs[3]);
        self::assertNotSame($runs[0], $runs[2]);
    }
}
