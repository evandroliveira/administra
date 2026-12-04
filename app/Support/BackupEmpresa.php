<?php

namespace App\Support;

use App\Models\Empresa;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class BackupEmpresa
{
    public const TABELAS = [
        'categorias', 'clientes', 'produtos', 'produto_imagens', 'movimentacao_estoques',
        'usuario_vendas', 'vendas', 'item_vendas', 'contas_receber', 'contas_pagar',
        'promissorias', 'promissoria_parcelas', 'pagamentos_receber', 'pagamentos_pagar',
    ];

    public function senha(Empresa $empresa): string
    {
        $chave = (string) config('app.key');
        if ($chave === '') {
            throw new RuntimeException('APP_KEY não configurada; não é possível proteger o backup.');
        }

        return hash_hmac('sha256', 'backup-empresa-v1:'.$empresa->getKey(), $chave);
    }

    public function listar(Empresa $empresa): array
    {
        $disco = Storage::disk('local');
        $diretorio = $this->diretorio($empresa);
        $arquivos = [];
        foreach ($disco->files($diretorio) as $arquivo) {
            $nome = basename($arquivo);
            if (! preg_match('/^\d{8}-\d{6}-[a-f0-9]{32}\.zip$/', $nome)) {
                continue;
            }
            $arquivos[] = [
                'nome' => $nome,
                'data' => $disco->lastModified($arquivo),
                'tamanho' => $disco->size($arquivo),
            ];
        }
        usort($arquivos, fn ($a, $b) => $b['data'] <=> $a['data']);

        return $arquivos;
    }

    public function caminho(Empresa $empresa, string $nome): string
    {
        if (! preg_match('/^\d{8}-\d{6}-[a-f0-9]{32}\.zip$/', $nome)) {
            throw new RuntimeException('Nome de backup inválido.');
        }

        return $this->diretorio($empresa).'/'.$nome;
    }

    public function gerar(Empresa $empresa): string
    {
        if (! ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256)) {
            throw new RuntimeException('O servidor não oferece suporte a ZIP com criptografia AES-256.');
        }
        $lock = Cache::lock('backup-empresa-'.$empresa->getKey(), 3600);
        if (! $lock->get()) {
            throw new RuntimeException('Já existe um backup em andamento para esta empresa.');
        }
        try {
            return $this->gerarComBloqueio($empresa);
        } finally {
            $lock->release();
        }
    }

    private function gerarComBloqueio(Empresa $empresa): string
    {
        $disco = Storage::disk('local');
        $diretorio = $this->diretorio($empresa);
        if (! $disco->makeDirectory($diretorio)) {
            throw new RuntimeException('Não foi possível criar o diretório privado de backups.');
        }
        $base = $disco->path($diretorio);
        $temporario = $base.DIRECTORY_SEPARATOR.'.tmp-'.Str::uuid()->toString();
        if (! mkdir($temporario, 0700)) {
            throw new RuntimeException('Não foi possível criar o diretório temporário do backup.');
        }
        $nome = now()->format('Ymd-His').'-'.str_replace('-', '', Str::uuid()->toString()).'.zip';
        $zipTemporario = $temporario.DIRECTORY_SEPARATOR.'backup.zip';
        $arquivosTemporarios = [];
        $zip = new ZipArchive;
        $aberto = false;
        try {
            if ($zip->open($zipTemporario, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('Não foi possível criar o arquivo de backup.');
            }
            $aberto = true;
            $senha = $this->senha($empresa);
            $hashes = [];
            $imagens = [];
            $migracoes = [];
            $driver = DB::connection()->getDriverName();
            if (! in_array($driver, ['mysql', 'mariadb', 'pgsql', 'sqlite'], true)) {
                throw new RuntimeException('Este banco de dados não é suportado pelo backup operacional.');
            }
            if (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true) && DB::transactionLevel() > 0) {
                throw new RuntimeException('Não é possível garantir a consistência do backup dentro de outra transação.');
            }
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            DB::transaction(function () use ($empresa, $temporario, &$arquivosTemporarios, $zip, $senha, &$hashes, &$imagens, &$migracoes, $driver) {
                if ($driver === 'pgsql') {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
                }
                $empresaDados = DB::table('empresas')->where('id', $empresa->getKey())
                    ->select('id', 'nome', 'slug', 'documento', 'email', 'telefone', 'logo', 'ativa', 'created_at', 'updated_at')->first();
                if (! $empresaDados) {
                    throw new RuntimeException('Empresa não encontrada.');
                }
                if ($empresaDados->logo) {
                    if (! preg_match('#^empresas/logos/[^/]+$#', $empresaDados->logo)
                        || DB::table('empresas')->where('id', '!=', $empresa->getKey())->where('logo', $empresaDados->logo)->exists()) {
                        throw new RuntimeException('O caminho do logotipo não é exclusivo desta empresa.');
                    }
                    $imagens[] = $empresaDados->logo;
                }
                $this->adicionarDados($zip, $senha, 'empresa', [$empresaDados], $temporario, $arquivosTemporarios, $hashes);

                foreach (self::TABELAS as $tabela) {
                    $query = DB::table($tabela)->where('empresa_id', $empresa->getKey())->orderBy($tabela === 'vendas' ? 'numero' : 'id');
                    $this->adicionarDados($zip, $senha, $tabela, $query->cursor(), $temporario, $arquivosTemporarios, $hashes, function ($linha) use ($tabela, $empresa, &$imagens) {
                        if ($tabela === 'contas_receber') {
                            unset($linha->gateway_payload);
                        } elseif ($tabela === 'vendas') {
                            unset($linha->nota_fiscal_payload);
                        }
                        if (($tabela === 'produtos' || $tabela === 'produto_imagens') && ! empty($linha->imagem)) {
                            $produtoId = $tabela === 'produtos' ? $linha->id : $linha->produto_id;
                            $padrao = '#^produtos/'.preg_quote((string) $empresa->getKey(), '#').'/'.preg_quote((string) $produtoId, '#').'/[^/]+$#';
                            if (! preg_match($padrao, $linha->imagem)) {
                                throw new RuntimeException('Uma imagem de produto tem caminho externo ou não pertence ao diretório da empresa.');
                            }
                            $imagens[] = $linha->imagem;
                        }
                    });
                }
                $usuarios = DB::table('users')
                    ->join('usuario_vendas', 'users.id', '=', 'usuario_vendas.user_id')
                    ->where('usuario_vendas.empresa_id', $empresa->getKey())
                    ->select('users.id', 'users.name', 'users.email', 'users.username', 'users.email_verified_at', 'users.created_at', 'users.updated_at')
                    ->orderBy('users.id')->cursor();
                $this->adicionarDados($zip, $senha, 'usuarios', $usuarios, $temporario, $arquivosTemporarios, $hashes);
                $perfis = DB::table('perfis')
                    ->join('usuario_vendas', 'perfis.id', '=', 'usuario_vendas.perfil_id')
                    ->where('usuario_vendas.empresa_id', $empresa->getKey())
                    ->select('perfis.*')->distinct()->orderBy('perfis.id')->cursor();
                $this->adicionarDados($zip, $senha, 'perfis', $perfis, $temporario, $arquivosTemporarios, $hashes);
                $migracoes = DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
            });

            foreach (array_unique(array_filter($imagens)) as $imagem) {
                $this->adicionarImagem($zip, $senha, (string) $imagem, $hashes);
            }
            $manifesto = json_encode([
                'formato' => 1,
                'empresa_id' => $empresa->getKey(),
                'gerado_em' => now()->toIso8601String(),
                'migracoes' => $migracoes,
                'arquivos_sha256' => $hashes,
                'exclusoes' => ['senhas', 'chaves de integração', 'sessões', 'assinaturas', 'faturas', 'eventos webhook', 'payloads de integração'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (! $zip->addFromString('manifesto.json', $manifesto) || ! $zip->setEncryptionName('manifesto.json', ZipArchive::EM_AES_256, $senha)) {
                throw new RuntimeException('Não foi possível proteger o manifesto do backup.');
            }
            if (! $zip->close()) {
                throw new RuntimeException('Não foi possível finalizar o backup.');
            }
            $aberto = false;
            $this->verificar($zipTemporario, $senha, $hashes);
            if (! rename($zipTemporario, $disco->path($this->caminho($empresa, $nome)))) {
                throw new RuntimeException('Não foi possível salvar o backup concluído.');
            }
        } finally {
            if ($aberto) {
                $zip->close();
            }
            foreach ($arquivosTemporarios as $arquivo) {
                if (is_file($arquivo) && ! unlink($arquivo)) {
                    throw new RuntimeException('Não foi possível remover dados temporários do backup.');
                }
            }
            if (is_file($zipTemporario) && ! unlink($zipTemporario)) {
                throw new RuntimeException('Não foi possível remover o arquivo temporário do backup.');
            }
            if (! rmdir($temporario)) {
                throw new RuntimeException('Não foi possível remover o diretório temporário do backup.');
            }
        }

        foreach ($this->listar($empresa) as $backup) {
            if ($backup['nome'] !== $nome && $backup['data'] < now()->subDays(5)->timestamp) {
                if (! $disco->delete($this->caminho($empresa, $backup['nome']))) {
                    throw new RuntimeException('Backup criado, mas não foi possível remover uma cópia vencida.');
                }
            }
        }

        return $nome;
    }

    private function adicionarDados(ZipArchive $zip, string $senha, string $tabela, iterable $linhas, string $temporario, array &$temporarios, array &$hashes, ?callable $aoLer = null): void
    {
        $arquivo = $temporario.DIRECTORY_SEPARATOR.$tabela.'.ndjson';
        $temporarios[] = $arquivo;
        $saida = fopen($arquivo, 'xb');
        if ($saida === false) {
            throw new RuntimeException('Não foi possível preparar os dados do backup.');
        }
        try {
            foreach ($linhas as $linha) {
                if ($aoLer) {
                    $aoLer($linha);
                }
                $texto = json_encode($linha, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
                if (fwrite($saida, $texto) !== strlen($texto)) {
                    throw new RuntimeException('Não foi possível gravar os dados do backup.');
                }
            }
        } finally {
            fclose($saida);
        }
        $entrada = 'dados/'.$tabela.'.ndjson';
        $hashes[$entrada] = hash_file('sha256', $arquivo);
        if (! $zip->addFile($arquivo, $entrada) || ! $zip->setEncryptionName($entrada, ZipArchive::EM_AES_256, $senha)) {
            throw new RuntimeException('Não foi possível proteger os dados do backup.');
        }
    }

    private function adicionarImagem(ZipArchive $zip, string $senha, string $imagem, array &$hashes): void
    {
        if (str_contains($imagem, '\\') || str_starts_with($imagem, '/') || preg_match('#(^|/)\.\.(/|$)|^[a-z]+://#i', $imagem)) {
            throw new RuntimeException('Há uma imagem com caminho externo ou inválido; corrija o cadastro antes de gerar o backup.');
        }
        $raiz = realpath(Storage::disk('public')->path(''));
        $arquivo = realpath(Storage::disk('public')->path($imagem));
        if (! $raiz || ! $arquivo || ! is_file($arquivo) || ! str_starts_with($arquivo, $raiz.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Uma imagem vinculada à empresa não foi encontrada no armazenamento público.');
        }
        $entrada = 'arquivos/'.$imagem;
        $hashes[$entrada] = hash_file('sha256', $arquivo);
        if (! $zip->addFile($arquivo, $entrada) || ! $zip->setEncryptionName($entrada, ZipArchive::EM_AES_256, $senha)) {
            throw new RuntimeException('Não foi possível incluir uma imagem no backup.');
        }
    }

    private function verificar(string $arquivo, string $senha, array $hashes): void
    {
        $zip = new ZipArchive;
        if ($zip->open($arquivo) !== true || ! $zip->setPassword($senha)) {
            throw new RuntimeException('Não foi possível verificar o backup concluído.');
        }
        try {
            foreach ($hashes as $entrada => $esperado) {
                $stream = $zip->getStream($entrada);
                if ($stream === false) {
                    throw new RuntimeException('Não foi possível ler uma entrada protegida do backup.');
                }
                $contexto = hash_init('sha256');
                hash_update_stream($contexto, $stream);
                fclose($stream);
                if (! hash_equals($esperado, hash_final($contexto))) {
                    throw new RuntimeException('O backup falhou na verificação de integridade.');
                }
            }
            if ($zip->getFromName('manifesto.json') === false) {
                throw new RuntimeException('Não foi possível verificar o manifesto do backup.');
            }
        } finally {
            $zip->close();
        }
    }

    private function diretorio(Empresa $empresa): string
    {
        return 'backups/empresa-'.(int) $empresa->getKey();
    }
}
