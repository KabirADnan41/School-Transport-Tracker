<a href="{{ route('notifications.index') }}" class="flex items-center gap-1 rounded-lg px-2 py-1.5 font-semibold hover:bg-amber-300"
   aria-label="Notifications, {{ $unreadCount }} unread">
    <span aria-hidden="true">🔔</span>
    @if ($unreadCount > 0)
        <span class="rounded-full bg-red-700 px-2 text-xs font-bold text-white" aria-hidden="true">{{ $unreadCount > 99 ? '99+' : $unreadCount }}</span>
    @endif
</a>
