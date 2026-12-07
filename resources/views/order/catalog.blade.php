{{-- El mismo catálogo dentro del portal (cliente) o en el sitio público
     (visitante): cambia el marco, no el contenido. --}}
@if ($client)
    <x-portal-shell :client="$client" active="order" title="Contratar un servicio">
        @include('order._catalog')
    </x-portal-shell>
@else
    <x-site-shell title="Contratar un servicio">
        <div class="zs-container py-12">
            @include('order._catalog')
        </div>
    </x-site-shell>
@endif
