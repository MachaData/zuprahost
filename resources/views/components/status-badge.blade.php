@props(['status' => null, 'group' => null])

@php
    /*
    | Colores de estado del portal. Única fuente de verdad para servicios,
    | dominios, facturas y licencias: así el mismo estado se ve igual en
    | todas las pantallas.
    */
    $colors = [
        // Servicios
        'activo' => 'bg-emerald-50 text-emerald-700',
        'pendiente' => 'bg-slate-100 text-slate-600',
        'suspendido' => 'bg-amber-50 text-amber-700',
        'vencido' => 'bg-red-50 text-red-700',
        'cancelado' => 'bg-slate-100 text-slate-500',

        // Dominios
        'por_vencer' => 'bg-amber-50 text-amber-700',

        // Facturas
        'pagado' => 'bg-emerald-50 text-emerald-700',
        'parcial' => 'bg-brand-50 text-brand-700',
        'anulado' => 'bg-slate-100 text-slate-500',

        // Tickets
        'abierto' => 'bg-brand-50 text-brand-700',
        'en_proceso' => 'bg-amber-50 text-amber-700',
        'esperando_cliente' => 'bg-amber-50 text-amber-800',
        'resuelto' => 'bg-emerald-50 text-emerald-700',
        'cerrado' => 'bg-slate-100 text-slate-500',

        // Licencias
        'activa' => 'bg-emerald-50 text-emerald-700',
        'vencida' => 'bg-red-50 text-red-700',
        'suspendida' => 'bg-amber-50 text-amber-700',
        'cancelada' => 'bg-slate-100 text-slate-500',
    ];

    // La etiqueta sale del mismo diccionario que usa el panel de
    // administración: «por_vencer» se lee «Por vencer» en los dos lados.
    $label = $group
        ? \App\Support\Status::label($group, $status)
        : \App\Support\Status::anyLabel($status);

    // Para el cliente, un ticket que espera su respuesta se dice así.
    if ($group === 'ticket' && $status === 'esperando_cliente') {
        $label = 'Espera tu respuesta';
    }
@endphp

<span {{ $attributes->class(['zp-badge', $colors[$status] ?? 'bg-slate-100 text-slate-600']) }}>
    {{ $label }}
</span>
