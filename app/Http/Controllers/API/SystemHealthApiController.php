<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Settings → System Health: what the server is and whether the pieces the store relies
 * on are working. Read-only; nothing here changes the server.
 *
 * Every check answers { key, label, value, status: ok|warning|error, hint }. The hint says
 * what to do when the status is not ok, in plain words.
 */
class SystemHealthApiController extends Controller
{
    private const EXTENSIONS = [
        'bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'gd', 'json', 'mbstring',
        'openssl', 'pdo_mysql', 'tokenizer', 'xml', 'zip',
    ];
    private const OPTIONAL_EXTENSIONS = ['intl', 'exif', 'imagick', 'redis'];

    public function index()
    {
        $sections = [
            ['key' => 'application', 'title' => __('health_application'), 'checks' => $this->application()],
            ['key' => 'background', 'title' => __('health_background_tasks'), 'checks' => $this->background()],
            ['key' => 'services', 'title' => __('health_services'), 'checks' => $this->services()],
            ['key' => 'server', 'title' => __('health_server'), 'checks' => $this->server()],
            ['key' => 'php', 'title' => __('health_php_extensions'), 'checks' => $this->extensions()],
            ['key' => 'storage', 'title' => __('health_storage'), 'checks' => $this->storage()],
            ['key' => 'database', 'title' => __('health_database'), 'checks' => $this->database()],
        ];

        $summary = ['ok' => 0, 'warning' => 0, 'error' => 0];
        foreach ($sections as $s) {
            foreach ($s['checks'] as $c) {
                $summary[$c['status']]++;
            }
        }

        return response()->json([
            'status'     => 1,
            'message'    => 'ok',
            'data'       => $sections,
            'summary'    => $summary,
            'checked_at' => now()->toIso8601String(),
        ]);
    }

    /* ------------------------------------------------------------------ sections */

    private function application(): array
    {
        $env = (string) config('app.env');
        $debug = (bool) config('app.debug');
        $url = (string) config('app.url');
        $https = str_starts_with($url, 'https://') || request()->isSecure();
        $isLocal = in_array($env, ['local', 'testing'], true);

        return [
            $this->check('environment', __('environment'), $env, $env === 'production' || $isLocal ? 'ok' : 'warning',
                __('health_hint_environment')),
            $this->check('debug', __('debug_mode'), $debug ? __('on') : __('off'),
                $debug && !$isLocal ? 'error' : 'ok', __('health_hint_debug')),
            $this->check('https', __('https'), $https ? __('yes') : __('no'),
                $https || $isLocal ? 'ok' : 'error', __('health_hint_https')),
            $this->check('app_url', __('app_url'), $url ?: '—',
                $url && rtrim($url, '/') === rtrim(request()->getSchemeAndHttpHost(), '/') ? 'ok' : 'warning',
                __('health_hint_app_url')),
            $this->check('laravel', __('laravel_version'), app()->version(), 'ok'),
            $this->check('timezone', __('timezone'), (string) config('app.timezone'), 'ok'),
            $this->check('cache_driver', __('cache_driver'), (string) config('cache.default'), 'ok'),
            $this->check('session_driver', __('session_driver'), (string) config('session.driver'), 'ok'),
        ];
    }

    private function background(): array
    {
        $checks = [];

        // The scheduler writes a heartbeat every minute (routes/console.php).
        $beat = Cache::get('cron_last_heartbeat');
        $age = $beat ? Carbon::parse($beat)->diffInSeconds(now()) : null;
        $checks[] = $this->check('cron', __('cron_scheduler'),
            $beat ? __('last_run_ago', ['time' => Carbon::parse($beat)->diffForHumans()]) : __('never_run'),
            $age !== null && $age < 150 ? 'ok' : 'error', __('health_hint_cron'));

        $driver = (string) config('queue.default');
        if ($driver === 'sync') {
            $checks[] = $this->check('queue', __('queue_driver'), 'sync', 'warning', __('health_hint_queue_sync'));
        } elseif ($driver === 'database') {
            $pending = (int) DB::table('jobs')->count();
            $oldest = DB::table('jobs')->min('created_at');
            $stuck = $oldest && (now()->getTimestamp() - (int) $oldest) > 300;
            $checks[] = $this->check('queue', __('queue_worker'),
                $pending ? __('jobs_waiting', ['count' => $pending]) : __('queue_empty'),
                $stuck ? 'error' : 'ok', __('health_hint_queue_stuck'));
        } else {
            $checks[] = $this->check('queue', __('queue_driver'), $driver, 'ok');
        }

        $failed = DB::getSchemaBuilder()->hasTable('failed_jobs') ? (int) DB::table('failed_jobs')->count() : 0;
        $checks[] = $this->check('failed_jobs', __('failed_jobs'), (string) $failed,
            $failed > 0 ? 'warning' : 'ok', __('health_hint_failed_jobs'));

        return $checks;
    }

