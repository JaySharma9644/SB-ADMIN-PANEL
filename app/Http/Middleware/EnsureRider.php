<?php

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Models\DeliveryBoy;
use App\Models\Role;
use Closure;
use Illuminate\Http\Request;

/**
 * The /delivery_boy API is for riders: a rider role with a rider record behind it. Staff
 * and branch users have their own /api routes, with their own permission checks; here
 * they could update any return request or read every rider's withdrawals.
 */
class EnsureRider
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (!$user instanceof Admin
            || (int) $user->role_id !== (int) Role::$roleDeliveryBoy
            || !DeliveryBoy::where('admin_id', $user->id)->exists()) {
            return response()->json(['status' => 0, 'message' => __('you_do_not_have_access_to_this_section'), 'data' => []], 403);
        }

        return $this->withoutDeliveryOtp($next($request));
    }

    /**
     * The delivery OTP proves the customer was there: the customer reads it out to the rider.
     * Sent to the rider, it proved nothing, so a rider could mark any item delivered.
     * Every rider response drops it and says only whether one is needed.
     */
    private function withoutDeliveryOtp($response)
    {
        if (!$response instanceof \Illuminate\Http\JsonResponse) {
            return $response;
        }
        // Objects stay objects: an empty {} must not come back as [].
        $response->setData($this->strip($response->getData()));

        return $response;
    }

    private function strip($data)
    {
        if ($data instanceof \stdClass) {
            if (property_exists($data, 'otp') && !is_array($data->otp) && !is_object($data->otp)) {
                $data->otp_required = (int) $data->otp > 0;
                unset($data->otp);
            }
            foreach (get_object_vars($data) as $key => $value) {
                $data->{$key} = $this->strip($value);
            }
        } elseif (is_array($data)) {
            foreach ($data as $key => $value) {
                $data[$key] = $this->strip($value);
            }
        }

        return $data;
    }
}
