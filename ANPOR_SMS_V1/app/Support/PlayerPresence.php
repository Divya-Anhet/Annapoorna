<?php
namespace App\Support;

use App\Models\Screen;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PlayerPresence
{
    private static function key(Screen $screen): string
    {
        return 'native-player:'.$screen->id.':'.hash('sha256', $screen->displayToken());
    }

    public static function hasDevice(Screen $screen): bool
    {
        return (bool) Cache::get(self::key($screen), false);
    }

    public static function mayReport(Request $request, Screen $screen): bool
    {
        $source = $request->header('X-Player-Source', 'web');
        if ($source === 'preview') return false;
        if ($source === 'device') {
            Cache::forever(self::key($screen), true);
            return true;
        }
        return true;
    }
}