<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign in · School Transport Tracker</title>
    <script src="https://cdn.tailwindcss.com"></script>
    @include('partials.bus-styles')
</head>
<body class="bus-sky min-h-screen overflow-x-hidden text-gray-900 antialiased">
    {{-- Sky --}}
    <div class="pointer-events-none absolute inset-0 overflow-hidden" aria-hidden="true">
        <div class="absolute right-[8%] top-10 h-24 w-24 rounded-full bg-yellow-300 shadow-[0_0_60px_20px_rgba(253,224,71,.6)]"></div>
        <div class="cloud cloud-drift left-0 top-16 h-10 w-40"></div>
        <div class="cloud cloud-drift top-36 h-8 w-28" style="animation-delay:-18s"></div>
        <div class="cloud cloud-drift top-6 h-7 w-24" style="animation-delay:-30s"></div>
    </div>

    <div class="relative flex min-h-screen flex-col">
        <header class="px-4 pt-8 text-center sm:pt-10">
            <h1 class="text-3xl font-extrabold tracking-tight text-gray-900 sm:text-4xl">School Transport Tracker</h1>
            <p class="mt-2 text-gray-700">Every child, every stop, accounted for. Hop on board to continue.</p>
        </header>

        <main class="flex flex-1 items-end justify-center px-4 pt-10">
            {{-- The bus --}}
            <div class="bus-drive-in w-full max-w-4xl">
                <div class="bus-idle relative">
                    {{-- Roof sign --}}
                    <div class="mx-auto -mb-1 w-fit rounded-t-xl border-4 border-b-0 border-gray-900 bg-gray-900 px-6 py-1.5 font-mono text-sm font-bold uppercase tracking-[0.3em] text-amber-300">
                        School Bus
                    </div>

                    <div class="bus-body relative rounded-[2rem] rounded-tr-[4.5rem] border-4 border-gray-900 shadow-2xl">
                        <div class="flex">
                            {{-- Passenger side: the sign-in window --}}
                            <div class="flex-1 p-4 sm:p-6">
                                {{-- Small windows with passengers --}}
                                <div class="mb-4 hidden grid-cols-4 gap-3 sm:grid" aria-hidden="true">
                                    @foreach (['🧒', '👧', '🧑‍🎓', '👦'] as $kid)
                                        <div class="bus-glass flex h-12 items-end justify-center rounded-lg border-4 border-gray-900 text-2xl">{{ $kid }}</div>
                                    @endforeach
                                </div>

                                <section class="rounded-2xl border-4 border-gray-900 bg-white/95 p-5 shadow-inner sm:p-7">
                                    <h2 class="text-2xl font-bold tracking-tight">Sign in</h2>
                                    <p class="mt-1 text-sm text-gray-600">Use the email address or phone number registered with your transport provider.</p>

                                    @if (session('status'))
                                        <div class="mt-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
                                            {{ session('status') }}
                                        </div>
                                    @endif

                                    @error('login')
                                        <div role="alert" class="mt-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                                            {{ $message }}
                                        </div>
                                    @enderror

                                    <form method="POST" action="{{ route('login.store') }}" class="mt-5 grid gap-4 md:grid-cols-2" novalidate>
                                        @csrf

                                        <div>
                                            <label for="login" class="block text-sm font-medium text-gray-700">Email or phone number</label>
                                            <input id="login" name="login" type="text" value="{{ old('login') }}"
                                                   autocomplete="username" autofocus required
                                                   placeholder="you@example.com"
                                                   class="mt-1 block w-full rounded-lg border-2 px-3.5 py-2.5 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:border-amber-500 @error('login') border-red-400 @else border-gray-300 @enderror">
                                        </div>

                                        <div>
                                            <label for="password" class="block text-sm font-medium text-gray-700">Password</label>
                                            <div class="relative mt-1">
                                                <input id="password" name="password" type="password" autocomplete="current-password" required
                                                       class="block w-full rounded-lg border-2 px-3.5 py-2.5 pr-16 focus:outline-none focus:ring-2 focus:ring-amber-500 focus:border-amber-500 @error('password') border-red-400 @else border-gray-300 @enderror">
                                                <button type="button" id="toggle-password"
                                                        class="absolute inset-y-0 right-0 px-3 text-sm font-medium text-gray-500 hover:text-gray-800"
                                                        aria-controls="password" aria-label="Show password">Show</button>
                                            </div>
                                            @error('password')
                                                <p class="mt-1 text-sm text-red-600">{{ $message }}</p>
                                            @enderror
                                        </div>

                                        <label class="flex items-center gap-2 text-sm text-gray-700 md:col-span-2">
                                            <input type="checkbox" name="remember" value="1" @checked(old('remember'))
                                                   class="h-4 w-4 rounded border-gray-300 text-amber-600 focus:ring-amber-500">
                                            Keep me signed in on this device
                                        </label>

                                        <button type="submit"
                                                class="rounded-lg bg-gray-900 px-4 py-3 font-semibold text-amber-300 shadow hover:bg-gray-800 focus:outline-none focus:ring-2 focus:ring-gray-900 focus:ring-offset-2 md:col-span-2">
                                            Sign in &amp; get on board →
                                        </button>
                                    </form>

                                    <p class="mt-4 text-center text-xs text-gray-500">
                                        Forgot your password or don't have an account? Contact your school's transport office.
                                    </p>
                                </section>
                            </div>

                            {{-- Front of the bus: windshield, driver, door, headlight --}}
                            <div class="relative hidden w-36 shrink-0 flex-col border-l-4 border-gray-900 sm:flex" aria-hidden="true">
                                <div class="bus-glass m-3 flex h-28 items-end justify-center rounded-lg rounded-tr-[3.5rem] border-4 border-gray-900 pb-1 text-4xl">🧑‍✈️</div>
                                <div class="mx-3 flex flex-1 gap-1 rounded-lg border-4 border-gray-900 bg-gray-900 p-1">
                                    <div class="bus-glass flex-1 rounded"></div>
                                    <div class="bus-glass flex-1 rounded"></div>
                                </div>
                                <div class="flex items-center justify-end gap-2 p-3">
                                    <span class="h-3 w-6 rounded-full bg-orange-500 border-2 border-gray-900"></span>
                                    <span class="headlight h-7 w-7 rounded-full border-4 border-gray-900 bg-yellow-100"></span>
                                </div>
                            </div>
                        </div>

                        {{-- Side stripe --}}
                        <div class="bus-stripe flex h-8 items-center px-6 font-mono text-xs font-bold uppercase tracking-[0.25em] text-amber-300">
                            School Transport Tracker
                        </div>
                        <div class="h-10 rounded-b-[1.75rem]"></div>

                        {{-- Stop sign arm --}}
                        <div class="absolute -left-10 top-1/3 hidden h-14 w-14 items-center justify-center bg-red-600 text-[10px] font-extrabold text-white ring-4 ring-gray-900 sm:flex"
                             style="clip-path: polygon(30% 0, 70% 0, 100% 30%, 100% 70%, 70% 100%, 30% 100%, 0 70%, 0 30%)" aria-hidden="true">STOP</div>
                    </div>

                    {{-- Wheels --}}
                    <div class="wheel absolute -bottom-11 left-[12%]" aria-hidden="true"></div>
                    <div class="wheel absolute -bottom-11 right-[14%]" aria-hidden="true"></div>
                </div>
            </div>
        </main>

        <div class="road mt-6 h-20 w-full" aria-hidden="true"></div>
        <p class="bg-gray-800 py-2 text-center text-xs text-gray-400">&copy; {{ date('Y') }} School Transport Tracker</p>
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
