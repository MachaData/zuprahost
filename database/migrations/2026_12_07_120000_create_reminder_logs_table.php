<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Registro de avisos de vencimiento enviados.
     *
     * Sirve para dos cosas: que el mismo aviso no salga dos veces si el
     * programador se ejecuta de nuevo el mismo día (un reinicio del servidor
     * basta), y poder responder "sí, te avisamos el día tal" cuando un
     * cliente dice que nadie le dijo nada.
     */
    public function up(): void
    {
        Schema::create('reminder_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->morphs('subject');
            $table->string('kind', 20);          // servicio | dominio | factura
            $table->string('subject_name');
            // Días respecto al vencimiento: 10 = diez días antes, -3 = tres después.
            $table->smallInteger('offset_days');
            $table->date('due_date');
            $table->string('channels')->nullable(); // correo, panel, whatsapp
            $table->string('recipient')->nullable();
            $table->timestamps();

            // Un aviso por concepto, vencimiento y momento.
            $table->unique(['subject_type', 'subject_id', 'due_date', 'offset_days'], 'reminder_logs_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reminder_logs');
    }
};
