<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('asistencia_registros', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained('schools')->cascadeOnDelete();
            $table->foreignId('academic_year_id')->constrained('academic_years')->cascadeOnDelete();
            $table->foreignId('estudiante_id')->constrained('estudiantes')->cascadeOnDelete();
            $table->string('fullcollege_id')->nullable();
            $table->unsignedSmallInteger('trabajados')->default(0);
            $table->unsignedSmallInteger('inasistencias_reales')->default(0);
            $table->unsignedTinyInteger('mes_1')->default(0);
            $table->unsignedTinyInteger('mes_2')->default(0);
            $table->unsignedTinyInteger('mes_3')->default(0);
            $table->unsignedTinyInteger('mes_4')->default(0);
            $table->unsignedTinyInteger('mes_5')->default(0);
            $table->unsignedTinyInteger('mes_6')->default(0);
            $table->unsignedTinyInteger('mes_7')->default(0);
            $table->unsignedTinyInteger('mes_8')->default(0);
            $table->unsignedTinyInteger('mes_9')->default(0);
            $table->unsignedTinyInteger('mes_10')->default(0);
            $table->unsignedTinyInteger('mes_11')->default(0);
            $table->unsignedTinyInteger('mes_12')->default(0);
            $table->decimal('porcentaje_fc', 5, 2)->nullable();
            $table->timestamp('ultima_importacion_at')->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'academic_year_id', 'estudiante_id'], 'asist_reg_school_year_est_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('asistencia_registros');
    }
};
