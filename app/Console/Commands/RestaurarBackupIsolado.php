<?php

namespace App\Console\Commands;

use App\Support\RestauracaoBackupEmpresa;
use Illuminate\Console\Command;
use Throwable;

class RestaurarBackupIsolado extends Command
{
    protected $signature = 'backup:restaurar-isolado {arquivo} {--confirmar-ambiente-isolado}';

    protected $description = 'Reconstrói uma empresa em banco vazio, apenas fora de produção.';

    public function handle(RestauracaoBackupEmpresa $restauracao): int
    {
        if (! $this->option('confirmar-ambiente-isolado')) {
            $this->error('Confirme que o banco e os arquivos são de um ambiente isolado.');

            return self::FAILURE;
        }
        $senha = $this->secret('Senha do arquivo ZIP');
        if (! is_string($senha) || $senha === '') {
            $this->error('A senha é obrigatória.');

            return self::FAILURE;
        }
        try {
            $restauracao->restaurar((string) $this->argument('arquivo'), $senha);
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Falha na restauração isolada: '.$exception->getMessage());

            return self::FAILURE;
        }
        $this->info('Dados restaurados no ambiente isolado. Usuários não têm suas senhas originais; integrações e assinaturas não foram restauradas.');

        return self::SUCCESS;
    }
}
