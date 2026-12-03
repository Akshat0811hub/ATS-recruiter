<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Access Restricted — OrbiTouch ATS</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="flex min-h-dvh items-center justify-center bg-[#F4F6FB] p-4 font-sans text-slate-800 antialiased">
    @php
        $authUser = auth()->user();
        $isViewingAs = $authUser && session()->has('view_as_user_id') && (int) session('view_as_user_id') !== $authUser->id;
        $message = $exception->getMessage() ?: 'You do not have permission to open this record.';
    @endphp

    <div class="w-full max-w-lg rounded-2xl border border-slate-200 bg-white p-7 text-center shadow-xl">
        <div class="mx-auto flex size-14 items-center justify-center rounded-2xl bg-violet-100 text-2xl font-bold text-violet-700">
            🔒
        </div>
        <h1 class="mt-4 text-xl font-bold text-slate-900">Access Restricted (403)</h1>
        <p class="mt-2 text-sm leading-relaxed text-slate-600">{{ $message }}</p>

        <div class="mt-6 flex flex-wrap items-center justify-center gap-2.5">
            @if($isViewingAs)
                <form method="POST" action="{{ route('view-as.exit') }}">
                    @csrf
                    <button type="submit" class="rounded-lg bg-amber-500 px-4 py-2 text-xs font-bold text-white shadow-xs transition hover:bg-amber-600">
                        Exit View As & Return to My Workspace
                    </button>
                </form>
            @endif
            <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('dashboard') }}"
               class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 transition hover:bg-slate-50">
                ← Go Back
            </a>
            <a href="{{ route('dashboard') }}"
               class="rounded-lg bg-violet-600 px-4 py-2 text-xs font-semibold text-white shadow-xs transition hover:bg-violet-700">
                Home Dashboard
            </a>
        </div>
    </div>
</body>
</html>
