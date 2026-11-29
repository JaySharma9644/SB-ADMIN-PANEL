<?php

namespace App\Http\Controllers\API;

use App\Helpers\CommonHelper;
use App\Http\Controllers\Controller;
use App\Services\DatabaseBackupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Settings → Database Backup. Backups are made only when the super admin asks for one;
 * nothing is scheduled. A backup holds every customer's data, so all of this is super
 * admin only (EnsurePanelPermission) and blocked in demo mode.
 */
class DatabaseBackupApiController extends Controller
{
    public function __construct(private DatabaseBackupService $backups)
    {
    }

    public function index()
    {
        $list = $this->backups->list();

        return CommonHelper::responseWithData($list, count($list));
    }

    public function create()
    {
        // A large database takes a while; the backup finishes even if the browser gives up.
        @set_time_limit(0);
        @ignore_user_abort(true);

        try {
            $name = $this->backups->create();
        } catch (\Throwable $e) {
            Log::error('[Backup] failed: ' . $e->getMessage());

            return CommonHelper::responseError($e instanceof \RuntimeException ? $e->getMessage() : __('backup_failed'));
        }

        $file = collect($this->backups->list())->firstWhere('name', $name);

        return CommonHelper::responseSuccessWithData(__('backup_created'), $file);
    }

    public function download(Request $request)
    {
        $path = $this->backups->path((string) $request->input('name'));
        if (!$path) {
            return CommonHelper::responseError(__('backup_not_found'));
        }

        return response()->download($path, basename($path), ['Content-Type' => 'application/gzip']);
    }

    public function delete(Request $request)
    {
        $path = $this->backups->path((string) $request->input('name'));
        if (!$path) {
            return CommonHelper::responseError(__('backup_not_found'));
        }
        if (!@unlink($path)) {
            return CommonHelper::responseError(__('backup_could_not_be_deleted'));
        }

        return CommonHelper::responseSuccess(__('backup_deleted'));
    }
}
