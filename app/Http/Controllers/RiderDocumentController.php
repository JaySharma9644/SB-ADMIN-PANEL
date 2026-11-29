<?php

namespace App\Http\Controllers;

use App\Models\DeliveryBoy;
use Illuminate\Support\Facades\Storage;

/**
 * Serves a rider's ID document through the signed link DeliveryBoy::documentUrl()
 * hands to panel staff and to the rider. The `signed`
 * middleware has already checked the signature and the 30 minute expiry.
 */
class RiderDocumentController extends Controller
{
    public function show(int $deliveryBoy, string $kind, string $file)
    {
        if (!in_array($kind, DeliveryBoy::DOCUMENTS, true)) {
            abort(404);
        }
        $boy = DeliveryBoy::withTrashed()->find($deliveryBoy);
        $path = (string) ($boy?->getAttributes()[$kind] ?? '');
        if ($path === '' || basename($path) !== $file) {
            abort(404);
        }

        // Files uploaded before 1.6.0 stay on the public disk until the migration moves them.
        foreach ([DeliveryBoy::DOCUMENT_DISK, 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return Storage::disk($disk)->response($path, $file, [
                    'Cache-Control'          => 'private, no-store',
                    'X-Content-Type-Options' => 'nosniff',
                    'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox",
                ], 'inline');
            }
        }
        abort(404);
    }
}
