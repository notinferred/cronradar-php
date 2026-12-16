<?php

namespace CronRadar;

/**
 * Dead-simple cron job monitoring with auto-registration support.
 * Primary function: monitor() for execution confirmation. Advanced: sync() for pre-registration.
 */
class CronRadar
{
    private static ?string $configuredKey = null;

    /** Frameworks with cached configuration can supply the key once at boot. */
    public static function configure(?string $apiKey): void
    {
        self::$configuredKey = $apiKey;
    }

    private static function apiKey(): string
    {
        return self::$configuredKey ?? (getenv(Constants::API_KEY_ENV_VAR) ?: '');
    }

    /** Verify a reporting key without sending a heartbeat or changing any job. */
    public static function checkConnection(): bool
    {
        try {
            $key = self::apiKey();
            if ($key === '') return false;
            $response = static::get('/api/v1/sync/status', $key);
            if (($response['status'] ?? 0) !== 200) return false;
            $data = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
            return is_string($data['applicationId'] ?? null) && $data['applicationId'] !== ''
                && is_array($data['monitors'] ?? null)
                && count($data['monitors']) === ($data['totalMonitors'] ?? null);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Report completion. A missing monitor can be registered from its schedule. */
    public static function monitor(string $monitorKey, ?string $schedule = null): void
    {
        self::heartbeat($monitorKey, $schedule);
    }

    /** A check-in is confirmed only when the service acknowledges this monitor. */
    public static function heartbeat(string $monitorKey, ?string $schedule = null): bool
    {
        try {
            if (!Constants::isValidMonitorKey($monitorKey)) return false;
            $apiKey = self::apiKey();
            if ($apiKey === '') {
                error_log('[CronRadar] Set CRONRADAR_API_KEY before reporting.');
                return false;
            }
            $path = '/api/v1/ping/' . rawurlencode($monitorKey);
            $response = static::get($path, $apiKey);
            if (($response['status'] ?? 0) === 404 && !empty($schedule)) {
                self::syncMonitor($monitorKey, $schedule, self::detectSource());
                $response = static::get($path, $apiKey);
            }
            if (($response['status'] ?? 0) !== 200) return false;
            $body = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
            return ($body['status'] ?? null) === 'ok' && ($body['monitor'] ?? null) === $monitorKey
                && empty($body['warning']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Signal that a job has started executing.
     * Used for lifecycle tracking to detect hung jobs and measure execution duration.
     *
     * @param string $monitorKey The monitor key identifying your job
     * @param string|null $schedule Optional cron schedule for auto-registration
     * @return void
     */
    public static function startJob(string $monitorKey, ?string $schedule = null, ?string $runId = null): void
    {
        try {
            if (!Constants::isValidMonitorKey($monitorKey)) {
                return;
            }

            $apiKey = self::apiKey();
            if (empty($apiKey)) return;

            self::sendLifecyclePing($monitorKey, 'start', $apiKey, $schedule, null, $runId);
        } catch (\Throwable $e) {
            error_log("[CronRadar] Error during startJob: {$e->getMessage()}");
        }
    }

    /**
     * Signal that a job has completed successfully.
     * Used for lifecycle tracking to record completion time and calculate duration.
     *
     * @param string $monitorKey The monitor key identifying your job
     * @return void
     */
    public static function completeJob(string $monitorKey, ?string $runId = null): void
    {
        try {
            if (!Constants::isValidMonitorKey($monitorKey)) {
                return;
            }

            $apiKey = self::apiKey();
            if (empty($apiKey)) return;

            self::sendLifecyclePing($monitorKey, 'complete', $apiKey, null, null, $runId);
        } catch (\Throwable $e) {
            error_log("[CronRadar] Error during completeJob: {$e->getMessage()}");
        }
    }

    /**
     * Signal that a job has failed.
     * Triggers immediate alerts without waiting for grace period.
     *
     * @param string $monitorKey The monitor key identifying your job
     * @param string|null $message Optional failure message for debugging
     * @return void
     */
    public static function failJob(string $monitorKey, ?string $message = null, ?string $runId = null): void
    {
        try {
            if (!Constants::isValidMonitorKey($monitorKey)) {
                return;
            }

            $apiKey = self::apiKey();
            if (empty($apiKey)) return;

            self::sendLifecyclePing($monitorKey, 'fail', $apiKey, null, $message, $runId);
        } catch (\Throwable $e) {
            error_log("[CronRadar] Error during failJob: {$e->getMessage()}");
        }
    }

    /**
     * Wrap a callable with automatic lifecycle monitoring.
     * Handles start/complete/fail signals automatically.
     *
     * Example:
     *   $backupJob = CronRadar::wrap('backup-job', fn() => runBackup());
     *   $backupJob();
     *
     * @param string $monitorKey The monitor key identifying your job
     * @param callable $func The function to wrap
     * @param string|null $schedule Optional cron schedule for auto-registration
     * @return callable Wrapped function
     */
    public static function wrap(string $monitorKey, callable $func, ?string $schedule = null): callable
    {
        return function(...$args) use ($monitorKey, $func, $schedule) {
            try {
                $runId = bin2hex(random_bytes(16));
            } catch (\Throwable $e) {
                $runId = null;
            }
            self::startJob($monitorKey, $schedule, $runId);
            try {
                $result = $func(...$args);
                self::completeJob($monitorKey, $runId);
                return $result;
            } catch (\Throwable $e) {
                self::failJob($monitorKey, 'Job threw an exception', $runId);
                throw $e; // Re-throw to preserve original behavior
            }
        };
    }

    /**
     * Pre-register a monitor with CronRadar, setting up expectations for when it should run.
     * Used internally by extensions to sync discovered jobs. Advanced usage only.
     *
     * @param string $monitorKey The unique identifier for this monitor
     * @param string $schedule Cron expression defining when the job runs
     * @param string|null $source Source framework (e.g., "hangfire", "laravel"). Auto-detected if null.
     * @param string|null $name Human-readable name. Generated from key if null.
     * @return void
     */
    public static function syncMonitor(
        string $monitorKey,
        string $schedule,
        ?string $source = null,
        ?string $name = null
    ): void {
        try {
            if (!Constants::isValidMonitorKey($monitorKey)) {
                return;
            }

            $apiKey = self::apiKey();
            if (empty($apiKey)) {
                error_log("[CronRadar] Warning: CRONRADAR_API_KEY environment variable not set. Monitor '{$monitorKey}' will not be synced.");
                return;
            }

            $source = $source ?? self::detectSource();
            $name = $name ?? self::generateReadableName($monitorKey);

            $syncRequest = [
                'source' => $source,
                'monitors' => [
                    [
                        'key' => $monitorKey,
                        'name' => $name,
                        'schedule' => $schedule,
                        'gracePeriod' => Constants::DEFAULT_GRACE_PERIOD_SECONDS
                    ]
                ]
            ];

            $url = Constants::BASE_URL . '/api/v1/sync';

            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($syncRequest));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Content-Type: application/json',
                'Authorization: Basic ' . base64_encode($apiKey . ':')
            ]);
            curl_setopt($ch, CURLOPT_TIMEOUT, Constants::DEFAULT_TIMEOUT_SECONDS);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($httpCode >= 200 && $httpCode < 300) {
                error_log("[CronRadar] Monitor '{$monitorKey}' synced successfully.");
            } else {
                error_log("[CronRadar] Failed to sync monitor '{$monitorKey}': HTTP {$httpCode}");
            }
        } catch (\Throwable $e) {
            error_log("[CronRadar] Error syncing monitor '{$monitorKey}': {$e->getMessage()}");
            // Never throw - protect user's job execution
        }
    }

    /**
     * Reconcile the complete set of monitors for a source.
     * Extensions call this on boot and periodically to declare every discovered job
     * (the authoritative set), so dead-man coverage exists before a job ever runs.
     * A set with a missing or invalid key or schedule is not sent, because CronRadar
     * would pause the monitors of the jobs left out. A set of more than 1,000 monitors
     * is sent as one reconcile in parts, which CronRadar applies once every part arrives.
     *
     * @param array $monitors List of ['key' => ..., 'schedule' => ..., 'name' => ?, 'gracePeriod' => ?]
     * @param string|null $source Source framework (e.g., "laravel"). Auto-detected if null.
     * @param string|null $version Extension version reported to the server.
     * @return bool True only when CronRadar accepted every request of the sync; never throws.
     */
    public static function syncMonitors(
        array $monitors,
        ?string $source = null,
        ?string $version = null
    ): bool {
        try {
            $payloadMonitors = [];
            $rejected = 0;
            foreach ($monitors as $m) {
                $key = is_array($m) ? ($m['key'] ?? null) : null;
                $schedule = is_array($m) ? ($m['schedule'] ?? null) : null;
                if (!is_string($key) || !is_string($schedule) || trim($schedule) === ''
                    || !Constants::isValidMonitorKey($key)) {
                    $rejected++;
                    continue;
                }
                $payloadMonitors[] = [
                    'key' => $key,
                    'name' => $m['name'] ?? self::generateReadableName($key),
                    'schedule' => $schedule,
                    'gracePeriod' => $m['gracePeriod'] ?? Constants::DEFAULT_GRACE_PERIOD_SECONDS,
                ];
            }

            if ($rejected > 0) {
                error_log("[CronRadar] Reconciliation skipped: {$rejected} discovered monitor(s) had a missing or invalid key or schedule. Fix them; no existing monitors were changed.");
                return false;
            }

            $count = count($payloadMonitors);
            $apiKey = self::apiKey();
            if (empty($apiKey)) {
                error_log("[CronRadar] Warning: CRONRADAR_API_KEY environment variable not set. {$count} monitor(s) will not be synced.");
                return false;
            }

            $source = $source ?? self::detectSource();

            $chunks = array_chunk($payloadMonitors, Constants::MAX_SYNC_MONITORS) ?: [[]];
            $parts = count($chunks);
            if ($parts > Constants::MAX_SYNC_PARTS) {
                $limit = Constants::MAX_SYNC_PARTS * Constants::MAX_SYNC_MONITORS;
                error_log("[CronRadar] Reconciliation skipped: {$count} monitors exceed the {$limit} one reconcile can carry. No existing monitors were changed.");
                return false;
            }

            // CronRadar pauses removed jobs only once every part of a sync has arrived, so a
            // part that fails here leaves every monitor as it was until the next sync.
            $syncId = $parts > 1 ? bin2hex(random_bytes(16)) : null;
            $waited = 0;
            foreach ($chunks as $index => $chunk) {
                $syncRequest = [
                    'source' => $source,
                    'version' => $version ?? '0.1.4',
                    'mode' => 'reconcile',
                    'monitors' => $chunk,
                ];
                if ($syncId !== null) {
                    // A server without multi-part support upserts this mode instead of reading
                    // the part as the whole registry.
                    $syncRequest['mode'] = 'reconcile-part';
                    $syncRequest['syncId'] = $syncId;
                    $syncRequest['part'] = $index + 1;
                    $syncRequest['parts'] = $parts;
                }

                while (true) {
                    [$httpCode, $retryAfter] = static::postSync($syncRequest, $apiKey);
                    $mayWait = $syncId !== null && $httpCode === 429 && $retryAfter !== null && $retryAfter > 0
                        && $waited + $retryAfter <= Constants::MAX_SYNC_RETRY_WAIT_SECONDS;
                    if (!$mayWait) {
                        break;
                    }
                    error_log('[CronRadar] Rate limited on part ' . ($index + 1) . " of {$parts}; retrying in {$retryAfter} s.");
                    $waited += $retryAfter;
                    static::wait($retryAfter);
                }
                if ($httpCode < 200 || $httpCode >= 300) {
                    $where = $syncId !== null ? ' on part ' . ($index + 1) . " of {$parts}; no monitors were paused" : '';
                    error_log("[CronRadar] Failed to reconcile monitors for source '{$source}': HTTP {$httpCode}{$where}.");
                    return false;
                }
            }

            error_log("[CronRadar] Reconciled {$count} monitor(s) for source '{$source}'.");
            return true;
        } catch (\Throwable $e) {
            error_log("[CronRadar] Error reconciling monitors: {$e->getMessage()}");
            // Never throw - protect user's application
            return false;
        }
    }

    /**
     * Post one sync request. Tests override it to record requests instead of sending them.
     *
     * @return array{0: int, 1: int|null} The HTTP status, or 0 when no response arrived, and
     *     the Retry-After delay in seconds when the response gave one.
     */
    protected static function postSync(array $syncRequest, string $apiKey): array
    {
        $retryAfter = null;
        $ch = curl_init(Constants::BASE_URL . '/api/v1/sync');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($syncRequest));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Authorization: Basic ' . base64_encode($apiKey . ':')
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, Constants::DEFAULT_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, string $header) use (&$retryAfter): int {
            if (preg_match('/^Retry-After:\s*(\d+)\s*$/i', $header, $match)) {
                $retryAfter = (int) $match[1];
            }
            return strlen($header);
        });
        curl_exec($ch);
        return [(int) curl_getinfo($ch, CURLINFO_HTTP_CODE), $retryAfter];
    }

    /** Wait between rate-limited sync requests. Tests override it to record the delay instead. */
    protected static function wait(int $seconds): void
    {
        sleep($seconds);
    }

    /** Read a fixed API route, keeping authorization out of request URLs. */
    protected static function get(string $path, string $apiKey): ?array
    {
        try {
            $url = Constants::BASE_URL . $path;
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Basic ' . base64_encode($apiKey . ':')]);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'GET');
            curl_setopt($ch, CURLOPT_TIMEOUT, Constants::DEFAULT_TIMEOUT_SECONDS);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            return ['status' => $httpCode, 'body' => $response];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Send lifecycle ping (start/complete/fail) internally
     *
     * @param string $monitorKey
     * @param string $endpoint
     * @param string $apiKey
     * @param string|null $schedule
     * @param string|null $message
     * @return void
     */
    private static function sendLifecyclePing(
        string $monitorKey,
        string $endpoint,
        string $apiKey,
        ?string $schedule = null,
        ?string $message = null,
        ?string $runId = null
    ): void {
        try {
            $url = Constants::BASE_URL . '/api/v1/ping/' . rawurlencode($monitorKey) . '/' . $endpoint;

            // Add query parameters
            $params = [];
            if ($runId !== null && $runId !== '') {
                $params[] = 'run_id=' . rawurlencode($runId);
            }
            if (!empty($schedule)) {
                $params[] = 'schedule=' . urlencode($schedule);
            }
            if (!empty($message)) {
                $params[] = 'message=' . urlencode($message);
            }

            if (!empty($params)) {
                $url .= '?' . implode('&', $params);
            }

            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Authorization: Basic ' . base64_encode($apiKey . ':')]);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
            curl_setopt($ch, CURLOPT_TIMEOUT, Constants::DEFAULT_TIMEOUT_SECONDS);

            curl_exec($ch);
        } catch (\Throwable $e) {
            // Silently fail to protect job execution
        }
    }

    /**
     * Detect the calling source/framework based on stack trace and loaded classes.
     *
     * @return string
     */
    private static function detectSource(): string
    {
        try {
            // Check for Laravel
            if (function_exists('app') && class_exists('Illuminate\Foundation\Application')) {
                return 'laravel';
            }

            // Check for Symfony
            if (class_exists('Symfony\Component\HttpKernel\Kernel')) {
                return 'symfony';
            }

            // Check for CodeIgniter
            if (defined('BASEPATH') || class_exists('CodeIgniter\CodeIgniter')) {
                return 'codeigniter';
            }

            // Check stack trace
            $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
            foreach ($backtrace as $frame) {
                if (isset($frame['class'])) {
                    $class = strtolower($frame['class']);
                    if (strpos($class, 'illuminate') !== false) return 'laravel-direct';
                    if (strpos($class, 'symfony') !== false) return 'symfony-direct';
                }
            }
        } catch (\Throwable $e) {
            // If detection fails, fall back to manual
        }

        return 'manual';
    }

    /**
     * Generate a human-readable name from a monitor key.
     * Converts kebab-case to Title Case.
     *
     * @param string $monitorKey
     * @return string
     */
    private static function generateReadableName(string $monitorKey): string
    {
        if (empty($monitorKey)) {
            return $monitorKey;
        }

        // Handle kebab-case: "check-overdue-pings" -> "Check Overdue Pings"
        if (strpos($monitorKey, '-') !== false) {
            return implode(' ', array_map('ucfirst', explode('-', strtolower($monitorKey))));
        }

        // Handle snake_case: "check_overdue_pings" -> "Check Overdue Pings"
        if (strpos($monitorKey, '_') !== false) {
            return implode(' ', array_map('ucfirst', explode('_', strtolower($monitorKey))));
        }

        // Handle PascalCase: "CheckOverduePings" -> "Check Overdue Pings"
        if (ctype_upper($monitorKey[0])) {
            return preg_replace('/(?<!^)([A-Z])/', ' $1', $monitorKey);
        }

        // Default: just capitalize first letter
        return ucfirst($monitorKey);
    }

}
