<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Support\Billing\BillingService;
use App\Support\Brasil\BrazilianDocument;
use App\Support\Brasil\BrazilianPhone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class EmpresaController extends Controller
{
    public function edit(Request $request, BillingService $billingService): View
    {
        $empresa = $this->empresa($request);
        $assinatura = $billingService->ensureCurrentSubscription($empresa);

        return view('empresa.edit', [
            'empresa' => $empresa,
            'assinatura' => $assinatura,
            'resumoUso' => $billingService->usageSummary($empresa, $assinatura),
            'logoUrl' => $empresa->logo ? Storage::disk('public')->url($empresa->logo) : null,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $empresa = $this->empresa($request);

        $dados = $request->validate([
            'nome' => ['required', 'string', 'max:150', Rule::unique('empresas', 'nome')->ignore($empresa->id)],
            'documento' => ['nullable', 'string', 'max:20', function (string $attribute, mixed $value, \Closure $fail): void {
                $documento = BrazilianDocument::digits((string) $value);

                if ($documento !== '' && ! BrazilianDocument::isValid($documento)) {
                    $fail('Informe um CPF ou CNPJ válido para a empresa.');
                }
            }],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'telefone' => ['nullable', 'string', 'max:20', function (string $attribute, mixed $value, \Closure $fail): void {
                $telefone = BrazilianPhone::digits((string) $value);

                if ($telefone !== '' && ! BrazilianPhone::isValid($telefone)) {
                    $fail('Informe um telefone válido com DDD.');
                }
            }],
            'asaas_boleto_api_key' => ['nullable', 'string', 'max:500'],
            'remover_asaas_boleto_api_key' => ['nullable', 'in:0,1'],
            'logo' => ['nullable', 'image', 'max:2048'],
            'remover_logo' => ['nullable', 'in:0,1'],
        ]);

        $podeConfigurarFiscal = (bool) $request->user()?->hasAnyRole(['admin', 'gerente']);

        if ($podeConfigurarFiscal && $request->has('fiscal_ambiente')) {
            $fiscal = $request->validate([
                'fiscal_ativo' => ['nullable', 'in:0,1'],
                'fiscal_ambiente' => ['required', 'in:homologacao,producao'],
                'fiscal_token' => ['nullable', 'string', 'max:500'],
                'remover_fiscal_token' => ['nullable', 'in:0,1'],
                'fiscal_cfop_padrao' => ['required', 'digits:4'],
                'fiscal_icms_situacao_padrao' => ['required', 'digits_between:2,3'],
                'fiscal_icms_origem_padrao' => ['required', 'in:0,1,2,3,4,5,6,7,8'],
            ]);

            $novoToken = trim((string) ($fiscal['fiscal_token'] ?? ''));
            $removerToken = $request->boolean('remover_fiscal_token') && $novoToken === '';
            $temToken = $novoToken !== '' || (! $removerToken && filled($empresa->fiscal_token));
            $cnpj = BrazilianDocument::digits((string) ($dados['documento'] ?? ''));

            if ($request->boolean('fiscal_ativo') && (! $temToken || strlen($cnpj) !== 14)) {
                throw ValidationException::withMessages([
                    'fiscal_ativo' => 'Para emitir nota fiscal, informe o CNPJ da loja e o token da Focus NFe.',
                ]);
            }

            $empresa->fill([
                'fiscal_ativo' => $request->boolean('fiscal_ativo'),
                'fiscal_ambiente' => $fiscal['fiscal_ambiente'],
                'fiscal_cfop_padrao' => $fiscal['fiscal_cfop_padrao'],
                'fiscal_icms_situacao_padrao' => $fiscal['fiscal_icms_situacao_padrao'],
                'fiscal_icms_origem_padrao' => $fiscal['fiscal_icms_origem_padrao'],
            ]);

            if ($novoToken !== '') {
                $empresa->fiscal_token = $novoToken;
            } elseif ($removerToken) {
                $empresa->fiscal_token = null;
            }
        }
        $logoAtual = $empresa->logo;

        if ($request->boolean('remover_logo') && $logoAtual) {
            Storage::disk('public')->delete($logoAtual);
            $empresa->logo = null;
        } elseif ($request->hasFile('logo')) {
            if ($logoAtual) {
                Storage::disk('public')->delete($logoAtual);
            }

            $empresa->logo = $request->file('logo')->store('empresas/logos', 'public');
        }

        $asaasBoletoApiKey = trim((string) ($dados['asaas_boleto_api_key'] ?? ''));

        if ($asaasBoletoApiKey !== '') {
            $empresa->forceFill(['asaas_boleto_api_key' => $asaasBoletoApiKey]);
        } elseif ($request->boolean('remover_asaas_boleto_api_key')) {
            $empresa->forceFill(['asaas_boleto_api_key' => null]);
        }

        $empresa->fill([
            'nome' => trim((string) $dados['nome']),
            'documento' => BrazilianDocument::digits((string) ($dados['documento'] ?? '')) ?: null,
            'email' => trim((string) ($dados['email'] ?? '')) ?: null,
            'telefone' => BrazilianPhone::digits((string) ($dados['telefone'] ?? '')) ?: null,
        ]);
        $empresa->save();

        return redirect()
            ->route('empresa.edit')
            ->with('status', 'Dados da empresa atualizados com sucesso.');
    }

    private function empresa(Request $request): Empresa
    {
        $empresa = $request->user()?->usuarioVendas?->empresa;

        abort_unless($empresa, Response::HTTP_FORBIDDEN, 'Usuário sem empresa vinculada.');

        return $empresa;
    }
}
