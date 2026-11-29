<?php

namespace App\Http\Controllers\API;

use App\Helpers\CommonHelper;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The application's own log files (storage/logs/*.log), read in the admin panel.
 *
 * Only files directly in storage/logs with a plain ".log" name can be opened. Passwords,
 * keys and tokens in a line are masked before it leaves the server, in the viewer and in
 * a download alike. A file is read from its end, up to READ_BYTES, so a large log opens
 * quickly and shows its newest entries; the rest is in the download.
 */
class SystemLogApiController extends Controller
{
    private const READ_BYTES = 4 * 1024 * 1024;
    private const MAX_ENTRIES = 20000;
    private const MESSAGE_CHARS = 600;
    private const DETAIL_CHARS = 40000;

    /** Laravel's line: "[2026-11-14 09:50:11] production.ERROR: message {context}" */
    private const HEADER = '/^\[(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:[+-]\d{2}:?\d{2}|Z)?)\]\s+([\w.-]+)\.(\w+):\s?(.*)$/';

    private const LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

    public function files()
    {
        $files = [];
        foreach (glob($this->dir() . DIRECTORY_SEPARATOR . '*.log') ?: [] as $path) {
            if (!is_file($path) || !$this->validName(basename($path))) {
                continue;
            }
            $files[] = $this->describe($path);
        }
        // Newest first: the file being written today is the one to look at.
        usort($files, fn ($a, $b) => strcmp($b['modified_at'], $a['modified_at']));

        return CommonHelper::responseWithData($files, count($files));
    }

    public function entries(Request $request)
    {
        $path = $this->resolve((string) $request->input('file'));
        if (!$path) {
            return CommonHelper::responseError(__('log_file_not_found'));
        }

        $size = filesize($path) ?: 0;
        [$text, $truncated] = $this->readTail($path, $size);
        $entries = $this->parse($text);

        // Counts per level for the filter chips, before the level filter itself applies.
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $entries = array_values(array_filter($entries, fn ($e) =>
                str_contains(mb_strtolower($e['message']), $needle) || str_contains(mb_strtolower($e['details']), $needle)));
        }
        $counts = array_fill_keys(self::LEVELS, 0);
        foreach ($entries as $e) {
            $counts[$e['level']] = ($counts[$e['level']] ?? 0) + 1;
        }

        $level = strtolower((string) $request->input('level', ''));
        if ($level !== '' && $level !== 'all') {
            $entries = array_values(array_filter($entries, fn ($e) => $e['level'] === $level));
        }

        $total = count($entries);
        $limit = (int) $request->input('limit', 25);
        $limit = $limit > 0 ? min($limit, 200) : 25;
        $offset = max(0, (int) $request->input('offset', 0));

