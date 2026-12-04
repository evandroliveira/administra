<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class RestauracaoBackupEmpresa
{
    private const ORDEM = [
        'empresa' => 'empresas',
        'perfis' => 'perfis',
        'usuarios' => 'users',
        'categorias' => 'categorias',
        'clientes' => 'clientes',
        'produtos' => 'produtos',
        'usuario_vendas' => 'usuario_vendas',
        'vendas' => 'vendas',
        'item_vendas' => 'item_vendas',
        'contas_receber' => 'contas_receber',
        'contas_pagar' => 'contas_pagar',
        'promissorias' => 'promissorias',
        'promissoria_parcelas' => 'promissoria_parcelas',
        'pagamentos_receber' => 'pagamentos_receber',
        'pagamentos_pagar' => 'pagamentos_pagar',
        'produto_imagens' => 'produto_imagens',
        'movimentacao_estoques' => 'movimentacao_estoques',
    ];

    public function restaurar(string $arquivo, string $senha): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('A restauração isolada não pode ser executada em produção.');
        }
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb', 'sqlite'], true)) {
            throw new RuntimeException('A restauração isolada suporta apenas MySQL, MariaDB ou SQLite.');
        }
        foreach (array_unique([...array_values(self::ORDEM), 'assinaturas', 'faturas', 'evento_webhooks']) as $tabela) {
            if (DB::table($tabela)->exists()) {
                throw new RuntimeException('O banco de destino não está vazio. Use um ambiente isolado com migrações novas e sem dados.');
            }
        }
        $zip = new ZipArchive;
        if ($zip->open($arquivo) !== true || ! $zip->setPassword($senha)) {
            throw new RuntimeException('Não foi possível abrir o backup.');
        }
        $criados = [];
        try {
            $manifestoTexto = $zip->getFromName('manifesto.json');
            if ($manifestoTexto === false) {
                throw new RuntimeException('Senha incorreta ou manifesto inválido.');
            }
            $manifesto = json_decode($manifestoTexto, true, 512, JSON_THROW_ON_ERROR);
            $hashes = $manifesto['arquivos_sha256'] ?? null;
            $empresaId = $manifesto['empresa_id'] ?? null;
            if (($manifesto['formato'] ?? null) !== 1 || ! is_int($empresaId) || $empresaId < 1 || ! is_array($hashes)) {
                throw new RuntimeException('Manifesto incompatível.');
            }
            $migracoes = DB::table('migrations')->orderBy('migration')->pluck('migration')->all();
            if (($manifesto['migracoes'] ?? null) !== $migracoes) {
                throw new RuntimeException('As migrações do destino não correspondem às do backup.');
            }
            $esperados = array_map(fn ($nome) => 'dados/'.$nome.'.ndjson', array_keys(self::ORDEM));
            if (array_diff($esperados, array_keys($hashes)) || $zip->numFiles !== count($hashes) + 1) {
                throw new RuntimeException('O backup está incompleto ou contém entradas inesperadas.');
            }
            foreach ($hashes as $entrada => $hash) {
                if (! is_string($entrada) || ! is_string($hash) || ! preg_match('/^[a-f0-9]{64}$/', $hash)
                    || (! in_array($entrada, $esperados, true) && ! $this->imagemPermitida($entrada, $empresaId))) {
                    throw new RuntimeException('O backup contém uma entrada inválida.');
                }
                $stream = $zip->getStream($entrada);
                if ($stream === false) {
                    throw new RuntimeException('Não foi possível ler uma entrada do backup.');
                }
                $contexto = hash_init('sha256');
                hash_update_stream($contexto, $stream);
                fclose($stream);
                if (! hash_equals($hash, hash_final($contexto))) {
                    throw new RuntimeException('O backup falhou na verificação de integridade.');
                }
            }
            foreach (array_keys($hashes) as $entrada) {
                if ($this->imagemPermitida($entrada, $empresaId)) {
                    $this->restaurarImagem($zip, $entrada, $hashes[$entrada], $criados);
                }
            }
            DB::transaction(function () use ($zip, $empresaId) {
                foreach (self::ORDEM as $nome => $tabela) {
                    $this->restaurarDados($zip, $nome, $tabela, $empresaId);
                }
            });
        } catch (\Throwable $exception) {
            foreach ($criados as $caminho) {
                if (is_file($caminho) && ! unlink($caminho)) {
                    report(new RuntimeException('Não foi possível limpar um arquivo da restauração isolada.'));
                }
            }
            throw $exception;
        } finally {
            $zip->close();
        }
    }

    private function restaurarDados(ZipArchive $zip, string $nome, string $tabela, int $empresaId): void
    {
        $stream = $zip->getStream('dados/'.$nome.'.ndjson');
        if ($stream === false) {
            throw new RuntimeException('Não foi possível ler os dados de '.$nome.'.');
        }
        $colunas = Schema::getColumnListing($tabela);
        $quantidade = 0;
        try {
            while (($linha = fgets($stream)) !== false) {
                $dados = json_decode($linha, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($dados) || ! $dados || array_diff(array_keys($dados), $colunas)) {
                    throw new RuntimeException('Registro inválido em '.$nome.'.');
                }
                if ($nome === 'empresa' && ! $this->mesmaEmpresa($dados['id'] ?? null, $empresaId)) {
                    throw new RuntimeException('Identificador de empresa inconsistente.');
                }
                if (in_array($nome, BackupEmpresa::TABELAS, true) && ! $this->mesmaEmpresa($dados['empresa_id'] ?? null, $empresaId)) {
                    throw new RuntimeException('O backup contém dados de outra empresa.');
                }
                if ($nome === 'usuarios') {
                    $dados['password'] = Hash::make(Str::random(64));
                }
                DB::table($tabela)->insert($dados);
                $quantidade++;
            }
            if (! feof($stream) || ($nome === 'empresa' && $quantidade !== 1)) {
                throw new RuntimeException('Dados incompletos em '.$nome.'.');
            }
        } finally {
            fclose($stream);
        }
    }

    private function imagemPermitida(string $entrada, int $empresaId): bool
    {
        if (str_contains($entrada, '\\') || preg_match('#(^|/)\.\.?(/|$)#', $entrada)) {
            return false;
        }

        return (bool) preg_match('#^arquivos/(?:empresas/logos/[^/]+|produtos/'.preg_quote((string) $empresaId, '#').'/[0-9]+/[^/]+)$#', $entrada);
    }

    private function mesmaEmpresa(mixed $id, int $empresaId): bool
    {
        return (is_int($id) || (is_string($id) && ctype_digit($id))) && (string) $id === (string) $empresaId;
    }

    private function restaurarImagem(ZipArchive $zip, string $entrada, string $hash, array &$criados): void
    {
        $disco = Storage::disk('public');
        $relativo = substr($entrada, strlen('arquivos/'));
        $raiz = realpath($disco->path(''));
        if (! $raiz || ! is_dir($raiz)) {
            throw new RuntimeException('O armazenamento público isolado não está disponível.');
        }
        $diretorio = dirname($relativo);
        $parcial = $raiz;
        foreach (explode('/', $diretorio) as $parte) {
            $parcial .= DIRECTORY_SEPARATOR.$parte;
            if (is_link($parcial)) {
                throw new RuntimeException('O diretório da imagem contém um link simbólico.');
            }
        }
        if (! $disco->makeDirectory($diretorio)) {
            throw new RuntimeException('Não foi possível criar o diretório da imagem.');
        }
        $diretorioReal = realpath($disco->path($diretorio));
        if (! $diretorioReal || ! str_starts_with($diretorioReal, $raiz.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Diretório de imagem fora do armazenamento isolado.');
        }
        $caminho = $diretorioReal.DIRECTORY_SEPARATOR.basename($relativo);
        $saida = fopen($caminho, 'xb');
        if ($saida === false) {
            throw new RuntimeException('Não foi possível criar uma imagem; o arquivo já pode existir.');
        }
        $criados[] = $caminho;
        try {
            $origem = $zip->getStream($entrada);
            if ($origem === false) {
                throw new RuntimeException('Não foi possível ler uma imagem.');
            }
            try {
                if (stream_copy_to_stream($origem, $saida) === false) {
                    throw new RuntimeException('Não foi possível restaurar uma imagem.');
                }
            } finally {
                fclose($origem);
            }
        } finally {
            fclose($saida);
        }
        if (! hash_equals($hash, hash_file('sha256', $caminho))) {
            throw new RuntimeException('A imagem restaurada falhou na verificação de integridade.');
        }
    }
}
