<?php

namespace App\Console\Commands;

use App\Models\Venda;
use App\Support\Fiscal\FiscalEmissionException;
use App\Support\Fiscal\FiscalService;
use Illuminate\Console\Command;

class ConsultarNotasFiscaisPendentes extends Command
{
    protected $signature = 'fiscal:consultar-pendentes';

    protected $description = 'Consulta na Focus NFe as notas fiscais que ainda estão em processamento.';

    public function handle(FiscalService $fiscal): int
    {
        $consultadas = 0;

        Venda::query()
            ->where('status_nota_fiscal', 'pendente')
            ->where('updated_at', '>=', now()->subDays(2))
            ->whereHas('empresa', fn ($query) => $query->where('fiscal_ativo', true))
            ->orderBy('numero')
            ->limit(200)
            ->get()
            ->each(function (Venda $venda) use ($fiscal, &$consultadas) {
                if (empty($venda->nota_fiscal_payload['status'] ?? null)) {
                    return;
                }

                try {
                    $fiscal->requestEmission($venda);
                    $consultadas++;
                } catch (FiscalEmissionException $exception) {
                    $this->warn('Venda #'.$venda->numero.': '.$exception->getMessage());
                }
            });

        $this->info($consultadas.' nota(s) consultada(s).');

        return self::SUCCESS;
    }
}
