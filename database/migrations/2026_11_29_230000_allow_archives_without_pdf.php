<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memoires', function (Blueprint $table): void {
            $table->string('fichier_pdf')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('memoires')->whereNull('fichier_pdf')->exists()) {
            throw new RuntimeException('Impossible de rendre fichier_pdf obligatoire tant que des notices sont en attente de numérisation.');
        }

        Schema::table('memoires', function (Blueprint $table): void {
            $table->string('fichier_pdf')->nullable(false)->change();
        });
    }
};
