<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Planes y servicios flexibles.
     *
     * No todos los clientes caben en un plan estándar: unos pagan cada tres
     * meses, otros tienen un precio negociado o un plan armado solo para
     * ellos. Todo es aditivo: los planes y servicios que ya existen conservan
     * su ciclo, su precio y sus fechas tal como están.
     */
    public function up(): void
    {
        // El enum solo admitía mensual, anual y único. Pasa a texto para que
        // un ciclo nuevo no exija otra migración; los valores no cambian.
        Schema::table('products', function (Blueprint $table) {
            $table->string('billing_cycle', 20)->default('mensual')->change();
        });

        Schema::table('services', function (Blueprint $table) {
            $table->string('billing_cycle', 20)->default('mensual')->change();
        });

        Schema::table('products', function (Blueprint $table) {
            // Meses del periodo cuando el ciclo es "personalizado".
            $table->unsignedSmallInteger('cycle_months')->nullable()->after('billing_cycle');

            // Precios para otros ciclos del mismo plan:
            // [{"cycle": "trimestral", "price": 50}, {"cycle": "anual", "price": 180}].
            // El precio principal sigue en `price`, con su ciclo en `billing_cycle`.
            $table->json('cycle_prices')->nullable()->after('price');

            // Plan a medida: pertenece a un cliente y no se ofrece a nadie más.
            // Null = plan comercial del catálogo.
            $table->foreignId('client_id')->nullable()->after('id')->constrained()->nullOnDelete();
        });

        Schema::table('services', function (Blueprint $table) {
            $table->unsignedSmallInteger('cycle_months')->nullable()->after('billing_cycle');

            // Descuento propio del servicio. `price` sigue siendo el precio
            // pactado antes del descuento; lo que se cobra es precio - descuento.
            $table->string('discount_type', 10)->nullable()->after('price'); // percent | amount
            $table->decimal('discount_value', 12, 2)->default(0)->after('discount_type');
            $table->string('discount_reason')->nullable()->after('discount_value');
            // Hasta cuándo aplica. Null = sin fecha de fin.
            $table->date('discount_ends_at')->nullable()->after('discount_reason');

            // Condiciones acordadas con el cliente; él las ve en su portal.
            // Las notas internas siguen en `notes`.
            $table->text('special_terms')->nullable()->after('notes');

            // El cliente pidió renovar desde su portal y espera respuesta.
            $table->timestamp('renewal_requested_at')->nullable()->after('next_renewal_at');
        });

        // "Renovación automática" pasa a significar algo concreto: que la
        // factura de renovación se emite sola antes del vencimiento. Hasta hoy
        // se emitía para todos los servicios vivos sin mirar la casilla, así
        // que se marca en todos ellos: siguen facturándose exactamente igual.
        DB::table('services')
            ->whereIn('status', ['activo', 'vencido', 'pendiente'])
            ->where('billing_cycle', '!=', 'unico')
            ->update(['auto_renew' => true]);

        // Y un servicio nuevo nace igual, salvo que se desmarque.
        Schema::table('services', function (Blueprint $table) {
            $table->boolean('auto_renew')->default(true)->change();
        });

        Schema::table('clients', function (Blueprint $table) {
            // Descuento negociado con el cliente: se propone al contratarle
            // un servicio nuevo. No toca los servicios que ya tiene.
            $table->decimal('discount_percent', 5, 2)->nullable()->after('wants_invoice');
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn('discount_percent');
        });

        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn([
                'cycle_months', 'discount_type', 'discount_value', 'discount_reason',
                'discount_ends_at', 'special_terms', 'renewal_requested_at',
            ]);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('client_id');
            $table->dropColumn(['cycle_months', 'cycle_prices']);
        });

        // El ciclo se deja como texto: volver al enum fallaría en cuanto
        // existiera un solo servicio trimestral.
    }
};
