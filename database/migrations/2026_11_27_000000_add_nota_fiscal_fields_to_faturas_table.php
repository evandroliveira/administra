<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faturas', function (Blueprint $table) {
            $table->string('nota_fiscal_external_id', 120)->nullable();
            $table->string('status_nota_fiscal', 40)->nullable();
            $table->string('nota_fiscal_numero', 50)->nullable();
            $table->string('nota_fiscal_chave', 120)->nullable();
            $table->string('nota_fiscal_url_pdf')->nullable();
            $table->string('nota_fiscal_url_xml')->nullable();
            $table->text('nota_fiscal_mensagem')->nullable();
            $table->json('nota_fiscal_payload')->nullable();
            $table->dateTime('nota_fiscal_emitida_em')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('faturas', function (Blueprint $table) {
            $table->dropColumn([
                'nota_fiscal_external_id',
                'status_nota_fiscal',
                'nota_fiscal_numero',
                'nota_fiscal_chave',
                'nota_fiscal_url_pdf',
                'nota_fiscal_url_xml',
                'nota_fiscal_mensagem',
                'nota_fiscal_payload',
                'nota_fiscal_emitida_em',
            ]);
        });
    }
};
