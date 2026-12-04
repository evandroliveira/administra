<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\ItemVenda;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use App\Support\Fiscal\FiscalConfigurationException;
use App\Support\Fiscal\FiscalService;
use Database\Seeders\PerfilUsuarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FiscalFocusNfeTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(PerfilUsuarioSeeder::class);
        $this->empresa = Empresa::query()->where('slug', 'administrar')->firstOrFail();
        $this->empresa->forceFill([
            'documento' => '11222333000181',
            'fiscal_ativo' => true,
            'fiscal_ambiente' => 'homologacao',
            'fiscal_token' => 'token-secreto',
        ])->save();
        config(['services.fiscal.enabled' => false]);
    }

    private function venda(?string $ncm = '22030000', float $desconto = 0.0): Venda
    {
        $produto = Produto::create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'P1', 'nome' => 'Cerveja',
            'preco_custo' => 5, 'preco_venda' => 10, 'ncm' => $ncm,
        ]);
        $cliente = Cliente::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Consumidor', 'tipo' => 'PF',
            'email' => 'cliente@example.com', 'cpf_cnpj' => '52998224725', 'telefone' => '123',
            'endereco' => 'Rua', 'numero' => '1', 'bairro' => 'Centro', 'cidade' => 'Cidade',
            'estado' => 'SP', 'cep' => '01000000', 'limite_credito' => 0,
        ]);
        $venda = Venda::create([
            'empresa_id' => $this->empresa->id, 'cliente_id' => $cliente->id, 'status' => 'confirmada',
            'subtotal' => 30, 'desconto' => $desconto, 'frete' => 0, 'total' => 30 - $desconto,
        ]);
        ItemVenda::create([
            'empresa_id' => $this->empresa->id, 'venda_numero' => $venda->numero, 'produto_id' => $produto->id,
            'quantidade' => 3, 'preco_unitario' => 10, 'custo_unitario' => 5, 'valor_total' => 30, 'lucro' => 15,
        ]);

        return $venda;
    }

    public function test_emite_nfce_na_focus_com_token_da_loja_e_marca_emitida_somente_se_autorizada(): void
    {
        Http::fake(['homologacao.focusnfe.com.br/*' => Http::response([
            'status' => 'autorizado', 'numero' => '15', 'serie' => '1', 'chave_nfe' => 'NFe123',
            'caminho_danfe' => '/arquivos/danfe.pdf',
        ], 201)]);
        $venda = $this->venda(desconto: 3.0);

        app(FiscalService::class)->requestEmission($venda);

        Http::assertSent(function (Request $request) {
            $dados = $request->data();

            return str_contains($request->url(), '/v2/nfce?ref=venda-'.$this->empresa->id.'-')
                && $request->hasHeader('Authorization', 'Basic '.base64_encode('token-secreto:'))
                && $dados['cnpj_emitente'] === '11222333000181'
                && $dados['valor_total'] === '27.00'
                && $dados['itens'][0]['valor_desconto'] === '3.00'
                && $dados['itens'][0]['codigo_ncm'] === '22030000'
                && $dados['itens'][0]['cfop'] === '5102';
        });
        $venda->refresh();
        $this->assertSame('emitida', $venda->status_nota_fiscal);
        $this->assertSame('NFe123', $venda->nota_fiscal_chave);
        $this->assertSame('https://homologacao.focusnfe.com.br/arquivos/danfe.pdf', $venda->nota_fiscal_url_pdf);
    }

    public function test_nota_em_processamento_fica_pendente_e_e_consultada_sem_reenviar(): void
    {
        Http::fake([
            'homologacao.focusnfe.com.br/v2/nfce?ref=*' => Http::response(['status' => 'processando_autorizacao'], 202),
            'homologacao.focusnfe.com.br/v2/nfce/*' => Http::response(['status' => 'autorizado', 'chave_nfe' => 'K']),
        ]);
        $venda = $this->venda();

        $this->assertSame('pendente', app(FiscalService::class)->requestEmission($venda)->status_nota_fiscal);
        $this->assertSame('emitida', app(FiscalService::class)->requestEmission($venda->fresh())->status_nota_fiscal);
        Http::assertSentCount(2);
    }

    public function test_rejeicao_da_sefaz_marca_erro_com_a_mensagem(): void
    {
        Http::fake(['*' => Http::response(['status' => 'erro_autorizacao', 'mensagem_sefaz' => 'Rejeição 539'], 422)]);
        $venda = app(FiscalService::class)->requestEmission($this->venda());

        $this->assertSame('erro', $venda->status_nota_fiscal);
        $this->assertSame('Rejeição 539', $venda->nota_fiscal_mensagem);
    }

    public function test_produto_sem_ncm_bloqueia_o_envio(): void
    {
        Http::fake();

        $this->expectException(FiscalConfigurationException::class);
        $this->expectExceptionMessage('Cerveja');
        try {
            app(FiscalService::class)->requestEmission($this->venda(ncm: null));
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_token_fiscal_e_salvo_criptografado_e_somente_admin_ou_gerente_altera(): void
    {
        $admin = User::query()->where('username', 'admin')->firstOrFail();
        $admin->forceFill(['password' => Hash::make('senha')])->save();

        $this->actingAs($admin)->put(route('empresa.update'), [
            'nome' => $this->empresa->nome, 'documento' => '11222333000181',
            'fiscal_ativo' => '1', 'fiscal_ambiente' => 'producao', 'fiscal_token' => 'novo-token',
            'fiscal_cfop_padrao' => '5102', 'fiscal_icms_situacao_padrao' => '102', 'fiscal_icms_origem_padrao' => '0',
        ])->assertSessionHasNoErrors();

        $empresa = $this->empresa->fresh();
        $this->assertSame('producao', $empresa->fiscal_ambiente);
        $this->assertSame('novo-token', $empresa->fiscal_token);
        $this->assertNotSame('novo-token', $empresa->getRawOriginal('fiscal_token'));

        $this->put(route('empresa.update'), [
            'nome' => $this->empresa->nome, 'documento' => '',
            'fiscal_ativo' => '1', 'fiscal_ambiente' => 'producao',
            'fiscal_cfop_padrao' => '5102', 'fiscal_icms_situacao_padrao' => '102', 'fiscal_icms_origem_padrao' => '0',
        ])->assertSessionHasErrors('fiscal_ativo');
    }
}
