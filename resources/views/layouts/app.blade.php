<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>School Transport Tracker</title>
    <script src="https://cdn.tailwindcss.com"></script>
    @include('partials.bus-styles')
</head>
<body class="bus-sky min-h-screen overflow-x-hidden text-gray-900">
    @auth
        <header class="bus-body border-b-4 border-gray-900">
            <div class="container mx-auto flex items-center justify-between gap-4 p-4">
                <a href="{{ route('dashboard') }}" class="flex items-center gap-2 text-lg font-extrabold tracking-tight">
                    <span class="flex h-9 w-9 items-center justify-center rounded-lg bg-gray-900 text-xl" aria-hidden="true">🚌</span>
                    School Transport Tracker
                </a>
                <div class="flex items-center gap-4 text-sm">
                    <span class="hidden font-medium text-gray-900 sm:inline">
                        {{ auth()->user()->name }} · {{ auth()->user()->roleLabel() }}
                    </span>
                    <a href="{{ route('notifications.index') }}" class="rounded-lg px-2 py-1.5 hover:bg-amber-300" aria-label="Notifications"><span aria-hidden="true">🔔</span></a>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="rounded-lg bg-gray-900 px-3 py-1.5 font-semibold text-amber-300 hover:bg-gray-800">
                            Get off · Sign out
                        </button>
                    </form>
                </div>
            </div>
            <div class="bus-stripe h-2" aria-hidden="true"></div>
        </header>
    @endauth
    <main class="container mx-auto p-4">
        @auth
            @include('partials.dues-banner')
        @endauth
        @if (session('status'))
            <div class="mb-4 rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-800" role="status">
                <p class="font-medium">{{ session('status') }}</p>
                @if (session('details'))
                    <ul class="mt-2 list-disc space-y-0.5 pl-5 text-green-700">
                        @foreach (session('details') as $detail)
                            <li>{{ $detail }}</li>
                        @endforeach
                    </ul>
                @endif
            </div>
        @endif
        @if ($errors->any())
            <div class="mb-4 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif
        @yield('content')
    </main>
</body>
</html>
