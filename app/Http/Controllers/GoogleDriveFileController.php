<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Storage;

class GoogleDriveFileController extends Controller
{

    /**
     * Serve a Google Drive-backed file inline (preview/<img> use), since
     * unlike S3 it has no temporaryUrl()/presigned-link capability - files
     * stay private on Drive and are streamed through the app instead.
     */
    public function stream(string $path)
    {
        abort_unless(config('filesystems.default') === 'google_drive', 404);

        abort_unless(Storage::disk('google_drive')->exists($path), 404);

        return Storage::disk('google_drive')->response($path);
    }

}
