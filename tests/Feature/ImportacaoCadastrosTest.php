<?php

namespace Tests\Feature;

use App\Models\Assinatura;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Perfil;
use App\Models\Plano;
use App\Models\Produto;
use App\Models\User;
use Database\Seeders\PerfilUsuarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class ImportacaoCadastrosTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(PerfilUsuarioSeeder::class);
        $this->empresa = Empresa::query()->where('slug', 'administrar')->firstOrFail();
        $this->admin = User::query()->where('username', 'admin')->firstOrFail();
        $this->actingAs($this->admin);
    }

    public function test_importa_somente_clientes_validos_e_nao_atualiza_duplicados(): void
    {
        $existente = Cliente::create([
            'empresa_id' => $this->empresa->id, 'tipo' => 'PF', 'nome' => 'Existente',
            'email' => 'existente@example.com', 'telefone' => '123', 'cpf_cnpj' => '123.456.789-00',
            'endereco' => 'Rua', 'numero' => '1', 'bairro' => 'Centro',
            'cidade' => 'Cidade', 'estado' => 'SP', 'cep' => '01000000', 'limite_credito' => 0,
        ]);
        $csv = "nome;email;telefone;cpf_cnpj;endereco;numero;bairro;cidade;estado;cep\n"
            ."Novo;novo@example.com;123;00000000001;Rua;1;Centro;Cidade;SP;01000000\n"
            ."Duplicado;outro@example.com;123;12345678900;Rua;1;Centro;Cidade;SP;01000000\n"
            ."Incompleto;incompleto@example.com;123;00000000002;Rua;1;Centro;;SP;01000000\n";
        $previa = $this->enviarPrevia('clientes', $csv);
        $previa->assertOk()->assertSee('Prontos para importar: 1')->assertSee('duplicado');
        $this->assertDatabaseMissing('clientes', ['email' => 'novo@example.com']);

        $confirmacao = $this->post(route('importacao.confirmar', 'clientes'), ['token' => $previa->viewData('token')]);
        $confirmacao->assertOk()->assertSee('Importados: 1');
        $this->assertDatabaseHas('clientes', ['empresa_id' => $this->empresa->id, 'email' => 'novo@example.com', 'cep' => '01000000']);
        $this->assertDatabaseMissing('clientes', ['email' => 'incompleto@example.com']);
        $this->assertSame('Existente', $existente->fresh()->nome);
        $this->post(route('importacao.confirmar', 'clientes'), ['token' => $previa->viewData('token')])
            ->assertOk()->assertSee('Importados: 0');
    }

    public function test_revalida_produtos_categoria_e_limite_do_plano(): void
    {
        $plano = Plano::create([
            'nome' => 'Importação', 'descricao' => 'Teste', 'valor_mensal' => 10,
            'limite_usuarios' => 10, 'limite_produtos' => 1, 'ativo' => true,
        ]);
        Assinatura::create([
            'empresa_id' => $this->empresa->id, 'plano_id' => $plano->id,
            'status' => 'ativa', 'inicio_vigencia' => now(), 'fim_periodo_atual' => now()->addMonth(),
        ]);
        Categoria::create(['empresa_id' => $this->empresa->id, 'nome' => 'Eletrônicos', 'ativo' => true]);
        $csv = "codigo;nome;categoria;preco_custo;preco_venda;estoque_atual\n"
            ."001;Primeiro;Eletrônicos;10,00;20,00;3\n"
            ."002;Segundo;Eletrônicos;10,00;20,00;4\n"
            ."003;Terceiro;Inexistente;10,00;20,00;4\n";
        $previa = $this->enviarPrevia('produtos', $csv);
        $previa->assertOk()->assertSee('Prontos para importar: 1')->assertSee('Limite de produtos')->assertSee('Categoria não encontrada');
        $this->post(route('importacao.confirmar', 'produtos'), ['token' => $previa->viewData('token')])
            ->assertOk()->assertSee('Importados: 1');
        $this->assertDatabaseHas('produtos', [
            'empresa_id' => $this->empresa->id, 'codigo' => '001', 'preco_venda' => 20,
            'margem_lucro' => 50, 'custo_medio' => 10, 'estoque_atual' => 3,
        ]);
        $this->assertDatabaseMissing('produtos', ['codigo' => '002']);
    }

    public function test_confirma_somente_linhas_que_estavam_validas_na_previa(): void
    {
        $produto = Produto::create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'EXISTE', 'nome' => 'Existente',
            'preco_custo' => 10, 'preco_venda' => 20,
        ]);
        $csv = "codigo;nome;preco_custo;preco_venda\nEXISTE;Duplicado;10;20\nNOVO;Novo;10;20\n";
        $previa = $this->enviarPrevia('produtos', $csv);
        $previa->assertSee('Prontos para importar: 1');
        $produto->delete();
        $this->post(route('importacao.confirmar', 'produtos'), ['token' => $previa->viewData('token')])
            ->assertOk()->assertSee('Importados: 1')->assertSee('não estava válida na prévia');
        $this->assertDatabaseMissing('produtos', ['codigo' => 'EXISTE']);
        $this->assertDatabaseHas('produtos', ['codigo' => 'NOVO']);
    }

    public function test_token_nao_pode_ser_usado_por_outro_usuario_e_acesso_e_restrito(): void
    {
        $previa = $this->enviarPrevia('produtos', "codigo;nome;preco_custo;preco_venda\nA;Produto;10;20\n");
        $outro = User::factory()->create();
        $outro->assignRole(Perfil::ADMIN);
        $outro->usuarioVendas()->create([
            'empresa_id' => $this->empresa->id, 'perfil_id' => Perfil::query()->where('nome', Perfil::ADMIN)->firstOrFail()->id,
            'ativo' => true, 'data_contratacao' => now(),
        ]);
        $this->actingAs($outro)->post(route('importacao.confirmar', 'produtos'), ['token' => $previa->viewData('token')])
            ->assertSessionHasErrors('arquivo');
        $this->assertDatabaseMissing('produtos', ['codigo' => 'A']);

        $outro->syncRoles([Perfil::VENDEDOR]);
        $this->get(route('importacao.inicio', 'clientes'))->assertForbidden();
    }

    public function test_token_expirado_nao_pode_ser_confirmado(): void
    {
        $previa = $this->enviarPrevia('produtos', "codigo;nome;preco_custo;preco_venda\nA;Produto;10;20\n");
        $this->travel(31)->minutes();
        $this->post(route('importacao.confirmar', 'produtos'), ['token' => $previa->viewData('token')])
            ->assertSessionHasErrors('arquivo');
        $this->assertDatabaseMissing('produtos', ['codigo' => 'A']);
    }

    public function test_nao_vincula_categoria_de_outra_empresa(): void
    {
        $outraEmpresa = Empresa::create(['nome' => 'Outra', 'slug' => 'outra', 'email' => 'outra@example.com', 'ativa' => true]);
        Categoria::create(['empresa_id' => $outraEmpresa->id, 'nome' => 'Outra categoria', 'ativo' => true]);
        $previa = $this->enviarPrevia('produtos', "codigo;nome;categoria;preco_custo;preco_venda\nA;Produto;Outra categoria;10;20\n");
        $previa->assertOk()->assertSee('Prontos para importar: 0')->assertSee('Categoria não encontrada');
        $this->assertDatabaseMissing('produtos', ['codigo' => 'A']);
    }

    public function test_rejeita_arquivo_acima_do_limite_de_linhas(): void
    {
        $csv = "codigo;nome;preco_custo;preco_venda\n".str_repeat("A;Produto;10;20\n", 501);
        $upload = UploadedFile::fake()->createWithContent('dados.csv', $csv);
        $this->post(route('importacao.mapear', 'produtos'), ['arquivo' => $upload])
            ->assertSessionHasErrors('arquivo');
    }

    public function test_le_xlsx_e_rejeita_formulas(): void
    {
        $planilha = new Spreadsheet;
        $aba = $planilha->getActiveSheet();
        $aba->fromArray([['codigo', 'nome', 'preco_custo', 'preco_venda'], ['SKU', 'Produto', '10', '20']]);
        $arquivo = tempnam(sys_get_temp_dir(), 'xlsx');
        try {
            (new Xlsx($planilha))->save($arquivo);
            $upload = UploadedFile::fake()->createWithContent('produtos.xlsx', file_get_contents($arquivo));
            $mapeamento = $this->post(route('importacao.mapear', 'produtos'), ['arquivo' => $upload])
                ->assertOk()->assertSee('SKU');
            $previa = $this->post(route('importacao.previa', 'produtos'), [
                'token' => $mapeamento->viewData('token'),
                'mapa' => ['codigo' => '0', 'nome' => '1', 'preco_custo' => '2', 'preco_venda' => '3'],
            ])->assertOk()->assertSee('Prontos para importar: 1');
            $this->post(route('importacao.confirmar', 'produtos'), ['token' => $previa->viewData('token')])
                ->assertOk()->assertSee('Importados: 1');
            $this->assertDatabaseHas('produtos', ['empresa_id' => $this->empresa->id, 'codigo' => 'SKU']);
            $aba->setCellValue('B2', '=1+1');
            (new Xlsx($planilha))->save($arquivo);
            $upload = UploadedFile::fake()->createWithContent('produtos.xlsx', file_get_contents($arquivo));
            $this->post(route('importacao.mapear', 'produtos'), ['arquivo' => $upload])
                ->assertSessionHasErrors('arquivo');
        } finally {
            $planilha->disconnectWorksheets();
            unlink($arquivo);
        }
    }

    private function enviarPrevia(string $tipo, string $csv)
    {
        $cabecalho = str_getcsv(strtok($csv, "\n"), ';');
        $mapa = [];
        foreach ($cabecalho as $indice => $campo) {
            $mapa[$campo] = (string) $indice;
        }
        $upload = UploadedFile::fake()->createWithContent('dados.csv', $csv);
        $mapeamento = $this->post(route('importacao.mapear', $tipo), ['arquivo' => $upload])->assertOk();

        return $this->post(route('importacao.previa', $tipo), ['token' => $mapeamento->viewData('token'), 'mapa' => $mapa]);
    }
}
