<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Support\BackupEmpresa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Throwable;

class BackupController extends Controller
{
    public function __construct(private BackupEmpresa $backups) {}

    public function index(Request $request)
    {
        $empresa = $this->empresa($request);

        return response()->view('backup.index', [
            'backups' => $this->backups->listar($empresa),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function gerar(Request $request)
    {
        $empresa = $this->empresa($request);
        $request->validate(['password' => ['required', 'current_password']]);
        try {
            $this->backups->gerar($empresa);
        } catch (Throwable $exception) {
            report($exception);

            return back()->withErrors(['backup' => 'Não foi possível gerar o backup. O problema foi registrado; procure o responsável pelo sistema.']);
        }

        return redirect()->route('backup.index')->with('status', 'Backup gerado e verificado. Baixe-o e guarde-o fora do servidor.');
    }

    public function senha(Request $request)
    {
        $empresa = $this->empresa($request);
        $request->validate(['password' => ['required', 'current_password']]);

        return response()->view('backup.senha', ['senha' => $this->backups->senha($empresa)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, string $nome)
    {
        $empresa = $this->empresa($request);
        $request->validate(['password' => ['required', 'current_password']]);
        abort_unless(preg_match('/^\d{8}-\d{6}-[a-f0-9]{32}\.zip$/', $nome), 404);
        $caminho = $this->backups->caminho($empresa, $nome);
        abort_unless(Storage::disk('local')->exists($caminho), 404);

        return response()->download(Storage::disk('local')->path($caminho), $nome, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'application/zip',
        ]);
    }

    private function empresa(Request $request): Empresa
    {
        $empresa = $request->user()?->usuarioVendas?->empresa;
        abort_unless($empresa, 403, 'Usuário sem empresa vinculada.');

        return $empresa;
    }
}
