<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign in · School Transport Tracker</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-gray-50 text-gray-900 antialiased">
    <div class="min-h-screen grid lg:grid-cols-2">

        {{-- Brand panel --}}
        <aside class="hidden lg:flex flex-col justify-between bg-gradient-to-br from-amber-400 via-amber-500 to-orange-500 p-12 text-gray-900">
            <div class="flex items-center gap-3">
                <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-gray-900 text-amber-400">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="h-6 w-6" aria-hidden="true">
                        <path d="M8 6v6"/><path d="M15 6v6"/><path d="M2 12h19.6"/>
                        <path d="M18 18h3s.5-1.7.8-2.8c.1-.4.2-.8.2-1.2 0-.4-.1-.8-.2-1.2l-1.4-5C20.1 6.8 19.1 6 18 6H4a2 2 0 0 0-2 2v10h3"/>
                        <circle cx="7" cy="18" r="2"/><path d="M9 18h5"/><circle cx="16" cy="18" r="2"/>
                    </svg>
                </div>
                <span class="text-lg font-bold tracking-tight">School Transport Tracker</span>
            </div>

            <div class="max-w-md">
                <h1 class="text-4xl font-extrabold leading-tight">Every child, every stop, accounted for.</h1>
                <p class="mt-4 text-lg text-gray-800">
                    Live bus tracking, PIN-verified handovers, boarding attendance and transport fees, all in one place.
                </p>

                <ul class="mt-10 space-y-4 text-gray-900">
                    <li class="flex items-start gap-3">
                        <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-900/10 font-bold">✓</span>
                        <span><strong>Guardians</strong> track the bus and get notified at every stop</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-900/10 font-bold">✓</span>
                        <span><strong>Drivers &amp; attendants</strong> run checklists, boarding and handovers</span>
                    </li>
                    <li class="flex items-start gap-3">
                        <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-gray-900/10 font-bold">✓</span>
                        <span><strong>Dispatchers &amp; admins</strong> manage routes, alerts and billing</span>
                    </li>
                </ul>
            </div>

            <p class="text-sm text-gray-800">&copy; {{ date('Y') }} School Transport Tracker</p>
        </aside>

        {{-- Sign-in form --}}
        <main class="flex items-center justify-center px-4 py-12 sm:px-8">
            <div class="w-full max-w-md">

                <div class="mb-8 flex items-center gap-3 lg:hidden">
                    <div class="flex h-10 w-10 items-center justify-center rounded-xl bg-amber-500 text-xl" aria-hidden="true">🚌</div>
                    <span class="text-lg font-bold">School Transport Tracker</span>
                </div>

                <h2 class="text-2xl font-bold tracking-tight">Sign in</h2>
                <p class="mt-1 text-sm text-gray-600">Use the email address or phone number registered with your transport provider.</p>

                @if (session('status'))
                    <div class="mt-6 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                        {{ session('status') }}
                    </div>
                @endif

                @error('login')
                    <div role="alert" class="mt-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                        {{ $message }}
                    </div>
                @enderror

                <form method="POST" action="{{ route('login.store') }}" class="mt-6 space-y-5" novalidate>
                    @csrf

                    <div>
                        <label for="login" class="block text-sm font-medium text-gray-700">Email or phone number</label>
                        <input id="login" name="login" type="text" value="{{ old('login') }}"
                               autocomplete="username" autofocus required
                               placeholder="you@example.com or 01712345678"
                               class="mt-1 block w-full rounded-lg border px-3.5 py-2.5 shadow-sm placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:border-amber-500 @error('login') border-red-400 @else border-gray-300 @enderror">
                    </div>

                    <div>
                        <label for="password" class="block text-sm font-medium text-gray-700">Password</label>
                        <div class="relative mt-1">
                            <input id="password" name="password" type="password" autocomplete="current-password" required
                                   class="block w-full rounded-lg border px-3.5 py-2.5 pr-16 shadow-sm focus:outline-none focus:ring-2 focus:ring-amber-500 focus:border-amber-500 @error('password') border-red-400 @else border-gray-300 @enderror">
                            <button type="button" id="toggle-password"
                                    class="absolute inset-y-0 right-0 px-3 text-sm font-medium text-gray-500 hover:text-gray-800"
                                    aria-controls="password" aria-label="Show password">Show</button>
                        </div>
                        @error('password')
                            <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                        @enderror
                    </div>

                    <label class="flex items-center gap-2 text-sm text-gray-700">
                        <input type="checkbox" name="remember" value="1" @checked(old('remember'))
                               class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500">
                        Keep me signed in on this device
                    </label>

                    <button type="submit"
                            class="w-full rounded-lg bg-gray-900 px-4 py-2.5 font-semibold text-white shadow-sm hover:bg-gray-800 focus:outline-none focus:ring-2 focus:ring-gray-900 focus:ring-offset-2">
                        Sign in
                    </button>
                </form>

                <p class="mt-8 text-center text-sm text-gray-600">
                    Forgot your password or don't have an account?<br>
                    Contact your school's transport office.
                </p>
            </div>
        </main>
    </div>

    <script>
        document.getElementById('toggle-password').addEventListener('click', function () {
            const input = document.getElementById('password');
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            this.textContent = show ? 'Hide' : 'Show';
            this.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        });
    </script>
</body>
</html>
