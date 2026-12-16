# CronRadar PHP SDK

The base SDK for monitoring scheduled jobs in PHP. Wrap a callable, send a heartbeat, or track full lifecycle — CronRadar tracks duration, alerts on missed schedules, and recovers from accidental monitor deletion.

For Laravel scheduler auto-discovery, install the `cronradar/laravel` extension on top of this base.

## Install

```bash
composer require cronradar/php
```

PHP 8.0+ supported.

## Setup

The SDK reads its API key from the `CRONRADAR_API_KEY` environment variable.

```bash
export CRONRADAR_API_KEY=ck_app_xxxxxxxxxxxxxxxxxxxx
```

A framework may load the variable from `.env`. Plain PHP reads the process environment directly.

```dotenv
CRONRADAR_API_KEY=ck_app_xxxxxxxxxxxxxxxxxxxx
```

Get the API key from the CronRadar dashboard at [app.cronradar.com](https://app.cronradar.com) under your application's settings. API keys have the form `ck_app_<random>`.

Create a separate CronRadar application and API key for production, staging, and development. Store the key in the deployment platform's secret manager; never commit it, print it, or reuse a production key outside production.

No initialization is required. Frameworks with cached settings can supply an application key once with `CronRadar::configure($key)`. Use `CronRadar::configure(null)` to return to the process environment. Keep each worker scoped to one application.

## Quickstart

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use CronRadar\CronRadar;

CronRadar::monitor('daily-backup', '0 2 * * *');
```

That's the minimal integration. CronRadar:

- Creates the `daily-backup` monitor on the first report (because `schedule` was provided)
- Records each later report
- Alerts you (email + any other configured channels) if the monitor doesn't ping within `0 2 * * *` plus its grace period
- Re-creates the monitor if you delete it from the dashboard, because every report carries the schedule

Pass the schedule on every report, not only the first.

Run it as a script beside `composer.json`. Inside a framework that already loads Composer's autoloader, leave out the `require` line.

## Manual lifecycle

For finer-grained tracking — duration measurement, explicit failure messages, hung-job detection — use the lifecycle endpoints.

### Wrapper (recommended)

```php
<?php
use CronRadar\CronRadar;

$backupJob = CronRadar::wrap('daily-backup', fn() => runBackup(), '0 2 * * *');
$result = $backupJob();
```

The wrapper:

- Creates a run ID and sends it with both the start and the terminal report, including when runs overlap
- Calls `completeJob` if it returns
- Reports a generic failure if it throws, keeping exception details local
- Re-throws the original exception so your error handlers run normally
- Auto-registers the monitor on first run if `schedule` is provided

### Manual call style

```php
<?php
use CronRadar\CronRadar;

CronRadar::startJob('daily-backup');
try {
    runBackup();
    CronRadar::completeJob('daily-backup');
} catch (\Throwable $e) {
    CronRadar::failJob('daily-backup', 'Backup failed');
    throw $e;   // always re-throw — monitoring observes, never alters behavior
}
```

## Reference

### Verify a connection

```php
if (!CronRadar::checkConnection()) {
    exit(1);
}
```

This read-only check validates the key and registry response without changing any monitors. Use `CronRadar::heartbeat('daily-backup', '0 2 * * *')` when you need a boolean indicating whether a specific completion was acknowledged without a warning. A heartbeat records a run. Use it only when the work completed.

### `CronRadar::monitor(string $monitorKey, ?string $schedule = null): void`

Records a successful execution.

```php
CronRadar::monitor('daily-backup');
CronRadar::monitor('daily-backup', '0 2 * * *');
```

| Parameter | Type | Required | Notes |
|---|---|---|---|
| `$monitorKey` | `string` | yes | Monitor key. Lowercase, kebab/snake/dot-case. At most 100 characters, counted in UTF-16 code units as the server counts them; a longer key skips the call and logs a warning with `error_log`. |
| `$schedule` | `?string` | optional | Standard 5-field cron expression. Pass it on every report so a missing or deleted monitor registers again. |

Network errors and non-success responses do not interrupt your job.

Set the late-run grace period in the dashboard. It defaults to 60 seconds.

### `CronRadar::startJob(string $key, ?string $schedule = null, ?string $runId = null): void`

Records that a job has begun executing.

```php
CronRadar::startJob('daily-backup');
```

Used in conjunction with `completeJob` or `failJob` to measure duration and detect hung jobs.

### `CronRadar::completeJob(string $key, ?string $runId = null): void`

Records successful completion.

```php
CronRadar::completeJob('daily-backup');
```

Pair with a prior `startJob($key)` to record duration in the dashboard.

### `CronRadar::failJob(string $key, ?string $message = null, ?string $runId = null): void`

Records explicit failure.

```php
CronRadar::failJob('daily-backup', 'Database connection refused');
```

| Parameter | Type | Required | Notes |
|---|---|---|---|
| `$key` | `string` | yes | Monitor key. |
| `$message` | `?string` | optional | Human-readable failure detail, shown in the dashboard. |

Triggers an immediate alert (no grace period). The message appears in the alert payload.

### `CronRadar::wrap(string $monitorKey, callable $fn, ?string $schedule = null): callable`

Wraps a callable with full lifecycle tracking. Returns a callable that, when invoked, calls `$fn` with start/complete/fail tracking.

```php
$wrapped = CronRadar::wrap('daily-backup', fn() => runBackup(), '0 2 * * *');
$result = $wrapped();
```

| Parameter | Type | Required | Notes |
|---|---|---|---|
| `$monitorKey` | `string` | yes | Monitor key. |
| `$fn` | `callable` | yes | The callable to instrument. |
| `$schedule` | `?string` | optional | Cron expression for self-healing registration. |

The wrapped callable returns whatever `$fn` returns. If `$fn` throws, the wrapper re-throws after recording the failure. Monitoring never swallows your exceptions.

### `CronRadar::syncMonitor(string $key, string $schedule, ?string $source = null, ?string $name = null): void`

Pre-registers a monitor without sending a ping. Used by the `cronradar/laravel` extension during application startup.

```php
CronRadar::syncMonitor('daily-backup', '0 2 * * *', 'laravel', 'Daily Backup');
```

| Parameter | Type | Required | Notes |
|---|---|---|---|
| `$key` | `string` | yes | Monitor key. |
| `$schedule` | `string` | yes | Cron expression. |
| `$source` | `?string` | optional | Identifier for the framework or origin. |
| `$name` | `?string` | optional | Human-readable display name. |

Used internally by extensions; rarely needed in application code.

## Configuration

| Environment variable | Required | Default | Purpose |
|---|---|---|---|
| `CRONRADAR_API_KEY` | yes | — | API key from the CronRadar dashboard. Format `ck_app_xxxxx`. |

The base URL (`https://cron.life`), HTTP timeout (5 seconds), and default grace period (60 seconds) are constants in `src/Constants.php`. To customize them, fork the SDK or open an issue for a configurable hook.

## Error handling

The SDK uses Basic authentication for check-ins and keeps the key out of request URLs. Network errors leave the job running. Missing credentials skip reporting and can produce a diagnostic in `error_log`. A wrapped callable receives its original arguments, returns its original value and rethrows its original exception on failure.

For retries or overlapping runs, pass the same optional `runId` to `startJob` and `completeJob` or `failJob` for one run. The wrapper generates this ID automatically.

## Troubleshooting

### The connection check failed

Your `CRONRADAR_API_KEY` is wrong or missing. Verify:

```bash
test -n "$CRONRADAR_API_KEY" && echo "CronRadar key is set" || echo "CronRadar key is missing"
```

The key must match the one shown on **app.cronradar.com → your application → Settings → API Keys**. Keys are not retrievable after creation — if you lost it, create a new one and rotate.

### `404 Monitor Not Found`

You called `monitor($key)` without a `$schedule` for a key CronRadar doesn't have: a new key, or a monitor deleted from the dashboard. Pass `$schedule` on every report so CronRadar registers the monitor whenever it is missing:

```php
CronRadar::monitor('daily-backup', '0 2 * * *');
```

### My cron expression is rejected

CronRadar uses the standard 5-field POSIX cron format: `minute hour day-of-month month day-of-week`. Six-field expressions (with seconds) and Quartz-style 7-field expressions are not accepted. Common pitfalls:

| Wrong | Right |
|---|---|
| `0 0 2 * * *` (6 fields) | `0 2 * * *` |
| `0 2 ? * MON-FRI` (Quartz `?`) | `0 2 * * 1-5` |

### The job runs but I never see a ping in the dashboard

Three things to check, in order:

1. **API key** — use the connection check above.
2. **Network** — outbound HTTPS to `https://cron.life` may be blocked by firewall.
3. **Process termination** — short-lived CLI scripts using fire-and-forget transports may exit before the HTTP request completes. The default transport is synchronous so this is uncommon.

### I want to see what the SDK is doing in development

Run a read-only check beside your Composer installation.

```bash
php -r 'require "vendor/autoload.php"; exit(CronRadar\CronRadar::checkConnection() ? 0 : 1);'
```

Leave `CRONRADAR_API_KEY` unset in tests to skip reporting.

## Verification

Run the wrapped job once and confirm the intended CronRadar application shows the monitor plus a terminal `success` or `failed` result.

Check authentication and outbound HTTPS without printing the key:

```bash
printf 'user = "%s:"\n' "$CRONRADAR_API_KEY" | curl --fail-with-body --silent --show-error --max-time 5 -K - "https://cron.life/api/v1/sync/status"
```

After a real run is visible, use the guided reliability drill to verify notification delivery without changing the production job.

## Migration

To replace a completion-only `CronRadar::monitor()` call, keep the same key and schedule, invoke the job through `CronRadar::wrap()`, verify one successful and one controlled failed run, then remove the old heartbeat. The wrapper records failure and rethrows the original user exception.

For Laravel scheduler jobs, use `->monitorAs('existing-key')` until the discovered key matches the existing history; remove the manual wrapper only after a terminal framework run is visible.

## Links

- **Documentation:** [docs.cronradar.com/integrations/php](https://docs.cronradar.com/integrations/php)
- **Monitoring overview:** [cronradar.com/php](https://cronradar.com/php)
- **Agent-friendly index:** [docs.cronradar.com/llms.txt](https://docs.cronradar.com/llms.txt)
- **OpenAPI spec:** [docs.cronradar.com/openapi.json](https://docs.cronradar.com/openapi.json)
- **Packagist:** [packagist.org/packages/cronradar/php](https://packagist.org/packages/cronradar/php)
- **GitHub:** [github.com/cronradar/cronradar-php](https://github.com/cronradar/cronradar-php)
- **Laravel extension:** [packagist.org/packages/cronradar/laravel](https://packagist.org/packages/cronradar/laravel)
- **Support:** support@cronradar.com

## License

© 2026 [CronRadar](https://cronradar.com) · MIT — see [LICENSE](./LICENSE).
