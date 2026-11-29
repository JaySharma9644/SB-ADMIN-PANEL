<?php

namespace App\Http\Controllers\API;

use App\Helpers\CommonHelper;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
class FirebaseApiController extends Controller
{
    private array $confidentialFirebaseKeys = ['jsonFile', 'firebase_apiKey'];

    public function index()
    {
        $firebase = CommonHelper::getFirebaseKeys();
        foreach ($firebase as $key => $row) {
            $variable = is_array($row) ? ($row['variable'] ?? null) : ($row->variable ?? null);
            if ($variable === 'jsonFile') {
                is_array($row) ? $firebase[$key]['value'] = '' : $firebase[$key]->value = '';
            }
        }

        if (shouldDemoMask()) {
            foreach ($firebase as $key => $row) {
                $variable = is_array($row) ? ($row['variable'] ?? null) : ($row->variable ?? null);
                if (in_array($variable, $this->confidentialFirebaseKeys, true)) {
                    if (is_array($row)) {
                        $firebase[$key]['value'] = '';
                    } else {
                        $firebase[$key]->value = '';
                    }
                }
            }
        }

        $filePath = (string) config('services.firebase_credentials');
        $fileExists = file_exists($filePath);
        $firebase[] = [
            'variable' => 'file_exists',
            'value' => $fileExists ? '1' : '0'
        ];

        return CommonHelper::responseWithData($firebase);
    }

    public function save(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'firebase_apiKey' => 'required',
            'projectId' => 'required',
            'messagingSenderId' => 'required',
            'appId' => 'required',
            'firebase_vapid_key' => 'required',
            'jsonFile' => $request->hasFile('jsonFile') ? 'mimes:json' : '',
        ]);
        if ($validator->fails()) {

            return CommonHelper::responseError($validator->errors()->first());
        }

        if ($request->hasFile('jsonFile')) {
            $file = $request->file('jsonFile');
            if ($file == false) {
                return CommonHelper::responseError("Error in opening file");
            }
            // This file decides whose Firebase tokens prove a customer's identity, so it is the
            // super admin's alone, and only ever this project's own service account.
            if ((int) optional($request->user())->role_id !== (int) \App\Models\Role::$roleSuperAdmin) {
                return CommonHelper::responseError('you_do_not_have_access_to_this_section');
            }
            $fileName = $file->getRealPath();
            $data = file_get_contents($fileName);
            $value = json_decode($data, true);
            if (!is_array($value) || ($value['type'] ?? '') !== 'service_account' || empty($value['private_key'])
                || (string) ($value['project_id'] ?? '') === '' || ($value['project_id'] !== $request->input('projectId'))) {
                return CommonHelper::responseError('firebase_service_account_invalid');
            }
            $jsonFileValue = json_encode($value);
            file_put_contents((string) config('services.firebase_credentials'), $jsonFileValue);
        }

        // Only the Firebase settings, not any key the request names.
        foreach ($request->only(['firebase_apiKey', 'authDomain', 'databaseURL', 'projectId', 'storageBucket', 'messagingSenderId', 'appId', 'measurementId', 'firebase_vapid_key']) as $key => $value) {
            $value = $value ?? " ";
            $setting = Setting::where('variable', $key)->first();
            if ($setting) {
                $setting->variable = $key;
                $setting->value = $key == 'jsonFile' ? '' : $value;
                $setting->save();
            } else {
                $setting = new Setting();
                $setting->variable = $key;
                $setting->value = $key == 'jsonFile' ? '' : $value;
                $setting->save();
            }
        }
        return CommonHelper::responseSuccess('firebase_settings_saved_successfully');
    }

    public function firebaseMessagingJsCode()
    {

        $apiKey = Setting::get_value('firebase_apiKey') ?? "";
        $projectId = Setting::get_value('projectId') ?? "";
        $messagingSenderId = Setting::get_value('messagingSenderId') ?? "";
        $appId = Setting::get_value('appId') ?? "";

        $jsCode = 'importScripts("https://www.gstatic.com/firebasejs/8.3.2/firebase-app.js");
             importScripts("https://www.gstatic.com/firebasejs/8.3.2/firebase-messaging.js");
                firebase.initializeApp({
                    apiKey: ' . json_encode((string) $apiKey, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ',
                    projectId: ' . json_encode((string) $projectId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ',
                    messagingSenderId: ' . json_encode((string) $messagingSenderId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ',
                    appId: ' . json_encode((string) $appId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ',
                });
            const messaging = firebase.messaging();
            messaging.setBackgroundMessageHandler(function (payload) {
                const notification = payload.data;
                const title = notification.title;
                const options = {
                    body: notification.body,
                    icon: notification.icon,
                };
                return self.registration.showNotification(title, options);
                //return self.registration.showNotification(title,{body,icon});
            });';
        return response($jsCode, 200, ['Content-Type' => 'application/javascript; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff']);
    }
}
