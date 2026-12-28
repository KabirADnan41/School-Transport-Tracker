<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Read-only list of the signed-in user's own alerts (F7, F10, F11, F13-F15, F18, F19 write them).
 * Scoped by user_id. (Not $user->notifications(): that is Laravel's Notifiable relation.)
 */
class NotificationController extends Controller
{
    public function index(Request $request): View
    {
        // Ordered by id: the rows of one fan-out share a timestamp.
        return view('notifications.index', [
            'notifications' => Notification::query()->where('user_id', $request->user()->id)->orderByDesc('id')->paginate(20),
        ]);
    }
}
