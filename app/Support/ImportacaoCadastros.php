<?php

namespace App\Support;

use App\Http\Requests\Cadastros\StoreClienteRequest;
use App\Http\Requests\Cadastros\StoreProdutoRequest;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Produto;
use App\Support\Billing\BillingService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Exception as SpreadsheetException;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use ZipArchive;

class ImportacaoCadastros
{
    public const LIMITE_LINHAS = 500;

    public function campos(string $tipo): array
    {
        return $tipo === 'clientes' ? [
            'tipo' => 'Tipo (PF ou PJ)', 'nome' => 'Nome', 'email' => 'E-mail',
            'telefone' => 'Telefone', 'celular' => 'Celular', 'cpf_cnpj' => 'CPF/CNPJ',
            'rg_ie' => 'RG/IE', 'endereco' => 'Endereço', 'numero' => 'Número',
            'complemento' => 'Complemento', 'bairro' => 'Bairro', 'cidade' => 'Cidade',
            'estado' => 'Estado (UF)', 'cep' => 'CEP', 'limite_credito' => 'Limite de crédito',
            'percentual_multa_atraso_padrao' => 'Multa padrão (%)',
            'percentual_juros_dia_padrao' => 'Juros por dia (%)', 'ativo' => 'Ativo',
        ] : [
            'codigo' => 'Código', 'nome' => 'Nome', 'descricao' => 'Descrição',
            'categoria' => 'Categoria', 'preco_custo' => 'Preço de custo',
            'preco_venda' => 'Preço de venda', 'custo_medio' => 'Custo médio',
            'estoque_atual' => 'Estoque atual', 'estoque_minimo' => 'Estoque mínimo',
            'ativo' => 'Ativo',
        ];
    }

    public function ler(UploadedFile $arquivo): array
    {
        $extensao = strtolower($arquivo->getClientOriginalExtension());
        if (! in_array($extensao, ['csv', 'xlsx'], true)) {
            throw ValidationException::withMessages(['arquivo' => 'Envie um arquivo CSV ou XLSX.']);
        }

        $linhas = $extensao === 'csv' ? $this->lerCsv($arquivo->getRealPath()) : $this->lerXlsx($arquivo->getRealPath());
        if (count($linhas) < 2) {
            throw ValidationException::withMessages(['arquivo' => 'O arquivo deve conter um cabeçalho e pelo menos uma linha de dados.']);
        }

        foreach ($linhas as $linha) {
            if (count($linha) > 40) {
                throw ValidationException::withMessages(['arquivo' => 'O arquivo pode ter no máximo 40 colunas.']);
            }
            foreach ($linha as $valor) {
                if (! mb_check_encoding($valor, 'UTF-8') || mb_strlen($valor) > 2000) {
                    throw ValidationException::withMessages(['arquivo' => 'Use texto UTF-8 e no máximo 2.000 caracteres por célula.']);
                }
            }
        }

        return $linhas;
    }

