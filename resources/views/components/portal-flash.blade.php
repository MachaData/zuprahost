{{-- Mensaje de resultado de la última acción (se muestra una sola vez). --}}
{{-- En pantallas con varios formularios, cada uno pinta solo sus errores. --}}
@props(['bag' => 'default', 'status' => true])

@if ($status && session('status'))
    <div class="mb-6 flex items-start gap-3 rounded-2xl border border-emerald-200 bg-emerald-50 px-5 py-4" role="status">
        <svg class="mt-0.5 size-5 shrink-0 text-emerald-600" viewBox="0 0 24 24" fill="none" stroke="currentColor"
            stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.5-5"/></svg>
        <p class="text-sm font-medium text-emerald-800">{{ session('status') }}</p>
    </div>
@endif

@if ($errors->getBag($bag)->any())
    <div class="mb-6 rounded-2xl border border-red-200 bg-red-50 px-5 py-4" role="alert">
        <p class="text-sm font-semibold text-red-800">Revisa lo siguiente:</p>
        <ul class="mt-1 list-inside list-disc space-y-0.5 text-sm text-red-700">
            @foreach ($errors->getBag($bag)->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
