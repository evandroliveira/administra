<?php

namespace App\Http\Controllers\Cadastros;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\Produto;
use App\Support\ImportacaoCadastros;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class ImportacaoController extends Controller
{
    public function __construct(private ImportacaoCadastros $importacao) {}

    public function inicio(Request $request, string $tipo)
    {
        $this->empresa($request);
        $this->validarTipo($tipo);

        return view('importacao.inicio', ['tipo' => $tipo]);
    }

    public function modelo(Request $request, string $tipo)
    {
        $this->empresa($request);
        $this->validarTipo($tipo);
        $campos = array_keys($this->importacao->campos($tipo));

        return response()->streamDownload(function () use ($campos) {
            $saida = fopen('php://output', 'wb');
            fwrite($saida, "\xEF\xBB\xBF");
            fputcsv($saida, $campos, ';', '"', '\\');
            fclose($saida);
        }, "modelo-{$tipo}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function mapear(Request $request, string $tipo)
    {
        $empresa = $this->empresa($request);
        $this->validarTipo($tipo);
        $request->validate(['arquivo' => ['required', 'file', 'max:2048']]);
        $linhas = $this->importacao->ler($request->file('arquivo'));
        $token = $this->token($request, $empresa, $tipo, $linhas);

        return response()->view('importacao.mapear', [
            'tipo' => $tipo, 'campos' => $this->importacao->campos($tipo),
            'cabecalho' => $linhas[0], 'amostra' => $linhas[1], 'token' => $token,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function previa(Request $request, string $tipo)
    {
        $empresa = $this->empresa($request);
        $this->validarTipo($tipo);
        $conteudo = $this->abrirToken($request, $empresa, $tipo);
        $mapa = $request->input('mapa');
        if (! is_array($mapa) || array_diff(array_keys($mapa), array_keys($this->importacao->campos($tipo)))) {
            throw ValidationException::withMessages(['mapa' => 'Selecione colunas válidas.'])->redirectTo(route('importacao.inicio', $tipo));
        }
        $selecionadas = [];
        foreach ($mapa as $coluna) {
            if (! is_string($coluna) || ($coluna !== '' && (! ctype_digit($coluna) || (string) (int) $coluna !== $coluna || (int) $coluna >= count($conteudo['linhas'][0])))) {
                throw ValidationException::withMessages(['mapa' => 'Selecione colunas válidas.'])->redirectTo(route('importacao.inicio', $tipo));
            }
            if ($coluna !== '') {
                if (isset($selecionadas[$coluna])) {
                    throw ValidationException::withMessages(['mapa' => 'Uma coluna não pode ser usada para mais de um campo.'])->redirectTo(route('importacao.inicio', $tipo));
                }
                $selecionadas[$coluna] = true;
            }
        }
        $resultado = $this->importacao->validar($tipo, $conteudo['linhas'], $mapa, $empresa, $request->user());
        $aprovadas = array_column(array_filter($resultado, fn ($item) => ! $item['erros']), 'linha');
        $token = $this->token($request, $empresa, $tipo, $conteudo['linhas'], $mapa, $aprovadas);

        return response()->view('importacao.resultado', [
            'tipo' => $tipo, 'resultado' => $resultado, 'token' => $token, 'confirmado' => false,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function confirmar(Request $request, string $tipo)
    {
        $empresa = $this->empresa($request);
        $this->validarTipo($tipo);
        $conteudo = $this->abrirToken($request, $empresa, $tipo);
        if (! isset($conteudo['mapa'], $conteudo['aprovadas'])) {
            throw ValidationException::withMessages(['arquivo' => 'Gere a prévia antes de confirmar a importação.'])->redirectTo(route('importacao.inicio', $tipo));
        }

        $resultado = DB::transaction(function () use ($empresa, $request, $tipo, $conteudo) {
            $empresa = Empresa::query()->whereKey($empresa->id)->lockForUpdate()->firstOrFail();
            $resultado = $this->importacao->validar($tipo, $conteudo['linhas'], $conteudo['mapa'], $empresa, $request->user(), $conteudo['aprovadas']);
            foreach ($resultado as $item) {
                if ($item['erros']) {
                    continue;
                }
                $dados = $item['dados'];
                $dados['empresa_id'] = $empresa->id;
                if ($tipo === 'clientes') {
                    $dados['credito_disponivel'] = $dados['limite_credito'];
                    Cliente::create($dados);
                } else {
                    $dados['custo_medio'] = (float) $dados['custo_medio'] > 0 ? $dados['custo_medio'] : $dados['preco_custo'];
                    $dados['margem_lucro'] = round((((float) $dados['preco_venda'] - (float) $dados['preco_custo']) / (float) $dados['preco_venda']) * 100, 2);
                    Produto::create($dados);
                }
            }

            return $resultado;
        });

        return response()->view('importacao.resultado', [
            'tipo' => $tipo, 'resultado' => $resultado, 'confirmado' => true,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function validarTipo(string $tipo): void
    {
        abort_unless(in_array($tipo, ['clientes', 'produtos'], true), Response::HTTP_NOT_FOUND);
    }

    private function empresa(Request $request): Empresa
    {
        $empresaId = $request->user()?->usuarioVendas?->empresa_id;
        abort_unless($empresaId, Response::HTTP_FORBIDDEN, 'Usuário sem empresa vinculada.');

        return Empresa::query()->findOrFail($empresaId);
    }

    private function token(Request $request, Empresa $empresa, string $tipo, array $linhas, ?array $mapa = null, ?array $aprovadas = null): string
    {
        return Crypt::encrypt([
            'usuario' => $request->user()->id, 'empresa' => $empresa->id, 'tipo' => $tipo,
            'expira' => now()->addMinutes(30)->timestamp, 'linhas' => $linhas, 'mapa' => $mapa, 'aprovadas' => $aprovadas,
        ]);
    }

    private function abrirToken(Request $request, Empresa $empresa, string $tipo): array
    {
        $request->validate(['token' => ['required', 'string']]);
        try {
            $conteudo = Crypt::decrypt($request->input('token'));
        } catch (DecryptException $exception) {
            throw ValidationException::withMessages(['arquivo' => 'A importação é inválida. Envie o arquivo novamente.'])->redirectTo(route('importacao.inicio', $tipo));
        }
        if (! is_array($conteudo) || ($conteudo['usuario'] ?? null) !== $request->user()->id
            || ($conteudo['empresa'] ?? null) !== $empresa->id || ($conteudo['tipo'] ?? null) !== $tipo
            || ($conteudo['expira'] ?? 0) < now()->timestamp || ! isset($conteudo['linhas'])) {
            throw ValidationException::withMessages(['arquivo' => 'A importação expirou ou não pertence a este usuário. Envie o arquivo novamente.'])->redirectTo(route('importacao.inicio', $tipo));
        }

        return $conteudo;
    }
}
