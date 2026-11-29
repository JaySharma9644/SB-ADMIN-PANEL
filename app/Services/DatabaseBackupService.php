<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use RuntimeException;

/**
 * Manual database backups: a gzipped SQL dump in storage/app/private/backups.
 *
 * Written in PHP rather than with mysqldump, which shared hosting often does not have. Rows
 * are streamed one table at a time (an unbuffered read), so a large table never sits in
 * memory. The file is written as "<name>.part" and renamed when complete, so a backup cut
 * short is never mistaken for a good one.
 */
class DatabaseBackupService
{
    private const ROWS_PER_INSERT = 200;

    public function dir(): string
    {
        $dir = storage_path('app/private/backups');
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        // Nothing in here is ever served by the web server.
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        }

        return $dir;
    }

    /** Backups, newest first. A file still being written is listed as in progress. */
    public function list(): array
    {
        $out = [];
        foreach (glob($this->dir() . '/*.sql.gz{,.part}', GLOB_BRACE) ?: [] as $path) {
            $name = basename($path);
            $out[] = [
                'name'        => preg_replace('/\.part$/', '', $name),
                'size'        => filesize($path) ?: 0,
                'created_at'  => Carbon::createFromTimestamp(filemtime($path))->toIso8601String(),
                'in_progress' => str_ends_with($name, '.part'),
            ];
        }
        usort($out, fn ($a, $b) => strcmp($b['created_at'], $a['created_at']));

        return $out;
    }

    /** The path of a finished backup, by name, or null. Nothing outside the backups folder. */
    public function path(string $name): ?string
    {
        if (!preg_match('/^[A-Za-z0-9._-]+\.sql\.gz$/', $name)) {
            return null;
        }
        $dir = realpath($this->dir());
        $path = realpath($this->dir() . '/' . $name);

        return ($dir && $path && is_file($path) && dirname($path) === $dir) ? $path : null;
    }

    /** Creates a backup and returns its name. */
    public function create(): string
    {
        $connection = DB::connection();
        if (!in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException(__('backup_needs_mysql'));
        }

        $db = $connection->getDatabaseName();
        // Unguessable, so a name alone never finds a backup.
        $name = Str::slug($db) . '-' . now()->format('Y-m-d-His') . '-' . Str::lower(Str::random(8)) . '.sql.gz';
        $final = $this->dir() . '/' . $name;
        $part = $final . '.part';

        $gz = gzopen($part, 'wb6');
        if (!$gz) {
            throw new RuntimeException(__('backup_folder_not_writable'));
        }

        $pdo = $connection->getPdo();
        try {
            $this->write($gz, "-- " . config('app.name') . " database backup\n"
                . "-- Database: {$db}\n-- Created: " . now()->toDateTimeString() . "\n\n"
                . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

            $tables = [];
            $views = [];
            foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $row) {
                if (strtoupper($row[1]) === 'VIEW') {
                    $views[] = $row[0];
                } else {
                    $tables[] = $row[0];
                }
            }

            foreach ($tables as $table) {
                $this->dumpTable($pdo, $gz, $table);
            }
            foreach ($views as $view) {
                $create = $pdo->query('SHOW CREATE VIEW ' . $this->ident($view))->fetch(PDO::FETCH_NUM);
                // DEFINER would tie the view to a user the restoring server may not have.
                $sql = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $create[1]);
                $this->write($gz, "DROP VIEW IF EXISTS " . $this->ident($view) . ";\n{$sql};\n\n");
            }

            $this->write($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
            gzclose($gz);
        } catch (\Throwable $e) {
            @gzclose($gz);
            @unlink($part);
            throw $e;
        }

        if (!@rename($part, $final)) {
            @unlink($part);
            throw new RuntimeException(__('backup_folder_not_writable'));
        }

        return $name;
    }

    private function dumpTable(PDO $pdo, $gz, string $table): void
    {
        $create = $pdo->query('SHOW CREATE TABLE ' . $this->ident($table))->fetch(PDO::FETCH_NUM);
        $this->write($gz, "--\n-- Table " . $this->ident($table) . "\n--\n"
            . "DROP TABLE IF EXISTS " . $this->ident($table) . ";\n" . $create[1] . ";\n\n");

        // Unbuffered: rows arrive one at a time instead of the whole table at once.
        $pdo->setAttribute(self::bufferedAttr(), false);
        try {
            $stmt = $pdo->query('SELECT * FROM ' . $this->ident($table));
            $columns = null;
            $batch = [];
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if ($columns === null) {
                    $columns = implode(', ', array_map(fn ($c) => $this->ident($c), array_keys($row)));
                }
                $batch[] = '(' . implode(', ', array_map(fn ($v) => $this->value($pdo, $v), $row)) . ')';
                if (count($batch) >= self::ROWS_PER_INSERT) {
                    $this->write($gz, "INSERT INTO " . $this->ident($table) . " ({$columns}) VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }
            if ($batch) {
                $this->write($gz, "INSERT INTO " . $this->ident($table) . " ({$columns}) VALUES\n" . implode(",\n", $batch) . ";\n");
            }
            $stmt->closeCursor();
        } finally {
            $pdo->setAttribute(self::bufferedAttr(), true);
        }
        $this->write($gz, "\n");
    }

    private function value(PDO $pdo, $v): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        $v = (string) $v;
        // Binary data (not valid text) goes in as hex, byte for byte.
        if ($v !== '' && !mb_check_encoding($v, 'UTF-8')) {
            return '0x' . bin2hex($v);
        }

        return $pdo->quote($v);
    }

    /** PHP 8.5 renamed the MySQL PDO constants; use whichever this PHP has. */
    private static function bufferedAttr(): int
    {
        return defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')
            ? constant('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')
            : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
    }

    private function ident(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    private function write($gz, string $sql): void
    {
        if (gzwrite($gz, $sql) === false) {
            throw new RuntimeException(__('backup_folder_not_writable'));
        }
    }
}
