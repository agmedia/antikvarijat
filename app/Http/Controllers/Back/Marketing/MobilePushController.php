<?php

namespace App\Http\Controllers\Back\Marketing;

use App\Http\Controllers\Controller;
use App\Services\Mobile\MobilePush;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MobilePushController extends Controller
{
    public function __construct()
    {
        $this->middleware(static function (Request $request, $next) {
            $user = $request->user();
            abort_unless($user && $user->isAdministrator() && optional($user->details)->status && ! $request->bearerToken(), 403);

            return $next($request);
        });
    }

    public function index(MobilePush $push)
    {
        $devices = $push->activeDevices()
            ->leftJoin('mobile_notification_preferences as prefs', 'prefs.user_id', '=', 'devices.user_id')
            ->addSelect(['prefs.orders', 'prefs.books', 'prefs.promotions', 'prefs.opted_in_at'])
            ->orderByDesc('devices.id')->paginate(30);
        $deliveries = DB::table('mobile_push_deliveries')->orderByDesc('id')->limit(20)->get();

        return view('back.marketing.mobile-push.index', [
            'devices' => $devices, 'deliveries' => $deliveries, 'requestId' => (string) Str::uuid(),
        ]);
    }

    public function test(Request $request, MobilePush $push)
    {
        $data = $request->validate([
            'device_id' => 'required|integer|min:1',
            'kind' => 'required|string|in:orders,books,promotions',
            'target_id' => 'required|integer|min:1',
            'request_id' => 'required|uuid',
        ]);
        $sent = $push->test($data['device_id'], $data['kind'], $data['target_id'], $data['request_id']);

        return redirect()->route('mobile-push.index')->with('success', $sent
            ? 'Probna obavijest spremljena je lokalno.'
            : 'Ova probna obavijest već je zabilježena.');
    }
}
