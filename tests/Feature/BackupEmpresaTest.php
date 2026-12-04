<?php

namespace Tests\Feature;

use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Perfil;
use App\Models\Produto;
use App\Models\User;
use App\Support\BackupEmpresa;
use App\Support\RestauracaoBackupEmpresa;
use Database\Seeders\PerfilUsuarioSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class BackupEmpresaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Storage::fake('public');
        $this->seed(PerfilUsuarioSeeder::class);
        $this->empresa = Empresa::query()->where('slug', 'administrar')->firstOrFail();
        $this->admin = User::query()->where('username', 'admin')->firstOrFail();
        $this->admin->forceFill(['password' => Hash::make('senha-teste')])->save();
        $this->actingAs($this->admin);
    }

    public function test_backup_e_criptografado_e_inclui_somente_a_empresa_e_suas_imagens(): void
    {
        $this->get(route('backup.index'))->assertOk()->assertSee('Backups da empresa');
        Cliente::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Cliente da loja', 'tipo' => 'PF',
            'email' => 'cliente@example.com', 'cpf_cnpj' => '12345678900', 'telefone' => '123',
            'endereco' => 'Rua', 'numero' => '1', 'bairro' => 'Centro', 'cidade' => 'Cidade',
            'estado' => 'SP', 'cep' => '01000000', 'limite_credito' => 0,
        ]);
        $produto = Produto::create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'ABC', 'nome' => 'Produto',
            'preco_custo' => 10, 'preco_venda' => 20,
        ]);
        $imagem = 'produtos/'.$this->empresa->id.'/'.$produto->id.'/imagem.jpg';
        Storage::disk('public')->put($imagem, 'imagem da loja');
        $produto->imagens()->create(['empresa_id' => $this->empresa->id, 'imagem' => $imagem, 'ordem' => 1]);
        $outra = Empresa::create(['nome' => 'Outra loja', 'slug' => 'outra-loja', 'email' => 'outra@example.com', 'ativa' => true]);
        Cliente::create([
            'empresa_id' => $outra->id, 'nome' => 'Cliente de outra loja', 'tipo' => 'PF',
            'email' => 'outro@example.com', 'cpf_cnpj' => '98765432100', 'telefone' => '123',
            'endereco' => 'Rua', 'numero' => '1', 'bairro' => 'Centro', 'cidade' => 'Cidade',
            'estado' => 'SP', 'cep' => '01000000', 'limite_credito' => 0,
        ]);

        $this->post(route('backup.gerar'), ['password' => 'senha-teste'])->assertSessionHasNoErrors();
        $service = app(BackupEmpresa::class);
        $backup = $service->listar($this->empresa)[0];
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($service->caminho($this->empresa, $backup['nome']))));
        $zip->setPassword('incorreta');
        $this->assertFalse($zip->getFromName('dados/clientes.ndjson'));
        $zip->setPassword($service->senha($this->empresa));
        $clientes = $zip->getFromName('dados/clientes.ndjson');
        $this->assertStringContainsString('Cliente da loja', $clientes);
        $this->assertStringNotContainsString('Cliente de outra loja', $clientes);
        $this->assertSame('imagem da loja', $zip->getFromName('arquivos/'.$imagem));
        $usuarios = $zip->getFromName('dados/usuarios.ndjson');
        $this->assertStringNotContainsString('password', $usuarios);
        $empresa = $zip->getFromName('dados/empresa.ndjson');
        $this->assertStringNotContainsString('asaas_boleto_api_key', $empresa);
        $zip->close();
        $this->post(route('backup.download', $backup['nome']), ['password' => 'senha-teste'])->assertOk();
        $this->post(route('backup.senha'), ['password' => 'senha-teste'])->assertOk()->assertSee($service->senha($this->empresa));
    }

    public function test_exige_admin_senha_e_isolamento_na_hora_de_baixar(): void
    {
        $service = app(BackupEmpresa::class);
        $nome = $service->gerar($this->empresa);
        $this->post(route('backup.download', $nome), ['password' => 'errada'])->assertSessionHasErrors('password');
        $outra = Empresa::create(['nome' => 'Outra', 'slug' => 'outra', 'email' => 'outra@example.com', 'ativa' => true]);
        $this->admin->usuarioVendas()->update(['empresa_id' => $outra->id]);
        $this->admin->unsetRelation('usuarioVendas');
        $this->post(route('backup.download', $nome), ['password' => 'senha-teste'])->assertNotFound();
        $this->admin->syncRoles([Perfil::GERENTE]);
        $this->get(route('backup.index'))->assertForbidden();
    }

    public function test_falha_se_uma_imagem_estiver_ausente_e_nao_publica_backup_parcial(): void
    {
        $produto = Produto::create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'ABC', 'nome' => 'Produto',
            'preco_custo' => 10, 'preco_venda' => 20,
        ]);
        $produto->imagens()->create([
            'empresa_id' => $this->empresa->id, 'imagem' => 'produtos/'.$this->empresa->id.'/'.$produto->id.'/ausente.jpg', 'ordem' => 1,
        ]);
        $this->post(route('backup.gerar'), ['password' => 'senha-teste'])->assertSessionHasErrors('backup');
        $this->assertSame([], app(BackupEmpresa::class)->listar($this->empresa));
        $this->assertSame([], Storage::disk('local')->allFiles('backups'));
    }

    public function test_comando_diario_gera_copia_e_remove_arquivos_vencidos_somente_apos_sucesso(): void
    {
        $service = app(BackupEmpresa::class);
        $nome = $service->gerar($this->empresa);
        $caminho = Storage::disk('local')->path($service->caminho($this->empresa, $nome));
        touch($caminho, now()->subDays(6)->timestamp);
        $this->artisan('backup:empresas')->assertSuccessful();
        $this->assertFileDoesNotExist($caminho);
        $this->assertCount(1, $service->listar($this->empresa));
    }

    public function test_falha_diaria_preserva_copia_anterior_mesmo_se_vencida(): void
    {
        $service = app(BackupEmpresa::class);
        $nome = $service->gerar($this->empresa);
        $caminho = Storage::disk('local')->path($service->caminho($this->empresa, $nome));
        touch($caminho, now()->subDays(6)->timestamp);
        $produto = Produto::create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'ABC', 'nome' => 'Produto',
            'preco_custo' => 10, 'preco_venda' => 20,
        ]);
        $produto->imagens()->create([
            'empresa_id' => $this->empresa->id, 'imagem' => 'produtos/'.$this->empresa->id.'/'.$produto->id.'/ausente.jpg', 'ordem' => 1,
        ]);
        $this->artisan('backup:empresas')->assertFailed();
        $this->assertFileExists($caminho);
        $this->assertCount(1, $service->listar($this->empresa));
    }

    public function test_reconstroi_dados_e_imagens_em_banco_isolado_sem_restaurar_senhas(): void
    {
        $cliente = Cliente::create([
            'empresa_id' => $this->empresa->id, 'nome' => 'Cliente restaurado', 'tipo' => 'PF',
            'email' => 'cliente@example.com', 'cpf_cnpj' => '12345678900', 'telefone' => '123',
            'endereco' => 'Rua', 'numero' => '1', 'bairro' => 'Centro', 'cidade' => 'Cidade',
            'estado' => 'SP', 'cep' => '01000000', 'limite_credito' => 0,
        ]);
        $produto = Produto::create([
            'empresa_id' => $this->empresa->id, 'codigo' => 'ABC', 'nome' => 'Produto',
            'preco_custo' => 10, 'preco_venda' => 20,
        ]);
        $imagem = 'produtos/'.$this->empresa->id.'/'.$produto->id.'/imagem.jpg';
        Storage::disk('public')->put($imagem, 'imagem original');
        $produto->imagens()->create(['empresa_id' => $this->empresa->id, 'imagem' => $imagem, 'ordem' => 1]);
        $numero = DB::table('vendas')->insertGetId([
            'empresa_id' => $this->empresa->id, 'cliente_id' => $cliente->id,
            'nota_fiscal_payload' => '{"token":"não exportar"}',
        ], 'numero');
        DB::table('item_vendas')->insert([
            'empresa_id' => $this->empresa->id, 'venda_numero' => $numero, 'produto_id' => $produto->id,
            'quantidade' => 1, 'preco_unitario' => 20,
        ]);
        $service = app(BackupEmpresa::class);
        $nome = $service->gerar($this->empresa);
        $arquivo = Storage::disk('local')->path($service->caminho($this->empresa, $nome));
        $senha = $service->senha($this->empresa);

        config(['database.connections.backup_restore' => array_merge(config('database.connections.sqlite'), ['database' => ':memory:'])]);
        Artisan::call('migrate', ['--database' => 'backup_restore', '--force' => true]);
        $padrao = DB::getDefaultConnection();
        $discoOriginal = Storage::disk('public');
        Storage::set('public', Storage::fake('backup-destino'));
        DB::setDefaultConnection('backup_restore');
        try {
            try {
                app(RestauracaoBackupEmpresa::class)->restaurar($arquivo, 'senha incorreta');
                $this->fail('A restauração não deve aceitar senha incorreta.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('Senha incorreta', $exception->getMessage());
            }
            $this->assertSame(0, DB::table('empresas')->count());
            app(RestauracaoBackupEmpresa::class)->restaurar($arquivo, $senha);
            $this->assertSame('Cliente restaurado', DB::table('clientes')->value('nome'));
            $this->assertSame(1, DB::table('item_vendas')->where('venda_numero', $numero)->count());
            $this->assertSame('imagem original', Storage::disk('public')->get($imagem));
            $this->assertNull(DB::table('vendas')->where('numero', $numero)->value('nota_fiscal_payload'));
            $this->assertFalse(Hash::check('senha-teste', DB::table('users')->where('id', $this->admin->id)->value('password')));
            try {
                app(RestauracaoBackupEmpresa::class)->restaurar($arquivo, $senha);
                $this->fail('A restauração não deve sobrescrever um banco preenchido.');
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('não está vazio', $exception->getMessage());
            }
        } finally {
            DB::setDefaultConnection($padrao);
            Storage::set('public', $discoOriginal);
        }
    }
}
