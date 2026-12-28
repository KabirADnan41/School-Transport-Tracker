<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * SRS F20: each user's own in-app notification list. Everything is scoped by user_id.
 * (Not $user->notifications(): that is Laravel's Notifiable relation, a different table shape.)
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

    public function read(Request $request, Notification $notification): RedirectResponse
    {
        abort_unless((int) $notification->user_id === $request->user()->id, 404);

        $notification->markAsRead();

        return back();
    }

    public function readAll(Request $request): RedirectResponse
    {
        Notification::query()->where('user_id', $request->user()->id)->where('is_read', false)->update(['is_read' => true]);

        return back()->with('status', 'All notifications marked as read.');
    }
}
