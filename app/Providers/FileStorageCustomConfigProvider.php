<?php

namespace App\Providers;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class FileStorageCustomConfigProvider extends ServiceProvider
{

    public function register()
    {
        if (in_array(app()->environment(), ['demo'])) {
            return true;
        }

        try {
            $setting = DB::table('file_storage_settings')->where('status', 'enabled')->first();

            switch ($setting->filesystem) {

                case 'aws_s3':
                    $authKeys = json_decode(Crypt::decryptString($setting->auth_keys));
                    $driver = $authKeys->driver;
                    $key = $authKeys->key;
                    $secret = $authKeys->secret;
                    $region = $authKeys->region;
                    $bucket = $authKeys->bucket;
                    config(['filesystems.default' => $driver]);
                    config(['filesystems.cloud' => $driver]);
                    config(['filesystems.disks.s3.key' => $key]);
                    config(['filesystems.disks.s3.secret' => $secret]);
                    config(['filesystems.disks.s3.region' => $region]);
                    config(['filesystems.disks.s3.bucket' => $bucket]);
                    break;


                case 'digitalocean':
                    $authKeys = json_decode(Crypt::decryptString($setting->auth_keys));
                    $driver = $authKeys->driver;
                    $key = $authKeys->key;
                    $secret = $authKeys->secret;
                    $region = $authKeys->region;
                    $bucket = $authKeys->bucket;
                    config(['filesystems.default' => 'digitalocean']);
                    config(['filesystems.cloud' => 'digitalocean']);
                    config(['filesystems.disks.digitalocean.key' => $key]);
                    config(['filesystems.disks.digitalocean.secret' => $secret]);
                    config(['filesystems.disks.digitalocean.region' => $region]);
                    config(['filesystems.disks.digitalocean.bucket' => $bucket]);
                    config(['filesystems.disks.digitalocean.endpoint' => 'https://' . $region . '.digitaloceanspaces.com']);
                    break;

                case 'wasabi':
                    $authKeys = json_decode(Crypt::decryptString($setting->auth_keys));
                    $driver = $authKeys->driver;
                    $key = $authKeys->key;
                    $secret = $authKeys->secret;
                    $region = $authKeys->region;
                    $bucket = $authKeys->bucket;
                    config(['filesystems.default' => 'wasabi']);
                    config(['filesystems.cloud' => 'wasabi']);
                    config(['filesystems.disks.wasabi.key' => $key]);
                    config(['filesystems.disks.wasabi.secret' => $secret]);
                    config(['filesystems.disks.wasabi.region' => $region]);
                    config(['filesystems.disks.wasabi.bucket' => $bucket]);
                    config(['filesystems.disks.wasabi.endpoint' => 'https://s3.' . $region . '.wasabisys.com']);
                    break;
                case 'minio':
                    $authKeys = json_decode(Crypt::decryptString($setting->auth_keys));
                    $driver = $authKeys->driver;
                    $key = $authKeys->key;
                    $secret = $authKeys->secret;
                    $region = $authKeys->region;
                    $bucket = $authKeys->bucket;
                    $endpoint = $authKeys->endpoint;
                    config(['filesystems.default' => 'minio']);
                    config(['filesystems.cloud' => 'minio']);
                    config(['filesystems.disks.minio.key' => $key]);
                    config(['filesystems.disks.minio.secret' => $secret]);
                    config(['filesystems.disks.minio.region' => $region]);
                    config(['filesystems.disks.minio.bucket' => $bucket]);
                    config(['filesystems.disks.minio.endpoint' => $endpoint]);
                    break;

                case 'google_drive':
                    $authKeys = json_decode(Crypt::decryptString($setting->auth_keys));
                    // Raw DB::table() lookup (not the GlobalSetting model) to stay
                    // consistent with this method's other branches, which avoid
                    // booting Eloquent models this early in the request lifecycle.
                    $globalSetting = DB::table('global_settings')->first();
                    $clientSecret = $globalSetting && $globalSetting->google_client_secret
                        ? Crypt::decryptString($globalSetting->google_client_secret)
                        : null;
                    config(['filesystems.default' => 'google_drive']);
                    config(['filesystems.cloud' => 'google_drive']);
                    config(['filesystems.disks.google_drive.client_id' => $globalSetting->google_client_id ?? null]);
                    config(['filesystems.disks.google_drive.client_secret' => $clientSecret]);
                    config(['filesystems.disks.google_drive.refresh_token' => $authKeys->refreshToken ?? null]);
                    config(['filesystems.disks.google_drive.access_token' => $authKeys->accessToken ?? null]);
                    config(['filesystems.disks.google_drive.folder_id' => $authKeys->folderId ?? null]);
                    break;

                // For local storage
                default:
                    config(['filesystems.default' => $setting->filesystem]);
                    break;
            }
        }
        // @codingStandardsIgnoreLine
        catch (\Exception $e) {
        }
    }

    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot()
    {
        \Illuminate\Support\Facades\Storage::extend('google_drive', function ($app, $config) {
            if (empty($config['refresh_token'])) {
                // Not connected yet - return a filesystem that will fail loudly
                // rather than silently writing nowhere.
                throw new \RuntimeException('Google Drive storage is not connected. Visit Storage Settings and connect it first.');
            }

            $client = new \Google_Client();
            $client->setClientId($config['client_id']);
            $client->setClientSecret($config['client_secret']);
            $client->setAccessType('offline');
            $client->setAccessToken([
                'access_token' => $config['access_token'],
                'refresh_token' => $config['refresh_token'],
            ]);

            if ($client->isAccessTokenExpired()) {
                $newToken = $client->fetchAccessTokenWithRefreshToken($config['refresh_token']);

                if (empty($newToken['error'])) {
                    $client->setAccessToken(array_merge($newToken, [
                        'refresh_token' => $config['refresh_token'],
                    ]));

                    // Persist the refreshed access token so the next request
                    // doesn't need to re-refresh it.
                    $setting = \App\Models\StorageSetting::where('filesystem', 'google_drive')->first();

                    if ($setting) {
                        // StorageSetting casts auth_keys as 'encrypted', so this is
                        // already the decrypted JSON string - no manual decrypt().
                        $authKeys = json_decode($setting->auth_keys, true) ?? [];
                        $authKeys['accessToken'] = $newToken['access_token'];
                        $setting->auth_keys = json_encode($authKeys);
                        $setting->saveQuietly();
                    }
                }
            }

            $service = new \Google_Service_Drive($client);
            $adapter = new \Masbug\Flysystem\GoogleDriveAdapter($service, $config['folder_id'] ?: null);
            $flysystem = new \League\Flysystem\Filesystem($adapter);

            // Storage::extend() doesn't auto-wrap custom drivers the way
            // Laravel's built-in ones are wrapped - without this, the rest
            // of the app's Storage::disk() calls (exists(), putFileAs(),
            // download(), response()) are undefined on the raw Flysystem
            // Filesystem instance.
            return new \Illuminate\Filesystem\FilesystemAdapter($flysystem, $adapter, $config);
        });
    }
}
