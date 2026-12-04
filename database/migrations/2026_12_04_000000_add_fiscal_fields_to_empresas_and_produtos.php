<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->boolean('fiscal_ativo')->default(false)->after('asaas_boleto_api_key');
            $table->string('fiscal_ambiente', 20)->default('homologacao')->after('fiscal_ativo');
            $table->text('fiscal_token')->nullable()->after('fiscal_ambiente');
            $table->string('fiscal_cfop_padrao', 4)->default('5102')->after('fiscal_token');
            $table->string('fiscal_icms_situacao_padrao', 3)->default('102')->after('fiscal_cfop_padrao');
            $table->string('fiscal_icms_origem_padrao', 1)->default('0')->after('fiscal_icms_situacao_padrao');
        });

        Schema::table('produtos', function (Blueprint $table) {
            $table->string('ncm', 8)->nullable()->after('descricao');
            $table->string('cfop', 4)->nullable()->after('ncm');
            $table->string('unidade_comercial', 6)->nullable()->after('cfop');
            $table->string('icms_origem', 1)->nullable()->after('unidade_comercial');
            $table->string('icms_situacao_tributaria', 3)->nullable()->after('icms_origem');
        });
    }

    public function down(): void
    {
        Schema::table('produtos', function (Blueprint $table) {
            $table->dropColumn(['ncm', 'cfop', 'unidade_comercial', 'icms_origem', 'icms_situacao_tributaria']);
        });

        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn([
                'fiscal_ativo', 'fiscal_ambiente', 'fiscal_token', 'fiscal_cfop_padrao',
                'fiscal_icms_situacao_padrao', 'fiscal_icms_origem_padrao',
            ]);
        });
    }
};
