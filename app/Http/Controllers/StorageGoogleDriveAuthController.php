<?php

namespace App\Http\Controllers;

use App\Helper\Reply;
use App\Models\GlobalSetting;
use App\Models\StorageSetting;
use App\Traits\GoogleOAuth;
use Google_Client;
use Google_Service_Drive;
use Illuminate\Http\Request;

class StorageGoogleDriveAuthController extends AccountBaseController
{

    use GoogleOAuth;

    public function __construct()
    {
        parent::__construct();
        $this->middleware(function ($request, $next) {
            abort_403(((user()->permission('manage_storage_setting') !== 'all')) && GlobalSetting::validateSuperAdmin('manage_superadmin_storage_settings'));

            return $next($request);
        });
    }

    /**
     * This flow's own callback URL - deliberately separate from Calendar's
     * account/settings/google-auth, so the two OAuth flows never collide.
     *
     * Uses route() (not manual scheme+host concatenation like GoogleOAuth's
     * setGoogleoAuthConfig()) so it correctly includes the app's actual base
     * path when hosted under a subfolder - a bare "scheme://host" string
     * silently drops that prefix, which sends Google a redirect_uri that
     * doesn't match what's registered and gets the whole request rejected.
     */
    protected function redirectUri(): string
    {
        return route('storage-settings.google-drive.callback');
    }

    /**
     * Builds a Google_Client using the same app-level client id/secret as
     * Calendar sync (via the shared GoogleOAuth trait), but with this flow's
     * own redirect URI and the narrow drive.file scope only.
     */
    protected function client(): Google_Client
    {
        $this->setGoogleoAuthConfig();

        $client = new Google_Client();
        $client->setClientId(config('services.google.client_id'));
        $client->setClientSecret(config('services.google.client_secret'));
        $client->setRedirectUri($this->redirectUri());
        $client->setScopes([Google_Service_Drive::DRIVE_FILE]);
        $client->setAccessType('offline');
        $client->setApprovalPrompt('force');
        $client->setIncludeGrantedScopes(true);

        return $client;
    }

    public function connect()
    {
        return redirect($this->client()->createAuthUrl());
    }

    public function callback(Request $request)
    {
        if (!$request->code) {
            session()->flash('error_message', __('messages.somethingWentWrong'));

            return redirect()->route('storage-settings.index');
        }

        $token = $this->client()->fetchAccessTokenWithAuthCode($request->code);

        if (!empty($token['error'])) {
            session()->flash('error_message', $token['error_description'] ?? $token['error']);

            return redirect()->route('storage-settings.index');
        }

        $existing = StorageSetting::where('filesystem', 'google_drive')->first();
        $existingKeys = $existing ? (json_decode($existing->auth_keys, true) ?? []) : [];

        StorageSetting::query()->update(['status' => 'disabled']);

        $storage = StorageSetting::firstOrNew(['filesystem' => 'google_drive']);
        $storage->auth_keys = json_encode([
            'driver' => 'google_drive',
            'accessToken' => $token['access_token'],
            // Google only returns a refresh_token on first consent; keep the
            // previous one on reconnect if a new one wasn't issued.
            'refreshToken' => $token['refresh_token'] ?? ($existingKeys['refreshToken'] ?? null),
            'folderId' => $existingKeys['folderId'] ?? null,
        ]);
        $storage->status = 'enabled';
        $storage->save();

        cache()->forget('storage-setting');
        session()->forget('storage-setting');
        session()->flash('message', __('messages.updateSuccess'));

        return redirect()->route('storage-settings.index');
    }

    public function disconnect()
    {
        StorageSetting::where('filesystem', 'google_drive')->delete();
        cache()->forget('storage-setting');

        return Reply::success(__('messages.updateSuccess'));
    }

}
