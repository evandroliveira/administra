<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Support\BackupEmpresa;
use Illuminate\Console\Command;
use Throwable;

class GerarBackupsEmpresas extends Command
{
    protected $signature = 'backup:empresas';

    protected $description = 'Gera backups operacionais separados para cada empresa.';

    public function handle(BackupEmpresa $backups): int
    {
        $falhas = 0;
        foreach (Empresa::query()->orderBy('id')->cursor() as $empresa) {
            try {
                $backups->gerar($empresa);
                $this->info('Backup concluído para empresa '.$empresa->getKey().'.');
            } catch (Throwable $exception) {
                report($exception);
                $this->error('Falha no backup da empresa '.$empresa->getKey().'; consulte o log.');
                $falhas++;
            }
        }

        return $falhas ? self::FAILURE : self::SUCCESS;
    }
}