    private function lerCsv(string $caminho): array
    {
        $arquivo = fopen($caminho, 'rb');
        if ($arquivo === false) {
            throw ValidationException::withMessages(['arquivo' => 'Não foi possível ler o arquivo.']);
        }
        try {
            $primeiraLinha = fgets($arquivo);
            if ($primeiraLinha === false) {
                return [];
            }
            rewind($arquivo);
            $delimitador = count(str_getcsv($primeiraLinha, ';', '"', '\\')) > count(str_getcsv($primeiraLinha, ',', '"', '\\')) ? ';' : ',';
            $linhas = [];
            while (($linha = fgetcsv($arquivo, 0, $delimitador, '"', '\\')) !== false) {
                if (count($linhas) >= self::LIMITE_LINHAS + 1) {
                    throw ValidationException::withMessages(['arquivo' => 'O arquivo pode ter no máximo '.self::LIMITE_LINHAS.' linhas de dados.']);
                }
                $linhas[] = array_map(fn ($valor) => trim((string) $valor), $linha);
            }
            $linhas[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', $linhas[0][0]);

            return $linhas;
        } finally {
            fclose($arquivo);
        }
    }

    private function lerXlsx(string $caminho): array
    {
        $zip = new ZipArchive;
        if ($zip->open($caminho) !== true) {
            throw ValidationException::withMessages(['arquivo' => 'O arquivo XLSX é inválido.']);
        }
        try {
            $tamanho = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $tamanho += $zip->statIndex($i)['size'];
                if ($tamanho > 20 * 1024 * 1024 || $zip->numFiles > 1000) {
                    throw ValidationException::withMessages(['arquivo' => 'A planilha descompactada é muito grande.']);
                }
            }
        } finally {
            $zip->close();
        }
        try {
            $reader = new Xlsx;
            $reader->setReadDataOnly(true);
            $info = $reader->listWorksheetInfo($caminho);
            if (count($info) !== 1 || $info[0]['totalRows'] > self::LIMITE_LINHAS + 1 || $info[0]['totalColumns'] > 40) {
                throw ValidationException::withMessages(['arquivo' => 'Use uma única aba com até '.self::LIMITE_LINHAS.' linhas de dados e 40 colunas.']);
            }
            $planilha = $reader->load($caminho);
            try {
                $aba = $planilha->getActiveSheet();
                $linhas = [];
                for ($linha = 1; $linha <= $info[0]['totalRows']; $linha++) {
                    $valores = [];
                    for ($coluna = 1; $coluna <= $info[0]['totalColumns']; $coluna++) {
                        $celula = $aba->getCell(Coordinate::stringFromColumnIndex($coluna).$linha);
                        if ($celula->getDataType() === DataType::TYPE_FORMULA || $celula->getDataType() === DataType::TYPE_ERROR) {
                            throw ValidationException::withMessages(['arquivo' => 'A planilha não pode conter fórmulas ou células com erro. Exporte valores fixos.']);
                        }
                        $valores[] = trim((string) ($celula->getValue() ?? ''));
                    }
                    $linhas[] = $valores;
                }

                return $linhas;
            } finally {
                $planilha->disconnectWorksheets();
            }
        } catch (SpreadsheetException $exception) {
            throw ValidationException::withMessages(['arquivo' => 'Não foi possível ler a planilha XLSX.']);
        }
    }