    private function services(): array
    {
        $smtp = Setting::get_value('smtp_host') && Setting::get_value('smtp_from_mail');
        $sms = (string) Setting::get_value('sms_gateway');
        $firebase = is_file(base_path('config/firebase.json'));
        $map = Setting::get_value('map_provider') === 'osm' || (bool) Setting::get_value('google_map_api_key');
        $broadcast = (string) config('broadcasting.default');

        return [
            $this->check('mail', __('email_smtp'), $smtp ? __('configured') : __('not_configured'),
                $smtp ? 'ok' : 'warning', __('health_hint_mail')),
            $this->check('sms', __('sms_gateway'), $sms && $sms !== 'none' ? ucfirst($sms) : __('not_configured'),
                $sms && $sms !== 'none' ? 'ok' : 'warning', __('health_hint_sms')),
            $this->check('firebase', __('firebase_push'), $firebase ? __('configured') : __('not_configured'),
                $firebase ? 'ok' : 'warning', __('health_hint_firebase')),
            $this->check('maps', __('maps'), $map ? __('configured') : __('not_configured'),
                $map ? 'ok' : 'warning', __('health_hint_maps')),
            $this->check('broadcast', __('realtime_chat'), $broadcast ?: '—',
                in_array($broadcast, ['log', 'null', ''], true) ? 'warning' : 'ok', __('health_hint_broadcast')),
        ];
    }

    private function server(): array
    {
        $memory = (string) ini_get('memory_limit');
        $memBytes = $this->toBytes($memory);
        $upload = (string) ini_get('upload_max_filesize');
        $post = (string) ini_get('post_max_size');
        $maxTime = (int) ini_get('max_execution_time');
        $phpOk = version_compare(PHP_VERSION, '8.3.0', '>=');

        return [
            $this->check('php', __('php_version'), PHP_VERSION, $phpOk ? 'ok' : 'error', __('health_hint_php')),
            $this->check('server_software', __('web_server'), (string) ($_SERVER['SERVER_SOFTWARE'] ?? php_sapi_name()), 'ok'),
            $this->check('os', __('operating_system'), PHP_OS_FAMILY . ' ' . php_uname('r'), 'ok'),
            $this->check('memory_limit', __('memory_limit'), $memory,
                $memBytes === -1 || $memBytes >= 256 * 1048576 ? 'ok' : 'warning', __('health_hint_memory')),
            $this->check('max_execution_time', __('max_execution_time'), $maxTime === 0 ? __('unlimited') : $maxTime . 's',
                $maxTime === 0 || $maxTime >= 60 ? 'ok' : 'warning', __('health_hint_exec_time')),
            $this->check('upload_max_filesize', __('max_upload_size'), $upload,
                $this->toBytes($upload) >= 8 * 1048576 ? 'ok' : 'warning', __('health_hint_upload')),
            $this->check('post_max_size', __('max_post_size'), $post,
                $this->toBytes($post) >= $this->toBytes($upload) ? 'ok' : 'warning', __('health_hint_post_size')),
            $this->check('opcache', __('opcache'), function_exists('opcache_get_status') && @opcache_get_status(false) ? __('on') : __('off'),
                function_exists('opcache_get_status') && @opcache_get_status(false) ? 'ok' : 'warning', __('health_hint_opcache')),
        ];
    }

    private function extensions(): array
    {
        $checks = [];
        foreach (self::EXTENSIONS as $ext) {
            $on = extension_loaded($ext);
            $checks[] = $this->check('ext_' . $ext, $ext, $on ? __('installed') : __('missing'),
                $on ? 'ok' : 'error', __('health_hint_extension'));
        }
        foreach (self::OPTIONAL_EXTENSIONS as $ext) {
            $on = extension_loaded($ext);
            $checks[] = $this->check('ext_' . $ext, $ext . ' (' . __('optional') . ')', $on ? __('installed') : __('not_installed'), 'ok');
        }

        return $checks;
    }

