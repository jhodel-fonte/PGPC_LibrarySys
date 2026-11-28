<x-layouts.auth>
    <section class="mx-auto max-w-lg rounded-2xl border border-slate-200 bg-white p-8 text-slate-900">
        <h1 class="text-2xl font-bold">Verify your email address</h1>
        <p class="mt-4">Open the verification link sent to your email address to continue.</p>
        @if(session('status')) <p class="mt-4" role="status">{{ session('status') }}</p> @endif
        <form method="POST" action="{{ route('verification.send') }}" class="mt-6">
            @csrf
            <button class="rounded-2xl bg-[#102B70] px-6 py-4 font-semibold text-white" type="submit">Send verification link</button>
        </form>
        <form method="POST" action="{{ route('logout') }}" class="mt-4">
            @csrf
            <button type="submit" class="underline">Sign out</button>
        </form>
    </section>
</x-layouts.auth>