    public function validar(string $tipo, array $linhas, array $mapa, Empresa $empresa, $usuario, ?array $aprovadas = null): array
    {
        $request = $tipo === 'clientes' ? new StoreClienteRequest : new StoreProdutoRequest;
        $request->setUserResolver(fn () => $usuario);
        $regras = $request->rules();
        unset($regras['imagens'], $regras['imagens.*'], $regras['categoria_id']);
        foreach (['preco_custo', 'preco_venda', 'custo_medio', 'limite_credito'] as $campo) {
            if (isset($regras[$campo])) {
                $regras[$campo][] = 'max:99999999.99';
            }
        }
        if ($tipo === 'clientes') {
            $regras['percentual_multa_atraso_padrao'][] = 'max:999.99';
            $regras['percentual_juros_dia_padrao'][] = 'max:99.9999';
            $regras['email'][] = 'max:255';
        } else {
            $regras['estoque_atual'][] = 'max:2147483647';
            $regras['estoque_minimo'][] = 'max:2147483647';
        }

        $existentes = $tipo === 'clientes'
            ? Cliente::query()->where('empresa_id', $empresa->id)->get(['email', 'cpf_cnpj'])
            : Produto::query()->where('empresa_id', $empresa->id)->get(['codigo']);
        $chaves = [];
        foreach ($existentes as $existente) {
            foreach ($this->chaves($tipo, $existente->toArray()) as $chave) {
                $chaves[$chave] = true;
            }
        }
        $categorias = Categoria::query()->where('empresa_id', $empresa->id)->where('ativo', true)->get()->keyBy(fn ($categoria) => mb_strtolower(trim($categoria->nome)));
        $billing = app(BillingService::class);
        $assinatura = $tipo === 'produtos' ? $billing->ensureCurrentSubscription($empresa) : null;
        $limite = $assinatura ? (int) $assinatura->plano->limite_produtos : 0;
        $vagas = $limite > 0 ? max($limite - $empresa->produtos()->count(), 0) : PHP_INT_MAX;
        $resultado = [];
        foreach (array_slice($linhas, 1, null, true) as $indice => $linha) {
            if (! count(array_filter($linha, fn ($valor) => $valor !== ''))) {
                continue;
            }
            $dados = [];
            foreach ($mapa as $campo => $coluna) {
                if ($coluna !== '') {
                    $dados[$campo] = $linha[(int) $coluna] ?? '';
                }
            }
            $dados = $this->normalizar($tipo, $dados);
            $erros = [];
            if ($tipo === 'produtos' && ! empty($dados['categoria'])) {
                $categoria = $categorias->get(mb_strtolower(trim($dados['categoria'])));
                if (! $categoria) {
                    $erros[] = 'Categoria não encontrada ou inativa nesta empresa.';
                } else {
                    $dados['categoria_id'] = $categoria->id;
                }
            }
            unset($dados['categoria']);
            $validator = Validator::make($dados, $regras);
            $erros = array_merge($erros, $validator->errors()->all());
            if ($tipo === 'produtos' && ! $erros) {
                $margem = round((((float) $dados['preco_venda'] - (float) $dados['preco_custo']) / (float) $dados['preco_venda']) * 100, 2);
                if ($margem < -999.99) {
                    $erros[] = 'A margem calculada está fora do limite permitido; confira os preços.';
                }
            }
            $novasChaves = $this->chaves($tipo, $dados);
            foreach ($novasChaves as $chave) {
                if (isset($chaves[$chave])) {
                    $erros[] = 'Registro duplicado no arquivo ou já cadastrado nesta empresa.';
                    break;
                }
            }
            if (! $erros && $aprovadas !== null && ! in_array($indice + 1, $aprovadas, true)) {
                $erros[] = 'Esta linha não estava válida na prévia; faça uma nova importação.';
            }
            if (! $erros && $tipo === 'produtos' && $vagas <= 0) {
                $erros[] = 'Limite de produtos do plano atingido.';
            }
            if (! $erros) {
                foreach ($novasChaves as $chave) {
                    $chaves[$chave] = true;
                }
                $vagas--;
            }
            $resultado[] = ['linha' => $indice + 1, 'dados' => $dados, 'erros' => $erros];
        }

        return $resultado;
    }

    private function normalizar(string $tipo, array $dados): array
    {
        $dados = array_filter($dados, fn ($valor) => $valor !== '');
        foreach (['preco_custo', 'preco_venda', 'custo_medio', 'limite_credito', 'percentual_multa_atraso_padrao', 'percentual_juros_dia_padrao'] as $campo) {
            if (isset($dados[$campo]) && str_contains($dados[$campo], ',')) {
                $dados[$campo] = str_replace(',', '.', str_replace('.', '', $dados[$campo]));
            }
        }
        if (isset($dados['ativo'])) {
            $valor = mb_strtolower($dados['ativo']);
            $dados['ativo'] = match ($valor) {
                'sim', 's', 'true', '1' => 1,
                'não', 'nao', 'n', 'false', '0' => 0,
                default => $dados['ativo'],
            };
        } else {
            $dados['ativo'] = 1;
        }
        if ($tipo === 'clientes') {
            $dados += ['tipo' => 'PF', 'limite_credito' => 0, 'percentual_multa_atraso_padrao' => 2, 'percentual_juros_dia_padrao' => 0.0333];
            $dados['tipo'] = strtoupper($dados['tipo']);
        } else {
            $dados += ['custo_medio' => 0, 'estoque_atual' => 0, 'estoque_minimo' => 10];
        }

        return $dados;
    }

    private function chaves(string $tipo, array $dados): array
    {
        if ($tipo === 'produtos') {
            return ! isset($dados['codigo']) || $dados['codigo'] === '' ? [] : ['codigo:'.mb_strtolower(trim($dados['codigo']))];
        }
        $chaves = [];
        if (! empty($dados['email'])) {
            $chaves[] = 'email:'.mb_strtolower(trim($dados['email']));
        }
        if (! empty($dados['cpf_cnpj'])) {
            $documento = preg_replace('/\D/', '', $dados['cpf_cnpj']);
            $chaves[] = 'documento:'.($documento !== '' ? $documento : mb_strtolower(trim($dados['cpf_cnpj'])));
        }

        return $chaves;
    }
}
