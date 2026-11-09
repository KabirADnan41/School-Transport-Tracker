<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>School Transport Tracker</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-50 text-gray-900">
    @auth
        <header class="border-b border-gray-200 bg-white">
            <div class="container mx-auto flex items-center justify-between gap-4 p-4">
                <a href="{{ route('dashboard') }}" class="flex items-center gap-2 font-bold">
                    <span aria-hidden="true">🚌</span> School Transport Tracker
                </a>
                <div class="flex items-center gap-4 text-sm">
                    <span class="hidden sm:inline text-gray-600">
                        {{ auth()->user()->name }} · {{ auth()->user()->roleLabel() }}
                    </span>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="rounded-lg border border-gray-300 px-3 py-1.5 font-medium hover:bg-gray-100">
                            Sign out
                        </button>
                    </form>
                </div>
            </div>
        </header>
    @endauth
    <main class="container mx-auto p-4">
        @yield('content')
    </main>
</body>
</html>