    private function storage(): array
    {
        $checks = [];
        foreach ([
            'storage' => storage_path(),
            'storage/logs' => storage_path('logs'),
            'storage/app/public' => storage_path('app/public'),
            'storage/app/private' => storage_path('app/private'),
            'bootstrap/cache' => base_path('bootstrap/cache'),
        ] as $label => $dir) {
            $ok = is_dir($dir) && is_writable($dir);
            $checks[] = $this->check('writable_' . md5($label), $label, $ok ? __('writable') : __('not_writable'),
                $ok ? 'ok' : 'error', __('health_hint_writable'));
        }

        $link = public_path('storage');
        $linked = is_link($link) || is_dir($link);
        $checks[] = $this->check('storage_link', __('storage_link'), $linked ? __('yes') : __('no'),
            $linked ? 'ok' : 'error', __('health_hint_storage_link'));

        $free = @disk_free_space(storage_path());
        $total = @disk_total_space(storage_path());
        if ($free !== false && $total) {
            $pct = $free / $total * 100;
            $checks[] = $this->check('disk', __('free_disk_space'),
                $this->size($free) . ' / ' . $this->size($total) . ' (' . round($pct) . '%)',
                $pct < 5 ? 'error' : ($pct < 15 ? 'warning' : 'ok'), __('health_hint_disk'));
        }

        $checks[] = $this->check('logs_size', __('log_files_size'), $this->size($this->dirSize(storage_path('logs'))), 'ok');
        $uploads = $this->dirSize(storage_path('app/public'));
        $checks[] = $this->check('uploads_size', __('uploads_size'), $uploads === null ? __('too_large_to_count') : $this->size($uploads), 'ok');
        $backups = $this->dirSize(storage_path('app/private/backups'));
        $checks[] = $this->check('backups_size', __('database_backups_size'), $this->size((int) $backups), 'ok');

        return $checks;
    }

    private function database(): array
    {
        $checks = [];
        try {
            $conn = DB::connection();
            $conn->getPdo();
            $version = (string) ($conn->selectOne('SELECT VERSION() AS v')->v ?? '');
            $checks[] = $this->check('db_connection', __('connection'), __('connected'), 'ok');
            $checks[] = $this->check('db_version', __('database_version'), $version ?: $conn->getDriverName(), 'ok');

            if (in_array($conn->getDriverName(), ['mysql', 'mariadb'], true)) {
                $row = $conn->selectOne('SELECT SUM(data_length + index_length) AS s, COUNT(*) AS t FROM information_schema.tables WHERE table_schema = ?', [$conn->getDatabaseName()]);
                $checks[] = $this->check('db_size', __('database_size'), $this->size((int) ($row->s ?? 0)) . ' · ' . (int) ($row->t ?? 0) . ' ' . __('tables'), 'ok');
            }

            $migrator = app('migrator');
            $files = $migrator->getMigrationFiles($migrator->paths() ? array_merge([database_path('migrations')], $migrator->paths()) : [database_path('migrations')]);
            $ran = $migrator->getRepository()->getRan();
            $pending = count(array_diff(array_keys($files), $ran));
            $checks[] = $this->check('migrations', __('pending_migrations'), (string) $pending,
                $pending > 0 ? 'error' : 'ok', __('health_hint_migrations'));
        } catch (\Throwable $e) {
            $checks[] = $this->check('db_connection', __('connection'), __('not_connected'), 'error', __('health_hint_database'));
        }

        return $checks;
    }

    /* ------------------------------------------------------------------ helpers */

    private function check(string $key, string $label, string $value, string $status, string $hint = ''): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'status' => $status, 'hint' => $status === 'ok' ? '' : $hint];
    }

    private function toBytes(string $v): int
    {
        $v = trim($v);
        if ($v === '-1') {
            return -1;
        }
        $n = (float) $v;
        return (int) match (strtolower(substr($v, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }

    private function size($bytes): string
    {
        $b = (float) $bytes;
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $u) {
            if ($b < 1024 || $u === 'TB') {
                return ($u === 'B' ? (int) $b : round($b, 1)) . ' ' . $u;
            }
            $b /= 1024;
        }

        return '';
    }

    /** Total size of a folder, or null when counting would take too long (over 3 seconds). */
    private function dirSize(string $dir): ?int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $total = 0;
        $start = microtime(true);
        try {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile()) {
                    $total += $file->getSize();
                }
                if (microtime(true) - $start > 3) {
                    return null;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }

        return $total;
    }
}
