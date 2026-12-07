<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cada línea de factura sabe qué periodo cobra y de qué.
     *
     * La factura guardaba un único periodo para todas sus líneas, así que al
     * pagarla no se podía saber hasta cuándo quedaba cubierto cada servicio:
     * el vencimiento no se movía y el servicio aparecía vencido estando
     * pagado. Con el periodo por línea, cobrar renueva.
     */
    public function up(): void
    {
        Schema::table('invoice_items', function (Blueprint $table) {
            // Renovación de un dominio que gestionamos (no siempre hay un
            // servicio detrás de un dominio).
            $table->foreignId('domain_id')->nullable()->after('service_id')->constrained()->nullOnDelete();
            $table->date('period_start')->nullable()->after('total');
            $table->date('period_end')->nullable()->after('period_start');
        });

        Schema::table('invoices', function (Blueprint $table) {
            // Cómo se calculó el impuesto de ESTA factura. Se guarda en la
            // factura para que cambiar la preferencia general nunca altere
            // los totales de lo ya emitido. Las existentes quedan en false:
            // el IGV se sumó encima, que es como se calcularon.
            $table->boolean('prices_include_tax')->default(false)->after('total');
        });

        Schema::table('service_renewals', function (Blueprint $table) {
            // De dónde salió la renovación: a mano, por un pago o pedida por
            // el cliente. Sirve para leer el historial sin adivinar.
            $table->string('source', 20)->default('manual')->after('amount');
        });
    }

    public function down(): void
    {
        Schema::table('service_renewals', function (Blueprint $table) {
            $table->dropColumn('source');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('prices_include_tax');
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('domain_id');
            $table->dropColumn(['period_start', 'period_end']);
        });
    }
};
