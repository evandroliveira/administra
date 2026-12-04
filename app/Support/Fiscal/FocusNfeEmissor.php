<?php

namespace App\Support\Fiscal;

use App\Models\Venda;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class FocusNfeEmissor
{
    private const URLS = [
        'homologacao' => 'https://homologacao.focusnfe.com.br',
        'producao' => 'https://api.focusnfe.com.br',
    ];

    private const FORMAS_PAGAMENTO = [
        'avista' => '01',
        'boleto' => '15',
        'conta' => '05',
        'promissoria' => '05',
    ];

    public function referencia(Venda $venda): string
    {
        return 'venda-'.$venda->empresa_id.'-'.$venda->numero;
    }

    public function emitir(Venda $venda): array
    {
        $venda->loadMissing(['empresa', 'cliente', 'itens.produto', 'contaReceber']);
        $payload = $this->montarPayload($venda);

        $resposta = $this->requisicao($venda)->post($this->url($venda, '/v2/nfce?ref='.rawurlencode($this->referencia($venda))), $payload);

        return $this->interpretar($venda, $resposta);
    }

    public function consultar(Venda $venda): array
    {
        $venda->loadMissing('empresa');

        $resposta = $this->requisicao($venda)->get($this->url($venda, '/v2/nfce/'.rawurlencode($this->referencia($venda)).'?completa=0'));

        return $this->interpretar($venda, $resposta);
    }

    public function montarPayload(Venda $venda): array
    {
        $empresa = $venda->empresa;
        $cnpj = preg_replace('/\D+/', '', (string) $empresa?->documento);

        if (strlen($cnpj) !== 14) {
            throw new FiscalConfigurationException('Informe o CNPJ da loja em Dados da empresa para emitir nota fiscal.');
        }

        $itens = $venda->itens->values();

        if ($itens->isEmpty()) {
            throw new FiscalConfigurationException('A venda não possui itens para emitir a nota fiscal.');
        }

        $semNcm = $itens->filter(fn ($item) => ! preg_match('/^\d{8}$/', (string) $item->produto?->ncm))
            ->map(fn ($item) => $item->produto?->nome ?? 'Produto #'.$item->produto_id)
            ->unique()
            ->values();

        if ($semNcm->isNotEmpty()) {
            throw new FiscalConfigurationException('Informe o NCM (8 dígitos) no cadastro dos produtos: '.$semNcm->implode(', ').'.');
        }

        $brutos = $itens->map(fn ($item) => $this->centavos($item->valor_total))->all();
        $subtotal = array_sum($brutos);
        $desconto = min($this->centavos($venda->desconto), $subtotal);
        $frete = $this->centavos($venda->frete);
        $descontos = $this->ratear($desconto, $brutos);
        $fretes = $this->ratear($frete, $brutos);

        $itensPayload = [];
        foreach ($itens as $indice => $item) {
            $produto = $item->produto;
            $quantidade = max((int) $item->quantidade, 1);
            $unidade = strtoupper(trim((string) $produto->unidade_comercial)) ?: 'UN';
            $valorUnitario = number_format($brutos[$indice] / 100 / $quantidade, 4, '.', '');

            $itemPayload = [
                'numero_item' => $indice + 1,
                'codigo_produto' => (string) $produto->codigo,
                'descricao' => (string) $produto->nome,
                'codigo_ncm' => (string) $produto->ncm,
                'cfop' => $produto->cfop ?: $empresa->fiscal_cfop_padrao,
                'unidade_comercial' => $unidade,
                'quantidade_comercial' => $quantidade,
                'valor_unitario_comercial' => $valorUnitario,
                'unidade_tributavel' => $unidade,
                'quantidade_tributavel' => $quantidade,
                'valor_unitario_tributavel' => $valorUnitario,
                'valor_bruto' => $this->dinheiro($brutos[$indice]),
                'icms_origem' => (string) ($produto->icms_origem ?? $empresa->fiscal_icms_origem_padrao),
                'icms_situacao_tributaria' => $produto->icms_situacao_tributaria ?: $empresa->fiscal_icms_situacao_padrao,
            ];

            if ($descontos[$indice] > 0) {
                $itemPayload['valor_desconto'] = $this->dinheiro($descontos[$indice]);
            }
            if ($fretes[$indice] > 0) {
                $itemPayload['valor_frete'] = $this->dinheiro($fretes[$indice]);
            }

            $itensPayload[] = $itemPayload;
        }

        $total = $subtotal - $desconto + $frete;
        $forma = self::FORMAS_PAGAMENTO[(string) $venda->contaReceber?->forma_recebimento] ?? '01';

        $payload = [
            'natureza_operacao' => 'Venda ao consumidor',
            'data_emissao' => now()->toIso8601String(),
            'tipo_documento' => 1,
            'local_destino' => 1,
            'finalidade_emissao' => 1,
            'consumidor_final' => 1,
            'presenca_comprador' => 1,
            'modalidade_frete' => 9,
            'cnpj_emitente' => $cnpj,
            'valor_produtos' => $this->dinheiro($subtotal),
            'valor_desconto' => $this->dinheiro($desconto),
            'valor_frete' => $this->dinheiro($frete),
            'valor_total' => $this->dinheiro($total),
            'itens' => $itensPayload,
            'formas_pagamento' => [['forma_pagamento' => $forma, 'valor_pagamento' => $this->dinheiro($total)]],
        ];

        $cpf = preg_replace('/\D+/', '', (string) $venda->cliente?->cpf_cnpj);
        if (strlen($cpf) === 11) {
            $payload['cpf_destinatario'] = $cpf;
            $payload['nome_destinatario'] = (string) $venda->cliente->nome;
        }

        return $payload;
    }

    private function requisicao(Venda $venda)
    {
        $token = trim((string) $venda->empresa?->fiscal_token);

        if ($token === '') {
            throw new FiscalConfigurationException('Informe o token da Focus NFe nas configurações fiscais da loja.');
        }

        return Http::withBasicAuth($token, '')
            ->acceptJson()
            ->timeout(max((int) config('services.fiscal.timeout', 15), 1));
    }

    private function url(Venda $venda, string $caminho): string
    {
        return $this->base($venda).$caminho;
    }

    private function base(Venda $venda): string
    {
        return self::URLS[$venda->empresa?->fiscal_ambiente] ?? self::URLS['homologacao'];
    }

    private function interpretar(Venda $venda, Response $resposta): array
    {
        $dados = $resposta->json();

        if (! is_array($dados)) {
            throw new FiscalEmissionException('A Focus NFe retornou uma resposta inválida (HTTP '.$resposta->status().').');
        }

        if ($resposta->status() === 401 || $resposta->status() === 403) {
            throw new FiscalConfigurationException('Token da Focus NFe recusado. Confira o token e o ambiente (homologação ou produção).');
        }

        $statusFocus = (string) ($dados['status'] ?? '');

        if ($statusFocus === '') {
            $mensagem = (string) ($dados['mensagem'] ?? 'Resposta sem status.');
            throw new FiscalEmissionException('Focus NFe: '.$mensagem.' (HTTP '.$resposta->status().').');
        }

        $status = match ($statusFocus) {
            'autorizado' => 'emitida',
            'processando_autorizacao' => 'pendente',
            default => 'erro',
        };

        $mensagem = match ($status) {
            'emitida' => 'Nota fiscal autorizada pela SEFAZ.',
            'pendente' => 'Nota fiscal em processamento na SEFAZ. Consulte novamente em instantes.',
            default => (string) ($dados['mensagem_sefaz'] ?? $dados['mensagem'] ?? 'Nota fiscal não autorizada ('.$statusFocus.').'),
        };

        $base = $this->base($venda);

        return [
            'status' => $status,
            'numero' => $dados['numero'] ?? '',
            'serie' => $dados['serie'] ?? '',
            'chave' => $dados['chave_nfe'] ?? '',
            'protocolo' => $dados['protocolo'] ?? '',
            'url_pdf' => $this->link($base, $dados['caminho_danfe'] ?? $dados['url_danfe'] ?? ''),
            'url_xml' => $this->link($base, $dados['caminho_xml_nota_fiscal'] ?? ''),
            'mensagem' => $mensagem,
            'payload' => $dados,
            'emitida_em' => $status === 'emitida' ? now() : null,
        ];
    }

    private function link(string $base, mixed $caminho): string
    {
        $caminho = trim((string) $caminho);

        if ($caminho === '' || str_starts_with($caminho, 'http')) {
            return $caminho;
        }

        return $base.'/'.ltrim($caminho, '/');
    }

    private function centavos(mixed $valor): int
    {
        return (int) round(((float) $valor) * 100);
    }

    private function dinheiro(int|float $centavos): string
    {
        return number_format($centavos / 100, 2, '.', '');
    }

    private function ratear(int $total, array $bases): array
    {
        $soma = array_sum($bases);
        $partes = [];
        $restante = $total;
        $ultimo = array_key_last($bases);

        foreach ($bases as $indice => $base) {
            $parte = $indice === $ultimo || $soma === 0 ? $restante : (int) round($total * $base / $soma);
            $parte = min($parte, $restante);
            $partes[$indice] = $parte;
            $restante -= $parte;
        }

        return $partes;
    }
}