        return response()->json([
            'status'    => 1,
            'message'   => 'ok',
            'total'     => $total,
            'data'      => array_slice($entries, $offset, $limit),
            'counts'    => array_filter($counts, fn ($n) => $n > 0),
            'file'      => basename($path),
            'size'      => $size,
            'truncated' => $truncated,
        ]);
    }

    /** The whole file, masked the same way as the viewer. */
    public function download(Request $request)
    {
        $path = $this->resolve((string) $request->input('file'));
        if (!$path) {
            return CommonHelper::responseError(__('log_file_not_found'));
        }

        return response()->streamDownload(function () use ($path) {
            $fh = fopen($path, 'rb');
            if (!$fh) {
                return;
            }
            while (($line = fgets($fh)) !== false) {
                echo $this->redact($line);
            }
            fclose($fh);
        }, basename($path), ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** Empties a file. A dated daily file is removed instead, as it will not be written again. */
    public function clear(Request $request)
    {
        $path = $this->resolve((string) $request->input('file'));
        if (!$path) {
            return CommonHelper::responseError(__('log_file_not_found'));
        }

        $name = basename($path);
        $isPastDaily = preg_match('/-(\d{4}-\d{2}-\d{2})\.log$/', $name, $m) && $m[1] !== now()->toDateString();
        $ok = $isPastDaily ? @unlink($path) : (@file_put_contents($path, '') !== false);
        if (!$ok) {
            return CommonHelper::responseError(__('log_file_could_not_be_cleared'));
        }

        return CommonHelper::responseSuccess(__('log_file_cleared'));
    }

    /**
     * Every log file of the chosen kinds whose date falls in [from, to], as one ZIP, each
     * file masked like the viewer. A daily file is dated by its name, any other by when it
     * was last written.
     */
    public function bulkDownload(Request $request)
    {
        [$paths, $error] = $this->selectRange($request);
        if ($error) {
            return CommonHelper::responseError($error);
        }
        if (!class_exists(\ZipArchive::class)) {
            return CommonHelper::responseError(__('zip_extension_missing'));
        }

        $tmp = tempnam(sys_get_temp_dir(), 'logs');
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            return CommonHelper::responseError(__('something_went_wrong'));
        }
        foreach ($paths as $path) {
            $masked = tempnam(sys_get_temp_dir(), 'log');
            $in = fopen($path, 'rb');
            $out = fopen($masked, 'wb');
            while ($in && $out && ($line = fgets($in)) !== false) {
                fwrite($out, $this->redact($line));
            }
            $in && fclose($in);
            $out && fclose($out);
            $zip->addFile($masked, basename($path));
            $cleanup[] = $masked;
        }
        $zip->close();
        foreach ($cleanup ?? [] as $f) {
            @unlink($f);
        }

        $name = 'logs-' . $request->input('from') . '-to-' . $request->input('to') . '.zip';

        return response()->download($tmp, $name, ['Content-Type' => 'application/zip'])->deleteFileAfterSend(true);
    }

    /** Removes the matching files. Today's files are emptied instead, as they are still being written. */
    public function bulkDelete(Request $request)
    {
        [$paths, $error] = $this->selectRange($request);
        if ($error) {
            return CommonHelper::responseError($error);
        }

        $removed = 0;
        $freed = 0;
        $failed = [];
        $today = now()->toDateString();
        foreach ($paths as $path) {
            $size = filesize($path) ?: 0;
            $info = $this->describe($path);
            $ok = $info['date'] === $today ? (@file_put_contents($path, '') !== false) : @unlink($path);
            if ($ok) {
                $removed++;
                $freed += $size;
            } else {
                $failed[] = basename($path);
            }
        }

        return response()->json([
            'status'  => 1,
            'message' => __('log_files_deleted', ['count' => $removed]),
            'data'    => ['deleted' => $removed, 'freed' => $freed, 'failed' => $failed],
        ]);
    }

    /* ------------------------------------------------------------------ helpers */

    /** A file's name, size, kind, and the day it belongs to. */
    private function describe(string $path): array
    {
        $name = basename($path);
        $mtime = filemtime($path) ?: time();
        $date = preg_match('/-(\d{4}-\d{2}-\d{2})\.log$/', $name, $m)
            ? $m[1]
            : Carbon::createFromTimestamp($mtime)->toDateString();

        return [
            'name'        => $name,
            'size'        => filesize($path) ?: 0,
            'date'        => $date,
            'modified_at' => Carbon::createFromTimestamp($mtime)->toIso8601String(),
            'group'       => str_starts_with($name, 'laravel') ? 'laravel'
                : (str_starts_with($name, 'webhooks') ? 'webhooks' : 'other'),
        ];
    }

    /** The files matching from / to (Y-m-d, inclusive) and groups[]; or an error message. */
    private function selectRange(Request $request): array
    {
        $from = (string) $request->input('from');
        $to = (string) $request->input('to');
        $re = '/^\d{4}-\d{2}-\d{2}$/';
        if (!preg_match($re, $from) || !preg_match($re, $to) || $from > $to) {
            return [[], __('select_a_valid_date_range')];
        }
        $groups = array_values(array_intersect((array) $request->input('groups', []), ['laravel', 'webhooks', 'other']));
        if (!$groups) {
            return [[], __('select_at_least_one_log_type')];
        }

        $paths = [];
        foreach (glob($this->dir() . DIRECTORY_SEPARATOR . '*.log') ?: [] as $file) {
            $path = $this->resolve(basename($file));
            if (!$path) {
                continue;
            }
            $info = $this->describe($path);
            if (in_array($info['group'], $groups, true) && $info['date'] >= $from && $info['date'] <= $to) {
                $paths[] = $path;
            }
        }
        if (!$paths) {
            return [[], __('no_log_files_in_range')];
        }

        return [$paths, null];
    }

    private function dir(): string
    {
        return storage_path('logs');
    }

    private function validName(string $name): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.log$/', $name);
    }

    /** The real path of a log file in storage/logs, or null. Nothing outside it, no links. */
    private function resolve(string $name): ?string
    {
        if (!$this->validName($name)) {
            return null;
        }
        $dir = realpath($this->dir());
        $path = realpath($this->dir() . DIRECTORY_SEPARATOR . $name);
        if (!$dir || !$path || !is_file($path) || is_link($this->dir() . DIRECTORY_SEPARATOR . $name)
            || dirname($path) !== $dir) {
            return null;
        }

        return $path;
    }

    /** The last READ_BYTES of the file, starting on a whole line. */
    private function readTail(string $path, int $size): array
    {
        $truncated = $size > self::READ_BYTES;
        $fh = fopen($path, 'rb');
        if (!$fh) {
            return ['', false];
        }
        if ($truncated) {
            fseek($fh, -self::READ_BYTES, SEEK_END);
            fgets($fh); // drop the partial first line
        }
        $text = stream_get_contents($fh) ?: '';
        fclose($fh);

        return [$text, $truncated];
    }

    /**
     * Entries, newest first. A Laravel log is split on its "[date] env.LEVEL:" headers, with
     * the lines after a header (stack trace, context) kept as that entry's details. A file
     * in any other format (a server's own log) is shown one line per entry.
     */
    private function parse(string $text): array
    {
        $lines = preg_split("/\r\n|\n|\r/", $text) ?: [];
        $entries = [];
        $current = null;
        $structured = false;

        foreach ($lines as $line) {
            if (preg_match(self::HEADER, $line, $m)) {
                $structured = true;
                if ($current) {
                    $entries[] = $current;
                }
                $current = ['time' => $m[1], 'env' => $m[2], 'level' => strtolower($m[3]), 'head' => $m[4], 'rest' => []];
            } elseif ($current) {
                if (count($current['rest']) < 400) {
                    $current['rest'][] = $line;
                }
            } elseif (!$structured && trim($line) !== '') {
                $entries[] = ['time' => null, 'env' => null, 'level' => $this->guessLevel($line), 'head' => $line, 'rest' => []];
            }
        }
        if ($current) {
            $entries[] = $current;
        }

        $entries = array_slice(array_reverse($entries), 0, self::MAX_ENTRIES);

        return array_map(function ($e, $i) {
            [$message, $context] = $this->splitContext($e['head']);
            $details = trim($context . (count($e['rest']) ? "\n" . implode("\n", $e['rest']) : ''));
            $level = in_array($e['level'], self::LEVELS, true) ? $e['level'] : 'info';

            return [
                'id'        => $i + 1,
                'time'      => $e['time'],
                'env'       => $e['env'],
                'level'     => $level,
                'message'   => $this->redact(mb_strimwidth($message, 0, self::MESSAGE_CHARS, '…')),
                'details'   => $this->redact(mb_strimwidth($details, 0, self::DETAIL_CHARS, "\n…")),
            ];
        }, $entries, array_keys($entries));
    }

    /** "message {"exception":...}" → ["message", "{...}"]; the JSON is shown with the details. */
    private function splitContext(string $head): array
    {
        $pos = strpos($head, ' {"');
        if ($pos === false) {
            $pos = strpos($head, ' ["');
        }
        if ($pos === false) {
            return [$head, ''];
        }
        $context = substr($head, $pos + 1);
        $decoded = json_decode($context, true);
        if (is_array($decoded)) {
            $context = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return [substr($head, 0, $pos), $context];
    }

    private function guessLevel(string $line): string
    {
        $l = strtolower($line);
        if (str_contains($l, 'error') || str_contains($l, 'fatal') || str_contains($l, 'exception')) {
            return 'error';
        }
        if (str_contains($l, 'warn')) {
            return 'warning';
        }

        return str_contains($l, 'debug') ? 'debug' : 'info';
    }

    /**
     * Passwords, keys and tokens are masked: "password":"x", password=x, Authorization:
     * Bearer x, and gateway secret keys wherever they appear.
     */
    private function redact(string $s): string
    {
        $keys = 'password|passwd|pass|secret|client_secret|secret_key|api_key|apikey|access_token|refresh_token|token|authorization|private_key|webhook_secret|otp|pin|cvv|card_number';
        // Tokens first, so the key rule below cannot mask only the word "Bearer".
        $s = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 ••••', $s) ?? $s;
        $s = preg_replace('/("(?:[\w-]*_)?(?:' . $keys . ')"\s*:\s*)"[^"]*"/i', '$1"••••"', $s) ?? $s;
        $s = preg_replace('/(\b(?:[\w-]*_)?(?:' . $keys . ')\s*[=:]\s*)(?!["{\[])[^\s&,;}\]]+/i', '$1••••', $s) ?? $s;
        $s = preg_replace('/\b(sk|rk|whsec|rzp_live|rzp_test|sk_live|sk_test)_[A-Za-z0-9]{8,}/', '$1_••••', $s) ?? $s;

        return $s;
    }
}
